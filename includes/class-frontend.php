<?php
/**
 * Shortcode (in Elementor: widget "Shortcode"):
 *   [lu3g_booking]          modulo di prenotazione con calendario. Sulla pagina di un alloggio usa
 *                           l'alloggio corrente, altrove mostra la scelta. Attributi opzionali id="123" e
 *                           layout="wizard|classic" (predefinito: impostazione "Layout del modulo").
 *                           La procedura guidata vale per un solo alloggio: con la scelta tra più alloggi
 *                           si usa sempre il layout classico.
 *   [lu3g_booking_result]   pagina di esito del pagamento (da scegliere in LU3G Booking → Impostazioni).
 *
 * Aspetto: colori e arrotondamento si scelgono nelle impostazioni (scheda Aspetto) e diventano
 * variabili CSS (--lu3g-bk-accent, --lu3g-bk-text, --lu3g-bk-bg, --lu3g-bk-radius). Font e
 * dimensioni ereditano dal tema; per ritocchi si possono sovrascrivere le variabili nel tema.
 */

defined( 'ABSPATH' ) || exit;

class LU3G_Booking_Frontend {

	public static function init(): void {
		add_shortcode( 'lu3g_booking', array( __CLASS__, 'form' ) );
		add_shortcode( 'lu3g_booking_result', array( __CLASS__, 'result' ) );
	}

	public static function assets(): void {
		$s = LU3G_Booking_Settings::all();
		wp_enqueue_style( 'lu3g-booking', LU3G_BOOKING_URL . 'assets/booking.css', array(), LU3G_BOOKING_VERSION );
		wp_enqueue_script( 'lu3g-booking', LU3G_BOOKING_URL . 'assets/booking.js', array(), LU3G_BOOKING_VERSION, true );
		wp_localize_script( 'lu3g-booking', 'LU3G_BOOKING', array(
			'api'       => esc_url_raw( rest_url( LU3G_Booking_REST::NS ) ),
			'nonce'     => wp_create_nonce( 'lu3g_booking' ),
			// con l'intestazione X-WP-Nonce la REST API riconosce l'utente collegato, così il nonce sopra combacia
			'restNonce' => wp_create_nonce( 'wp_rest' ),
			// prenotazione di prova (0.10.4): l'interruttore compare solo a chi gestisce le prenotazioni
			'prova'     => current_user_can( LU3G_Booking_Admin::CAP ) ? 1 : 0,
			'today'     => wp_date( 'Y-m-d' ),
			'maxDays'   => min( 395, (int) $s['max_days_ahead'] ),
			'minNights' => (int) $s['min_nights'],
			'locale'    => str_replace( '_', '-', determine_locale() ),
			'i18n'      => array(
				'prev'          => __( 'Mese precedente', 'lu3g-booking' ),
				'next'          => __( 'Mese successivo', 'lu3g-booking' ),
				'busy'          => __( 'non disponibile', 'lu3g-booking' ),
				'checkoutOnly'  => __( 'solo partenza', 'lu3g-booking' ),
				'arrival'       => __( 'arrivo', 'lu3g-booking' ),
				'departure'     => __( 'partenza', 'lu3g-booking' ),
				'pickArrival'   => __( 'Scegli il giorno di arrivo', 'lu3g-booking' ),
				'pickDeparture' => __( 'Ora scegli il giorno di partenza', 'lu3g-booking' ),
				'minNights'     => __( 'Soggiorno minimo: %d notti', 'lu3g-booking' ),
				'night'         => __( 'notte', 'lu3g-booking' ),
				'nights'        => __( 'notti', 'lu3g-booking' ),
				'guest'         => __( 'ospite', 'lu3g-booking' ),
				'guests'        => __( 'ospiti', 'lu3g-booking' ),
				'tax'           => __( 'Tassa di soggiorno', 'lu3g-booking' ),
				'taxOnsite'     => __( 'Tassa di soggiorno, da pagare in struttura', 'lu3g-booking' ),
				'total'         => __( 'Totale', 'lu3g-booking' ),
				'dueNow'        => __( 'Da pagare ora', 'lu3g-booking' ),
				'balance'       => __( 'Saldo successivo', 'lu3g-booking' ),
				'payBtn'        => __( 'Prenota e paga %s', 'lu3g-booking' ),
				'payBtnEmpty'   => __( 'Prenota e paga', 'lu3g-booking' ),
				'noDates'       => __( 'Scegli le date per vedere il prezzo.', 'lu3g-booking' ),
				'calculating'   => __( 'Calcolo del prezzo…', 'lu3g-booking' ),
				'pickUnit'      => __( 'Scegli prima l\'alloggio.', 'lu3g-booking' ),
				'rangeBusy'     => __( 'Alcune notti selezionate non sono disponibili.', 'lu3g-booking' ),
				'loadError'     => __( 'Non riusciamo a leggere la disponibilità. Riprova tra poco o scrivici.', 'lu3g-booking' ),
				'genericError'  => __( 'Errore, riprova.', 'lu3g-booking' ),
				'missing'       => __( 'Completa i campi obbligatori evidenziati.', 'lu3g-booking' ),
				'res'           => array(
					'confermata' => array( __( 'Le tue date sono confermate', 'lu3g-booking' ), __( 'Ti abbiamo inviato un\'email con il riepilogo.', 'lu3g-booking' ) ),
					'pagata'     => array( __( 'Pagamento ricevuto', 'lu3g-booking' ), __( 'Stiamo completando la conferma: riceverai un\'email a breve.', 'lu3g-booking' ) ),
					'hold'       => array( __( 'Verifica del pagamento', 'lu3g-booking' ), __( 'Attendi qualche secondo, la pagina si aggiorna da sola.', 'lu3g-booking' ) ),
					'scaduta'    => array( __( 'Tempo scaduto', 'lu3g-booking' ), __( 'Il tempo per il pagamento è scaduto e le date sono state rilasciate.', 'lu3g-booking' ) ),
					'annullata'  => array( __( 'Pagamento annullato', 'lu3g-booking' ), __( 'Nessun addebito: le date sono state rilasciate.', 'lu3g-booking' ) ),
					'rimborsata' => array( __( 'Date non più disponibili', 'lu3g-booking' ), __( 'Il pagamento è stato rimborsato per intero.', 'lu3g-booking' ) ),
					'prova'      => array( __( 'Prenotazione di prova registrata', 'lu3g-booking' ), __( 'Nessuna data bloccata e nessun pagamento. Le email sono partite con [PROVA] nell\'oggetto.', 'lu3g-booking' ) ),
				),
				'testLabel'     => __( 'Prenotazione di prova', 'lu3g-booking' ),
				'testHelp'      => __( 'Visibile solo agli amministratori. Non blocca le date, non chiede il pagamento, manda le email con [PROVA] nell\'oggetto.', 'lu3g-booking' ),
				'testBtn'       => __( 'Invia prenotazione di prova', 'lu3g-booking' ),
				'payUntil'      => __( 'Date bloccate per te fino alle %s', 'lu3g-booking' ),
				'payExpired'    => __( 'Il tempo per il pagamento è scaduto e le date sono state rilasciate. Puoi riprovare.', 'lu3g-booking' ),
				'payLoadError'  => __( 'Il modulo di pagamento non si è caricato. Controlla la connessione e riprova.', 'lu3g-booking' ),
				'payCancelled'  => __( 'Pagamento annullato: le date sono di nuovo libere.', 'lu3g-booking' ),
				'resUnit'       => __( 'Alloggio', 'lu3g-booking' ),
				'resDates'      => __( 'Date', 'lu3g-booking' ),
				'resGuests'     => __( 'Ospiti', 'lu3g-booking' ),
				'resPaid'       => __( 'Pagato', 'lu3g-booking' ),
				'resTotal'      => __( 'Totale', 'lu3g-booking' ),
				'resBack'       => __( 'Torna alla prenotazione', 'lu3g-booking' ),
			),
		) );
		$font = trim( preg_replace( '/[^\p{L}\p{N} \-]/u', '', (string) ( $s['font_heading'] ?? '' ) ) );
		wp_add_inline_style( 'lu3g-booking', sprintf(
			'.lu3g-bk{--lu3g-bk-accent:%1$s;--lu3g-bk-text:%2$s;--lu3g-bk-bg:%3$s;--lu3g-bk-radius:%4$dpx%5$s}',
			esc_attr( $s['color_accent'] ),
			esc_attr( $s['color_text'] ),
			esc_attr( $s['color_bg'] ),
			(int) $s['radius'],
			'' !== $font ? ';--lu3g-bk-heading-font:"' . $font . '",Georgia,serif' : ''
		) );
	}

	/** Riquadro di avviso al posto del modulo (alloggio non prenotabile, pagamenti non ancora attivi). */
	private static function notice( string $title, string $text ): string {
		wp_enqueue_style( 'lu3g-booking', LU3G_BOOKING_URL . 'assets/booking.css', array(), LU3G_BOOKING_VERSION );
		return '<div class="lu3g-bk lu3g-bk--notice" role="status"><p class="lu3g-bk__notice-title">' . esc_html( $title ) . '</p><p>' . esc_html( $text ) . '</p></div>';
	}

	/**
	 * Testo del consenso privacy (0.10.16): [ testo con %s al posto del link, testo del link ].
	 * Con il titolare impostato: dichiarazione completa ai sensi dell'art. 13 GDPR; altrimenti "Ho letto e accetto la Privacy Policy".
	 */
	public static function privacy_text(): array {
		$holder = trim( str_replace( '%', '', (string) LU3G_Booking_Settings::get( 'privacy_holder' ) ) );
		if ( '' === $holder ) {
			/* translators: %s: link alla Privacy Policy */
			return array( __( 'Ho letto e accetto la %s', 'lu3g-booking' ), __( 'Privacy Policy', 'lu3g-booking' ) );
		}
		/* translators: 1: link all'informativa privacy, 2: titolare del trattamento (nome e codice fiscale o P.IVA) */
		$text = sprintf( __( 'Dichiaro di aver preso visione dell\'%1$s fornitami dal titolare del trattamento dei dati (%2$s) ai sensi dell\'art. 13 del Reg. UE 2016/679 e autorizzo il trattamento dei miei dati personali.', 'lu3g-booking' ), '%s', $holder );
		return array( $text, __( 'informativa sulla privacy', 'lu3g-booking' ) );
	}

	public static function max_guests( int $id ): int {
		return absint( get_post_meta( $id, LU3G_Booking_Settings::meta( 'guests' ), true ) ) ?: 10;
	}

	public static function form( $atts ): string {
		$atts      = shortcode_atts( array( 'id' => 0, 'dimora' => 0, 'layout' => '' ), $atts, 'lu3g_booking' );
		$post_type = LU3G_Booking_Settings::get( 'post_type' );
		$unit      = absint( $atts['id'] ) ?: absint( $atts['dimora'] ) ?: ( get_post_type() === $post_type ? get_the_ID() : 0 );
		$units     = $unit ? array( $unit ) : LU3G_Booking_Bookings::dimore_ids();
		$providers = LU3G_Booking_Bookings::enabled_providers();

		if ( ! $units ) {
			return '';
		}
		$bookable = array_values( array_filter( $units, function ( $id ) {
			return ! LU3G_Booking_Settings::unavailable( (int) $id );
		} ) );
		if ( ! $bookable ) {
			return self::notice(
				__( 'Al momento non prenotabile', 'lu3g-booking' ),
				__( 'Questo alloggio non accetta prenotazioni online per ora. Scrivici per informazioni.', 'lu3g-booking' )
			);
		}
		$preview = '';
		if ( ! $providers ) {
			if ( ! current_user_can( 'manage_options' ) ) {
				return self::notice(
					__( 'Prenotazione online in arrivo', 'lu3g-booking' ),
					__( 'Presto potrai prenotare direttamente da qui. Nel frattempo scrivici per disponibilità e prezzi.', 'lu3g-booking' )
				);
			}
			// Anteprima per l'amministratore: il calendario si vede, il pagamento no (il server rifiuta comunque).
			$preview = '<p class="lu3g-bk__preview">' . esc_html__( 'Anteprima visibile solo agli amministratori: il pagamento non è attivo finché non inserisci le chiavi in wp-config.php (LU3G Booking → Panoramica). I visitatori vedono un avviso al posto del modulo.', 'lu3g-booking' ) . '</p>';
		}
		$layout = in_array( $atts['layout'], array( 'wizard', 'classic' ), true ) ? $atts['layout'] : (string) LU3G_Booking_Settings::get( 'layout' );
		if ( 'classic' !== $layout && 1 === count( $units ) ) {
			return LU3G_Booking_Wizard::render( (int) $units[0], $providers, $preview );
		}
		self::assets();
		$privacy = LU3G_Booking_Settings::get( 'privacy_url' );
		$uid     = 'lu3g-bk-' . wp_rand( 1000, 9999 );
		$single  = 1 === count( $units );
		$first   = $units[0];
		$hold    = (int) LU3G_Booking_Settings::get( 'hold_minutes' );
		$step    = $single ? 0 : 1; // con la scelta dell'alloggio la numerazione parte da lì

		ob_start();
		?>
		<div class="lu3g-bk" id="<?php echo esc_attr( $uid ); ?>">
			<?php echo $preview; // phpcs:ignore WordPress.Security.EscapeOutput -- già escapato sopra ?>
			<form class="lu3g-bk__form" novalidate>
				<div class="lu3g-bk__main">

					<?php if ( $single ) : ?>
						<input type="hidden" name="dimora" value="<?php echo esc_attr( $first ); ?>" data-max="<?php echo esc_attr( self::max_guests( $first ) ); ?>" data-title="<?php echo esc_attr( get_the_title( $first ) ); ?>">
					<?php else : ?>
						<fieldset class="lu3g-bk__step lu3g-bk__units">
							<legend class="lu3g-bk__step-title"><span class="lu3g-bk__num" aria-hidden="true">1</span><?php esc_html_e( 'Alloggio', 'lu3g-booking' ); ?></legend>
							<div class="lu3g-bk__unit-list">
								<?php foreach ( $units as $id ) : ?>
									<label class="lu3g-bk__unit">
										<?php $off = ! in_array( $id, $bookable, true ); ?>
										<input type="radio" name="dimora" value="<?php echo esc_attr( $id ); ?>" data-max="<?php echo esc_attr( self::max_guests( $id ) ); ?>" data-title="<?php echo esc_attr( get_the_title( $id ) ); ?>" required<?php echo $off ? ' disabled' : ''; ?>>
										<span class="lu3g-bk__unit-name"><?php echo esc_html( get_the_title( $id ) ); ?></span>
										<span class="lu3g-bk__unit-meta"><?php echo esc_html( $off ? __( 'al momento non prenotabile', 'lu3g-booking' ) : sprintf( /* translators: %d: numero ospiti */ __( 'fino a %d ospiti', 'lu3g-booking' ), self::max_guests( $id ) ) ); ?></span>
									</label>
								<?php endforeach; ?>
							</div>
						</fieldset>
					<?php endif; ?>

					<section class="lu3g-bk__step">
						<h3 class="lu3g-bk__step-title"><span class="lu3g-bk__num" aria-hidden="true"><?php echo (int) ( 1 + $step ); ?></span><?php esc_html_e( 'Date del soggiorno', 'lu3g-booking' ); ?></h3>
						<div class="lu3g-bk__dates">
							<div class="lu3g-bk__date" data-role="arrival">
								<span class="lu3g-bk__date-label"><?php esc_html_e( 'Arrivo', 'lu3g-booking' ); ?></span>
								<span class="lu3g-bk__date-value">—</span>
							</div>
							<div class="lu3g-bk__date" data-role="departure">
								<span class="lu3g-bk__date-label"><?php esc_html_e( 'Partenza', 'lu3g-booking' ); ?></span>
								<span class="lu3g-bk__date-value">—</span>
							</div>
						</div>
						<p class="lu3g-bk__hint" aria-live="polite"></p>
						<div class="lu3g-bk__cal" aria-label="<?php esc_attr_e( 'Calendario delle disponibilità', 'lu3g-booking' ); ?>"></div>
						<div class="lu3g-bk__cal-foot">
							<ul class="lu3g-bk__legend" aria-hidden="true">
								<li><i class="is-free"></i><?php esc_html_e( 'Disponibile', 'lu3g-booking' ); ?></li>
								<li><i class="is-busy"></i><?php esc_html_e( 'Non disponibile', 'lu3g-booking' ); ?></li>
								<li><i class="is-sel"></i><?php esc_html_e( 'Il tuo soggiorno', 'lu3g-booking' ); ?></li>
							</ul>
							<button type="button" class="lu3g-bk__link lu3g-bk__clear" hidden><?php esc_html_e( 'Cancella le date', 'lu3g-booking' ); ?></button>
						</div>
						<input type="hidden" name="arrivo" value="">
						<input type="hidden" name="partenza" value="">
					</section>

					<section class="lu3g-bk__step">
						<h3 class="lu3g-bk__step-title"><span class="lu3g-bk__num" aria-hidden="true"><?php echo (int) ( 2 + $step ); ?></span><?php esc_html_e( 'Ospiti', 'lu3g-booking' ); ?></h3>
						<div class="lu3g-bk__guests">
							<button type="button" class="lu3g-bk__step-btn" data-step="-1" aria-label="<?php esc_attr_e( 'Un ospite in meno', 'lu3g-booking' ); ?>">−</button>
							<output class="lu3g-bk__guests-value" aria-live="polite">2</output>
							<button type="button" class="lu3g-bk__step-btn" data-step="1" aria-label="<?php esc_attr_e( 'Un ospite in più', 'lu3g-booking' ); ?>">+</button>
							<span class="lu3g-bk__guests-max"></span>
							<input type="hidden" name="ospiti" value="2">
						</div>
					</section>

					<section class="lu3g-bk__step">
						<h3 class="lu3g-bk__step-title"><span class="lu3g-bk__num" aria-hidden="true"><?php echo (int) ( 3 + $step ); ?></span><?php esc_html_e( 'I tuoi dati', 'lu3g-booking' ); ?></h3>
						<div class="lu3g-bk__grid">
							<label class="lu3g-bk__field"><span><?php esc_html_e( 'Nome', 'lu3g-booking' ); ?> *</span><input type="text" name="nome" autocomplete="given-name" required></label>
							<label class="lu3g-bk__field"><span><?php esc_html_e( 'Cognome', 'lu3g-booking' ); ?> *</span><input type="text" name="cognome" autocomplete="family-name" required></label>
							<label class="lu3g-bk__field"><span><?php esc_html_e( 'Email', 'lu3g-booking' ); ?> *</span><input type="email" name="email" autocomplete="email" required></label>
							<label class="lu3g-bk__field"><span><?php esc_html_e( 'Telefono', 'lu3g-booking' ); ?></span><input type="tel" name="telefono" autocomplete="tel"></label>
							<label class="lu3g-bk__field lu3g-bk__field--wide"><span><?php esc_html_e( 'Messaggio', 'lu3g-booking' ); ?></span><textarea name="messaggio" rows="3" placeholder="<?php esc_attr_e( 'Orario di arrivo, richieste particolari…', 'lu3g-booking' ); ?>"></textarea></label>
						</div>
						<label class="lu3g-bk__trap" aria-hidden="true">Sito web <input type="text" name="sito_web" tabindex="-1" autocomplete="off"></label>
					</section>
				</div>

				<aside class="lu3g-bk__summary" aria-label="<?php esc_attr_e( 'Riepilogo', 'lu3g-booking' ); ?>">
					<div class="lu3g-bk__summary-inner">
						<p class="lu3g-bk__summary-kicker"><?php esc_html_e( 'Riepilogo', 'lu3g-booking' ); ?></p>
						<p class="lu3g-bk__summary-title"><?php echo $single ? esc_html( get_the_title( $first ) ) : '—'; ?></p>
						<p class="lu3g-bk__summary-stay"></p>
						<div class="lu3g-bk__quote" aria-live="polite"></div>

						<fieldset class="lu3g-bk__methods"<?php echo 1 === count( $providers ) ? ' hidden' : ''; ?>>
							<legend><?php esc_html_e( 'Metodo di pagamento', 'lu3g-booking' ); ?></legend>
							<?php foreach ( $providers as $i => $p ) : ?>
								<label class="lu3g-bk__method">
									<input type="radio" name="metodo" value="<?php echo esc_attr( $p ); ?>" <?php checked( 0, $i ); ?>>
									<span><?php echo 'stripe' === $p ? esc_html__( 'Carta di credito o debito', 'lu3g-booking' ) : 'PayPal'; ?></span>
								</label>
							<?php endforeach; ?>
						</fieldset>

						<label class="lu3g-bk__consent">
							<input type="checkbox" name="privacy" value="1" required>
							<span>
								<?php
								list( $ptext, $plink ) = self::privacy_text();
								$label = $privacy
									? '<a href="' . esc_url( $privacy ) . '" target="_blank" rel="noopener">' . esc_html( $plink ) . '</a>'
									: esc_html( $plink );
								$ptext = explode( '%s', $ptext, 2 );
								echo esc_html( $ptext[0] ) . $label . esc_html( $ptext[1] ?? '' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $label già pulito
								?>
								*</span>
						</label>

						<p class="lu3g-bk__error" role="alert" hidden></p>
						<button type="submit" class="lu3g-bk__submit" disabled><?php esc_html_e( 'Prenota e paga', 'lu3g-booking' ); ?></button>
						<p class="lu3g-bk__note">
							<?php
							/* translators: %d: minuti */
							echo esc_html( sprintf( __( 'Pagamento sicuro. Le date restano bloccate per te %d minuti mentre completi il pagamento.', 'lu3g-booking' ), $hold ) );
							?>
						</p>
					</div>
				</aside>
			</form>

			<section class="lu3g-bk__pay" hidden aria-label="<?php esc_attr_e( 'Pagamento', 'lu3g-booking' ); ?>">
				<div class="lu3g-bk__pay-head">
					<button type="button" class="lu3g-bk__link lu3g-bk__pay-back">← <?php esc_html_e( 'Modifica la prenotazione', 'lu3g-booking' ); ?></button>
					<p class="lu3g-bk__pay-timer" aria-live="polite"></p>
				</div>
				<div class="lu3g-bk__pay-summary">
					<p class="lu3g-bk__summary-kicker"><?php esc_html_e( 'Pagamento sicuro', 'lu3g-booking' ); ?></p>
					<p class="lu3g-bk__pay-title"></p>
					<p class="lu3g-bk__pay-stay"></p>
				</div>
				<div class="lu3g-bk__pay-frame"></div>
				<p class="lu3g-bk__error lu3g-bk__pay-error" role="alert" hidden></p>
			</section>
		</div>
		<?php
		return (string) ob_get_clean();
	}

	public static function result(): string {
		$token = isset( $_GET['prenotazione'] ) ? sanitize_text_field( wp_unslash( $_GET['prenotazione'] ) ) : '';
		if ( '' === $token ) {
			return '';
		}
		self::assets();
		return '<div class="lu3g-bk lu3g-bk-result" data-token="' . esc_attr( $token ) . '" data-state="hold">'
			. '<div class="lu3g-bk-result__icon" aria-hidden="true"></div>'
			. '<h2 class="lu3g-bk-result__title">' . esc_html__( 'Verifica del pagamento', 'lu3g-booking' ) . '</h2>'
			. '<p class="lu3g-bk-result__text" aria-live="polite">' . esc_html__( 'Attendi qualche secondo, la pagina si aggiorna da sola.', 'lu3g-booking' ) . '</p>'
			. '<dl class="lu3g-bk-result__details" hidden></dl>'
			. '</div>';
	}
}
