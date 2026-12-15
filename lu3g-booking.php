<?php
/**
 * Plugin Name: LU3G Booking
 * Plugin URI:  https://github.com/lu3gofficial/lu3g-booking
 * Description: Prenotazione e pagamento online per case vacanza e strutture ricettive. Calendario con disponibilità dal channel manager (Beds24), blocco delle date durante il pagamento, conferma tramite webhook Stripe e PayPal. Calendario nel pannello per bloccare e sbloccare le date in Beds24.
 * Version:     0.10.10
 * Author:      LU3G Agenzia Web
 * Author URI:  https://lu3g.it
 * License:     GPL-2.0-or-later
 * Text Domain: lu3g-booking
 * Domain Path: /languages
 * Requires PHP: 8.0
 * Requires at least: 6.4
 * Update URI:  https://github.com/lu3gofficial/lu3g-booking
 *
 * Le chiavi (Stripe, PayPal, Beds24) NON stanno qui né nelle impostazioni:
 * vanno definite come costanti in wp-config.php da una persona. Vedi README.md.
 */

defined( 'ABSPATH' ) || exit;

define( 'LU3G_BOOKING_VERSION', '0.10.10' );
define( 'LU3G_BOOKING_FILE', __FILE__ );
define( 'LU3G_BOOKING_DIR', plugin_dir_path( __FILE__ ) );
define( 'LU3G_BOOKING_PATH', LU3G_BOOKING_DIR ); // nome standard dei plugin LU3G
define( 'LU3G_BOOKING_URL', plugin_dir_url( __FILE__ ) );

require_once LU3G_BOOKING_DIR . 'includes/class-updater.php';
LU3G_Booking_Updater::init( __FILE__ ); // aggiornamenti dalle release GitHub (anche da LU3G Hub)

require_once LU3G_BOOKING_DIR . 'includes/class-db.php';
require_once LU3G_BOOKING_DIR . 'includes/class-settings.php';
require_once LU3G_BOOKING_DIR . 'includes/class-log.php';
require_once LU3G_BOOKING_DIR . 'includes/channel/interface-channel.php';
require_once LU3G_BOOKING_DIR . 'includes/channel/class-channel-beds24.php';
require_once LU3G_BOOKING_DIR . 'includes/channel/class-channel-locale.php';
require_once LU3G_BOOKING_DIR . 'includes/payments/class-stripe.php';
require_once LU3G_BOOKING_DIR . 'includes/payments/class-paypal.php';
require_once LU3G_BOOKING_DIR . 'includes/class-pricing.php';
require_once LU3G_BOOKING_DIR . 'includes/class-bookings.php';
require_once LU3G_BOOKING_DIR . 'includes/class-emails.php';
require_once LU3G_BOOKING_DIR . 'includes/class-rest.php';
require_once LU3G_BOOKING_DIR . 'includes/class-cron.php';
require_once LU3G_BOOKING_DIR . 'includes/class-frontend.php';
require_once LU3G_BOOKING_DIR . 'includes/class-wizard.php';
require_once LU3G_BOOKING_DIR . 'includes/class-admin.php';
require_once LU3G_BOOKING_DIR . 'includes/class-calendar.php';
require_once LU3G_BOOKING_DIR . 'includes/class-dashboard.php';

register_activation_hook( __FILE__, array( 'LU3G_Booking_DB', 'install' ) );
register_activation_hook( __FILE__, array( 'LU3G_Booking_Cron', 'schedule' ) );
register_deactivation_hook( __FILE__, array( 'LU3G_Booking_Cron', 'unschedule' ) );

add_action( 'plugins_loaded', function () {
	load_plugin_textdomain( 'lu3g-booking', false, dirname( plugin_basename( __FILE__ ) ) . '/languages' );
	LU3G_Booking_DB::maybe_upgrade();
	LU3G_Booking_Settings::init();
	LU3G_Booking_REST::init();
	LU3G_Booking_Cron::init();
	LU3G_Booking_Frontend::init();
	LU3G_Booking_Admin::init();
	LU3G_Booking_Calendar::init();
	LU3G_Booking_Dashboard::init();
} );

/**
 * Restituisce il channel manager attivo.
 * "beds24" in produzione; "locale" solo per prove senza account (nessuna sincronizzazione con le OTA).
 */
function lu3g_booking_channel(): LU3G_Booking_Channel {
	static $channel = null;
	if ( null === $channel ) {
		$channel = ( 'beds24' === LU3G_Booking_Settings::get( 'channel' ) )
			? new LU3G_Booking_Channel_Beds24()
			: new LU3G_Booking_Channel_Locale();
	}
	return $channel;
}
