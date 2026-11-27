<?php
/**
 * Channel "locale": SOLO per prove senza account Beds24.
 *
 * Usa le prenotazioni del sito come unico calendario e il campo "prezzo a notte" (impostazioni) come prezzo.
 * NON sincronizza nulla con Booking.com e Airbnb: non va mai usato con pagamenti reali.
 */

defined( 'ABSPATH' ) || exit;

class LU3G_Booking_Channel_Locale implements LU3G_Booking_Channel {

	public function name(): string {
		return 'Locale (prova, nessuna sincronizzazione)';
	}

	public function unavailable_nights( int $dimora_id, string $from, string $to ) {
		// Le notti occupate dal sito vengono già aggiunte da LU3G_Booking_Bookings: qui non c'è altro.
		return array();
	}

	public function is_available( int $dimora_id, string $arrival, string $departure ) {
		return true; // il vincolo sulle notti nel database fa il resto
	}

	public function stay_price( int $dimora_id, string $arrival, string $departure, int $guests ) {
		$per_night = (float) str_replace( ',', '.', (string) get_post_meta( $dimora_id, LU3G_Booking_Settings::meta( 'price' ), true ) );
		if ( $per_night <= 0 ) {
			return new WP_Error( 'lu3g_price', 'Prezzo a notte non impostato per questa dimora.' );
		}
		$nights = LU3G_Booking_Pricing::nights( $arrival, $departure );
		return (int) round( $per_night * 100 ) * $nights;
	}

	public function create_hold( int $dimora_id, array $booking ) {
		return 'locale-' . $booking['id'];
	}

	public function confirm( string $channel_ref, array $booking ) {
		return true;
	}

	public function release( string $channel_ref ) {
		return true;
	}
}
