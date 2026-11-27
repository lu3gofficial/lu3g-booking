<?php
/**
 * Registro operazioni (tabella lu3g_bk_log). Non scrive mai chiavi o dati di pagamento.
 */

defined( 'ABSPATH' ) || exit;

class LU3G_Booking_Log {

	public static function add( string $message, ?int $booking_id = null, string $level = 'info' ): void {
		global $wpdb;
		$wpdb->insert(
			LU3G_Booking_DB::table( 'log' ),
			array(
				'booking_id' => $booking_id,
				'level'      => $level,
				'message'    => mb_substr( $message, 0, 2000 ),
				'created_at' => current_time( 'mysql', true ),
			)
		);
	}

	public static function error( string $message, ?int $booking_id = null ): void {
		self::add( $message, $booking_id, 'error' );
	}
}
