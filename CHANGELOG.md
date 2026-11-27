# Changelog

## 0.5.4
- Il pannello ha una voce principale "Prenotazioni" con l'icona del calendario, subito sotto Dimore nel menu laterale (non più sottomenu). Gli indirizzi delle pagine restano gli stessi.

## 0.5.3
- Il pannello sta nel menu degli alloggi (Dimore → LU3G Booking) invece che nel menu LU3G. Gli indirizzi delle pagine restano gli stessi.
- Gli avvisi di WordPress e degli altri plugin compaiono sopra le schede, non più tra le schede e il contenuto.

## 0.5.2
- Corretto: il calendario chiedeva la disponibilità fino al 2101 e mostrava "Non riusciamo a leggere la disponibilità" (WordPress passa i numeri della configurazione come testo). Stesso problema evitato anche nel modulo classico.
- Corretto: con la disponibilità non leggibile la barra in basso restava su "Carico la disponibilità…".

## 0.5.1
- Corretto: con LU3G Hub le schede Prenotazioni, Impostazioni e Registro rispondevano "Non hai il permesso di accedere a questa pagina". Ora sono registrate come pagine nascoste e il menu LU3G resta aperto e evidenziato.

## 0.5.0
- Nuovo modulo come procedura guidata in 4 passi (Date · Ospiti · Dati · Pagamento): un mese alla volta, anteprima del periodo, pagamento Stripe dentro la scheda, PayPal con ritorno ai dati già compilati, animazioni discrete (disattivate con "riduci movimento"), uso completo da tastiera e da telefono.
- Impostazione "Layout del modulo" (Aspetto): procedura guidata o classico. Per un solo modulo: `[lu3g_booking layout="classic"]`.
- Impostazione "Pagina di contatto" (Generale) per il link "Scrivici" negli avvisi.
- Il prezzo a notte e il soggiorno minimo per giorno compaiono se /disponibilita li restituisce (arriveranno da Beds24 nella 0.6.0).
- Pagina di esito: spunta animata e pulsante "Torna alla prenotazione" dopo un pagamento annullato o scaduto.
- Corretto: il nonce di /prenota non combaciava con quello del modulo; le chiamate inviano ora anche X-WP-Nonce.
- /preventivo restituisce anche gli importi in centesimi e la valuta, /stato l'indirizzo della dimora.

## 0.4.0
- Prima versione pubblicata su GitHub: si installa e si aggiorna da LU3G Hub e dalla Bacheca, senza caricare lo zip.
- Il pannello sta sotto il menu LU3G (con LU3G Hub), con le schede Panoramica, Prenotazioni, Impostazioni e Registro. Senza Hub resta la voce "LU3G Booking".
- File di traduzione `languages/lu3g-booking.pot`.

## 0.3.1
- Alloggi "non disponibili" (campo configurabile, predefinito `pm_non_disponibile`, con WPML vale quello della lingua principale): avviso al posto del modulo e preventivi/prenotazioni rifiutati anche dal server.
- Senza chiavi di pagamento i visitatori vedono "Prenotazione online in arrivo", gli amministratori un'anteprima del calendario.
- Traduzione inglese del modulo (en_US, en_GB).

## 0.3.0
- Pagamento Stripe dentro il sito (Embedded Checkout: carta, Apple Pay, Google Pay).

## 0.2.0
- Nuova interfaccia per l'ospite e nuovo pannello in wp-admin.
