<?php
/**
 * PayPal Checkout (Orders API v2) senza librerie esterne.
 *
 * Costanti in wp-config.php (le inserisce una persona, mai in chat):
 *   LU3G_BOOKING_PAYPAL_ENV         "sandbox" (prove) oppure "live"
 *   LU3G_BOOKING_PAYPAL_CLIENT_ID   Client ID dell'app REST PayPal
 *   LU3G_BOOKING_PAYPAL_SECRET      Secret dell'app REST PayPal
 *   LU3G_BOOKING_PAYPAL_WEBHOOK_ID  ID del webhook creato nell'app, verso /wp-json/lu3g-booking/v1/webhook/paypal
 *                           con gli eventi PAYMENT.CAPTURE.COMPLETED, PAYMENT.CAPTURE.DENIED
 *
 * Flusso: il sito crea l'ordine → il cliente approva su PayPal → torna su /paypal/ritorno →
 * il sito controlla che le date siano ancora bloccate e SOLO ALLORA cattura il pagamento.
 * Se il blocco è scaduto e le date sono state prese, non cattura: nessun addebito, nessun rimborso.
 * La conferma arriva dalla risposta di cattura e, in ogni caso, dal webhook PAYMENT.CAPTURE.COMPLETED
 * (l'elaborazione è idempotente: il secondo dei due non fa nulla).
 */

defined( 'ABSPATH' ) || exit;

class LU3G_Booking_PayPal {

	const TOKEN_CACHE = 'lu3g_booking_paypal_token';

	public static function configured(): bool {
		return '' !== LU3G_Booking_Settings::secret( 'LU3G_BOOKING_PAYPAL_CLIENT_ID' )
			&& '' !== LU3G_Booking_Settings::secret( 'LU3G_BOOKING_PAYPAL_SECRET' )
			&& '' !== LU3G_Booking_Settings::secret( 'LU3G_BOOKING_PAYPAL_WEBHOOK_ID' );
	}

	private static function api(): string {
		return 'live' === LU3G_Booking_Settings::secret( 'LU3G_BOOKING_PAYPAL_ENV' )
			? 'https://api-m.paypal.com'
			: 'https://api-m.sandbox.paypal.com';
	}

	/**
	 * @return array|WP_Error  [ 'ref' => id ordine, 'url' => pagina di approvazione PayPal ]
	 */
	public static function create_order( array $b ) {
		$title = get_the_title( (int) $b['dimora_id'] );
		$res   = self::request( 'POST', '/v2/checkout/orders', array(
			'intent'         => 'CAPTURE',
			'purchase_units' => array( array(
				'reference_id' => $b['token'],
				'custom_id'    => $b['token'],
				'description'  => mb_substr( sprintf( 'Soggiorno %s, %s → %s', $title, $b['arrival'], $b['departure'] ), 0, 127 ),
				'amount'       => array(
					'currency_code' => 'EUR',
					'value'         => number_format( (int) $b['amount_due_now'] / 100, 2, '.', '' ),
				),
			) ),
			'payment_source' => array( 'paypal' => array( 'experience_context' => array(
				'brand_name'          => LU3G_Booking_Settings::brand(),
				'locale'              => 'it-IT',
				'shipping_preference' => 'NO_SHIPPING',
				'user_action'         => 'PAY_NOW',
				'return_url'          => add_query_arg( 'b', $b['token'], rest_url( 'lu3g-booking/v1/paypal/ritorno' ) ),
				'cancel_url'          => add_query_arg( 'b', $b['token'], rest_url( 'lu3g-booking/v1/paypal/annulla' ) ),
			) ) ),
		), 'lu3g-bk-order-' . $b['token'] );

		if ( is_wp_error( $res ) ) {
			return $res;
		}
		$url = '';
		foreach ( (array) ( $res['links'] ?? array() ) as $link ) {
			if ( in_array( $link['rel'] ?? '', array( 'payer-action', 'approve' ), true ) ) {
				$url = $link['href'];
			}
		}
		if ( empty( $res['id'] ) || '' === $url ) {
			return new WP_Error( 'lu3g_paypal', 'PayPal non ha creato l\'ordine.' );
		}
		return array( 'ref' => $res['id'], 'url' => $url );
	}

	/** Ritorno dal sito PayPal dopo l'approvazione: controlla il blocco e cattura. */
	public static function handle_return( WP_REST_Request $request ) {
		$booking = LU3G_Booking_Bookings::get_by_token( (string) $request->get_param( 'b' ) );
		if ( ! $booking ) {
			return self::redirect( home_url( '/' ) );
		}
		$result = LU3G_Booking_Settings::result_url( $booking['token'] );

		if ( in_array( $booking['status'], array( 'pagata', 'confermata' ), true ) ) {
			return self::redirect( add_query_arg( 'esito', 'ok', $result ) );
		}
		// Blocco scaduto: si cattura solo se le date sono ancora libere (il controllo lo fa mark_paid
		// dopo la cattura); se sono occupate non si cattura affatto.
		if ( 'hold' !== $booking['status'] ) {
			$free = lu3g_booking_channel()->is_available( (int) $booking['dimora_id'], $booking['arrival'], $booking['departure'] );
			if ( true !== $free ) {
				return self::redirect( add_query_arg( 'esito', 'scaduto', $result ) );
			}
		}

		$res = self::request( 'POST', '/v2/checkout/orders/' . rawurlencode( $booking['provider_ref'] ) . '/capture', null, 'lu3g-bk-capture-' . $booking['token'] );
		if ( is_wp_error( $res ) ) {
			return self::redirect( add_query_arg( 'esito', 'errore', $result ) );
		}
		$capture = $res['purchase_units'][0]['payments']['captures'][0] ?? array();
		if ( 'COMPLETED' === ( $capture['status'] ?? '' ) ) {
			$cents = (int) round( (float) ( $capture['amount']['value'] ?? 0 ) * 100 );
			LU3G_Booking_Bookings::mark_paid( $booking, (string) $capture['id'], $cents );
			return self::redirect( add_query_arg( 'esito', 'ok', $result ) );
		}
		// PENDING (es. verifica PayPal in corso): la conferma arriverà dal webhook.
		LU3G_Booking_Log::add( 'PayPal: cattura in stato ' . ( $capture['status'] ?? 'sconosciuto' ) . ', in attesa del webhook.', (int) $booking['id'], 'warning' );
		return self::redirect( add_query_arg( 'esito', 'in-verifica', $result ) );
	}

	public static function handle_cancel( WP_REST_Request $request ) {
		$booking = LU3G_Booking_Bookings::get_by_token( (string) $request->get_param( 'b' ) );
		if ( ! $booking ) {
			return self::redirect( home_url( '/' ) );
		}
		LU3G_Booking_Bookings::release( $booking, 'annullata', 'Pagamento PayPal annullato dal cliente.' );
		return self::redirect( add_query_arg( 'esito', 'annullato', LU3G_Booking_Settings::result_url( $booking['token'] ) ) );
	}

	public static function refund( string $capture_id ) {
		$res = self::request( 'POST', '/v2/payments/captures/' . rawurlencode( $capture_id ) . '/refund', new stdClass(), 'lu3g-bk-refund-' . $capture_id );
		return is_wp_error( $res ) ? $res : true;
	}

	/* ---------- Webhook ---------- */

	public static function handle_webhook( WP_REST_Request $request ): WP_REST_Response {
		$event = json_decode( $request->get_body(), true );
		if ( empty( $event['id'] ) || ! self::verify( $request, $event ) ) {
			return new WP_REST_Response( array( 'error' => 'firma non valida' ), 400 );
		}
		if ( ! LU3G_Booking_DB::claim_event( 'paypal', $event['id'] ) ) {
			return new WP_REST_Response( array( 'ok' => true, 'duplicato' => true ), 200 );
		}
		$resource = $event['resource'] ?? array();
		$token    = (string) ( $resource['custom_id'] ?? '' );
		$booking  = $token ? LU3G_Booking_Bookings::get_by_token( $token ) : null;
		if ( ! $booking ) {
			return new WP_REST_Response( array( 'ok' => true, 'ignorato' => true ), 200 );
		}
		switch ( $event['event_type'] ?? '' ) {
			case 'PAYMENT.CAPTURE.COMPLETED':
				$cents = (int) round( (float) ( $resource['amount']['value'] ?? 0 ) * 100 );
				LU3G_Booking_Bookings::mark_paid( $booking, (string) ( $resource['id'] ?? '' ), $cents );
				break;
			case 'PAYMENT.CAPTURE.DENIED':
				LU3G_Booking_Bookings::release( $booking, 'annullata', 'Pagamento PayPal rifiutato.' );
				break;
		}
		return new WP_REST_Response( array( 'ok' => true ), 200 );
	}

	/** Verifica la firma chiedendo a PayPal (verify-webhook-signature). */
	private static function verify( WP_REST_Request $request, array $event ): bool {
		$res = self::request( 'POST', '/v1/notifications/verify-webhook-signature', array(
			'auth_algo'         => (string) $request->get_header( 'paypal-auth-algo' ),
			'cert_url'          => (string) $request->get_header( 'paypal-cert-url' ),
			'transmission_id'   => (string) $request->get_header( 'paypal-transmission-id' ),
			'transmission_sig'  => (string) $request->get_header( 'paypal-transmission-sig' ),
			'transmission_time' => (string) $request->get_header( 'paypal-transmission-time' ),
			'webhook_id'        => LU3G_Booking_Settings::secret( 'LU3G_BOOKING_PAYPAL_WEBHOOK_ID' ),
			'webhook_event'     => $event,
		) );
		return ! is_wp_error( $res ) && 'SUCCESS' === ( $res['verification_status'] ?? '' );
	}

	/* ---------- Utilità ---------- */

	private static function token() {
		$cached = get_transient( self::TOKEN_CACHE );
		if ( $cached ) {
			return $cached;
		}
		$r = wp_remote_post( self::api() . '/v1/oauth2/token', array(
			'timeout' => 20,
			'headers' => array(
				'Authorization' => 'Basic ' . base64_encode( LU3G_Booking_Settings::secret( 'LU3G_BOOKING_PAYPAL_CLIENT_ID' ) . ':' . LU3G_Booking_Settings::secret( 'LU3G_BOOKING_PAYPAL_SECRET' ) ),
			),
			'body'    => array( 'grant_type' => 'client_credentials' ),
		) );
		if ( is_wp_error( $r ) ) {
			return $r;
		}
		$data = json_decode( wp_remote_retrieve_body( $r ), true );
		if ( empty( $data['access_token'] ) ) {
			LU3G_Booking_Log::error( 'PayPal: accesso non riuscito (HTTP ' . wp_remote_retrieve_response_code( $r ) . ').' );
			return new WP_Error( 'lu3g_paypal_auth', 'Accesso a PayPal non riuscito.' );
		}
		set_transient( self::TOKEN_CACHE, $data['access_token'], max( 60, (int) ( $data['expires_in'] ?? 3600 ) - 300 ) );
		return $data['access_token'];
	}

	private static function request( string $method, string $path, $body = null, string $request_id = '' ) {
		$token = self::token();
		if ( is_wp_error( $token ) ) {
			return $token;
		}
		$headers = array(
			'Authorization' => 'Bearer ' . $token,
			'Content-Type'  => 'application/json',
			'Prefer'        => 'return=representation',
		);
		if ( $request_id ) {
			$headers['PayPal-Request-Id'] = $request_id;
		}
		$args = array( 'method' => $method, 'timeout' => 25, 'headers' => $headers );
		if ( null !== $body ) {
			$args['body'] = wp_json_encode( $body );
		}
		$r = wp_remote_request( self::api() . $path, $args );
		if ( is_wp_error( $r ) ) {
			LU3G_Booking_Log::error( 'PayPal: errore di rete: ' . $r->get_error_message() );
			return $r;
		}
		$code = (int) wp_remote_retrieve_response_code( $r );
		$data = json_decode( wp_remote_retrieve_body( $r ), true );
		if ( $code < 200 || $code >= 300 ) {
			$msg = $data['message'] ?? ( 'HTTP ' . $code );
			LU3G_Booking_Log::error( 'PayPal: ' . $msg . ' su ' . $path );
			return new WP_Error( 'lu3g_paypal', 'Errore PayPal: ' . $msg );
		}
		return is_array( $data ) ? $data : array();
	}

	private static function redirect( string $url ): WP_REST_Response {
		$r = new WP_REST_Response( null, 302 );
		$r->header( 'Location', esc_url_raw( $url ) );
		return $r;
	}
}
