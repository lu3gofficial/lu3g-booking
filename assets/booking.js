/**
 * LU3G Booking – modulo di prenotazione (calendario, ospiti, riepilogo) e pagina di esito.
 * Il prezzo lo calcola sempre il server: qui si mostra soltanto.
 */
( function () {
	'use strict';
	if ( window.lu3gBookingInit ) {
		return;
	}
	window.lu3gBookingInit = true;

	var cfg = window.LU3G_BOOKING || {};
	var T = cfg.i18n || {};
	var LOCALE = cfg.locale || document.documentElement.lang || 'it-IT';

	/* ---------- Misurazione (Google Tag Manager, 0.10.5) ---------- */

	/**
	 * Eventi nel dataLayer nel formato e-commerce di GA4: begin_checkout quando si invia il modulo,
	 * purchase sulla pagina di esito a prenotazione confermata (una volta sola per prenotazione).
	 * Le prenotazioni di prova mandano gli stessi eventi con lu3g_prova: true e l'ID che inizia con PROVA-.
	 * d = { id, dimora, nome, valore (euro), notti, ospiti, arrivo, partenza, prova }
	 */
	function ecommerceOf( d ) {
		var nights = Math.max( 1, parseInt( d.notti, 10 ) || 1 );
		var value = Math.round( ( Number( d.valore ) || 0 ) * 100 ) / 100;
		var ecommerce = {
			currency: d.valuta || 'EUR',
			value: value,
			items: [ {
				item_id: String( d.dimora || '' ),
				item_name: d.nome || '',
				item_category: 'Alloggio',
				price: Math.round( value / nights * 100 ) / 100,
				quantity: nights
			} ]
		};
		if ( d.id ) {
			ecommerce.transaction_id = ( d.prova ? 'PROVA-' : '' ) + d.id;
		}
		return ecommerce;
	}
	function extrasOf( d ) {
		return {
			lu3g_prova: !! d.prova,
			lu3g_arrivo: d.arrivo || '',
			lu3g_partenza: d.partenza || '',
			lu3g_ospiti: parseInt( d.ospiti, 10 ) || 0
		};
	}
	function track( name, d ) {
		var dl = ( window.dataLayer = window.dataLayer || [] );
		var msg = extrasOf( d );
		msg.event = name;
		msg.ecommerce = ecommerceOf( d );
		dl.push( { ecommerce: null } ); // GA4: svuota l'evento e-commerce precedente
		dl.push( msg );
	}
	window.lu3gTrack = track;

	/**
	 * Prenotazione conclusa (0.10.14). Con LU3G Conversion Tracker attivo l'evento passa da lui: schema lu3g, test_mode,
	 * conversione Ads ed email/telefono cifrati (SHA-256) solo con il consenso ad_user_data; "ecommerce" resta nello
	 * stesso evento per chi lo usa già. Senza il tracker: lo stesso evento di prima, senza dati personali.
	 * contatto = { email, telefono } da /stato: non va mai nel dataLayer in chiaro.
	 */
	function trackPurchase( d, contatto ) {
		var ec = ecommerceOf( d );
		var api = window.lu3gCT;
		if ( api && typeof api.track === 'function' ) {
			var extra = extrasOf( d );
			extra.ecommerce = ec;
			var c = contatto || {};
			api.track( {
				event: 'purchase',
				source: 'lu3g_booking',
				event_id: ec.transaction_id,
				transaction_id: ec.transaction_id,
				value: ec.value,
				currency: ec.currency,
				item_id: ec.items[ 0 ].item_id,
				item_name: ec.items[ 0 ].item_name,
				quantity: ec.items[ 0 ].quantity,
				test: !! ( d.prova || d.test ),
				email: c.email || '',
				phone: c.telefono || '',
				extra: extra
			} );
			return;
		}
		track( 'purchase', d );
	}

	/* ---------- Utilità ---------- */

	function api( path, opts ) {
		opts = opts || {};
		opts.credentials = 'same-origin';
		if ( cfg.restNonce ) {
			// con il nonce wp_rest la REST API riconosce l'utente collegato e il nonce del modulo combacia
			opts.headers = Object.assign( {}, opts.headers, { 'X-WP-Nonce': cfg.restNonce } );
		}
		return fetch( cfg.api + path, opts ).then( function ( r ) {
			return r.json().catch( function () {
				return {};
			} ).then( function ( data ) {
				if ( ! r.ok ) {
					throw new Error( ( data && data.errore ) || T.genericError );
				}
				return data;
			} );
		} );
	}

	/*
	 * Blocco temporaneo delle date durante il pagamento: il token resta nel browser
	 * finché il pagamento non si chiude. Se l'ospite aggiorna la pagina o ci torna senza
	 * aver pagato, il blocco si libera subito invece di restare fino alla scadenza.
	 */
	var HOLD_KEY = 'lu3g-bk-hold';
	var hold = window.lu3gHold = {
		save: function ( token ) {
			try {
				window.localStorage.setItem( HOLD_KEY, JSON.stringify( { token: token, t: Date.now() } ) );
			} catch ( e ) {}
		},
		get: function () {
			try {
				var d = JSON.parse( window.localStorage.getItem( HOLD_KEY ) || 'null' );
				return d && d.token && Date.now() - d.t < 3 * 36e5 ? d : null;
			} catch ( e ) {
				return null;
			}
		},
		clear: function ( token ) {
			try {
				var d = JSON.parse( window.localStorage.getItem( HOLD_KEY ) || 'null' );
				if ( ! token || ! d || d.token === token ) {
					window.localStorage.removeItem( HOLD_KEY );
				}
			} catch ( e ) {}
		}
	};
	function releaseOwnHold() {
		var d = hold.get();
		if ( ! d || ! cfg.nonce || document.querySelector( '.lu3g-bk-result[data-token]' ) ) {
			return;
		}
		api( '/annulla', {
			method: 'POST',
			headers: { 'Content-Type': 'application/json' },
			body: JSON.stringify( { token: d.token, nonce: cfg.nonce } )
		} ).then( function () {
			hold.clear( d.token );
			document.dispatchEvent( new CustomEvent( 'lu3g:hold-released' ) );
		} ).catch( function () {} ); // se non riesce, il blocco scade comunque da solo
	}

	function addDays( ymd, n ) {
		var d = new Date( ymd + 'T12:00:00Z' );
		d.setUTCDate( d.getUTCDate() + n );
		return d.toISOString().slice( 0, 10 );
	}

	function toDate( ymd ) {
		return new Date( ymd + 'T12:00:00Z' );
	}

	function fmt( ymd, opts ) {
		try {
			return toDate( ymd ).toLocaleDateString( LOCALE, Object.assign( { timeZone: 'UTC' }, opts ) );
		} catch ( e ) {
			return ymd;
		}
	}

	function nightsBetween( a, b ) {
		return Math.round( ( toDate( b ) - toDate( a ) ) / 864e5 );
	}

	function plural( n, one, many ) {
		return n + ' ' + ( n === 1 ? one : many );
	}

	function el( tag, cls, text ) {
		var e = document.createElement( tag );
		if ( cls ) {
			e.className = cls;
		}
		if ( text !== undefined ) {
			e.textContent = text;
		}
		return e;
	}

	/** Nomi dei giorni da lunedì a domenica, nella lingua della pagina. */
	var WEEKDAYS = ( function () {
		var out = [];
		for ( var i = 0; i < 7; i++ ) {
			out.push( fmt( addDays( '2024-01-01', i ), { weekday: 'short' } ) ); // 1/1/2024 è un lunedì
		}
		return out;
	}() );

	/* ---------- Modulo di prenotazione ---------- */

	/** Interruttore "Prenotazione di prova" (0.10.4): solo per chi gestisce le prenotazioni, acceso di partenza. */
	function testSwitch( onChange ) {
		var L = cfg.i18n || {};
		var box = el( 'label', 'lu3g-bk__test' );
		var cb = document.createElement( 'input' );
		cb.type = 'checkbox';
		cb.checked = true;
		cb.className = 'lu3g-bk__test-cb';
		var txt = el( 'span', 'lu3g-bk__test-txt' );
		txt.appendChild( el( 'strong', '', L.testLabel || 'Prenotazione di prova' ) );
		txt.appendChild( el( 'small', '', L.testHelp || '' ) );
		box.appendChild( cb );
		box.appendChild( txt );
		cb.addEventListener( 'change', function () {
			onChange( cb.checked );
		} );
		return { box: box, on: function () {
			return cb.checked;
		} };
	}

	function initForm( root ) {
		var form = root.querySelector( 'form' );
		var f = form.elements;
		var cal = root.querySelector( '.lu3g-bk__cal' );
		var hint = root.querySelector( '.lu3g-bk__hint' );
		var clearBtn = root.querySelector( '.lu3g-bk__clear' );
		var quoteBox = root.querySelector( '.lu3g-bk__quote' );
		var errBox = root.querySelector( '.lu3g-bk__error' );
		var submit = root.querySelector( '.lu3g-bk__submit' );
		var test = null;
		var payLabel = '';
		if ( cfg.prova && parseInt( cfg.prova, 10 ) ) {
			test = testSwitch( function ( on ) {
				root.classList.toggle( 'is-test', on );
				if ( on ) {
					payLabel = submit.textContent;
					submit.textContent = T.testBtn;
				} else if ( payLabel ) {
					submit.textContent = payLabel;
				}
			} );
			root.classList.add( 'is-test' );
			form.insertBefore( test.box, form.firstChild );
		}
		var sumTitle = root.querySelector( '.lu3g-bk__summary-title' );
		var sumStay = root.querySelector( '.lu3g-bk__summary-stay' );
		var guestsOut = root.querySelector( '.lu3g-bk__guests-value' );
		var guestsMax = root.querySelector( '.lu3g-bk__guests-max' );
		var dateArr = root.querySelector( '[data-role="arrival"] .lu3g-bk__date-value' );
		var dateDep = root.querySelector( '[data-role="departure"] .lu3g-bk__date-value' );

		var today = cfg.today;
		var lastDay = addDays( today, parseInt( cfg.maxDays, 10 ) || 395 );
		var minNights = parseInt( cfg.minNights, 10 ) || 1;
		var state = {
			arrival: '',
			departure: '',
			guests: 2,
			view: today.slice( 0, 8 ) + '01',
			busy: {}, // id alloggio -> Set di notti occupate
			loading: false,
			loadError: false,
			hover: '',
			focus: '',
			quoteSeq: 0
		};

		function unitInput() {
			if ( f.dimora && f.dimora.tagName === 'INPUT' && f.dimora.type === 'hidden' ) {
				return f.dimora;
			}
			return form.querySelector( 'input[name="dimora"]:checked' );
		}
		function unitId() {
			var u = unitInput();
			return u ? u.value : '';
		}
		function maxGuests() {
			var u = unitInput();
			return u ? parseInt( u.getAttribute( 'data-max' ), 10 ) || 10 : 10;
		}
		function busySet() {
			return state.busy[ unitId() ] || null;
		}
		function isBusy( ymd ) {
			var s = busySet();
			return !! ( s && s.has( ymd ) );
		}
		function inWindow( ymd ) {
			return ymd >= today && ymd <= lastDay;
		}
		function rangeFree( a, b ) {
			for ( var d = a; d < b; d = addDays( d, 1 ) ) {
				if ( isBusy( d ) ) {
					return false;
				}
			}
			return true;
		}
		function validCheckout( d ) {
			return !! state.arrival && d > state.arrival && nightsBetween( state.arrival, d ) >= minNights && d <= addDays( lastDay, 1 ) && rangeFree( state.arrival, d );
		}
		function picking() {
			return state.arrival && ! state.departure ? 'departure' : 'arrival';
		}
		function canClick( d ) {
			if ( ! unitId() || state.loading ) {
				return false;
			}
			if ( picking() === 'departure' && validCheckout( d ) ) {
				return true;
			}
			return inWindow( d ) && ! isBusy( d );
		}

		/* --- Disponibilità --- */

		function loadBusy() {
			var id = unitId();
			if ( ! id || state.busy[ id ] ) {
				return Promise.resolve();
			}
			state.loading = true;
			state.loadError = false;
			render();
			return api( '/disponibilita?dimora=' + encodeURIComponent( id ) + '&da=' + today + '&a=' + lastDay + '&t=' + Date.now() ).then( function ( d ) {
				state.busy[ id ] = new Set( d.non_disponibili || [] );
			} ).catch( function () {
				state.loadError = true;
			} ).then( function () {
				state.loading = false;
				render();
			} );
		}

		/* --- Calendario --- */

		function monthsShown() {
			return cal.clientWidth >= 620 ? 2 : 1;
		}

		function shiftMonth( ymd, n ) {
			var d = toDate( ymd );
			d.setUTCDate( 1 );
			d.setUTCMonth( d.getUTCMonth() + n );
			return d.toISOString().slice( 0, 10 );
		}

		function render() {
			var n = monthsShown();
			var minView = today.slice( 0, 8 ) + '01';
			var maxView = shiftMonth( lastDay, 1 - n );
			if ( state.view < minView ) {
				state.view = minView;
			}
			if ( state.view > maxView && maxView >= minView ) {
				state.view = maxView;
			}

			cal.innerHTML = '';
			cal.classList.toggle( 'is-loading', state.loading );
			cal.setAttribute( 'aria-busy', state.loading ? 'true' : 'false' );

			var nav = el( 'div', 'lu3g-bk__cal-nav' );
			var prev = el( 'button', 'lu3g-bk__cal-arrow', '‹' );
			var next = el( 'button', 'lu3g-bk__cal-arrow', '›' );
			prev.type = next.type = 'button';
			prev.setAttribute( 'aria-label', T.prev );
			next.setAttribute( 'aria-label', T.next );
			prev.disabled = state.view <= minView;
			next.disabled = state.view >= maxView;
			prev.addEventListener( 'click', function () {
				state.view = shiftMonth( state.view, -1 );
				render();
			} );
			next.addEventListener( 'click', function () {
				state.view = shiftMonth( state.view, 1 );
				render();
			} );
			nav.appendChild( prev );
			nav.appendChild( next );
			cal.appendChild( nav );

			var months = el( 'div', 'lu3g-bk__months' );
			for ( var m = 0; m < n; m++ ) {
				months.appendChild( renderMonth( shiftMonth( state.view, m ) ) );
			}
			cal.appendChild( months );
			ensureTabStop();

			if ( state.loadError ) {
				cal.appendChild( el( 'p', 'lu3g-bk__cal-error', T.loadError ) );
			}
			updateHint();
		}

		function renderMonth( first ) {
			var wrap = el( 'div', 'lu3g-bk__month' );
			var title = fmt( first, { month: 'long', year: 'numeric' } );
			wrap.appendChild( el( 'p', 'lu3g-bk__month-title', title.charAt( 0 ).toUpperCase() + title.slice( 1 ) ) );

			var grid = el( 'div', 'lu3g-bk__grid-days' );
			grid.setAttribute( 'role', 'grid' );
			grid.setAttribute( 'aria-label', title );
			WEEKDAYS.forEach( function ( w ) {
				var h = el( 'span', 'lu3g-bk__wd', w.replace( '.', '' ) );
				h.setAttribute( 'aria-hidden', 'true' );
				grid.appendChild( h );
			} );

			var offset = ( toDate( first ).getUTCDay() + 6 ) % 7; // lunedì = 0
			for ( var i = 0; i < offset; i++ ) {
				grid.appendChild( el( 'span', 'lu3g-bk__day is-empty' ) );
			}
			var month = first.slice( 0, 7 );
			for ( var d = first; d.slice( 0, 7 ) === month; d = addDays( d, 1 ) ) {
				grid.appendChild( renderDay( d ) );
			}
			wrap.appendChild( grid );
			return wrap;
		}

		function renderDay( d ) {
			var b = el( 'button', 'lu3g-bk__day' );
			b.type = 'button';
			b.setAttribute( 'data-date', d );
			b.appendChild( el( 'span', 'lu3g-bk__day-n', String( parseInt( d.slice( 8 ), 10 ) ) ) );

			var label = fmt( d, { weekday: 'long', day: 'numeric', month: 'long', year: 'numeric' } );
			var past = ! inWindow( d ) && ! ( picking() === 'departure' && validCheckout( d ) );
			var busy = inWindow( d ) && isBusy( d ) && d !== state.departure;
			var checkoutOnly = busy && picking() === 'departure' && validCheckout( d );

			if ( past ) {
				b.classList.add( 'is-past' );
			}
			if ( busy && ! checkoutOnly ) {
				b.classList.add( 'is-busy' );
				label += ', ' + T.busy;
			}
			if ( checkoutOnly ) {
				b.classList.add( 'is-checkout' );
				label += ', ' + T.checkoutOnly;
			}
			if ( d === today ) {
				b.classList.add( 'is-today' );
			}
			if ( d === state.arrival ) {
				b.classList.add( 'is-start' );
				label += ', ' + T.arrival;
			}
			if ( d === state.departure ) {
				b.classList.add( 'is-end' );
				label += ', ' + T.departure;
			}
			if ( state.arrival && state.departure && d > state.arrival && d < state.departure ) {
				b.classList.add( 'is-range' );
			}
			b.setAttribute( 'aria-label', label );
			b.setAttribute( 'aria-pressed', d === state.arrival || d === state.departure ? 'true' : 'false' );
			b.setAttribute( 'aria-disabled', canClick( d ) ? 'false' : 'true' );
			b.tabIndex = d === ( state.focus || state.arrival ) ? 0 : -1;
			return b;
		}

		function ensureTabStop() {
			if ( cal.querySelector( '.lu3g-bk__day[tabindex="0"]' ) ) {
				return;
			}
			var btn = cal.querySelector( '.lu3g-bk__day[aria-disabled="false"]' ) || cal.querySelector( '.lu3g-bk__day[data-date]' );
			if ( btn ) {
				btn.tabIndex = 0;
			}
		}

		function preview( d ) {
			var days = cal.querySelectorAll( '.lu3g-bk__day[data-date]' );
			var ok = d && picking() === 'departure' && validCheckout( d );
			days.forEach( function ( b ) {
				var x = b.getAttribute( 'data-date' );
				b.classList.toggle( 'is-preview', !! ok && x > state.arrival && x <= d );
			} );
		}

		function pick( d ) {
			if ( picking() === 'departure' && validCheckout( d ) ) {
				state.departure = d;
			} else if ( inWindow( d ) && ! isBusy( d ) ) {
				state.arrival = d;
				state.departure = '';
			} else {
				return;
			}
			state.focus = d;
			syncDates();
			render();
			var again = cal.querySelector( '[data-date="' + d + '"]' );
			if ( again ) {
				again.focus();
			}
		}

		cal.addEventListener( 'click', function ( ev ) {
			var b = ev.target.closest( '.lu3g-bk__day[data-date]' );
			if ( b && b.getAttribute( 'aria-disabled' ) !== 'true' ) {
				pick( b.getAttribute( 'data-date' ) );
			}
		} );
		cal.addEventListener( 'mouseover', function ( ev ) {
			var b = ev.target.closest( '.lu3g-bk__day[data-date]' );
			preview( b ? b.getAttribute( 'data-date' ) : '' );
		} );
		cal.addEventListener( 'mouseleave', function () {
			preview( '' );
		} );
		cal.addEventListener( 'keydown', function ( ev ) {
			var b = ev.target.closest( '.lu3g-bk__day[data-date]' );
			if ( ! b ) {
				return;
			}
			var moves = { ArrowLeft: -1, ArrowRight: 1, ArrowUp: -7, ArrowDown: 7 };
			if ( ! ( ev.key in moves ) ) {
				return;
			}
			ev.preventDefault();
			var d = addDays( b.getAttribute( 'data-date' ), moves[ ev.key ] );
			if ( d < today || d > addDays( lastDay, 1 ) ) {
				return;
			}
			state.focus = d;
			var target = cal.querySelector( '[data-date="' + d + '"]' );
			if ( ! target ) {
				state.view = shiftMonth( state.view, moves[ ev.key ] > 0 ? 1 : -1 );
				render();
				target = cal.querySelector( '[data-date="' + d + '"]' );
			}
			if ( target ) {
				cal.querySelectorAll( '.lu3g-bk__day[tabindex="0"]' ).forEach( function ( x ) {
					x.tabIndex = -1;
				} );
				target.tabIndex = 0;
				target.focus();
				preview( d );
			}
		} );

		function updateHint() {
			var text = '';
			if ( ! unitId() ) {
				text = T.pickUnit;
			} else if ( picking() === 'departure' ) {
				text = T.pickDeparture;
			} else if ( ! state.arrival ) {
				text = T.pickArrival;
			}
			if ( minNights > 1 && ( ! state.departure ) ) {
				text += ( text ? ' · ' : '' ) + T.minNights.replace( '%d', minNights );
			}
			hint.textContent = text;
			hint.hidden = ! text;
		}

		/* --- Date scelte, ospiti, riepilogo --- */

		function syncDates() {
			f.arrivo.value = state.arrival;
			f.partenza.value = state.departure;
			dateArr.textContent = state.arrival ? fmt( state.arrival, { weekday: 'short', day: 'numeric', month: 'short' } ) : '—';
			dateDep.textContent = state.departure ? fmt( state.departure, { weekday: 'short', day: 'numeric', month: 'short' } ) : '—';
			root.querySelector( '[data-role="arrival"]' ).classList.toggle( 'is-active', picking() === 'arrival' );
			root.querySelector( '[data-role="departure"]' ).classList.toggle( 'is-active', picking() === 'departure' );
			clearBtn.hidden = ! state.arrival;
			refreshQuote();
		}

		function setGuests( n ) {
			var max = maxGuests();
			state.guests = Math.max( 1, Math.min( max, n ) );
			f.ospiti.value = state.guests;
			guestsOut.textContent = state.guests;
			guestsMax.textContent = 'max ' + max;
			root.querySelector( '[data-step="-1"]' ).disabled = state.guests <= 1;
			root.querySelector( '[data-step="1"]' ).disabled = state.guests >= max;
		}

		function showError( msg ) {
			errBox.textContent = msg || '';
			errBox.hidden = ! msg;
		}

		function summaryStay() {
			var parts = [];
			if ( state.arrival && state.departure ) {
				parts.push( fmt( state.arrival, { day: 'numeric', month: 'short' } ) + ' → ' + fmt( state.departure, { day: 'numeric', month: 'short', year: 'numeric' } ) );
				parts.push( plural( nightsBetween( state.arrival, state.departure ), T.night, T.nights ) );
			}
			parts.push( plural( state.guests, T.guest, T.guests ) );
			sumStay.textContent = parts.join( ' · ' );
			var u = unitInput();
			sumTitle.textContent = u ? u.getAttribute( 'data-title' ) : '—';
		}

		function quoteRow( label, value, cls ) {
			var row = el( 'div', 'lu3g-bk__row' + ( cls ? ' ' + cls : '' ) );
			row.appendChild( el( 'span', '', label ) );
			row.appendChild( el( 'strong', '', value ) );
			quoteBox.appendChild( row );
		}

		function refreshQuote() {
			summaryStay();
			showError( '' );
			submit.disabled = true;
			submit.textContent = test && test.on() ? T.testBtn : T.payBtnEmpty;
			quoteBox.innerHTML = '';
			var seq = ++state.quoteSeq;

			if ( ! unitId() || ! state.arrival || ! state.departure ) {
				quoteBox.appendChild( el( 'p', 'lu3g-bk__quote-empty', T.noDates ) );
				return;
			}
			if ( ! rangeFree( state.arrival, state.departure ) ) {
				showError( T.rangeBusy );
				return;
			}
			quoteBox.appendChild( el( 'p', 'lu3g-bk__quote-empty is-loading', T.calculating ) );
			api( '/preventivo', {
				method: 'POST',
				headers: { 'Content-Type': 'application/json' },
				body: JSON.stringify( { dimora: unitId(), arrivo: state.arrival, partenza: state.departure, ospiti: state.guests } )
			} ).then( function ( q ) {
				if ( seq !== state.quoteSeq ) {
					return;
				}
				quoteBox.innerHTML = '';
				quoteRow( plural( q.notti, T.night, T.nights ), q.soggiorno );
				if ( q.tassa ) {
					quoteRow( T.tax, q.tassa );
				}
				quoteRow( T.total, q.totale, 'is-total' );
				if ( q.saldo ) {
					quoteRow( T.dueNow, q.da_pagare_ora, 'is-due' );
					quoteRow( T.balance, q.saldo, 'is-muted' );
				}
				if ( q.tassa_in_loco ) {
					quoteRow( T.taxOnsite, q.tassa_in_loco, 'is-muted' );
				}
				state.dueNow = q.da_pagare_ora;
				state.totalCents = q.centesimi ? q.centesimi.totale : 0;
				submit.textContent = test && test.on() ? T.testBtn : T.payBtn.replace( '%s', q.da_pagare_ora );
				submit.disabled = false;
			} ).catch( function ( e ) {
				if ( seq !== state.quoteSeq ) {
					return;
				}
				quoteBox.innerHTML = '';
				showError( e.message );
			} );
		}

		/* --- Eventi --- */

		clearBtn.addEventListener( 'click', function () {
			state.arrival = state.departure = state.focus = '';
			syncDates();
			render();
		} );

		root.querySelectorAll( '.lu3g-bk__step-btn' ).forEach( function ( b ) {
			b.addEventListener( 'click', function () {
				setGuests( state.guests + parseInt( b.getAttribute( 'data-step' ), 10 ) );
				refreshQuote();
			} );
		} );

		form.querySelectorAll( 'input[name="dimora"][type="radio"]' ).forEach( function ( r ) {
			r.addEventListener( 'change', function () {
				state.arrival = state.departure = state.focus = '';
				setGuests( state.guests );
				syncDates();
				loadBusy();
			} );
		} );

		form.addEventListener( 'submit', function ( ev ) {
			ev.preventDefault();
			showError( '' );
			form.classList.add( 'was-validated' );
			if ( ! form.checkValidity() ) {
				var bad = form.querySelector( ':invalid' );
				showError( T.missing );
				if ( bad ) {
					bad.focus();
				}
				return;
			}
			submit.disabled = true;
			submit.setAttribute( 'aria-busy', 'true' );
			var data = { nonce: cfg.nonce };
			if ( test && test.on() ) {
				data.prova = 1;
			}
			var u = unitInput();
			track( 'begin_checkout', {
				dimora: unitId(),
				nome: u ? ( u.getAttribute( 'data-title' ) || ( u.closest( 'label' ) || u ).textContent.trim() ) : '',
				valore: state.totalCents ? state.totalCents / 100 : 0,
				notti: state.arrival && state.departure ? Math.round( ( new Date( state.departure ) - new Date( state.arrival ) ) / 864e5 ) : 1,
				ospiti: state.guests,
				arrivo: state.arrival,
				partenza: state.departure,
				prova: !! data.prova
			} );
			new FormData( form ).forEach( function ( v, k ) {
				data[ k ] = v;
			} );
			api( '/prenota', {
				method: 'POST',
				headers: { 'Content-Type': 'application/json' },
				body: JSON.stringify( data )
			} ).then( function ( r ) {
				if ( ! data.prova ) {
					hold.save( r.token );
				}
				if ( r.client_secret ) {
					submit.removeAttribute( 'aria-busy' );
					openPayment( r );
					return;
				}
				window.location.href = r.redirect;
			} ).catch( function ( e ) {
				showError( e.message );
				submit.disabled = false;
				submit.removeAttribute( 'aria-busy' );
				delete state.busy[ unitId() ]; // le date potrebbero essere cambiate
				loadBusy();
			} );
		} );

		/* --- Pagamento dentro il sito (Stripe Embedded Checkout) --- */

		var pay = root.querySelector( '.lu3g-bk__pay' );
		var payFrame = root.querySelector( '.lu3g-bk__pay-frame' );
		var payTimer = root.querySelector( '.lu3g-bk__pay-timer' );
		var payErr = root.querySelector( '.lu3g-bk__pay-error' );
		var payment = null; // { token, checkout, timer }

		function loadStripe() {
			if ( window.Stripe ) {
				return Promise.resolve( window.Stripe );
			}
			if ( ! loadStripe.p ) {
				loadStripe.p = new Promise( function ( ok, ko ) {
					var s = document.createElement( 'script' );
					s.src = 'https://js.stripe.com/v3/';
					s.async = true;
					s.onload = function () {
						return window.Stripe ? ok( window.Stripe ) : ko( new Error( T.payLoadError ) );
					};
					s.onerror = function () {
						loadStripe.p = null;
						ko( new Error( T.payLoadError ) );
					};
					document.head.appendChild( s );
				} );
			}
			return loadStripe.p;
		}

		function showPayError( msg ) {
			payErr.textContent = msg || '';
			payErr.hidden = ! msg;
		}

		function closePayment( message ) {
			if ( payment ) {
				hold.clear( payment.token );
				clearInterval( payment.timer );
				if ( payment.checkout ) {
					try {
						payment.checkout.destroy();
					} catch ( e ) {}
				}
			}
			payment = null;
			payFrame.innerHTML = '';
			showPayError( '' );
			pay.hidden = true;
			form.hidden = false;
			submit.disabled = false;
			delete state.busy[ unitId() ];
			state.arrival = state.departure = state.focus = '';
			syncDates();
			loadBusy();
			showError( message || '' );
			root.scrollIntoView( { behavior: 'smooth', block: 'start' } );
		}

		function openPayment( r ) {
			form.hidden = true;
			pay.hidden = false;
			showPayError( '' );
			root.querySelector( '.lu3g-bk__pay-title' ).textContent = sumTitle.textContent;
			root.querySelector( '.lu3g-bk__pay-stay' ).textContent = sumStay.textContent + ( state.dueNow ? ' · ' + state.dueNow : '' );
			payment = { token: r.token, checkout: null, timer: null };
			var until = new Date( r.expires * 1000 );
			function tick() {
				if ( Date.now() >= until.getTime() ) {
					closePayment( T.payExpired );
					return;
				}
				payTimer.textContent = T.payUntil.replace( '%s', until.toLocaleTimeString( LOCALE, { hour: '2-digit', minute: '2-digit' } ) );
			}
			tick();
			payment.timer = setInterval( tick, 15000 );
			root.scrollIntoView( { behavior: 'smooth', block: 'start' } );

			var current = payment;
			loadStripe().then( function ( Stripe ) {
				return Stripe( r.publishable_key ).initEmbeddedCheckout( {
					fetchClientSecret: function () {
						return Promise.resolve( r.client_secret );
					}
				} );
			} ).then( function ( checkout ) {
				if ( payment !== current ) {
					checkout.destroy();
					return;
				}
				payment.checkout = checkout;
				checkout.mount( payFrame );
			} ).catch( function ( e ) {
				showPayError( e.message || T.payLoadError );
			} );
		}

		root.querySelector( '.lu3g-bk__pay-back' ).addEventListener( 'click', function () {
			var token = payment && payment.token;
			if ( token ) {
				api( '/annulla', {
					method: 'POST',
					headers: { 'Content-Type': 'application/json' },
					body: JSON.stringify( { token: token, nonce: cfg.nonce } )
				} ).catch( function () {} ).then( function () {
					closePayment( T.payCancelled );
				} );
			} else {
				closePayment( '' );
			}
		} );

		var lastN = 0;
		function onResize() {
			var n = monthsShown();
			if ( n !== lastN ) {
				lastN = n;
				render();
			}
		}
		if ( window.ResizeObserver ) {
			new ResizeObserver( onResize ).observe( cal );
		} else {
			window.addEventListener( 'resize', onResize );
		}

		setGuests( 2 );
		syncDates();
		render();
		lastN = monthsShown();
		loadBusy();
		document.addEventListener( 'lu3g:hold-released', function () {
			if ( ! payment ) {
				delete state.busy[ unitId() ];
				loadBusy();
			}
		} );
	}

	/* ---------- Pagina di esito ---------- */

	function initResult( box ) {
		hold.clear( box.getAttribute( 'data-token' ) ); // pagamento concluso o chiuso: il blocco non è più nostro da liberare
		var title = box.querySelector( '.lu3g-bk-result__title' );
		var text = box.querySelector( '.lu3g-bk-result__text' );
		var details = box.querySelector( '.lu3g-bk-result__details' );
		var iconBox = box.querySelector( '.lu3g-bk-result__icon' );
		var tries = 0;
		var drawn = false;
		var back = null;
		/** Cerchio e spunta che si disegnano (si animano solo con il movimento consentito). */
		function drawCheck() {
			if ( drawn || ! iconBox ) {
				return;
			}
			drawn = true;
			iconBox.classList.add( 'is-drawn' );
			iconBox.innerHTML = '<svg viewBox="0 0 56 56" aria-hidden="true" focusable="false"><circle cx="28" cy="28" r="26"/><path d="M17 29l7.5 7.5L40 21"/></svg>';
		}
		function backLink( url ) {
			if ( back || ! url ) {
				return;
			}
			back = el( 'a', 'lu3g-bk-result__back', T.resBack );
			back.href = url + ( url.indexOf( '?' ) < 0 ? '?' : '&' ) + 'lu3g=ripresa';
			box.appendChild( back );
		}
		function row( k, v ) {
			details.appendChild( el( 'dt', '', k ) );
			details.appendChild( el( 'dd', '', v ) );
		}
		function poll() {
			api( '/stato?token=' + encodeURIComponent( box.getAttribute( 'data-token' ) ) ).then( function ( s ) {
				var msg = ( T.res || {} )[ s.stato ] || [ s.stato, '' ];
				box.setAttribute( 'data-state', s.stato );
				title.textContent = msg[ 0 ];
				text.textContent = msg[ 1 ];
				details.innerHTML = '';
				row( T.resUnit, s.dimora );
				row( T.resDates, fmt( s.arrivo, { day: 'numeric', month: 'long' } ) + ' → ' + fmt( s.partenza, { day: 'numeric', month: 'long', year: 'numeric' } ) );
				row( T.resGuests, String( s.ospiti ) );
				if ( s.stato === 'annullata' || s.stato === 'scaduta' ) {
					backLink( s.url );
				}
				if ( s.stato === 'prova' || s.stato === 'confermata' || s.stato === 'pagata' ) {
					var key = 'lu3g_tx_' + s.id;
					var seen = false;
					try {
						seen = !! window.localStorage.getItem( key );
						window.localStorage.setItem( key, '1' );
					} catch ( e ) {}
					if ( ! seen && s.id ) {
						trackPurchase( {
							id: s.id,
							dimora: s.dimora_id,
							nome: s.dimora,
							valore: s.valore,
							valuta: s.valuta,
							notti: s.notti,
							ospiti: s.ospiti,
							arrivo: s.arrivo,
							partenza: s.partenza,
							prova: s.stato === 'prova',
							test: !! s.test
						}, s.contatto );
					}
				}
				if ( s.stato === 'prova' ) {
					drawCheck();
					row( T.resTotal, s.totale );
				}
				if ( s.stato === 'confermata' || s.stato === 'pagata' ) {
					drawCheck();
					row( T.resPaid, s.pagato );
					if ( s.pagato !== s.totale ) {
						row( T.resTotal, s.totale );
					}
				}
				details.hidden = false;
				if ( s.stato === 'hold' && tries++ < 20 ) {
					setTimeout( poll, 3000 );
				}
			} ).catch( function ( e ) {
				box.setAttribute( 'data-state', 'errore' );
				text.textContent = e.message;
			} );
		}
		poll();
	}

	function boot() {
		document.querySelectorAll( '.lu3g-bk' ).forEach( function ( r ) {
			if ( r.querySelector( '.lu3g-bk__form' ) ) {
				initForm( r );
			}
		} );
		document.querySelectorAll( '.lu3g-bk-result' ).forEach( initResult );
		if ( document.querySelector( '.lu3g-bk' ) ) {
			releaseOwnHold();
		}
	}
	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', boot );
	} else {
		boot();
	}
}() );
