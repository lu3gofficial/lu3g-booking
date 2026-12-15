/**
 * LU3G Booking – procedura guidata in 4 passi (Date · Ospiti · Dati · Pagamento).
 *
 * Usa gli stessi endpoint del modulo classico. Il prezzo lo calcola e lo verifica sempre il server:
 * qui si mostra soltanto. Le date sono stringhe AAAA-MM-GG e i calcoli si fanno in UTC.
 * Prezzo a notte e soggiorno minimo per giorno compaiono solo se /disponibilita li restituisce
 * (campi facoltativi "prezzi" e "minimo"): non si inventano mai lato client.
 */
( function () {
	'use strict';
	if ( window.lu3gWizardInit ) {
		return;
	}
	window.lu3gWizardInit = true;

	var cfg = window.LU3G_BOOKING || {};
	var T = ( window.LU3G_BOOKING_WIZARD || {} ).i18n || {};
	var LOCALE = cfg.locale || document.documentElement.lang || 'it-IT';
	var SVGNS = 'http://www.w3.org/2000/svg';

	function reducedMotion() {
		return !! ( window.matchMedia && window.matchMedia( '(prefers-reduced-motion: reduce)' ).matches );
	}

	/* ---------- Utilità ---------- */

	/** Sostituisce %s oppure %1$s, %2$s… con gli argomenti, come sprintf di PHP. */
	function sf( str ) {
		var args = Array.prototype.slice.call( arguments, 1 );
		var i = 0;
		return String( str || '' ).replace( /%(?:(\d+)\$)?s/g, function ( m, n ) {
			var v = n ? args[ parseInt( n, 10 ) - 1 ] : args[ i++ ];
			return v === undefined ? '' : String( v );
		} );
	}

	function toDate( ymd ) {
		return new Date( ymd + 'T12:00:00Z' );
	}
	function addDays( ymd, n ) {
		var d = toDate( ymd );
		d.setUTCDate( d.getUTCDate() + Number( n ) );
		return d.toISOString().slice( 0, 10 );
	}
	function shiftMonth( ymd, n ) {
		var d = toDate( ymd.slice( 0, 8 ) + '01' );
		d.setUTCMonth( d.getUTCMonth() + n );
		return d.toISOString().slice( 0, 10 );
	}
	function nightsBetween( a, b ) {
		return Math.round( ( toDate( b ) - toDate( a ) ) / 864e5 );
	}
	var fmtCache = {};
	function fmt( ymd, opts ) {
		var key = JSON.stringify( opts );
		try {
			if ( ! fmtCache[ key ] ) {
				fmtCache[ key ] = new Intl.DateTimeFormat( LOCALE, Object.assign( { timeZone: 'UTC' }, opts ) );
			}
			return fmtCache[ key ].format( toDate( ymd ) );
		} catch ( e ) {
			return ymd;
		}
	}
	function cap( s ) {
		return s ? s.charAt( 0 ).toUpperCase() + s.slice( 1 ) : s;
	}
	function money( cents, currency, whole ) {
		try {
			return new Intl.NumberFormat( LOCALE, {
				style: 'currency',
				currency: currency || 'EUR',
				minimumFractionDigits: whole || cents % 100 === 0 ? 0 : 2,
				maximumFractionDigits: whole ? 0 : 2
			} ).format( cents / 100 );
		} catch ( e ) {
			return ( cents / 100 ).toFixed( 2 );
		}
	}
	function plural( n, one, many ) {
		return n + ' ' + ( n === 1 ? one : many );
	}
	function validEmail( v ) {
		return /^[^\s@]+@[^\s@]+\.[^\s@]{2,}$/.test( v );
	}

	function el( tag, cls, text ) {
		var e = document.createElement( tag );
		if ( cls ) {
			e.className = cls;
		}
		if ( text !== undefined && text !== null ) {
			e.textContent = text;
		}
		return e;
	}
	function btn( cls, text, label ) {
		var b = el( 'button', cls, text );
		b.type = 'button';
		if ( label ) {
			b.setAttribute( 'aria-label', label );
		}
		return b;
	}
	/** Piccole icone SVG disegnate a tratto. */
	function icon( name, cls ) {
		var paths = {
			arrow: 'M5 12h14M13 6l6 6-6 6',
			back: 'M15 6l-6 6 6 6',
			next: 'M9 6l6 6-6 6',
			check: 'M5 12.5l4.5 4.5L19 7.5',
			lock: 'M7 11V8a5 5 0 0 1 10 0v3M5.5 11h13v9.5h-13z',
			person: 'M15 9.5a5 5 0 1 1-10 0 5 5 0 0 1 10 0zM2 31c0-6.5 3.6-10.5 8-10.5s8 4 8 10.5',
			alert: 'M12 3l10 18H2zM12 10v5M12 18v.5',
			calendar: 'M4 6h16v15H4zM4 10h16M8 3v5M16 3v5'
		};
		var box = name === 'person' ? '0 0 20 34' : '0 0 24 24';
		var s = document.createElementNS( SVGNS, 'svg' );
		s.setAttribute( 'viewBox', box );
		s.setAttribute( 'aria-hidden', 'true' );
		s.setAttribute( 'focusable', 'false' );
		s.setAttribute( 'class', 'lu3g-bk__ico lu3g-bk__ico--' + name + ( cls ? ' ' + cls : '' ) );
		var p = document.createElementNS( SVGNS, 'path' );
		p.setAttribute( 'd', paths[ name ] );
		s.appendChild( p );
		return s;
	}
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

	function replay( node, cls ) {
		node.classList.remove( cls );
		void node.offsetWidth; // riavvia l'animazione CSS
		node.classList.add( cls );
	}

	/** Chiamata REST. In caso di errore lancia { message, code, status } senza mai mostrare testi grezzi all'ospite. */
	function api( path, body ) {
		var opts = { method: body ? 'POST' : 'GET', headers: {}, credentials: 'same-origin' };
		if ( cfg.restNonce ) {
			opts.headers[ 'X-WP-Nonce' ] = cfg.restNonce;
		}
		if ( body ) {
			opts.headers[ 'Content-Type' ] = 'application/json';
			opts.body = JSON.stringify( body );
		}
		return fetch( cfg.api + path, opts ).then( function ( r ) {
			return r.json().catch( function () {
				return {};
			} ).then( function ( data ) {
				if ( ! r.ok ) {
					throw { status: r.status, code: ( data && ( data.codice || data.code ) ) || '', server: ( data && ( data.errore || data.message ) ) || '' };
				}
				return data;
			} );
		}, function () {
			throw { status: 0, code: 'rete', server: '' };
		} );
	}
	function friendly( err ) {
		var c = err && err.code;
		if ( c === 'rete' ) {
			return T.netError;
		}
		if ( c === 'lu3g_troppe' || ( err && err.status === 429 ) ) {
			return T.tooMany;
		}
		if ( c === 'lu3g_nonce' || c === 'rest_cookie_invalid_nonce' ) {
			return T.sessionExpired;
		}
		if ( c === 'lu3g_occupato' ) {
			return T.taken;
		}
		return T.genericError;
	}
	function isPriceMissing( err ) {
		return !! err && ( err.code === 'lu3g_price' || err.code === 'lu3g_b24_price' || err.code === 'lu3g_non_disponibile' );
	}

	var store = {
		key: function ( id ) {
			return 'lu3g-bk-wizard-' + id;
		},
		save: function ( id, data ) {
			try {
				window.sessionStorage.setItem( this.key( id ), JSON.stringify( data ) );
			} catch ( e ) {}
		},
		load: function ( id ) {
			try {
				var d = JSON.parse( window.sessionStorage.getItem( this.key( id ) ) || 'null' );
				return d && Date.now() - d.t < 6 * 36e5 ? d : null;
			} catch ( e ) {
				return null;
			}
		},
		clear: function ( id ) {
			try {
				window.sessionStorage.removeItem( this.key( id ) );
			} catch ( e ) {}
		}
	};

	var stripeLoading = null;
	function loadStripe() {
		if ( window.Stripe ) {
			return Promise.resolve( window.Stripe );
		}
		if ( ! stripeLoading ) {
			stripeLoading = new Promise( function ( ok, ko ) {
				var s = document.createElement( 'script' );
				s.src = 'https://js.stripe.com/v3/';
				s.async = true;
				s.onload = function () {
					return window.Stripe ? ok( window.Stripe ) : ko( new Error( 'stripe' ) );
				};
				s.onerror = function () {
					stripeLoading = null;
					ko( new Error( 'stripe' ) );
				};
				document.head.appendChild( s );
			} );
		}
		return stripeLoading;
	}

	/* ---------- Procedura ---------- */

	function initWizard( root ) {
		var c;
		try {
			c = JSON.parse( root.getAttribute( 'data-config' ) || '{}' );
		} catch ( e ) {
			c = {};
		}
		var today = cfg.today || new Date().toISOString().slice( 0, 10 );
		var lastDay = addDays( today, parseInt( cfg.maxDays, 10 ) || 395 ); // wp_localize_script passa i numeri come testo
		var currency = c.currency || 'EUR';
		var providers = c.providers || [];
		var maxG = Math.max( 1, parseInt( c.max, 10 ) || 10 );
		var STEPS = 4;

		var st = {
			step: 0,
			maxStep: 0,
			arrival: '',
			departure: '',
			guests: Math.min( 2, maxG ),
			data: { nome: '', cognome: '', email: '', telefono: '', messaggio: '' },
			emailTouched: false,
			privacy: false,
			method: providers[ 0 ] || '',
			busy: null, // Set di notti occupate
			prices: null, // { 'AAAA-MM-GG': centesimi }
			minimum: null, // { 'AAAA-MM-GG': notti minime con arrivo quel giorno }
			loading: true,
			availError: false,
			view: today.slice( 0, 8 ) + '01',
			focus: '',
			conflict: {},
			pop: '',
			animRange: false,
			quote: null,
			quoteError: null,
			quoteSeq: 0,
			lastTotal: 0,
			paying: false,
			payment: null,
			notice: '',
			resume: /[?&]lu3g=ripresa\b/.test( window.location.search )
		};

		/* --- Regole del calendario --- */

		function isBusy( d ) {
			return !! ( st.busy && st.busy.has( d ) );
		}
		function inWindow( d ) {
			return d >= today && d <= lastDay;
		}
		function minFor( arrival ) {
			var m = st.minimum && st.minimum[ arrival ];
			return Math.max( 1, parseInt( m, 10 ) || minBase() );
		}
		// notti minime valide per tutti gli arrivi senza un valore proprio
		function minBase() {
			return Math.max( 1, parseInt( st.minBase, 10 ) || parseInt( c.minNights, 10 ) || parseInt( cfg.minNights, 10 ) || 1 );
		}
		function rangeFree( a, b ) {
			for ( var d = a; d < b; d = addDays( d, 1 ) ) {
				if ( isBusy( d ) ) {
					return false;
				}
			}
			return true;
		}
		function picking() {
			return st.arrival && ! st.departure ? 'departure' : 'arrival';
		}
		function validCheckout( d ) {
			return !! st.arrival && d > st.arrival && nightsBetween( st.arrival, d ) >= minFor( st.arrival ) && d <= addDays( lastDay, 1 ) && rangeFree( st.arrival, d );
		}
		function canArrive( d ) {
			return inWindow( d ) && ! isBusy( d );
		}
		/** Un giorno è cliccabile? Mentre si sceglie la partenza, i giorni dopo l'arrivo valgono solo se sono partenze valide. */
		function clickable( d ) {
			if ( st.loading || st.availError ) {
				return false;
			}
			if ( picking() === 'departure' && d > st.arrival ) {
				return validCheckout( d );
			}
			return canArrive( d );
		}

		/* --- Validità dei passi --- */

		function datesOk() {
			return !! ( st.arrival && st.departure ) && ! isPriceMissing( st.quoteError );
		}
		function dataOk() {
			return !! ( st.data.nome.trim() && st.data.cognome.trim() && validEmail( st.data.email.trim() ) );
		}
		function stepValid( i ) {
			if ( i === 0 ) {
				return datesOk();
			}
			if ( i === 1 ) {
				return st.guests >= 1 && st.guests <= maxG;
			}
			if ( i === 2 ) {
				return dataOk();
			}
			// la prova (0.10.4) non passa dal pagamento: basta il riepilogo, anche con i pagamenti non ancora attivi
			return st.privacy && !! st.quote && ( ( ! c.preview && !! st.method ) || !! ( test && test.on() ) );
		}
		function reachable( i ) {
			if ( i > st.maxStep ) {
				return false;
			}
			for ( var k = 0; k < i; k++ ) {
				if ( ! stepValid( k ) ) {
					return false;
				}
			}
			return true;
		}

		/* --- Struttura fissa --- */

		root.classList.add( 'is-ready' );
		var shell = el( 'div', 'lu3g-bk__w' );
		var head = el( 'header', 'lu3g-bk__w-head' );
		var kicker = el( 'p', 'lu3g-bk__w-kicker', sf( T.kicker, c.title || '' ) );
		var title = el( 'h2', 'lu3g-bk__w-title' );
		title.tabIndex = -1;
		var subtitle = el( 'p', 'lu3g-bk__w-subtitle' );
		head.appendChild( kicker );
		head.appendChild( title );
		head.appendChild( subtitle );

		var progress = el( 'nav', 'lu3g-bk__w-progress' );
		progress.setAttribute( 'aria-label', T.progress );
		var plist = el( 'ol', 'lu3g-bk__w-steps' );
		var pbtns = [];
		( T.steps || [] ).forEach( function ( label, i ) {
			var li = el( 'li', 'lu3g-bk__w-pstep' );
			var b = btn( 'lu3g-bk__w-pbtn' );
			var dot = el( 'span', 'lu3g-bk__w-pdot' );
			dot.appendChild( el( 'span', 'lu3g-bk__w-pnum', String( i + 1 ) ) );
			dot.appendChild( icon( 'check', 'lu3g-bk__w-pcheck' ) );
			b.appendChild( dot );
			b.appendChild( el( 'span', 'lu3g-bk__w-plabel', label ) );
			b.setAttribute( 'aria-label', sf( T.stepOf, i + 1, STEPS, label ) );
			b.addEventListener( 'click', function () {
				if ( reachable( i ) && i !== st.step && ! st.paying ) {
					go( i );
				}
			} );
			li.appendChild( b );
			plist.appendChild( li );
			pbtns.push( b );
		} );
		var bar = el( 'div', 'lu3g-bk__w-bar' );
		var barFill = el( 'span', 'lu3g-bk__w-bar-fill' );
		bar.appendChild( barFill );
		bar.setAttribute( 'aria-hidden', 'true' );
		progress.appendChild( plist );
		progress.appendChild( bar );

		var card = el( 'div', 'lu3g-bk__w-card' );
		var body = el( 'div', 'lu3g-bk__w-body' );
		var errorBox = el( 'p', 'lu3g-bk__w-error' );
		errorBox.setAttribute( 'role', 'alert' );
		errorBox.hidden = true;
		var foot = el( 'div', 'lu3g-bk__w-foot' );
		var backBtn = btn( 'lu3g-bk__w-back' );
		backBtn.appendChild( icon( 'back' ) );
		backBtn.appendChild( el( 'span', '', T.back ) );
		var status = el( 'p', 'lu3g-bk__w-status' );
		status.setAttribute( 'aria-live', 'polite' );
		var primary = btn( 'lu3g-bk__w-primary' );
		foot.appendChild( backBtn );
		foot.appendChild( status );
		foot.appendChild( primary );
		card.appendChild( body );
		card.appendChild( errorBox );
		card.appendChild( foot );

		var secure = el( 'p', 'lu3g-bk__w-secure' );

		shell.appendChild( head );
		var test = null;
		if ( cfg.prova && parseInt( cfg.prova, 10 ) ) {
			test = testSwitch( function ( on ) {
				shell.classList.toggle( 'is-test', on );
				updateFoot();
			} );
			shell.classList.add( 'is-test' );
			shell.appendChild( test.box );
		}
		shell.appendChild( progress );
		shell.appendChild( card );
		shell.appendChild( secure );
		root.appendChild( shell );

		/* --- Messaggi --- */

		function showError( msg ) {
			errorBox.textContent = msg || '';
			errorBox.hidden = ! msg;
		}

		function summaryText() {
			var parts = [];
			if ( st.arrival && st.departure ) {
				parts.push( fmt( st.arrival, { day: 'numeric', month: 'short' } ) + ' → ' + fmt( st.departure, { day: 'numeric', month: 'short' } ) );
			}
			parts.push( plural( st.guests, T.guest, T.guests ) );
			if ( st.quote ) {
				parts.push( st.quote.totale );
			}
			return parts.join( ' · ' );
		}

		function updateFoot() {
			var s = st.step;
			var valid = stepValid( s );
			backBtn.hidden = s === 0 || st.paying;
			var msg = '';
			if ( st.paying ) {
				msg = st.payUntilText || '';
			} else if ( s === 0 ) {
				if ( st.loading ) {
					msg = T.loading;
				} else if ( st.availError ) {
					msg = '';
				} else if ( ! st.arrival ) {
					msg = T.needDates;
				} else if ( ! st.departure ) {
					msg = T.needDeparture;
				} else if ( datesOk() ) {
					msg = st.quote || st.quoteError ? summaryText() : T.calculating;
				}
			} else if ( s === 2 && ! valid ) {
				msg = T.needData;
			} else if ( s === 3 && ! st.privacy ) {
				msg = T.needPrivacy;
			} else if ( s === 3 && ! st.quote ) {
				msg = T.calculating;
			} else {
				msg = summaryText();
			}
			if ( status.textContent !== msg ) {
				status.textContent = msg;
			}

			primary.hidden = st.paying;
			primary.innerHTML = '';
			primary.classList.toggle( 'is-pay', s === 3 );
			if ( st.submitting ) {
				primary.appendChild( el( 'span', 'lu3g-bk__w-spin' ) );
				primary.appendChild( el( 'span', '', T.wait ) );
				primary.setAttribute( 'aria-busy', 'true' );
			} else if ( s === 3 && test && test.on() ) {
				primary.appendChild( el( 'span', '', ( cfg.i18n || {} ).testBtn || 'Invia prenotazione di prova' ) );
			} else if ( s === 3 ) {
				primary.appendChild( icon( 'lock' ) );
				primary.appendChild( el( 'span', '', st.quote ? sf( T.pay, st.quote.da_pagare_ora ) : T.payPlain ) );
				primary.removeAttribute( 'aria-busy' );
			} else {
				primary.appendChild( el( 'span', '', T.continue ) );
				primary.appendChild( icon( 'arrow' ) );
				primary.removeAttribute( 'aria-busy' );
			}
			var enabled = valid && ! st.submitting;
			primary.disabled = ! enabled;
			primary.classList.toggle( 'is-ready', enabled );

			pbtns.forEach( function ( b, i ) {
				var done = i < STEPS - 1 && i !== s && i <= st.maxStep && stepValid( i );
				var li = b.parentNode;
				var wasDone = li.classList.contains( 'is-done' );
				li.classList.toggle( 'is-current', i === s );
				li.classList.toggle( 'is-done', !! done );
				if ( done && ! wasDone ) {
					replay( li, 'is-drawn' );
				}
				b.disabled = st.paying || ( i !== s && ! reachable( i ) );
				if ( i === s ) {
					b.setAttribute( 'aria-current', 'step' );
				} else {
					b.removeAttribute( 'aria-current' );
				}
			} );
			barFill.style.transform = 'scaleX(' + ( ( s + 1 ) / STEPS ) + ')';

			secure.hidden = s !== 3;
			if ( s === 3 ) {
				secure.innerHTML = '';
				secure.appendChild( icon( 'lock' ) );
				secure.appendChild( el( 'span', '', sf( st.method === 'stripe' ? T.secure : T.securePaypal, c.hold || 30 ) ) );
			}
		}

		function setHead( animate ) {
			var s = st.step;
			title.textContent = ( T.titles || [] )[ s ] || '';
			var sub = ( T.subtitles || [] )[ s ] || '';
			if ( s === 0 && ! st.prices ) {
				sub = T.subtitleNoPrices;
			}
			if ( s === 0 && minBase() > 1 ) {
				sub += ' ' + sf( T.minStayFrom, minBase() );
			}
			subtitle.textContent = s === 1 ? sf( sub, c.title || '', maxG ) : sub;
			if ( animate && ! reducedMotion() ) {
				replay( title, 'is-in' );
				replay( subtitle, 'is-in' );
			}
		}

		/* --- Cambio passo --- */

		var pane = null;
		var view = {}; // riferimenti del passo corrente

		function go( i, opts ) {
			opts = opts || {};
			var dir = i >= st.step ? 1 : -1;
			st.step = i;
			st.maxStep = Math.max( st.maxStep, i );
			showError( opts.error || '' );
			var next = el( 'div', 'lu3g-bk__w-pane' );
			view = {};
			[ buildDates, buildGuests, buildData, buildReview ][ i ]( next );
			if ( pane ) {
				body.replaceChild( next, pane );
			} else {
				body.appendChild( next );
			}
			pane = next;
			if ( opts.animate !== false && ! reducedMotion() ) {
				next.classList.add( dir > 0 ? 'is-in-next' : 'is-in-prev' );
			}
			setHead( opts.animate !== false );
			updateFoot();
			if ( opts.focus !== false ) {
				title.focus( { preventScroll: true } );
				var top = shell.getBoundingClientRect().top;
				if ( top < 0 || top > window.innerHeight * 0.6 ) {
					shell.scrollIntoView( { behavior: reducedMotion() ? 'auto' : 'smooth', block: 'start' } );
				}
			}
		}

		backBtn.addEventListener( 'click', function () {
			if ( st.step > 0 ) {
				go( st.step - 1 );
			}
		} );
		primary.addEventListener( 'click', function () {
			if ( primary.disabled ) {
				return;
			}
			if ( st.step < 3 ) {
				go( st.step + 1 );
			} else {
				pay();
			}
		} );

		/* ========== Passo 1: date ========== */

		function buildDates( p ) {
			var top = el( 'div', 'lu3g-bk__w-dates' );
			var chipA = el( 'p', 'lu3g-bk__w-chip' );
			var chipD = el( 'p', 'lu3g-bk__w-chip' );
			var pill = el( 'span', 'lu3g-bk__w-pill' );
			var clear = btn( 'lu3g-bk__w-link', T.clear );
			clear.addEventListener( 'click', function () {
				st.arrival = st.departure = st.focus = '';
				st.quote = st.quoteError = null;
				st.quoteSeq++;
				st.conflict = {};
				showError( '' );
				renderCal();
				var f = view.cal && view.cal.querySelector( '.lu3g-bk__w-day[tabindex="0"]' );
				if ( f ) {
					f.focus();
				}
			} );
			top.appendChild( chipA );
			top.appendChild( chipD );
			top.appendChild( pill );
			top.appendChild( clear );
			p.appendChild( top );

			var cal = el( 'div', 'lu3g-bk__w-cal' );
			cal.setAttribute( 'aria-label', T.calendar );
			cal.setAttribute( 'role', 'group' );
			p.appendChild( cal );
			var hint = el( 'p', 'lu3g-bk__w-hint' );
			hint.setAttribute( 'aria-live', 'polite' );
			p.appendChild( hint );

			view = { chipA: chipA, chipD: chipD, pill: pill, clear: clear, cal: cal, hint: hint };
			bindCal( cal );
			renderCal();
			if ( window.ResizeObserver && ! st.resizeWatch ) {
				st.resizeWatch = new window.ResizeObserver( function () {
					if ( view.cal && view.cal.isConnected && st.months && monthsShown() !== st.months ) {
						renderCal();
					}
				} );
				st.resizeWatch.observe( root );
			}
		}

		function chip( node, label, value, active ) {
			node.innerHTML = '';
			node.appendChild( el( 'span', 'lu3g-bk__w-chip-k', label ) );
			node.appendChild( el( 'span', 'lu3g-bk__w-chip-v', value || '—' ) );
			node.classList.toggle( 'is-active', !! active );
		}

		function renderDatesTop() {
			if ( ! view.chipA ) {
				return;
			}
			var short = { weekday: 'short', day: 'numeric', month: 'short' };
			var pk = picking();
			chip( view.chipA, T.arrival, st.arrival ? fmt( st.arrival, short ) : '', pk === 'arrival' && ! st.departure );
			chip( view.chipD, T.departure, st.departure ? fmt( st.departure, short ) : '', pk === 'departure' );
			var n = st.arrival && st.departure ? nightsBetween( st.arrival, st.departure ) : 0;
			var wasHidden = view.pill.hidden;
			view.pill.hidden = ! n;
			view.pill.textContent = n ? plural( n, T.night, T.nights ) : '';
			if ( n && ( wasHidden || st.animRange ) && ! reducedMotion() ) {
				replay( view.pill, 'is-pop' );
			}
			view.clear.hidden = ! st.arrival;
		}

		function renderCal( dir ) {
			if ( ! view.cal ) {
				return;
			}
			var cal = view.cal;
			renderDatesTop();
			cal.innerHTML = '';

			if ( isPriceMissing( st.quoteError ) ) {
				cal.appendChild( stateBox( 'alert', T.notActiveTitle, T.notActive, [
					c.contact ? linkBtn( T.contactUs, c.contact ) : null,
					( function () {
						var b = btn( 'lu3g-bk__w-ghost', T.clear );
						b.addEventListener( 'click', function () {
							view.clear.click();
						} );
						return b;
					}() )
				], c.admin && st.quoteError.server ? sf( T.adminNote, st.quoteError.server ) : '' ) );
				setHint( '' );
				updateFoot();
				return;
			}
			if ( st.availError ) {
				var retry = btn( 'lu3g-bk__w-ghost', T.retry );
				retry.addEventListener( 'click', function () {
					loadAvailability( 0 );
				} );
				cal.appendChild( stateBox( 'calendar', T.availErrTitle, T.availErrText, [ retry, c.contact ? linkBtn( T.contactUs, c.contact ) : null ] ) );
				setHint( '' );
				updateFoot();
				return;
			}

			var count = monthsShown();
			var minView = today.slice( 0, 8 ) + '01';
			var maxView = shiftMonth( lastDay, 1 - count );
			if ( maxView < minView ) {
				maxView = minView;
			}
			if ( st.view < minView ) {
				st.view = minView;
			}
			if ( st.view > maxView ) {
				st.view = maxView;
			}
			st.months = count;
			cal.classList.toggle( 'is-double', count > 1 );

			var prev = btn( 'lu3g-bk__w-round', null, T.prevMonth );
			prev.appendChild( icon( 'back' ) );
			var next = btn( 'lu3g-bk__w-round', null, T.nextMonth );
			next.appendChild( icon( 'next' ) );
			prev.disabled = st.view <= minView;
			next.disabled = st.view >= maxView;
			prev.addEventListener( 'click', function () {
				moveMonth( -1 );
			} );
			next.addEventListener( 'click', function () {
				moveMonth( 1 );
			} );

			var nightsSel = st.arrival && st.departure ? nightsBetween( st.arrival, st.departure ) : 0;
			var step = nightsSel ? Math.min( 30, 700 / nightsSel ) : 0;
			var months = el( 'div', 'lu3g-bk__w-months' );
			if ( dir && ! reducedMotion() ) {
				months.classList.add( dir > 0 ? 'is-in-next' : 'is-in-prev' );
			}
			for ( var mi = 0; mi < count; mi++ ) {
				var start = shiftMonth( st.view, mi );
				var nav = el( 'div', 'lu3g-bk__w-mnav' );
				var mtitle = el( 'p', 'lu3g-bk__w-mtitle', cap( fmt( start, { month: 'long', year: 'numeric' } ) ) );
				mtitle.setAttribute( 'aria-live', 'polite' );
				nav.appendChild( mi === 0 ? prev : el( 'span', 'lu3g-bk__w-round-gap' ) );
				nav.appendChild( mtitle );
				nav.appendChild( mi === count - 1 ? next : el( 'span', 'lu3g-bk__w-round-gap' ) );
				var month = el( 'div', 'lu3g-bk__w-month' );
				month.appendChild( nav );
				month.appendChild( buildMonth( start, mtitle.textContent, step ) );
				months.appendChild( month );
			}
			cal.appendChild( months );

			// un solo giorno raggiungibile con Tab (roving tabindex)
			var target = st.focus || st.departure || st.arrival;
			var tab = target && cal.querySelector( '[data-date="' + target + '"]' );
			if ( ! tab ) {
				tab = cal.querySelector( '.lu3g-bk__w-day:not([aria-disabled="true"])' ) || cal.querySelector( '.lu3g-bk__w-day' );
			}
			if ( tab ) {
				tab.tabIndex = 0;
			}

			var h = '';
			if ( ! st.loading && picking() === 'departure' && minFor( st.arrival ) > 1 ) {
				h = sf( T.minStay, minFor( st.arrival ) );
			}
			setHint( h );
			st.animRange = false;
			st.pop = '';
			updateFoot();
		}

		function buildMonth( start, title, step ) {
			var grid = el( 'div', 'lu3g-bk__w-grid' );
			grid.setAttribute( 'role', 'grid' );
			grid.setAttribute( 'aria-label', title );
			grid.classList.toggle( 'is-loading', st.loading );
			grid.setAttribute( 'aria-busy', st.loading ? 'true' : 'false' );

			var row = el( 'div', 'lu3g-bk__w-row lu3g-bk__w-wd' );
			row.setAttribute( 'role', 'row' );
			for ( var w = 0; w < 7; w++ ) {
				var wd = el( 'span', 'lu3g-bk__w-wdname', fmt( addDays( '2024-01-01', w ), { weekday: 'short' } ).replace( '.', '' ) );
				wd.setAttribute( 'role', 'columnheader' );
				wd.setAttribute( 'aria-label', fmt( addDays( '2024-01-01', w ), { weekday: 'long' } ) );
				row.appendChild( wd );
			}
			grid.appendChild( row );

			var ym = start.slice( 0, 7 );
			var offset = ( toDate( start ).getUTCDay() + 6 ) % 7; // lunedì = 0
			row = null;
			var cellIndex = 0;
			function newRow() {
				row = el( 'div', 'lu3g-bk__w-row' );
				row.setAttribute( 'role', 'row' );
				grid.appendChild( row );
			}
			newRow();
			for ( var e = 0; e < offset; e++ ) {
				var empty = el( 'span', 'lu3g-bk__w-empty' );
				empty.setAttribute( 'role', 'gridcell' );
				row.appendChild( empty );
				cellIndex++;
			}
			for ( var d = start; d.slice( 0, 7 ) === ym; d = addDays( d, 1 ) ) {
				if ( cellIndex && cellIndex % 7 === 0 ) {
					newRow();
				}
				var cell = el( 'span', 'lu3g-bk__w-cell' );
				cell.setAttribute( 'role', 'gridcell' );
				cell.appendChild( renderDay( d, step ) );
				row.appendChild( cell );
				cellIndex++;
			}
			return grid;
		}

		// due mesi affiancati quando la scheda è abbastanza larga, uno su telefono
		function monthsShown() {
			return root.clientWidth >= 700 ? 2 : 1;
		}

		function setHint( text ) {
			if ( view.hint ) {
				view.hint.textContent = text;
				view.hint.hidden = ! text;
			}
		}

		function renderDay( d, step ) {
			var b = btn( 'lu3g-bk__w-day' );
			b.setAttribute( 'data-date', d );
			var band = el( 'span', 'lu3g-bk__w-band' );
			var pv = el( 'span', 'lu3g-bk__w-pv' );
			var circle = el( 'span', 'lu3g-bk__w-circle' );
			circle.appendChild( el( 'span', 'lu3g-bk__w-num', String( parseInt( d.slice( 8 ), 10 ) ) ) );
			var price = st.prices && st.prices[ d ];
			var label = fmt( d, { weekday: 'long', day: 'numeric', month: 'long', year: 'numeric' } );
			var ok = clickable( d );
			var busy = isBusy( d );
			var checkout = busy && picking() === 'departure' && validCheckout( d );

			if ( price && ! busy && inWindow( d ) ) {
				var pText = money( price, currency, true );
				circle.appendChild( el( 'span', 'lu3g-bk__w-price', pText ) );
				label += ', ' + sf( T.perNight, pText );
			}
			if ( d < today || d > addDays( lastDay, 1 ) ) {
				b.classList.add( 'is-past' );
			} else if ( busy && ! checkout && d !== st.departure ) {
				b.classList.add( 'is-busy' );
				label += ', ' + T.unavailable;
			} else if ( checkout ) {
				label += ', ' + T.checkoutOnly;
			}
			if ( ! ok && ! b.classList.contains( 'is-busy' ) && ! b.classList.contains( 'is-past' ) ) {
				b.classList.add( 'is-off' );
			}
			if ( st.conflict[ d ] ) {
				b.classList.add( 'is-conflict' );
			}
			if ( d === today ) {
				b.classList.add( 'is-today' );
				label += ', ' + T.today;
			}
			var both = st.arrival && st.departure;
			if ( d === st.arrival ) {
				b.classList.add( 'is-start' );
				label += ', ' + T.selArrival;
			}
			if ( d === st.departure ) {
				b.classList.add( 'is-end' );
				label += ', ' + T.selDeparture;
			}
			if ( both && d >= st.arrival && d <= st.departure ) {
				b.classList.add( 'is-range' );
				if ( st.animRange && ! reducedMotion() ) {
					band.classList.add( 'is-anim' );
					band.style.animationDelay = Math.round( nightsBetween( st.arrival, d ) * step ) + 'ms';
				}
			}
			if ( st.pop === d && ! reducedMotion() ) {
				circle.classList.add( 'is-pop' );
			}
			b.appendChild( band );
			b.appendChild( pv );
			b.appendChild( circle );
			b.setAttribute( 'aria-label', label );
			b.setAttribute( 'aria-pressed', d === st.arrival || d === st.departure ? 'true' : 'false' );
			if ( ! ok ) {
				b.setAttribute( 'aria-disabled', 'true' );
			}
			b.tabIndex = -1;
			return b;
		}

		function moveMonth( n, focusDate ) {
			st.view = shiftMonth( st.view, n );
			renderCal( n );
			if ( focusDate ) {
				focusDay( focusDate );
			}
		}

		function focusDay( d ) {
			var t = view.cal && view.cal.querySelector( '[data-date="' + d + '"]' );
			if ( t ) {
				view.cal.querySelectorAll( '.lu3g-bk__w-day[tabindex="0"]' ).forEach( function ( x ) {
					x.tabIndex = -1;
				} );
				t.tabIndex = 0;
				t.focus();
			}
		}

		function preview( d ) {
			if ( ! view.cal ) {
				return;
			}
			var ok = d && picking() === 'departure' && validCheckout( d );
			view.cal.classList.toggle( 'is-previewing', !! ok );
			view.cal.querySelectorAll( '.lu3g-bk__w-day' ).forEach( function ( b ) {
				var x = b.getAttribute( 'data-date' );
				b.classList.toggle( 'is-preview', !! ok && x >= st.arrival && x <= d );
				b.classList.toggle( 'is-preview-end', !! ok && x === d );
			} );
		}

		function pick( d ) {
			if ( picking() === 'departure' && d > st.arrival && validCheckout( d ) ) {
				st.departure = d;
				st.animRange = true;
			} else if ( canArrive( d ) ) {
				st.arrival = d;
				st.departure = '';
			} else {
				return;
			}
			st.conflict = {};
			st.focus = d;
			st.pop = d;
			st.quote = null;
			st.quoteError = null;
			showError( '' );
			renderCal();
			focusDay( d );
			if ( st.departure ) {
				fetchQuote();
			}
		}

		function bindCal( cal ) {
			cal.addEventListener( 'click', function ( ev ) {
				var b = ev.target.closest( '.lu3g-bk__w-day' );
				if ( b && b.getAttribute( 'aria-disabled' ) !== 'true' ) {
					pick( b.getAttribute( 'data-date' ) );
				}
			} );
			cal.addEventListener( 'mouseover', function ( ev ) {
				var b = ev.target.closest( '.lu3g-bk__w-day' );
				preview( b ? b.getAttribute( 'data-date' ) : '' );
			} );
			cal.addEventListener( 'mouseleave', function () {
				preview( '' );
			} );
			cal.addEventListener( 'focusin', function ( ev ) {
				var b = ev.target.closest( '.lu3g-bk__w-day' );
				if ( b ) {
					preview( b.getAttribute( 'data-date' ) );
				}
			} );
			cal.addEventListener( 'keydown', function ( ev ) {
				var b = ev.target.closest( '.lu3g-bk__w-day' );
				if ( ! b ) {
					return;
				}
				var moves = { ArrowLeft: -1, ArrowRight: 1, ArrowUp: -7, ArrowDown: 7 };
				var cur = b.getAttribute( 'data-date' );
				var d;
				if ( ev.key in moves ) {
					d = addDays( cur, moves[ ev.key ] );
				} else if ( ev.key === 'Home' ) {
					d = addDays( cur, -( ( toDate( cur ).getUTCDay() + 6 ) % 7 ) );
				} else if ( ev.key === 'End' ) {
					d = addDays( cur, 6 - ( ( toDate( cur ).getUTCDay() + 6 ) % 7 ) );
				} else if ( ev.key === 'PageUp' || ev.key === 'PageDown' ) {
					var first = shiftMonth( cur, ev.key === 'PageUp' ? -1 : 1 );
					var last = addDays( shiftMonth( first, 1 ), -1 );
					d = first.slice( 0, 8 ) + cur.slice( 8 );
					if ( d > last ) {
						d = last; // 31 gennaio → 28/29 febbraio
					}
				} else {
					return;
				}
				ev.preventDefault();
				if ( d < today.slice( 0, 8 ) + '01' || d > addDays( lastDay, 1 ) ) {
					return;
				}
				st.focus = d;
				var shownEnd = shiftMonth( st.view, st.months || 1 );
				if ( d < st.view || d >= shownEnd ) {
					moveMonth( d > cur ? 1 : -1, d );
				} else {
					focusDay( d );
				}
			} );
		}

		function stateBox( ic, head, text, actions, note ) {
			var box = el( 'div', 'lu3g-bk__w-state' );
			box.setAttribute( 'role', 'status' );
			box.appendChild( icon( ic ) );
			box.appendChild( el( 'p', 'lu3g-bk__w-state-title', head ) );
			box.appendChild( el( 'p', 'lu3g-bk__w-state-text', text ) );
			var acts = el( 'div', 'lu3g-bk__w-state-actions' );
			actions.forEach( function ( a ) {
				if ( a ) {
					acts.appendChild( a );
				}
			} );
			box.appendChild( acts );
			if ( note ) {
				box.appendChild( el( 'p', 'lu3g-bk__w-admin', note ) );
			}
			return box;
		}
		function linkBtn( text, href ) {
			var a = el( 'a', 'lu3g-bk__w-ghost', text );
			a.href = href;
			return a;
		}

		/* --- Disponibilità e preventivo --- */

		function loadAvailability( attempt ) {
			st.loading = true;
			st.availError = false;
			if ( st.step === 0 ) {
				renderCal();
			}
			return api( '/disponibilita?dimora=' + encodeURIComponent( c.dimora ) + '&da=' + today + '&a=' + lastDay + '&t=' + Date.now() ).then( function ( d ) {
				st.busy = new Set( d.non_disponibili || [] );
				st.prices = d.prezzi && typeof d.prezzi === 'object' && Object.keys( d.prezzi ).length ? d.prezzi : null;
				st.minimum = d.minimo && typeof d.minimo === 'object' ? d.minimo : null;
				if ( d.minimo_base ) {
					var before = minBase();
					st.minBase = d.minimo_base;
					if ( st.step === 0 && before !== minBase() ) {
						setHead( false );
					}
				}
				st.loading = false;
				afterAvailability();
			} ).catch( function () {
				if ( ! attempt ) {
					setTimeout( function () {
						loadAvailability( 1 );
					}, 1500 );
					return;
				}
				st.loading = false;
				st.availError = true;
				if ( st.step === 0 ) {
					renderCal();
				}
			} );
		}

		function afterAvailability() {
			// date scelte prima (o riprese) diventate occupate nel frattempo
			if ( st.arrival && st.departure && ! rangeFree( st.arrival, st.departure ) ) {
				markConflict();
				return;
			}
			if ( st.step === 0 ) {
				setHead( false );
				renderCal();
			} else {
				updateFoot();
			}
		}

		function markConflict() {
			st.conflict = {};
			for ( var d = st.arrival; d && d < st.departure; d = addDays( d, 1 ) ) {
				st.conflict[ d ] = true;
			}
			st.view = st.arrival.slice( 0, 8 ) + '01';
			st.arrival = st.departure = st.focus = '';
			st.quote = st.quoteError = null;
			go( 0, { error: T.taken } );
		}

		var quoteTimer = null;
		function fetchQuote( delay ) {
			clearTimeout( quoteTimer );
			var seq = ++st.quoteSeq;
			st.quote = null;
			st.quoteError = null;
			updateFoot();
			if ( ! st.arrival || ! st.departure ) {
				return;
			}
			quoteTimer = setTimeout( function () {
				api( '/preventivo', { dimora: c.dimora, arrivo: st.arrival, partenza: st.departure, ospiti: st.guests } ).then( function ( q ) {
					if ( seq !== st.quoteSeq ) {
						return;
					}
					st.quote = q;
					if ( q.valuta ) {
						currency = q.valuta;
					}
					if ( q.metodi && q.metodi.length ) {
						if ( st.wantMethod && q.metodi.indexOf( st.wantMethod ) >= 0 ) {
							st.method = st.wantMethod;
						} else if ( q.metodi.indexOf( st.method ) < 0 ) {
							st.method = q.metodi[ 0 ];
						}
						st.wantMethod = '';
					}
					onQuote();
				} ).catch( function ( err ) {
					if ( seq !== st.quoteSeq ) {
						return;
					}
					if ( err.code === 'lu3g_occupato' ) {
						st.busy = null;
						loadAvailability( 1 ).then( function () {
							if ( st.arrival ) {
								markConflict();
							}
						} );
						return;
					}
					st.quoteError = err;
					if ( isPriceMissing( err ) ) {
						if ( st.step !== 0 ) {
							go( 0 );
						} else {
							renderCal();
						}
					} else {
						showError( friendly( err ) );
					}
					updateFoot();
				} );
			}, delay || 0 );
		}

		function onQuote() {
			updateFoot();
			if ( st.step === 3 ) {
				renderQuote();
			}
		}

		/* ========== Passo 2: ospiti ========== */

		function buildGuests( p ) {
			var wrap = el( 'div', 'lu3g-bk__w-guests' );
			var less = btn( 'lu3g-bk__w-step lu3g-bk__w-step--less', '−', T.lessGuest );
			var more = btn( 'lu3g-bk__w-step lu3g-bk__w-step--more', '+', T.moreGuest );
			var mid = el( 'div', 'lu3g-bk__w-count' );
			var num = el( 'span', 'lu3g-bk__w-count-n' );
			var unit = el( 'span', 'lu3g-bk__w-count-u' );
			mid.appendChild( num );
			mid.appendChild( unit );
			wrap.appendChild( less );
			wrap.appendChild( mid );
			wrap.appendChild( more );
			p.appendChild( wrap );
			var people = el( 'div', 'lu3g-bk__w-people' );
			people.setAttribute( 'aria-hidden', 'true' );
			p.appendChild( people );
			p.appendChild( el( 'p', 'lu3g-bk__w-max', sf( T.maxGuests, maxG ) ) );
			view = { less: less, more: more, num: num, unit: unit, people: people };
			less.addEventListener( 'click', function () {
				setGuests( st.guests - 1 );
			} );
			more.addEventListener( 'click', function () {
				setGuests( st.guests + 1 );
			} );
			renderGuests( false );
		}

		function renderGuests( animate ) {
			view.num.textContent = String( st.guests );
			view.unit.textContent = st.guests === 1 ? T.guest : T.guests;
			if ( animate && ! reducedMotion() ) {
				replay( view.num, 'is-in' );
			}
			view.less.disabled = st.guests <= 1;
			view.more.disabled = st.guests >= maxG;
			var have = view.people.children.length;
			while ( have > st.guests ) {
				view.people.removeChild( view.people.lastChild );
				have--;
			}
			while ( have < st.guests ) {
				var ic = icon( 'person' );
				if ( animate && ! reducedMotion() ) {
					ic.classList.add( 'is-pop' );
				}
				view.people.appendChild( ic );
				have++;
			}
		}

		function setGuests( n ) {
			n = Math.max( 1, Math.min( maxG, n ) );
			if ( n === st.guests ) {
				return;
			}
			st.guests = n;
			renderGuests( true );
			fetchQuote( 300 ); // il prezzo può dipendere dagli ospiti (tassa di soggiorno)
		}

		/* ========== Passo 3: dati ========== */

		function buildData( p ) {
			var form = el( 'form', 'lu3g-bk__w-form' );
			form.noValidate = true;
			var fields = [
				[ 'nome', T.firstName, 'text', 'given-name', true ],
				[ 'cognome', T.lastName, 'text', 'family-name', true ],
				[ 'email', T.email, 'email', 'email', true ],
				[ 'telefono', T.phone, 'tel', 'tel', false ],
				[ 'messaggio', T.message, 'textarea', 'off', false ]
			];
			var uid = 'lu3g-w' + c.dimora + '-';
			fields.forEach( function ( f ) {
				var wrap = el( 'div', 'lu3g-bk__w-field' + ( f[ 2 ] === 'textarea' ? ' lu3g-bk__w-field--wide' : '' ) );
				var input = el( f[ 2 ] === 'textarea' ? 'textarea' : 'input', 'lu3g-bk__w-input' );
				input.id = uid + f[ 0 ];
				input.name = f[ 0 ];
				if ( f[ 2 ] !== 'textarea' ) {
					input.type = f[ 2 ];
				} else {
					input.rows = 3;
				}
				input.setAttribute( 'autocomplete', f[ 3 ] );
				input.placeholder = ' ';
				input.value = st.data[ f[ 0 ] ];
				if ( f[ 4 ] ) {
					input.required = true;
					input.setAttribute( 'aria-required', 'true' );
				}
				var label = el( 'label', 'lu3g-bk__w-label' );
				label.htmlFor = input.id;
				label.appendChild( document.createTextNode( f[ 1 ] ) );
				if ( f[ 4 ] ) {
					var star = el( 'span', 'lu3g-bk__w-req', ' *' );
					star.setAttribute( 'aria-hidden', 'true' );
					label.appendChild( star );
					label.appendChild( el( 'span', 'lu3g-bk__sr', ' (' + T.required + ')' ) );
				}
				wrap.appendChild( input );
				wrap.appendChild( label );
				if ( f[ 0 ] === 'messaggio' ) {
					var help = el( 'p', 'lu3g-bk__w-help', T.messageHelp );
					help.id = uid + 'messaggio-help';
					input.setAttribute( 'aria-describedby', help.id );
					wrap.appendChild( help );
				}
				if ( f[ 0 ] === 'email' ) {
					var err = el( 'p', 'lu3g-bk__w-ferr', T.emailBad );
					err.id = uid + 'email-err';
					err.hidden = true;
					wrap.appendChild( err );
					view.emailErr = err;
					view.email = input;
					input.addEventListener( 'blur', function () {
						st.emailTouched = !! input.value.trim();
						checkEmail();
					} );
				}
				input.addEventListener( 'input', function () {
					st.data[ f[ 0 ] ] = input.value;
					if ( f[ 0 ] === 'email' && st.emailTouched ) {
						checkEmail();
					}
					updateFoot();
				} );
				form.appendChild( wrap );
			} );
			// campo trappola per i bot: nascosto a persone e screen reader
			var trap = el( 'div', 'lu3g-bk__trap' );
			trap.setAttribute( 'aria-hidden', 'true' );
			var ti = el( 'input' );
			ti.type = 'text';
			ti.name = 'sito_web';
			ti.tabIndex = -1;
			ti.autocomplete = 'off';
			trap.appendChild( ti );
			form.appendChild( trap );
			view.trap = ti;
			root.lu3gTrap = ti;
			form.addEventListener( 'submit', function ( ev ) {
				ev.preventDefault();
				if ( dataOk() ) {
					go( 3 );
				} else {
					st.emailTouched = true;
					checkEmail();
					var bad = Array.prototype.filter.call( form.querySelectorAll( 'input:required' ), function ( i ) {
						return ! i.value.trim() || i.classList.contains( 'is-invalid' );
					} )[ 0 ];
					if ( bad ) {
						bad.focus();
					}
				}
			} );
			// Invio in un campo = Continua
			var submit = el( 'button' );
			submit.type = 'submit';
			submit.hidden = true;
			submit.tabIndex = -1;
			form.appendChild( submit );
			p.appendChild( form );
			if ( st.emailTouched ) {
				checkEmail();
			}
		}

		function checkEmail() {
			if ( ! view.email ) {
				return;
			}
			var v = view.email.value.trim();
			var bad = st.emailTouched && !! v && ! validEmail( v );
			view.email.classList.toggle( 'is-invalid', bad );
			view.email.setAttribute( 'aria-invalid', bad ? 'true' : 'false' );
			view.emailErr.hidden = ! bad;
			if ( bad ) {
				view.email.setAttribute( 'aria-describedby', view.emailErr.id );
			} else {
				view.email.removeAttribute( 'aria-describedby' );
			}
		}

		/* ========== Passo 4: riepilogo e pagamento ========== */

		function buildReview( p ) {
			var rows = el( 'dl', 'lu3g-bk__w-review' );
			var n = nightsBetween( st.arrival, st.departure );
			var long = { weekday: 'short', day: 'numeric', month: 'short' };
			reviewRow( rows, T.rowDates, [ fmt( st.arrival, long ) + ' → ' + fmt( st.departure, Object.assign( { year: 'numeric' }, long ) ), plural( n, T.night, T.nights ) ], 0 );
			reviewRow( rows, T.rowGuests, plural( st.guests, T.guest, T.guests ), 1 );
			reviewRow( rows, T.rowHolder, [ st.data.nome.trim() + ' ' + st.data.cognome.trim(), st.data.email.trim() ], 2 );
			p.appendChild( rows );

			var quote = el( 'div', 'lu3g-bk__w-quote' );
			quote.setAttribute( 'aria-live', 'polite' );
			p.appendChild( quote );
			view.quote = quote;

			var active = ( st.quote && st.quote.metodi && st.quote.metodi.length ? st.quote.metodi : providers );
			if ( active.length > 1 ) {
				var fs = el( 'fieldset', 'lu3g-bk__w-methods' );
				fs.appendChild( el( 'legend', 'lu3g-bk__w-legend', T.method ) );
				active.forEach( function ( m ) {
					var lab = el( 'label', 'lu3g-bk__w-method' );
					var r = el( 'input' );
					r.type = 'radio';
					r.name = 'lu3g-w-metodo-' + c.dimora;
					r.value = m;
					r.checked = st.method === m;
					r.addEventListener( 'change', function () {
						st.method = m;
						updateFoot();
					} );
					lab.appendChild( r );
					lab.appendChild( el( 'span', 'lu3g-bk__w-method-t', m === 'paypal' ? T.methodPaypal : T.methodStripe ) );
					fs.appendChild( lab );
				} );
				p.appendChild( fs );
			}

			var priv = el( 'label', 'lu3g-bk__w-check' );
			var cb = el( 'input' );
			cb.type = 'checkbox';
			cb.checked = st.privacy;
			cb.required = true;
			cb.addEventListener( 'change', function () {
				st.privacy = cb.checked;
				updateFoot();
			} );
			var box = el( 'span', 'lu3g-bk__w-box' );
			box.appendChild( icon( 'check' ) );
			var txt = el( 'span', 'lu3g-bk__w-check-t' );
			var parts = String( T.privacy ).split( '%s' );
			txt.appendChild( document.createTextNode( parts[ 0 ] ) );
			if ( c.privacy ) {
				var a = el( 'a', '', T.privacyLink );
				a.href = c.privacy;
				a.target = '_blank';
				a.rel = 'noopener';
				txt.appendChild( a );
			} else {
				txt.appendChild( document.createTextNode( T.privacyLink ) );
			}
			txt.appendChild( document.createTextNode( ( parts[ 1 ] || '' ) + ' *' ) );
			priv.appendChild( cb );
			priv.appendChild( box );
			priv.appendChild( txt );
			p.appendChild( priv );

			if ( c.preview ) {
				p.appendChild( el( 'p', 'lu3g-bk__w-notice', T.previewNote ) );
			}
			if ( st.notice ) {
				var nt = el( 'p', 'lu3g-bk__w-notice', st.notice );
				nt.setAttribute( 'role', 'status' );
				p.appendChild( nt );
				st.notice = '';
			}
			renderQuote();
			if ( ! st.quote && ! st.quoteError ) {
				fetchQuote();
			}
		}

		function reviewRow( dl, k, v, stepIdx ) {
			var row = el( 'div', 'lu3g-bk__w-rrow' );
			row.appendChild( el( 'dt', 'lu3g-bk__w-rk', k ) );
			var val = el( 'dd', 'lu3g-bk__w-rv' );
			// la seconda riga (notti, email) va a capo e resta più leggera
			( Array.isArray( v ) ? v : [ v ] ).forEach( function ( line, i ) {
				val.appendChild( el( 'span', i ? 'lu3g-bk__w-rv-sub' : 'lu3g-bk__w-rv-main', line ) );
			} );
			row.appendChild( val );
			var dd = el( 'dd', 'lu3g-bk__w-redit' );
			var e = btn( 'lu3g-bk__w-link', T.edit, sf( T.editLabel, k ) );
			e.addEventListener( 'click', function () {
				go( stepIdx );
			} );
			dd.appendChild( e );
			row.appendChild( dd );
			dl.appendChild( row );
		}

		function renderQuote() {
			var box = view.quote;
			if ( ! box ) {
				return;
			}
			box.innerHTML = '';
			var q = st.quote;
			if ( ! q ) {
				box.appendChild( el( 'p', 'lu3g-bk__w-calc', T.calculating ) );
				return;
			}
			function line( label, value, cls ) {
				var r = el( 'div', 'lu3g-bk__w-qrow' + ( cls ? ' ' + cls : '' ) );
				r.appendChild( el( 'span', '', label ) );
				r.appendChild( el( 'span', 'lu3g-bk__w-qv', value ) );
				box.appendChild( r );
				return r;
			}
			line( sf( T.stay, plural( q.notti, T.night, T.nights ) ), q.soggiorno );
			if ( q.tassa ) {
				line( T.tax, q.tassa );
			}
			if ( q.tassa_in_loco ) {
				line( T.taxOnsite, q.tassa_in_loco, 'is-muted' );
			}
			var tot = el( 'div', 'lu3g-bk__w-total' );
			tot.appendChild( el( 'span', 'lu3g-bk__w-total-k', T.total ) );
			var tv = el( 'span', 'lu3g-bk__w-total-v', q.totale );
			tot.appendChild( tv );
			box.appendChild( tot );
			var cents = q.centesimi && q.centesimi.totale;
			if ( cents && st.lastTotal !== cents ) {
				countUp( tv, st.lastTotal || 0, cents, q.totale );
				st.lastTotal = cents;
			}
			if ( q.saldo ) {
				line( T.dueNow, q.da_pagare_ora, 'is-due' );
				line( T.balance, q.saldo, 'is-muted' );
			}
		}

		/** Conteggio animato del totale; alla fine mostra sempre il testo esatto del server. */
		function countUp( node, from, to, finalText ) {
			if ( reducedMotion() || ! window.requestAnimationFrame || from === to ) {
				node.textContent = finalText;
				return;
			}
			var t0 = null;
			var dur = 650;
			node.setAttribute( 'aria-hidden', 'true' );
			var sr = el( 'span', 'lu3g-bk__sr', finalText );
			node.parentNode.appendChild( sr );
			function frame( ts ) {
				if ( t0 === null ) {
					t0 = ts;
				}
				var k = Math.min( 1, ( ts - t0 ) / dur );
				var e = 1 - Math.pow( 1 - k, 3 );
				if ( k < 1 ) {
					node.textContent = money( Math.round( from + ( to - from ) * e ), currency );
					window.requestAnimationFrame( frame );
				} else {
					node.textContent = finalText;
					node.removeAttribute( 'aria-hidden' );
					if ( sr.parentNode ) {
						sr.parentNode.removeChild( sr );
					}
				}
			}
			window.requestAnimationFrame( frame );
		}

		function saveForResume() {
			store.save( c.dimora, {
				t: Date.now(),
				arrival: st.arrival,
				departure: st.departure,
				guests: st.guests,
				data: st.data,
				method: st.method
			} );
		}

		function pay() {
			if ( st.submitting || ! stepValid( 3 ) ) {
				return;
			}
			st.submitting = true;
			showError( '' );
			updateFoot();
			var payload = {
				dimora: c.dimora,
				arrivo: st.arrival,
				partenza: st.departure,
				ospiti: st.guests,
				nome: st.data.nome.trim(),
				cognome: st.data.cognome.trim(),
				email: st.data.email.trim(),
				telefono: st.data.telefono.trim(),
				messaggio: st.data.messaggio.trim(),
				privacy: 1,
				metodo: st.method,
				nonce: cfg.nonce,
				sito_web: root.lu3gTrap ? root.lu3gTrap.value : ''
			};
			if ( test && test.on() ) {
				payload.prova = 1;
			}
			if ( window.lu3gTrack ) {
				window.lu3gTrack( 'begin_checkout', {
					dimora: c.dimora,
					nome: c.title,
					valore: st.quote && st.quote.centesimi ? st.quote.centesimi.totale / 100 : 0,
					notti: st.quote ? st.quote.notti : 1,
					ospiti: st.guests,
					arrivo: st.arrival,
					partenza: st.departure,
					prova: !! payload.prova
				} );
			}
			saveForResume();
			api( '/prenota', payload ).then( function ( r ) {
				if ( window.lu3gHold && r.token && ! payload.prova ) {
					window.lu3gHold.save( r.token );
				}
				if ( r.client_secret ) {
					st.submitting = false;
					openPayment( r );
					return;
				}
				if ( r.redirect ) {
					window.location.href = r.redirect; // PayPal: i dati restano salvati per l'eventuale ritorno
					return;
				}
				throw { code: '' };
			} ).catch( function ( err ) {
				st.submitting = false;
				if ( err.code === 'lu3g_occupato' || err.status === 409 ) {
					st.busy = null;
					loadAvailability( 1 ).then( function () {
						if ( st.arrival ) {
							markConflict();
						}
					} );
					return;
				}
				showError( friendly( err ) );
				updateFoot();
			} );
		}

		/* --- Pagamento Stripe dentro la scheda --- */

		function openPayment( r ) {
			st.paying = true;
			var p = el( 'div', 'lu3g-bk__w-pane lu3g-bk__w-paybox' );
			var line = el( 'p', 'lu3g-bk__w-payline', ( c.title || '' ) + ' · ' + summaryText() );
			var frame = el( 'div', 'lu3g-bk__w-payframe' );
			var loading = el( 'p', 'lu3g-bk__w-calc', T.wait );
			frame.appendChild( loading );
			p.appendChild( line );
			p.appendChild( frame );
			body.replaceChild( p, pane );
			pane = p;
			if ( ! reducedMotion() ) {
				p.classList.add( 'is-in-next' );
			}
			var cancel = btn( 'lu3g-bk__w-back' );
			cancel.appendChild( icon( 'back' ) );
			cancel.appendChild( el( 'span', '', T.back ) );
			foot.insertBefore( cancel, status );
			var payment = { token: r.token, checkout: null, timer: null, cancel: cancel };
			st.payment = payment;
			var until = new Date( ( r.expires || 0 ) * 1000 );
			function tick() {
				if ( r.expires && Date.now() >= until.getTime() ) {
					closePayment( T.payExpired, false );
					return;
				}
				st.payUntilText = r.expires ? sf( T.payUntil, until.toLocaleTimeString( LOCALE, { hour: '2-digit', minute: '2-digit' } ) ) : '';
				updateFoot();
			}
			tick();
			payment.timer = setInterval( tick, 15000 );
			cancel.addEventListener( 'click', function () {
				cancel.disabled = true;
				api( '/annulla', { token: payment.token, nonce: cfg.nonce } ).catch( function () {} ).then( function () {
					closePayment( T.payCancelled, true );
				} );
			} );
			cancel.focus();
			loadStripe().then( function ( Stripe ) {
				return Stripe( r.publishable_key ).initEmbeddedCheckout( {
					fetchClientSecret: function () {
						return Promise.resolve( r.client_secret );
					}
				} );
			} ).then( function ( checkout ) {
				if ( st.payment !== payment ) {
					checkout.destroy();
					return;
				}
				payment.checkout = checkout;
				frame.innerHTML = '';
				checkout.mount( frame );
			} ).catch( function () {
				if ( st.payment === payment ) {
					frame.innerHTML = '';
					showError( T.payLoadError );
				}
			} );
		}

		function closePayment( message, keep ) {
			var payment = st.payment;
			if ( payment ) {
				if ( window.lu3gHold ) {
					window.lu3gHold.clear( payment.token );
				}
				clearInterval( payment.timer );
				if ( payment.checkout ) {
					try {
						payment.checkout.destroy();
					} catch ( e ) {}
				}
				if ( payment.cancel.parentNode ) {
					payment.cancel.parentNode.removeChild( payment.cancel );
				}
			}
			st.payment = null;
			st.paying = false;
			st.payUntilText = '';
			st.busy = null;
			loadAvailability( 1 ); // le date sono state rilasciate: rileggo il calendario
			if ( keep ) {
				st.notice = message;
				go( 3, { animate: true } );
			} else {
				st.notice = '';
				go( 3, { error: message } );
			}
		}

		/* --- Avvio --- */

		if ( st.resume ) {
			var saved = store.load( c.dimora );
			if ( saved && saved.arrival && saved.departure && saved.arrival >= today ) {
				st.arrival = saved.arrival;
				st.departure = saved.departure;
				st.guests = Math.max( 1, Math.min( maxG, parseInt( saved.guests, 10 ) || 1 ) );
				Object.keys( st.data ).forEach( function ( k ) {
					st.data[ k ] = ( saved.data && saved.data[ k ] ) || '';
				} );
				if ( saved.method && providers.indexOf( saved.method ) >= 0 ) {
					st.method = saved.method;
				} else if ( saved.method ) {
					st.wantMethod = saved.method; // lo confermo quando il preventivo elenca i metodi attivi
				}
				st.view = st.arrival.slice( 0, 8 ) + '01';
				st.maxStep = 3;
				st.notice = T.payCancelled;
			} else {
				st.resume = false;
			}
		}

		if ( st.resume && dataOk() ) {
			go( 3, { animate: false, focus: false } );
			fetchQuote();
			setTimeout( function () {
				shell.scrollIntoView( { behavior: 'auto', block: 'start' } );
				title.focus( { preventScroll: true } );
			}, 50 );
		} else {
			go( 0, { animate: false, focus: false } );
		}
		loadAvailability( 0 );
		document.addEventListener( 'lu3g:hold-released', function () {
			if ( ! st.payment ) {
				loadAvailability( 1 ); // il blocco lasciato da un pagamento interrotto è stato liberato
			}
		} );
	}

	function boot() {
		document.querySelectorAll( '.lu3g-bk--wizard[data-config]' ).forEach( function ( r ) {
			if ( ! r.lu3gWizard ) {
				r.lu3gWizard = true;
				initWizard( r );
			}
		} );
	}
	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', boot );
	} else {
		boot();
	}
}() );
