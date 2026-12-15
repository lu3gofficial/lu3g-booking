<?php
/**
 * Controllo a tempo, ogni minuto: rilascia gli hold scaduti e riprova le conferme in sospeso.
 *
 * WP-Cron parte solo quando qualcuno visita il sito: su un sito con poche visite non basta.
 * In produzione va aggiunto un cron vero sul server (vedi README) e in wp-config.php
 * define( 'DISABLE_WP_CRON', true );
 */

defined( 'ABSPATH' ) || exit;

class LU3G_Booking_Cron {

	const HOOK      = 'lu3g_booking_tick';
	const SYNC_HOOK = 'lu3g_booking_autosync'; // rinvio orario a Beds24 → Airbnb e Booking.com (0.10.7)

	public static function init(): void {
		add_filter( 'cron_schedules', array( __CLASS__, 'interval' ) );
		add_action( self::HOOK, array( 'LU3G_Booking_Bookings', 'tick' ) );
		if ( ! wp_next_scheduled( self::HOOK ) || ! wp_next_scheduled( self::SYNC_HOOK ) ) {
			self::schedule();
		}
	}

	public static function interval( array $schedules ): array {
		$schedules['lu3g_booking_minute'] = array( 'interval' => 60, 'display' => 'Ogni minuto (LU3G Booking)' );
		return $schedules;
	}

	public static function schedule(): void {
		add_filter( 'cron_schedules', array( __CLASS__, 'interval' ) );
		if ( ! wp_next_scheduled( self::HOOK ) ) {
			wp_schedule_event( time() + 60, 'lu3g_booking_minute', self::HOOK );
		}
		if ( ! wp_next_scheduled( self::SYNC_HOOK ) ) {
			wp_schedule_event( time() + 5 * MINUTE_IN_SECONDS, 'hourly', self::SYNC_HOOK );
		}
	}

	public static function unschedule(): void {
		wp_clear_scheduled_hook( self::HOOK );
		wp_clear_scheduled_hook( self::SYNC_HOOK );
	}
}
