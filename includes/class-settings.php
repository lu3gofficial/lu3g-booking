<?php
/**
 * Impostazioni del plugin (opzione "lu3g_booking_settings") e accesso alle chiavi.
 *
 * Le impostazioni si modificano in wp-admin → LU3G Booking → Impostazioni.
 * Le chiavi segrete si leggono SOLO da costanti in wp-config.php (o variabili d'ambiente),
 * mai dal database: così non finiscono in backup, export o schermate.
 *
 * Gli alloggi sono un tipo di contenuto qualsiasi (impostazione "post_type").
 * I nomi dei campi personalizzati sono configurabili, così il plugin funziona su siti diversi:
 *   meta_room    ID della camera nel channel manager (Beds24)
 *   meta_guests  numero massimo di ospiti
 *   meta_price   prezzo a notte in euro, usato SOLO con il channel "locale" (prove)
 *   meta_unavailable  interruttore "non disponibile": se attivo l'alloggio non si prenota (con WPML vale anche quello dell'originale)
 */

defined( 'ABSPATH' ) || exit;

class LU3G_Booking_Settings {

	const OPTION = 'lu3g_booking_settings';

	/** Valori predefiniti. */
	public static function defaults(): array {
		return array(
			'channel'             => 'locale',      // locale | beds24
			'post_type'           => 'dimore',      // slug del tipo di contenuto degli alloggi
			'meta_room'           => 'pm_beds24_room_id',
			'meta_guests'         => 'pm_ospiti_max',
			'meta_price'          => 'pm_prezzo_notte',
			'meta_unavailable'    => 'pm_non_disponibile',
			'brand_name'          => '',            // vuoto = nome del sito
			'hold_minutes'        => 30,            // Stripe Checkout non accetta meno di 30
			'payment_mode'        => 'full',        // full | deposit
			'deposit_percent'     => 30,
			'tax_mode'            => 'onsite',      // none | onsite | online
			'tax_per_night'       => 0,             // euro per ospite per notte
			'tax_max_nights'      => 0,             // 0 = nessun limite
			'min_nights'          => 1,
			'max_days_ahead'      => 540,
			'currency'            => 'EUR',
			'stripe_enabled'      => 1,
			'paypal_enabled'      => 0,
			'manager_email'       => get_option( 'admin_email' ),
			'result_page_id'      => 0,             // pagina con lo shortcode [lu3g_booking_result]
			'privacy_url'         => '',
			'privacy_holder'      => '',
			'contact_url'         => '',            // pagina "Scrivici" mostrata negli errori del modulo (vuoto = nessun link)
			'layout'              => 'wizard',      // wizard (procedura guidata in 4 passi) | classic (modulo su una pagina)
			// Dashboard nel sito (0.9.0): per amministratori ed editori il pulsante del menu porta alla dashboard
			'dashboard_menu'      => 1,
			'dashboard_selector'  => '[data-elementor-type="header"] a[href*="disponibilit"], [data-elementor-type="header"] a[href*="availability"], .site-header a[href*="disponibilit"], a.lu3g-mm__cta',
			// Aspetto del modulo (si possono anche sovrascrivere le variabili CSS --lu3g-bk-*).
			'color_accent'        => '#292824',     // inchiostro: con il bianco sopra contrasto 15:1
			'color_text'          => '#2b2b27',
			'color_bg'            => '#ffffff',
			'radius'              => 0,
			'font_heading'        => '',            // font dei titoli del modulo (vuoto = quello del tema)
			// Stati Beds24: DA VERIFICARE con l'account di prova (vedi README).
			'beds24_status_hold'      => 'request',
			'beds24_status_confirmed' => 'confirmed',
			'beds24_status_cancelled' => 'cancelled',
			'beds24_referer'          => '',        // vuoto = "Sito " + nome
		);
	}

	public static function init(): void {
		add_action( 'admin_init', array( __CLASS__, 'register' ) );
	}

	public static function all(): array {
		$saved = get_option( self::OPTION, array() );
		$all   = array_merge( self::defaults(), is_array( $saved ) ? $saved : array() );
		if ( '' === $all['beds24_referer'] ) {
			$all['beds24_referer'] = 'Sito ' . self::brand();
		}
		return $all;
	}

	public static function get( string $key ) {
		$all = self::all();
		return $all[ $key ] ?? null;
	}

	/**
	 * L'alloggio è segnato "non disponibile"? Legge il campo dell'alloggio e, con WPML,
	 * anche quello della versione nella lingua principale (l'interruttore si attiva una volta sola).
	 */
	public static function unavailable( int $id ): bool {
		$key = self::meta( 'unavailable' );
		if ( ! $id || '' === $key ) {
			return false;
		}
		$ids  = array( $id );
		$orig = apply_filters( 'wpml_object_id', $id, get_post_type( $id ), true, apply_filters( 'wpml_default_language', null ) );
		if ( $orig ) {
			$ids[] = (int) $orig;
		}
		foreach ( array_unique( $ids ) as $i ) {
			$v = strtolower( trim( (string) get_post_meta( $i, $key, true ) ) );
			if ( in_array( $v, array( '1', 'true', 'yes', 'on' ), true ) ) {
				return true;
			}
		}
		return false;
	}

	/** Nome del campo personalizzato: room | guests | price | unavailable. */
	public static function meta( string $which ): string {
		return (string) self::get( 'meta_' . $which );
	}

	/** Nome della struttura usato in email e pagamenti. */
	public static function brand(): string {
		$saved = get_option( self::OPTION, array() );
		$name  = is_array( $saved ) ? trim( (string) ( $saved['brand_name'] ?? '' ) ) : '';
		return '' !== $name ? $name : wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES );
	}

	/**
	 * Legge una chiave segreta da costante o variabile d'ambiente. Mai dal database.
	 */
	public static function secret( string $name ): string {
		if ( defined( $name ) ) {
			return (string) constant( $name );
		}
		$env = getenv( $name );
		return false === $env ? '' : (string) $env;
	}

	public static function register(): void {
		register_setting( 'lu3g_booking', self::OPTION, array(
			'type'              => 'array',
			'sanitize_callback' => array( __CLASS__, 'sanitize' ),
		) );
	}

	/**
	 * Il modulo delle impostazioni è diviso in schede: ogni scheda invia solo i suoi campi,
	 * quindi si parte dai valori salvati e si sovrascrivono solo quelli ricevuti.
	 * Le caselle di spunta di una scheda arrivano con un campo nascosto "_tab".
	 */
	public static function sanitize( $input ): array {
		$d   = self::defaults();
		$in  = is_array( $input ) ? $input : array();
		$old = get_option( self::OPTION, array() );
		$out = array_merge( $d, is_array( $old ) ? $old : array() );
		$has = static function ( string $k ) use ( $in ): bool {
			return array_key_exists( $k, $in );
		};

		if ( $has( 'channel' ) ) {
			$out['channel'] = in_array( $in['channel'], array( 'locale', 'beds24' ), true ) ? $in['channel'] : $d['channel'];
		}
		foreach ( array( 'post_type', 'meta_room', 'meta_guests', 'meta_price', 'meta_unavailable' ) as $k ) {
			if ( $has( $k ) ) {
				$out[ $k ] = sanitize_key( $in[ $k ] ) ?: $d[ $k ];
			}
		}
		if ( $has( 'layout' ) ) {
			$out['layout'] = in_array( $in['layout'], array( 'wizard', 'classic' ), true ) ? $in['layout'] : 'wizard';
		}
		if ( $has( 'contact_url' ) ) {
			$out['contact_url'] = esc_url_raw( (string) $in['contact_url'] );
		}
		if ( $has( 'font_heading' ) ) {
			// solo il nome della famiglia: niente virgolette, punti e virgola o parentesi nel CSS
			$out['font_heading'] = trim( preg_replace( '/[^\p{L}\p{N} \-]/u', '', sanitize_text_field( $in['font_heading'] ) ) );
		}
		if ( $has( 'brand_name' ) ) {
			$out['brand_name'] = sanitize_text_field( $in['brand_name'] );
		}
		$ints = array(
			'hold_minutes'    => array( 30, 120 ),
			'deposit_percent' => array( 1, 100 ),
			'tax_max_nights'  => array( 0, 365 ),
			'min_nights'      => array( 1, 60 ),
			'max_days_ahead'  => array( 30, 730 ),
			'radius'          => array( 0, 40 ),
		);
		foreach ( $ints as $k => $range ) {
			if ( $has( $k ) ) {
				$out[ $k ] = max( $range[0], min( $range[1], (int) $in[ $k ] ) );
			}
		}
		if ( $has( 'payment_mode' ) ) {
			$out['payment_mode'] = in_array( $in['payment_mode'], array( 'full', 'deposit' ), true ) ? $in['payment_mode'] : 'full';
		}
		if ( $has( 'tax_mode' ) ) {
			$out['tax_mode'] = in_array( $in['tax_mode'], array( 'none', 'onsite', 'online' ), true ) ? $in['tax_mode'] : 'onsite';
		}
		if ( $has( 'tax_per_night' ) ) {
			$out['tax_per_night'] = max( 0, round( (float) str_replace( ',', '.', (string) $in['tax_per_night'] ), 2 ) );
		}
		if ( 'generale' === ( $in['_tab'] ?? '' ) ) {
			$out['dashboard_menu'] = empty( $in['dashboard_menu'] ) ? 0 : 1;
		}
		if ( $has( 'dashboard_selector' ) ) {
			// un selettore CSS: niente tag, graffe, punti e virgola o barre rovesciate
			$out['dashboard_selector'] = trim( str_replace( array( '<', '{', '}', ';', '\\' ), '', sanitize_text_field( (string) $in['dashboard_selector'] ) ) );
		}
		if ( 'pagamenti' === ( $in['_tab'] ?? '' ) ) {
			$out['stripe_enabled'] = empty( $in['stripe_enabled'] ) ? 0 : 1;
			$out['paypal_enabled'] = empty( $in['paypal_enabled'] ) ? 0 : 1;
		}
		if ( $has( 'manager_email' ) ) {
			$out['manager_email'] = sanitize_email( $in['manager_email'] ) ?: $d['manager_email'];
		}
		if ( $has( 'result_page_id' ) ) {
			$out['result_page_id'] = absint( $in['result_page_id'] );
		}
		if ( $has( 'privacy_holder' ) ) {
			$out['privacy_holder'] = sanitize_text_field( $in['privacy_holder'] );
		}
		if ( $has( 'privacy_url' ) ) {
			$out['privacy_url'] = esc_url_raw( $in['privacy_url'] );
		}
		foreach ( array( 'color_accent', 'color_text', 'color_bg' ) as $k ) {
			if ( $has( $k ) ) {
				$out[ $k ] = sanitize_hex_color( $in[ $k ] ) ?: $d[ $k ];
			}
		}
		foreach ( array( 'beds24_status_hold', 'beds24_status_confirmed', 'beds24_status_cancelled' ) as $k ) {
			if ( $has( $k ) ) {
				$out[ $k ] = sanitize_key( $in[ $k ] ) ?: $d[ $k ];
			}
		}
		if ( $has( 'beds24_referer' ) ) {
			$out['beds24_referer'] = sanitize_text_field( $in['beds24_referer'] );
		}
		$out['currency'] = 'EUR';
		return $out;
	}

	/** URL della pagina di esito per una prenotazione. */
	public static function result_url( string $token ): string {
		$page = (int) self::get( 'result_page_id' );
		$base = $page ? get_permalink( $page ) : home_url( '/' );
		return add_query_arg( 'prenotazione', rawurlencode( $token ), $base );
	}
}
