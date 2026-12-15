/* LU3G Booking – selettore di date del pannello e della dashboard (0.10.2).
 * Sostituisce il calendario del browser (che non si può personalizzare) con uno nello stile del pannello.
 * Il campo <input type="date"> resta nel modulo (nome, valore, required, min) ma non si vede: al suo posto
 * c'è un pulsante con la data scritta per esteso che apre il calendario (sotto il campo su computer,
 * dal basso su telefono).
 *
 * Attributi facoltativi sul campo:
 *   data-dp="start|end|last"   inizio, partenza (giorno dopo l'ultima notte) o ultima notte di un periodo
 *   data-dp-pair="nome"        il campo che fa coppia nello stesso modulo, per evidenziare il periodo
 * Notti occupate: input.lu3gBusy = Set di 'Y-m-d' (le notti), poi input.lu3gDpRefresh().
 */
( function () {
	'use strict';
	var lang = document.documentElement.lang || 'it';
	var fmtLong = new Intl.DateTimeFormat( lang, { weekday: 'short', day: 'numeric', month: 'short', year: 'numeric', timeZone: 'UTC' } );
	var fmtMonth = new Intl.DateTimeFormat( lang, { month: 'long', year: 'numeric', timeZone: 'UTC' } );
	var WD = [ 'L', 'M', 'M', 'G', 'V', 'S', 'D' ];
	var desc = Object.getOwnPropertyDescriptor( HTMLInputElement.prototype, 'value' );
	var open = null; // istanza aperta

	function d( s ) {
		return new Date( s + 'T00:00:00Z' );
	}
	function ymd( x ) {
		return x.toISOString().slice( 0, 10 );
	}
	function add( s, n ) {
		var x = d( s );
		x.setUTCDate( x.getUTCDate() + n );
		return ymd( x );
	}
	function today() {
		var n = new Date();
		return ymd( new Date( Date.UTC( n.getFullYear(), n.getMonth(), n.getDate() ) ) );
	}
	function cap( s ) {
		return s.charAt( 0 ).toUpperCase() + s.slice( 1 );
	}

	function enhance( input ) {
		if ( input.lu3gDp ) {
			return;
		}
		var role = input.dataset.dp || '';
		var form = input.form || document;
		var pair = input.dataset.dpPair ? form.querySelector( '[name="' + input.dataset.dpPair + '"]' ) : null;
		var wrap = document.createElement( 'span' );
		wrap.className = 'lu3g-dp';
		input.parentNode.insertBefore( wrap, input );
		wrap.appendChild( input );
		input.classList.add( 'lu3g-dp__native' );
		input.tabIndex = -1;
		input.setAttribute( 'aria-hidden', 'true' );

		var btn = document.createElement( 'button' );
		btn.type = 'button';
		btn.className = 'lu3g-dp__field';
		btn.setAttribute( 'aria-haspopup', 'dialog' );
		wrap.appendChild( btn );

		var pop = document.createElement( 'div' );
		pop.className = 'lu3g-dp__pop';
		pop.setAttribute( 'role', 'dialog' );
		pop.hidden = true;
		wrap.appendChild( pop );

		var view = null; // primo giorno del mese mostrato

		function label() {
			var v = desc.get.call( input );
			btn.textContent = v ? cap( fmtLong.format( d( v ) ) ) : 'Scegli la data';
			btn.classList.toggle( 'is-empty', ! v );
		}

		// le altre parti del pannello scrivono input.value direttamente: anche così il pulsante si aggiorna
		Object.defineProperty( input, 'value', {
			configurable: true,
			get: function () {
				return desc.get.call( input );
			},
			set: function ( v ) {
				desc.set.call( input, v );
				label();
				if ( ! pop.hidden ) {
					render();
				}
			},
		} );

		function blocked( s ) {
			var min = input.min;
			var max = input.max;
			if ( ( min && s < min ) || ( max && s > max ) ) {
				return true;
			}
			var busy = input.lu3gBusy;
			if ( ! busy || ! busy.size ) {
				return false;
			}
			if ( role === 'end' ) {
				// partenza: tutte le notti dall'arrivo al giorno prima devono essere libere
				var start = pair && pair.value;
				if ( ! start || s <= start ) {
					return false;
				}
				for ( var x = start; x < s; x = add( x, 1 ) ) {
					if ( busy.has( x ) ) {
						return true;
					}
				}
				return false;
			}
			return busy.has( s );
		}

		function range() {
			var a = role === 'start' ? input.value : pair && pair.value;
			var b = role === 'start' ? pair && pair.value : input.value;
			if ( ! a || ! b || b < a ) {
				return null;
			}
			return { a: a, b: b };
		}

		function render() {
			var first = view;
			var t = today();
			var lead = ( d( first ).getUTCDay() + 6 ) % 7;
			var last = ymd( new Date( Date.UTC( d( first ).getUTCFullYear(), d( first ).getUTCMonth() + 1, 0 ) ) );
			var r = range();
			var v = input.value;
			var html = '<div class="lu3g-dp__head"><button type="button" class="lu3g-dp__nav" data-nav="-1" aria-label="Mese precedente">‹</button>' +
				'<strong>' + cap( fmtMonth.format( d( first ) ) ) + '</strong>' +
				'<button type="button" class="lu3g-dp__nav" data-nav="1" aria-label="Mese successivo">›</button></div><div class="lu3g-dp__grid">';
			WD.forEach( function ( w ) {
				html += '<b>' + w + '</b>';
			} );
			for ( var i = 0; i < lead; i++ ) {
				html += '<span></span>';
			}
			for ( var s = first; s <= last; s = add( s, 1 ) ) {
				var cls = [ 'lu3g-dp__day' ];
				var off = blocked( s );
				// per la partenza conta solo se attraversa una notte occupata: il giorno di partenza può esserlo
				if ( input.lu3gBusy && input.lu3gBusy.has( s ) && ( role !== 'end' || off ) ) {
					cls.push( 'is-busy' );
				}
				if ( s === t ) {
					cls.push( 'is-today' );
				}
				if ( r && s >= r.a && s <= r.b ) {
					cls.push( 'is-range' );
					if ( s === r.a ) {
						cls.push( 'is-a' );
					}
					if ( s === r.b ) {
						cls.push( 'is-b' );
					}
				}
				if ( s === v ) {
					cls.push( 'is-sel' );
				}
				html += '<button type="button" class="' + cls.join( ' ' ) + '" data-d="' + s + '"' + ( off ? ' disabled' : '' ) + ( s === v ? ' aria-pressed="true"' : '' ) + '>' + d( s ).getUTCDate() + '</button>';
			}
			html += '</div><div class="lu3g-dp__foot">';
			if ( input.lu3gBusy && input.lu3gBusy.size ) {
				html += '<span class="lu3g-dp__legend"><i></i>occupata</span>';
			}
			html += '<button type="button" class="lu3g-dp__link" data-act="today">Oggi</button><button type="button" class="lu3g-dp__link" data-act="close">Chiudi</button></div>';
			pop.innerHTML = html;
		}

		function show() {
			if ( open && open !== api ) {
				open.hide();
			}
			var base = input.value || ( pair && pair.value && role !== 'start' ? pair.value : '' ) || ( input.min && input.min > today() ? input.min : today() );
			view = base.slice( 0, 8 ) + '01';
			render();
			pop.hidden = false;
			wrap.classList.add( 'is-open' );
			btn.setAttribute( 'aria-expanded', 'true' );
			document.documentElement.classList.toggle( 'lu3g-dp-sheet', window.matchMedia( '(max-width: 600px)' ).matches );
			open = api;
			var sel = pop.querySelector( '.is-sel' ) || pop.querySelector( '.lu3g-dp__day:not([disabled])' );
			if ( sel ) {
				sel.focus( { preventScroll: true } );
			}
		}

		function hide() {
			pop.hidden = true;
			wrap.classList.remove( 'is-open' );
			btn.setAttribute( 'aria-expanded', 'false' );
			document.documentElement.classList.remove( 'lu3g-dp-sheet' );
			if ( open === api ) {
				open = null;
			}
		}

		function pick( s ) {
			input.value = s;
			input.dispatchEvent( new Event( 'input', { bubbles: true } ) );
			input.dispatchEvent( new Event( 'change', { bubbles: true } ) );
			hide();
			// un arrivo dopo la partenza (o dopo l'ultima notte) cancella l'altra data
			if ( role === 'start' && pair && pair.value && ( pair.dataset.dp === 'end' ? pair.value <= s : pair.value < s ) ) {
				pair.value = '';
				pair.dispatchEvent( new Event( 'change', { bubbles: true } ) );
			}
			// scelto l'arrivo, si passa subito alla partenza
			if ( role === 'start' && pair && pair.lu3gDp && ! pair.value ) {
				setTimeout( function () {
					pair.lu3gDp.show();
				}, 0 );
			} else {
				btn.focus();
			}
		}

		pop.addEventListener( 'click', function ( e ) {
			var nav = e.target.closest( '[data-nav]' );
			if ( nav ) {
				var x = d( view );
				x.setUTCMonth( x.getUTCMonth() + parseInt( nav.dataset.nav, 10 ) );
				view = ymd( x );
				render();
				return;
			}
			var act = e.target.closest( '[data-act]' );
			if ( act ) {
				if ( act.dataset.act === 'close' ) {
					hide();
					btn.focus();
				} else {
					view = today().slice( 0, 8 ) + '01';
					render();
				}
				return;
			}
			var day = e.target.closest( '.lu3g-dp__day' );
			if ( day && ! day.disabled ) {
				pick( day.dataset.d );
			}
		} );

		pop.addEventListener( 'keydown', function ( e ) {
			if ( e.key === 'Escape' ) {
				hide();
				btn.focus();
				return;
			}
			var cur = document.activeElement;
			var step = { ArrowLeft: -1, ArrowRight: 1, ArrowUp: -7, ArrowDown: 7 }[ e.key ];
			if ( step && cur && cur.dataset && cur.dataset.d ) {
				e.preventDefault();
				var next = add( cur.dataset.d, step );
				if ( next.slice( 0, 7 ) !== view.slice( 0, 7 ) ) {
					view = next.slice( 0, 8 ) + '01';
					render();
				}
				var el = pop.querySelector( '[data-d="' + next + '"]' );
				if ( el ) {
					el.focus();
				}
			}
		} );

		btn.addEventListener( 'click', function () {
			if ( pop.hidden ) {
				show();
			} else {
				hide();
			}
		} );

		// il browser segnala il campo obbligatorio vuoto: si apre il calendario
		input.addEventListener( 'invalid', function () {
			show();
		} );

		// toccando l'etichetta ("Arrivo") si apre il calendario, non il campo nascosto
		var lab = input.closest( 'label' );
		if ( lab ) {
			lab.addEventListener( 'click', function ( e ) {
				if ( e.target.closest( 'button' ) ) {
					return;
				}
				e.preventDefault();
				if ( ! wrap.contains( e.target ) && pop.hidden ) {
					show();
				}
			} );
		}

		var api = {
			show: show,
			hide: hide,
			wrap: wrap,
			lab: lab,
		};
		input.lu3gDp = api;
		input.lu3gDpRefresh = function () {
			label();
			if ( ! pop.hidden ) {
				render();
			}
		};
		label();
	}

	document.addEventListener( 'click', function ( e ) {
		// il clic su una freccia o su "Oggi" ridisegna il mese: il pulsante cliccato non è più nella pagina,
		// ma il clic era dentro il calendario e non lo deve chiudere
		if ( ! e.target.isConnected ) {
			return;
		}
		if ( open && ! open.wrap.contains( e.target ) && ! ( open.lab && open.lab.contains( e.target ) ) ) {
			open.hide();
		}
	} );

	function boot() {
		document.querySelectorAll( '.lu3g-admin input[type="date"]' ).forEach( enhance );
	}
	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', boot );
	} else {
		boot();
	}
	window.lu3gDatepicker = { enhance: enhance };
} )();
