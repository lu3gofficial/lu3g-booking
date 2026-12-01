<?php
/**
 * Modulo di prenotazione come procedura guidata in 4 passi (Date · Ospiti · Dati · Pagamento).
 *
 * Il PHP prepara solo il contenitore, la configurazione e i testi tradotti: la procedura la disegna
 * assets/wizard.js. Usa gli stessi endpoint del modulo classico (/disponibilita, /preventivo, /prenota,
 * /annulla, /stato): il prezzo lo calcola e lo verifica sempre il server.
 */

defined( 'ABSPATH' ) || exit;

class LU3G_Booking_Wizard {

	public static function render( int $dimora, array $providers, string $preview = '' ): string {
		self::assets();
		$s      = LU3G_Booking_Settings::all();
		$title  = get_the_title( $dimora );
		$config = array(
			'dimora'     => $dimora,
			'title'      => wp_strip_all_tags( $title ),
			'max'        => LU3G_Booking_Frontend::max_guests( $dimora ),
			'providers'  => array_values( $providers ),
			'privacy'    => esc_url_raw( (string) $s['privacy_url'] ),
			'contact'    => esc_url_raw( (string) $s['contact_url'] ),
			'hold'       => (int) $s['hold_minutes'],
			'currency'   => strtoupper( (string) $s['currency'] ) ?: 'EUR',
			'admin'      => current_user_can( 'manage_options' ),
			'preview'    => '' !== $preview, // pagamenti non attivi: anteprima per l'amministratore
			// notti minime (impostazioni o channel manager): compaiono nel modulo fin dal primo passo
			'minNights'  => LU3G_Booking_Bookings::min_stay( $dimora, wp_date( 'Y-m-d' ), wp_date( 'Y-m-d', time() + min( 395, (int) $s['max_days_ahead'] ) * DAY_IN_SECONDS ) )['base'],
		);

		ob_start();
		?>
		<div class="lu3g-bk lu3g-bk--wizard" data-config="<?php echo esc_attr( wp_json_encode( $config ) ); ?>">
			<?php echo $preview; // phpcs:ignore WordPress.Security.EscapeOutput -- già escapato da LU3G_Booking_Frontend ?>
			<noscript><p class="lu3g-bk__notice-title"><?php esc_html_e( 'Per prenotare online serve JavaScript attivo nel browser.', 'lu3g-booking' ); ?></p></noscript>
		</div>
		<?php
		return (string) ob_get_clean();
	}

	private static function assets(): void {
		LU3G_Booking_Frontend::assets(); // configurazione comune (api, nonce, lingua) e colori dalle impostazioni
		wp_enqueue_style( 'lu3g-booking-wizard', LU3G_BOOKING_URL . 'assets/wizard.css', array(), LU3G_BOOKING_VERSION );
		wp_enqueue_script( 'lu3g-booking-wizard', LU3G_BOOKING_URL . 'assets/wizard.js', array( 'lu3g-booking' ), LU3G_BOOKING_VERSION, true );
		wp_localize_script( 'lu3g-booking-wizard', 'LU3G_BOOKING_WIZARD', array( 'i18n' => self::strings() ) );
	}

	/** Testi della procedura. %1$s, %2$s… vengono sostituiti dal JS. */
	private static function strings(): array {
		return array(
			'kicker'        => __( '%s · Prenotazione', 'lu3g-booking' ),
			'steps'         => array( __( 'Date', 'lu3g-booking' ), __( 'Ospiti', 'lu3g-booking' ), __( 'Dati', 'lu3g-booking' ), __( 'Pagamento', 'lu3g-booking' ) ),
			'progress'      => __( 'Avanzamento della prenotazione', 'lu3g-booking' ),
			'stepOf'        => __( 'Passo %1$s di %2$s: %3$s', 'lu3g-booking' ),
			'titles'        => array(
				__( 'Quando vuoi venire?', 'lu3g-booking' ),
				__( 'Quanti sarete?', 'lu3g-booking' ),
				__( 'A chi intestiamo la prenotazione?', 'lu3g-booking' ),
				__( 'Controlla e paga', 'lu3g-booking' ),
			),
			'subtitles'     => array(
				__( 'Scegli arrivo e partenza. Sotto ogni giorno trovi il prezzo a notte.', 'lu3g-booking' ),
				__( '%1$s ospita fino a %2$s persone.', 'lu3g-booking' ),
				__( 'Ti mandiamo la conferma via email.', 'lu3g-booking' ),
				__( 'Un ultimo sguardo prima del pagamento sicuro.', 'lu3g-booking' ),
			),
			'subtitleNoPrices' => __( 'Scegli il giorno di arrivo e quello di partenza.', 'lu3g-booking' ),
			'back'          => __( 'Indietro', 'lu3g-booking' ),
			'continue'      => __( 'Continua', 'lu3g-booking' ),
			'pay'           => __( 'Paga %s', 'lu3g-booking' ),
			'payPlain'      => __( 'Paga', 'lu3g-booking' ),
			'wait'          => __( 'Un attimo…', 'lu3g-booking' ),
			// passo 1
			'arrival'       => __( 'Arrivo', 'lu3g-booking' ),
			'departure'     => __( 'Partenza', 'lu3g-booking' ),
			'night'         => __( 'notte', 'lu3g-booking' ),
			'nights'        => __( 'notti', 'lu3g-booking' ),
			'clear'         => __( 'Cancella', 'lu3g-booking' ),
			'prevMonth'     => __( 'Mese precedente', 'lu3g-booking' ),
			'nextMonth'     => __( 'Mese successivo', 'lu3g-booking' ),
			'calendar'      => __( 'Calendario delle disponibilità', 'lu3g-booking' ),
			'perNight'      => __( '%s a notte', 'lu3g-booking' ),
			'unavailable'   => __( 'non disponibile', 'lu3g-booking' ),
			'checkoutOnly'  => __( 'solo partenza', 'lu3g-booking' ),
			'selArrival'    => __( 'arrivo scelto', 'lu3g-booking' ),
			'selDeparture'  => __( 'partenza scelta', 'lu3g-booking' ),
			'minStay'       => __( 'Soggiorno minimo %s notti', 'lu3g-booking' ),
			'minStayFrom'   => __( 'Soggiorno minimo: %s notti.', 'lu3g-booking' ),
			'needDates'     => __( 'Scegli arrivo e partenza', 'lu3g-booking' ),
			'needDeparture' => __( 'Ora scegli il giorno di partenza', 'lu3g-booking' ),
			'loading'       => __( 'Carico la disponibilità…', 'lu3g-booking' ),
			'availErrTitle' => __( 'Non riusciamo a leggere la disponibilità', 'lu3g-booking' ),
			'availErrText'  => __( 'Le date non sono cambiate e nessuna prenotazione è stata fatta. Riprova tra poco, oppure scrivici e ti rispondiamo noi.', 'lu3g-booking' ),
			'retry'         => __( 'Riprova', 'lu3g-booking' ),
			'contactUs'     => __( 'Scrivici', 'lu3g-booking' ),
			'taken'         => __( 'Queste date sono appena state prenotate, scegline altre.', 'lu3g-booking' ),
			'notActiveTitle'=> __( 'Prenotazione online non ancora attiva', 'lu3g-booking' ),
			'notActive'     => __( 'La prenotazione online per questa dimora non è ancora attiva. Scrivici e ti rispondiamo subito.', 'lu3g-booking' ),
			'adminNote'     => __( 'Nota per l\'amministratore: %s', 'lu3g-booking' ),
			// passo 2
			'guest'         => __( 'ospite', 'lu3g-booking' ),
			'guests'        => __( 'ospiti', 'lu3g-booking' ),
			'lessGuest'     => __( 'Un ospite in meno', 'lu3g-booking' ),
			'moreGuest'     => __( 'Un ospite in più', 'lu3g-booking' ),
			'maxGuests'     => __( 'Massimo %s ospiti', 'lu3g-booking' ),
			// passo 3
			'firstName'     => __( 'Nome', 'lu3g-booking' ),
			'lastName'      => __( 'Cognome', 'lu3g-booking' ),
			'email'         => __( 'Email', 'lu3g-booking' ),
			'phone'         => __( 'Telefono', 'lu3g-booking' ),
			'message'       => __( 'Messaggio', 'lu3g-booking' ),
			'messageHelp'   => __( 'Orario di arrivo, richieste particolari', 'lu3g-booking' ),
			'required'      => __( 'obbligatorio', 'lu3g-booking' ),
			'emailBad'      => __( 'Controlla l\'indirizzo email', 'lu3g-booking' ),
			'needData'      => __( 'Compila nome, cognome ed email', 'lu3g-booking' ),
			// passo 4
			'rowDates'      => __( 'Date', 'lu3g-booking' ),
			'rowGuests'     => __( 'Ospiti', 'lu3g-booking' ),
			'rowHolder'     => __( 'Intestatario', 'lu3g-booking' ),
			'edit'          => __( 'Modifica', 'lu3g-booking' ),
			'editLabel'     => __( 'Modifica: %s', 'lu3g-booking' ),
			'stay'          => __( 'Soggiorno, %s', 'lu3g-booking' ),
			'tax'           => __( 'Tassa di soggiorno', 'lu3g-booking' ),
			'taxOnsite'     => __( 'Tassa di soggiorno, da pagare in struttura', 'lu3g-booking' ),
			'total'         => __( 'Totale', 'lu3g-booking' ),
			'dueNow'        => __( 'Da pagare ora', 'lu3g-booking' ),
			'balance'       => __( 'Saldo successivo', 'lu3g-booking' ),
			'calculating'   => __( 'Calcolo del prezzo…', 'lu3g-booking' ),
			'method'        => __( 'Metodo di pagamento', 'lu3g-booking' ),
			'methodStripe'  => __( 'Carta, Apple Pay, Google Pay', 'lu3g-booking' ),
			'methodPaypal'  => __( 'PayPal', 'lu3g-booking' ),
			'privacyLink'   => __( 'Privacy Policy', 'lu3g-booking' ),
			'privacy'       => __( 'Ho letto e accetto la %s', 'lu3g-booking' ),
			'needPrivacy'   => __( 'Accetta la privacy per continuare', 'lu3g-booking' ),
			'secure'        => __( 'Pagamento sicuro con Stripe · le date restano bloccate %s minuti', 'lu3g-booking' ),
			'securePaypal'  => __( 'Pagamento sicuro · le date restano bloccate %s minuti', 'lu3g-booking' ),
			'payUntil'      => __( 'Date bloccate per te fino alle %s', 'lu3g-booking' ),
			'payExpired'    => __( 'Il tempo per il pagamento è scaduto e le date sono state rilasciate. Puoi riprovare.', 'lu3g-booking' ),
			'payLoadError'  => __( 'Il modulo di pagamento non si è caricato. Controlla la connessione e riprova.', 'lu3g-booking' ),
			'payCancelled'  => __( 'Pagamento annullato: le date e i dati sono ancora qui.', 'lu3g-booking' ),
			'netError'      => __( 'Non siamo riusciti a contattare il server. Controlla la connessione e riprova.', 'lu3g-booking' ),
			'genericError'  => __( 'Qualcosa non ha funzionato. Riprova tra poco.', 'lu3g-booking' ),
			'tooMany'       => __( 'Troppe richieste in poco tempo. Riprova tra qualche minuto.', 'lu3g-booking' ),
			'sessionExpired'=> __( 'La pagina è aperta da troppo tempo: ricaricala e riprova.', 'lu3g-booking' ),
			'previewNote'   => __( 'Anteprima: il pagamento non è attivo.', 'lu3g-booking' ),
			'today'         => __( 'oggi', 'lu3g-booking' ),
		);
	}
}
