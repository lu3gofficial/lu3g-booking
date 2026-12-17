# LU3G Booking

Plugin WordPress per prenotare e pagare online case vacanza e piccole strutture, senza e-commerce.
Nato per il sito I Pomi, ora con nome e impostazioni generiche (riusabile su altri siti).
Architettura: `architettura-prenotazioni.md` nei file del progetto I Pomi.

**Versione:** 0.10.16 (17/12/2026). Consenso privacy del modulo con il titolare del trattamento (art. 13 GDPR), da Impostazioni. 0.10.15: Avviso quando Beds24 non applica le notti minime perché il minimo della camera è più alto. 0.10.14: Prenotazioni pagate misurate tramite LU3G Conversion Tracker (purchase con email e telefono cifrati, solo con consenso). 0.10.13: Animazione di caricamento nella ricerca. 0.10.12: Ricerca dal vivo nelle Prenotazioni. 0.10.11: Limite di richieste Beds24 gestito (messaggio chiaro, niente chiamate sprecate); tolto il doppio invio. 0.10.10: Nel Calendario niente pulsante in testata (c'è già il riquadro). 0.10.9: Pulsante "Aggiorna Airbnb e Booking" in testata in ogni vista; ogni aggiornamento manda il calendario due volte. 0.10.8: Date liberate subito anche su Airbnb dopo "Sblocca" o un annullamento; cestino e selezione multipla nelle Prenotazioni. 0.10.7: "Aggiorna ora" in cima al Calendario per tutti gli alloggi e aggiornamento automatico di Airbnb e Booking.com (ogni 6 ore, modificabile). 0.10.6: Calendario: controllo "Sincronizzazione con Airbnb" sui prossimi 12 mesi e pulsante per rimandare prezzi e soggiorno a Beds24. 0.10.5: Eventi per Google Tag Manager (begin_checkout e purchase nel dataLayer, anche per le prove). 0.10.4: Prenotazione di prova dal modulo del sito per gli amministratori: niente date bloccate, niente pagamento, email con [PROVA]. 0.10.3: Corrette le frecce del mese nei calendari delle date, che chiudevano il calendario. 0.10.2: Calendari delle date nello stile della dashboard, con le notti occupate segnate, al posto di quello del browser. 0.10.1: Calendario: prezzo minimo 10 € (limite di Airbnb) e avviso se nel periodo c'è un prezzo più basso; alloggi non più doppi (italiano e inglese) nelle tendine. 0.10.0: Prenotazioni inserite a mano (contanti, bonifico, assegno, POS) con date chiuse in Beds24 e sui portali, e incassi registrati dalla scheda. 0.9.2: Corretti i colori dei pulsanti al passaggio del mouse nella dashboard del sito. 0.9.1: Calendario più compatto con mese e anno a tendina; nella dashboard del sito niente stato della configurazione. 0.9.0: Dashboard prenotazioni nel sito (/gestione/) per amministratori ed editori, comoda da telefono, con il pulsante nel menu del sito. 0.8.4: Le date di un pagamento interrotto si liberano subito quando l'ospite torna sulla pagina. 0.8.3: Email automatica a ospite e gestore quando si rimborsa dal pannello. 0.8.2: Email impaginate per ospite e gestore, "Reinvia conferma all'ospite", annulla e rimborsa dal pannello. 0.8.1: Le email del plugin arrivano con il nome del sito come mittente invece di "WordPress". 0.8.0: Prezzi e notti minime/massime modificabili dal Calendario del pannello (scritti in Beds24). 0.7.0: Modulo a passi rinnovato: due mesi affiancati su schermi larghi, font dei titoli dalle impostazioni, versione da telefono più compatta; pannello di amministrazione comodo anche da telefono. 0.6.0: Scheda Calendario: vedere prenotazioni e blocchi di Beds24, bloccare e sbloccare le date dal pannello. 0.5.7: Conferma dell'annullamento in una finestra del pannello. 0.5.6: Corretta la lettura delle notti minime da Beds24; pulsante "Annulla prenotazione" nel pannello. 0.5.5: Notti minime lette da Beds24 e mostrate nel modulo; colori del modulo presi dal colore principale. 0.5.4: voce di menu principale "Prenotazioni" con l'icona del calendario, subito sotto Dimore. 0.5.3: avvisi di WordPress sopra le schede del pannello. 0.5.2: corretto il calendario che non leggeva la disponibilità. 0.5.1: corrette le pagine Prenotazioni, Impostazioni e Registro sotto il menu LU3G. 0.5.0: Nuova procedura guidata in 4 passi (Date, Ospiti, Dati, Pagamento), scelta in Impostazioni → Aspetto → Layout del modulo o con `[lu3g_booking layout="classic"]`. 0.4.0: Pubblicato su GitHub e gestito da LU3G Hub; pannello sotto il menu LU3G. 0.3.1: Alloggi "non disponibili" (campo `pm_non_disponibile`, configurabile): avviso al posto del modulo e prenotazione rifiutata anche dal server. Senza chiavi di pagamento i visitatori vedono "Prenotazione online in arrivo", gli amministratori un'anteprima del calendario. Traduzione inglese del modulo (en_US, en_GB). 0.3.0: Pagamento Stripe dentro il sito (Embedded Checkout: carta, Apple Pay, Google Pay). 0.2.0: nuova interfaccia per l'ospite e nuovo pannello in wp-admin.
Guida passo passo ai collegamenti: `accessi-stripe-beds24.md` nei file del progetto I Pomi.
**Non ancora provato con Beds24, Stripe e PayPal veri.** Sostituisce "Pomi Prenotazioni" 0.1.0 (mai installato).

## Come funziona

1. L'ospite sceglie dimora, date e ospiti: il prezzo lo calcola il server.
2. "Prenota e paga": il sito blocca le notti nel database (vincolo di unicità), ricontrolla in tempo reale il channel manager, crea il blocco anche lì (chiude Booking.com e Airbnb) e apre il pagamento: con Stripe dentro il modulo del sito (Embedded Checkout), con PayPal sul sito di PayPal. Se l'ospite torna indietro ("Modifica la prenotazione") le date si liberano subito (endpoint `/annulla`). Senza chiave pubblicabile Stripe si usa la pagina di Stripe come nella 0.1.
3. Il webhook di pagamento riuscito conferma la prenotazione nel sito e nel channel manager e manda le email.
4. Pagamento fallito, annullato o scaduto (30 minuti): le date si rilasciano ovunque.
5. Pagamento arrivato dopo la scadenza: se le date sono libere si conferma, altrimenti rimborso automatico (Stripe). Con PayPal il sito non cattura proprio il pagamento se le date sono state prese.

## Installazione

1. Carica `lu3g-booking.zip` da Plugin → Aggiungi nuovo → Carica plugin (login fatto da una persona) e attivalo.
2. In **Prenotazioni → Impostazioni → Generale** scegli il tipo di contenuto degli alloggi (su I Pomi: `dimore`) e i nomi dei campi personalizzati. Predefiniti, già pensati per I Pomi (JetEngine):
   - `pm_beds24_room_id` (testo): ID della camera in Beds24 (scheda Channel manager)
   - `pm_ospiti_max` (numero): ospiti massimi
   - `pm_prezzo_notte` (numero): solo per le prove con il channel "Locale" (scheda Pagamenti)
3. Crea una pagina "Esito prenotazione" con lo shortcode `[lu3g_booking_result]` e sceglila in Impostazioni → Generale.
4. Inserisci `[lu3g_booking]` (widget Shortcode di Elementor) nel template dell'alloggio; altrove `[lu3g_booking]` mostra la scelta tra gli alloggi, oppure `[lu3g_booking id="123"]` per uno solo.
5. In **LU3G Booking → Panoramica** il riquadro "Stato della configurazione" dice cosa manca (chiavi, ID camere, pagina di esito, cron).
6. **Escludi dalla cache** le pagine con il modulo e la pagina di esito (il modulo contiene un codice di sicurezza che scade).

## Chiavi in wp-config.php

Le inserisce una persona con accesso al server. **Mai in chat, mai nei file del progetto, mai nelle impostazioni.**

```php
// Beds24
define( 'LU3G_BOOKING_BEDS24_REFRESH_TOKEN', '…' );   // da invite code → /authentication/setup
define( 'LU3G_BOOKING_BEDS24_WEBHOOK_KEY', '…' );     // stringa casuale lunga, scelta da voi

// Stripe (prima pk_test_/sk_test_…, poi pk_live_/sk_live_…; devono essere della stessa modalità)
define( 'LU3G_BOOKING_STRIPE_PUBLISHABLE', 'pk_…' ); // pagamento dentro il sito
define( 'LU3G_BOOKING_STRIPE_SECRET', '…' );
define( 'LU3G_BOOKING_STRIPE_WEBHOOK_SECRET', 'whsec_…' );

// PayPal
define( 'LU3G_BOOKING_PAYPAL_ENV', 'sandbox' );       // poi 'live'
define( 'LU3G_BOOKING_PAYPAL_CLIENT_ID', '…' );
define( 'LU3G_BOOKING_PAYPAL_SECRET', '…' );
define( 'LU3G_BOOKING_PAYPAL_WEBHOOK_ID', '…' );

// Cron vero (vedi sotto)
define( 'DISABLE_WP_CRON', true );
```

## Webhook da configurare

| Servizio | Indirizzo | Eventi |
|---|---|---|
| Stripe | `https://SITO/wp-json/lu3g-booking/v1/webhook/stripe` | checkout.session.completed, checkout.session.async_payment_succeeded, checkout.session.async_payment_failed, checkout.session.expired |
| PayPal | `https://SITO/wp-json/lu3g-booking/v1/webhook/paypal` | PAYMENT.CAPTURE.COMPLETED, PAYMENT.CAPTURE.DENIED |
| Beds24 | `https://SITO/wp-json/lu3g-booking/v1/webhook/beds24?chiave=LU3G_BOOKING_BEDS24_WEBHOOK_KEY` | Booking webhook (Impostazioni → Proprietà → Accesso) |

Per Apple Pay il dominio del sito va registrato in Stripe → Impostazioni → Pagamenti → Domini dei metodi di pagamento.

Il webhook Beds24 serve solo da segnale: il sito rilegge sempre la disponibilità dall'API.

## Cron del server

Il controllo a tempo (rilascio dei blocchi scaduti, nuovi tentativi di conferma) gira ogni minuto. WP-Cron parte solo con le visite, quindi serve un cron vero:

```
* * * * * curl -s https://SITO/wp-cron.php?doing_wp_cron >/dev/null 2>&1
```

## Da verificare con l'account Beds24 di prova (prima dei pagamenti reali)

1. Valori di `status` per blocco, conferma e cancellazione (Impostazioni → Channel manager; predefiniti `request`, `confirmed`, `cancelled`).
2. Che una prenotazione con lo stato di blocco **chiuda davvero le date su Booking.com e Airbnb**, e in quanto tempo.
3. Formato delle risposte di `/inventory/rooms/availability`, `/inventory/rooms/offers`, `POST /bookings` (il codice registra nel Registro le risposte inattese).
4. Che i prezzi siano impostati in Beds24: senza prezzo gli endpoint di disponibilità non restituiscono dati.
5. Crediti API: 100 ogni 5 minuti. Il plugin tiene la disponibilità in cache 10 minuti e avvisa nel Registro se i crediti scendono.

## Collaudo (modalità test)

1. Channel "Locale", Stripe e PayPal in test: prenotazione completa, annullata, lasciata scadere.
2. Channel "Beds24" in prova: stessi tre casi, controllando il calendario Beds24 e le OTA.
3. Prenotazione su Airbnb/Booking durante un pagamento in corso sul sito: deve risultare impossibile.
4. Due prenotazioni simultanee dal sito sulle stesse date: ne passa una sola.
5. Solo dopo: chiavi live.

## Interfaccia (0.2.0)

**Ospite:** calendario a due mesi (uno su telefono) con le notti occupate barrate, scelta arrivo/partenza con anteprima dell'intervallo, giorni "solo partenza", soggiorno minimo, navigazione da tastiera; ospiti con pulsanti − e +; riepilogo laterale fisso con prezzo calcolato dal server e pulsante "Prenota e paga 420,00 €"; pagina di esito con stato e riepilogo.
Testi traducibili (dominio `lu3g-booking`, compatibile con WPML String Translation); date nella lingua della pagina.

**Aspetto:** colori e arrotondamento in Impostazioni → Aspetto. Font e dimensioni ereditano dal tema. Ritocchi da tema o WPCode:

```css
.lu3g-bk {
  --lu3g-bk-accent: #777d62;      /* pulsante e date scelte */
  --lu3g-bk-text: #2b2b27;
  --lu3g-bk-bg: #ffffff;           /* calendario e campi */
  --lu3g-bk-radius: 0px;
  --lu3g-bk-font: inherit;
  --lu3g-bk-heading-font: inherit; /* titoli dei passaggi e del riepilogo */
}
```

**wp-admin → LU3G Booking:** Panoramica (numeri del mese, prossimi arrivi, stato della configurazione, indirizzi dei webhook da copiare), Prenotazioni (filtri per stato, alloggio, periodo e ricerca; dettaglio con ospite, pagamento con link a Stripe, cronologia), Calendario (due mesi per alloggio con prenotazioni, blocchi e notti chiuse da Beds24; blocca e sblocca le date, che si chiudono anche sui portali), Impostazioni a schede, Registro filtrabile. Rimborsi restano su Stripe/PayPal; le prenotazioni dei portali si annullano in Beds24.

## Test della 0.3.0 (27/11/2026)

Parametri della sessione Stripe in modalità incorporata e ospitata (richiesta simulata, versione API fissata 2024-06-20); chiave pubblicabile non coerente con la segreta → pagina di Stripe. Nel browser, con Stripe.js simulato: apertura del pagamento nel modulo, timer del blocco, "Modifica la prenotazione" con chiamata a `/annulla` e ritorno al calendario, a 1280 e 390 px. **Non provato con Stripe vero** (serve la chiave di test).

## Test della 0.2.0 (27/11/2026)

Sintassi PHP e JS di tutti i file. Interfacce renderizzate con stub di WordPress e API simulate, provate in Chromium a 1280 e 390 px: scelta date, giorni occupati, solo partenza, tastiera, ospiti, preventivo, errori di validazione, pagina di esito, tutte le pagine del pannello. Salvataggio delle impostazioni per scheda.
**Non provato su un WordPress vero** (nel container non si scarica WordPress): va fatto sul sito di prova dopo l'installazione.

## Test della 0.1.0 (4/11/2026)

Su un WordPress locale (6.8, MariaDB 10.11) con channel "Locale" e risposte Stripe simulate:
- preventivo con tassa online e acconto 30%; validazione di date, ospiti, date passate;
- blocco, rifiuto di date sovrapposte senza righe orfane, un solo blocco attivo per email, soggiorni adiacenti ammessi;
- webhook Stripe: conferma, evento duplicato ignorato, firma non valida rifiutata, sessione scaduta;
- scadenza dal controllo a tempo con chiusura della sessione Stripe;
- pagamento tardivo con date libere (confermato) e con date occupate (rimborso);
- 10 richieste in parallelo sulle stesse date: 1 blocco, 9 rifiuti;
- endpoint REST e shortcode.

**Non provati:** Beds24 reale, Stripe e PayPal reali (anche in test), invio email, WordPress 7.1 del sito, browser.

## Note

- Rimborsi per cancellazione: manuali dal pannello Stripe o PayPal (decisione del 4/11/2026).
- Pagamento totale o acconto, tassa di soggiorno: si scelgono nelle impostazioni (decide il cliente).
- Testi delle email: di esempio, da far approvare al cliente.
- PayPal è spento di default (da confermare col cliente).

## Pubblicare una nuova versione
Il plugin si aggiorna dalle release di GitHub (`lu3gofficial/lu3g-booking`), come gli altri plugin LU3G: compare in LU3G Hub e gli aggiornamenti arrivano anche in Bacheca.
1. Aumenta la versione in `lu3g-booking.php` (`Version:` e `LU3G_BOOKING_VERSION`) e `Stable tag` in `readme.txt`.
2. Aggiungi la sezione in `CHANGELOG.md` (diventa la nota della release).
3. Commit, poi `git tag vX.Y.Z && git push && git push --tags`, oppure su GitHub Actions → Release → Run workflow: l'automazione crea lo zip e la release.

`includes/class-updater.php` è generato da lu3g-updater (file `.lu3g-updater`): non modificarlo a mano.
