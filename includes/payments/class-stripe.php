<?php
/**
 * Stripe Checkout senza librerie PHP esterne.
 *
 * Due modalità:
 *   - incorporata (predefinita): il pagamento avviene dentro il modulo del sito (Embedded Checkout,
 *     con carta, Apple Pay, Google Pay e gli altri metodi attivi nel pannello Stripe). Serve la chiave pubblicabile.
 *   - ospitata: se manca la chiave pubblicabile, l'ospite va sulla pagina di Stripe e poi torna (comportamento 0.1).
 *
 * Costanti in wp-config.php (le inserisce una persona, mai in chat):
 *   LU3G_BOOKING_STRIPE_PUBLISHABLE     chiave pubblicabile (pk_test_… / pk_live_…), per il pagamento nel sito
 *   LU3G_BOOKING_STRIPE_SECRET          chiave segreta (sk_test_… in prova, sk_live_… in produzione)
 *   LU3G_BOOKING_STRIPE_WEBHOOK_SECRET  segreto di firma del webhook (whsec_…)
 *
 * Webhook da creare nel pannello Stripe verso  /wp-json/lu3g-booking/v1/webhook/stripe  con gli eventi:
 *   checkout.session.completed
 *   checkout.session.async_payment_succeeded
 *   checkout.session.async_payment_failed
 *   checkout.session.expired
 */

defined( 'ABSPATH' ) || exit;

class LU3G_Booking_Stripe {

	const API = 'https://api.stripe.com/v1';

	/** Versione dell'API fissata: i parametri usati qui non cambiano se l'account passa a versioni nuove. */
	const API_VERSION = '2024-06-20';

	public static function configured(): bool {
		return '' !== LU3G_Booking_Settings::secret( 'LU3G_BOOKING_STRIPE_SECRET' )
			&& '' !== LU3G_Booking_Settings::secret( 'LU3G_BOOKING_STRIPE_WEBHOOK_SECRET' );
	}

	/** Chiave pubblicabile, solo se coerente con la segreta (test con test, live con live). */
	public static function publishable_key(): string {
		$pk = LU3G_Booking_Settings::secret( 'LU3G_BOOKING_STRIPE_PUBLISHABLE' );
		if ( '' === $pk ) {
			return '';
		}
		$pk_test = str_starts_with( $pk, 'pk_test_' );
		return ( $pk_test === self::test_mode() ) ? $pk : '';
	}

	/** Pagamento dentro il sito (Embedded Checkout) se c'è una chiave pubblicabile valida. */
	public static function embedded(): bool {
		return '' !== self::publishable_key();
	}

	public static function test_mode(): bool {
		return str_starts_with( LU3G_Booking_Settings::secret( 'LU3G_BOOKING_STRIPE_SECRET' ), 'sk_test_' );
	}

	/**
	 * @return array|WP_Error  [ 'ref' => id sessione, 'url' => pagina di pagamento ] oppure, incorporato,
	 *                         [ 'ref' => id sessione, 'client_secret' => … ]
	 */
	public static function create_checkout( array $b, int $minutes ) {
		$title  = get_the_title( (int) $b['dimora_id'] );
		$result = LU3G_Booking_Settings::result_url( $b['token'] );
		$label  = 'deposit' === LU3G_Booking_Settings::get( 'payment_mode' ) && (int) $b['amount_due_now'] < (int) $b['amount_total']
			? 'Acconto soggiorno'
			: 'Soggiorno';

		$params = array(
			'mode'                                           => 'payment',
			'locale'                                         => 'auto',
			'customer_email'                                 => $b['email'],
			'client_reference_id'                            => (string) $b['id'],
			'expires_at'                                     => time() + max( 30, $minutes ) * MINUTE_IN_SECONDS,
			'success_url'                                    => add_query_arg( 'esito', 'ok', $result ),
			'cancel_url'                                     => add_query_arg( 'esito', 'annullato', $result ),
			'line_items[0][quantity]'                        => 1,
			'line_items[0][price_data][currency]'            => 'eur',
			'line_items[0][price_data][unit_amount]'         => (int) $b['amount_due_now'],
			'line_items[0][price_data][product_data][name]'  => sprintf( '%s %s, %s → %s', $label, $title, self::it_date( $b['arrival'] ), self::it_date( $b['departure'] ) ),
			'metadata[booking_token]'                        => $b['token'],
			'payment_intent_data[metadata][booking_token]'   => $b['token'],
		);
		$embedded = self::embedded();
		if ( $embedded ) {
			// Nel sito: niente pagine di annullamento, l'ospite torna indietro dal modulo (endpoint /annulla).
			unset( $params['success_url'], $params['cancel_url'] );
			$params['ui_mode']    = 'embedded';
			$params['return_url'] = add_query_arg( 'esito', 'ok', $result );
		}
		$res = self::request( 'POST', '/checkout/sessions', $params, 'lu3g-bk-checkout-' . $b['token'] );

		if ( is_wp_error( $res ) ) {
			return $res;
		}
		if ( $embedded ) {
			if ( empty( $res['id'] ) || empty( $res['client_secret'] ) ) {
				return new WP_Error( 'lu3g_stripe', 'Stripe non ha creato la sessione di pagamento.' );
			}
			return array( 'ref' => $res['id'], 'client_secret' => $res['client_secret'] );
		}
		if ( empty( $res['id'] ) || empty( $res['url'] ) ) {
			return new WP_Error( 'lu3g_stripe', 'Stripe non ha creato la sessione di pagamento.' );
		}
		return array( 'ref' => $res['id'], 'url' => $res['url'] );
	}

	/** Chiude la sessione di pagamento: dopo il rilascio delle date nessuno può più pagarla. */
	public static function expire_session( string $session_id ): void {
		$res = self::request( 'POST', '/checkout/sessions/' . rawurlencode( $session_id ) . '/expire' );
		if ( is_wp_error( $res ) ) {
			// Normale se la sessione è già scaduta o pagata: lo registriamo e basta.
			LU3G_Booking_Log::add( 'Stripe: sessione non chiusa (' . $res->get_error_message() . ').', null, 'warning' );
		}
	}

	/**
	 * La sessione di pagamento risulta già pagata (o completata)? null se Stripe non risponde.
	 * Serve a non liberare le date di chi ha appena pagato mentre il webhook è ancora in viaggio.
	 */
	public static function session_paid( string $session_id ): ?bool {
		$res = self::request( 'GET', '/checkout/sessions/' . rawurlencode( $session_id ) );
		if ( is_wp_error( $res ) ) {
			return null;
		}
		return 'complete' === ( $res['status'] ?? '' ) || 'paid' === ( $res['payment_status'] ?? '' );
	}

	/** Rimborso totale di un pagamento (payment_intent). */
	public static function refund( string $payment_intent ) {
		$res = self::request( 'POST', '/refunds', array( 'payment_intent' => $payment_intent ), 'lu3g-bk-refund-' . $payment_intent );
		return is_wp_error( $res ) ? $res : true;
	}

	/* ---------- Webhook ---------- */

	public static function handle_webhook( WP_REST_Request $request ): WP_REST_Response {
		$payload = $request->get_body();
		if ( ! self::verify_signature( $payload, (string) $request->get_header( 'stripe-signature' ) ) ) {
			return new WP_REST_Response( array( 'error' => 'firma non valida' ), 400 );
		}
		$event = json_decode( $payload, true );
		if ( empty( $event['id'] ) || empty( $event['type'] ) ) {
			return new WP_REST_Response( array( 'error' => 'evento non valido' ), 400 );
		}
		if ( ! LU3G_Booking_DB::claim_event( 'stripe', $event['id'] ) ) {
			return new WP_REST_Response( array( 'ok' => true, 'duplicato' => true ), 200 );
		}

		$session = $event['data']['object'] ?? array();
		$booking = ! empty( $session['id'] ) ? LU3G_Booking_Bookings::get_by_provider_ref( $session['id'] ) : null;
		if ( ! $booking ) {
			return new WP_REST_Response( array( 'ok' => true, 'ignorato' => true ), 200 );
		}

		switch ( $event['type'] ) {
			case 'checkout.session.completed':
			case 'checkout.session.async_payment_succeeded':
				if ( 'paid' === ( $session['payment_status'] ?? '' ) ) {
					LU3G_Booking_Bookings::mark_paid( $booking, (string) ( $session['payment_intent'] ?? '' ), (int) ( $session['amount_total'] ?? 0 ) );
				}
				break;
			case 'checkout.session.async_payment_failed':
				LU3G_Booking_Bookings::release( $booking, 'annullata', 'Pagamento Stripe fallito.' );
				break;
			case 'checkout.session.expired':
				LU3G_Booking_Bookings::release( $booking, 'scaduta', 'Sessione Stripe scaduta.' );
				break;
		}
		return new WP_REST_Response( array( 'ok' => true ), 200 );
	}

	/**
	 * Verifica la firma Stripe (header Stripe-Signature: t=…,v1=…), tolleranza 5 minuti.
	 */
	public static function verify_signature( string $payload, string $header ): bool {
		$secret = LU3G_Booking_Settings::secret( 'LU3G_BOOKING_STRIPE_WEBHOOK_SECRET' );
		if ( '' === $secret || '' === $header ) {
			return false;
		}
		$t   = null;
		$v1s = array();
		foreach ( explode( ',', $header ) as $part ) {
			$kv = explode( '=', trim( $part ), 2 );
			if ( 2 !== count( $kv ) ) {
				continue;
			}
			if ( 't' === $kv[0] ) {
				$t = $kv[1];
			} elseif ( 'v1' === $kv[0] ) {
				$v1s[] = $kv[1];
			}
		}
		if ( ! $t || ! ctype_digit( $t ) || abs( time() - (int) $t ) > 300 ) {
			return false;
		}
		$expected = hash_hmac( 'sha256', $t . '.' . $payload, $secret );
		foreach ( $v1s as $sig ) {
			if ( hash_equals( $expected, $sig ) ) {
				return true;
			}
		}
		return false;
	}

	/* ---------- Utilità ---------- */

	private static function request( string $method, string $path, array $params = array(), string $idempotency = '' ) {
		$headers = array(
			'Authorization'  => 'Bearer ' . LU3G_Booking_Settings::secret( 'LU3G_BOOKING_STRIPE_SECRET' ),
			'Stripe-Version' => self::API_VERSION,
		);
		if ( $idempotency ) {
			$headers['Idempotency-Key'] = $idempotency;
		}
		$r = wp_remote_request( self::API . $path, array(
			'method'  => $method,
			'timeout' => 20,
			'headers' => $headers,
			'body'    => $params,
		) );
		if ( is_wp_error( $r ) ) {
			LU3G_Booking_Log::error( 'Stripe: errore di rete: ' . $r->get_error_message() );
			return $r;
		}
		$code = (int) wp_remote_retrieve_response_code( $r );
		$data = json_decode( wp_remote_retrieve_body( $r ), true );
		if ( $code < 200 || $code >= 300 ) {
			$msg = $data['error']['message'] ?? ( 'HTTP ' . $code );
			LU3G_Booking_Log::error( 'Stripe: ' . $msg . ' su ' . $path );
			return new WP_Error( 'lu3g_stripe', 'Errore Stripe: ' . $msg );
		}
		return is_array( $data ) ? $data : array();
	}

	private static function it_date( string $ymd ): string {
		return wp_date( 'j/n/Y', strtotime( $ymd . ' 12:00:00' ) );
	}
}
