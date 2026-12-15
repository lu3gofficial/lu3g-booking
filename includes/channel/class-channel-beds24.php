<?php
/**
 * Adattatore Beds24 (API V2, https://beds24.com/api/v2).
 *
 * STATO: scritto sulla documentazione pubblica (wiki Beds24), NON ancora provato con un account.
 * Da verificare con l'account di prova, prima di attivare i pagamenti reali:
 *  - valori di "status" per hold, conferma e cancellazione (impostazioni del plugin);
 *  - che una prenotazione con lo stato di hold chiuda davvero le date su Booking.com e Airbnb;
 *  - formato esatto delle risposte (il codice le legge in modo tollerante e registra quelle inattese).
 *
 * Autenticazione: refresh token in wp-config.php (LU3G_BOOKING_BEDS24_REFRESH_TOKEN), creato da una persona
 * dal pannello Beds24 (invite code → /authentication/setup). Il token di accesso dura 24 ore e
 * viene tenuto in cache: chiederne uno nuovo costa crediti API.
 * Limite: 100 crediti ogni 5 minuti per account. Per questo la disponibilità è in cache e
 * si aggiorna con i webhook e con il controllo a tempo, non a ogni visita.
 */

defined( 'ABSPATH' ) || exit;

class LU3G_Booking_Channel_Beds24 implements LU3G_Booking_Channel {

	const API          = 'https://beds24.com/api/v2';
	const TOKEN_CACHE  = 'lu3g_booking_beds24_token';
	const AVAIL_PREFIX = 'lu3g_booking_b24_avail_';
	const MIN_PREFIX   = 'lu3g_booking_b24_min_';
	const LIMIT_FLAG   = 'lu3g_booking_b24_limit'; // limite crediti raggiunto: fino a quando (0.10.11)

	private static function limit_error( int $seconds ): WP_Error {
		$min = max( 1, (int) ceil( $seconds / 60 ) );
		return new WP_Error( 'lu3g_b24_limit', sprintf( _n( 'Beds24 ha raggiunto il limite di richieste (100 ogni 5 minuti): riprova tra %d minuto.', 'Beds24 ha raggiunto il limite di richieste (100 ogni 5 minuti): riprova tra %d minuti.', $min, 'lu3g-booking' ), $min ) );
	}

	public function name(): string {
		return 'Beds24';
	}

	/* ---------- Disponibilità ---------- */

	public function unavailable_nights( int $dimora_id, string $from, string $to ) {
		$cache_key = self::AVAIL_PREFIX . $dimora_id;
		$cached    = get_transient( $cache_key );
		if ( is_array( $cached ) && $cached['from'] <= $from && $cached['to'] >= $to ) {
			return array_values( array_filter( $cached['nights'], fn( $n ) => $n >= $from && $n <= $to ) );
		}
		$nights = $this->fetch_unavailable( $dimora_id, $from, $to );
		if ( is_wp_error( $nights ) ) {
			return $nights;
		}
		set_transient( $cache_key, array( 'from' => $from, 'to' => $to, 'nights' => $nights ), 10 * MINUTE_IN_SECONDS );
		return $nights;
	}

	public function is_available( int $dimora_id, string $arrival, string $departure ) {
		// Controllo in tempo reale: niente cache.
		$last   = gmdate( 'Y-m-d', strtotime( $departure . ' -1 day' ) );
		$nights = $this->fetch_unavailable( $dimora_id, $arrival, $last );
		if ( is_wp_error( $nights ) ) {
			return $nights;
		}
		return empty( $nights );
	}

	/** Svuota la cache di una dimora (chiamato dal webhook Beds24 e dopo ogni hold). */
	public static function flush_cache( int $dimora_id = 0 ): void {
		$ids = $dimora_id ? array( $dimora_id ) : LU3G_Booking_Bookings::dimore_ids();
		foreach ( $ids as $id ) {
			delete_transient( self::AVAIL_PREFIX . $id );
			delete_transient( self::MIN_PREFIX . $id );
		}
	}

	/* ---------- Soggiorno minimo ---------- */

	/**
	 * Notti minime lette da Beds24: valore della camera (minStay) e variazioni per giorno di arrivo
	 * impostate nel calendario. In cache per un'ora (si svuota con flush_cache).
	 * @return array|WP_Error  [ 'base' => int, 'days' => [ 'Y-m-d' => int ] ]
	 */
	public function min_stay( int $dimora_id, string $from, string $to ) {
		$cache_key = self::MIN_PREFIX . $dimora_id;
		$cached    = get_transient( $cache_key );
		if ( is_array( $cached ) && $cached['from'] <= $from && $cached['to'] >= $to ) {
			return array(
				'base' => $cached['base'],
				'days' => array_filter( $cached['days'], fn( $d ) => $d >= $from && $d <= $to, ARRAY_FILTER_USE_KEY ),
			);
		}
		$room = $this->room_id( $dimora_id );
		if ( is_wp_error( $room ) ) {
			return $room;
		}
		// /properties/rooms non è ancora attivo in Beds24 (HTTP 501): la camera si legge dalla struttura.
		// Risposta attesa: { data: [ { id, roomTypes: [ { id, minStay, ... } ] } ] }
		$res = $this->request( 'GET', '/properties', array( 'roomId' => $room, 'includeAllRooms' => 'true' ) );
		if ( is_wp_error( $res ) ) {
			// Niente nuovi tentativi per 10 minuti: ogni chiamata costa crediti API. Intanto valgono le impostazioni.
			set_transient( $cache_key, array( 'from' => $from, 'to' => $to, 'base' => 1, 'days' => array() ), 10 * MINUTE_IN_SECONDS );
			return $res;
		}
		$base = 1;
		foreach ( (array) ( $res['data'] ?? array() ) as $property ) {
			foreach ( (array) ( $property['roomTypes'] ?? array() ) as $row ) {
				if ( (string) ( $row['id'] ?? '' ) === (string) $room ) {
					$base = max( 1, (int) ( $row['minStay'] ?? 1 ) );
				}
			}
		}
		// Variazioni per giorno: { data: [ { roomId, calendar: [ { from, to, minStay } ] } ] }
		$days = array();
		$cal  = $this->request( 'GET', '/inventory/rooms/calendar', array(
			'roomId'         => $room,
			'startDate'      => $from,
			'endDate'        => $to,
			'includeMinStay' => 'true',
		) );
		if ( ! is_wp_error( $cal ) ) {
			foreach ( (array) ( $cal['data'] ?? array() ) as $row ) {
				if ( (string) ( $row['roomId'] ?? '' ) !== (string) $room ) {
					continue;
				}
				foreach ( (array) ( $row['calendar'] ?? array() ) as $range ) {
					$min = (int) ( $range['minStay'] ?? 0 );
					if ( $min < 1 || empty( $range['from'] ) ) {
						continue;
					}
					$first = max( $from, (string) $range['from'] );
					$last = min( $to, (string) ( $range['to'] ?? $range['from'] ) );
					for ( $d = $first, $i = 0; $d <= $last && $i < 400; $d = gmdate( 'Y-m-d', strtotime( $d . ' +1 day' ) ), $i++ ) {
						$days[ $d ] = $min;
					}
				}
			}
		}
		set_transient( $cache_key, array( 'from' => $from, 'to' => $to, 'base' => $base, 'days' => $days ), HOUR_IN_SECONDS );
		return array( 'base' => $base, 'days' => $days );
	}

	private function fetch_unavailable( int $dimora_id, string $from, string $to ) {
		$room = $this->room_id( $dimora_id );
		if ( is_wp_error( $room ) ) {
			return $room;
		}
		$res = $this->request( 'GET', '/inventory/rooms/availability', array(
			'roomId'    => $room,
			'startDate' => $from,
			'endDate'   => $to,
		) );
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		// Risposta attesa: { data: [ { roomId, availability: { "Y-m-d": true|false } } ] }
		$rows = $res['data'] ?? array();
		foreach ( $rows as $row ) {
			if ( (string) ( $row['roomId'] ?? '' ) !== (string) $room || ! isset( $row['availability'] ) ) {
				continue;
			}
			$busy = array();
			foreach ( (array) $row['availability'] as $date => $free ) {
				if ( ! $free ) {
					$busy[] = $date;
				}
			}
			sort( $busy );
			return $busy;
		}
		LU3G_Booking_Log::error( 'Beds24: risposta disponibilità inattesa: ' . wp_json_encode( $res ) );
		return new WP_Error( 'lu3g_b24_avail', 'Disponibilità non leggibile dal channel manager.' );
	}

	/* ---------- Prezzo ---------- */

	public function stay_price( int $dimora_id, string $arrival, string $departure, int $guests ) {
		$room = $this->room_id( $dimora_id );
		if ( is_wp_error( $room ) ) {
			return $room;
		}
		$res = $this->request( 'GET', '/inventory/rooms/offers', array(
			'roomId'    => $room,
			'arrival'   => $arrival,
			'departure' => $departure,
			'numAdults' => $guests,
		) );
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		// Risposta attesa: { data: [ { roomId, offers: [ { price, unitsAvailable } ] } ] }
		$best = null;
		foreach ( (array) ( $res['data'] ?? array() ) as $row ) {
			foreach ( (array) ( $row['offers'] ?? array() ) as $offer ) {
				if ( isset( $offer['price'] ) && ( null === $best || $offer['price'] < $best ) ) {
					$best = (float) $offer['price'];
				}
			}
		}
		if ( null === $best ) {
			return new WP_Error( 'lu3g_b24_price', 'Nessuna tariffa disponibile per queste date.' );
		}
		return (int) round( $best * 100 );
	}

	/* ---------- Hold, conferma, rilascio ---------- */

	public function create_hold( int $dimora_id, array $booking ) {
		$room = $this->room_id( $dimora_id );
		if ( is_wp_error( $room ) ) {
			return $room;
		}
		$res = $this->request( 'POST', '/bookings', array(), array( array(
			'roomId'    => (int) $room,
			'status'    => LU3G_Booking_Settings::get( 'beds24_status_hold' ),
			'arrival'   => $booking['arrival'],
			'departure' => $booking['departure'],
			'numAdult'  => (int) $booking['guests'],
			'firstName' => $booking['first_name'],
			'lastName'  => $booking['last_name'],
			'email'     => $booking['email'],
			'phone'     => $booking['phone'],
			'price'     => round( $booking['amount_stay'] / 100, 2 ),
			'referer'   => LU3G_Booking_Settings::get( 'beds24_referer' ),
			'comments'  => sprintf( 'Blocco temporaneo dal sito, prenotazione #%d, in attesa di pagamento.', $booking['id'] ),
		) ) );
		self::flush_cache( $dimora_id );
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		$id = $this->extract_id( $res );
		if ( ! $id ) {
			LU3G_Booking_Log::error( 'Beds24: hold non creato: ' . wp_json_encode( $res ), (int) $booking['id'] );
			return new WP_Error( 'lu3g_b24_hold', 'Il channel manager non ha accettato il blocco delle date.' );
		}
		return (string) $id;
	}

	public function confirm( string $channel_ref, array $booking ) {
		$res = $this->request( 'POST', '/bookings', array(), array( array(
			'id'       => (int) $channel_ref,
			'status'   => LU3G_Booking_Settings::get( 'beds24_status_confirmed' ),
			'price'    => round( $booking['amount_stay'] / 100, 2 ),
			'deposit'  => round( $booking['amount_paid'] / 100, 2 ),
			'comments' => LU3G_Booking_Bookings::is_manual( $booking )
				? sprintf(
					'Prenotazione inserita a mano dal sito #%d. Pagamento: %s, incassati %s di %s EUR.',
					$booking['id'],
					LU3G_Booking_Bookings::method_label( $booking ),
					number_format( $booking['amount_paid'] / 100, 2, ',', '.' ),
					number_format( $booking['amount_total'] / 100, 2, ',', '.' )
				)
				: sprintf(
					'Prenotazione confermata dal sito #%d. Pagato %s EUR con %s (rif. %s).',
					$booking['id'],
					number_format( $booking['amount_paid'] / 100, 2, ',', '.' ),
					$booking['provider'],
					$booking['payment_ref']
				),
		) ) );
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		return $this->is_success( $res ) ? true : new WP_Error( 'lu3g_b24_confirm', 'Conferma non accettata dal channel manager.' );
	}

	public function release( string $channel_ref ) {
		// Si cambia lo stato in "cancellata" invece di eliminare: resta lo storico in Beds24.
		$res = $this->request( 'POST', '/bookings', array(), array( array(
			'id'     => (int) $channel_ref,
			'status' => LU3G_Booking_Settings::get( 'beds24_status_cancelled' ),
		) ) );
		self::flush_cache();
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		return $this->is_success( $res ) ? true : new WP_Error( 'lu3g_b24_release', 'Rilascio non accettato dal channel manager.' );
	}

	/* ---------- Calendario del pannello: prenotazioni e blocchi (dalla 0.6.0) ---------- */

	/** Stato Beds24 delle date bloccate a mano (come "Blocca" nel calendario di Beds24). */
	const STATUS_BLOCK = 'black';

	/**
	 * Prenotazioni e blocchi della camera che toccano le notti tra $from e $to (incluse), cancellate escluse.
	 * Lettura in tempo reale, senza cache: la usa solo il pannello.
	 * @return array|WP_Error  [ [ id, status, arrival, departure, name, source, note, is_block ] ]
	 */
	public function room_bookings( int $dimora_id, string $from, string $to ) {
		$room = $this->room_id( $dimora_id );
		if ( is_wp_error( $room ) ) {
			return $room;
		}
		// arrivalTo / departureFrom: tutte le prenotazioni che si sovrappongono al periodo.
		$res = $this->request( 'GET', '/bookings', array(
			'roomId'        => $room,
			'arrivalTo'     => $to,
			'departureFrom' => $from,
		) );
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		// Risposta attesa: { success, data: [ { id, roomId, status, arrival, departure, firstName, lastName, referer, channel, comments, notes } ] }
		$out = array();
		foreach ( (array) ( $res['data'] ?? array() ) as $b ) {
			$status = (string) ( $b['status'] ?? '' );
			if ( 'cancelled' === $status || empty( $b['arrival'] ) || empty( $b['departure'] ) ) {
				continue;
			}
			if ( isset( $b['roomId'] ) && (string) $b['roomId'] !== (string) $room ) {
				continue;
			}
			// La notte del giorno di partenza non è occupata.
			if ( $b['departure'] <= $from || $b['arrival'] > $to ) {
				continue;
			}
			$is_block = self::STATUS_BLOCK === $status;
			$out[]    = array(
				'id'        => (string) ( $b['id'] ?? '' ),
				'status'    => $status,
				'arrival'   => (string) $b['arrival'],
				'departure' => (string) $b['departure'],
				'name'      => trim( ( $b['firstName'] ?? '' ) . ' ' . ( $b['lastName'] ?? '' ) ),
				'source'    => (string) ( $b['channel'] ?? '' ) ?: (string) ( $b['referer'] ?? '' ),
				'note'      => trim( (string) ( $b['notes'] ?? '' ) ) ?: trim( (string) ( $b['comments'] ?? '' ) ),
				'is_block'  => $is_block,
			);
		}
		usort( $out, static fn( $a, $b ) => strcmp( $a['arrival'], $b['arrival'] ) );
		return $out;
	}

	/**
	 * Blocca le notti da $arrival a $departure (esclusa) con una prenotazione "black": in Beds24 appare
	 * come un blocco del calendario e le date si chiudono anche su Booking.com e Airbnb.
	 * @return string|WP_Error  ID del blocco in Beds24
	 */
	public function create_block( int $dimora_id, string $arrival, string $departure, string $note ) {
		$room = $this->room_id( $dimora_id );
		if ( is_wp_error( $room ) ) {
			return $room;
		}
		$user = wp_get_current_user();
		$who  = $user && $user->exists() ? $user->user_login : '';
		$res  = $this->request( 'POST', '/bookings', array(), array( array(
			'roomId'    => (int) $room,
			'status'    => self::STATUS_BLOCK,
			'arrival'   => $arrival,
			'departure' => $departure,
			'numAdult'  => 1,
			'lastName'  => '' !== $note ? mb_substr( $note, 0, 60 ) : 'Bloccato dal sito',
			'notes'     => $note,
			'referer'   => LU3G_Booking_Settings::get( 'beds24_referer' ),
			'comments'  => trim( 'Date bloccate dal pannello LU3G Booking' . ( $who ? ' da ' . $who : '' ) . '.' ),
		) ) );
		self::flush_cache( $dimora_id );
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		$id = $this->extract_id( $res );
		if ( ! $id ) {
			LU3G_Booking_Log::error( 'Beds24: blocco date non creato: ' . wp_json_encode( $res ) );
			return new WP_Error( 'lu3g_b24_block', 'Beds24 non ha accettato il blocco delle date.' );
		}
		return $id;
	}

	/**
	 * Toglie un blocco: lo mette come cancellato in Beds24; se non riesce lo elimina.
	 * Rifiuta le prenotazioni vere: si annullano da Beds24 o dalla scheda della prenotazione.
	 * @return true|WP_Error
	 */
	public function remove_block( string $ref ) {
		$ref = preg_replace( '/\D/', '', $ref );
		if ( '' === $ref ) {
			return new WP_Error( 'lu3g_b24_block', 'Blocco non valido.' );
		}
		$cur = $this->request( 'GET', '/bookings', array( 'id' => $ref ) );
		if ( is_wp_error( $cur ) ) {
			return $cur;
		}
		$row = $cur['data'][0] ?? null;
		if ( ! $row ) {
			self::flush_cache();
			return true; // già eliminato
		}
		if ( self::STATUS_BLOCK !== ( $row['status'] ?? '' ) ) {
			return new WP_Error( 'lu3g_b24_not_block', 'Questa è una prenotazione, non un blocco: si annulla da Beds24 o dalla scheda della prenotazione.' );
		}
		// Prima lo annulliamo (cambio di stato: Beds24 lo comunica ai portali come una cancellazione);
		// l'eliminazione resta solo come ripiego (0.10.8).
		$res = $this->request( 'POST', '/bookings', array(), array( array(
			'id'     => (int) $ref,
			'status' => 'cancelled',
		) ) );
		if ( is_wp_error( $res ) || ! $this->is_success( $res ) ) {
			$res = $this->request( 'DELETE', '/bookings', array( 'id' => $ref ) );
			if ( is_wp_error( $res ) ) {
				self::flush_cache();
				return $res;
			}
			if ( ! $this->is_success( $res ) ) {
				self::flush_cache();
				return new WP_Error( 'lu3g_b24_unblock', 'Beds24 non ha accettato lo sblocco delle date.' );
			}
		}
		self::flush_cache();
		return true;
	}

	/* ---------- Prezzi e soggiorno (calendario Beds24) ---------- */

	/**
	 * Prezzo per notte e notti minime/massime giorno per giorno, dal calendario della camera in Beds24.
	 * @return array|WP_Error  [ 'Y-m-d' => [ 'price' => float|null, 'min' => int, 'max' => int ] ]
	 */
	public function room_calendar( int $dimora_id, string $from, string $to ) {
		$room = $this->room_id( $dimora_id );
		if ( is_wp_error( $room ) ) {
			return $room;
		}
		$res = $this->request( 'GET', '/inventory/rooms/calendar', array(
			'roomId'         => $room,
			'startDate'      => $from,
			'endDate'        => $to,
			'includePrices'  => 'true',
			'includeMinStay' => 'true',
			'includeMaxStay' => 'true',
		) );
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		// Risposta attesa: { data: [ { roomId, calendar: [ { from, to, price1, minStay, maxStay } ] } ] }
		$out = array();
		foreach ( (array) ( $res['data'] ?? array() ) as $row ) {
			if ( (string) ( $row['roomId'] ?? '' ) !== (string) $room ) {
				continue;
			}
			foreach ( (array) ( $row['calendar'] ?? array() ) as $range ) {
				if ( empty( $range['from'] ) ) {
					continue;
				}
				$val  = array(
					'price' => isset( $range['price1'] ) && (float) $range['price1'] > 0 ? (float) $range['price1'] : null,
					'min'   => (int) ( $range['minStay'] ?? 0 ),
					'max'   => (int) ( $range['maxStay'] ?? 0 ),
				);
				$last = min( $to, (string) ( $range['to'] ?? $range['from'] ) );
				for ( $d = max( $from, (string) $range['from'] ), $i = 0; $d <= $last && $i < 800; $d = gmdate( 'Y-m-d', strtotime( $d . ' +1 day' ) ), $i++ ) {
					$out[ $d ] = $val;
				}
			}
		}
		return $out;
	}

	/**
	 * Scrive nel calendario Beds24 prezzo per notte e/o notti minime e massime per le notti da $first a $last (incluse).
	 * Beds24 le invia poi ai portali collegati (Airbnb, Booking.com) come se si scrivessero dal suo calendario.
	 * Le chiavi assenti in $fields restano come sono.
	 * @param array $fields  [ 'price' => float, 'min' => int, 'max' => int ] (tutte facoltative)
	 * @return true|WP_Error
	 */
	public function set_room_calendar( int $dimora_id, string $first, string $last, array $fields ) {
		$room = $this->room_id( $dimora_id );
		if ( is_wp_error( $room ) ) {
			return $room;
		}
		$range = array( 'from' => $first, 'to' => $last );
		if ( isset( $fields['price'] ) ) {
			$range['price1'] = round( (float) $fields['price'], 2 );
		}
		if ( isset( $fields['min'] ) ) {
			$range['minStay'] = (int) $fields['min'];
		}
		if ( isset( $fields['max'] ) ) {
			$range['maxStay'] = (int) $fields['max'];
		}
		if ( count( $range ) < 3 ) {
			return new WP_Error( 'lu3g_b24_cal', 'Niente da salvare.' );
		}
		$res = $this->request( 'POST', '/inventory/rooms/calendar', array(), array( array(
			'roomId'   => (int) $room,
			'calendar' => array( $range ),
		) ) );
		self::flush_cache( $dimora_id );
		if ( is_wp_error( $res ) ) {
			if ( preg_match( '/HTTP (401|403)/', $res->get_error_message() ) ) {
				return new WP_Error( 'lu3g_b24_scope', 'Beds24 ha rifiutato la modifica: la chiave collegata al sito non ha il permesso di scrivere prezzi e disponibilità (serve "Inventory: Read and Write").' );
			}
			return $res;
		}
		return $this->is_success( $res ) ? true : new WP_Error( 'lu3g_b24_cal', 'Beds24 non ha accettato la modifica di prezzi e soggiorno.' );
	}

	/**
	 * Riscrive in Beds24 più periodi in una volta (0.10.6): [ [ 'from', 'to', 'price', 'min', 'max' ], … ].
	 * Serve a rimandare ai portali prezzi e soggiorno quando un aggiornamento verso Airbnb non è andato a buon fine.
	 * @return true|WP_Error
	 */
	public function set_room_calendar_ranges( int $dimora_id, array $ranges ) {
		$room = $this->room_id( $dimora_id );
		if ( is_wp_error( $room ) ) {
			return $room;
		}
		$cal = array();
		foreach ( $ranges as $r ) {
			$row = array( 'from' => $r['from'], 'to' => $r['to'], 'price1' => round( (float) $r['price'], 2 ) );
			if ( ! empty( $r['min'] ) ) {
				$row['minStay'] = (int) $r['min'];
			}
			if ( isset( $r['max'] ) ) {
				$row['maxStay'] = (int) $r['max'];
			}
			$cal[] = $row;
		}
		foreach ( array_chunk( $cal, 100 ) as $chunk ) {
			$res = $this->request( 'POST', '/inventory/rooms/calendar', array(), array( array( 'roomId' => (int) $room, 'calendar' => $chunk ) ) );
			if ( is_wp_error( $res ) ) {
				self::flush_cache( $dimora_id );
				return $res;
			}
			if ( ! $this->is_success( $res ) ) {
				self::flush_cache( $dimora_id );
				return new WP_Error( 'lu3g_b24_cal', 'Beds24 non ha accettato i prezzi rimandati.' );
			}
		}
		self::flush_cache( $dimora_id );
		return true;
	}

	/* ---------- Utilità ---------- */

	private function room_id( int $dimora_id ) {
		$room = trim( (string) get_post_meta( $dimora_id, LU3G_Booking_Settings::meta( 'room' ), true ) );
		if ( '' === $room ) {
			return new WP_Error( 'lu3g_b24_room', 'La dimora non ha l\'ID della camera Beds24.' );
		}
		return $room;
	}

	private function extract_id( $res ): ?string {
		// Risposta attesa: [ { success: true, new: { id: 123 } } ] (o "modified" per gli aggiornamenti).
		$items = isset( $res[0] ) ? $res : ( $res['data'] ?? array() );
		foreach ( (array) $items as $item ) {
			if ( ! empty( $item['new']['id'] ) ) {
				return (string) $item['new']['id'];
			}
			if ( ! empty( $item['id'] ) && ! empty( $item['success'] ) ) {
				return (string) $item['id'];
			}
		}
		return null;
	}

	private function is_success( $res ): bool {
		$items = isset( $res[0] ) ? $res : array( $res );
		foreach ( $items as $item ) {
			if ( empty( $item['success'] ) ) {
				LU3G_Booking_Log::error( 'Beds24: operazione non riuscita: ' . wp_json_encode( $res ) );
				return false;
			}
		}
		return true;
	}

	private function token() {
		$refresh = LU3G_Booking_Settings::secret( 'LU3G_BOOKING_BEDS24_REFRESH_TOKEN' );
		if ( '' === $refresh ) {
			return new WP_Error( 'lu3g_b24_auth', 'Manca LU3G_BOOKING_BEDS24_REFRESH_TOKEN in wp-config.php.' );
		}
		// Se in wp-config.php cambia la chiave (per esempio una nuova con più permessi), il token in cache
		// della vecchia non vale più: l'impronta della chiave è nell'impronta salvata.
		$cached = get_transient( self::TOKEN_CACHE );
		$finger = substr( hash( 'sha256', $refresh ), 0, 12 );
		if ( is_array( $cached ) && ( $cached['k'] ?? '' ) === $finger && ! empty( $cached['t'] ) ) {
			return $cached['t'];
		}
		$r = wp_remote_get( self::API . '/authentication/token', array(
			'timeout' => 15,
			'headers' => array( 'refreshToken' => $refresh, 'Accept' => 'application/json' ),
		) );
		if ( is_wp_error( $r ) ) {
			return $r;
		}
		$body = json_decode( wp_remote_retrieve_body( $r ), true );
		if ( empty( $body['token'] ) ) {
			LU3G_Booking_Log::error( 'Beds24: token non ottenuto (HTTP ' . wp_remote_retrieve_response_code( $r ) . ').' );
			return new WP_Error( 'lu3g_b24_auth', 'Accesso a Beds24 non riuscito.' );
		}
		$ttl = max( 300, (int) ( $body['expiresIn'] ?? 86400 ) - 600 );
		set_transient( self::TOKEN_CACHE, array( 't' => $body['token'], 'k' => $finger ), $ttl );
		return $body['token'];
	}

	private function request( string $method, string $path, array $query = array(), $body = null ) {
		$token = $this->token();
		if ( is_wp_error( $token ) ) {
			return $token;
		}
		$until = (int) get_transient( self::LIMIT_FLAG );
		if ( $until > time() ) {
			return self::limit_error( $until - time() ); // limite raggiunto: non sprechiamo altre chiamate
		}
		$url  = self::API . $path . ( $query ? '?' . http_build_query( $query ) : '' );
		$args = array(
			'method'  => $method,
			'timeout' => 20,
			'headers' => array( 'token' => $token, 'Accept' => 'application/json' ),
		);
		if ( null !== $body ) {
			$args['headers']['Content-Type'] = 'application/json';
			$args['body']                    = wp_json_encode( $body );
		}
		$r = wp_remote_request( $url, $args );
		if ( is_wp_error( $r ) ) {
			LU3G_Booking_Log::error( 'Beds24: errore di rete su ' . $path . ': ' . $r->get_error_message() );
			return $r;
		}
		$code = (int) wp_remote_retrieve_response_code( $r );
		// Intestazioni dei crediti come le chiama Beds24 (prima leggevamo un nome sbagliato: l'avviso non partiva mai). 0.10.11
		$remaining = wp_remote_retrieve_header( $r, 'x-fivemincreditlimit-remaining' );
		$resets    = (int) wp_remote_retrieve_header( $r, 'x-fivemincreditlimit-resetsin' );
		if ( '' !== $remaining && (int) $remaining < 20 && 429 !== $code ) {
			LU3G_Booking_Log::add( 'Beds24: crediti API quasi esauriti (' . (int) $remaining . ' rimasti, si ricaricano tra ' . max( 1, (int) ceil( $resets / 60 ) ) . ' min).', null, 'warning' );
		}
		if ( 429 === $code ) {
			$wait = $resets > 0 ? min( $resets, 300 ) : 300;
			set_transient( self::LIMIT_FLAG, time() + $wait, $wait );
			LU3G_Booking_Log::error( 'Beds24: limite di 100 crediti ogni 5 minuti raggiunto su ' . $method . ' ' . $path . '. Nuove richieste tra ' . max( 1, (int) ceil( $wait / 60 ) ) . ' min.' );
			return self::limit_error( $wait );
		}
		if ( 401 === $code ) {
			delete_transient( self::TOKEN_CACHE );
		}
		if ( $code < 200 || $code >= 300 ) {
			LU3G_Booking_Log::error( 'Beds24: HTTP ' . $code . ' su ' . $method . ' ' . $path . ': ' . mb_substr( wp_remote_retrieve_body( $r ), 0, 500 ) );
			return new WP_Error( 'lu3g_b24_http', 'Il channel manager non risponde correttamente (HTTP ' . $code . ').' );
		}
		$data = json_decode( wp_remote_retrieve_body( $r ), true );
		return is_array( $data ) ? $data : array();
	}
}
