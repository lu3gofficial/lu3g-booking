# Changelog

## 0.10.16
- **Consenso privacy completo**: in Impostazioni → Generale c'è il campo "Titolare del trattamento" (nome e C.F. o ragione sociale e P.IVA). Se compilato, la casella del modulo diventa "Dichiaro di aver preso visione dell'informativa sulla privacy fornitami dal titolare del trattamento dei dati (…) ai sensi dell'art. 13 del Reg. UE 2016/679 e autorizzo il trattamento dei miei dati personali." con il link all'informativa, in italiano e in inglese. Vuoto: resta "Ho letto e accetto la Privacy Policy".

## 0.10.15
- **Calendario → Prezzi e soggiorno**: dopo aver salvato le notti minime il plugin rilegge Beds24. Se Beds24 tiene un minimo più alto (il "Minimum Stay" della camera fa da soglia: un minimo per periodo più basso viene salvato ma non vale), compare un errore che spiega dove abbassarlo, e lo stesso finisce nel Registro. Prima il salvataggio sembrava riuscito.

## 0.10.14
- **Misurazione delle prenotazioni con LU3G Conversion Tracker (1.5.0 o successivo)**: sulla pagina di esito, a prenotazione pagata, confermata o di prova, l'evento `purchase` passa dal tracker. Arriva con lo schema `lu3g` (`source` = `lu3g_booking`, `transaction_id`, valore = totale del soggiorno, valuta) e con la conversione Google Ads `booking`. Email e telefono dell'ospite sono cifrati (SHA-256) dal tracker solo con il consenso `ad_user_data`: mai in chiaro nel dataLayer. L'oggetto `ecommerce` di GA4 resta nello stesso evento, quindi le configurazioni GTM che lo usano già continuano a funzionare.
- Prove e pagamenti fatti con le chiavi di test di Stripe arrivano con `test_mode: true`, esclusi dagli attivatori di produzione.
- Senza il tracker resta l'evento di prima (0.10.5), senza dati personali.
- `/stato` restituisce email e telefono solo a chi ha il token della prenotazione e solo a prenotazione conclusa, e non va in cache.

## 0.10.13
- Ricerca dal vivo: mentre carica compare una rotellina nella casella di ricerca e una barra animata sopra l'elenco, che si attenua finché arrivano i risultati.

## 0.10.12
- **Ricerca dal vivo** nelle Prenotazioni: l'elenco si aggiorna mentre scrivi (nome, email, telefono o numero), senza premere Invio. Anche le tendine Alloggio e Date filtrano subito. I conteggi degli stati e l'indirizzo della pagina si aggiornano insieme.

## 0.10.11
- Tolto il doppio invio della 0.10.9: rimandare a Beds24 valori identici non cambia niente (il registro attività di Beds24 non li registra nemmeno) e consumava crediti API.
- **Limite di richieste Beds24** (100 crediti ogni 5 minuti): se viene raggiunto (HTTP 429) il pannello dice chiaramente quanti minuti aspettare e il plugin smette di chiamare Beds24 fino ad allora, invece di sprecare altre richieste.
- Corretto il nome dell'intestazione dei crediti rimasti: l'avviso "crediti quasi esauriti" nel Registro non partiva mai.

## 0.10.10
- Nel Calendario il pulsante "Aggiorna Airbnb e Booking" in testata non compare: c'è già il riquadro con "Aggiorna ora tutti gli alloggi". Resta nelle altre viste.

## 0.10.9
- Pulsante **"Aggiorna Airbnb e Booking"** in testata, in tutte le viste (Panoramica, Prenotazioni, Calendario, Registro): fa lo stesso di "Aggiorna ora tutti gli alloggi" e porta al Calendario con il risultato. Mentre lavora mostra "Aggiorno…".
- Ogni aggiornamento (pulsanti, automatico, dopo Sblocca o Annulla) manda il calendario a Beds24 due volte, a 3 secondi di distanza, come premere il pulsante due volte: in prova funzionava meglio così.

## 0.10.8
- **Date liberate anche su Airbnb e Booking.com**: dopo "Sblocca" nel Calendario e dopo "Annulla prenotazione" il plugin rimanda subito a Beds24 il calendario dell'alloggio, così Beds24 riapre le date sui portali (prima Beds24 liberava le date solo per sé). Se il rinvio non riesce lo dice e lo scrive nel Registro.
- "Sblocca" ora mette il blocco come cancellato in Beds24 invece di eliminarlo (l'eliminazione resta come ripiego): Beds24 lo tratta come una cancellazione e la comunica ai portali.
- Il modulo del sito chiede sempre le date occupate aggiornate: niente più date liberate che restano barrate per colpa di una cache.
- **Cestino** nelle Prenotazioni: caselle di selezione, "Seleziona tutte" e "Sposta nel cestino". Il cestino nasconde e basta, non cancella niente, e da lì si ripristina. Le prenotazioni attive non si possono selezionare: prima si annullano dalla loro scheda.
- Aggiornamento del database: nuova colonna `trashed_at`, applicata da sola.

## 0.10.7
- Il riquadro **"Airbnb e Booking.com"** è in cima al Calendario, sempre visibile, con il pulsante **"Aggiorna ora tutti gli alloggi"**: rimanda a Beds24 prezzi e soggiorno dei prossimi 12 mesi di ogni alloggio e Beds24 li rinvia subito ad Airbnb e Booking.com insieme alla disponibilità.
- **Aggiornamento automatico**: dallo stesso riquadro si sceglie ogni quanto farlo da solo (spento, ogni ora, 3, 6, 12 o 24 ore; di partenza ogni 6 ore). Ogni aggiornamento, manuale o automatico, finisce nel Registro, e il riquadro mostra l'ultimo con data e ora.
- Un alloggio con un prezzo sotto i 10 € non viene rimandato (Airbnb rifiuterebbe tutto) e il riquadro lo segnala in rosso; gli altri alloggi si aggiornano lo stesso.
- Tolto l'avviso rosso separato sui prezzi sotto i 10 €: ora è nel riquadro e copre 12 mesi invece dei due mostrati.
- Costo: due chiamate API per alloggio a ogni aggiornamento, ben dentro il limite di Beds24 (100 ogni 5 minuti).

## 0.10.6
- Calendario: nuovo riquadro **"Sincronizzazione con Airbnb"**. Legge da Beds24 i prossimi 12 mesi e segnala quello che fa rifiutare gli aggiornamenti ad Airbnb: prezzi sotto i 10 €, notti senza prezzo, notti massime diverse dal solito (es. un 5 rimasto da una prova in mezzo a 30). Verde se è tutto a posto, rosso (e aperto) se c'è un prezzo che Airbnb rifiuta.
- Pulsante **"Rimanda i prossimi 12 mesi"**: rilegge prezzi, notti minime e massime da Beds24 e li riscrive uguali, così Beds24 li rinvia ad Airbnb e Booking.com (come il pulsante "Update" della pagina Airbnb di Beds24). Resta disattivato finché c'è un prezzo sotto i 10 €. L'operazione finisce nel Registro.

## 0.10.5
- **Misurazione con Google Tag Manager**: il modulo manda eventi nel `dataLayer` nel formato e-commerce di GA4.
  - `begin_checkout` quando si invia il modulo (prima del pagamento), con alloggio, notti, totale, date e ospiti.
  - `purchase` sulla pagina di esito quando la prenotazione è confermata, una sola volta per prenotazione anche se la pagina si ricarica; `transaction_id` è il numero della prenotazione.
  - Variabili in più: `lu3g_prova`, `lu3g_arrivo`, `lu3g_partenza`, `lu3g_ospiti`.
- Le prenotazioni di prova mandano gli stessi eventi con `lu3g_prova: true` e `transaction_id` che inizia con `PROVA-`: servono a provare i tag, e in GTM si escludono dagli invii a GA4 e Google Ads con la condizione "lu3g_prova non è uguale a true".

## 0.10.4
- **Prenotazione di prova dal modulo del sito**, solo per chi gestisce le prenotazioni (amministratori ed editori collegati): in cima al modulo compare il riquadro "Prenotazione di prova", già spuntato. Il modulo fa gli stessi controlli di una prenotazione vera (date libere, notti minime, prezzo, dati dell'ospite), ma non blocca le date nel sito né in Beds24 e non apre il pagamento: il pulsante diventa "Invia prenotazione di prova" e porta alla pagina di esito.
- Partono le stesse email di una prenotazione vera, all'ospite e al gestore, con [PROVA] nell'oggetto.
- La prova resta nell'elenco Prenotazioni con lo stato "Prova" (filtro dedicato) e nel Registro; non conta negli incassi né negli arrivi della Panoramica.
- Togliendo la spunta il modulo torna quello vero, con il pagamento.

## 0.10.3
- Calendari delle date: le frecce per cambiare mese e il pulsante "Oggi" chiudevano il calendario invece di spostarsi. Ora cambiano mese e il calendario resta aperto.

## 0.10.2
- Nuova prenotazione e Calendario (Blocca date, Prezzi e soggiorno): al posto del calendario del browser, che non si può personalizzare, c'è un selettore di date nello stile del pannello. La data si legge per esteso (es. "Mer 16 dic 2026"), il periodo scelto è evidenziato, e su telefono il calendario sale dal basso con caselle grandi.
- Nella nuova prenotazione il calendario segna a righe le notti già occupate dell'alloggio: non si possono scegliere come arrivo, e la partenza non può superarle. Scelto l'arrivo, si apre subito il calendario della partenza.

## 0.10.1
- Calendario → Prezzi e soggiorno: il prezzo minimo è 10 € a notte. Airbnb non accetta prezzi più bassi e, se Beds24 gliene manda uno, rifiuta l'intero aggiornamento, compresi blocchi e prenotazioni: le date restano aperte su Airbnb (è successo con il prezzo di prova a 1 €).
- Se nei due mesi mostrati c'è un prezzo sotto i 10 €, il Calendario lo segnala in rosso con le date da correggere.
- Con WPML ogni alloggio compariva due volte (italiano e inglese) nella tendina della nuova prenotazione, nel Calendario, nel filtro delle Prenotazioni e nello stato della configurazione: ora c'è una voce sola per alloggio, e il filtro trova anche le prenotazioni fatte dalla pagina inglese.

## 0.10.0
- **Nuova prenotazione a mano** (pulsante "+ Nuova prenotazione" in Panoramica e Prenotazioni, nel sito e in wp-admin): per i clienti che prenotano per telefono, email o di persona. Si scelgono alloggio, date e ospiti, si scrivono i dati del cliente (email facoltativa), il totale (vuoto = prezzo del listino di Beds24), quanto è già stato incassato e il metodo: contanti, bonifico, assegno, carta in struttura (POS) o altro.
- Mentre si scelgono le date il modulo controlla in Beds24 se sono libere e mostra il prezzo del listino.
- Al salvataggio le date si chiudono nel sito e la prenotazione viene confermata in Beds24 (con metodo e importi nelle note), quindi le date si chiudono anche su Airbnb e Booking.com come per una prenotazione online. Se Beds24 non risponde, il sito riprova da solo ogni minuto.
- A scelta parte l'email di conferma al cliente, con il metodo di pagamento e l'eventuale saldo da versare.
- **Registra un incasso** nella scheda di ogni prenotazione con un saldo: l'importo si somma al pagato, finisce nella cronologia e aggiorna Beds24.
- Calendario: dopo aver scelto le notti, "Inserisci come prenotazione" apre il modulo con alloggio e date già compilati.
- Le prenotazioni a mano si annullano dalla scheda come le altre (le date si riaprono ovunque); l'eventuale restituzione dei soldi si fa a mano.

## 0.9.2
- Dashboard nel sito: al passaggio del mouse "Annulla prenotazione" diventa rosso con il testo bianco (prima il testo spariva su fondo chiaro), e "Sì, annulla" nella finestra di conferma resta rosso. Gli stili di base dei pulsanti della dashboard non coprono più quelli dei singoli pulsanti.

## 0.9.1
- Calendario: mese e anno a tendina accanto all'alloggio, per spostarsi subito lontano nel tempo (le frecce e "Oggi" restano).
- Calendario più compatto: "Blocca date" e "Prezzi e soggiorno" in un solo riquadro a schede che resta in vista mentre si scorre; l'elenco "In questi due mesi" va sotto il calendario. Le date scelte valgono per tutte e due le schede, e dopo un salvataggio dei prezzi si torna sulla scheda dei prezzi.
- Dashboard nel sito: la Panoramica mostra solo i dati delle prenotazioni, senza lo stato della configurazione (che resta nella Panoramica di wp-admin).

## 0.9.0
- **Dashboard prenotazioni nel sito** all'indirizzo `/gestione/`: Panoramica, Prenotazioni (con scheda, annulla e rimborsa, reinvio della conferma), Calendario (blocchi, prezzi e notti minime/massime) e Registro, in una pagina veloce senza tema, pensata per il telefono (sezioni in basso a portata di pollice) e comoda anche da computer.
- La vedono solo amministratori ed editori, con gli stessi poteri: chi non ha fatto l'accesso va alla pagina di login, chi ha fatto l'accesso senza permesso riceve "pagina non trovata". La pagina non entra nelle cache né nei motori di ricerca. Le Impostazioni restano in wp-admin, solo per gli amministratori.
- Gli editori possono usare anche le pagine Prenotazioni, Calendario e Registro in wp-admin.
- Pulsante nel menu del sito: per amministratori ed editori "Richiedi disponibilità" diventa "Dashboard prenotazioni" (anche nel menu da telefono). I visitatori vedono il menu di sempre. Si spegne o si cambia in Impostazioni → Generale → Dashboard prenotazioni nel sito.
- Voce "Dashboard prenotazioni" anche nella barra nera di WordPress, e "Apri nel sito" tra le schede del pannello.
- Il pulsante "Apri la prenotazione" nell'email al gestore apre la scheda nella dashboard.
- Registro e cronologia: i codici lunghi (cs_live_…, pi_…) vanno a capo invece di allargare la pagina su telefono (era la correzione 0.7.1 non ancora pubblicata).

## 0.8.4
- Pagamento interrotto: se l'ospite aggiorna la pagina, chiude la finestra di pagamento o torna al modulo senza aver pagato, le date che stava tenendo si liberano subito (sul sito e in Beds24) invece di restare bloccate fino alla scadenza di 30 minuti. Il calendario si aggiorna da solo.
- Prima di liberare le date il plugin chiede a Stripe se il pagamento è già stato fatto: se sì, o se Stripe non risponde, le date restano tenute e la prenotazione si conferma normalmente.
- Durante il pagamento le date restano tenute per chi sta pagando, così nessun altro (sul sito o su Airbnb) può prenotarle nello stesso momento.

## 0.8.3
- Quando si annulla con rimborso dal pannello partono due email automatiche: all'ospite ("Prenotazione annullata e rimborsata", con date, importo, metodo e tempi del rimborso) e al gestore ("Rimborso effettuato", con il riepilogo completo e il pulsante per aprire la prenotazione). Entrambe finiscono nella cronologia.
- Se il rimborso non riesce, il gestore riceve un avviso via email per farlo a mano.

## 0.8.2
- **Email impaginate**: conferma all'ospite e avviso al gestore con intestazione col nome del sito, riepilogo in tabella (soggiorno, ospite, pagamento) e versione di solo testo per i programmi di posta che non mostrano l'HTML.
  - Ospite: alloggio, arrivo e partenza con il giorno della settimana, notti, ospiti, totale, pagato, eventuale saldo e nota sulla tassa di soggiorno. Rispondendo, la risposta va all'email del gestore.
  - Gestore: dati dell'ospite, numero Beds24, messaggio dell'ospite e pulsante "Apri la prenotazione". Rispondendo, la risposta va all'ospite.
- **Reinvia conferma all'ospite** nella scheda delle prenotazioni pagate. Il reinvio finisce nella cronologia.
- **Annulla e rimborsa**: nella finestra di annullamento di una prenotazione pagata c'è la casella "Rimborsa anche … all'ospite" (Stripe o PayPal, importo intero). Senza la spunta resta come prima: date liberate e rimborso a mano. Se il rimborso non riesce, le date restano liberate e il pannello lo dice.

## 0.8.1
- Le email del plugin (conferma all'ospite, rimborso, avvisi al gestore) arrivano con il nome del sito come mittente, per esempio "I Pomi", invece di "WordPress". Se un plugin SMTP imposta già un nome, resta quello.

## 0.8.0
- **Prezzi e soggiorno** nella scheda Calendario: si scelgono le notti (dal calendario o dai campi) e si scrivono prezzo a notte, notti minime e/o notti massime. I campi vuoti restano come sono. Le modifiche vanno nel calendario di Beds24 e da lì ad Airbnb e Booking.com, come se si scrivessero in Beds24.
- Nel calendario ogni giorno mostra il prezzo a notte letto da Beds24; passando sopra un giorno si vedono anche notti minime e massime.
- Ogni modifica finisce nel Registro con l'utente che l'ha fatta. Il modulo del sito usa subito i nuovi minimi.
- Se in wp-config.php si sostituisce la chiave Beds24, il plugin usa subito la nuova (prima restava in uso il vecchio accesso fino a 24 ore).
- Serve una chiave Beds24 con il permesso "Inventory: Read and Write": con una chiave di sola lettura il pannello lo dice chiaramente e non cambia niente.

## 0.7.0
- Modulo a passi, calendario: su schermi larghi (computer, tablet in orizzontale) si vedono due mesi affiancati; su telefono resta un mese. Le frecce e la tastiera scorrono di un mese alla volta.
- Nuova impostazione **Aspetto → Font dei titoli**: il nome di un font già caricato dal sito (per esempio Cormorant Garamond). Lo usano titoli, nomi dei mesi, numero di ospiti e totale. Vuoto = stesso font del testo.
- Il pulsante "+" degli ospiti non è più rosa: prende il colore principale come il resto del modulo.
- "Arrotondamento angoli" vale anche per scheda, pulsanti, campi e date del modulo a passi.
- Telefono: avanzamento, titoli e passo Ospiti più compatti, meno spazio vuoto sotto il contenuto. Nel riepilogo notti ed email vanno su una seconda riga più leggera e "Modifica" resta allineato in alto.
- Corrette le sottili righe bianche tra i giorni dell'intervallo scelto.
- **Pannello da telefono**: tutte le schede (Panoramica, Prenotazioni, scheda della prenotazione, Calendario, Impostazioni, Registro) sono pensate per lo schermo piccolo.
  - Schede del pannello, filtri di stato e schede delle impostazioni su una riga che scorre di lato, con la voce scelta sempre in vista.
  - Elenco prenotazioni come schede toccabili: ospite e stato in alto, date e importo sotto, alloggio e numero in fondo. Filtri a tutta larghezza.
  - Panoramica con i numeri due per riga; etichette sopra i valori nei riquadri (soggiorno, ospite, pagamento, collegamenti).
  - Calendario: frecce e "Oggi" su una riga, giorni più alti da toccare; scelta l'ultima notte, la pagina scorre da sola al modulo "Blocca date".
  - Impostazioni: "Salva le modifiche" resta sempre in fondo allo schermo; campi numerici più larghi, interruttori più grandi.
  - Registro: data e prenotazione in alto, messaggio intero sotto. "Annulla prenotazione" e la finestra di conferma a tutta larghezza.

## 0.6.0
- Nuova scheda **Calendario** nel pannello: un unico punto di controllo delle date. Per ogni alloggio mostra due mesi con le prenotazioni (sito, Booking.com, Airbnb…), quelle in attesa di pagamento, i blocchi e le notti chiuse lette in tempo reale da Beds24.
- **Blocca date**: si clicca la prima e l'ultima notte (o si scelgono nei campi), si aggiunge un motivo facoltativo e le date si chiudono nel sito, in Beds24 e sui portali collegati, come con "Blocca" nel calendario di Beds24 (prenotazione Beds24 con stato "black"). Il plugin rifiuta i blocchi sopra notti già occupate.
- **Sblocca**: accanto a ogni blocco, anche quelli creati da Beds24. Le prenotazioni vere non si toccano da qui.
- Ogni blocco e sblocco finisce nel Registro con l'utente che l'ha fatto.

## 0.5.7
- La conferma di "Annulla prenotazione" è una finestra nello stile del pannello invece dell'avviso del browser: riepiloga ospite e date, ricorda l'importo da rimborsare a mano se la prenotazione è pagata, e si chiude con "Torna indietro", Esc o un clic fuori.

## 0.5.6
- Nuovo pulsante "Annulla prenotazione" nella scheda della prenotazione (pannello): libera le date nel sito, mette la prenotazione come cancellata in Beds24 (resta nello storico) e scrive tutto nella cronologia. Chiede conferma prima di procedere. Il rimborso resta manuale da Stripe o PayPal.
- Corretto: le notti minime della camera non arrivavano da Beds24 (l'indirizzo /properties/rooms non è ancora attivo, HTTP 501). Ora si leggono dalla struttura (/properties con tutte le camere).
- Se Beds24 non risponde, il plugin non riprova a ogni visita ma dopo 10 minuti, per non consumare crediti API. Nel frattempo vale "Soggiorno minimo" delle impostazioni.

## 0.5.5
- Notti minime nel modulo: con Beds24 il plugin legge il soggiorno minimo della camera e le eventuali variazioni per giorno di arrivo (calendario Beds24). Il modulo lo scrive sotto il titolo fin dal primo passo e non lascia scegliere partenze troppo vicine. Vale il valore più alto tra Beds24 e "Soggiorno minimo" nelle impostazioni; se Beds24 non risponde vale quello delle impostazioni. Il server rifiuta comunque i soggiorni troppo brevi, con il numero di notti nel messaggio.
- Niente più verde fisso nel modulo a passi: intervallo di date, pulsante spento e hover derivano dal colore principale delle impostazioni. Colore principale predefinito: inchiostro #292824.
- Pagina di esito: riquadro bianco con bordo sottile al posto del fondo grigio, centrato e largo fino a 560 px.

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
