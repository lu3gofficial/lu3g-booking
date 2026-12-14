<?php
/**
 * Dashboard prenotazioni nel sito (dalla 0.9.0): le pagine del pannello (Panoramica, Prenotazioni,
 * Calendario, Registro) a un indirizzo del sito, di solito /gestione/, pensate per il telefono.
 *
 * - La vedono solo amministratori ed editori (permesso lu3g_manage_bookings, vedi map_cap()).
 *   Chi non ha fatto l'accesso va alla pagina di login; chi ha fatto l'accesso senza permesso riceve un 404.
 * - È una pagina a sé, senza tema né Elementor: si apre in fretta e non finisce nelle cache
 *   (no-store, DONOTCACHEPAGE) né nei motori di ricerca (noindex).
 * - Le azioni (annulla, rimborsa, reinvia, blocca, prezzi) passano dagli stessi gestori del pannello
 *   in wp-admin, con gli stessi controlli: dalla dashboard tornano alla dashboard.
 * - Per chi ha il permesso, nel menu del sito il pulsante "Richiedi disponibilità" diventa
 *   "Dashboard prenotazioni" (anche nel menu da telefono). Il cambio avviene nel browser e solo per
 *   loro: le pagine dei visitatori non contengono niente della dashboard.
 * Le Impostazioni restano in wp-admin.
 */

defined( 'ABSPATH' ) || exit;

class LU3G_Booking_Dashboard {

	const QV        = 'lu3g_gestione';
	const RULES_VER = '1';

	/** Viste della dashboard: chiave nell'indirizzo => [ suffisso della pagina del pannello, titolo, icona ]. */
	public static function views(): array {
		return array(
			''             => array( '', __( 'Panoramica', 'lu3g-booking' ), 'home' ),
			'prenotazioni' => array( '-list', __( 'Prenotazioni', 'lu3g-booking' ), 'list' ),
			'calendario'   => array( '-calendar', __( 'Calendario', 'lu3g-booking' ), 'cal' ),
			'registro'     => array( '-log', __( 'Registro', 'lu3g-booking' ), 'log' ),
		);
	}

	public static function init(): void {
		add_filter( 'map_meta_cap', array( __CLASS__, 'map_cap' ), 10, 2 );
		add_action( 'init', array( __CLASS__, 'rewrite' ) );
		add_filter( 'query_vars', array( __CLASS__, 'query_vars' ) );
		add_action( 'template_redirect', array( __CLASS__, 'maybe_render' ), 0 );
		add_action( 'wp_footer', array( __CLASS__, 'menu_button' ), 5 );
		add_action( 'admin_bar_menu', array( __CLASS__, 'admin_bar' ), 80 );
	}

	/**
	 * lu3g_manage_bookings = chi può modificare i contenuti degli altri (amministratori ed editori).
	 * Nessun ruolo viene modificato nel database. Si cambia con il filtro lu3g_booking_manage_cap.
	 */
	public static function map_cap( array $caps, string $cap ): array {
		if ( LU3G_Booking_Admin::CAP === $cap ) {
			return array( (string) apply_filters( 'lu3g_booking_manage_cap', 'edit_others_posts' ) );
		}
		return $caps;
	}

	public static function slug(): string {
		$slug = sanitize_title( (string) apply_filters( 'lu3g_booking_dashboard_slug', 'gestione' ) );
		return '' !== $slug ? $slug : 'gestione';
	}

	public static function allowed(): bool {
		return is_user_logged_in() && current_user_can( LU3G_Booking_Admin::CAP );
	}

	/**
	 * Indirizzo di una vista. Parte dall'indirizzo del sito senza lingua (option home e non home_url(),
	 * che WPML riscrive con /en/): la dashboard è una sola.
	 */
	public static function url( string $view = '', array $args = array() ): string {
		$args = array_filter( $args, static fn( $v ) => null !== $v && '' !== $v );
		if ( '' !== $view ) {
			$args = array_merge( array( 'vista' => $view ), $args );
		}
		$base = trailingslashit( (string) get_option( 'home' ) ) . self::slug() . '/';
		return $args ? add_query_arg( $args, $base ) : $base;
	}

	/** Vista della dashboard che corrisponde a una pagina del pannello ('-list' → 'prenotazioni'). */
	public static function view_for( string $suffix ): string {
		foreach ( self::views() as $key => $v ) {
			if ( $v[0] === $suffix ) {
				return $key;
			}
		}
		return '';
	}

	/* =========================================================
	 * Indirizzo
	 * ========================================================= */

	public static function rewrite(): void {
		$slug = self::slug();
		add_rewrite_rule( '^' . preg_quote( $slug, '/' ) . '/?$', 'index.php?' . self::QV . '=1', 'top' );
		// la regola nuova vale solo dopo un aggiornamento delle regole: lo si fa una volta per versione della regola
		$want = self::RULES_VER . '|' . $slug;
		if ( get_option( 'lu3g_booking_rewrite' ) !== $want ) {
			flush_rewrite_rules( false );
			update_option( 'lu3g_booking_rewrite', $want, true );
		}
	}

	public static function query_vars( array $vars ): array {
		$vars[] = self::QV;
		return $vars;
	}

	public static function maybe_render(): void {
		if ( ! get_query_var( self::QV ) ) {
			return;
		}
		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true ); // WP Rocket, W3TC, LiteSpeed e altri: non salvare questa pagina
		}
		nocache_headers();
		header( 'Cache-Control: no-cache, no-store, must-revalidate, private, max-age=0' );
		header( 'X-Robots-Tag: noindex, nofollow', true );
		header( 'Referrer-Policy: same-origin' );

		if ( ! is_user_logged_in() ) {
			auth_redirect(); // pagina di login, poi di nuovo qui
			exit;
		}
		if ( ! current_user_can( LU3G_Booking_Admin::CAP ) ) {
			// chi non ha il permesso non deve nemmeno sapere che la pagina esiste
			global $wp_query;
			$wp_query->set_404();
			status_header( 404 );
			return;
		}
		self::render();
		exit;
	}

	/* =========================================================
	 * Pagina
	 * ========================================================= */

	private static function current_view(): string {
		$view = isset( $_GET['vista'] ) ? sanitize_key( wp_unslash( $_GET['vista'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- solo lettura
		return isset( self::views()[ $view ] ) ? $view : '';
	}

	private static function render(): void {
		$view  = self::current_view();
		$views = self::views();
		$brand = LU3G_Booking_Settings::brand();
		$color = (string) LU3G_Booking_Settings::get( 'color_accent' );
		$color = sanitize_hex_color( $color ) ?: '#292824';
		$user  = wp_get_current_user();
		$ver   = LU3G_BOOKING_VERSION;

		LU3G_Booking_Admin::$front = true;
		status_header( 200 );
		header( 'Content-Type: text/html; charset=' . get_option( 'blog_charset' ) );
		?>
<!doctype html>
<html lang="<?php echo esc_attr( str_replace( '_', '-', get_locale() ) ); ?>">
<head>
<meta charset="<?php echo esc_attr( get_option( 'blog_charset' ) ); ?>">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<meta name="robots" content="noindex, nofollow">
<meta name="theme-color" content="<?php echo esc_attr( $color ); ?>">
<meta name="referrer" content="same-origin">
<title><?php echo esc_html( $views[ $view ][1] . ' · ' . __( 'Prenotazioni', 'lu3g-booking' ) . ' · ' . $brand ); ?></title>
<?php if ( has_site_icon() ) : ?>
<link rel="icon" href="<?php echo esc_url( get_site_icon_url( 64 ) ); ?>">
<link rel="apple-touch-icon" href="<?php echo esc_url( get_site_icon_url( 180 ) ); ?>">
<?php endif; ?>
<link rel="stylesheet" href="<?php echo esc_url( LU3G_BOOKING_URL . 'assets/admin.css?ver=' . $ver ); ?>">
<link rel="stylesheet" href="<?php echo esc_url( LU3G_BOOKING_URL . 'assets/dashboard.css?ver=' . $ver ); ?>">
<style>:root{--d-accent:<?php echo esc_html( $color ); ?>}</style>
</head>
<body class="lu3g-dash lu3g-dash--<?php echo esc_attr( $view ?: 'panoramica' ); ?>">
<header class="lu3g-dash__bar">
	<a class="lu3g-dash__brand" href="<?php echo esc_url( self::url() ); ?>">
		<span class="lu3g-dash__name"><?php echo esc_html( $brand ); ?></span>
		<span class="lu3g-dash__app"><?php esc_html_e( 'Prenotazioni', 'lu3g-booking' ); ?></span>
	</a>
	<nav class="lu3g-dash__tabs" aria-label="<?php esc_attr_e( 'Sezioni', 'lu3g-booking' ); ?>">
		<?php self::tabs( $view ); ?>
	</nav>
	<details class="lu3g-dash__menu">
		<summary aria-label="<?php esc_attr_e( 'Menu', 'lu3g-booking' ); ?>">
			<span class="lu3g-dash__avatar" aria-hidden="true"><?php echo esc_html( mb_strtoupper( mb_substr( (string) ( $user->display_name ?: $user->user_login ), 0, 1 ) ) ); ?></span>
		</summary>
		<div class="lu3g-dash__drop">
			<p class="lu3g-dash__who"><?php echo esc_html( (string) ( $user->display_name ?: $user->user_login ) ); ?></p>
			<a href="<?php echo esc_url( home_url( '/' ) ); ?>"><?php esc_html_e( 'Vai al sito', 'lu3g-booking' ); ?></a>
			<a href="<?php echo esc_url( add_query_arg( 'page', LU3G_Booking_Admin::SLUG . $views[ $view ][0], admin_url( 'admin.php' ) ) ); ?>"><?php esc_html_e( 'Apri in wp-admin', 'lu3g-booking' ); ?></a>
			<?php if ( current_user_can( LU3G_Booking_Admin::SETTINGS_CAP ) ) : ?>
				<a href="<?php echo esc_url( add_query_arg( 'page', LU3G_Booking_Admin::SLUG . '-settings', admin_url( 'admin.php' ) ) ); ?>"><?php esc_html_e( 'Impostazioni', 'lu3g-booking' ); ?></a>
			<?php endif; ?>
			<a href="<?php echo esc_url( wp_logout_url( home_url( '/' ) ) ); ?>"><?php esc_html_e( 'Esci', 'lu3g-booking' ); ?></a>
		</div>
	</details>
</header>
<main class="lu3g-dash__main">
<?php
		$fn = array( '' => 'page_dashboard', '-list' => 'page_list', '-calendar' => 'page_calendar', '-log' => 'page_log' )[ $views[ $view ][0] ];
		call_user_func( array( 'LU3G_Booking_Admin', $fn ) );
?>
</main>
<nav class="lu3g-dash__bottom" aria-label="<?php esc_attr_e( 'Sezioni', 'lu3g-booking' ); ?>">
	<?php self::tabs( $view, true ); ?>
</nav>
<?php if ( 'calendario' === $view || ( 'prenotazioni' === $view && isset( $_GET['nuova'] ) ) ) : // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- solo lettura ?>
<script src="<?php echo esc_url( LU3G_BOOKING_URL . 'assets/datepicker.js?ver=' . $ver ); ?>"></script>
<?php endif; ?>
<?php if ( 'calendario' === $view ) : ?>
<script src="<?php echo esc_url( LU3G_BOOKING_URL . 'assets/admin-calendar.js?ver=' . $ver ); ?>"></script>
<?php endif; ?>
<?php if ( 'prenotazioni' === $view && isset( $_GET['nuova'] ) ) : // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- solo lettura ?>
<script src="<?php echo esc_url( LU3G_BOOKING_URL . 'assets/admin-new.js?ver=' . $ver ); ?>"></script>
<?php endif; ?>
</body>
</html>
		<?php
	}

	private static function tabs( string $current, bool $icons = false ): void {
		$list = isset( $_GET['id'] ) && 'prenotazioni' === $current; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- solo lettura
		foreach ( self::views() as $key => $v ) {
			$on = $key === $current;
			printf(
				'<a href="%1$s" class="%2$s"%3$s>%4$s<span>%5$s</span></a>',
				esc_url( self::url( $key ) ),
				$on ? 'is-active' : '',
				$on && ! $list ? ' aria-current="page"' : '',
				$icons ? self::icon( $v[2] ) : '',
				esc_html( $v[1] )
			);
		}
	}

	private static function icon( string $name ): string {
		$paths = array(
			'home' => '<path d="M4 11l8-7 8 7v8a1 1 0 0 1-1 1h-5v-6h-4v6H5a1 1 0 0 1-1-1z"/>',
			'list' => '<path d="M8 6h12M8 12h12M8 18h12"/><circle cx="4" cy="6" r="1"/><circle cx="4" cy="12" r="1"/><circle cx="4" cy="18" r="1"/>',
			'cal'  => '<rect x="3.5" y="5" width="17" height="15" rx="2"/><path d="M3.5 10h17M8 3v4M16 3v4"/>',
			'log'  => '<path d="M6 3h9l4 4v14H6z"/><path d="M14 3v5h5M9 13h7M9 17h5"/>',
		);
		return '<svg viewBox="0 0 24 24" width="22" height="22" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' . ( $paths[ $name ] ?? '' ) . '</svg>';
	}

	/* =========================================================
	 * Pulsante nel menu del sito e barra di WordPress
	 * ========================================================= */

	/**
	 * Per chi ha il permesso: i pulsanti scelti nelle Impostazioni (selettore CSS) portano alla dashboard
	 * e dicono "Dashboard prenotazioni". Il menu da telefono può essere creato dopo il caricamento:
	 * per qualche secondo si controllano anche gli elementi aggiunti dopo.
	 */
	public static function menu_button(): void {
		if ( ! self::allowed() || ! LU3G_Booking_Settings::get( 'dashboard_menu' ) ) {
			return;
		}
		$selector = trim( (string) LU3G_Booking_Settings::get( 'dashboard_selector' ) );
		if ( '' === $selector ) {
			return;
		}
		$cfg = array(
			'sel'   => $selector,
			'url'   => self::url(),
			'label' => __( 'Dashboard prenotazioni', 'lu3g-booking' ),
		);
		?>
<script id="lu3g-booking-dash-link">
(function(c){
	if(!document.body||!document.body.classList.contains('logged-in')){return;}
	function swap(){
		var els;
		try{els=document.querySelectorAll(c.sel);}catch(e){return;}
		Array.prototype.forEach.call(els,function(a){
			if(a.getAttribute('data-lu3g-dash')){return;}
			a.setAttribute('data-lu3g-dash','1');
			if(a.tagName==='A'){a.setAttribute('href',c.url);a.removeAttribute('target');}
			else{a.addEventListener('click',function(e){e.preventDefault();window.location.href=c.url;});}
			var w=document.createTreeWalker(a,NodeFilter.SHOW_TEXT,null),n,done=false;
			while((n=w.nextNode())){
				if(!n.nodeValue.trim()){continue;}
				if(done){n.nodeValue='';continue;}
				n.nodeValue=n.nodeValue.replace(/\S(?:[\s\S]*\S)?/,c.label);done=true;
			}
			if(!done){a.appendChild(document.createTextNode(c.label));}
			if(a.hasAttribute('aria-label')){a.setAttribute('aria-label',c.label);}
			if(a.hasAttribute('title')){a.setAttribute('title',c.label);}
			a.classList.add('lu3g-dash-link');
		});
	}
	swap();
	if(window.MutationObserver){
		var mo=new MutationObserver(swap);
		mo.observe(document.body,{childList:true,subtree:true});
		setTimeout(function(){mo.disconnect();},8000);
	}
})(<?php echo wp_json_encode( $cfg, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ); ?>);
</script>
		<?php
	}

	/** Voce "Dashboard prenotazioni" nella barra nera di WordPress (sito e wp-admin). */
	public static function admin_bar( $bar ): void {
		if ( ! self::allowed() || ! is_object( $bar ) ) {
			return;
		}
		$bar->add_node(
			array(
				'id'    => 'lu3g-booking-dashboard',
				'title' => '<span class="ab-icon dashicons dashicons-calendar-alt" aria-hidden="true" style="margin-top:2px"></span><span class="ab-label">' . esc_html__( 'Dashboard prenotazioni', 'lu3g-booking' ) . '</span>',
				'href'  => self::url(),
			)
		);
	}
}
