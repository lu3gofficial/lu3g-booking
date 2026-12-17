<?php
/**
 * wp-admin → Prenotazioni → Calendario (dalla 0.6.0).
 *
 * Un unico punto di controllo delle date: per ogni alloggio mostra due mesi con le prenotazioni
 * (sito, Booking.com, Airbnb…), i blocchi e le notti chiuse lette da Beds24, e permette di
 * bloccare e sbloccare le date come dal calendario di Beds24. I blocchi sono prenotazioni Beds24
 * con stato "black": chiudono le date anche sulle OTA collegate.
 *
 * Funziona solo con il channel manager Beds24: con il channel "locale" mostra un avviso.
 */

defined( 'ABSPATH' ) || exit;

class LU3G_Booking_Calendar {

	const MAX_NIGHTS = 366;
	const MIN_PRICE  = 10; // minimo di Airbnb, in euro

	public static function init(): void {
		add_action( 'admin_post_lu3g_booking_block', array( __CLASS__, 'handle_block' ) );
		add_action( 'admin_post_lu3g_booking_unblock', array( __CLASS__, 'handle_unblock' ) );
		add_action( 'admin_post_lu3g_booking_prices', array( __CLASS__, 'handle_prices' ) );
		add_action( 'admin_post_lu3g_booking_resync', array( __CLASS__, 'handle_resync' ) );
		add_action( 'admin_post_lu3g_booking_autosync', array( __CLASS__, 'handle_autosync' ) );
		add_action( LU3G_Booking_Cron::SYNC_HOOK, array( __CLASS__, 'auto_resync' ) );
	}

	/** Alloggi pubblicati con l'ID della camera Beds24. */
	private static function units(): array {
		$out = array();
		foreach ( LU3G_Booking_Bookings::dimore_main_ids() as $id ) { // senza le traduzioni (0.10.1)
			if ( '' !== trim( (string) get_post_meta( $id, LU3G_Booking_Settings::meta( 'room' ), true ) ) ) {
				$out[ (int) $id ] = get_the_title( $id );
			}
		}
		return $out;
	}

	private static function channel(): ?LU3G_Booking_Channel_Beds24 {
		$c = lu3g_booking_channel();
		return $c instanceof LU3G_Booking_Channel_Beds24 ? $c : null;
	}

	/** Beds24 attivo con almeno un alloggio collegato: serve al pulsante in testata (0.10.9). */
	public static function sync_enabled(): bool {
		return null !== self::channel() && (bool) self::units();
	}

	private static function url( array $args = array() ): string {
		return LU3G_Booking_Admin::url( '-calendar', $args ); // wp-admin o dashboard nel sito (0.9.0)
	}

	private static function is_date( string $d ): bool {
		return (bool) preg_match( '/^\d{4}-\d{2}-\d{2}$/', $d ) && strtotime( $d ) !== false && gmdate( 'Y-m-d', strtotime( $d ) ) === $d;
	}

	private static function next_day( string $d, int $n = 1 ): string {
		return gmdate( 'Y-m-d', strtotime( $d . ' ' . ( $n >= 0 ? '+' : '' ) . $n . ' day' ) );
	}

	/* =========================================================
	 * Pagina
	 * ========================================================= */

	public static function render(): void {
		$units = self::units();
		$unit  = isset( $_GET['alloggio'] ) ? absint( $_GET['alloggio'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- solo lettura
		if ( ! isset( $units[ $unit ] ) ) {
			$unit = (int) array_key_first( $units );
		}
		$month = isset( $_GET['mese'] ) ? sanitize_text_field( wp_unslash( $_GET['mese'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		// scelta di mese e anno dalle tendine (0.9.1)
		if ( isset( $_GET['anno'], $_GET['mm'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- solo lettura
			$month = sprintf( '%04d-%02d', absint( $_GET['anno'] ), absint( $_GET['mm'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		}
		if ( ! preg_match( '/^\d{4}-\d{2}$/', $month ) || ! checkdate( (int) substr( $month, 5, 2 ), 1, (int) substr( $month, 0, 4 ) ) ) {
			$month = wp_date( 'Y-m' );
		}
		$today = wp_date( 'Y-m-d' );
		$from  = $month . '-01';
		$to    = gmdate( 'Y-m-t', strtotime( $from . ' +1 month' ) );
		$prev  = gmdate( 'Y-m', strtotime( $from . ' -1 month' ) );
		$next  = gmdate( 'Y-m', strtotime( $from . ' +1 month' ) );

		LU3G_Booking_Admin::hide_sync_action(); // c'è già il riquadro "Aggiorna ora tutti gli alloggi"
		LU3G_Booking_Admin::open( __( 'Calendario', 'lu3g-booking' ) );
		self::flash();

		$channel = self::channel();
		if ( ! $channel ) {
			echo '<div class="lu3g-card"><p class="lu3g-empty">' . esc_html__( 'Il calendario funziona con il channel manager Beds24: attivalo in Impostazioni → Channel manager.', 'lu3g-booking' ) . '</p></div>';
			LU3G_Booking_Admin::close();
			return;
		}
		if ( ! $units ) {
			echo '<div class="lu3g-card"><p class="lu3g-empty">' . esc_html__( 'Nessun alloggio ha l\'ID della camera Beds24.', 'lu3g-booking' ) . '</p></div>';
			LU3G_Booking_Admin::close();
			return;
		}

		self::health( $channel, $unit, $month, $today ); // in cima: si usa spesso (0.10.7)

		$bookings = $channel->room_bookings( $unit, $from, $to );
		delete_transient( LU3G_Booking_Channel_Beds24::AVAIL_PREFIX . $unit ); // il pannello legge sempre lo stato attuale
		$closed = $channel->unavailable_nights( $unit, $from, $to );
		$error  = is_wp_error( $bookings ) ? $bookings : ( is_wp_error( $closed ) ? $closed : null );
		$rates  = $channel->room_calendar( $unit, $from, $to ); // prezzi e minimi: se non leggibili il calendario funziona lo stesso
		$rates  = is_wp_error( $rates ) ? array() : $rates;
		$nights = array(); // 'Y-m-d' => indice della prenotazione
		if ( ! $error ) {
			foreach ( $bookings as $i => $b ) {
				for ( $d = max( $from, $b['arrival'] ), $n = 0; $d < $b['departure'] && $d <= $to && $n < 800; $d = self::next_day( $d ), $n++ ) {
					$nights[ $d ] = $i;
				}
			}
			$closed = array_flip( (array) $closed );
		}
		?>
		<form class="lu3g-filters" method="get">
			<?php LU3G_Booking_Admin::view_field( '-calendar' ); ?>
			<select name="alloggio" onchange="this.form.submit()" aria-label="<?php esc_attr_e( 'Alloggio', 'lu3g-booking' ); ?>">
				<?php foreach ( $units as $uid => $title ) : ?>
					<option value="<?php echo (int) $uid; ?>" <?php selected( $unit, $uid ); ?>><?php echo esc_html( $title ); ?></option>
				<?php endforeach; ?>
			</select>
			<span class="lu3g-cal-jump">
				<select name="mm" onchange="this.form.submit()" aria-label="<?php esc_attr_e( 'Mese', 'lu3g-booking' ); ?>">
					<?php for ( $m = 1; $m <= 12; $m++ ) : ?>
						<option value="<?php echo (int) $m; ?>" <?php selected( (int) substr( $month, 5, 2 ), $m ); ?>><?php echo esc_html( ucfirst( wp_date( 'F', gmmktime( 12, 0, 0, $m, 1, 2026 ) ) ) ); ?></option>
					<?php endfor; ?>
				</select>
				<select name="anno" onchange="this.form.submit()" aria-label="<?php esc_attr_e( 'Anno', 'lu3g-booking' ); ?>">
					<?php
					$year  = (int) substr( $month, 0, 4 );
					$now_y = (int) wp_date( 'Y' );
					for ( $y = min( $year, $now_y - 1 ); $y <= max( $year, $now_y + 2 ); $y++ ) :
						?>
						<option value="<?php echo (int) $y; ?>" <?php selected( $year, $y ); ?>><?php echo (int) $y; ?></option>
					<?php endfor; ?>
				</select>
			</span>
			<noscript><button class="button"><?php esc_html_e( 'Mostra', 'lu3g-booking' ); ?></button></noscript>
			<span class="lu3g-cal-nav">
				<a class="button" href="<?php echo esc_url( self::url( array( 'alloggio' => $unit, 'mese' => $prev ) ) ); ?>" aria-label="<?php esc_attr_e( 'Mese precedente', 'lu3g-booking' ); ?>">←</a>
				<a class="button" href="<?php echo esc_url( self::url( array( 'alloggio' => $unit ) ) ); ?>"><?php esc_html_e( 'Oggi', 'lu3g-booking' ); ?></a>
				<a class="button" href="<?php echo esc_url( self::url( array( 'alloggio' => $unit, 'mese' => $next ) ) ); ?>" aria-label="<?php esc_attr_e( 'Mese successivo', 'lu3g-booking' ); ?>">→</a>
			</span>
		</form>

		<?php if ( $error ) : ?>
			<div class="lu3g-card"><p class="lu3g-empty"><?php echo esc_html( sprintf( __( 'Non riesco a leggere il calendario da Beds24: %s', 'lu3g-booking' ), $error->get_error_message() ) ); ?></p></div>
			<?php
			LU3G_Booking_Admin::close();
			return;
		endif;
		?>

		<?php
		?>
		<div class="lu3g-cal-legend">
			<span><i class="lu3g-cal-sw is-free"></i><?php esc_html_e( 'Libera', 'lu3g-booking' ); ?></span>
			<span><i class="lu3g-cal-sw is-booked"></i><?php esc_html_e( 'Prenotata', 'lu3g-booking' ); ?></span>
			<span><i class="lu3g-cal-sw is-request"></i><?php esc_html_e( 'In attesa di pagamento', 'lu3g-booking' ); ?></span>
			<span><i class="lu3g-cal-sw is-block"></i><?php esc_html_e( 'Bloccata', 'lu3g-booking' ); ?></span>
			<span><i class="lu3g-cal-sw is-closed"></i><?php esc_html_e( 'Chiusa in Beds24', 'lu3g-booking' ); ?></span>
		</div>

		<div class="lu3g-cal-layout">
			<div class="lu3g-card lu3g-cal" data-today="<?php echo esc_attr( $today ); ?>">
				<?php
				self::month( $from, $today, $bookings, $nights, $closed, $rates );
				self::month( gmdate( 'Y-m-01', strtotime( $from . ' +1 month' ) ), $today, $bookings, $nights, $closed, $rates );
				?>
			</div>

			<div class="lu3g-card lu3g-cal-actions">
				<div class="lu3g-seg" role="tablist" aria-label="<?php esc_attr_e( 'Cosa vuoi fare', 'lu3g-booking' ); ?>">
					<button type="button" role="tab" data-tab="blocca" aria-selected="true"><?php esc_html_e( 'Blocca date', 'lu3g-booking' ); ?></button>
					<button type="button" role="tab" data-tab="prezzi" aria-selected="false"><?php esc_html_e( 'Prezzi e soggiorno', 'lu3g-booking' ); ?></button>
				</div>
				<p class="lu3g-cal-summary" aria-live="polite"></p>
				<form class="lu3g-cal-form" data-pane="blocca" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<input type="hidden" name="action" value="lu3g_booking_block">
					<input type="hidden" name="alloggio" value="<?php echo (int) $unit; ?>">
					<input type="hidden" name="mese" value="<?php echo esc_attr( $month ); ?>">
					<?php wp_nonce_field( 'lu3g_booking_block' ); ?>
					<?php LU3G_Booking_Admin::form_context(); ?>
					<h2 class="lu3g-cal-pane-title"><?php esc_html_e( 'Blocca date', 'lu3g-booking' ); ?></h2>
					<p class="lu3g-help lu3g-help--block"><?php esc_html_e( 'Clicca la prima e l\'ultima notte da chiudere nel calendario, oppure scegli le date qui sotto. Le date si chiudono nel sito, in Beds24 e sui portali collegati.', 'lu3g-booking' ); ?></p>
					<div class="lu3g-cal-dates">
						<label><span><?php esc_html_e( 'Prima notte', 'lu3g-booking' ); ?></span><input type="date" name="prima" data-dp="start" data-dp-pair="ultima" min="<?php echo esc_attr( $today ); ?>" required></label>
						<label><span><?php esc_html_e( 'Ultima notte', 'lu3g-booking' ); ?></span><input type="date" name="ultima" data-dp="last" data-dp-pair="prima" min="<?php echo esc_attr( $today ); ?>" required></label>
					</div>
					<label class="lu3g-cal-note"><span><?php esc_html_e( 'Motivo (facoltativo)', 'lu3g-booking' ); ?></span><input type="text" name="nota" maxlength="200" placeholder="<?php esc_attr_e( 'Es. manutenzione, uso del proprietario', 'lu3g-booking' ); ?>"></label>
					<p class="lu3g-cal-buttons"><button class="button button-primary"><?php esc_html_e( 'Blocca le date', 'lu3g-booking' ); ?></button>
						<a class="button lu3g-cal-asbooking" href="<?php echo esc_url( LU3G_Booking_Admin::url( '-list', array( 'nuova' => 1, 'alloggio' => $unit ) ) ); ?>"><?php esc_html_e( 'Inserisci come prenotazione', 'lu3g-booking' ); ?></a></p>
				</form>

				<form class="lu3g-cal-form lu3g-cal-prices" data-pane="prezzi" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<input type="hidden" name="action" value="lu3g_booking_prices">
					<input type="hidden" name="alloggio" value="<?php echo (int) $unit; ?>">
					<input type="hidden" name="mese" value="<?php echo esc_attr( $month ); ?>">
					<?php wp_nonce_field( 'lu3g_booking_prices' ); ?>
					<?php LU3G_Booking_Admin::form_context(); ?>
					<h2 class="lu3g-cal-pane-title"><?php esc_html_e( 'Prezzi e soggiorno', 'lu3g-booking' ); ?></h2>
					<p class="lu3g-help lu3g-help--block"><?php esc_html_e( 'Scegli le notti (anche dal calendario) e scrivi solo quello che vuoi cambiare: i campi vuoti restano come sono. Le modifiche vanno in Beds24 e da lì ad Airbnb e Booking.com.', 'lu3g-booking' ); ?></p>
					<div class="lu3g-cal-dates">
						<label><span><?php esc_html_e( 'Prima notte', 'lu3g-booking' ); ?></span><input type="date" name="prima" data-dp="start" data-dp-pair="ultima" min="<?php echo esc_attr( $today ); ?>" required></label>
						<label><span><?php esc_html_e( 'Ultima notte', 'lu3g-booking' ); ?></span><input type="date" name="ultima" data-dp="last" data-dp-pair="prima" min="<?php echo esc_attr( $today ); ?>" required></label>
					</div>
					<div class="lu3g-cal-dates lu3g-cal-dates--3">
						<label><span><?php esc_html_e( 'Prezzo a notte (€)', 'lu3g-booking' ); ?></span><input type="number" name="prezzo" min="<?php echo (int) self::MIN_PRICE; ?>" max="100000" step="0.01" inputmode="decimal" placeholder="<?php esc_attr_e( 'invariato', 'lu3g-booking' ); ?>"></label>
						<label><span><?php esc_html_e( 'Notti minime', 'lu3g-booking' ); ?></span><input type="number" name="minimo" min="1" max="365" step="1" placeholder="<?php esc_attr_e( 'invariate', 'lu3g-booking' ); ?>"></label>
						<label><span><?php esc_html_e( 'Notti massime', 'lu3g-booking' ); ?></span><input type="number" name="massimo" min="0" max="365" step="1" placeholder="<?php esc_attr_e( 'invariate', 'lu3g-booking' ); ?>"></label>
					</div>
					<p class="lu3g-help"><?php esc_html_e( 'Notti minime e massime valgono per gli arrivi in quei giorni. Notti massime 0 = nessun limite. Prezzo minimo 10 € (limite di Airbnb).', 'lu3g-booking' ); ?></p>
					<p><button class="button button-primary"><?php esc_html_e( 'Salva prezzi e soggiorno', 'lu3g-booking' ); ?></button></p>
				</form>
			</div>

			<div class="lu3g-card lu3g-cal-period">
					<div class="lu3g-card__head"><h2><?php esc_html_e( 'In questi due mesi', 'lu3g-booking' ); ?></h2></div>
					<?php if ( ! $bookings ) : ?>
						<p class="lu3g-empty"><?php esc_html_e( 'Nessuna prenotazione né blocco.', 'lu3g-booking' ); ?></p>
					<?php else : ?>
						<ul class="lu3g-cal-list">
							<?php foreach ( $bookings as $i => $b ) : ?>
								<li id="lu3g-cal-b<?php echo (int) $i; ?>" class="<?php echo esc_attr( self::css( $b ) ); ?>">
									<i class="lu3g-cal-sw <?php echo esc_attr( self::css( $b ) ); ?>"></i>
									<span>
										<strong><?php echo esc_html( self::label( $b ) ); ?></strong>
										<span><?php echo esc_html( self::range( $b ) ); ?></span>
										<?php if ( $b['is_block'] && $b['note'] && $b['note'] !== $b['name'] ) : ?>
											<span><?php echo esc_html( $b['note'] ); ?></span>
										<?php endif; ?>
									</span>
									<?php if ( $b['is_block'] && $b['departure'] > $today ) : ?>
										<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
											<input type="hidden" name="action" value="lu3g_booking_unblock">
											<input type="hidden" name="alloggio" value="<?php echo (int) $unit; ?>">
											<input type="hidden" name="mese" value="<?php echo esc_attr( $month ); ?>">
											<input type="hidden" name="ref" value="<?php echo esc_attr( $b['id'] ); ?>">
											<?php wp_nonce_field( 'lu3g_booking_unblock_' . $b['id'] ); ?>
											<?php LU3G_Booking_Admin::form_context(); ?>
											<button class="button button-small"><?php esc_html_e( 'Sblocca', 'lu3g-booking' ); ?></button>
										</form>
									<?php endif; ?>
								</li>
							<?php endforeach; ?>
						</ul>
					<?php endif; ?>
					<p class="lu3g-help"><?php esc_html_e( 'Le prenotazioni vere si annullano da Beds24 o, se arrivano dal sito, dalla loro scheda.', 'lu3g-booking' ); ?></p>
			</div>
		</div>
		<?php
		LU3G_Booking_Admin::close();
	}

	private static function month( string $first, string $today, array $bookings, array $nights, array $closed, array $rates = array() ): void {
		$last  = gmdate( 'Y-m-t', strtotime( $first ) );
		$lead  = (int) gmdate( 'N', strtotime( $first ) ) - 1; // lunedì = 0
		$label = wp_date( 'F Y', strtotime( $first . ' 12:00:00' ) );
		echo '<div class="lu3g-cal-month"><h3>' . esc_html( ucfirst( $label ) ) . '</h3><div class="lu3g-cal-grid">';
		foreach ( array( 'L', 'M', 'M', 'G', 'V', 'S', 'D' ) as $wd ) {
			echo '<b>' . esc_html( $wd ) . '</b>';
		}
		echo str_repeat( '<span class="is-pad"></span>', $lead ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- markup fisso
		for ( $d = $first; $d <= $last; $d = self::next_day( $d ) ) {
			$cls   = 'is-free';
			$title = __( 'Libera', 'lu3g-booking' );
			$ref   = '';
			if ( isset( $nights[ $d ] ) ) {
				$b     = $bookings[ $nights[ $d ] ];
				$cls   = self::css( $b );
				$title = self::label( $b ) . ' · ' . self::range( $b );
				$ref   = (string) $nights[ $d ];
				if ( $b['arrival'] === $d ) {
					$cls .= ' is-start';
				}
				if ( self::next_day( $d ) === $b['departure'] ) {
					$cls .= ' is-end';
				}
			} elseif ( isset( $closed[ $d ] ) ) {
				$cls   = 'is-closed';
				$title = __( 'Chiusa in Beds24 (disponibilità a zero)', 'lu3g-booking' );
			}
			$rate  = $rates[ $d ] ?? null;
			$price = $rate && null !== $rate['price'] ? '<small>' . esc_html( number_format_i18n( $rate['price'], floor( $rate['price'] ) == $rate['price'] ? 0 : 2 ) ) . '</small>' : '';
			if ( $rate ) {
				$extra = array();
				if ( null !== $rate['price'] ) {
					$extra[] = LU3G_Booking_Pricing::format( (int) round( $rate['price'] * 100 ) ) . ' ' . __( 'a notte', 'lu3g-booking' );
				}
				if ( $rate['min'] > 1 ) {
					$extra[] = sprintf( __( 'min %d notti', 'lu3g-booking' ), $rate['min'] );
				}
				if ( $rate['max'] > 0 ) {
					$extra[] = sprintf( __( 'max %d notti', 'lu3g-booking' ), $rate['max'] );
				}
				if ( $extra ) {
					$title .= ' · ' . implode( ', ', $extra );
				}
			}
			if ( $d < $today ) {
				$cls .= ' is-past';
			}
			if ( $d === $today ) {
				$cls .= ' is-today';
			}
			printf(
				'<button type="button" class="lu3g-cal-day %1$s" data-date="%2$s" data-ref="%3$s" title="%4$s"%5$s><span>%6$d</span>%7$s</button>',
				esc_attr( $cls ),
				esc_attr( $d ),
				esc_attr( $ref ),
				esc_attr( wp_date( 'j F', strtotime( $d . ' 12:00:00' ) ) . ' – ' . $title ),
				$d < $today ? ' disabled' : '',
				(int) gmdate( 'j', strtotime( $d ) ),
				$price // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- già sanificato sopra
			);
		}
		echo '</div></div>';
	}

	private static function css( array $b ): string {
		if ( $b['is_block'] ) {
			return 'is-block';
		}
		return in_array( $b['status'], array( 'request', 'new', 'inquiry' ), true ) ? 'is-request' : 'is-booked';
	}

	private static function label( array $b ): string {
		if ( $b['is_block'] ) {
			return __( 'Bloccata', 'lu3g-booking' ) . ( $b['note'] ? ' – ' . $b['note'] : '' );
		}
		$name   = $b['name'] ?: __( 'Ospite', 'lu3g-booking' );
		$known  = array( 'booking' => 'Booking.com', 'airbnb' => 'Airbnb', 'expedia' => 'Expedia', 'vrbo' => 'Vrbo', 'google' => 'Google' );
		$src    = $known[ strtolower( $b['source'] ) ] ?? $b['source'];
		$source = $src ? ' (' . $src . ')' : '';
		return $name . $source;
	}

	private static function range( array $b ): string {
		$a = strtotime( $b['arrival'] . ' 12:00:00' );
		$p = strtotime( $b['departure'] . ' 12:00:00' );
		$n = (int) round( ( $p - $a ) / DAY_IN_SECONDS );
		return sprintf(
			/* translators: 1: arrivo, 2: partenza, 3: notti */
			__( '%1$s → %2$s · %3$s', 'lu3g-booking' ),
			wp_date( 'j M', $a ),
			wp_date( 'j M Y', $p ),
			sprintf( _n( '%d notte', '%d notti', $n, 'lu3g-booking' ), $n )
		);
	}

	/* =========================================================
	 * Controllo per Airbnb (0.10.6)
	 * ========================================================= */

	const HEALTH_DAYS = 365;

	/** Prezzi e soggiorno dei prossimi 12 mesi da Beds24 (in cache 10 minuti). */
	private static function year_rates( LU3G_Booking_Channel_Beds24 $channel, int $unit, string $today ) {
		$key   = 'lu3g_booking_health_' . $unit;
		$cache = get_transient( $key );
		if ( is_array( $cache ) && ( $cache['from'] ?? '' ) === $today ) {
			return $cache['rates'];
		}
		$rates = $channel->room_calendar( $unit, $today, self::next_day( $today, self::HEALTH_DAYS - 1 ) );
		if ( ! is_wp_error( $rates ) ) {
			set_transient( $key, array( 'from' => $today, 'rates' => $rates ), 10 * MINUTE_IN_SECONDS );
		}
		return $rates;
	}

	/** Giorni consecutivi raggruppati in periodi leggibili ("27 mag – 31 mag 2027"). */
	private static function spans( array $days ): array {
		sort( $days );
		$out = array();
		$a   = null;
		$b   = null;
		foreach ( $days as $d ) {
			if ( null !== $b && self::next_day( $b ) === $d ) {
				$b = $d;
				continue;
			}
			if ( null !== $a ) {
				$out[] = array( $a, $b );
			}
			$a = $d;
			$b = $d;
		}
		if ( null !== $a ) {
			$out[] = array( $a, $b );
		}
		return $out;
	}

	private static function span_text( array $spans, int $max = 4 ): string {
		$fmt = static fn( $d ) => wp_date( 'j M Y', strtotime( $d . ' 12:00:00' ) );
		$txt = array_map( static fn( $s ) => $s[0] === $s[1] ? $fmt( $s[0] ) : $fmt( $s[0] ) . ' – ' . $fmt( $s[1] ), array_slice( $spans, 0, $max ) );
		return implode( ', ', $txt ) . ( count( $spans ) > $max ? sprintf( ' e altri %d periodi', count( $spans ) - $max ) : '' );
	}

	/**
	 * Problemi che fanno rifiutare ad Airbnb gli aggiornamenti di Beds24, nei prossimi 12 mesi.
	 * @return array [ 'low' => spans, 'missing' => spans, 'max' => [ [ spans, valore ] ], 'mode' => int ]
	 */
	private static function issues( array $rates, string $today ): array {
		$low     = array();
		$missing = array();
		$maxes   = array();
		for ( $d = $today, $i = 0; $i < self::HEALTH_DAYS; $d = self::next_day( $d ), $i++ ) {
			$r = $rates[ $d ] ?? null;
			if ( ! is_array( $r ) || null === $r['price'] ) {
				$missing[] = $d;
				continue;
			}
			if ( (float) $r['price'] < self::MIN_PRICE ) {
				$low[] = $d;
			}
			$maxes[ $d ] = (int) $r['max'];
		}
		// notti massime diverse da quelle usate quasi ovunque (es. un 5 rimasto da una prova in mezzo a 30)
		$mode  = $maxes ? (int) array_search( max( array_count_values( $maxes ) ), array_count_values( $maxes ), true ) : 0;
		$odd   = array();
		foreach ( $maxes as $d => $m ) {
			if ( $m !== $mode && $m > 0 ) {
				$odd[ $m ][] = $d;
			}
		}
		$max = array();
		foreach ( $odd as $m => $days ) {
			$max[] = array( self::spans( $days ), $m );
		}
		return array( 'low' => self::spans( $low ), 'missing' => self::spans( $missing ), 'max' => $max, 'mode' => $mode );
	}

	/** Intervalli possibili per il rinvio automatico, in ore (0 = spento). */
	const AUTO_CHOICES = array( 0, 1, 3, 6, 12, 24 );
	const AUTO_OPTION  = 'lu3g_booking_autosync_hours';
	const LAST_OPTION  = 'lu3g_booking_sync_last';

	public static function auto_hours(): int {
		$h = (int) get_option( self::AUTO_OPTION, 6 );
		return in_array( $h, self::AUTO_CHOICES, true ) ? $h : 6;
	}

	private static function last_sync( int $unit ): array {
		$all = get_option( self::LAST_OPTION, array() );
		return is_array( $all ) && isset( $all[ $unit ] ) && is_array( $all[ $unit ] ) ? $all[ $unit ] : array();
	}

	private static function save_last_sync( int $unit, bool $ok, string $mode, string $msg ): void {
		$all          = get_option( self::LAST_OPTION, array() );
		$all          = is_array( $all ) ? $all : array();
		$all[ $unit ] = array( 'time' => time(), 'ok' => $ok, 'mode' => $mode, 'msg' => $msg );
		update_option( self::LAST_OPTION, $all, false );
	}

	/**
	 * Rimanda a Beds24 prezzi e soggiorno dei prossimi 12 mesi di un alloggio, così Beds24 li rinvia
	 * ad Airbnb e Booking.com insieme alla disponibilità (come "Update" nella pagina Airbnb di Beds24).
	 * @param string $mode 'manuale' o 'automatico'
	 * @return array|WP_Error [ 'nights' => int, 'ranges' => int ]
	 */
	public static function resync_unit( int $unit, string $mode = 'manuale' ) {
		$channel = self::channel();
		if ( ! $channel || ! isset( self::units()[ $unit ] ) ) {
			return new WP_Error( 'lu3g_resync', __( 'Alloggio non valido o Beds24 non attivo.', 'lu3g-booking' ) );
		}
		$today = wp_date( 'Y-m-d' );
		delete_transient( 'lu3g_booking_health_' . $unit );
		$rates = $channel->room_calendar( $unit, $today, self::next_day( $today, self::HEALTH_DAYS - 1 ) );
		$title = get_the_title( $unit );
		$res   = null;
		if ( is_wp_error( $rates ) ) {
			$res = new WP_Error( 'lu3g_resync', sprintf( __( 'Non riesco a leggere i prezzi da Beds24: %s', 'lu3g-booking' ), $rates->get_error_message() ) );
		} else {
			$x = self::issues( $rates, $today );
			if ( $x['low'] ) {
				$res = new WP_Error( 'lu3g_resync', sprintf( __( 'Prima correggi i prezzi sotto i %1$d € (%2$s): con quelli Airbnb rifiuterebbe di nuovo tutto.', 'lu3g-booking' ), self::MIN_PRICE, self::span_text( $x['low'] ) ) );
			}
		}
		if ( ! $res ) {
			// periodi consecutivi con gli stessi valori, solo le notti che hanno un prezzo
			$ranges = array();
			$cur    = null;
			$nights = 0;
			for ( $d = $today, $i = 0; $i < self::HEALTH_DAYS; $d = self::next_day( $d ), $i++ ) {
				$r = $rates[ $d ] ?? null;
				if ( ! is_array( $r ) || null === $r['price'] ) {
					if ( $cur ) {
						$ranges[] = $cur;
						$cur      = null;
					}
					continue;
				}
				++$nights;
				if ( $cur && self::next_day( $cur['to'] ) === $d && (float) $cur['price'] === (float) $r['price'] && $cur['min'] === (int) $r['min'] && $cur['max'] === (int) $r['max'] ) {
					$cur['to'] = $d;
					continue;
				}
				if ( $cur ) {
					$ranges[] = $cur;
				}
				$cur = array( 'from' => $d, 'to' => $d, 'price' => (float) $r['price'], 'min' => (int) $r['min'], 'max' => (int) $r['max'] );
			}
			if ( $cur ) {
				$ranges[] = $cur;
			}
			if ( ! $ranges ) {
				$res = new WP_Error( 'lu3g_resync', __( 'In Beds24 non ci sono prezzi nei prossimi 12 mesi da rimandare.', 'lu3g-booking' ) );
			} else {
				$sent = $channel->set_room_calendar_ranges( $unit, $ranges );
				$res = is_wp_error( $sent ) ? $sent : array( 'nights' => $nights, 'ranges' => count( $ranges ) );
			}
		}
		$who = '';
		if ( 'manuale' === $mode ) {
			$user = wp_get_current_user();
			$who  = $user && $user->exists() ? ' da ' . $user->user_login : '';
		}
		if ( is_wp_error( $res ) ) {
			LU3G_Booking_Log::error( sprintf( 'Aggiornamento di Airbnb e Booking.com (%s%s) non riuscito per %s: %s', $mode, $who, $title, $res->get_error_message() ) );
			self::save_last_sync( $unit, false, $mode, $res->get_error_message() );
			return $res;
		}
		LU3G_Booking_Log::add( sprintf( 'Airbnb e Booking.com aggiornati (%s%s): %s, prezzi e soggiorno di %d notti rimandati a Beds24.', $mode, $who, $title, $res['nights'] ) );
		self::save_last_sync( $unit, true, $mode, '' );
		return $res;
	}

	/** Rinvio automatico (cron orario): ogni alloggio quando è passato l'intervallo scelto. */
	public static function auto_resync(): void {
		$hours = self::auto_hours();
		if ( ! $hours || ! self::channel() ) {
			return;
		}
		foreach ( array_keys( self::units() ) as $unit ) {
			$last = self::last_sync( $unit );
			// 5 minuti di margine: il cron orario non parte mai esattamente allo scoccare dell'ora
			if ( ! empty( $last['time'] ) && time() - (int) $last['time'] < $hours * HOUR_IN_SECONDS - 5 * MINUTE_IN_SECONDS ) {
				continue;
			}
			self::resync_unit( (int) $unit, 'automatico' );
		}
	}

	private static function health( LU3G_Booking_Channel_Beds24 $channel, int $unit, string $month, string $today ): void {
		$rates = self::year_rates( $channel, $unit, $today );
		$x     = is_wp_error( $rates ) ? array( 'low' => array(), 'missing' => array(), 'max' => array(), 'mode' => 0 ) : self::issues( $rates, $today );
		$bad   = (bool) $x['low'];
		$list  = array();
		if ( $x['low'] ) {
			$list[] = sprintf( __( 'Prezzo sotto i %1$d €: %2$s. Airbnb rifiuta tutto l\'aggiornamento, blocchi compresi: correggilo con "Prezzi e soggiorno".', 'lu3g-booking' ), self::MIN_PRICE, self::span_text( $x['low'] ) );
		}
		if ( $x['missing'] ) {
			$list[] = sprintf( __( 'Senza prezzo in Beds24: %s. Airbnb non riceve un prezzo per queste notti: impostalo con "Prezzi e soggiorno".', 'lu3g-booking' ), self::span_text( $x['missing'] ) );
		}
		foreach ( $x['max'] as $m ) {
			$list[] = sprintf( __( 'Notti massime %1$d invece di %2$d: %3$s. Se non è voluto, correggilo con "Prezzi e soggiorno".', 'lu3g-booking' ), $m[1], $x['mode'], self::span_text( $m[0] ) );
		}
		$last  = self::last_sync( $unit );
		$hours = self::auto_hours();
		if ( ! empty( $last['time'] ) ) {
			$when = wp_date( 'j M, H:i', (int) $last['time'] );
			$info = $last['ok']
				? sprintf( __( 'Ultimo aggiornamento: %1$s (%2$s).', 'lu3g-booking' ), $when, $last['mode'] )
				: sprintf( __( 'Ultimo tentativo non riuscito: %1$s (%2$s). %3$s', 'lu3g-booking' ), $when, $last['mode'], $last['msg'] );
		} else {
			$info = __( 'Non ancora aggiornato da qui.', 'lu3g-booking' );
		}
		$state = $bad || ( ! empty( $last['time'] ) && ! $last['ok'] ) ? 'is-bad' : ( $list ? 'is-warn' : 'is-ok' );
		$ctx   = static function () use ( $unit, $month ) {
			echo '<input type="hidden" name="alloggio" value="' . (int) $unit . '"><input type="hidden" name="mese" value="' . esc_attr( $month ) . '">';
			LU3G_Booking_Admin::form_context();
		};
		?>
		<section class="lu3g-card lu3g-sync <?php echo esc_attr( $state ); ?>">
			<div class="lu3g-sync__main">
				<div class="lu3g-sync__text">
					<strong><?php echo esc_html( sprintf( __( 'Airbnb e Booking.com · %s', 'lu3g-booking' ), get_the_title( $unit ) ) ); ?></strong>
					<span>
						<?php
						if ( $bad ) {
							esc_html_e( 'C\'è un prezzo che Airbnb rifiuta: finché non lo correggi le date non si aggiornano.', 'lu3g-booking' );
						} else {
							esc_html_e( 'Se su Airbnb o Booking.com vedi date o prezzi diversi da qui, aggiornali.', 'lu3g-booking' );
						}
						?>
					</span>
					<small><?php echo esc_html( $info ); ?></small>
				</div>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="lu3g-sync__now">
					<input type="hidden" name="action" value="lu3g_booking_resync">
					<?php wp_nonce_field( 'lu3g_booking_resync' ); ?>
					<?php $ctx(); ?>
					<button class="button button-primary lu3g-sync__btn"><span aria-hidden="true">↻</span> <?php esc_html_e( 'Aggiorna ora tutti gli alloggi', 'lu3g-booking' ); ?></button>
				</form>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="lu3g-sync__auto">
					<input type="hidden" name="action" value="lu3g_booking_autosync">
					<?php wp_nonce_field( 'lu3g_booking_autosync' ); ?>
					<?php $ctx(); ?>
					<label><span><?php esc_html_e( 'In automatico', 'lu3g-booking' ); ?></span>
						<select name="ore" onchange="this.form.submit()">
							<?php foreach ( self::AUTO_CHOICES as $h ) : ?>
								<option value="<?php echo (int) $h; ?>" <?php selected( $hours, $h ); ?>><?php echo esc_html( 0 === $h ? __( 'spento', 'lu3g-booking' ) : ( 1 === $h ? __( 'ogni ora', 'lu3g-booking' ) : sprintf( __( 'ogni %d ore', 'lu3g-booking' ), $h ) ) ); ?></option>
							<?php endforeach; ?>
						</select>
					</label>
					<noscript><button class="button"><?php esc_html_e( 'Salva', 'lu3g-booking' ); ?></button></noscript>
				</form>
			</div>
			<?php if ( $list ) : ?>
				<ul class="lu3g-sync__list">
					<?php foreach ( $list as $li ) : ?>
						<li><?php echo esc_html( $li ); ?></li>
					<?php endforeach; ?>
				</ul>
			<?php endif; ?>
		</section>
		<?php
	}

	public static function handle_resync(): void {
		if ( ! current_user_can( LU3G_Booking_Admin::CAP ) ) {
			wp_die( esc_html__( 'Non hai il permesso di farlo.', 'lu3g-booking' ), 403 );
		}
		check_admin_referer( 'lu3g_booking_resync' );
		$unit  = absint( $_POST['alloggio'] ?? 0 );
		$month = sanitize_text_field( wp_unslash( $_POST['mese'] ?? '' ) );
		// tutti gli alloggi, come il rinvio automatico
		$ok   = array();
		$errs = array();
		foreach ( self::units() as $uid => $title ) {
			$res = self::resync_unit( (int) $uid, 'manuale' );
			if ( is_wp_error( $res ) ) {
				$errs[] = $title . ': ' . $res->get_error_message();
			} else {
				$ok[] = $title;
			}
		}
		if ( $errs ) {
			self::done( 'error', ( $ok ? sprintf( __( 'Aggiornati: %s.', 'lu3g-booking' ), implode( ', ', $ok ) ) . ' ' : '' ) . sprintf( __( 'Non aggiornati: %s', 'lu3g-booking' ), implode( ' · ', $errs ) ), $unit, $month );
		}
		self::done( 'ok', sprintf( __( 'Fatto: Beds24 ha rinviato ad Airbnb e Booking.com disponibilità, prezzi e soggiorno dei prossimi 12 mesi (%s).', 'lu3g-booking' ), implode( ', ', $ok ) ), $unit, $month );
	}

	public static function handle_autosync(): void {
		if ( ! current_user_can( LU3G_Booking_Admin::CAP ) ) {
			wp_die( esc_html__( 'Non hai il permesso di farlo.', 'lu3g-booking' ), 403 );
		}
		check_admin_referer( 'lu3g_booking_autosync' );
		$unit  = absint( $_POST['alloggio'] ?? 0 );
		$month = sanitize_text_field( wp_unslash( $_POST['mese'] ?? '' ) );
		$h     = absint( $_POST['ore'] ?? 0 );
		if ( ! in_array( $h, self::AUTO_CHOICES, true ) ) {
			self::done( 'error', __( 'Intervallo non valido.', 'lu3g-booking' ), $unit, $month );
		}
		update_option( self::AUTO_OPTION, $h, false );
		$user = wp_get_current_user();
		LU3G_Booking_Log::add( 'Aggiornamento automatico di Airbnb e Booking.com ' . ( $h ? 'ogni ' . $h . ( 1 === $h ? ' ora' : ' ore' ) : 'spento' ) . ( $user && $user->exists() ? ' (da ' . $user->user_login . ')' : '' ) . '.' );
		self::done( 'ok', $h ? sprintf( _n( 'Aggiornamento automatico attivo: ogni ora.', 'Aggiornamento automatico attivo: ogni %d ore.', $h, 'lu3g-booking' ), $h ) : __( 'Aggiornamento automatico spento: resta il pulsante "Aggiorna ora".', 'lu3g-booking' ), $unit, $month );
	}

	private static function flash(): void {
		$key = 'lu3g_booking_cal_msg_' . get_current_user_id();
		$msg = get_transient( $key );
		if ( ! is_array( $msg ) ) {
			return;
		}
		delete_transient( $key );
		echo '<p class="lu3g-flash' . ( 'error' === $msg[0] ? ' is-error' : '' ) . '">' . esc_html( $msg[1] ) . '</p>';
	}

	private static function done( string $type, string $message, int $unit, string $month ): void {
		set_transient( 'lu3g_booking_cal_msg_' . get_current_user_id(), array( $type, $message ), MINUTE_IN_SECONDS );
		$tab = 'lu3g_booking_prices' === ( $_POST['action'] ?? '' ) ? '#prezzi' : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- già verificato dal gestore
		wp_safe_redirect( self::url( array( 'alloggio' => $unit, 'mese' => preg_match( '/^\d{4}-\d{2}$/', $month ) ? $month : null ) ) . $tab );
		exit;
	}

	/* =========================================================
	 * Azioni
	 * ========================================================= */

	public static function handle_block(): void {
		if ( ! current_user_can( LU3G_Booking_Admin::CAP ) ) {
			wp_die( esc_html__( 'Non hai il permesso di farlo.', 'lu3g-booking' ), 403 );
		}
		check_admin_referer( 'lu3g_booking_block' );
		$unit  = absint( $_POST['alloggio'] ?? 0 );
		$month = sanitize_text_field( wp_unslash( $_POST['mese'] ?? '' ) );
		$first = sanitize_text_field( wp_unslash( $_POST['prima'] ?? '' ) );
		$last  = sanitize_text_field( wp_unslash( $_POST['ultima'] ?? '' ) );
		$note  = sanitize_text_field( wp_unslash( $_POST['nota'] ?? '' ) );
		$today = wp_date( 'Y-m-d' );

		$channel = self::channel();
		if ( ! $channel || ! isset( self::units()[ $unit ] ) ) {
			self::done( 'error', __( 'Alloggio non valido o Beds24 non attivo.', 'lu3g-booking' ), $unit, $month );
		}
		if ( ! self::is_date( $first ) || ! self::is_date( $last ) || $last < $first ) {
			self::done( 'error', __( 'Date non valide: l\'ultima notte deve essere uguale o successiva alla prima.', 'lu3g-booking' ), $unit, $month );
		}
		if ( $first < $today ) {
			self::done( 'error', __( 'Non si possono bloccare date passate.', 'lu3g-booking' ), $unit, $month );
		}
		$departure = self::next_day( $last );
		$nights    = LU3G_Booking_Pricing::nights( $first, $departure );
		if ( $nights > self::MAX_NIGHTS ) {
			self::done( 'error', sprintf( __( 'Al massimo %d notti per volta.', 'lu3g-booking' ), self::MAX_NIGHTS ), $unit, $month );
		}

		// Controllo in tempo reale: niente blocchi sopra prenotazioni o altri blocchi.
		delete_transient( LU3G_Booking_Channel_Beds24::AVAIL_PREFIX . $unit );
		$busy = LU3G_Booking_Bookings::unavailable_nights( $unit, $first, $last );
		if ( is_wp_error( $busy ) ) {
			self::done( 'error', $busy->get_error_message(), $unit, $month );
		}
		if ( $busy ) {
			self::done( 'error', sprintf( __( 'Alcune notti sono già occupate o bloccate (%s): scegli solo notti libere.', 'lu3g-booking' ), implode( ', ', array_map( static fn( $d ) => wp_date( 'j M', strtotime( $d . ' 12:00:00' ) ), array_slice( $busy, 0, 6 ) ) ) . ( count( $busy ) > 6 ? '…' : '' ) ), $unit, $month );
		}

		$res  = $channel->create_block( $unit, $first, $departure, $note );
		$user = wp_get_current_user();
		$who  = $user && $user->exists() ? ' da ' . $user->user_login : '';
		$what = get_the_title( $unit ) . ', ' . $first . ' → ' . $departure;
		if ( is_wp_error( $res ) ) {
			LU3G_Booking_Log::error( 'Blocco date non riuscito (' . $what . '): ' . $res->get_error_message() );
			self::done( 'error', $res->get_error_message(), $unit, $month );
		}
		LU3G_Booking_Log::add( 'Date bloccate dal calendario' . $who . ': ' . $what . ( $note ? ' (' . $note . ')' : '' ) . '. Beds24 #' . $res . '.' );
		self::done(
			'ok',
			sprintf( _n( 'Bloccata %d notte. Le date sono chiuse nel sito, in Beds24 e sui portali collegati.', 'Bloccate %d notti. Le date sono chiuse nel sito, in Beds24 e sui portali collegati.', $nights, 'lu3g-booking' ), $nights ),
			$unit,
			gmdate( 'Y-m', strtotime( $first ) )
		);
	}

	public static function handle_unblock(): void {
		$ref = preg_replace( '/\D/', '', (string) wp_unslash( $_POST['ref'] ?? '' ) );
		if ( ! current_user_can( LU3G_Booking_Admin::CAP ) ) {
			wp_die( esc_html__( 'Non hai il permesso di farlo.', 'lu3g-booking' ), 403 );
		}
		check_admin_referer( 'lu3g_booking_unblock_' . $ref );
		$unit    = absint( $_POST['alloggio'] ?? 0 );
		$month   = sanitize_text_field( wp_unslash( $_POST['mese'] ?? '' ) );
		$channel = self::channel();
		if ( ! $channel ) {
			self::done( 'error', __( 'Beds24 non è attivo.', 'lu3g-booking' ), $unit, $month );
		}
		$res  = $channel->remove_block( $ref );
		$user = wp_get_current_user();
		$who  = $user && $user->exists() ? ' da ' . $user->user_login : '';
		if ( is_wp_error( $res ) ) {
			LU3G_Booking_Log::error( 'Sblocco date non riuscito (Beds24 #' . $ref . '): ' . $res->get_error_message() );
			self::done( 'error', $res->get_error_message(), $unit, $month );
		}
		LU3G_Booking_Log::add( 'Date sbloccate dal calendario' . $who . ': ' . get_the_title( $unit ) . ', Beds24 #' . $ref . '.' );
		// Beds24 non avvisa sempre Airbnb quando un blocco sparisce: rimandiamo subito il calendario (0.10.8).
		$push = self::resync_unit( $unit, 'manuale' );
		if ( is_wp_error( $push ) ) {
			self::done( 'error', __( 'Date sbloccate nel sito e in Beds24, ma Airbnb e Booking.com non sono stati aggiornati: premi "Aggiorna ora tutti gli alloggi" qui sopra.', 'lu3g-booking' ) . ' ' . $push->get_error_message(), $unit, $month );
		}
		self::done( 'ok', __( 'Date sbloccate: sono di nuovo prenotabili nel sito, in Beds24, su Airbnb e su Booking.com.', 'lu3g-booking' ), $unit, $month );
	}

	/** "Prezzi e soggiorno": scrive prezzo per notte e notti minime/massime nel calendario Beds24. */
	public static function handle_prices(): void {
		if ( ! current_user_can( LU3G_Booking_Admin::CAP ) ) {
			wp_die( esc_html__( 'Non hai il permesso di farlo.', 'lu3g-booking' ), 403 );
		}
		check_admin_referer( 'lu3g_booking_prices' );
		$unit  = absint( $_POST['alloggio'] ?? 0 );
		$month = sanitize_text_field( wp_unslash( $_POST['mese'] ?? '' ) );
		$first = sanitize_text_field( wp_unslash( $_POST['prima'] ?? '' ) );
		$last  = sanitize_text_field( wp_unslash( $_POST['ultima'] ?? '' ) );
		$today = wp_date( 'Y-m-d' );

		$channel = self::channel();
		if ( ! $channel || ! isset( self::units()[ $unit ] ) ) {
			self::done( 'error', __( 'Alloggio non valido o Beds24 non attivo.', 'lu3g-booking' ), $unit, $month );
		}
		if ( ! self::is_date( $first ) || ! self::is_date( $last ) || $last < $first ) {
			self::done( 'error', __( 'Date non valide: l\'ultima notte deve essere uguale o successiva alla prima.', 'lu3g-booking' ), $unit, $month );
		}
		if ( $first < $today ) {
			self::done( 'error', __( 'Non si possono cambiare date passate.', 'lu3g-booking' ), $unit, $month );
		}
		$nights = LU3G_Booking_Pricing::nights( $first, self::next_day( $last ) );
		if ( $nights > self::MAX_NIGHTS ) {
			self::done( 'error', sprintf( __( 'Al massimo %d notti per volta.', 'lu3g-booking' ), self::MAX_NIGHTS ), $unit, $month );
		}

		$fields = array();
		$raw    = array(
			'price' => trim( str_replace( ',', '.', (string) wp_unslash( $_POST['prezzo'] ?? '' ) ) ),
			'min'   => trim( (string) wp_unslash( $_POST['minimo'] ?? '' ) ),
			'max'   => trim( (string) wp_unslash( $_POST['massimo'] ?? '' ) ),
		);
		if ( '' !== $raw['price'] ) {
			if ( ! is_numeric( $raw['price'] ) || (float) $raw['price'] < 1 || (float) $raw['price'] > 100000 ) {
				self::done( 'error', __( 'Prezzo non valido: scrivi un importo in euro, per esempio 120 o 135,50.', 'lu3g-booking' ), $unit, $month );
			}
			// Airbnb rifiuta prezzi sotto 10 € e, per un solo giorno sbagliato, scarta TUTTO l'aggiornamento di Beds24
			// (anche blocchi e prenotazioni): le date restavano aperte su Airbnb (0.10.1)
			if ( (float) $raw['price'] < self::MIN_PRICE ) {
				self::done( 'error', sprintf( __( 'Prezzo troppo basso: Airbnb non accetta meno di %d € a notte e, se ne riceve uno, rifiuta anche i blocchi e le prenotazioni mandati da Beds24 insieme. Scrivi almeno %d €.', 'lu3g-booking' ), self::MIN_PRICE, self::MIN_PRICE ), $unit, $month );
			}
			$fields['price'] = round( (float) $raw['price'], 2 );
		}
		if ( '' !== $raw['min'] ) {
			if ( ! ctype_digit( $raw['min'] ) || (int) $raw['min'] < 1 || (int) $raw['min'] > 365 ) {
				self::done( 'error', __( 'Notti minime non valide: un numero da 1 a 365.', 'lu3g-booking' ), $unit, $month );
			}
			$fields['min'] = (int) $raw['min'];
		}
		if ( '' !== $raw['max'] ) {
			if ( ! ctype_digit( $raw['max'] ) || (int) $raw['max'] > 365 ) {
				self::done( 'error', __( 'Notti massime non valide: un numero da 0 (nessun limite) a 365.', 'lu3g-booking' ), $unit, $month );
			}
			$fields['max'] = (int) $raw['max'];
		}
		if ( ! $fields ) {
			self::done( 'error', __( 'Scrivi almeno il prezzo, le notti minime o le notti massime.', 'lu3g-booking' ), $unit, $month );
		}
		if ( isset( $fields['min'], $fields['max'] ) && $fields['max'] > 0 && $fields['max'] < $fields['min'] ) {
			self::done( 'error', __( 'Le notti massime non possono essere meno delle minime.', 'lu3g-booking' ), $unit, $month );
		}

		$res   = $channel->set_room_calendar( $unit, $first, $last, $fields );
		$user  = wp_get_current_user();
		$who   = $user && $user->exists() ? ' da ' . $user->user_login : '';
		$parts = array();
		if ( isset( $fields['price'] ) ) {
			$parts[] = LU3G_Booking_Pricing::format( (int) round( $fields['price'] * 100 ) ) . ' a notte';
		}
		if ( isset( $fields['min'] ) ) {
			$parts[] = 'minimo ' . $fields['min'] . ' notti';
		}
		if ( isset( $fields['max'] ) ) {
			$parts[] = $fields['max'] ? 'massimo ' . $fields['max'] . ' notti' : 'nessun massimo';
		}
		$what = get_the_title( $unit ) . ', notti dal ' . $first . ' al ' . $last . ': ' . implode( ', ', $parts );
		if ( is_wp_error( $res ) ) {
			LU3G_Booking_Log::error( 'Prezzi e soggiorno non salvati (' . $what . '): ' . $res->get_error_message() );
			self::done( 'error', $res->get_error_message(), $unit, $month );
		}
		LU3G_Booking_Log::add( 'Prezzi e soggiorno cambiati dal calendario' . $who . ': ' . $what . '.' );

		// Beds24 tiene il "Minimum Stay" della camera come soglia: un minimo per periodo più basso viene salvato
		// ma non vale (0.10.15). Si rilegge il primo giorno e, se il minimo è più alto, lo si dice.
		if ( isset( $fields['min'] ) && method_exists( $channel, 'room_calendar' ) ) {
			$check = $channel->room_calendar( $unit, $first, $first );
			$got   = is_array( $check ) && isset( $check[ $first ] ) ? (int) $check[ $first ]['min'] : 0;
			if ( $got > $fields['min'] ) {
				LU3G_Booking_Log::error( sprintf( 'Notti minime non applicate da Beds24 (%s): chieste %d, in vigore %d. Il soggiorno minimo della camera in Beds24 è più alto.', get_the_title( $unit ), $fields['min'], $got ) );
				self::done(
					'error',
					sprintf( __( 'Salvato, ma Beds24 tiene ancora %1$d notti minime invece di %2$d: il "Minimum Stay" della camera in Beds24 (Properties → Rooms → Setup) è più alto e fa da soglia. Abbassalo lì e poi salva di nuovo qui.', 'lu3g-booking' ), $got, $fields['min'] ),
					$unit,
					gmdate( 'Y-m', strtotime( $first ) )
				);
			}
		}

		self::done(
			'ok',
			sprintf( _n( 'Salvato per %1$d notte: %2$s. Beds24 lo invia ai portali collegati entro qualche minuto.', 'Salvato per %1$d notti: %2$s. Beds24 lo invia ai portali collegati entro qualche minuto.', $nights, 'lu3g-booking' ), $nights, implode( ', ', $parts ) ),
			$unit,
			gmdate( 'Y-m', strtotime( $first ) )
		);
	}
}
