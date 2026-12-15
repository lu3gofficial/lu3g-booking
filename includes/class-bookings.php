<?php
/**
 * Cuore del flusso di prenotazione.
 *
 * Stati di una prenotazione (colonna status):
 *   hold        date bloccate, in attesa di pagamento (scade dopo hold_minutes)
 *   pagata      pagamento riuscito, conferma nel channel manager non ancora riuscita (si riprova a tempo)
 *   confermata  pagata e confermata nel channel manager
 *   scaduta     tempo scaduto senza pagamento: date rilasciate
 *   annullata   pagamento annullato o fallito: date rilasciate
 *   rimborsata  pagamento arrivato quando le date non erano più disponibili: rimborso automatico
 *
 * Difese contro la doppia prenotazione:
 *  1. vincolo UNIQUE (dimora, notte) nel database: due richieste simultanee, una sola passa;
 *  2. controllo in tempo reale nel channel manager prima del blocco;
 *  3. blocco creato anche nel channel manager, che chiude le date su Booking.com e Airbnb.
 */

defined( 'ABSPATH' ) || exit;

class LU3G_Booking_Bookings {

	const ACTIVE = array( 'hold', 'pagata', 'confermata' );

	/* ---------- Lettura ---------- */

	public static function get( int $id ): ?array {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . LU3G_Booking_DB::table( 'bookings' ) . ' WHERE id = %d', $id ), ARRAY_A );
		return $row ?: null;
	}

	public static function get_by_token( string $token ): ?array {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . LU3G_Booking_DB::table( 'bookings' ) . ' WHERE token = %s', $token ), ARRAY_A );
		return $row ?: null;
	}

	public static function get_by_provider_ref( string $ref ): ?array {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . LU3G_Booking_DB::table( 'bookings' ) . ' WHERE provider_ref = %s', $ref ), ARRAY_A );
		return $row ?: null;
	}

	/** ID delle dimore pubblicate. */
	public static function dimore_ids(): array {
		return get_posts( array(
			'post_type'      => LU3G_Booking_Settings::get( 'post_type' ),
			'post_status'    => 'publish',
			'fields'         => 'ids',
			'posts_per_page' => 50,
		) );
	}

	/**
	 * L'alloggio nella lingua principale (con WPML ogni alloggio esiste anche tradotto, per esempio in inglese).
	 * Senza WPML restituisce lo stesso ID.
	 */
	/**
	 * Dopo aver liberato date in Beds24 rimanda il calendario dell'alloggio: Beds24 non sempre avvisa
	 * Airbnb e Booking.com quando una prenotazione o un blocco spariscono (0.10.8).
	 */
	public static function push_to_portals( int $dimora_id, int $booking_id = 0 ): void {
		if ( ! class_exists( 'LU3G_Booking_Calendar' ) || ! method_exists( 'LU3G_Booking_Calendar', 'resync_unit' ) ) {
			return;
		}
		$res = LU3G_Booking_Calendar::resync_unit( self::main_id( $dimora_id ), 'manuale' );
		if ( is_wp_error( $res ) ) {
			LU3G_Booking_Log::error( 'Date liberate, ma aggiornamento di Airbnb e Booking.com non riuscito: ' . $res->get_error_message() . ' Premi "Aggiorna ora tutti gli alloggi" nel Calendario.', $booking_id ?: null );
		}
	}

	public static function main_id( int $id ): int {
		$main = (int) apply_filters( 'wpml_object_id', $id, (string) LU3G_Booking_Settings::get( 'post_type' ), true, apply_filters( 'wpml_default_language', null ) );
		return $main ?: $id;
	}

	/** Alloggi senza le traduzioni: uno per voce nelle tendine e nei controlli del pannello (0.10.1). */
	public static function dimore_main_ids(): array {
		$out = array();
		foreach ( self::dimore_ids() as $id ) {
			$main = self::main_id( (int) $id );
			$key  = in_array( $main, self::dimore_ids_int(), true ) ? $main : (int) $id; // originale non pubblicato: resta la traduzione
			$out[ $key ] = $key;
		}
		return array_values( $out );
	}

	/** L'alloggio e le sue traduzioni (le prenotazioni dalla pagina inglese hanno l'ID inglese). */
	public static function translation_ids( int $main ): array {
		$ids = array_values( array_filter( self::dimore_ids_int(), static fn( $id ) => self::main_id( $id ) === $main ) );
		return $ids ?: array( $main );
	}

	private static function dimore_ids_int(): array {
		return array_map( 'intval', self::dimore_ids() );
	}

	/**
	 * Notti non disponibili per il calendario: prenotazioni del sito + channel manager.
	 * @return string[]|WP_Error
	 */
	public static function unavailable_nights( int $dimora_id, string $from, string $to ) {
		global $wpdb;
		$local = $wpdb->get_col( $wpdb->prepare(
			'SELECT n.night FROM ' . LU3G_Booking_DB::table( 'hold_nights' ) . ' n
			 JOIN ' . LU3G_Booking_DB::table( 'bookings' ) . ' b ON b.id = n.booking_id
			 WHERE n.dimora_id = %d AND n.night BETWEEN %s AND %s',
			$dimora_id,
			$from,
			$to
		) );
		$remote = lu3g_booking_channel()->unavailable_nights( $dimora_id, $from, $to );
		if ( is_wp_error( $remote ) ) {
			return $remote;
		}
		$all = array_unique( array_merge( $local, $remote ) );
		sort( $all );
		return array_values( $all );
	}

	/* ---------- Soggiorno minimo ---------- */

	/**
	 * Notti minime: il valore più alto tra le impostazioni del plugin e il channel manager
	 * (camera e, se impostate, variazioni per giorno di arrivo).
	 * Se il channel manager non risponde valgono le impostazioni.
	 * @return array [ 'base' => int, 'days' => [ 'Y-m-d' => int ] ] solo i giorni diversi da base
	 */
	public static function min_stay( int $dimora_id, string $from, string $to ): array {
		$setting = max( 1, (int) LU3G_Booking_Settings::get( 'min_nights' ) );
		$channel = lu3g_booking_channel();
		$remote  = method_exists( $channel, 'min_stay' ) ? $channel->min_stay( $dimora_id, $from, $to ) : null;
		if ( ! is_array( $remote ) ) {
			return array( 'base' => $setting, 'days' => array() );
		}
		$base = max( $setting, (int) $remote['base'] );
		$days = array();
		foreach ( (array) $remote['days'] as $day => $min ) {
			$min = max( $setting, (int) $min );
			if ( $min !== $base ) {
				$days[ $day ] = $min;
			}
		}
		return array( 'base' => $base, 'days' => $days );
	}

	/** Notti minime per un giorno di arrivo. */
	public static function min_nights( int $dimora_id, string $arrival ): int {
		$m = self::min_stay( $dimora_id, $arrival, $arrival );
		return (int) ( $m['days'][ $arrival ] ?? $m['base'] );
	}

	/* ---------- Validazione ---------- */

	/**
	 * @return array|WP_Error dati puliti: dimora_id, arrival, departure, guests
	 */
	public static function validate_stay( array $in ) {
		$dimora_id = absint( $in['dimora'] ?? 0 );
		if ( ! $dimora_id || get_post_type( $dimora_id ) !== LU3G_Booking_Settings::get( 'post_type' ) || get_post_status( $dimora_id ) !== 'publish' ) {
			return new WP_Error( 'lu3g_dimora', 'Dimora non valida.' );
		}
		if ( LU3G_Booking_Settings::unavailable( $dimora_id ) ) {
			return new WP_Error( 'lu3g_non_disponibile', __( 'Al momento questo alloggio non è prenotabile.', 'lu3g-booking' ) );
		}
		$arrival   = (string) ( $in['arrivo'] ?? '' );
		$departure = (string) ( $in['partenza'] ?? '' );
		foreach ( array( $arrival, $departure ) as $d ) {
			$dt = DateTimeImmutable::createFromFormat( '!Y-m-d', $d, new DateTimeZone( 'UTC' ) );
			if ( ! $dt || $dt->format( 'Y-m-d' ) !== $d ) {
				return new WP_Error( 'lu3g_date', 'Date non valide.' );
			}
		}
		$today  = wp_date( 'Y-m-d' );
		$nights = LU3G_Booking_Pricing::nights( $arrival, $departure );
		$s      = LU3G_Booking_Settings::all();
		if ( $arrival < $today ) {
			return new WP_Error( 'lu3g_date', 'La data di arrivo è già passata.' );
		}
		if ( $departure <= $arrival ) {
			return new WP_Error( 'lu3g_date', 'La partenza deve essere dopo l\'arrivo.' );
		}
		if ( $arrival > wp_date( 'Y-m-d', time() + (int) $s['max_days_ahead'] * DAY_IN_SECONDS ) ) {
			return new WP_Error( 'lu3g_date', 'Date troppo lontane: contattaci per questo periodo.' );
		}
		$min = self::min_nights( $dimora_id, $arrival );
		if ( $nights < $min ) {
			return new WP_Error( 'lu3g_date', sprintf( __( 'Il soggiorno minimo per questo arrivo è di %d notti.', 'lu3g-booking' ), $min ) );
		}
		$guests = absint( $in['ospiti'] ?? 0 );
		$max    = absint( get_post_meta( $dimora_id, LU3G_Booking_Settings::meta( 'guests' ), true ) ) ?: 10;
		if ( $guests < 1 || $guests > $max ) {
			return new WP_Error( 'lu3g_ospiti', sprintf( 'Questa dimora accoglie da 1 a %d ospiti.', $max ) );
		}
		return compact( 'dimora_id', 'arrival', 'departure', 'guests' );
	}

	/* ---------- Creazione dell'hold ---------- */

	/**
	 * Blocca le date e avvia il pagamento.
	 * @return array|WP_Error  [ 'token' => ..., 'redirect' => URL di pagamento ] oppure, con Stripe nel sito,
	 *                         [ 'token', 'client_secret', 'publishable_key', 'expires' ]
	 */
	public static function create_hold( array $in ) {
		global $wpdb;

		$stay = self::validate_stay( $in );
		if ( is_wp_error( $stay ) ) {
			return $stay;
		}
		$guest = self::validate_guest( $in );
		if ( is_wp_error( $guest ) ) {
			return $guest;
		}
		$provider = (string) ( $in['metodo'] ?? '' );
		if ( ! in_array( $provider, self::enabled_providers(), true ) ) {
			return new WP_Error( 'lu3g_metodo', 'Metodo di pagamento non disponibile.' );
		}

		// Un solo blocco attivo per indirizzo email: evita che qualcuno occupi il calendario per gioco.
		$active = (int) $wpdb->get_var( $wpdb->prepare(
			'SELECT COUNT(*) FROM ' . LU3G_Booking_DB::table( 'bookings' ) . " WHERE email = %s AND status = 'hold'",
			$guest['email']
		) );
		if ( $active > 0 ) {
			return new WP_Error( 'lu3g_hold_attivo', 'Hai già una prenotazione in attesa di pagamento. Completala o attendi qualche minuto.' );
		}

		$quote = LU3G_Booking_Pricing::quote( $stay['dimora_id'], $stay['arrival'], $stay['departure'], $stay['guests'] );
		if ( is_wp_error( $quote ) ) {
			return $quote;
		}

		$now     = current_time( 'mysql', true );
		$minutes = (int) LU3G_Booking_Settings::get( 'hold_minutes' );
		// Il blocco locale dura 2 minuti più della sessione di pagamento, così il webhook arriva prima del rilascio.
		$expires = gmdate( 'Y-m-d H:i:s', time() + ( $minutes + 2 ) * MINUTE_IN_SECONDS );
		$token   = wp_generate_password( 32, false, false );

		$wpdb->insert( LU3G_Booking_DB::table( 'bookings' ), array(
			'token'           => $token,
			'dimora_id'       => $stay['dimora_id'],
			'arrival'         => $stay['arrival'],
			'departure'       => $stay['departure'],
			'guests'          => $stay['guests'],
			'first_name'      => $guest['first_name'],
			'last_name'       => $guest['last_name'],
			'email'           => $guest['email'],
			'phone'           => $guest['phone'],
			'notes'           => $guest['notes'],
			'currency'        => 'EUR',
			'amount_stay'     => $quote['stay'],
			'amount_tax'      => $quote['tax'],
			'amount_total'    => $quote['total'],
			'amount_due_now'  => $quote['due_now'],
			'status'          => 'hold',
			'provider'        => $provider,
			'hold_expires_at' => $expires,
			'created_at'      => $now,
			'updated_at'      => $now,
		) );
		$id = (int) $wpdb->insert_id;
		if ( ! $id ) {
			return new WP_Error( 'lu3g_db', 'Errore interno, riprova.' );
		}

		// 1. Vincolo nel database: una sola INSERT per tutte le notti. Se anche una è già presa, fallisce tutta.
		if ( ! self::lock_nights( $id, $stay['dimora_id'], $stay['arrival'], $stay['departure'] ) ) {
			self::delete_row( $id );
			return new WP_Error( 'lu3g_occupato', 'Queste date non sono più disponibili.' );
		}

		// 2. Controllo in tempo reale nel channel manager.
		$available = lu3g_booking_channel()->is_available( $stay['dimora_id'], $stay['arrival'], $stay['departure'] );
		if ( true !== $available ) {
			self::unlock_nights( $id );
			self::delete_row( $id );
			return is_wp_error( $available ) ? $available : new WP_Error( 'lu3g_occupato', 'Queste date non sono più disponibili.' );
		}

		// 3. Blocco nel channel manager (chiude Booking.com e Airbnb).
		$booking = self::get( $id );
		$ref     = lu3g_booking_channel()->create_hold( $stay['dimora_id'], $booking );
		if ( is_wp_error( $ref ) ) {
			self::unlock_nights( $id );
			self::delete_row( $id );
			return $ref;
		}
		self::update( $id, array( 'channel_ref' => $ref ) );
		$booking['channel_ref'] = $ref;

		// 4. Sessione di pagamento.
		$payment = ( 'stripe' === $provider )
			? LU3G_Booking_Stripe::create_checkout( $booking, $minutes )
			: LU3G_Booking_PayPal::create_order( $booking );
		if ( is_wp_error( $payment ) ) {
			self::release( $booking, 'annullata', 'Pagamento non avviato: ' . $payment->get_error_message() );
			return $payment;
		}
		self::update( $id, array( 'provider_ref' => $payment['ref'] ) );
		LU3G_Booking_Log::add( sprintf( 'Hold creato (%s, %s → %s), pagamento %s %s.', get_the_title( $stay['dimora_id'] ), $stay['arrival'], $stay['departure'], $provider, $payment['ref'] ), $id );

		if ( ! empty( $payment['client_secret'] ) ) {
			return array(
				'token'           => $token,
				'client_secret'   => $payment['client_secret'],
				'publishable_key' => LU3G_Booking_Stripe::publishable_key(),
				'expires'         => time() + $minutes * MINUTE_IN_SECONDS,
			);
		}
		return array( 'token' => $token, 'redirect' => $payment['url'] );
	}

	/**
	 * Prenotazione di prova dal modulo del sito (0.10.4), solo per chi gestisce le prenotazioni.
	 * Fa gli stessi controlli di una prenotazione vera (date, notti minime, disponibilità, prezzo, dati dell'ospite)
	 * e manda le stesse email con [PROVA] nell'oggetto, ma non blocca notti nel sito né in Beds24
	 * e non apre nessun pagamento. Resta nell'elenco con lo stato "Prova".
	 * @return array|WP_Error [ 'token' => …, 'redirect' => pagina di esito ]
	 */
	public static function create_test( array $in ) {
		global $wpdb;
		$stay = self::validate_stay( $in );
		if ( is_wp_error( $stay ) ) {
			return $stay;
		}
		$guest = self::validate_guest( $in );
		if ( is_wp_error( $guest ) ) {
			return $guest;
		}
		$quote = LU3G_Booking_Pricing::quote( $stay['dimora_id'], $stay['arrival'], $stay['departure'], $stay['guests'] );
		if ( is_wp_error( $quote ) ) {
			return $quote;
		}
		// Solo lettura: se le date sono occupate la prova risponde come risponderebbe all'ospite.
		$available = lu3g_booking_channel()->is_available( $stay['dimora_id'], $stay['arrival'], $stay['departure'] );
		if ( true !== $available ) {
			return is_wp_error( $available ) ? $available : new WP_Error( 'lu3g_occupato', 'Queste date non sono più disponibili.' );
		}

		$now   = current_time( 'mysql', true );
		$token = wp_generate_password( 32, false, false );
		$wpdb->insert( LU3G_Booking_DB::table( 'bookings' ), array(
			'token'          => $token,
			'dimora_id'      => $stay['dimora_id'],
			'arrival'        => $stay['arrival'],
			'departure'      => $stay['departure'],
			'guests'         => $stay['guests'],
			'first_name'     => $guest['first_name'],
			'last_name'      => $guest['last_name'],
			'email'          => $guest['email'],
			'phone'          => $guest['phone'],
			'notes'          => $guest['notes'],
			'currency'       => 'EUR',
			'amount_stay'    => $quote['stay'],
			'amount_tax'     => $quote['tax'],
			'amount_total'   => $quote['total'],
			'amount_due_now' => $quote['due_now'],
			'amount_paid'    => 0,
			'status'         => 'prova',
			'provider'       => 'prova',
			'created_at'     => $now,
			'updated_at'     => $now,
		) );
		$id = (int) $wpdb->insert_id;
		if ( ! $id ) {
			return new WP_Error( 'lu3g_db', 'Errore interno, riprova.' );
		}
		$user = wp_get_current_user();
		LU3G_Booking_Log::add( sprintf( 'Prenotazione di prova dal modulo%s (%s, %s → %s): nessuna data bloccata, nessun pagamento.', $user && $user->exists() ? ' di ' . $user->user_login : '', get_the_title( $stay['dimora_id'] ), $stay['arrival'], $stay['departure'] ), $id );
		LU3G_Booking_Emails::test_booking( self::get( $id ) );
		return array( 'token' => $token, 'redirect' => LU3G_Booking_Settings::result_url( $token ) );
	}

	public static function is_test( array $b ): bool {
		return 'prova' === (string) ( $b['status'] ?? '' );
	}

	/* ---------- Pagamento riuscito ---------- */

	/**
	 * Chiamato dal webhook (Stripe o PayPal) e dalla cattura PayPal. Idempotente.
	 */
	public static function mark_paid( array $booking, string $payment_ref, int $amount_paid ): void {
		$id = (int) $booking['id'];
		if ( ! self::mutex( $id ) ) {
			LU3G_Booking_Log::error( 'Conferma già in corso da un altro processo.', $id );
			return;
		}
		try {
			$booking = self::get( $id ); // rilettura sotto lock
			if ( in_array( $booking['status'], array( 'pagata', 'confermata', 'rimborsata' ), true ) ) {
				return; // già elaborata
			}

			self::update( $id, array( 'payment_ref' => $payment_ref, 'amount_paid' => $amount_paid ) );
			$booking['payment_ref'] = $payment_ref;
			$booking['amount_paid'] = $amount_paid;

			// Pagamento arrivato dopo la scadenza: si riprova a bloccare le date.
			if ( 'hold' !== $booking['status'] ) {
				LU3G_Booking_Log::add( 'Pagamento arrivato dopo il rilascio del blocco: provo a riprendere le date.', $id, 'warning' );
				$ok = self::reacquire( $booking );
				if ( ! $ok ) {
					self::refund_conflict( $booking );
					return;
				}
				$booking = self::get( $id );
			}

			self::update( $id, array( 'status' => 'pagata', 'hold_expires_at' => null ) );
			$booking['status'] = 'pagata';
			self::confirm_in_channel( $booking );
			LU3G_Booking_Emails::booking_confirmed( self::get( $id ) );
		} finally {
			self::mutex_release( $id );
		}
	}

	/** Conferma nel channel manager. Se fallisce resta "pagata" e il controllo a tempo riprova. */
	public static function confirm_in_channel( array $booking ): bool {
		$res = lu3g_booking_channel()->confirm( (string) $booking['channel_ref'], $booking );
		if ( is_wp_error( $res ) ) {
			LU3G_Booking_Log::error( 'Conferma nel channel manager non riuscita, si riprova: ' . $res->get_error_message(), (int) $booking['id'] );
			LU3G_Booking_Emails::manager_alert( $booking, 'Prenotazione pagata ma non ancora confermata nel channel manager. Il sito riprova da solo; se il problema resta, confermala a mano in Beds24.' );
			return false;
		}
		self::update( (int) $booking['id'], array( 'status' => 'confermata' ) );
		LU3G_Booking_Log::add( 'Prenotazione confermata nel channel manager.', (int) $booking['id'] );
		return true;
	}

	/* ---------- Rilascio ---------- */

	/**
	 * Rilascia le date (pagamento fallito, annullato o scaduto).
	 */
	public static function release( array $booking, string $status, string $reason ): void {
		$id = (int) $booking['id'];
		if ( ! self::mutex( $id ) ) {
			return;
		}
		try {
			$booking = self::get( $id );
			if ( ! $booking || 'hold' !== $booking['status'] ) {
				return; // già pagata o già rilasciata
			}
			if ( 'stripe' === $booking['provider'] && $booking['provider_ref'] ) {
				LU3G_Booking_Stripe::expire_session( $booking['provider_ref'] ); // impedisce un pagamento tardivo
			}
			if ( $booking['channel_ref'] ) {
				$res = lu3g_booking_channel()->release( $booking['channel_ref'] );
				if ( is_wp_error( $res ) ) {
					LU3G_Booking_Log::error( 'Rilascio nel channel manager non riuscito: ' . $res->get_error_message(), $id );
					LU3G_Booking_Emails::manager_alert( $booking, 'Il blocco temporaneo non è stato cancellato in Beds24: cancellalo a mano per riaprire le date.' );
				}
			}
			self::unlock_nights( $id );
			self::update( $id, array( 'status' => $status ) );
			LU3G_Booking_Log::add( 'Date rilasciate (' . $status . '): ' . $reason, $id );
		} finally {
			self::mutex_release( $id );
		}
	}

	/**
	 * Annullamento dal pannello: libera le date nel sito e le cancella in Beds24 (stato "cancellata", resta lo storico).
	 * Con $refund rimborsa anche l'intero importo pagato (Stripe o PayPal); altrimenti il rimborso si fa a mano.
	 * @return true|WP_Error
	 */
	public static function cancel_by_admin( int $id, bool $refund = false ) {
		if ( ! self::mutex( $id ) ) {
			return new WP_Error( 'lu3g_busy', __( 'La prenotazione è in elaborazione, riprova tra qualche secondo.', 'lu3g-booking' ) );
		}
		try {
			$booking = self::get( $id );
			if ( ! $booking || ! in_array( $booking['status'], self::ACTIVE, true ) ) {
				return new WP_Error( 'lu3g_stato', __( 'Questa prenotazione non è attiva.', 'lu3g-booking' ) );
			}
			if ( 'hold' === $booking['status'] && 'stripe' === $booking['provider'] && $booking['provider_ref'] ) {
				LU3G_Booking_Stripe::expire_session( $booking['provider_ref'] ); // nessun pagamento dopo l'annullamento
			}
			$channel_note = '';
			if ( $booking['channel_ref'] ) {
				$res = lu3g_booking_channel()->release( $booking['channel_ref'] );
				if ( is_wp_error( $res ) ) {
					LU3G_Booking_Log::error( 'Cancellazione nel channel manager non riuscita: ' . $res->get_error_message(), $id );
					$channel_note = ' ' . __( 'Beds24 non ha accettato la cancellazione: cancellala a mano in Beds24.', 'lu3g-booking' );
				} else {
					self::push_to_portals( (int) $booking['dimora_id'], $id );
				}
			}
			self::unlock_nights( $id );
			self::update( $id, array( 'status' => 'annullata' ) );
			$user = wp_get_current_user();
			$who  = $user && $user->exists() ? ' da ' . $user->user_login : '';
			$paid = (int) $booking['amount_paid'] > 0 && $booking['payment_ref'];

			$refund_note = '';
			if ( $paid && $refund ) {
				$amount = LU3G_Booking_Pricing::format( (int) $booking['amount_paid'] );
				$res    = 'paypal' === $booking['provider']
					? LU3G_Booking_PayPal::refund( (string) $booking['payment_ref'] )
					: LU3G_Booking_Stripe::refund( (string) $booking['payment_ref'] );
				if ( is_wp_error( $res ) ) {
					LU3G_Booking_Log::error( 'Annullata dal pannello' . $who . ': date liberate, ma rimborso di ' . $amount . ' non riuscito: ' . $res->get_error_message(), $id );
					LU3G_Booking_Emails::manager_alert( array_merge( $booking, array( 'status' => 'annullata' ) ), 'Prenotazione annullata dal pannello, ma il rimborso di ' . $amount . ' NON è riuscito: ' . $res->get_error_message() . '. Rimborsa a mano da Stripe o PayPal.' );
					$refund_note = ' ' . sprintf( __( 'Il rimborso di %1$s non è riuscito (%2$s): fallo a mano da Stripe o PayPal.', 'lu3g-booking' ), $amount, $res->get_error_message() );
				} else {
					LU3G_Booking_Log::add( 'Annullata dal pannello' . $who . ': date liberate e ' . $amount . ' rimborsati.', $id );
					LU3G_Booking_Emails::refunded_by_admin( array_merge( $booking, array( 'status' => 'annullata' ) ) );
					LU3G_Booking_Log::add( 'Email di rimborso inviata a ' . $booking['email'] . ' e al gestore.', $id );
				}
			} else {
				LU3G_Booking_Log::add( 'Annullata dal pannello' . $who . ': date liberate.' . ( $paid ? ' Pagamento da rimborsare a mano.' : '' ), $id );
			}

			if ( '' === $channel_note && '' === $refund_note ) {
				return true;
			}
			return new WP_Error( 'lu3g_cancel_partial', trim( __( 'Prenotazione annullata e date liberate nel sito.', 'lu3g-booking' ) . $channel_note . $refund_note ) );
		} finally {
			self::mutex_release( $id );
		}
	}

	/**
	 * L'ospite chiude il pagamento nel sito: le date si liberano subito invece di aspettare la scadenza.
	 * @return true|WP_Error
	 */
	public static function cancel_by_guest( string $token ) {
		$b = self::get_by_token( $token );
		if ( ! $b ) {
			return new WP_Error( 'lu3g_404', 'Prenotazione non trovata.' );
		}
		if ( 'hold' !== $b['status'] ) {
			return true; // già pagata o già rilasciata: niente da fare
		}
		if ( 'stripe' === $b['provider'] && $b['provider_ref'] ) {
			$paid = LU3G_Booking_Stripe::session_paid( (string) $b['provider_ref'] );
			if ( false !== $paid ) {
				// Pagata (arriverà il webhook) o Stripe non risponde: nel dubbio non si libera, ci pensa la scadenza.
				LU3G_Booking_Log::add( $paid ? 'Richiesta di liberare le date ignorata: il pagamento risulta già fatto.' : 'Richiesta di liberare le date rimandata: Stripe non risponde, il blocco scade da solo.', (int) $b['id'], 'warning' );
				return true;
			}
		}
		self::release( $b, 'annullata', 'Pagamento interrotto dall\'ospite nel sito.' );
		return true;
	}

	/** Controllo a tempo: rilascia gli hold scaduti e riprova le conferme rimaste in sospeso. */
	public static function tick(): void {
		global $wpdb;
		$table   = LU3G_Booking_DB::table( 'bookings' );
		$expired = $wpdb->get_results( $wpdb->prepare(
			"SELECT * FROM {$table} WHERE status = 'hold' AND hold_expires_at < %s LIMIT 20",
			current_time( 'mysql', true )
		), ARRAY_A );
		foreach ( $expired as $b ) {
			self::release( $b, 'scaduta', 'Tempo di pagamento scaduto.' );
		}
		$pending = $wpdb->get_results( "SELECT * FROM {$table} WHERE status = 'pagata' LIMIT 10", ARRAY_A );
		foreach ( $pending as $b ) {
			self::confirm_in_channel( $b );
		}
	}

	/* ---------- Casi limite ---------- */

	private static function reacquire( array $booking ): bool {
		$id = (int) $booking['id'];
		if ( ! self::lock_nights( $id, (int) $booking['dimora_id'], $booking['arrival'], $booking['departure'] ) ) {
			return false;
		}
		$available = lu3g_booking_channel()->is_available( (int) $booking['dimora_id'], $booking['arrival'], $booking['departure'] );
		if ( true !== $available ) {
			self::unlock_nights( $id );
			return false;
		}
		$ref = lu3g_booking_channel()->create_hold( (int) $booking['dimora_id'], $booking );
		if ( is_wp_error( $ref ) ) {
			self::unlock_nights( $id );
			return false;
		}
		self::update( $id, array( 'channel_ref' => $ref, 'status' => 'hold' ) );
		return true;
	}

	private static function refund_conflict( array $booking ): void {
		$id  = (int) $booking['id'];
		$res = ( 'stripe' === $booking['provider'] )
			? LU3G_Booking_Stripe::refund( $booking['payment_ref'] )
			: LU3G_Booking_PayPal::refund( $booking['payment_ref'] );
		self::update( $id, array( 'status' => 'rimborsata' ) );
		if ( is_wp_error( $res ) ) {
			LU3G_Booking_Log::error( 'Rimborso automatico non riuscito: ' . $res->get_error_message(), $id );
			LU3G_Booking_Emails::manager_alert( $booking, 'Pagamento arrivato per date non più disponibili e rimborso automatico NON riuscito: rimborsa a mano.' );
		} else {
			LU3G_Booking_Log::add( 'Date non più disponibili: pagamento rimborsato in automatico.', $id, 'warning' );
			LU3G_Booking_Emails::manager_alert( $booking, 'Pagamento arrivato per date non più disponibili: rimborsato in automatico.' );
		}
		LU3G_Booking_Emails::conflict_refunded( $booking );
	}

	/* ---------- Prenotazioni inserite a mano (0.10.0) ---------- */

	/** Metodi di pagamento delle prenotazioni inserite dal pannello: chiave (salvata in provider) => etichetta. */
	public static function manual_methods(): array {
		return array(
			'contanti' => __( 'Contanti', 'lu3g-booking' ),
			'bonifico' => __( 'Bonifico', 'lu3g-booking' ),
			'assegno'  => __( 'Assegno', 'lu3g-booking' ),
			'pos'      => __( 'Carta in struttura (POS)', 'lu3g-booking' ),
			'altro'    => __( 'Altro', 'lu3g-booking' ),
		);
	}

	public static function is_manual( array $b ): bool {
		return isset( self::manual_methods()[ (string) ( $b['provider'] ?? '' ) ] );
	}

	public static function method_label( array $b ): string {
		$p = (string) ( $b['provider'] ?? '' );
		if ( 'stripe' === $p ) {
			return __( 'Carta (Stripe)', 'lu3g-booking' );
		}
		if ( 'paypal' === $p ) {
			return 'PayPal';
		}
		if ( 'prova' === $p ) {
			return __( 'Prova, nessun pagamento', 'lu3g-booking' );
		}
		return self::manual_methods()[ $p ] ?? '—';
	}

	/**
	 * Importo scritto da una persona ("1.250,50", "120", "€ 99.9") in centesimi.
	 * @return int|null|false  null se vuoto, false se non è un importo
	 */
	public static function parse_cents( $raw ) {
		$v = trim( str_replace( array( '€', ' ', "\u{00a0}" ), '', (string) $raw ) );
		if ( '' === $v ) {
			return null;
		}
		if ( false !== strpos( $v, ',' ) ) {
			$v = str_replace( array( '.', ',' ), array( '', '.' ), $v ); // 1.250,50 → 1250.50
		}
		if ( ! preg_match( '/^\d+(\.\d{1,2})?$/', $v ) ) {
			return false;
		}
		return (int) round( (float) $v * 100 );
	}

	/**
	 * Prenotazione presa fuori dal sito (telefono, email, di persona) e pagata con contanti, bonifico, assegno…
	 * Chiude le date nel sito e in Beds24 (e da lì sui portali) come una prenotazione pagata online.
	 * @return int|WP_Error  ID della prenotazione
	 */
	public static function create_manual( array $in ) {
		global $wpdb;

		$dimora_id = absint( $in['alloggio'] ?? 0 );
		if ( ! $dimora_id || ! in_array( $dimora_id, array_map( 'intval', self::dimore_ids() ), true ) ) {
			return new WP_Error( 'lu3g_dimora', __( 'Scegli l\'alloggio.', 'lu3g-booking' ) );
		}
		$arrival   = (string) ( $in['arrivo'] ?? '' );
		$departure = (string) ( $in['partenza'] ?? '' );
		foreach ( array( $arrival, $departure ) as $d ) {
			$dt = DateTimeImmutable::createFromFormat( '!Y-m-d', $d, new DateTimeZone( 'UTC' ) );
			if ( ! $dt || $dt->format( 'Y-m-d' ) !== $d ) {
				return new WP_Error( 'lu3g_date', __( 'Scegli le date di arrivo e partenza.', 'lu3g-booking' ) );
			}
		}
		if ( $departure <= $arrival ) {
			return new WP_Error( 'lu3g_date', __( 'La partenza deve essere dopo l\'arrivo.', 'lu3g-booking' ) );
		}
		if ( $departure <= wp_date( 'Y-m-d' ) ) {
			return new WP_Error( 'lu3g_date', __( 'Il soggiorno è già finito: si possono inserire solo soggiorni in corso o futuri.', 'lu3g-booking' ) );
		}
		if ( LU3G_Booking_Pricing::nights( $arrival, $departure ) > 366 ) {
			return new WP_Error( 'lu3g_date', __( 'Al massimo 366 notti per prenotazione.', 'lu3g-booking' ) );
		}
		$guests = absint( $in['ospiti'] ?? 0 );
		$max    = absint( get_post_meta( $dimora_id, LU3G_Booking_Settings::meta( 'guests' ), true ) ) ?: 10;
		if ( $guests < 1 || $guests > $max ) {
			return new WP_Error( 'lu3g_ospiti', sprintf( __( 'Questo alloggio accoglie da 1 a %d ospiti.', 'lu3g-booking' ), $max ) );
		}
		$first = sanitize_text_field( (string) ( $in['nome'] ?? '' ) );
		$last  = sanitize_text_field( (string) ( $in['cognome'] ?? '' ) );
		$email = sanitize_email( (string) ( $in['email'] ?? '' ) );
		$phone = sanitize_text_field( (string) ( $in['telefono'] ?? '' ) );
		$notes = sanitize_textarea_field( (string) ( $in['note'] ?? '' ) );
		if ( '' === $first || '' === $last ) {
			return new WP_Error( 'lu3g_nome', __( 'Scrivi nome e cognome del cliente.', 'lu3g-booking' ) );
		}
		if ( '' !== trim( (string) ( $in['email'] ?? '' ) ) && ! is_email( $email ) ) {
			return new WP_Error( 'lu3g_email', __( 'L\'indirizzo email non è valido (puoi anche lasciarlo vuoto).', 'lu3g-booking' ) );
		}
		$method = sanitize_key( (string) ( $in['metodo'] ?? '' ) );
		if ( ! isset( self::manual_methods()[ $method ] ) ) {
			return new WP_Error( 'lu3g_metodo', __( 'Scegli il metodo di pagamento.', 'lu3g-booking' ) );
		}

		$total = self::parse_cents( $in['totale'] ?? '' );
		$paid  = self::parse_cents( $in['incassato'] ?? '' );
		if ( false === $total || false === $paid ) {
			return new WP_Error( 'lu3g_importo', __( 'Importi non validi: scrivi solo cifre, per esempio 480 o 480,50.', 'lu3g-booking' ) );
		}
		$stay = $tax = 0;
		if ( null === $total ) {
			$q = LU3G_Booking_Pricing::quote( $dimora_id, $arrival, $departure, $guests );
			if ( is_wp_error( $q ) ) {
				return new WP_Error( 'lu3g_prezzo', sprintf( __( 'Non riesco a leggere il prezzo del listino (%s): scrivi tu il totale.', 'lu3g-booking' ), $q->get_error_message() ) );
			}
			$stay  = (int) $q['stay'];
			$tax   = (int) $q['tax'];
			$total = (int) $q['total'];
		} else {
			$stay = $total;
		}
		$paid = (int) $paid;
		if ( $paid > $total ) {
			return new WP_Error( 'lu3g_importo', __( 'L\'incassato non può superare il totale.', 'lu3g-booking' ) );
		}

		$now = current_time( 'mysql', true );
		$wpdb->insert( LU3G_Booking_DB::table( 'bookings' ), array(
			'token'           => wp_generate_password( 32, false, false ),
			'dimora_id'       => $dimora_id,
			'arrival'         => $arrival,
			'departure'       => $departure,
			'guests'          => $guests,
			'first_name'      => $first,
			'last_name'       => $last,
			'email'           => $email,
			'phone'           => $phone,
			'notes'           => $notes,
			'currency'        => 'EUR',
			'amount_stay'     => $stay,
			'amount_tax'      => $tax,
			'amount_total'    => $total,
			'amount_due_now'  => $paid,
			'status'          => 'hold',
			'provider'        => $method,
			// se qualcosa si interrompe a metà, il controllo a tempo libera le date
			'hold_expires_at' => gmdate( 'Y-m-d H:i:s', time() + 10 * MINUTE_IN_SECONDS ),
			'created_at'      => $now,
			'updated_at'      => $now,
		) );
		$id = (int) $wpdb->insert_id;
		if ( ! $id ) {
			return new WP_Error( 'lu3g_db', __( 'Errore interno, riprova.', 'lu3g-booking' ) );
		}
		if ( ! self::lock_nights( $id, $dimora_id, $arrival, $departure ) ) {
			self::delete_row( $id );
			return new WP_Error( 'lu3g_occupato', __( 'Alcune di queste notti sono già prenotate dal sito.', 'lu3g-booking' ) );
		}
		$available = lu3g_booking_channel()->is_available( $dimora_id, $arrival, $departure );
		if ( true !== $available ) {
			self::unlock_nights( $id );
			self::delete_row( $id );
			return is_wp_error( $available ) ? $available : new WP_Error( 'lu3g_occupato', __( 'Alcune di queste notti non sono libere (prenotate o bloccate in Beds24).', 'lu3g-booking' ) );
		}
		$booking = self::get( $id );
		$ref     = lu3g_booking_channel()->create_hold( $dimora_id, $booking );
		if ( is_wp_error( $ref ) ) {
			self::unlock_nights( $id );
			self::delete_row( $id );
			return $ref;
		}
		self::update( $id, array( 'channel_ref' => $ref, 'amount_paid' => $paid, 'status' => 'pagata', 'hold_expires_at' => null ) );

		$user = wp_get_current_user();
		$who  = $user && $user->exists() ? ' da ' . $user->user_login : '';
		LU3G_Booking_Log::add( sprintf(
			'Inserita a mano%s: %s, %s → %s, %d ospiti. Totale %s, incassati %s (%s).',
			$who,
			get_the_title( $dimora_id ),
			$arrival,
			$departure,
			$guests,
			LU3G_Booking_Pricing::format( $total ),
			LU3G_Booking_Pricing::format( $paid ),
			self::manual_methods()[ $method ]
		), $id );
		// conferma in Beds24: se non riesce resta "pagata" e il controllo a tempo riprova (avvisando il gestore)
		self::confirm_in_channel( self::get( $id ) );
		return $id;
	}

	/**
	 * Incasso registrato dal pannello (saldo all'arrivo, bonifico arrivato…): si somma al pagato.
	 * @return true|WP_Error
	 */
	public static function add_payment( int $id, $raw_amount, string $method ) {
		$b = self::get( $id );
		if ( ! $b || ! in_array( $b['status'], array( 'pagata', 'confermata' ), true ) ) {
			return new WP_Error( 'lu3g_stato', __( 'Si possono registrare incassi solo sulle prenotazioni attive.', 'lu3g-booking' ) );
		}
		$cents = self::parse_cents( $raw_amount );
		if ( ! $cents ) {
			return new WP_Error( 'lu3g_importo', __( 'Scrivi l\'importo incassato, per esempio 200 o 200,50.', 'lu3g-booking' ) );
		}
		$balance = (int) $b['amount_total'] - (int) $b['amount_paid'];
		if ( $cents > $balance ) {
			return new WP_Error( 'lu3g_importo', sprintf( __( 'L\'importo supera il saldo da incassare (%s).', 'lu3g-booking' ), LU3G_Booking_Pricing::format( $balance ) ) );
		}
		$label = self::manual_methods()[ $method ] ?? '';
		if ( '' === $label ) {
			return new WP_Error( 'lu3g_metodo', __( 'Scegli il metodo di pagamento.', 'lu3g-booking' ) );
		}
		$paid = (int) $b['amount_paid'] + $cents;
		self::update( $id, array( 'amount_paid' => $paid ) );
		$user = wp_get_current_user();
		$who  = $user && $user->exists() ? ' da ' . $user->user_login : '';
		LU3G_Booking_Log::add( sprintf( 'Incasso registrato%s: %s (%s). Pagato in tutto %s di %s.', $who, LU3G_Booking_Pricing::format( $cents ), $label, LU3G_Booking_Pricing::format( $paid ), LU3G_Booking_Pricing::format( (int) $b['amount_total'] ) ), $id );
		// aggiorna l'acconto in Beds24 (solo informativo: se non riesce lo si scrive nel registro)
		if ( 'confermata' === $b['status'] && $b['channel_ref'] ) {
			$res = lu3g_booking_channel()->confirm( (string) $b['channel_ref'], self::get( $id ) );
			if ( is_wp_error( $res ) ) {
				LU3G_Booking_Log::add( 'Beds24 non ha aggiornato l\'importo pagato: ' . $res->get_error_message(), $id, 'warning' );
			}
		}
		return true;
	}

	/* ---------- Utilità interne ---------- */

	private static function validate_guest( array $in ) {
		$first = sanitize_text_field( $in['nome'] ?? '' );
		$last  = sanitize_text_field( $in['cognome'] ?? '' );
		$email = sanitize_email( $in['email'] ?? '' );
		$phone = sanitize_text_field( $in['telefono'] ?? '' );
		$notes = sanitize_textarea_field( $in['messaggio'] ?? '' );
		if ( '' === $first || '' === $last ) {
			return new WP_Error( 'lu3g_nome', 'Inserisci nome e cognome.' );
		}
		if ( ! is_email( $email ) ) {
			return new WP_Error( 'lu3g_email', 'Inserisci un indirizzo email valido.' );
		}
		if ( empty( $in['privacy'] ) ) {
			return new WP_Error( 'lu3g_privacy', 'Devi accettare la Privacy Policy.' );
		}
		return array( 'first_name' => $first, 'last_name' => $last, 'email' => $email, 'phone' => $phone, 'notes' => $notes );
	}

	public static function enabled_providers(): array {
		$out = array();
		if ( LU3G_Booking_Settings::get( 'stripe_enabled' ) && LU3G_Booking_Stripe::configured() ) {
			$out[] = 'stripe';
		}
		if ( LU3G_Booking_Settings::get( 'paypal_enabled' ) && LU3G_Booking_PayPal::configured() ) {
			$out[] = 'paypal';
		}
		return $out;
	}

	private static function lock_nights( int $booking_id, int $dimora_id, string $arrival, string $departure ): bool {
		global $wpdb;
		$values = array();
		foreach ( LU3G_Booking_Pricing::night_list( $arrival, $departure ) as $night ) {
			$values[] = $wpdb->prepare( '(%d, %s, %d)', $dimora_id, $night, $booking_id );
		}
		if ( ! $values ) {
			return false;
		}
		$suppress = $wpdb->suppress_errors( true );
		$ok       = $wpdb->query( 'INSERT INTO ' . LU3G_Booking_DB::table( 'hold_nights' ) . ' (dimora_id, night, booking_id) VALUES ' . implode( ',', $values ) );
		$wpdb->suppress_errors( $suppress );
		return false !== $ok;
	}

	private static function unlock_nights( int $booking_id ): void {
		global $wpdb;
		$wpdb->delete( LU3G_Booking_DB::table( 'hold_nights' ), array( 'booking_id' => $booking_id ) );
	}

	private static function delete_row( int $id ): void {
		global $wpdb;
		$wpdb->delete( LU3G_Booking_DB::table( 'bookings' ), array( 'id' => $id ) );
	}

	public static function update( int $id, array $data ): void {
		global $wpdb;
		$data['updated_at'] = current_time( 'mysql', true );
		$wpdb->update( LU3G_Booking_DB::table( 'bookings' ), $data, array( 'id' => $id ) );
	}

	/** Lock di MySQL per prenotazione: conferma e rilascio non si sovrappongono mai. */
	private static function mutex( int $id ): bool {
		global $wpdb;
		return '1' === (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 15)', 'lu3g_booking_' . $id ) );
	}

	private static function mutex_release( int $id ): void {
		global $wpdb;
		$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', 'lu3g_booking_' . $id ) );
	}
}
