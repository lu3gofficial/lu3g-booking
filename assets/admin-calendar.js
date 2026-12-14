/* LU3G Booking – calendario del pannello: scelta delle notti da bloccare (0.6.0) e per prezzi e soggiorno (0.8.0) */
( function () {
	'use strict';
	var cal = document.querySelector( '.lu3g-cal' );
	var form = document.querySelector( '.lu3g-cal-form' );
	var prices = document.querySelector( '.lu3g-cal-prices' ); // "Prezzi e soggiorno" (0.8.0): riceve le stesse date
	if ( ! cal || ! form ) {
		return;
	}
	var actions = document.querySelector( '.lu3g-cal-actions' );
	// Schede "Blocca date" / "Prezzi e soggiorno" (0.9.1): un riquadro solo, le date scelte valgono per entrambe
	var tabs = Array.prototype.slice.call( document.querySelectorAll( '.lu3g-seg [data-tab]' ) );
	function showTab( name ) {
		tabs.forEach( function ( t ) {
			t.setAttribute( 'aria-selected', t.dataset.tab === name ? 'true' : 'false' );
		} );
		document.querySelectorAll( '.lu3g-cal-actions [data-pane]' ).forEach( function ( p ) {
			p.hidden = p.dataset.pane !== name;
		} );
	}
	if ( actions && tabs.length ) {
		actions.classList.add( 'has-tabs' );
		tabs.forEach( function ( t ) {
			t.addEventListener( 'click', function () {
				showTab( t.dataset.tab );
			} );
		} );
		showTab( '#prezzi' === window.location.hash ? 'prezzi' : 'blocca' );
	}
	var first = form.querySelector( '[name="prima"]' );
	var last = form.querySelector( '[name="ultima"]' );
	var summary = document.querySelector( '.lu3g-cal-summary' ); // unico per le due schede (0.9.1)
	var days = Array.prototype.slice.call( cal.querySelectorAll( '.lu3g-cal-day' ) );
	var start = null;
	var fmt = new Intl.DateTimeFormat( document.documentElement.lang || 'it', { day: 'numeric', month: 'long', timeZone: 'UTC' } );

	function d( s ) {
		return new Date( s + 'T00:00:00Z' );
	}
	function label( s ) {
		return fmt.format( d( s ) );
	}
	function nightsBetween( a, b ) {
		return Math.round( ( d( b ) - d( a ) ) / 86400000 ) + 1;
	}
	function addDay( s ) {
		var x = d( s );
		x.setUTCDate( x.getUTCDate() + 1 );
		return x.toISOString().slice( 0, 10 );
	}
	function busyIn( a, b ) {
		// notti occupate visibili nel calendario tra a e b
		return days.filter( function ( el ) {
			var s = el.dataset.date;
			return s >= a && s <= b && ! el.classList.contains( 'is-free' );
		} );
	}
	function paint() {
		var a = first.value;
		var b = last.value;
		if ( prices ) {
			prices.querySelector( '[name="prima"]' ).value = a;
			prices.querySelector( '[name="ultima"]' ).value = b;
		}
		// "Inserisci come prenotazione" (0.10.0): porta le notti scelte nel modulo della nuova prenotazione
		var asb = document.querySelector( '.lu3g-cal-asbooking' );
		if ( asb ) {
			var u = new URL( asb.href, window.location.href );
			u.searchParams.delete( 'arrivo' );
			u.searchParams.delete( 'partenza' );
			if ( a && b && b >= a ) {
				u.searchParams.set( 'arrivo', a );
				u.searchParams.set( 'partenza', addDay( b ) );
			}
			asb.href = u.toString();
		}
		days.forEach( function ( el ) {
			var s = el.dataset.date;
			var on = a && b && s >= a && s <= b;
			el.classList.toggle( 'is-sel', !! on || ( ! b && s === a ) );
			el.classList.toggle( 'is-sel-edge', s === a || s === b );
		} );
		summary.classList.remove( 'is-error' );
		if ( a && b && b >= a ) {
			var n = nightsBetween( a, b );
			if ( busyIn( a, b ).length ) {
				summary.classList.add( 'is-error' );
				summary.textContent = 'Nel periodo ci sono notti già occupate o bloccate: scegli solo notti libere.';
				return;
			}
			summary.textContent = n + ( 1 === n ? ' notte' : ' notti' ) + ': dal ' + label( a ) + ' al ' + label( b ) + ' (libere di nuovo dal ' + label( addDay( b ) ) + ').';
		} else if ( a && ! b ) {
			summary.textContent = 'Prima notte: ' + label( a ) + '. Ora clicca l\'ultima notte.';
		} else if ( a && b && b < a ) {
			summary.classList.add( 'is-error' );
			summary.textContent = 'L\'ultima notte deve venire dopo la prima.';
		} else {
			summary.textContent = '';
		}
	}

	cal.addEventListener( 'click', function ( e ) {
		var el = e.target.closest( '.lu3g-cal-day' );
		if ( ! el || el.disabled ) {
			return;
		}
		var ref = el.dataset.ref;
		if ( ref !== '' ) {
			// prenotazione o blocco: evidenzia la riga nell'elenco
			var row = document.getElementById( 'lu3g-cal-b' + ref );
			if ( row ) {
				row.scrollIntoView( { behavior: 'smooth', block: 'center' } );
				row.classList.add( 'is-hl' );
				setTimeout( function () {
					row.classList.remove( 'is-hl' );
				}, 1600 );
			}
			return;
		}
		if ( ! el.classList.contains( 'is-free' ) ) {
			return;
		}
		var s = el.dataset.date;
		if ( null === start || ( first.value && last.value ) || s < start ) {
			start = s;
			first.value = s;
			last.value = '';
		} else {
			last.value = s;
			start = null;
			paint();
			// su telefono e tablet il modulo è sotto il calendario: lo porta in vista con il riepilogo
			if ( window.matchMedia( '(max-width: 1099px)' ).matches ) {
				( actions || form ).scrollIntoView( { behavior: 'smooth', block: 'start' } );
			}
			return;
		}
		paint();
	} );

	[ first, last ].forEach( function ( input ) {
		input.addEventListener( 'change', function () {
			if ( first.value && ( ! last.value || last.value < first.value ) && input === first ) {
				last.min = first.value;
			}
			start = last.value ? null : first.value || null;
			paint();
		} );
	} );

	form.addEventListener( 'submit', function ( e ) {
		if ( summary.classList.contains( 'is-error' ) ) {
			e.preventDefault();
		}
	} );
} )();
