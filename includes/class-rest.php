<?php
/**
 * Endpoint REST (namespace lu3g-booking/v1).
 *
 * Pubblici, per il modulo di prenotazione:
 *   GET  /disponibilita   notti non disponibili di una dimora (per il calendario)
 *   POST /preventivo      prezzo calcolato sul server
 *   POST /prenota         blocca le date e restituisce l'indirizzo di pagamento
 *   POST /annulla         l'ospite chiude il pagamento nel sito: date rilasciate subito
 *   GET  /stato           stato di una prenotazione (pagina di esito)
 *
 * Webhook:
 *   POST /webhook/stripe   firma Stripe verificata
 *   POST /webhook/paypal   firma verificata chiedendo a PayPal
 *   POST /webhook/beds24   chiave segreta nell'indirizzo (?chiave=…, costante LU3G_BOOKING_BEDS24_WEBHOOK_KEY).
 *                          Il contenuto non viene usato come dato: serve solo come segnale per rileggere
 *                          la disponibilità dall'API (la documentazione Beds24 letta non descrive una firma).
 *   GET  /paypal/ritorno, /paypal/annulla   ritorno dal sito PayPal
 */

defined( 'ABSPATH' ) || exit;

class LU3G_Booking_REST {

	const NS = 'lu3g-booking/v1';

	public static function init(): void {
		add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
	}

	public static function routes(): void {
		$public = '__return_true';

		register_rest_route( self::NS, '/disponibilita', array(
			'methods'             => 'GET',
			'callback'            => array( __CLASS__, 'availability' ),
			'permission_callback' => $public,
		) );
		register_rest_route( self::NS, '/preventivo', array(
			'methods'             => 'POST',
			'callback'            => array( __CLASS__, 'quote' ),
			'permission_callback' => $public,
		) );
		register_rest_route( self::NS, '/prenota', array(
			'methods'             => 'POST',
			'callback'            => array( __CLASS__, 'book' ),
			'permission_callback' => $public,
		) );
		register_rest_route( self::NS, '/annulla', array(
			'methods'             => 'POST',
			'callback'            => array( __CLASS__, 'cancel' ),
			'permission_callback' => $public,
		) );
		register_rest_route( self::NS, '/stato', array(
			'methods'             => 'GET',
			'callback'            => array( __CLASS__, 'status' ),
			'permission_callback' => $public,
		) );
		register_rest_route( self::NS, '/webhook/stripe', array(
			'methods'             => 'POST',
			'callback'            => array( 'LU3G_Booking_Stripe', 'handle_webhook' ),
			'permission_callback' => $public,
		) );
		register_rest_route( self::NS, '/webhook/paypal', array(
			'methods'             => 'POST',
			'callback'            => array( 'LU3G_Booking_PayPal', 'handle_webhook' ),
			'permission_callback' => $public,
		) );
		register_rest_route( self::NS, '/webhook/beds24', array(
			'methods'             => array( 'GET', 'POST' ),
			'callback'            => array( __CLASS__, 'beds24_webhook' ),
			'permission_callback' => $public,
		) );
		register_rest_route( self::NS, '/paypal/ritorno', array(
			'methods'             => 'GET',
			'callback'            => array( 'LU3G_Booking_PayPal', 'handle_return' ),
			'permission_callback' => $public,
		) );
		register_rest_route( self::NS, '/paypal/annulla', array(
			'methods'             => 'GET',
			'callback'            => array( 'LU3G_Booking_PayPal', 'handle_cancel' ),
			'permission_callback' => $public,
		) );
	}

	public static function availability( WP_REST_Request $r ) {
		$dimora = absint( $r->get_param( 'dimora' ) );
		$from   = (string) $r->get_param( 'da' );
		$to     = (string) $r->get_param( 'a' );
		if ( ! $dimora || ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $from ) || ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $to ) || $to < $from ) {
			return self::error( new WP_Error( 'lu3g_param', 'Parametri non validi.' ) );
		}
		// Al massimo 13 mesi per richiesta.
		if ( LU3G_Booking_Pricing::nights( $from, $to ) > 400 ) {
			return self::error( new WP_Error( 'lu3g_param', 'Intervallo troppo lungo.' ) );
		}
		$nights = LU3G_Booking_Bookings::unavailable_nights( $dimora, $from, $to );
		if ( is_wp_error( $nights ) ) {
			return self::error( $nights );
		}
		$min = LU3G_Booking_Bookings::min_stay( $dimora, $from, $to );
		// "minimo" ha solo i giorni di arrivo diversi da "minimo_base": il modulo usa la base per tutti gli altri.
		$resp = new WP_REST_Response( array(
			'non_disponibili' => $nights,
			'minimo_base'     => $min['base'],
			'minimo'          => (object) $min['days'],
		), 200 );
		// Mai in cache (browser, plugin di cache, CDN): le date liberate devono comparire subito (0.10.8).
		$resp->header( 'Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0' );
		return $resp;
	}

	public static function quote( WP_REST_Request $r ) {
		if ( ! self::rate_ok( 'q', 60, 10 * MINUTE_IN_SECONDS ) ) {
			return self::error( new WP_Error( 'lu3g_troppe', 'Troppe richieste, riprova tra qualche minuto.' ), 429 );
		}
		$stay = LU3G_Booking_Bookings::validate_stay( $r->get_json_params() ?: $r->get_body_params() );
		if ( is_wp_error( $stay ) ) {
			return self::error( $stay );
		}
		$unavail = LU3G_Booking_Bookings::unavailable_nights( $stay['dimora_id'], $stay['arrival'], gmdate( 'Y-m-d', strtotime( $stay['departure'] . ' -1 day' ) ) );
		if ( is_wp_error( $unavail ) ) {
			return self::error( $unavail );
		}
		if ( $unavail ) {
			return self::error( new WP_Error( 'lu3g_occupato', 'Alcune notti selezionate non sono disponibili.' ) );
		}
		$q = LU3G_Booking_Pricing::quote( $stay['dimora_id'], $stay['arrival'], $stay['departure'], $stay['guests'] );
		if ( is_wp_error( $q ) ) {
			return self::error( $q );
		}
		return new WP_REST_Response( array(
			'notti'          => $q['nights'],
			'soggiorno'      => LU3G_Booking_Pricing::format( $q['stay'] ),
			'tassa'          => $q['tax'] ? LU3G_Booking_Pricing::format( $q['tax'] ) : '',
			'tassa_in_loco'  => $q['tax_onsite'] ? LU3G_Booking_Pricing::format( $q['tax_onsite'] ) : '',
			'totale'         => LU3G_Booking_Pricing::format( $q['total'] ),
			'da_pagare_ora'  => LU3G_Booking_Pricing::format( $q['due_now'] ),
			'saldo'          => $q['balance'] ? LU3G_Booking_Pricing::format( $q['balance'] ) : '',
			'metodi'         => LU3G_Booking_Bookings::enabled_providers(),
			// stessi importi in centesimi: il modulo li usa solo per mostrarli (conteggio animato), il server ricalcola sempre
			'centesimi'      => array(
				'soggiorno'     => (int) $q['stay'],
				'tassa'         => (int) $q['tax'],
				'tassa_in_loco' => (int) $q['tax_onsite'],
				'totale'        => (int) $q['total'],
				'da_pagare_ora' => (int) $q['due_now'],
				'saldo'         => (int) $q['balance'],
			),
			'valuta'         => (string) LU3G_Booking_Settings::get( 'currency' ),
		), 200 );
	}

	public static function book( WP_REST_Request $r ) {
		$in = $r->get_json_params() ?: $r->get_body_params();
		if ( ! wp_verify_nonce( (string) ( $in['nonce'] ?? '' ), 'lu3g_booking' ) /* stesso nonce creato dal modulo (prima 'lu3g_prenota': non combaciava) */ ) {
			return self::error( new WP_Error( 'lu3g_nonce', 'Sessione scaduta: ricarica la pagina e riprova.' ), 403 );
		}
		if ( ! empty( $in['sito_web'] ) ) { // campo trappola per i bot
			return self::error( new WP_Error( 'lu3g_bot', 'Richiesta non valida.' ), 400 );
		}
		// Prenotazione di prova (0.10.4): solo per chi gestisce le prenotazioni. Non blocca date e non chiede pagamenti.
		if ( ! empty( $in['prova'] ) ) {
			if ( ! current_user_can( LU3G_Booking_Admin::CAP ) ) {
				return self::error( new WP_Error( 'lu3g_prova', 'Le prenotazioni di prova sono solo per gli amministratori.' ), 403 );
			}
			$res = LU3G_Booking_Bookings::create_test( $in );
			if ( is_wp_error( $res ) ) {
				return self::error( $res, 'lu3g_occupato' === $res->get_error_code() ? 409 : 400 );
			}
			return new WP_REST_Response( $res, 200 );
		}
		// Al massimo 5 blocchi ogni 15 minuti per indirizzo IP: nessuno può occupare il calendario per gioco.
		if ( ! self::rate_ok( 'h', 5, 15 * MINUTE_IN_SECONDS ) ) {
			return self::error( new WP_Error( 'lu3g_troppe', 'Troppe richieste, riprova tra qualche minuto.' ), 429 );
		}
		$res = LU3G_Booking_Bookings::create_hold( $in );
		if ( is_wp_error( $res ) ) {
			return self::error( $res, 'lu3g_occupato' === $res->get_error_code() ? 409 : 400 );
		}
		// Il token serve al browser che ha creato la prenotazione per annullarla o seguirne lo stato.
		if ( ! isset( $res['client_secret'] ) ) {
			unset( $res['token'] );
		}
		return new WP_REST_Response( $res, 200 );
	}

	public static function cancel( WP_REST_Request $r ) {
		$in = $r->get_json_params() ?: $r->get_body_params();
		if ( ! wp_verify_nonce( (string) ( $in['nonce'] ?? '' ), 'lu3g_booking' ) ) {
			return self::error( new WP_Error( 'lu3g_nonce', 'Sessione scaduta: ricarica la pagina.' ), 403 );
		}
		if ( ! self::rate_ok( 'c', 10, 15 * MINUTE_IN_SECONDS ) ) {
			return self::error( new WP_Error( 'lu3g_troppe', 'Troppe richieste, riprova tra qualche minuto.' ), 429 );
		}
		$res = LU3G_Booking_Bookings::cancel_by_guest( (string) ( $in['token'] ?? '' ) );
		if ( is_wp_error( $res ) ) {
			return self::error( $res, 404 );
		}
		return new WP_REST_Response( array( 'ok' => true ), 200 );
	}

	public static function status( WP_REST_Request $r ) {
		$b = LU3G_Booking_Bookings::get_by_token( (string) $r->get_param( 'token' ) );
		if ( ! $b ) {
			return self::error( new WP_Error( 'lu3g_404', 'Prenotazione non trovata.' ), 404 );
		}
		$out = array(
			// per la misurazione (dataLayer, 0.10.5): numero della prenotazione, alloggio, notti, totale in euro
			'id'       => (int) $b['id'],
			'dimora_id' => LU3G_Booking_Bookings::main_id( (int) $b['dimora_id'] ),
			'notti'    => LU3G_Booking_Pricing::nights( $b['arrival'], $b['departure'] ),
			'valore'   => round( (int) $b['amount_total'] / 100, 2 ),
			'valuta'   => (string) ( $b['currency'] ?: 'EUR' ),
			'stato'    => $b['status'],
			'dimora'   => get_the_title( (int) $b['dimora_id'] ),
			'url'      => get_permalink( (int) $b['dimora_id'] ), // per tornare al modulo dopo un pagamento annullato
			'arrivo'   => $b['arrival'],
			'partenza' => $b['departure'],
			'ospiti'   => (int) $b['guests'],
			'pagato'   => LU3G_Booking_Pricing::format( (int) $b['amount_paid'] ),
			'totale'   => LU3G_Booking_Pricing::format( (int) $b['amount_total'] ),
		);
		$done = in_array( $b['status'], array( 'pagata', 'confermata', 'prova' ), true );
		// Prova o pagamento con le chiavi di test di Stripe: gli eventi partono con test_mode (0.10.14).
		$out['test'] = 'prova' === $b['status'] || ( 'stripe' === $b['provider'] && class_exists( 'LU3G_Booking_Stripe' ) && LU3G_Booking_Stripe::test_mode() );
		if ( $done ) {
			// Solo per chi ha il token della prenotazione e solo a prenotazione conclusa: il browser li passa a
			// LU3G Conversion Tracker, che li cifra (SHA-256) e li usa solo con il consenso. Mai nel dataLayer in chiaro.
			$out['contatto'] = array(
				'email'    => (string) $b['email'],
				'telefono' => (string) $b['phone'],
			);
		}
		$resp = new WP_REST_Response( $out, 200 );
		$resp->header( 'Cache-Control', 'no-store, private, max-age=0' );
		return $resp;
	}

	public static function beds24_webhook( WP_REST_Request $r ) {
		$key = LU3G_Booking_Settings::secret( 'LU3G_BOOKING_BEDS24_WEBHOOK_KEY' );
		if ( '' === $key || ! hash_equals( $key, (string) $r->get_param( 'chiave' ) ) ) {
			return new WP_REST_Response( array( 'error' => 'non autorizzato' ), 403 );
		}
		// Segnale ricevuto: svuoto la cache, la disponibilità si rilegge dall'API alla prossima richiesta.
		LU3G_Booking_Channel_Beds24::flush_cache();
		LU3G_Booking_Log::add( 'Webhook Beds24 ricevuto: disponibilità da rileggere.' );
		return new WP_REST_Response( array( 'ok' => true ), 200 );
	}

	/* ---------- Utilità ---------- */

	private static function error( WP_Error $e, int $status = 400 ): WP_REST_Response {
		return new WP_REST_Response( array( 'errore' => $e->get_error_message(), 'codice' => $e->get_error_code() ), $status );
	}

	/** Limite semplice per IP (transient). */
	private static function rate_ok( string $bucket, int $max, int $window ): bool {
		$ip  = (string) ( $_SERVER['REMOTE_ADDR'] ?? '' );
		$key = 'lu3g_rl_' . $bucket . '_' . md5( $ip );
		$n   = (int) get_transient( $key );
		if ( $n >= $max ) {
			return false;
		}
		set_transient( $key, $n + 1, $window );
		return true;
	}
}
