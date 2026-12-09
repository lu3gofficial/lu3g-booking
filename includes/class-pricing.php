<?php
/**
 * Calcolo del prezzo. Sempre sul server: il browser mostra soltanto il risultato.
 * Importi in centesimi di euro.
 *
 * - Soggiorno: dal channel manager (tariffe gestite in Beds24).
 * - Tassa di soggiorno: secondo le impostazioni (non applicata, pagata sul posto, inclusa online).
 * - Da pagare ora: totale oppure acconto in percentuale (impostazione "payment_mode").
 */

defined( 'ABSPATH' ) || exit;

class LU3G_Booking_Pricing {

	public static function nights( string $arrival, string $departure ): int {
		$a = new DateTimeImmutable( $arrival, new DateTimeZone( 'UTC' ) );
		$d = new DateTimeImmutable( $departure, new DateTimeZone( 'UTC' ) );
		return max( 0, (int) $a->diff( $d )->format( '%a' ) );
	}

	/** Elenco delle notti (Y-m-d) dal giorno di arrivo al giorno prima della partenza. */
	public static function night_list( string $arrival, string $departure ): array {
		$out = array();
		$day = new DateTimeImmutable( $arrival, new DateTimeZone( 'UTC' ) );
		$end = new DateTimeImmutable( $departure, new DateTimeZone( 'UTC' ) );
		while ( $day < $end ) {
			$out[] = $day->format( 'Y-m-d' );
			$day   = $day->modify( '+1 day' );
		}
		return $out;
	}

	/**
	 * @return array|WP_Error  stay, tax, tax_onsite, total, due_now, balance, nights
	 */
	public static function quote( int $dimora_id, string $arrival, string $departure, int $guests ) {
		$stay = lu3g_booking_channel()->stay_price( $dimora_id, $arrival, $departure, $guests );
		if ( is_wp_error( $stay ) ) {
			return $stay;
		}
		$nights = self::nights( $arrival, $departure );
		$s      = LU3G_Booking_Settings::all();

		$tax_nights = ( $s['tax_max_nights'] > 0 ) ? min( $nights, (int) $s['tax_max_nights'] ) : $nights;
		$tax_amount = (int) round( (float) $s['tax_per_night'] * 100 ) * $tax_nights * $guests;

		$tax        = 'online' === $s['tax_mode'] ? $tax_amount : 0;
		$tax_onsite = 'onsite' === $s['tax_mode'] ? $tax_amount : 0;
		$total      = (int) $stay + $tax;

		$due_now = 'deposit' === $s['payment_mode']
			? (int) round( $total * (int) $s['deposit_percent'] / 100 )
			: $total;

		// Prova del flusso reale (dalla 0.6.1): un amministratore collegato paga 1 €, gli ospiti il prezzo vero.
		$test = self::admin_test();
		if ( $test ) {
			$due_now = min( 100, $total );
		}

		return array(
			'nights'     => $nights,
			'stay'       => (int) $stay,
			'tax'        => $tax,
			'tax_onsite' => $tax_onsite,
			'total'      => $total,
			'due_now'    => $due_now,
			'balance'    => $total - $due_now,
			'test'       => $test,
		);
	}

	/** true se è attiva la prova da 1 € e chi prenota è un amministratore collegato. */
	public static function admin_test(): bool {
		return (bool) LU3G_Booking_Settings::get( 'admin_test_payment' ) && current_user_can( 'manage_options' );
	}

	public static function format( int $cents ): string {
		return number_format( $cents / 100, 2, ',', '.' ) . ' €';
	}
}
