<?php
/**
 * Contratto del channel manager.
 *
 * Il calendario "vero" sta nel channel manager: il sito chiede lì disponibilità e prezzi,
 * crea lì il blocco temporaneo (hold) e lo conferma o lo cancella.
 * Tutti i metodi restituiscono WP_Error in caso di problemi: il chiamante annulla l'operazione.
 *
 * Date sempre nel formato Y-m-d; $departure è il giorno di partenza (notte non inclusa).
 */

defined( 'ABSPATH' ) || exit;

interface LU3G_Booking_Channel {

	/** Nome leggibile, per log e admin. */
	public function name(): string;

	/**
	 * Notti NON disponibili tra $from e $to (inclusi), come array di stringhe Y-m-d.
	 * @return string[]|WP_Error
	 */
	public function unavailable_nights( int $dimora_id, string $from, string $to );

	/**
	 * true se tutte le notti tra arrivo e partenza sono libere ADESSO (controllo in tempo reale).
	 * @return bool|WP_Error
	 */
	public function is_available( int $dimora_id, string $arrival, string $departure );

	/**
	 * Prezzo del soggiorno in centesimi (senza tassa di soggiorno).
	 * @return int|WP_Error
	 */
	public function stay_price( int $dimora_id, string $arrival, string $departure, int $guests );

	/**
	 * Crea il blocco temporaneo nel channel manager (chiude le date anche sulle OTA).
	 * @return string|WP_Error  riferimento del blocco nel channel manager
	 */
	public function create_hold( int $dimora_id, array $booking );

	/**
	 * Trasforma il blocco in prenotazione confermata.
	 * @return true|WP_Error
	 */
	public function confirm( string $channel_ref, array $booking );

	/**
	 * Cancella il blocco (pagamento fallito o scaduto): le date tornano libere ovunque.
	 * @return true|WP_Error
	 */
	public function release( string $channel_ref );
}
