<?php
/**
 * wp-admin → LU3G Booking: panoramica, elenco e dettaglio prenotazioni, impostazioni a schede, registro.
 * Rimborsi e modifiche delle prenotazioni si fanno da Stripe/PayPal e Beds24; dal pannello si annullano
 * le prenotazioni del sito e si bloccano o sbloccano le date (Calendario, dalla 0.6.0).
 * Delle chiavi mostra solo SE sono presenti, mai il loro valore.
 * Dalla 0.9.0 le stesse pagine (tranne Impostazioni) si aprono anche nel sito: vedi LU3G_Booking_Dashboard.
 * Con self::$front a true indirizzi, moduli e testata puntano alla dashboard invece che a wp-admin.
 */

defined( 'ABSPATH' ) || exit;

class LU3G_Booking_Admin {

	const SLUG = 'lu3g-booking';
	// prenotazioni, calendario e registro: amministratori ed editori (vedi LU3G_Booking_Dashboard::map_cap)
	const CAP          = 'lu3g_manage_bookings';
	const SETTINGS_CAP = 'manage_options';

	/** true mentre si disegna la dashboard nel sito (o si gestisce un modulo inviato da lì). */
	public static bool $front = false;

	public static function init(): void {
		// priorità 20: il menu Dimore esiste già, così la voce si mette subito sotto
		add_action( 'admin_menu', array( __CLASS__, 'menu' ), 20 );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
		add_action( 'admin_post_lu3g_booking_cancel', array( __CLASS__, 'handle_cancel' ) );
		add_action( 'admin_post_lu3g_booking_resend', array( __CLASS__, 'handle_resend' ) );
		add_action( 'admin_post_lu3g_booking_new', array( __CLASS__, 'handle_new' ) );
		add_action( 'admin_post_lu3g_booking_payment', array( __CLASS__, 'handle_payment' ) );
		add_action( 'admin_post_lu3g_booking_bulk', array( __CLASS__, 'handle_bulk' ) );
		add_action( 'rest_api_init', array( __CLASS__, 'rest' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( LU3G_BOOKING_FILE ), array( __CLASS__, 'action_links' ) );
		add_filter( 'submenu_file', array( __CLASS__, 'submenu_file' ) );
		add_filter( 'parent_file', array( __CLASS__, 'parent_file' ) );
	}

	/** Pagine del pannello: suffisso dello slug => [ titolo, funzione, permesso ]. */
	private static function pages(): array {
		return array(
			''          => array( __( 'Panoramica', 'lu3g-booking' ), 'page_dashboard', self::CAP ),
			'-list'     => array( __( 'Prenotazioni', 'lu3g-booking' ), 'page_list', self::CAP ),
			'-calendar' => array( __( 'Calendario', 'lu3g-booking' ), 'page_calendar', self::CAP ),
			'-settings' => array( __( 'Impostazioni', 'lu3g-booking' ), 'page_settings', self::SETTINGS_CAP ),
			'-log'      => array( __( 'Registro', 'lu3g-booking' ), 'page_log', self::CAP ),
		);
	}

	/** Si sta lavorando per la dashboard nel sito? Vale anche per i moduli inviati da lì (campo lu3g_front). */
	public static function front(): bool {
		return self::$front || ! empty( $_REQUEST['lu3g_front'] ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- sceglie solo dove tornare
	}

	/** Nei moduli che inviano azioni: dalla dashboard si torna alla dashboard. */
	public static function form_context(): void {
		if ( self::front() ) {
			echo '<input type="hidden" name="lu3g_front" value="1">';
		}
	}

	/** Nei moduli di filtro (GET): il campo che dice quale pagina mostrare. */
	public static function view_field( string $suffix ): void {
		if ( self::front() ) {
			$view = LU3G_Booking_Dashboard::view_for( $suffix );
			if ( '' !== $view ) {
				echo '<input type="hidden" name="vista" value="' . esc_attr( $view ) . '">';
			}
			return;
		}
		echo '<input type="hidden" name="page" value="' . esc_attr( self::SLUG . $suffix ) . '">';
	}

	/**
	 * Posizione nel menu laterale: subito sotto il menu degli alloggi (Dimore), se c'è; altrimenti 26.
	 * WordPress ordina le voci per chiave, quindi una chiave come "26.5" cade tra la 26 e la 27.
	 */
	private static function position(): string {
		global $menu;
		$pt   = (string) LU3G_Booking_Settings::get( 'post_type' );
		$slug = 'post' === $pt ? 'edit.php' : 'edit.php?post_type=' . $pt;
		foreach ( (array) $menu as $key => $item ) {
			if ( isset( $item[2] ) && $slug === $item[2] ) {
				$pos = (float) $key + 0.5;
				while ( isset( $menu[ (string) $pos ] ) ) {
					$pos += 0.01;
				}
				return (string) $pos;
			}
		}
		return '26';
	}

	/**
	 * Voce principale "Prenotazioni" con l'icona del calendario, subito sotto Dimore (dalla 0.5.4).
	 * Le altre pagine si raggiungono dalle schede in cima al pannello e sono registrate come pagine nascoste
	 * (genitore vuoto): toglierle dal menu con remove_submenu_page() cambiava il nome dell'hook e WordPress
	 * rispondeva "Non hai il permesso" (fino alla 0.5.0). Gli indirizzi admin.php?page=lu3g-booking… non cambiano.
	 */
	public static function menu(): void {
		$hold  = self::count_status( 'hold' ) + self::count_status( 'pagata' );
		$badge = $hold ? ' <span class="awaiting-mod">' . (int) $hold . '</span>' : '';
		foreach ( self::pages() as $suffix => $p ) {
			if ( '' === $suffix ) {
				add_menu_page( 'LU3G Booking – ' . $p[0], __( 'Prenotazioni', 'lu3g-booking' ) . $badge, $p[2], self::SLUG, array( __CLASS__, $p[1] ), 'dashicons-calendar-alt', self::position() );
			} else {
				add_submenu_page( '', 'LU3G Booking – ' . $p[0], $p[0], $p[2], self::SLUG . $suffix, array( __CLASS__, $p[1] ) );
			}
		}
	}

	private static function on_panel(): bool {
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- solo lettura
		return 0 === strpos( $page, self::SLUG );
	}

	/** Sulle pagine del pannello resta evidenziata la voce "Prenotazioni". */
	public static function parent_file( $file ) {
		return self::on_panel() ? self::SLUG : $file;
	}

	public static function submenu_file( $file ) {
		return self::on_panel() ? self::SLUG : $file;
	}

	public static function assets( string $hook ): void {
		if ( false === strpos( $hook, self::SLUG ) ) {
			return;
		}
		wp_enqueue_style( 'lu3g-booking-admin', LU3G_BOOKING_URL . 'assets/admin.css', array(), LU3G_BOOKING_VERSION );
		wp_enqueue_style( 'wp-color-picker' );
		wp_enqueue_script( 'wp-color-picker' );
		wp_add_inline_script( 'wp-color-picker', 'jQuery(function($){$(".lu3g-color").wpColorPicker();});' );
		$calendar = false !== strpos( $hook, self::SLUG . '-calendar' );
		$new      = false !== strpos( $hook, self::SLUG . '-list' ) && isset( $_GET['nuova'] ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- solo lettura
		if ( $calendar || $new ) {
			// selettore di date nello stile del pannello al posto di quello del browser (0.10.2)
			wp_enqueue_script( 'lu3g-booking-datepicker', LU3G_BOOKING_URL . 'assets/datepicker.js', array(), LU3G_BOOKING_VERSION, true );
		}
		if ( $calendar ) {
			wp_enqueue_script( 'lu3g-booking-calendar', LU3G_BOOKING_URL . 'assets/admin-calendar.js', array( 'lu3g-booking-datepicker' ), LU3G_BOOKING_VERSION, true );
		}
		if ( $new ) {
			wp_enqueue_script( 'lu3g-booking-new', LU3G_BOOKING_URL . 'assets/admin-new.js', array( 'lu3g-booking-datepicker' ), LU3G_BOOKING_VERSION, true );
		}
	}

	/** Calendario delle date con blocco e sblocco (dalla 0.6.0). */
	public static function page_calendar(): void {
		LU3G_Booking_Calendar::render();
	}

	public static function action_links( array $links ): array {
		array_unshift( $links, '<a href="' . esc_url( self::url( '-settings' ) ) . '">' . esc_html__( 'Impostazioni', 'lu3g-booking' ) . '</a>' );
		return $links;
	}

	/* =========================================================
	 * Panoramica
	 * ========================================================= */

	public static function page_dashboard(): void {
		global $wpdb;
		$t      = LU3G_Booking_DB::table( 'bookings' );
		$today  = wp_date( 'Y-m-d' );
		$in30   = wp_date( 'Y-m-d', time() + 30 * DAY_IN_SECONDS );
		$month  = get_gmt_from_date( wp_date( 'Y-m-01 00:00:00' ) );

		$arrivals = $wpdb->get_results( $wpdb->prepare(
			"SELECT * FROM {$t} WHERE status IN ('confermata','pagata') AND arrival BETWEEN %s AND %s ORDER BY arrival ASC LIMIT 8",
			$today,
			$in30
		), ARRAY_A );
		$arrivals_n = (int) $wpdb->get_var( $wpdb->prepare(
			"SELECT COUNT(*) FROM {$t} WHERE status IN ('confermata','pagata') AND arrival BETWEEN %s AND %s",
			$today,
			$in30
		) );
		$month_row = $wpdb->get_row( $wpdb->prepare(
			"SELECT COUNT(*) AS n, COALESCE(SUM(amount_paid),0) AS paid FROM {$t} WHERE status IN ('confermata','pagata') AND created_at >= %s",
			$month
		), ARRAY_A );
		$hold    = self::count_status( 'hold' );
		$pending = self::count_status( 'pagata' );

		self::open( __( 'Panoramica', 'lu3g-booking' ), '', self::new_action() );
		$checks = self::front() ? array() : self::checks();
		$errors = count( array_filter( $checks, static fn( $c ) => 'error' === $c['state'] ) );
		?>
		<div class="lu3g-stats">
			<?php
			self::stat( __( 'Arrivi nei prossimi 30 giorni', 'lu3g-booking' ), (string) $arrivals_n );
			self::stat( __( 'Prenotazioni del mese', 'lu3g-booking' ), (string) (int) $month_row['n'] );
			self::stat( __( 'Incassato nel mese', 'lu3g-booking' ), LU3G_Booking_Pricing::format( (int) $month_row['paid'] ) );
			self::stat( __( 'In attesa di pagamento', 'lu3g-booking' ), (string) $hold, $hold ? 'warn' : '' );
			if ( $pending ) {
				self::stat( __( 'Pagate, da confermare in Beds24', 'lu3g-booking' ), (string) $pending, 'info' );
			}
			?>
		</div>

		<div class="lu3g-cols<?php echo self::front() ? ' lu3g-cols--one' : ''; ?>">
			<section class="lu3g-card">
				<header class="lu3g-card__head">
					<h2><?php esc_html_e( 'Prossimi arrivi', 'lu3g-booking' ); ?></h2>
					<a href="<?php echo esc_url( self::url( '-list' ) ); ?>"><?php esc_html_e( 'Tutte le prenotazioni', 'lu3g-booking' ); ?> →</a>
				</header>
				<?php if ( ! $arrivals ) : ?>
					<p class="lu3g-empty"><?php esc_html_e( 'Nessun arrivo nei prossimi 30 giorni.', 'lu3g-booking' ); ?></p>
				<?php else : ?>
					<ul class="lu3g-arrivals">
						<?php foreach ( $arrivals as $b ) : ?>
							<li>
								<a href="<?php echo esc_url( self::url( '-list', array( 'id' => (int) $b['id'] ) ) ); ?>">
									<span class="lu3g-arrivals__date">
										<strong><?php echo esc_html( wp_date( 'j', strtotime( $b['arrival'] . ' 12:00' ) ) ); ?></strong>
										<?php echo esc_html( wp_date( 'M', strtotime( $b['arrival'] . ' 12:00' ) ) ); ?>
									</span>
									<span class="lu3g-arrivals__body">
										<strong><?php echo esc_html( $b['first_name'] . ' ' . $b['last_name'] ); ?></strong>
										<span><?php echo esc_html( get_the_title( (int) $b['dimora_id'] ) . ' · ' . self::nights_label( $b ) . ' · ' . sprintf( _n( '%d ospite', '%d ospiti', (int) $b['guests'], 'lu3g-booking' ), (int) $b['guests'] ) ); ?></span>
									</span>
									<?php self::badge( $b['status'] ); ?>
								</a>
							</li>
						<?php endforeach; ?>
					</ul>
				<?php endif; ?>
			</section>

			<?php if ( ! self::front() ) : // nella dashboard del sito solo i dati delle prenotazioni (0.9.1) ?>
			<section class="lu3g-card">
				<header class="lu3g-card__head">
					<h2><?php esc_html_e( 'Stato della configurazione', 'lu3g-booking' ); ?></h2>
					<?php if ( $errors ) : ?>
						<span class="lu3g-badge lu3g-badge--red"><?php echo esc_html( sprintf( _n( '%d da sistemare', '%d da sistemare', $errors, 'lu3g-booking' ), $errors ) ); ?></span>
					<?php else : ?>
						<span class="lu3g-badge lu3g-badge--green"><?php esc_html_e( 'Pronto', 'lu3g-booking' ); ?></span>
					<?php endif; ?>
				</header>
				<?php self::checklist( $checks ); ?>
			</section>
			<?php endif; ?>
		</div>

		<?php if ( ! self::front() ) : ?>
		<section class="lu3g-card">
			<header class="lu3g-card__head"><h2><?php esc_html_e( 'Collegamenti', 'lu3g-booking' ); ?></h2></header>
			<div class="lu3g-kv">
				<?php
				self::kv( __( 'Modulo di prenotazione', 'lu3g-booking' ), '<code>[lu3g_booking]</code> ' . esc_html__( 'sulla pagina dell\'alloggio, oppure', 'lu3g-booking' ) . ' <code>[lu3g_booking id="123"]</code>' );
				self::kv( __( 'Pagina di esito', 'lu3g-booking' ), '<code>[lu3g_booking_result]</code>' );
				self::kv( __( 'Webhook Stripe', 'lu3g-booking' ), self::copy( rest_url( LU3G_Booking_REST::NS . '/webhook/stripe' ) ) . '<span class="lu3g-help">checkout.session.completed, checkout.session.async_payment_succeeded, checkout.session.async_payment_failed, checkout.session.expired</span>' );
				self::kv( __( 'Webhook PayPal', 'lu3g-booking' ), self::copy( rest_url( LU3G_Booking_REST::NS . '/webhook/paypal' ) ) );
				self::kv( __( 'Webhook Beds24', 'lu3g-booking' ), self::copy( rest_url( LU3G_Booking_REST::NS . '/webhook/beds24' ) . '?chiave=…' ) . '<span class="lu3g-help">' . esc_html__( 'Al posto dei puntini va il valore di LU3G_BOOKING_BEDS24_WEBHOOK_KEY (lo inserisce chi ha accesso a wp-config.php).', 'lu3g-booking' ) . '</span>' );
				self::kv( __( 'Dashboard nel sito', 'lu3g-booking' ), '<a href="' . esc_url( LU3G_Booking_Dashboard::url() ) . '">' . esc_html( LU3G_Booking_Dashboard::url() ) . '</a><span class="lu3g-help">' . esc_html__( 'Le stesse pagine, comode da telefono. La vedono solo amministratori ed editori dopo l\'accesso.', 'lu3g-booking' ) . '</span>' );
				?>
			</div>
		</section>
		<?php endif; ?>
		<?php
		self::close();
	}

	/* =========================================================
	 * Elenco e dettaglio
	 * ========================================================= */

	public static function page_list(): void {
		$id = isset( $_GET['id'] ) ? absint( $_GET['id'] ) : 0;
		if ( $id ) {
			self::page_detail( $id );
			return;
		}
		if ( isset( $_GET['nuova'] ) ) {
			self::page_new();
			return;
		}
		global $wpdb;
		$t      = LU3G_Booking_DB::table( 'bookings' );
		$status = isset( $_GET['stato'] ) ? sanitize_key( wp_unslash( $_GET['stato'] ) ) : '';
		$unit   = isset( $_GET['alloggio'] ) ? absint( $_GET['alloggio'] ) : 0;
		$q      = isset( $_GET['q'] ) ? sanitize_text_field( wp_unslash( $_GET['q'] ) ) : '';
		$when   = isset( $_GET['quando'] ) ? sanitize_key( wp_unslash( $_GET['quando'] ) ) : '';
		$paged  = max( 1, isset( $_GET['paged'] ) ? absint( $_GET['paged'] ) : 1 );
		$per    = 20;
		$trash  = ! empty( $_GET['cestino'] ); // cestino (0.10.8): prenotazioni nascoste dall'elenco, non cancellate

		$where = array( $trash ? 'trashed_at IS NOT NULL' : 'trashed_at IS NULL' );
		$args  = array();
		if ( $status && isset( self::statuses()[ $status ] ) ) {
			$where[] = 'status = %s';
			$args[]  = $status;
		}
		if ( $unit ) {
			// l'alloggio e le sue traduzioni (0.10.1)
			$ids     = LU3G_Booking_Bookings::translation_ids( LU3G_Booking_Bookings::main_id( $unit ) );
			$where[] = 'dimora_id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')';
			array_push( $args, ...$ids );
		}
		if ( 'future' === $when ) {
			$where[] = 'departure >= %s';
			$args[]  = wp_date( 'Y-m-d' );
		} elseif ( 'past' === $when ) {
			$where[] = 'departure < %s';
			$args[]  = wp_date( 'Y-m-d' );
		}
		if ( '' !== $q ) {
			$like    = '%' . $wpdb->esc_like( $q ) . '%';
			$where[] = '(first_name LIKE %s OR last_name LIKE %s OR email LIKE %s OR phone LIKE %s OR id = %d)';
			array_push( $args, $like, $like, $like, $like, absint( ltrim( $q, '#' ) ) );
		}
		$sql_where = implode( ' AND ', $where );
		$prepare   = static fn( string $sql ) => $args ? $wpdb->prepare( $sql, $args ) : $sql; // phpcs:ignore
		$total     = (int) $wpdb->get_var( $prepare( "SELECT COUNT(*) FROM {$t} WHERE {$sql_where}" ) );
		$rows      = $wpdb->get_results( $prepare( "SELECT * FROM {$t} WHERE {$sql_where} ORDER BY id DESC LIMIT " . (int) $per . ' OFFSET ' . (int) ( ( $paged - 1 ) * $per ) ), ARRAY_A );
		$counts    = $wpdb->get_results( "SELECT status, COUNT(*) AS n FROM {$t} WHERE trashed_at IS NULL GROUP BY status", OBJECT_K );
		$trash_n   = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$t} WHERE trashed_at IS NOT NULL" );
		$all_n     = array_sum( array_map( static fn( $r ) => (int) $r->n, $counts ) );

		self::open( __( 'Prenotazioni', 'lu3g-booking' ), '', self::new_action() );
		?>
		<nav class="lu3g-pills" aria-label="<?php esc_attr_e( 'Filtra per stato', 'lu3g-booking' ); ?>">
			<a class="<?php echo '' === $status && ! $trash ? 'is-current' : ''; ?>" href="<?php echo esc_url( self::url( '-list', array( 'alloggio' => $unit ?: null, 'q' => $q ?: null, 'quando' => $when ?: null ) ) ); ?>"><?php esc_html_e( 'Tutte', 'lu3g-booking' ); ?> <span><?php echo (int) $all_n; ?></span></a>
			<?php foreach ( self::statuses() as $key => $s ) : ?>
				<?php $n = isset( $counts[ $key ] ) ? (int) $counts[ $key ]->n : 0; ?>
				<?php
				if ( 'prova' === $key && ! $n && 'prova' !== $status ) {
					continue; // le prove compaiono solo se ce ne sono
				}
				?>
				<a class="<?php echo $status === $key && ! $trash ? 'is-current' : ''; ?>" href="<?php echo esc_url( self::url( '-list', array( 'stato' => $key, 'alloggio' => $unit ?: null, 'q' => $q ?: null, 'quando' => $when ?: null ) ) ); ?>">
					<i class="lu3g-dot lu3g-dot--<?php echo esc_attr( $s[1] ); ?>"></i><?php echo esc_html( $s[0] ); ?> <span><?php echo (int) $n; ?></span>
				</a>
			<?php endforeach; ?>
			<?php if ( $trash_n || $trash ) : ?>
				<a class="lu3g-pills__trash<?php echo $trash ? ' is-current' : ''; ?>" href="<?php echo esc_url( self::url( '-list', array( 'cestino' => 1 ) ) ); ?>"><?php esc_html_e( 'Cestino', 'lu3g-booking' ); ?> <span><?php echo (int) $trash_n; ?></span></a>
			<?php endif; ?>
		</nav>
		<?php self::bulk_notice(); ?>

		<form class="lu3g-filters" method="get">
			<?php self::view_field( '-list' ); ?>
			<?php if ( $trash ) : ?>
				<input type="hidden" name="cestino" value="1">
			<?php endif; ?>
			<?php if ( $status ) : ?>
				<input type="hidden" name="stato" value="<?php echo esc_attr( $status ); ?>">
			<?php endif; ?>
			<input type="search" name="q" value="<?php echo esc_attr( $q ); ?>" placeholder="<?php esc_attr_e( 'Nome, email, telefono o numero', 'lu3g-booking' ); ?>">
			<select name="alloggio">
				<option value=""><?php esc_html_e( 'Tutti gli alloggi', 'lu3g-booking' ); ?></option>
				<?php foreach ( LU3G_Booking_Bookings::dimore_main_ids() as $uid ) : ?>
					<option value="<?php echo (int) $uid; ?>" <?php selected( $unit, $uid ); ?>><?php echo esc_html( get_the_title( $uid ) ); ?></option>
				<?php endforeach; ?>
			</select>
			<select name="quando">
				<option value=""><?php esc_html_e( 'Tutte le date', 'lu3g-booking' ); ?></option>
				<option value="future" <?php selected( $when, 'future' ); ?>><?php esc_html_e( 'In corso e future', 'lu3g-booking' ); ?></option>
				<option value="past" <?php selected( $when, 'past' ); ?>><?php esc_html_e( 'Passate', 'lu3g-booking' ); ?></option>
			</select>
			<button class="button"><?php esc_html_e( 'Filtra', 'lu3g-booking' ); ?></button>
			<?php if ( $q || $unit || $when ) : ?>
				<a class="lu3g-reset" href="<?php echo esc_url( self::url( '-list', array( 'stato' => $status ?: null ) ) ); ?>"><?php esc_html_e( 'Azzera filtri', 'lu3g-booking' ); ?></a>
			<?php endif; ?>
		</form>

		<div class="lu3g-results" data-lu3g-results>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="lu3g-bulk" id="lu3g-bulk">
			<input type="hidden" name="action" value="lu3g_booking_bulk">
			<input type="hidden" name="op" value="<?php echo $trash ? 'restore' : 'trash'; ?>">
			<?php wp_nonce_field( 'lu3g_booking_bulk' ); ?>
			<?php self::form_context(); ?>
			<?php if ( $rows ) : ?>
				<div class="lu3g-bulk__bar">
					<label class="lu3g-bulk__all"><input type="checkbox" data-bulk-all> <span><?php esc_html_e( 'Seleziona tutte', 'lu3g-booking' ); ?></span></label>
					<span class="lu3g-bulk__count" data-bulk-count></span>
					<button class="button" data-bulk-go disabled><?php echo esc_html( $trash ? __( 'Ripristina', 'lu3g-booking' ) : __( 'Sposta nel cestino', 'lu3g-booking' ) ); ?></button>
				</div>
				<?php if ( ! $trash ) : ?>
					<p class="lu3g-help lu3g-bulk__help"><?php esc_html_e( 'Nel cestino vanno solo prenotazioni annullate, scadute, rimborsate o di prova: quelle attive prima si annullano dalla loro scheda. Dal cestino si possono sempre ripristinare.', 'lu3g-booking' ); ?></p>
				<?php endif; ?>
			<?php endif; ?>
		</form>
		<div class="lu3g-card lu3g-card--flush">
			<table class="lu3g-table">
				<thead>
					<tr>
						<th class="c-check"><span class="screen-reader-text"><?php esc_html_e( 'Seleziona', 'lu3g-booking' ); ?></span></th>
						<th>#</th>
						<th><?php esc_html_e( 'Ospite', 'lu3g-booking' ); ?></th>
						<th><?php esc_html_e( 'Alloggio', 'lu3g-booking' ); ?></th>
						<th><?php esc_html_e( 'Soggiorno', 'lu3g-booking' ); ?></th>
						<th class="num"><?php esc_html_e( 'Importo', 'lu3g-booking' ); ?></th>
						<th><?php esc_html_e( 'Stato', 'lu3g-booking' ); ?></th>
						<th><?php esc_html_e( 'Ricevuta', 'lu3g-booking' ); ?></th>
					</tr>
				</thead>
				<tbody>
					<?php if ( ! $rows ) : ?>
						<tr><td colspan="8" class="lu3g-empty"><?php echo esc_html( $trash ? __( 'Il cestino è vuoto.', 'lu3g-booking' ) : __( 'Nessuna prenotazione con questi filtri.', 'lu3g-booking' ) ); ?></td></tr>
					<?php endif; ?>
					<?php foreach ( $rows as $b ) : ?>
						<?php $link = self::url( '-list', array( 'id' => (int) $b['id'] ) ); ?>
						<?php $locked = ! $trash && in_array( $b['status'], LU3G_Booking_Bookings::ACTIVE, true ); ?>
						<tr class="lu3g-row">
							<td class="c-check"><input type="checkbox" name="ids[]" value="<?php echo (int) $b['id']; ?>" form="lu3g-bulk" data-bulk-item<?php echo $locked ? ' disabled title="' . esc_attr__( 'Prenotazione attiva: prima annullala dalla sua scheda', 'lu3g-booking' ) . '"' : ''; ?> aria-label="<?php echo esc_attr( sprintf( __( 'Seleziona la prenotazione %d', 'lu3g-booking' ), (int) $b['id'] ) ); ?>"></td>
							<td class="lu3g-muted c-id"><a href="<?php echo esc_url( $link ); ?>"><?php echo (int) $b['id']; ?></a></td>
							<td class="c-guest">
								<a class="lu3g-strong lu3g-row__link" href="<?php echo esc_url( $link ); ?>"><?php echo esc_html( trim( $b['first_name'] . ' ' . $b['last_name'] ) ?: '—' ); ?></a>
								<span class="lu3g-sub"><?php echo esc_html( $b['email'] ); ?></span>
							</td>
							<td class="c-unit"><?php echo esc_html( get_the_title( (int) $b['dimora_id'] ) ); ?></td>
							<td class="c-stay">
								<?php echo esc_html( self::range_label( $b ) ); ?>
								<span class="lu3g-sub"><?php echo esc_html( self::nights_label( $b ) . ' · ' . sprintf( _n( '%d ospite', '%d ospiti', (int) $b['guests'], 'lu3g-booking' ), (int) $b['guests'] ) ); ?></span>
							</td>
							<td class="num c-amount">
								<?php echo esc_html( LU3G_Booking_Pricing::format( (int) $b['amount_total'] ) ); ?>
								<?php if ( (int) $b['amount_paid'] && (int) $b['amount_paid'] !== (int) $b['amount_total'] ) : ?>
									<span class="lu3g-sub"><?php echo esc_html( sprintf( __( 'pagato %s', 'lu3g-booking' ), LU3G_Booking_Pricing::format( (int) $b['amount_paid'] ) ) ); ?></span>
								<?php endif; ?>
							</td>
							<td class="c-status"><?php self::badge( $b['status'] ); ?></td>
							<td class="lu3g-muted c-date"><span class="lu3g-only-mobile">#<?php echo (int) $b['id']; ?> · <?php esc_html_e( 'ricevuta', 'lu3g-booking' ); ?> </span><?php echo esc_html( self::local_time( $b['created_at'] ) ); ?></td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>
		</div>
		<?php
		self::pagination( $total, $per, $paged );
		?>
		</div>
		<script>
		( function () {
			// Cestino: selezione multipla (delegata, così funziona anche dopo la ricerca dal vivo).
			var items = function () { return Array.prototype.slice.call( document.querySelectorAll( '[data-bulk-item]:not(:disabled)' ) ); };
			function sync() {
				var all = document.querySelector( '[data-bulk-all]' ), go = document.querySelector( '[data-bulk-go]' ), out = document.querySelector( '[data-bulk-count]' );
				if ( ! all ) { return; }
				var on = items().filter( function ( c ) { return c.checked; } ).length;
				go.disabled = ! on;
				out.textContent = on ? on + ( 1 === on ? ' selezionata' : ' selezionate' ) : '';
				all.checked = on > 0 && on === items().length;
				all.indeterminate = on > 0 && on < items().length;
			}
			document.addEventListener( 'change', function ( e ) {
				var t = e.target;
				if ( ! t.matches ) { return; }
				if ( t.matches( '[data-bulk-all]' ) ) { items().forEach( function ( c ) { c.checked = t.checked; } ); }
				if ( t.matches( '[data-bulk-all],[data-bulk-item]' ) ) { sync(); }
			} );
			sync();

			// Ricerca dal vivo (0.10.12): l'elenco si aggiorna mentre scrivi, senza premere Invio.
			var form = document.querySelector( '.lu3g-filters' ), box = document.querySelector( '[data-lu3g-results]' );
			if ( ! form || ! box || ! window.fetch || ! window.DOMParser ) { return; }
			var q = form.querySelector( 'input[name="q"]' ), timer = null, seq = 0;
			function url() {
				var p = new URLSearchParams( new FormData( form ) );
				Array.from( p.keys() ).forEach( function ( k ) { if ( '' === p.get( k ) ) { p.delete( k ); } } );
				return location.pathname + '?' + p.toString();
			}
			function run() {
				var u = url(), mine = ++seq;
				form.classList.add( 'is-loading' );
				box.classList.add( 'is-loading' );
				fetch( u, { credentials: 'same-origin' } ).then( function ( r ) { return r.text(); } ).then( function ( html ) {
					if ( mine !== seq ) { return; } // è arrivata una ricerca più recente
					var doc = new DOMParser().parseFromString( html, 'text/html' );
					var nb = doc.querySelector( '[data-lu3g-results]' ), np = doc.querySelector( '.lu3g-pills' ), op = document.querySelector( '.lu3g-pills' );
					if ( ! nb ) { location.href = u; return; }
					box.innerHTML = nb.innerHTML;
					if ( np && op ) { op.innerHTML = np.innerHTML; }
					history.replaceState( null, '', u );
					form.classList.remove( 'is-loading' );
					box.classList.remove( 'is-loading' );
					sync();
				} ).catch( function () { location.href = u; } );
			}
			if ( q ) {
				q.addEventListener( 'input', function () { form.classList.add( 'is-loading' ); clearTimeout( timer ); timer = setTimeout( run, 350 ); } );
			}
			form.addEventListener( 'change', function ( e ) { if ( 'SELECT' === e.target.tagName ) { clearTimeout( timer ); run(); } } );
			form.addEventListener( 'submit', function ( e ) { e.preventDefault(); clearTimeout( timer ); run(); } );
		}() );
		</script>
		<?php
		self::close();
	}

	/** Esito dell'ultima azione sul cestino. */
	private static function bulk_notice(): void {
		$key = 'lu3g_booking_bulk_' . get_current_user_id();
		$msg = get_transient( $key );
		if ( ! is_string( $msg ) || '' === $msg ) {
			return;
		}
		delete_transient( $key );
		echo '<div class="notice notice-success"><p>' . esc_html( $msg ) . '</p></div>';
	}

	/** Cestino (0.10.8): sposta nel cestino o ripristina più prenotazioni. Le nasconde soltanto: niente si cancella. */
	public static function handle_bulk(): void {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'Non hai il permesso di farlo.', 'lu3g-booking' ), 403 );
		}
		check_admin_referer( 'lu3g_booking_bulk' );
		global $wpdb;
		$t    = LU3G_Booking_DB::table( 'bookings' );
		$op   = 'restore' === ( $_POST['op'] ?? '' ) ? 'restore' : 'trash';
		$ids  = array_values( array_unique( array_filter( array_map( 'absint', (array) wp_unslash( $_POST['ids'] ?? array() ) ) ) ) );
		$done = array();
		$skip = 0;
		foreach ( $ids as $id ) {
			$b = LU3G_Booking_Bookings::get( $id );
			if ( ! $b ) {
				continue;
			}
			if ( 'trash' === $op ) {
				if ( in_array( $b['status'], LU3G_Booking_Bookings::ACTIVE, true ) ) {
					++$skip; // le prenotazioni attive non si nascondono: prima si annullano
					continue;
				}
				$ok = $wpdb->query( $wpdb->prepare( "UPDATE {$t} SET trashed_at = %s WHERE id = %d AND trashed_at IS NULL", current_time( 'mysql', true ), $id ) );
			} else {
				$ok = $wpdb->query( $wpdb->prepare( "UPDATE {$t} SET trashed_at = NULL WHERE id = %d AND trashed_at IS NOT NULL", $id ) );
			}
			if ( $ok ) {
				$done[] = $id;
			}
		}
		$n    = count( $done );
		$user = wp_get_current_user();
		$who  = $user && $user->exists() ? ' da ' . $user->user_login : '';
		if ( $n ) {
			LU3G_Booking_Log::add( sprintf( 'Prenotazioni %s%s: n. %s.', 'trash' === $op ? 'spostate nel cestino' : 'ripristinate dal cestino', $who, implode( ', ', $done ) ) );
		}
		$msg = 'trash' === $op
			? sprintf( _n( '%d prenotazione spostata nel cestino.', '%d prenotazioni spostate nel cestino.', $n, 'lu3g-booking' ), $n )
			: sprintf( _n( '%d prenotazione ripristinata.', '%d prenotazioni ripristinate.', $n, 'lu3g-booking' ), $n );
		if ( $skip ) {
			$msg .= ' ' . sprintf( _n( '%d è ancora attiva e non è stata spostata: annullala prima dalla sua scheda.', '%d sono ancora attive e non sono state spostate: annullale prima dalla loro scheda.', $skip, 'lu3g-booking' ), $skip );
		}
		set_transient( 'lu3g_booking_bulk_' . get_current_user_id(), $msg, MINUTE_IN_SECONDS );
		wp_safe_redirect( self::url( '-list', 'trash' === $op ? array() : array( 'cestino' => 1 ) ) );
		exit;
	}

	private static function page_detail( int $id ): void {
		global $wpdb;
		$b = LU3G_Booking_Bookings::get( $id );
		self::open( $b ? sprintf( __( 'Prenotazione #%d', 'lu3g-booking' ), $id ) : __( 'Prenotazione non trovata', 'lu3g-booking' ), self::url( '-list' ) );
		if ( ! $b ) {
			self::close();
			return;
		}
		$log = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . LU3G_Booking_DB::table( 'log' ) . ' WHERE booking_id = %d ORDER BY id ASC', $id ), ARRAY_A );
		$balance = (int) $b['amount_total'] - (int) $b['amount_paid'];
		?>
		<?php
		$done = sanitize_key( wp_unslash( $_GET['lu3g_annullata'] ?? '' ) );
		if ( 'ok' === $done ) {
			echo '<div class="notice notice-success"><p>' . esc_html__( 'Prenotazione annullata: date liberate sul sito e su Beds24.', 'lu3g-booking' ) . '</p></div>';
		} elseif ( 'rimborso' === $done ) {
			echo '<div class="notice notice-success"><p>' . esc_html( sprintf( __( 'Prenotazione annullata e %s rimborsati: date liberate sul sito e su Beds24. L\'ospite vede il rimborso sul conto in qualche giorno.', 'lu3g-booking' ), LU3G_Booking_Pricing::format( (int) $b['amount_paid'] ) ) ) . '</p></div>';
		} elseif ( 'err' === $done ) {
			$msg = (string) get_transient( 'lu3g_booking_cancel_msg_' . get_current_user_id() );
			echo '<div class="notice notice-warning"><p>' . esc_html( $msg ?: __( 'Annullamento non riuscito.', 'lu3g-booking' ) ) . '</p></div>';
		}
		$new = sanitize_key( wp_unslash( $_GET['lu3g_nuova'] ?? '' ) );
		if ( 'ok' === $new ) {
			echo '<div class="notice notice-success"><p>' . esc_html( 'confermata' === $b['status'] ? __( 'Prenotazione inserita: date chiuse nel sito e confermata in Beds24 (e da lì sui portali).', 'lu3g-booking' ) : __( 'Prenotazione inserita e date chiuse nel sito. Beds24 non l\'ha ancora confermata: il sito riprova ogni minuto.', 'lu3g-booking' ) ) . '</p></div>';
		} elseif ( 'mail' === $new ) {
			echo '<div class="notice notice-success"><p>' . esc_html( sprintf( __( 'Prenotazione inserita, date chiuse ovunque e conferma inviata a %s.', 'lu3g-booking' ), $b['email'] ) ) . '</p></div>';
		} elseif ( 'nomail' === $new ) {
			echo '<div class="notice notice-warning"><p>' . esc_html__( 'Prenotazione inserita, ma l\'email di conferma non è partita: riprova con "Reinvia conferma".', 'lu3g-booking' ) . '</p></div>';
		}
		$cash = sanitize_key( wp_unslash( $_GET['lu3g_incasso'] ?? '' ) );
		if ( 'ok' === $cash ) {
			echo '<div class="notice notice-success"><p>' . esc_html__( 'Incasso registrato.', 'lu3g-booking' ) . '</p></div>';
		} elseif ( 'err' === $cash ) {
			$msg = (string) get_transient( 'lu3g_booking_pay_msg_' . get_current_user_id() );
			echo '<div class="notice notice-warning"><p>' . esc_html( $msg ?: __( 'Incasso non registrato.', 'lu3g-booking' ) ) . '</p></div>';
		}
		$sent = sanitize_key( wp_unslash( $_GET['lu3g_reinviata'] ?? '' ) );
		if ( 'ok' === $sent ) {
			echo '<div class="notice notice-success"><p>' . esc_html( sprintf( __( 'Conferma reinviata a %s.', 'lu3g-booking' ), $b['email'] ) ) . '</p></div>';
		} elseif ( 'err' === $sent ) {
			echo '<div class="notice notice-warning"><p>' . esc_html__( 'Il sito non è riuscito a inviare l\'email. Controlla l\'invio della posta (plugin SMTP) e riprova.', 'lu3g-booking' ) . '</p></div>';
		}
		?>
		<div class="lu3g-detail-head">
			<?php self::badge( $b['status'] ); ?>
			<span class="lu3g-muted"><?php echo esc_html( self::status_help( $b ) ); ?></span>
		</div>

		<div class="lu3g-cols lu3g-cols--3">
			<section class="lu3g-card">
				<header class="lu3g-card__head"><h2><?php esc_html_e( 'Soggiorno', 'lu3g-booking' ); ?></h2></header>
				<div class="lu3g-kv">
					<?php
					self::kv( __( 'Alloggio', 'lu3g-booking' ), '<a href="' . esc_url( (string) get_edit_post_link( (int) $b['dimora_id'] ) ) . '">' . esc_html( get_the_title( (int) $b['dimora_id'] ) ) . '</a>' );
					self::kv( __( 'Arrivo', 'lu3g-booking' ), esc_html( self::long_date( $b['arrival'] ) ) );
					self::kv( __( 'Partenza', 'lu3g-booking' ), esc_html( self::long_date( $b['departure'] ) ) );
					self::kv( __( 'Notti', 'lu3g-booking' ), (string) LU3G_Booking_Pricing::nights( $b['arrival'], $b['departure'] ) );
					self::kv( __( 'Ospiti', 'lu3g-booking' ), (string) (int) $b['guests'] );
					?>
				</div>
			</section>

			<section class="lu3g-card">
				<header class="lu3g-card__head"><h2><?php esc_html_e( 'Ospite', 'lu3g-booking' ); ?></h2></header>
				<div class="lu3g-kv">
					<?php
					self::kv( __( 'Nome', 'lu3g-booking' ), esc_html( $b['first_name'] . ' ' . $b['last_name'] ) );
					self::kv( __( 'Email', 'lu3g-booking' ), '<a href="mailto:' . esc_attr( $b['email'] ) . '">' . esc_html( $b['email'] ) . '</a>' );
					self::kv( __( 'Telefono', 'lu3g-booking' ), $b['phone'] ? '<a href="tel:' . esc_attr( preg_replace( '/[^0-9+]/', '', $b['phone'] ) ) . '">' . esc_html( $b['phone'] ) . '</a>' : '—' );
					?>
				</div>
				<?php if ( $b['notes'] ) : ?>
					<blockquote class="lu3g-note"><?php echo nl2br( esc_html( $b['notes'] ) ); ?></blockquote>
				<?php endif; ?>
			</section>

			<section class="lu3g-card">
				<header class="lu3g-card__head"><h2><?php esc_html_e( 'Pagamento', 'lu3g-booking' ); ?></h2></header>
				<div class="lu3g-kv">
					<?php
					self::kv( __( 'Soggiorno', 'lu3g-booking' ), esc_html( LU3G_Booking_Pricing::format( (int) $b['amount_stay'] ) ) );
					if ( (int) $b['amount_tax'] ) {
						self::kv( __( 'Tassa di soggiorno', 'lu3g-booking' ), esc_html( LU3G_Booking_Pricing::format( (int) $b['amount_tax'] ) ) );
					}
					self::kv( '<strong>' . esc_html__( 'Totale', 'lu3g-booking' ) . '</strong>', '<strong>' . esc_html( LU3G_Booking_Pricing::format( (int) $b['amount_total'] ) ) . '</strong>' );
					self::kv( __( 'Pagato', 'lu3g-booking' ), esc_html( LU3G_Booking_Pricing::format( (int) $b['amount_paid'] ) ) );
					if ( $balance > 0 && in_array( $b['status'], array( 'pagata', 'confermata' ), true ) ) {
						self::kv( __( 'Saldo da incassare', 'lu3g-booking' ), '<span class="lu3g-warn">' . esc_html( LU3G_Booking_Pricing::format( $balance ) ) . '</span>' );
					}
					self::kv( __( 'Metodo', 'lu3g-booking' ), esc_html( LU3G_Booking_Bookings::method_label( $b ) ) . ( LU3G_Booking_Bookings::is_manual( $b ) ? '<span class="lu3g-sub">' . esc_html__( 'Prenotazione inserita a mano', 'lu3g-booking' ) . '</span>' : '' ) );
					self::kv( __( 'Riferimento', 'lu3g-booking' ), self::payment_link( $b ) );
					self::kv( __( 'Beds24', 'lu3g-booking' ), $b['channel_ref'] ? '<code>' . esc_html( $b['channel_ref'] ) . '</code>' : '—' );
					?>
				</div>
			</section>
		</div>

		<section class="lu3g-card">
			<header class="lu3g-card__head"><h2><?php esc_html_e( 'Cronologia', 'lu3g-booking' ); ?></h2></header>
			<ol class="lu3g-timeline">
				<li><time><?php echo esc_html( self::local_time( $b['created_at'] ) ); ?></time><span><?php esc_html_e( 'Richiesta ricevuta dal sito', 'lu3g-booking' ); ?></span></li>
				<?php foreach ( $log as $r ) : ?>
					<li class="is-<?php echo esc_attr( $r['level'] ); ?>"><time><?php echo esc_html( self::local_time( $r['created_at'] ) ); ?></time><span><?php echo esc_html( $r['message'] ); ?></span></li>
				<?php endforeach; ?>
			</ol>
		</section>

		<?php if ( in_array( $b['status'], array( 'pagata', 'confermata' ), true ) && $balance > 0 ) : ?>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="lu3g-card lu3g-pay">
				<input type="hidden" name="action" value="lu3g_booking_payment">
				<input type="hidden" name="id" value="<?php echo (int) $b['id']; ?>">
				<?php wp_nonce_field( 'lu3g_booking_payment_' . (int) $b['id'] ); ?>
				<?php self::form_context(); ?>
				<header class="lu3g-card__head"><h2><?php esc_html_e( 'Registra un incasso', 'lu3g-booking' ); ?></h2><span class="lu3g-warn"><?php echo esc_html( sprintf( __( 'da incassare %s', 'lu3g-booking' ), LU3G_Booking_Pricing::format( $balance ) ) ); ?></span></header>
				<div class="lu3g-pay__row">
					<label><span><?php esc_html_e( 'Importo (€)', 'lu3g-booking' ); ?></span><input type="text" name="importo" inputmode="decimal" value="<?php echo esc_attr( number_format( $balance / 100, 2, ',', '' ) ); ?>" required></label>
					<label><span><?php esc_html_e( 'Metodo', 'lu3g-booking' ); ?></span><?php echo self::methods_select( 'metodo', LU3G_Booking_Bookings::is_manual( $b ) ? (string) $b['provider'] : 'contanti' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- già sanificato ?></label>
					<button type="submit" class="button button-primary"><?php esc_html_e( 'Registra', 'lu3g-booking' ); ?></button>
				</div>
				<p class="lu3g-help"><?php esc_html_e( 'Per il saldo all\'arrivo, un bonifico arrivato, un assegno incassato. L\'importo si somma al pagato e finisce nella cronologia e in Beds24.', 'lu3g-booking' ); ?></p>
			</form>
		<?php endif; ?>

		<?php if ( in_array( $b['status'], array( 'pagata', 'confermata' ), true ) && '' !== (string) $b['email'] && ( (int) $b['amount_paid'] > 0 || LU3G_Booking_Bookings::is_manual( $b ) ) ) : ?>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="lu3g-resend">
				<input type="hidden" name="action" value="lu3g_booking_resend">
				<input type="hidden" name="id" value="<?php echo (int) $b['id']; ?>">
				<?php wp_nonce_field( 'lu3g_booking_resend_' . (int) $b['id'] ); ?>
				<?php self::form_context(); ?>
				<button type="submit" class="button"><?php esc_html_e( 'Reinvia conferma all\'ospite', 'lu3g-booking' ); ?></button>
				<span class="lu3g-help"><?php echo esc_html( sprintf( __( 'Rimanda a %s l\'email con il riepilogo della prenotazione.', 'lu3g-booking' ), $b['email'] ) ); ?></span>
			</form>
		<?php endif; ?>

		<?php if ( in_array( $b['status'], LU3G_Booking_Bookings::ACTIVE, true ) ) : ?>
			<?php $paid = (int) $b['amount_paid'] > 0 && $b['payment_ref']; ?>
			<div class="lu3g-cancel">
				<button type="button" class="button button-secondary lu3g-cancel__btn" onclick="document.getElementById('lu3g-cancel-dialog').showModal()"><?php esc_html_e( 'Annulla prenotazione', 'lu3g-booking' ); ?></button>
				<span class="lu3g-help"><?php echo esc_html( $paid ? __( 'Libera le date sul sito e su Beds24 (la prenotazione resta nello storico). Puoi rimborsare anche il pagamento.', 'lu3g-booking' ) : __( 'Libera le date sul sito e su Beds24 (la prenotazione resta nello storico).', 'lu3g-booking' ) ); ?></span>
			</div>
			<dialog id="lu3g-cancel-dialog" class="lu3g-modal" aria-labelledby="lu3g-cancel-title" onclick="if(event.target===this)this.close()">
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="lu3g-modal__box">
					<h2 id="lu3g-cancel-title" class="lu3g-modal__title"><?php echo esc_html( sprintf( __( 'Annullare la prenotazione #%d?', 'lu3g-booking' ), (int) $b['id'] ) ); ?></h2>
					<p class="lu3g-modal__text"><?php echo esc_html( sprintf( __( '%1$s, %2$s. Le date tornano libere sul sito e su Beds24; la prenotazione resta nello storico.', 'lu3g-booking' ), trim( $b['first_name'] . ' ' . $b['last_name'] ), self::range_label( $b ) ) ); ?></p>
					<?php if ( $paid ) : ?>
						<label class="lu3g-modal__check">
							<input type="checkbox" name="rimborso" value="1" checked>
							<span><?php echo esc_html( sprintf( __( 'Rimborsa anche %1$s all\'ospite con %2$s', 'lu3g-booking' ), LU3G_Booking_Pricing::format( (int) $b['amount_paid'] ), 'paypal' === $b['provider'] ? 'PayPal' : 'Stripe' ) ); ?></span>
						</label>
						<p class="lu3g-modal__warn"><?php esc_html_e( 'Il rimborso non si può annullare. Ospite e gestore ricevono un\'email di conferma del rimborso. Senza la spunta il pagamento resta incassato e lo rimborsi tu, se serve, da Stripe o PayPal.', 'lu3g-booking' ); ?></p>
					<?php endif; ?>
					<input type="hidden" name="action" value="lu3g_booking_cancel">
					<input type="hidden" name="id" value="<?php echo (int) $b['id']; ?>">
					<?php wp_nonce_field( 'lu3g_booking_cancel_' . (int) $b['id'] ); ?>
					<?php self::form_context(); ?>
					<div class="lu3g-modal__actions">
						<button type="button" class="button" autofocus onclick="this.closest('dialog').close()"><?php esc_html_e( 'Torna indietro', 'lu3g-booking' ); ?></button>
						<button type="submit" class="button button-primary lu3g-modal__danger"><?php esc_html_e( 'Sì, annulla', 'lu3g-booking' ); ?></button>
					</div>
				</form>
			</dialog>
		<?php else : ?>
			<p class="lu3g-help"><?php esc_html_e( 'Rimborsi e cancellazioni si fanno a mano dal pannello Stripe o PayPal e in Beds24.', 'lu3g-booking' ); ?></p>
		<?php endif; ?>
		<?php
		self::close();
	}

	/** Pulsante "Annulla prenotazione" della scheda. */
	public static function handle_cancel(): void {
		$id = absint( $_POST['id'] ?? 0 );
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'Non hai il permesso di farlo.', 'lu3g-booking' ), 403 );
		}
		check_admin_referer( 'lu3g_booking_cancel_' . $id );
		$refund = ! empty( $_POST['rimborso'] );
		$res    = LU3G_Booking_Bookings::cancel_by_admin( $id, $refund );
		$back   = self::url( '-list', array( 'id' => $id, 'lu3g_annullata' => is_wp_error( $res ) ? 'err' : ( $refund ? 'rimborso' : 'ok' ) ) );
		if ( is_wp_error( $res ) ) {
			set_transient( 'lu3g_booking_cancel_msg_' . get_current_user_id(), $res->get_error_message(), MINUTE_IN_SECONDS );
		}
		wp_safe_redirect( $back );
		exit;
	}

	/** Pulsante "Reinvia conferma all'ospite" della scheda. */
	public static function handle_resend(): void {
		$id = absint( $_POST['id'] ?? 0 );
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'Non hai il permesso di farlo.', 'lu3g-booking' ), 403 );
		}
		check_admin_referer( 'lu3g_booking_resend_' . $id );
		$b  = LU3G_Booking_Bookings::get( $id );
		$ok = $b && in_array( $b['status'], array( 'pagata', 'confermata' ), true ) && '' !== (string) $b['email']
			&& ( (int) $b['amount_paid'] > 0 || LU3G_Booking_Bookings::is_manual( $b ) )
			&& LU3G_Booking_Emails::guest_confirmation( $b );
		if ( $b ) {
			$user = wp_get_current_user();
			$who  = $user && $user->exists() ? ' da ' . $user->user_login : '';
			$ok ? LU3G_Booking_Log::add( 'Conferma reinviata a ' . $b['email'] . $who . '.', $id )
				: LU3G_Booking_Log::error( 'Reinvio della conferma a ' . $b['email'] . ' non riuscito.', $id );
		}
		wp_safe_redirect( self::url( '-list', array( 'id' => $id, 'lu3g_reinviata' => $ok ? 'ok' : 'err' ) ) );
		exit;
	}

	/* =========================================================
	 * Nuova prenotazione inserita a mano (0.10.0)
	 * ========================================================= */

	private static function methods_select( string $name, string $value ): string {
		$html = '<select name="' . esc_attr( $name ) . '">';
		foreach ( LU3G_Booking_Bookings::manual_methods() as $k => $label ) {
			$html .= '<option value="' . esc_attr( $k ) . '"' . selected( $value, $k, false ) . '>' . esc_html( $label ) . '</option>';
		}
		return $html . '</select>';
	}

	public static function page_new(): void {
		self::open( __( 'Nuova prenotazione', 'lu3g-booking' ), self::url( '-list' ) );
		$key  = 'lu3g_booking_new_' . get_current_user_id();
		$prev = get_transient( $key ); // dati e messaggio di un invio non riuscito
		delete_transient( $key );
		$v = is_array( $prev ) ? (array) $prev['data'] : array();
		foreach ( array( 'alloggio', 'arrivo', 'partenza' ) as $k ) {
			if ( ! isset( $v[ $k ] ) && isset( $_GET[ $k ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- solo per precompilare
				$v[ $k ] = sanitize_text_field( wp_unslash( $_GET[ $k ] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			}
		}
		$val   = static fn( string $k, string $d = '' ) => (string) ( $v[ $k ] ?? $d );
		$today = wp_date( 'Y-m-d' );
		$units = LU3G_Booking_Bookings::dimore_main_ids();
		if ( is_array( $prev ) ) {
			echo '<div class="notice notice-warning"><p>' . esc_html( (string) $prev['msg'] ) . '</p></div>';
		}
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="lu3g-new" data-rest="<?php echo esc_url( rest_url( LU3G_Booking_REST::NS . '/gestione/preventivo' ) ); ?>" data-avail="<?php echo esc_url( rest_url( LU3G_Booking_REST::NS . '/disponibilita' ) ); ?>" data-nonce="<?php echo esc_attr( wp_create_nonce( 'wp_rest' ) ); ?>">
			<input type="hidden" name="action" value="lu3g_booking_new">
			<?php wp_nonce_field( 'lu3g_booking_new' ); ?>
			<?php self::form_context(); ?>

			<section class="lu3g-card">
				<header class="lu3g-card__head"><h2><?php esc_html_e( 'Soggiorno', 'lu3g-booking' ); ?></h2></header>
				<div class="lu3g-new__grid">
					<label class="is-wide"><span><?php esc_html_e( 'Alloggio', 'lu3g-booking' ); ?></span>
						<select name="alloggio" required>
							<?php foreach ( $units as $uid ) : ?>
								<option value="<?php echo (int) $uid; ?>" <?php selected( (int) $val( 'alloggio' ), (int) $uid ); ?>><?php echo esc_html( get_the_title( $uid ) ); ?></option>
							<?php endforeach; ?>
						</select>
					</label>
					<label><span><?php esc_html_e( 'Arrivo', 'lu3g-booking' ); ?></span><input type="date" name="arrivo" data-dp="start" data-dp-pair="partenza" value="<?php echo esc_attr( $val( 'arrivo' ) ); ?>" min="<?php echo esc_attr( wp_date( 'Y-m-d', time() - DAY_IN_SECONDS * 30 ) ); ?>" required></label>
					<label><span><?php esc_html_e( 'Partenza', 'lu3g-booking' ); ?></span><input type="date" name="partenza" data-dp="end" data-dp-pair="arrivo" value="<?php echo esc_attr( $val( 'partenza' ) ); ?>" min="<?php echo esc_attr( $today ); ?>" required></label>
					<label><span><?php esc_html_e( 'Ospiti', 'lu3g-booking' ); ?></span><input type="number" name="ospiti" min="1" max="30" step="1" inputmode="numeric" value="<?php echo esc_attr( $val( 'ospiti', '2' ) ); ?>" required></label>
				</div>
				<p class="lu3g-new__check" aria-live="polite"></p>
			</section>

			<section class="lu3g-card">
				<header class="lu3g-card__head"><h2><?php esc_html_e( 'Cliente', 'lu3g-booking' ); ?></h2></header>
				<div class="lu3g-new__grid">
					<label><span><?php esc_html_e( 'Nome', 'lu3g-booking' ); ?></span><input type="text" name="nome" value="<?php echo esc_attr( $val( 'nome' ) ); ?>" autocomplete="off" required></label>
					<label><span><?php esc_html_e( 'Cognome', 'lu3g-booking' ); ?></span><input type="text" name="cognome" value="<?php echo esc_attr( $val( 'cognome' ) ); ?>" autocomplete="off" required></label>
					<label><span><?php esc_html_e( 'Email (facoltativa)', 'lu3g-booking' ); ?></span><input type="email" name="email" value="<?php echo esc_attr( $val( 'email' ) ); ?>" autocomplete="off"></label>
					<label><span><?php esc_html_e( 'Telefono', 'lu3g-booking' ); ?></span><input type="tel" name="telefono" value="<?php echo esc_attr( $val( 'telefono' ) ); ?>" autocomplete="off"></label>
					<label class="is-wide"><span><?php esc_html_e( 'Note (facoltative)', 'lu3g-booking' ); ?></span><textarea name="note" rows="2"><?php echo esc_textarea( $val( 'note' ) ); ?></textarea></label>
				</div>
			</section>

			<section class="lu3g-card">
				<header class="lu3g-card__head"><h2><?php esc_html_e( 'Pagamento', 'lu3g-booking' ); ?></h2></header>
				<div class="lu3g-new__grid">
					<label><span><?php esc_html_e( 'Totale (€)', 'lu3g-booking' ); ?></span><input type="text" name="totale" inputmode="decimal" value="<?php echo esc_attr( $val( 'totale' ) ); ?>" placeholder="<?php esc_attr_e( 'prezzo del listino', 'lu3g-booking' ); ?>"></label>
					<label><span><?php esc_html_e( 'Già incassato (€)', 'lu3g-booking' ); ?></span><input type="text" name="incassato" inputmode="decimal" value="<?php echo esc_attr( $val( 'incassato' ) ); ?>" placeholder="0"></label>
					<label class="is-wide"><span><?php esc_html_e( 'Metodo di pagamento', 'lu3g-booking' ); ?></span><?php echo self::methods_select( 'metodo', $val( 'metodo', 'bonifico' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- già sanificato ?></label>
				</div>
				<p class="lu3g-help"><?php esc_html_e( 'Totale vuoto = prezzo del listino di Beds24 per quelle date. Quello che manca da incassare resta come saldo e lo registri dalla scheda quando arriva.', 'lu3g-booking' ); ?></p>
				<label class="lu3g-modal__check lu3g-new__mail"><input type="checkbox" name="invia" value="1" <?php checked( ! is_array( $prev ) || ! empty( $v['invia'] ) ); ?>><span><?php esc_html_e( 'Invia la conferma al cliente via email', 'lu3g-booking' ); ?></span></label>
			</section>

			<div class="lu3g-new__foot">
				<button type="submit" class="button button-primary"><?php esc_html_e( 'Inserisci e chiudi le date', 'lu3g-booking' ); ?></button>
				<span class="lu3g-help"><?php esc_html_e( 'Le date si chiudono nel sito e in Beds24, e da lì su Airbnb e Booking.com.', 'lu3g-booking' ); ?></span>
			</div>
		</form>
		<?php
		self::close();
	}

	public static function handle_new(): void {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'Non hai il permesso di farlo.', 'lu3g-booking' ), 403 );
		}
		check_admin_referer( 'lu3g_booking_new' );
		$fields = array( 'alloggio', 'arrivo', 'partenza', 'ospiti', 'nome', 'cognome', 'email', 'telefono', 'note', 'totale', 'incassato', 'metodo', 'invia' );
		$in     = array();
		foreach ( $fields as $f ) {
			$in[ $f ] = 'note' === $f ? sanitize_textarea_field( wp_unslash( $_POST[ $f ] ?? '' ) ) : sanitize_text_field( wp_unslash( $_POST[ $f ] ?? '' ) );
		}
		$id = LU3G_Booking_Bookings::create_manual( $in );
		if ( is_wp_error( $id ) ) {
			set_transient( 'lu3g_booking_new_' . get_current_user_id(), array( 'msg' => $id->get_error_message(), 'data' => $in ), 10 * MINUTE_IN_SECONDS );
			wp_safe_redirect( self::url( '-list', array( 'nuova' => 1 ) ) );
			exit;
		}
		$flag = 'ok';
		$b    = LU3G_Booking_Bookings::get( $id );
		if ( ! empty( $in['invia'] ) && $b && '' !== (string) $b['email'] ) {
			$sent = LU3G_Booking_Emails::guest_confirmation( $b );
			$sent ? LU3G_Booking_Log::add( 'Conferma inviata a ' . $b['email'] . '.', $id ) : LU3G_Booking_Log::error( 'Invio della conferma a ' . $b['email'] . ' non riuscito.', $id );
			$flag = $sent ? 'mail' : 'nomail';
		}
		wp_safe_redirect( self::url( '-list', array( 'id' => $id, 'lu3g_nuova' => $flag ) ) );
		exit;
	}

	public static function handle_payment(): void {
		$id = absint( $_POST['id'] ?? 0 );
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'Non hai il permesso di farlo.', 'lu3g-booking' ), 403 );
		}
		check_admin_referer( 'lu3g_booking_payment_' . $id );
		$res = LU3G_Booking_Bookings::add_payment( $id, sanitize_text_field( wp_unslash( $_POST['importo'] ?? '' ) ), sanitize_key( wp_unslash( $_POST['metodo'] ?? '' ) ) );
		if ( is_wp_error( $res ) ) {
			set_transient( 'lu3g_booking_pay_msg_' . get_current_user_id(), $res->get_error_message(), MINUTE_IN_SECONDS );
		}
		wp_safe_redirect( self::url( '-list', array( 'id' => $id, 'lu3g_incasso' => is_wp_error( $res ) ? 'err' : 'ok' ) ) );
		exit;
	}

	/** Prezzo del listino e disponibilità per il modulo "Nuova prenotazione" (solo per chi gestisce le prenotazioni). */
	public static function rest(): void {
		register_rest_route( LU3G_Booking_REST::NS, '/gestione/preventivo', array(
			'methods'             => 'GET',
			'permission_callback' => static fn() => current_user_can( self::CAP ),
			'callback'            => array( __CLASS__, 'rest_quote' ),
		) );
	}

	public static function rest_quote( WP_REST_Request $r ): WP_REST_Response {
		$unit = absint( $r->get_param( 'alloggio' ) );
		$a    = (string) $r->get_param( 'arrivo' );
		$d    = (string) $r->get_param( 'partenza' );
		$g    = max( 1, absint( $r->get_param( 'ospiti' ) ) );
		$ok   = static fn( string $x ) => (bool) preg_match( '/^\d{4}-\d{2}-\d{2}$/', $x ) && gmdate( 'Y-m-d', (int) strtotime( $x ) ) === $x;
		if ( ! $unit || ! $ok( $a ) || ! $ok( $d ) || $d <= $a ) {
			return new WP_REST_Response( array( 'ok' => false ) );
		}
		$nights = LU3G_Booking_Pricing::nights( $a, $d );
		if ( $nights > 366 ) {
			return new WP_REST_Response( array( 'ok' => false ) );
		}
		$busy = LU3G_Booking_Bookings::unavailable_nights( $unit, $a, gmdate( 'Y-m-d', strtotime( $d . ' -1 day' ) ) );
		$q    = LU3G_Booking_Pricing::quote( $unit, $a, $d, $g );
		return new WP_REST_Response( array(
			'ok'       => true,
			'notti'    => $nights,
			'errore'   => is_wp_error( $busy ) ? $busy->get_error_message() : '',
			'occupate' => is_wp_error( $busy ) ? array() : array_values( array_map( static fn( $n ) => wp_date( 'j M', strtotime( $n . ' 12:00:00' ) ), (array) $busy ) ),
			'totale'   => is_wp_error( $q ) ? '' : number_format( $q['total'] / 100, 2, ',', '' ),
			'listino'  => is_wp_error( $q ) ? '' : LU3G_Booking_Pricing::format( (int) $q['total'] ),
		) );
	}

	/* =========================================================
	 * Impostazioni
	 * ========================================================= */

	private static function tabs(): array {
		return array(
			'generale'  => __( 'Generale', 'lu3g-booking' ),
			'pagamenti' => __( 'Pagamenti e prezzi', 'lu3g-booking' ),
			'channel'   => __( 'Channel manager', 'lu3g-booking' ),
			'aspetto'   => __( 'Aspetto', 'lu3g-booking' ),
		);
	}

	public static function page_settings(): void {
		$tabs = self::tabs();
		$tab  = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'generale';
		$tab  = isset( $tabs[ $tab ] ) ? $tab : 'generale';
		$s    = LU3G_Booking_Settings::all();
		$n    = LU3G_Booking_Settings::OPTION;

		self::open( __( 'Impostazioni', 'lu3g-booking' ) );
		if ( isset( $_GET['settings-updated'] ) ) {
			echo '<div class="lu3g-flash">' . esc_html__( 'Impostazioni salvate.', 'lu3g-booking' ) . '</div>';
		}
		?>
		<nav class="lu3g-tabs">
			<?php foreach ( $tabs as $k => $label ) : ?>
				<a class="<?php echo $tab === $k ? 'is-current' : ''; ?>" href="<?php echo esc_url( self::url( '-settings', array( 'tab' => $k ) ) ); ?>"><?php echo esc_html( $label ); ?></a>
			<?php endforeach; ?>
		</nav>

		<form method="post" action="options.php" class="lu3g-card lu3g-form">
			<?php settings_fields( 'lu3g_booking' ); ?>
			<input type="hidden" name="<?php echo esc_attr( $n ); ?>[_tab]" value="<?php echo esc_attr( $tab ); ?>">
			<input type="hidden" name="_wp_http_referer" value="<?php echo esc_attr( self::url( '-settings', array( 'tab' => $tab ) ) ); ?>">

			<?php if ( 'generale' === $tab ) : ?>
				<?php
				self::field( __( 'Nome della struttura', 'lu3g-booking' ), self::input( "{$n}[brand_name]", get_option( $n )['brand_name'] ?? '', 'text', get_bloginfo( 'name' ) ), __( 'Usato nelle email e nella pagina di pagamento. Vuoto = nome del sito.', 'lu3g-booking' ) );
				self::field( __( 'Email del gestore', 'lu3g-booking' ), self::input( "{$n}[manager_email]", $s['manager_email'], 'email' ), __( 'Riceve una copia di ogni prenotazione e gli avvisi di problemi.', 'lu3g-booking' ) );
				self::field( __( 'Pagina di esito', 'lu3g-booking' ), wp_dropdown_pages( array( 'name' => "{$n}[result_page_id]", 'selected' => (int) $s['result_page_id'], 'show_option_none' => __( '— scegli —', 'lu3g-booking' ), 'option_none_value' => 0, 'echo' => 0 ) ), __( 'La pagina che contiene lo shortcode [lu3g_booking_result]. L\'ospite ci arriva dopo il pagamento.', 'lu3g-booking' ) );
				self::field( __( 'Indirizzo della Privacy Policy', 'lu3g-booking' ), self::input( "{$n}[privacy_url]", $s['privacy_url'], 'url' ) );
				self::field( __( 'Titolare del trattamento', 'lu3g-booking' ), self::input( "{$n}[privacy_holder]", $s['privacy_holder'], 'text', __( 'es. Mario Rossi, C.F. RSSMRA… oppure Rossi S.r.l., P.IVA 01234567890', 'lu3g-booking' ) ), __( 'Compare nel consenso privacy del modulo: "Dichiaro di aver preso visione dell\'informativa sulla privacy fornitami dal titolare del trattamento dei dati (…) ai sensi dell\'art. 13 del Reg. UE 2016/679…". Vuoto = "Ho letto e accetto la Privacy Policy".', 'lu3g-booking' ) );
				self::field( __( 'Pagina di contatto', 'lu3g-booking' ), self::input( "{$n}[contact_url]", $s['contact_url'], 'url' ), __( 'Il link "Scrivici" che l\'ospite vede se la disponibilità non si legge o la prenotazione online non è attiva. Vuoto = nessun link.', 'lu3g-booking' ) );
				self::section( __( 'Alloggi', 'lu3g-booking' ) );
				self::field( __( 'Tipo di contenuto', 'lu3g-booking' ), self::select( "{$n}[post_type]", $s['post_type'], self::post_types() ), __( 'Il tipo di contenuto che rappresenta gli alloggi prenotabili.', 'lu3g-booking' ) );
				self::field( __( 'Campo "ospiti massimi"', 'lu3g-booking' ), self::input( "{$n}[meta_guests]", $s['meta_guests'] ), __( 'Nome del campo personalizzato con il numero massimo di ospiti (se vuoto: 10).', 'lu3g-booking' ) );
				self::field( __( 'Campo "non disponibile"', 'lu3g-booking' ), self::input( "{$n}[meta_unavailable]", $s['meta_unavailable'] ), __( 'Interruttore (es. JetEngine switcher): se attivo, il calendario dell\'alloggio mostra un avviso al posto del modulo e il sito rifiuta preventivi e prenotazioni. Con WPML basta attivarlo nella lingua principale.', 'lu3g-booking' ) );
				self::section( __( 'Regole di prenotazione', 'lu3g-booking' ) );
				self::field( __( 'Soggiorno minimo', 'lu3g-booking' ), self::input( "{$n}[min_nights]", $s['min_nights'], 'number' ) . ' ' . esc_html__( 'notti', 'lu3g-booking' ) );
				self::field( __( 'Prenotabile fino a', 'lu3g-booking' ), self::input( "{$n}[max_days_ahead]", $s['max_days_ahead'], 'number' ) . ' ' . esc_html__( 'giorni da oggi', 'lu3g-booking' ), __( 'Il calendario mostra al massimo 13 mesi.', 'lu3g-booking' ) );
				self::field( __( 'Blocco delle date', 'lu3g-booking' ), self::input( "{$n}[hold_minutes]", $s['hold_minutes'], 'number' ) . ' ' . esc_html__( 'minuti', 'lu3g-booking' ), __( 'Quanto restano bloccate le date mentre l\'ospite paga. Minimo 30 (limite di Stripe).', 'lu3g-booking' ) );
				self::section( __( 'Dashboard prenotazioni nel sito', 'lu3g-booking' ) );
				self::field( __( 'Indirizzo', 'lu3g-booking' ), '<a href="' . esc_url( LU3G_Booking_Dashboard::url() ) . '">' . esc_html( LU3G_Booking_Dashboard::url() ) . '</a>', __( 'Panoramica, prenotazioni, calendario e registro, comodi da telefono. Solo amministratori ed editori dopo l\'accesso: per gli altri la pagina non esiste.', 'lu3g-booking' ) );
				self::field( __( 'Pulsante nel menu', 'lu3g-booking' ), self::toggle( "{$n}[dashboard_menu]", (bool) $s['dashboard_menu'], __( 'Mostra "Dashboard prenotazioni" nel menu del sito', 'lu3g-booking' ), __( 'solo a chi può usare la dashboard', 'lu3g-booking' ) ), __( 'Per amministratori ed editori il pulsante indicato qui sotto cambia testo e porta alla dashboard. I visitatori vedono il menu di sempre.', 'lu3g-booking' ) );
				self::field( __( 'Pulsante da sostituire', 'lu3g-booking' ), self::input( "{$n}[dashboard_selector]", $s['dashboard_selector'] ), __( 'Selettore CSS dei pulsanti del menu (anche quello da telefono). Di solito non va cambiato.', 'lu3g-booking' ) );
				?>
			<?php elseif ( 'pagamenti' === $tab ) : ?>
				<?php
				self::field( __( 'Metodi di pagamento', 'lu3g-booking' ),
					self::toggle( "{$n}[stripe_enabled]", (bool) $s['stripe_enabled'], __( 'Stripe (carte)', 'lu3g-booking' ), LU3G_Booking_Stripe::configured() ? ( ( LU3G_Booking_Stripe::test_mode() ? __( 'chiavi di test', 'lu3g-booking' ) : __( 'chiavi live', 'lu3g-booking' ) ) . ' · ' . ( LU3G_Booking_Stripe::embedded() ? __( 'pagamento nel sito', 'lu3g-booking' ) : __( 'pagina di Stripe', 'lu3g-booking' ) ) ) : __( 'chiavi mancanti', 'lu3g-booking' ) )
					. self::toggle( "{$n}[paypal_enabled]", (bool) $s['paypal_enabled'], 'PayPal', LU3G_Booking_PayPal::configured() ? ( 'live' === LU3G_Booking_Settings::secret( 'LU3G_BOOKING_PAYPAL_ENV' ) ? __( 'live', 'lu3g-booking' ) : __( 'sandbox', 'lu3g-booking' ) ) : __( 'chiavi mancanti', 'lu3g-booking' ) ),
					__( 'Un metodo compare nel modulo solo se è attivo qui e le sue chiavi sono in wp-config.php.', 'lu3g-booking' )
				);
				self::field( __( 'Pagamento online', 'lu3g-booking' ), self::select( "{$n}[payment_mode]", $s['payment_mode'], array( 'full' => __( 'Totale alla prenotazione', 'lu3g-booking' ), 'deposit' => __( 'Acconto', 'lu3g-booking' ) ) ) . ' <span class="lu3g-inline">' . self::input( "{$n}[deposit_percent]", $s['deposit_percent'], 'number' ) . ' ' . esc_html__( '% di acconto', 'lu3g-booking' ) . '</span>', __( 'Con l\'acconto il saldo si incassa a parte (in struttura o con un link di pagamento).', 'lu3g-booking' ) );
				self::section( __( 'Tassa di soggiorno', 'lu3g-booking' ) );
				self::field( __( 'Modalità', 'lu3g-booking' ), self::select( "{$n}[tax_mode]", $s['tax_mode'], array( 'none' => __( 'Non indicata', 'lu3g-booking' ), 'onsite' => __( 'Indicata, pagata in struttura', 'lu3g-booking' ), 'online' => __( 'Inclusa nel pagamento online', 'lu3g-booking' ) ) ) );
				self::field( __( 'Importo', 'lu3g-booking' ), str_replace( 'regular-text', 'small-text', self::input( "{$n}[tax_per_night]", $s['tax_per_night'], 'text' ) ) . ' ' . esc_html__( '€ per ospite per notte', 'lu3g-booking' ) );
				self::field( __( 'Notti massime tassate', 'lu3g-booking' ), self::input( "{$n}[tax_max_nights]", $s['tax_max_nights'], 'number' ), __( '0 = nessun limite.', 'lu3g-booking' ) );
				self::section( __( 'Solo per le prove (channel "Locale")', 'lu3g-booking' ) );
				self::field( __( 'Campo "prezzo a notte"', 'lu3g-booking' ), self::input( "{$n}[meta_price]", $s['meta_price'] ), __( 'Con Beds24 i prezzi arrivano dalle tariffe di Beds24 e questo campo non si usa.', 'lu3g-booking' ) );
				?>
			<?php elseif ( 'channel' === $tab ) : ?>
				<?php
				self::field( __( 'Channel manager', 'lu3g-booking' ), self::select( "{$n}[channel]", $s['channel'], array( 'locale' => __( 'Locale (solo prove, nessuna sincronizzazione)', 'lu3g-booking' ), 'beds24' => 'Beds24' ) ), __( 'Con Beds24 il calendario del sito, Airbnb e Booking.com restano allineati.', 'lu3g-booking' ) );
				self::field( __( 'Campo "ID camera Beds24"', 'lu3g-booking' ), self::input( "{$n}[meta_room]", $s['meta_room'] ), __( 'Nome del campo personalizzato dell\'alloggio con l\'ID della camera in Beds24.', 'lu3g-booking' ) );
				self::field( __( 'Provenienza', 'lu3g-booking' ), self::input( "{$n}[beds24_referer]", get_option( $n )['beds24_referer'] ?? '', 'text', 'Sito ' . LU3G_Booking_Settings::brand() ), __( 'Come appaiono in Beds24 le prenotazioni arrivate dal sito.', 'lu3g-booking' ) );
				self::section( __( 'Stati delle prenotazioni in Beds24', 'lu3g-booking' ) );
				echo '<p class="lu3g-help lu3g-help--block">' . esc_html__( 'Da verificare con l\'account di prova: lo stato del blocco deve chiudere le date su Booking.com e Airbnb.', 'lu3g-booking' ) . '</p>';
				self::field( __( 'Blocco durante il pagamento', 'lu3g-booking' ), self::input( "{$n}[beds24_status_hold]", $s['beds24_status_hold'] ) );
				self::field( __( 'Confermata', 'lu3g-booking' ), self::input( "{$n}[beds24_status_confirmed]", $s['beds24_status_confirmed'] ) );
				self::field( __( 'Cancellata', 'lu3g-booking' ), self::input( "{$n}[beds24_status_cancelled]", $s['beds24_status_cancelled'] ) );
				?>
			<?php else : ?>
				<?php
				self::field( __( 'Layout del modulo', 'lu3g-booking' ), self::select( "{$n}[layout]", $s['layout'], array( 'wizard' => __( 'Procedura guidata in 4 passi', 'lu3g-booking' ), 'classic' => __( 'Classico, tutto in una pagina', 'lu3g-booking' ) ) ), __( 'Si può cambiare anche per un solo modulo: [lu3g_booking layout="classic"].', 'lu3g-booking' ) );
				self::field( __( 'Colore principale', 'lu3g-booking' ), self::color( "{$n}[color_accent]", $s['color_accent'] ), __( 'Pulsante, date scelte, dettagli. Il testo bianco sopra deve restare leggibile: scegli un colore abbastanza scuro.', 'lu3g-booking' ) );
				self::field( __( 'Colore del testo', 'lu3g-booking' ), self::color( "{$n}[color_text]", $s['color_text'] ) );
				self::field( __( 'Colore di sfondo', 'lu3g-booking' ), self::color( "{$n}[color_bg]", $s['color_bg'] ), __( 'Sfondo di calendario e campi.', 'lu3g-booking' ) );
				self::field( __( 'Arrotondamento angoli', 'lu3g-booking' ), self::input( "{$n}[radius]", $s['radius'], 'number' ) . ' px', __( '0 = angoli vivi.', 'lu3g-booking' ) );
				self::field( __( 'Font dei titoli', 'lu3g-booking' ), self::input( "{$n}[font_heading]", $s['font_heading'] ?? '', 'text', 'Cormorant Garamond' ), __( 'Il nome di un font già caricato dal sito, per esempio quello dei titoli del tema. Vuoto = stesso font del testo.', 'lu3g-booking' ) );
				echo '<p class="lu3g-help lu3g-help--block">' . esc_html__( 'Font del testo e dimensioni arrivano dal tema. Per altri ritocchi si possono sovrascrivere le variabili CSS --lu3g-bk-* (vedi README).', 'lu3g-booking' ) . '</p>';
				?>
				<div class="lu3g-preview" style="<?php echo esc_attr( sprintf( '--a:%s;--t:%s;--b:%s;--r:%dpx', $s['color_accent'], $s['color_text'], $s['color_bg'], (int) $s['radius'] ) ); ?>">
					<span class="lu3g-preview__label"><?php esc_html_e( 'Anteprima', 'lu3g-booking' ); ?></span>
					<div class="lu3g-preview__days"><i>12</i><i class="s">13</i><i class="r">14</i><i class="r">15</i><i class="s">16</i><i class="x">17</i></div>
					<span class="lu3g-preview__btn"><?php esc_html_e( 'Prenota e paga', 'lu3g-booking' ); ?></span>
				</div>
			<?php endif; ?>

			<div class="lu3g-form__foot"><?php submit_button( __( 'Salva le modifiche', 'lu3g-booking' ), 'primary', 'submit', false ); ?></div>
		</form>
		<?php
		self::close();
	}

	/* =========================================================
	 * Registro
	 * ========================================================= */

	public static function page_log(): void {
		global $wpdb;
		$t     = LU3G_Booking_DB::table( 'log' );
		$level = isset( $_GET['livello'] ) ? sanitize_key( wp_unslash( $_GET['livello'] ) ) : '';
		$paged = max( 1, isset( $_GET['paged'] ) ? absint( $_GET['paged'] ) : 1 );
		$per   = 50;
		$where = in_array( $level, array( 'info', 'warning', 'error' ), true ) ? $wpdb->prepare( 'WHERE level = %s', $level ) : '';
		$total = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$t} {$where}" );
		$rows  = $wpdb->get_results( "SELECT * FROM {$t} {$where} ORDER BY id DESC LIMIT {$per} OFFSET " . (int) ( ( $paged - 1 ) * $per ), ARRAY_A );
		$labels = array( '' => __( 'Tutto', 'lu3g-booking' ), 'error' => __( 'Errori', 'lu3g-booking' ), 'warning' => __( 'Avvisi', 'lu3g-booking' ), 'info' => __( 'Informazioni', 'lu3g-booking' ) );

		self::open( __( 'Registro', 'lu3g-booking' ) );
		?>
		<nav class="lu3g-pills">
			<?php foreach ( $labels as $k => $label ) : ?>
				<a class="<?php echo $level === $k ? 'is-current' : ''; ?>" href="<?php echo esc_url( self::url( '-log', array( 'livello' => $k ?: null ) ) ); ?>"><?php echo esc_html( $label ); ?></a>
			<?php endforeach; ?>
		</nav>
		<div class="lu3g-card lu3g-card--flush">
			<table class="lu3g-table lu3g-table--log">
				<thead><tr><th><?php esc_html_e( 'Quando', 'lu3g-booking' ); ?></th><th></th><th><?php esc_html_e( 'Prenotazione', 'lu3g-booking' ); ?></th><th><?php esc_html_e( 'Messaggio', 'lu3g-booking' ); ?></th></tr></thead>
				<tbody>
					<?php if ( ! $rows ) : ?>
						<tr><td colspan="4" class="lu3g-empty"><?php esc_html_e( 'Il registro è vuoto.', 'lu3g-booking' ); ?></td></tr>
					<?php endif; ?>
					<?php foreach ( $rows as $r ) : ?>
						<tr class="is-<?php echo esc_attr( $r['level'] ); ?>">
							<td class="lu3g-muted lu3g-nowrap c-when"><?php echo esc_html( self::local_time( $r['created_at'] ) ); ?></td>
							<td class="c-dot"><i class="lu3g-dot lu3g-dot--<?php echo esc_attr( array( 'error' => 'red', 'warning' => 'amber' )[ $r['level'] ] ?? 'grey' ); ?>" title="<?php echo esc_attr( $r['level'] ); ?>"></i></td>
							<td class="c-ref"><?php echo $r['booking_id'] ? '<a href="' . esc_url( self::url( '-list', array( 'id' => (int) $r['booking_id'] ) ) ) . '">#' . (int) $r['booking_id'] . '</a>' : '<span class="lu3g-muted">—</span>'; ?></td>
							<td class="c-msg"><?php echo esc_html( $r['message'] ); ?></td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>
		</div>
		<?php
		self::pagination( $total, $per, $paged );
		self::close();
	}

	/* =========================================================
	 * Controllo della configurazione
	 * ========================================================= */

	/** @return array<int, array{state:string,label:string,detail:string}> state: ok | warn | error | off */
	public static function checks(): array {
		$s   = LU3G_Booking_Settings::all();
		$out = array();
		$add = static function ( string $state, string $label, string $detail = '' ) use ( &$out ) {
			$out[] = compact( 'state', 'label', 'detail' );
		};
		$has = static fn( string $c ) => '' !== LU3G_Booking_Settings::secret( $c );

		// Channel manager.
		if ( 'beds24' === $s['channel'] ) {
			$add( $has( 'LU3G_BOOKING_BEDS24_REFRESH_TOKEN' ) ? 'ok' : 'error', 'Beds24', $has( 'LU3G_BOOKING_BEDS24_REFRESH_TOKEN' ) ? __( 'Collegato tramite refresh token.', 'lu3g-booking' ) : __( 'Manca LU3G_BOOKING_BEDS24_REFRESH_TOKEN in wp-config.php.', 'lu3g-booking' ) );
			$add( $has( 'LU3G_BOOKING_BEDS24_WEBHOOK_KEY' ) ? 'ok' : 'error', __( 'Webhook Beds24', 'lu3g-booking' ), $has( 'LU3G_BOOKING_BEDS24_WEBHOOK_KEY' ) ? __( 'Chiave presente.', 'lu3g-booking' ) : __( 'Manca LU3G_BOOKING_BEDS24_WEBHOOK_KEY: il sito non riceve gli aggiornamenti da Beds24.', 'lu3g-booking' ) );
		} else {
			$add( 'warn', __( 'Channel manager', 'lu3g-booking' ), __( '"Locale": nessuna sincronizzazione con Airbnb e Booking.com. Solo per prove.', 'lu3g-booking' ) );
		}

		// Alloggi.
		$units = LU3G_Booking_Bookings::dimore_main_ids();
		if ( ! $units ) {
			$add( 'error', __( 'Alloggi', 'lu3g-booking' ), sprintf( __( 'Nessun contenuto pubblicato di tipo "%s".', 'lu3g-booking' ), $s['post_type'] ) );
		} else {
			$meta    = 'beds24' === $s['channel'] ? $s['meta_room'] : $s['meta_price'];
			$missing = array_filter( $units, static fn( $id ) => '' === trim( (string) get_post_meta( $id, $meta, true ) ) );
			if ( $missing ) {
				$names = implode( ', ', array_map( 'get_the_title', $missing ) );
				$add( 'error', __( 'Alloggi', 'lu3g-booking' ), 'beds24' === $s['channel']
					? sprintf( __( 'Senza ID camera Beds24: %s.', 'lu3g-booking' ), $names )
					: sprintf( __( 'Senza prezzo a notte: %s.', 'lu3g-booking' ), $names ) );
			} else {
				$add( 'ok', __( 'Alloggi', 'lu3g-booking' ), sprintf( _n( '%d alloggio pronto.', '%d alloggi pronti.', count( $units ), 'lu3g-booking' ), count( $units ) ) );
			}
		}

		// Pagamenti.
		$providers = LU3G_Booking_Bookings::enabled_providers();
		if ( $s['stripe_enabled'] ) {
			if ( LU3G_Booking_Stripe::configured() ) {
				$add( LU3G_Booking_Stripe::test_mode() ? 'warn' : 'ok', 'Stripe', LU3G_Booking_Stripe::test_mode() ? __( 'Modalità test: nessun addebito reale.', 'lu3g-booking' ) : __( 'Modalità live.', 'lu3g-booking' ) );
				if ( LU3G_Booking_Stripe::embedded() ) {
					$add( 'ok', __( 'Pagamento nel sito', 'lu3g-booking' ), __( 'Attivo (carta, Apple Pay, Google Pay). Per Apple Pay il dominio va registrato in Stripe → Impostazioni → Domini dei metodi di pagamento.', 'lu3g-booking' ) );
				} else {
					$add( 'warn', __( 'Pagamento nel sito', 'lu3g-booking' ), '' === LU3G_Booking_Settings::secret( 'LU3G_BOOKING_STRIPE_PUBLISHABLE' )
						? __( 'Manca LU3G_BOOKING_STRIPE_PUBLISHABLE: l\'ospite paga sulla pagina di Stripe e poi torna al sito.', 'lu3g-booking' )
						: __( 'La chiave pubblicabile non corrisponde alla segreta (test con test, live con live): si usa la pagina di Stripe.', 'lu3g-booking' ) );
				}
			} else {
				$add( 'error', 'Stripe', __( 'Mancano LU3G_BOOKING_STRIPE_SECRET e/o LU3G_BOOKING_STRIPE_WEBHOOK_SECRET.', 'lu3g-booking' ) );
			}
		} else {
			$add( 'off', 'Stripe', __( 'Disattivato.', 'lu3g-booking' ) );
		}
		if ( $s['paypal_enabled'] ) {
			if ( LU3G_Booking_PayPal::configured() ) {
				$live = 'live' === LU3G_Booking_Settings::secret( 'LU3G_BOOKING_PAYPAL_ENV' );
				$add( $live ? 'ok' : 'warn', 'PayPal', $live ? __( 'Modalità live.', 'lu3g-booking' ) : __( 'Modalità sandbox.', 'lu3g-booking' ) );
			} else {
				$add( 'error', 'PayPal', __( 'Mancano LU3G_BOOKING_PAYPAL_CLIENT_ID, _SECRET e/o _WEBHOOK_ID.', 'lu3g-booking' ) );
			}
		} else {
			$add( 'off', 'PayPal', __( 'Disattivato.', 'lu3g-booking' ) );
		}
		if ( ! $providers ) {
			$add( 'error', __( 'Modulo di prenotazione', 'lu3g-booking' ), __( 'Nessun metodo di pagamento pronto: il modulo non compare sul sito.', 'lu3g-booking' ) );
		}

		// Pagine.
		$page = (int) $s['result_page_id'];
		if ( ! $page || 'publish' !== get_post_status( $page ) ) {
			$add( 'error', __( 'Pagina di esito', 'lu3g-booking' ), __( 'Non scelta: dopo il pagamento l\'ospite torna alla home.', 'lu3g-booking' ) );
		} else {
			$add( 'ok', __( 'Pagina di esito', 'lu3g-booking' ), get_the_title( $page ) );
		}
		$add( $s['privacy_url'] ? 'ok' : 'warn', __( 'Privacy Policy', 'lu3g-booking' ), $s['privacy_url'] ? '' : __( 'Indirizzo non impostato.', 'lu3g-booking' ) );

		// Cron.
		$next = wp_next_scheduled( LU3G_Booking_Cron::HOOK );
		if ( ! $next ) {
			$add( 'error', __( 'Controllo a tempo', 'lu3g-booking' ), __( 'Non programmato: disattiva e riattiva il plugin.', 'lu3g-booking' ) );
		} elseif ( ! defined( 'DISABLE_WP_CRON' ) || ! DISABLE_WP_CRON ) {
			$add( 'warn', __( 'Controllo a tempo', 'lu3g-booking' ), __( 'Usa WP-Cron, che parte solo con le visite. Consigliato un cron vero sul server (vedi README).', 'lu3g-booking' ) );
		} else {
			$add( 'ok', __( 'Controllo a tempo', 'lu3g-booking' ), __( 'Cron del server attivo.', 'lu3g-booking' ) );
		}
		return $out;
	}

	private static function checklist( array $checks ): void {
		echo '<ul class="lu3g-checks">';
		foreach ( $checks as $c ) {
			printf(
				'<li class="is-%1$s"><i aria-hidden="true"></i><span><strong>%2$s</strong>%3$s</span></li>',
				esc_attr( $c['state'] ),
				esc_html( $c['label'] ),
				$c['detail'] ? '<span>' . esc_html( $c['detail'] ) . '</span>' : ''
			);
		}
		echo '</ul>';
	}

	/* =========================================================
	 * Pezzi di interfaccia
	 * ========================================================= */

	public static function statuses(): array {
		return array(
			'confermata' => array( __( 'Confermata', 'lu3g-booking' ), 'green' ),
			'pagata'     => array( __( 'Pagata, da confermare', 'lu3g-booking' ), 'blue' ),
			'hold'       => array( __( 'In attesa di pagamento', 'lu3g-booking' ), 'amber' ),
			'scaduta'    => array( __( 'Scaduta', 'lu3g-booking' ), 'grey' ),
			'annullata'  => array( __( 'Annullata', 'lu3g-booking' ), 'grey' ),
			'rimborsata' => array( __( 'Rimborsata', 'lu3g-booking' ), 'red' ),
			'prova'      => array( __( 'Prova', 'lu3g-booking' ), 'grey' ),
		);
	}

	private static function status_help( array $b ): string {
		switch ( $b['status'] ) {
			case 'prova':
				return __( 'Prenotazione di prova fatta dal modulo del sito: nessuna data bloccata, nessun pagamento, niente in Beds24.', 'lu3g-booking' );
			case 'hold':
				return sprintf( __( 'Date bloccate fino alle %s in attesa del pagamento.', 'lu3g-booking' ), $b['hold_expires_at'] ? self::local_time( $b['hold_expires_at'], 'H:i' ) : '—' );
			case 'pagata':
				return LU3G_Booking_Bookings::is_manual( $b )
					? __( 'Inserita a mano, conferma in Beds24 non ancora riuscita: il sito riprova ogni minuto.', 'lu3g-booking' )
					: __( 'Pagamento ricevuto, conferma in Beds24 non ancora riuscita: il sito riprova ogni minuto.', 'lu3g-booking' );
			case 'confermata':
				return LU3G_Booking_Bookings::is_manual( $b )
					? __( 'Inserita a mano e confermata nel channel manager: date chiuse anche sui portali.', 'lu3g-booking' )
					: __( 'Pagata e confermata nel channel manager.', 'lu3g-booking' );
			case 'scaduta':
				return __( 'Tempo di pagamento scaduto: date rilasciate.', 'lu3g-booking' );
			case 'annullata':
				return __( 'Annullata (dal pannello, o pagamento annullato o non riuscito): date rilasciate.', 'lu3g-booking' );
			case 'rimborsata':
				return __( 'Pagamento arrivato quando le date non erano più libere: rimborsato.', 'lu3g-booking' );
		}
		return '';
	}

	private static function badge( string $status ): void {
		$s = self::statuses()[ $status ] ?? array( $status, 'grey' );
		printf( '<span class="lu3g-badge lu3g-badge--%s">%s</span>', esc_attr( $s[1] ), esc_html( $s[0] ) );
	}

	private static function stat( string $label, string $value, string $tone = '' ): void {
		printf( '<div class="lu3g-stat%s"><span>%s</span><strong>%s</strong></div>', $tone ? ' is-' . esc_attr( $tone ) : '', esc_html( $label ), esc_html( $value ) );
	}

	private static function kv( string $k, string $v ): void {
		echo '<div class="lu3g-kv__row"><span class="lu3g-kv__k">' . wp_kses_post( $k ) . '</span><span class="lu3g-kv__v">' . $v . '</span></div>'; // $v già sanificato dal chiamante
	}

	private static function copy( string $text ): string {
		return '<code class="lu3g-copy" onclick="navigator.clipboard&&navigator.clipboard.writeText(this.textContent);this.classList.add(\'is-copied\');" title="' . esc_attr__( 'Clic per copiare', 'lu3g-booking' ) . '">' . esc_html( $text ) . '</code>';
	}

	private static function payment_link( array $b ): string {
		$ref = (string) ( $b['payment_ref'] ?: $b['provider_ref'] );
		if ( '' === $ref ) {
			return '—';
		}
		if ( 'stripe' === $b['provider'] && str_starts_with( $ref, 'pi_' ) ) {
			$url = 'https://dashboard.stripe.com/' . ( LU3G_Booking_Stripe::test_mode() ? 'test/' : '' ) . 'payments/' . rawurlencode( $ref );
			return '<a href="' . esc_url( $url ) . '" target="_blank" rel="noopener"><code>' . esc_html( $ref ) . '</code> ↗</a>';
		}
		return '<code>' . esc_html( $ref ) . '</code>';
	}

	/** Pulsante "Nuova prenotazione" in testata (0.10.0). */
	private static function new_action(): array {
		return array( __( '+ Nuova prenotazione', 'lu3g-booking' ) => self::url( '-list', array( 'nuova' => 1 ) ) );
	}

	/** Il Calendario ha già il suo riquadro "Aggiorna ora": lì il pulsante in testata non serve (0.10.10). */
	private static bool $no_sync = false;

	public static function hide_sync_action(): void {
		self::$no_sync = true;
	}

	/**
	 * "Aggiorna Airbnb" in testata, in tutte le viste (0.10.9): stesso invio di "Aggiorna ora tutti gli alloggi";
	 * il risultato si vede nel Calendario.
	 */
	private static function sync_action(): string {
		if ( self::$no_sync || ! current_user_can( self::CAP ) || ! class_exists( 'LU3G_Booking_Calendar' ) || ! method_exists( 'LU3G_Booking_Calendar', 'sync_enabled' ) || ! LU3G_Booking_Calendar::sync_enabled() ) {
			return '';
		}
		return '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="lu3g-head__sync" onsubmit="var b=this.querySelector(\'button\');b.disabled=true;b.lastChild.textContent=\' ' . esc_js( __( 'Aggiorno…', 'lu3g-booking' ) ) . '\';">'
			. '<input type="hidden" name="action" value="lu3g_booking_resync">'
			. wp_nonce_field( 'lu3g_booking_resync', '_wpnonce', true, false )
			. '<button type="submit" class="button" title="' . esc_attr__( 'Rimanda a Beds24 disponibilità, prezzi e soggiorno dei prossimi 12 mesi di tutti gli alloggi: Beds24 li rinvia ad Airbnb e Booking.com.', 'lu3g-booking' ) . '">'
			. '<span aria-hidden="true">↻</span> ' . esc_html__( 'Aggiorna Airbnb e Booking', 'lu3g-booking' ) . '</button></form>';
	}

	private static function head_actions( array $actions ): string {
		$html = self::sync_action();
		foreach ( $actions as $label => $url ) {
			$html .= '<a class="button button-primary" href="' . esc_url( $url ) . '">' . esc_html( $label ) . '</a>';
		}
		return $html ? '<div class="lu3g-head__actions">' . $html . '</div>' : '';
	}

	public static function open( string $title, string $back = '', array $actions = array() ): void {
		if ( self::front() ) {
			// nella dashboard testata e sezioni le disegna LU3G_Booking_Dashboard
			echo '<div class="lu3g-admin lu3g-admin--front"><header class="lu3g-head"><h1 class="lu3g-head__title">';
			if ( $back ) {
				echo '<a class="lu3g-back" href="' . esc_url( $back ) . '" aria-label="' . esc_attr__( 'Indietro', 'lu3g-booking' ) . '">←</a>';
			}
			echo esc_html( $title ) . '</h1>' . self::head_actions( $actions ) . '</header>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- già sanificato
			return;
		}
		echo '<div class="wrap lu3g-admin">';
		echo '<header class="lu3g-head"><div class="lu3g-head__brand"><span class="lu3g-logo" aria-hidden="true"></span><span>LU3G Booking</span></div>';
		echo '<h1 class="lu3g-head__title">';
		if ( $back ) {
			echo '<a class="lu3g-back" href="' . esc_url( $back ) . '" aria-label="' . esc_attr__( 'Indietro', 'lu3g-booking' ) . '">←</a>';
		}
		echo esc_html( $title ) . '</h1>' . self::head_actions( $actions ) . '</header>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- già sanificato
		// gli avvisi di WordPress e degli altri plugin vanno qui, sopra le schede, non tra le schede e il contenuto
		echo '<hr class="wp-header-end">';
		// schede tra le pagine del pannello (sono l'unico modo per passare da una all'altra)
		$current = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- solo lettura
		echo '<nav class="lu3g-nav" aria-label="' . esc_attr__( 'Sezioni di LU3G Booking', 'lu3g-booking' ) . '">';
		foreach ( self::pages() as $suffix => $p ) {
			if ( ! current_user_can( $p[2] ) ) {
				continue;
			}
			$on = ( self::SLUG . $suffix ) === $current;
			echo '<a class="lu3g-nav__item' . ( $on ? ' is-active' : '' ) . '" href="' . esc_url( self::url( $suffix ) ) . '"' . ( $on ? ' aria-current="page"' : '' ) . '>' . esc_html( $p[0] ) . '</a>';
		}
		echo '<a class="lu3g-nav__item lu3g-nav__site" href="' . esc_url( LU3G_Booking_Dashboard::url() ) . '">' . esc_html__( 'Apri nel sito', 'lu3g-booking' ) . ' ↗</a>';
		echo '</nav>';
	}

	public static function close(): void {
		echo '<footer class="lu3g-foot">LU3G Booking ' . esc_html( LU3G_BOOKING_VERSION ) . '</footer></div>';
		// su telefono schede e filtri scorrono di lato: porta in vista la voce scelta
		echo '<script>document.querySelectorAll(".lu3g-nav .is-active,.lu3g-pills .is-current,.lu3g-tabs .is-current").forEach(function(a){var n=a.parentNode;if(n.scrollWidth>n.clientWidth){n.scrollLeft=a.offsetLeft-n.offsetLeft-12;}});</script>';
	}

	private static function section( string $title ): void {
		echo '<h3 class="lu3g-form__section">' . esc_html( $title ) . '</h3>';
	}

	private static function field( string $label, string $html, string $help = '' ): void {
		echo '<div class="lu3g-field"><div class="lu3g-field__label">' . esc_html( $label ) . '</div><div class="lu3g-field__control">' . $html; // $html già sanificato
		if ( $help ) {
			echo '<p class="lu3g-help">' . esc_html( $help ) . '</p>';
		}
		echo '</div></div>';
	}

	private static function input( string $name, $value, string $type = 'text', string $placeholder = '' ): string {
		return sprintf(
			'<input type="%s" name="%s" value="%s" class="%s"%s%s>',
			esc_attr( $type ),
			esc_attr( $name ),
			esc_attr( (string) $value ),
			'number' === $type ? 'small-text' : 'regular-text',
			$placeholder ? ' placeholder="' . esc_attr( $placeholder ) . '"' : '',
			'number' === $type ? ' min="0"' : ''
		);
	}

	private static function color( string $name, string $value ): string {
		return sprintf( '<input type="text" name="%s" value="%s" class="lu3g-color" data-default-color="%s">', esc_attr( $name ), esc_attr( $value ), esc_attr( $value ) );
	}

	private static function select( string $name, $value, array $options ): string {
		$html = '<select name="' . esc_attr( $name ) . '">';
		foreach ( $options as $k => $label ) {
			$html .= '<option value="' . esc_attr( $k ) . '" ' . selected( $value, $k, false ) . '>' . esc_html( $label ) . '</option>';
		}
		return $html . '</select>';
	}

	private static function toggle( string $name, bool $on, string $label, string $note ): string {
		return sprintf(
			'<label class="lu3g-toggle"><input type="checkbox" name="%s" value="1"%s><span class="lu3g-toggle__ui" aria-hidden="true"></span><span>%s</span><em>%s</em></label>',
			esc_attr( $name ),
			$on ? ' checked' : '',
			esc_html( $label ),
			esc_html( $note )
		);
	}

	private static function post_types(): array {
		$out = array();
		foreach ( get_post_types( array( 'public' => true ), 'objects' ) as $pt ) {
			if ( 'attachment' !== $pt->name ) {
				$out[ $pt->name ] = $pt->labels->name . ' (' . $pt->name . ')';
			}
		}
		$current = (string) LU3G_Booking_Settings::get( 'post_type' );
		if ( ! isset( $out[ $current ] ) ) {
			$out[ $current ] = $current;
		}
		return $out;
	}

	private static function pagination( int $total, int $per, int $paged ): void {
		$pages = (int) ceil( $total / $per );
		if ( $pages < 2 ) {
			return;
		}
		echo '<nav class="lu3g-pages">' . paginate_links( array(
			'base'      => add_query_arg( 'paged', '%#%' ),
			'format'    => '',
			'current'   => $paged,
			'total'     => $pages,
			'prev_text' => '‹',
			'next_text' => '›',
		) ) . '</nav>';
	}

	public static function url( string $suffix = '', array $args = array() ): string {
		$args = array_filter( $args, static fn( $v ) => null !== $v && '' !== $v );
		if ( self::front() && '-settings' !== $suffix ) {
			return LU3G_Booking_Dashboard::url( LU3G_Booking_Dashboard::view_for( $suffix ), $args );
		}
		return add_query_arg( array_merge( array( 'page' => self::SLUG . $suffix ), $args ), admin_url( 'admin.php' ) );
	}

	private static function count_status( string $status ): int {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . LU3G_Booking_DB::table( 'bookings' ) . ' WHERE status = %s', $status ) );
	}

	private static function local_time( string $gmt, string $format = '' ): string {
		return get_date_from_gmt( $gmt, $format ?: 'j M Y, H:i' );
	}

	private static function long_date( string $ymd ): string {
		return wp_date( 'l j F Y', strtotime( $ymd . ' 12:00:00' ) );
	}

	private static function range_label( array $b ): string {
		$a = strtotime( $b['arrival'] . ' 12:00' );
		$d = strtotime( $b['departure'] . ' 12:00' );
		return wp_date( 'j M', $a ) . ' → ' . wp_date( 'j M Y', $d );
	}

	private static function nights_label( array $b ): string {
		$n = LU3G_Booking_Pricing::nights( $b['arrival'], $b['departure'] );
		return sprintf( _n( '%d notte', '%d notti', $n, 'lu3g-booking' ), $n );
	}
}
