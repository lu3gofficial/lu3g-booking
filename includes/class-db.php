<?php
/**
 * Tabelle del plugin.
 *
 * - lu3g_bk_bookings:    una riga per prenotazione (anche gli hold e quelli scaduti, per storico).
 * - lu3g_bk_hold_nights: una riga per notte occupata da un hold o da una prenotazione del sito.
 *                   Il vincolo UNIQUE (dimora_id, night) impedisce a due richieste simultanee
 *                   di bloccare la stessa notte: il database ne accetta una sola.
 * - lu3g_bk_events:      id degli eventi webhook già elaborati (ogni evento si elabora una volta sola).
 * - lu3g_bk_log:         registro delle operazioni, utile per capire cosa è successo.
 */

defined( 'ABSPATH' ) || exit;

class LU3G_Booking_DB {

	const DB_VERSION = '2'; // 2: colonna trashed_at per il cestino (0.10.8)

	public static function table( string $name ): string {
		global $wpdb;
		return $wpdb->prefix . 'lu3g_bk_' . $name;
	}

	public static function install(): void {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$charset = $wpdb->get_charset_collate();

		$bookings = self::table( 'bookings' );
		$nights   = self::table( 'hold_nights' );
		$events   = self::table( 'events' );
		$log      = self::table( 'log' );

		// Nota: dbDelta vuole due spazi dopo PRIMARY KEY e una definizione per riga.
		dbDelta( "CREATE TABLE {$bookings} (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			token CHAR(32) NOT NULL,
			dimora_id BIGINT UNSIGNED NOT NULL,
			arrival DATE NOT NULL,
			departure DATE NOT NULL,
			guests SMALLINT UNSIGNED NOT NULL DEFAULT 1,
			first_name VARCHAR(100) NOT NULL DEFAULT '',
			last_name VARCHAR(100) NOT NULL DEFAULT '',
			email VARCHAR(190) NOT NULL DEFAULT '',
			phone VARCHAR(50) NOT NULL DEFAULT '',
			notes TEXT NULL,
			currency CHAR(3) NOT NULL DEFAULT 'EUR',
			amount_stay INT UNSIGNED NOT NULL DEFAULT 0,
			amount_tax INT UNSIGNED NOT NULL DEFAULT 0,
			amount_total INT UNSIGNED NOT NULL DEFAULT 0,
			amount_due_now INT UNSIGNED NOT NULL DEFAULT 0,
			amount_paid INT UNSIGNED NOT NULL DEFAULT 0,
			status VARCHAR(20) NOT NULL DEFAULT 'hold',
			provider VARCHAR(10) NOT NULL DEFAULT '',
			provider_ref VARCHAR(100) NOT NULL DEFAULT '',
			payment_ref VARCHAR(100) NOT NULL DEFAULT '',
			channel_ref VARCHAR(50) NOT NULL DEFAULT '',
			hold_expires_at DATETIME NULL,
			trashed_at DATETIME NULL,
			created_at DATETIME NOT NULL,
			updated_at DATETIME NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY token (token),
			KEY status_expires (status, hold_expires_at),
			KEY provider_ref (provider_ref)
		) {$charset};" );

		dbDelta( "CREATE TABLE {$nights} (
			dimora_id BIGINT UNSIGNED NOT NULL,
			night DATE NOT NULL,
			booking_id BIGINT UNSIGNED NOT NULL,
			PRIMARY KEY  (dimora_id, night),
			KEY booking_id (booking_id)
		) {$charset};" );

		dbDelta( "CREATE TABLE {$events} (
			provider VARCHAR(10) NOT NULL,
			event_id VARCHAR(100) NOT NULL,
			received_at DATETIME NOT NULL,
			PRIMARY KEY  (provider, event_id)
		) {$charset};" );

		dbDelta( "CREATE TABLE {$log} (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			booking_id BIGINT UNSIGNED NULL,
			level VARCHAR(10) NOT NULL DEFAULT 'info',
			message TEXT NOT NULL,
			created_at DATETIME NOT NULL,
			PRIMARY KEY  (id),
			KEY booking_id (booking_id)
		) {$charset};" );

		update_option( 'lu3g_booking_db_version', self::DB_VERSION );
	}

	public static function maybe_upgrade(): void {
		if ( get_option( 'lu3g_booking_db_version' ) !== self::DB_VERSION ) {
			self::install();
		}
	}

	/**
	 * Registra un evento webhook. Restituisce false se era già stato elaborato.
	 */
	public static function claim_event( string $provider, string $event_id ): bool {
		global $wpdb;
		$inserted = $wpdb->query( $wpdb->prepare(
			'INSERT IGNORE INTO ' . self::table( 'events' ) . ' (provider, event_id, received_at) VALUES (%s, %s, %s)',
			$provider,
			$event_id,
			current_time( 'mysql', true )
		) );
		return 1 === (int) $inserted;
	}
}
