<?php
/**
 * Email all'ospite e al gestore. Testi semplici, in italiano.
 * I testi definitivi vanno fatti approvare al cliente (sono di esempio).
 */

defined( 'ABSPATH' ) || exit;

class LU3G_Booking_Emails {

	public static function booking_confirmed( array $b ): void {
		$title = get_the_title( (int) $b['dimora_id'] );
		$lines = array(
			sprintf( 'Gentile %s,', $b['first_name'] ),
			'',
			sprintf( 'la tua prenotazione a %s è confermata.', $title ),
			'',
			sprintf( 'Arrivo: %s', self::date( $b['arrival'] ) ),
			sprintf( 'Partenza: %s', self::date( $b['departure'] ) ),
			sprintf( 'Ospiti: %d', $b['guests'] ),
			sprintf( 'Pagato: %s', LU3G_Booking_Pricing::format( (int) $b['amount_paid'] ) ),
		);
		$balance = (int) $b['amount_total'] - (int) $b['amount_paid'];
		if ( $balance > 0 ) {
			$lines[] = sprintf( 'Saldo da versare: %s', LU3G_Booking_Pricing::format( $balance ) );
		}
		$lines[] = '';
		$lines[] = 'Prima dell\'arrivo riceverai le indicazioni per il check-in.';
		$lines[] = '';
		$lines[] = 'A presto,';
		$lines[] = LU3G_Booking_Settings::brand();

		self::send( $b['email'], sprintf( 'Prenotazione confermata – %s', $title ), implode( "\n", $lines ) );

		self::to_manager( sprintf( 'Nuova prenotazione dal sito – %s', $title ), self::summary( $b ) );
	}

	public static function conflict_refunded( array $b ): void {
		$title = get_the_title( (int) $b['dimora_id'] );
		$body  = implode( "\n", array(
			sprintf( 'Gentile %s,', $b['first_name'] ),
			'',
			sprintf( 'il pagamento per %s dal %s al %s è arrivato quando le date non erano più disponibili.', $title, self::date( $b['arrival'] ), self::date( $b['departure'] ) ),
			'Ti abbiamo rimborsato l\'intero importo: lo vedrai sul tuo conto nei prossimi giorni.',
			'',
			'Scrivici se vuoi cercare altre date insieme a noi.',
			'',
			LU3G_Booking_Settings::brand(),
		) );
		self::send( $b['email'], 'Date non più disponibili – rimborso effettuato', $body );
	}

	public static function manager_alert( array $b, string $message ): void {
		self::to_manager( 'ATTENZIONE – Prenotazioni ' . LU3G_Booking_Settings::brand(), $message . "\n\n" . self::summary( $b ) );
	}

	private static function to_manager( string $subject, string $body ): void {
		$to = LU3G_Booking_Settings::get( 'manager_email' );
		if ( $to ) {
			self::send( $to, $subject, $body );
		}
	}

	private static function summary( array $b ): string {
		return implode( "\n", array(
			sprintf( 'Prenotazione #%d (stato: %s)', $b['id'], $b['status'] ),
			sprintf( 'Dimora: %s', get_the_title( (int) $b['dimora_id'] ) ),
			sprintf( 'Date: %s → %s, ospiti %d', $b['arrival'], $b['departure'], $b['guests'] ),
			sprintf( 'Ospite: %s %s, %s, %s', $b['first_name'], $b['last_name'], $b['email'], $b['phone'] ),
			sprintf( 'Totale: %s · pagato: %s', LU3G_Booking_Pricing::format( (int) $b['amount_total'] ), LU3G_Booking_Pricing::format( (int) $b['amount_paid'] ) ),
			sprintf( 'Pagamento: %s %s · Channel manager: %s', $b['provider'], $b['payment_ref'], $b['channel_ref'] ),
			$b['notes'] ? 'Messaggio: ' . $b['notes'] : '',
		) );
	}

	/**
	 * Invia con il nome del sito come mittente: senza, WordPress scrive "WordPress".
	 * Un nome già impostato da un plugin SMTP resta com'è.
	 */
	private static function send( string $to, string $subject, string $body ): void {
		$name = static function ( $current ) {
			return ( '' === (string) $current || 'WordPress' === $current ) ? LU3G_Booking_Settings::brand() : $current;
		};
		add_filter( 'wp_mail_from_name', $name, 20 );
		wp_mail( $to, $subject, $body );
		remove_filter( 'wp_mail_from_name', $name, 20 );
	}

	private static function date( string $ymd ): string {
		return wp_date( 'j F Y', strtotime( $ymd . ' 12:00:00' ) );
	}
}
