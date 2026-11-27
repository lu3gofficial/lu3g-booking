<?php
/**
 * Eliminazione del plugin (Plugin → Elimina): toglie impostazioni, cache e cron.
 *
 * Le tabelle delle prenotazioni (wp_lu3g_bk_*) restano di proposito: sono dati di clienti e pagamenti
 * che servono anche dopo (contabilità, contestazioni). Per toglierle anche quelle, in wp-config.php
 *   define( 'LU3G_BOOKING_UNINSTALL_DATA', true );
 * prima di eliminare il plugin.
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

delete_option( 'lu3g_booking_settings' );
delete_site_transient( 'lu3g_booking_release' );
delete_transient( 'lu3g_booking_paypal_token' );
wp_clear_scheduled_hook( 'lu3g_booking_tick' );

if ( defined( 'LU3G_BOOKING_UNINSTALL_DATA' ) && LU3G_BOOKING_UNINSTALL_DATA ) {
	global $wpdb;
	foreach ( array( 'hold_nights', 'events', 'log', 'bookings' ) as $t ) {
		$wpdb->query( 'DROP TABLE IF EXISTS ' . $wpdb->prefix . 'lu3g_bk_' . $t ); // phpcs:ignore WordPress.DB
	}
	delete_option( 'lu3g_booking_db_version' );
}
