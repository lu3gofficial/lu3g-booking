<?php
/**
 * Email all'ospite e al gestore, in HTML semplice (tabelle e stili in linea, come vogliono i programmi di posta)
 * con una versione di solo testo per chi non mostra l'HTML.
 * Mittente: il nome del sito (o "Nome del marchio" nelle impostazioni) invece di "WordPress".
 */

defined( 'ABSPATH' ) || exit;

class LU3G_Booking_Emails {

	/* ---------- Ospite ---------- */

	/** Conferma all'ospite e avviso al gestore, quando arriva il pagamento. */
	public static function booking_confirmed( array $b ): void {
		self::guest_confirmation( $b );
		self::to_manager(
			sprintf( 'Nuova prenotazione dal sito – %s', self::unit( $b ) ),
			'Nuova prenotazione',
			sprintf( '%s ha prenotato e pagato dal sito.', self::guest_name( $b ) ),
			$b
		);
	}

	/** Prenotazione di prova (0.10.4): le stesse email di una vera, con [PROVA] nell'oggetto. */
	public static function test_booking( array $b ): void {
		self::$test = true;
		try {
			self::guest_confirmation( $b );
			self::to_manager(
				sprintf( 'Nuova prenotazione dal sito – %s', self::unit( $b ) ),
				'Prenotazione di prova',
				sprintf( 'Prova dal modulo del sito a nome di %s: nessuna data bloccata e nessun pagamento.', self::guest_name( $b ) ),
				$b
			);
		} finally {
			self::$test = false;
		}
	}

	/** Vero mentre si mandano le email di una prenotazione di prova. */
	private static $test = false;

	/** Conferma all'ospite (anche reinviata dal pannello). */
	public static function guest_confirmation( array $b ): bool {
		$unit    = self::unit( $b );
		$balance = (int) $b['amount_total'] - (int) $b['amount_paid'];

		$rows = array(
			'Alloggio' => $unit,
			'Arrivo'   => self::date( $b['arrival'] ),
			'Partenza' => self::date( $b['departure'] ),
			'Notti'    => (string) LU3G_Booking_Pricing::nights( $b['arrival'], $b['departure'] ),
			'Ospiti'   => (string) (int) $b['guests'],
		);
		$money = array( 'Totale' => LU3G_Booking_Pricing::format( (int) $b['amount_total'] ) );
		if ( (int) $b['amount_tax'] > 0 ) {
			$money = array(
				'Soggiorno'          => LU3G_Booking_Pricing::format( (int) $b['amount_stay'] ),
				'Tassa di soggiorno' => LU3G_Booking_Pricing::format( (int) $b['amount_tax'] ),
			) + $money;
		}
		$money['Pagato'] = LU3G_Booking_Pricing::format( (int) $b['amount_paid'] );
		if ( $balance > 0 ) {
			$money['Saldo da versare'] = LU3G_Booking_Pricing::format( $balance );
		}
		if ( LU3G_Booking_Bookings::is_manual( $b ) ) {
			$money['Metodo di pagamento'] = LU3G_Booking_Bookings::method_label( $b ); // prenotazione inserita a mano (0.10.0)
		}

		$tax_note = '';
		if ( 'onsite' === LU3G_Booking_Settings::get( 'tax_mode' ) && 0 === (int) $b['amount_tax'] && (float) LU3G_Booking_Settings::get( 'tax_per_night' ) > 0 ) {
			$tax_note = 'La tassa di soggiorno si paga in struttura.';
		}

		$blocks = array(
			array( 'p', sprintf( 'Gentile %s,', $b['first_name'] ) ),
			array( 'p', sprintf( 'la tua prenotazione a %s è confermata. Ecco il riepilogo.', $unit ) ),
			array( 'table', 'Il soggiorno', $rows ),
			array( 'table', 'Pagamento', $money ),
		);
		if ( $tax_note ) {
			$blocks[] = array( 'small', $tax_note );
		}
		$blocks[] = array( 'p', 'Prima dell\'arrivo riceverai le indicazioni per il check-in. Per qualsiasi domanda puoi rispondere a questa email.' );
		$blocks[] = array( 'p', 'A presto,' . "\n" . LU3G_Booking_Settings::brand() );

		$manager = (string) LU3G_Booking_Settings::get( 'manager_email' );
		return self::send(
			$b['email'],
			sprintf( 'Prenotazione confermata – %s', $unit ),
			self::layout( 'Prenotazione confermata', sprintf( 'Prenotazione n. %d', (int) $b['id'] ), $blocks ),
			$manager ? array( 'Reply-To: ' . LU3G_Booking_Settings::brand() . ' <' . $manager . '>' ) : array()
		);
	}

	public static function conflict_refunded( array $b ): void {
		$unit    = self::unit( $b );
		$manager = (string) LU3G_Booking_Settings::get( 'manager_email' );
		self::send(
			$b['email'],
			'Date non più disponibili – rimborso effettuato',
			self::layout( 'Date non più disponibili', $unit, array(
				array( 'p', sprintf( 'Gentile %s,', $b['first_name'] ) ),
				array( 'p', sprintf( 'il pagamento per %s dal %s al %s è arrivato quando le date non erano più disponibili.', $unit, self::date( $b['arrival'] ), self::date( $b['departure'] ) ) ),
				array( 'p', sprintf( 'Ti abbiamo rimborsato l\'intero importo (%s): lo vedrai sul tuo conto nei prossimi giorni.', LU3G_Booking_Pricing::format( (int) $b['amount_paid'] ) ) ),
				array( 'p', 'Rispondi a questa email se vuoi cercare altre date insieme a noi.' ),
				array( 'p', LU3G_Booking_Settings::brand() ),
			) ),
			$manager ? array( 'Reply-To: ' . LU3G_Booking_Settings::brand() . ' <' . $manager . '>' ) : array()
		);
	}

	/** Annullata dal pannello con rimborso: avviso all'ospite e al gestore. */
	public static function refunded_by_admin( array $b ): void {
		$unit    = self::unit( $b );
		$amount  = LU3G_Booking_Pricing::format( (int) $b['amount_paid'] );
		$method  = 'paypal' === $b['provider'] ? 'PayPal' : 'carta';
		$manager = (string) LU3G_Booking_Settings::get( 'manager_email' );
		self::send(
			$b['email'],
			sprintf( 'Prenotazione annullata e rimborsata – %s', $unit ),
			self::layout( 'Prenotazione annullata', sprintf( 'Prenotazione n. %d', (int) $b['id'] ), array(
				array( 'p', sprintf( 'Gentile %s,', $b['first_name'] ) ),
				array( 'p', sprintf( 'la tua prenotazione a %s è stata annullata e ti abbiamo rimborsato l\'intero importo pagato.', $unit ) ),
				array( 'table', 'Prenotazione annullata', array(
					'Alloggio' => $unit,
					'Arrivo'   => self::date( $b['arrival'] ),
					'Partenza' => self::date( $b['departure'] ),
				) ),
				array( 'table', 'Rimborso', array(
					'Importo rimborsato' => $amount,
					'Metodo'             => 'paypal' === $b['provider'] ? 'PayPal' : 'Carta (Stripe)',
				) ),
				array( 'small', 'paypal' === $b['provider']
					? 'Il rimborso compare sul tuo conto PayPal di solito entro pochi giorni.'
					: sprintf( 'Il rimborso torna sulla %s usata per il pagamento, di solito entro 5–10 giorni lavorativi, a seconda della banca.', $method ) ),
				array( 'p', 'Per qualsiasi domanda puoi rispondere a questa email.' ),
				array( 'p', LU3G_Booking_Settings::brand() ),
			) ),
			$manager ? array( 'Reply-To: ' . LU3G_Booking_Settings::brand() . ' <' . $manager . '>' ) : array()
		);
		self::to_manager(
			sprintf( 'Rimborso effettuato – %s', $unit ),
			'Rimborso effettuato',
			sprintf( 'La prenotazione di %s è stata annullata dal pannello e %s sono stati rimborsati. Le date sono di nuovo libere. L\'ospite ha ricevuto un\'email di conferma del rimborso.', self::guest_name( $b ), $amount ),
			$b
		);
	}

	/* ---------- Gestore ---------- */

	public static function manager_alert( array $b, string $message ): void {
		self::to_manager( 'ATTENZIONE – Prenotazioni ' . LU3G_Booking_Settings::brand(), 'Attenzione', $message, $b, true );
	}

	private static function to_manager( string $subject, string $title, string $intro, array $b, bool $alert = false ): void {
		$to = LU3G_Booking_Settings::get( 'manager_email' );
		if ( ! $to ) {
			return;
		}
		$nights = LU3G_Booking_Pricing::nights( $b['arrival'], $b['departure'] );
		$stay   = array(
			'Alloggio' => self::unit( $b ),
			'Date'     => sprintf( '%s → %s (%d %s)', self::date( $b['arrival'] ), self::date( $b['departure'] ), $nights, 1 === $nights ? 'notte' : 'notti' ),
			'Ospiti'   => (string) (int) $b['guests'],
			'Stato'    => self::status_label( (string) $b['status'] ),
		);
		$guest = array(
			'Nome'     => self::guest_name( $b ),
			'Email'    => (string) $b['email'],
			'Telefono' => $b['phone'] ? (string) $b['phone'] : '—',
		);
		$pay = array(
			'Totale'  => LU3G_Booking_Pricing::format( (int) $b['amount_total'] ),
			'Pagato'  => LU3G_Booking_Pricing::format( (int) $b['amount_paid'] ),
			'Metodo'  => LU3G_Booking_Bookings::method_label( $b ),
			'Beds24'  => $b['channel_ref'] ? (string) $b['channel_ref'] : '—',
		);
		$balance = (int) $b['amount_total'] - (int) $b['amount_paid'];
		if ( $balance > 0 ) {
			$pay = array_slice( $pay, 0, 2, true ) + array( 'Saldo da incassare' => LU3G_Booking_Pricing::format( $balance ) ) + array_slice( $pay, 2, null, true );
		}

		$blocks = array( array( $alert ? 'alert' : 'p', $intro ) );
		$blocks[] = array( 'table', 'Soggiorno', $stay );
		$blocks[] = array( 'table', 'Ospite', $guest );
		$blocks[] = array( 'table', 'Pagamento', $pay );
		if ( ! empty( $b['notes'] ) ) {
			$blocks[] = array( 'quote', 'Messaggio dell\'ospite', (string) $b['notes'] );
		}
		$blocks[] = array( 'button', 'Apri la prenotazione', LU3G_Booking_Dashboard::url( 'prenotazioni', array( 'id' => (int) $b['id'] ) ) );

		self::send(
			$to,
			$subject,
			self::layout( $title, sprintf( 'Prenotazione n. %d', (int) $b['id'] ), $blocks ),
			array( 'Reply-To: ' . self::header_safe( self::guest_name( $b ) ) . ' <' . $b['email'] . '>' )
		);
	}

	/* ---------- Impaginazione ---------- */

	/**
	 * Blocchi: [ 'p', testo ] · [ 'small', testo ] · [ 'alert', testo ] · [ 'table', titolo, [ etichetta => valore ] ]
	 *          [ 'quote', titolo, testo ] · [ 'button', testo, url ]
	 * @return array{0:string,1:string} [ html, testo ]
	 */
	public static function layout( string $title, string $subtitle, array $blocks ): array {
		$accent = sanitize_hex_color( (string) LU3G_Booking_Settings::get( 'color_accent' ) ) ?: '#292824';
		$brand  = LU3G_Booking_Settings::brand();
		$font   = "-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,Helvetica,Arial,sans-serif";
		$e      = static fn( $s ) => esc_html( (string) $s );

		$body = '';
		$text = array( $title, $subtitle, '' );
		foreach ( $blocks as $blk ) {
			switch ( $blk[0] ) {
				case 'p':
					$body  .= '<p style="margin:0 0 16px;font-size:16px;line-height:1.55;color:#2b2b27;">' . nl2br( $e( $blk[1] ) ) . '</p>';
					$text[] = $blk[1];
					$text[] = '';
					break;
				case 'small':
					$body  .= '<p style="margin:0 0 16px;font-size:14px;line-height:1.5;color:#6b6b66;">' . $e( $blk[1] ) . '</p>';
					$text[] = $blk[1];
					$text[] = '';
					break;
				case 'alert':
					$body  .= '<p style="margin:0 0 20px;padding:12px 14px;border-left:4px solid #b32d2e;background:#fcf0f1;font-size:15px;line-height:1.5;color:#2b2b27;">' . $e( $blk[1] ) . '</p>';
					$text[] = '!! ' . $blk[1];
					$text[] = '';
					break;
				case 'table':
					$body  .= '<p style="margin:24px 0 8px;font-size:12px;letter-spacing:.08em;text-transform:uppercase;color:#6b6b66;">' . $e( $blk[1] ) . '</p>';
					$body  .= '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="border-collapse:collapse;margin:0 0 8px;">';
					$text[] = strtoupper( $blk[1] );
					foreach ( $blk[2] as $k => $v ) {
						$strong = in_array( $k, array( 'Totale', 'Saldo da versare', 'Saldo da incassare' ), true );
						$body  .= '<tr><td style="padding:9px 12px 9px 0;border-top:1px solid #e6e4df;font-size:15px;color:#6b6b66;vertical-align:top;width:42%;">' . $e( $k ) . '</td>'
							. '<td style="padding:9px 0;border-top:1px solid #e6e4df;font-size:15px;color:#2b2b27;text-align:right;vertical-align:top;' . ( $strong ? 'font-weight:600;' : '' ) . '">' . $e( $v ) . '</td></tr>';
						$text[] = $k . ': ' . $v;
					}
					$body  .= '</table>';
					$text[] = '';
					break;
				case 'quote':
					$body  .= '<p style="margin:24px 0 8px;font-size:12px;letter-spacing:.08em;text-transform:uppercase;color:#6b6b66;">' . $e( $blk[1] ) . '</p>';
					$body  .= '<p style="margin:0 0 16px;padding:12px 14px;background:#f6f5f2;font-size:15px;line-height:1.5;color:#2b2b27;">' . nl2br( $e( $blk[2] ) ) . '</p>';
					$text[] = strtoupper( $blk[1] ) . ': ' . $blk[2];
					$text[] = '';
					break;
				case 'button':
					$body  .= '<p style="margin:28px 0 8px;"><a href="' . esc_url( $blk[2] ) . '" style="display:inline-block;padding:12px 20px;background:' . $accent . ';color:#ffffff;text-decoration:none;font-size:15px;font-weight:600;">' . $e( $blk[1] ) . '</a></p>';
					$text[] = $blk[1] . ': ' . $blk[2];
					$text[] = '';
					break;
			}
		}

		$html = '<!doctype html><html lang="it"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>' . $e( $title ) . '</title></head>'
			. '<body style="margin:0;padding:0;background:#f3f2ef;">'
			. '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#f3f2ef;"><tr><td align="center" style="padding:24px 12px;">'
			. '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="max-width:560px;background:#ffffff;font-family:' . $font . ';">'
			. '<tr><td style="padding:22px 28px;background:' . $accent . ';color:#ffffff;font-size:18px;letter-spacing:.04em;">' . $e( $brand ) . '</td></tr>'
			. '<tr><td style="padding:28px 28px 8px;">'
			. '<h1 style="margin:0 0 4px;font-size:24px;line-height:1.25;font-weight:600;color:#2b2b27;">' . $e( $title ) . '</h1>'
			. '<p style="margin:0 0 24px;font-size:14px;color:#6b6b66;">' . $e( $subtitle ) . '</p>'
			. $body
			. '</td></tr>'
			. '<tr><td style="padding:16px 28px 24px;font-size:13px;color:#8a8984;border-top:1px solid #eeece8;">' . $e( $brand ) . ' · <a href="' . esc_url( home_url( '/' ) ) . '" style="color:#8a8984;">' . $e( wp_parse_url( home_url(), PHP_URL_HOST ) ) . '</a></td></tr>'
			. '</table></td></tr></table></body></html>';

		$text[] = '--';
		$text[] = $brand . ' · ' . home_url( '/' );
		return array( $html, implode( "\n", $text ) );
	}

	/**
	 * Invia in HTML con versione di testo, col nome del sito come mittente.
	 * Un nome già impostato da un plugin SMTP resta com'è.
	 */
	private static function send( string $to, string $subject, array $content, array $headers = array() ): bool {
		list( $html, $text ) = $content;
		if ( self::$test ) {
			$subject = '[PROVA] ' . $subject;
		}
		$name = static function ( $current ) {
			return ( '' === (string) $current || 'WordPress' === $current ) ? LU3G_Booking_Settings::brand() : $current;
		};
		$alt = static function ( $phpmailer ) use ( $text ) {
			$phpmailer->AltBody = $text;
		};
		$type = static fn() => 'text/html';
		add_filter( 'wp_mail_from_name', $name, 20 );
		add_filter( 'wp_mail_content_type', $type, 20 );
		add_action( 'phpmailer_init', $alt, 20 );
		$ok = wp_mail( $to, $subject, $html, $headers );
		remove_filter( 'wp_mail_from_name', $name, 20 );
		remove_filter( 'wp_mail_content_type', $type, 20 );
		remove_action( 'phpmailer_init', $alt, 20 );
		return (bool) $ok;
	}

	/* ---------- Piccole utilità ---------- */

	private static function unit( array $b ): string {
		return wp_specialchars_decode( get_the_title( (int) $b['dimora_id'] ), ENT_QUOTES );
	}

	private static function guest_name( array $b ): string {
		return trim( $b['first_name'] . ' ' . $b['last_name'] );
	}

	private static function header_safe( string $s ): string {
		return trim( str_replace( array( "\r", "\n", '<', '>', '"', ',' ), ' ', $s ) );
	}

	private static function status_label( string $status ): string {
		$map = array(
			'hold'       => 'In attesa di pagamento',
			'pagata'     => 'Pagata, conferma in Beds24 in corso',
			'confermata' => 'Confermata',
			'scaduta'    => 'Scaduta',
			'annullata'  => 'Annullata',
			'rimborsata' => 'Rimborsata',
			'prova'      => 'Prova (nessuna data bloccata)',
		);
		return $map[ $status ] ?? $status;
	}

	private static function date( string $ymd ): string {
		return wp_date( 'l j F Y', strtotime( $ymd . ' 12:00:00' ) );
	}
}
