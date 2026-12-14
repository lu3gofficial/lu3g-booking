/* LU3G Booking – "Nuova prenotazione" inserita a mano (0.10.0): controlla le date e propone il prezzo del listino */
( function () {
	'use strict';
	var form = document.querySelector( '.lu3g-new' );
	if ( ! form ) {
		return;
	}
	var f = function ( n ) {
		return form.querySelector( '[name="' + n + '"]' );
	};
	var unit = f( 'alloggio' );
	var arr = f( 'arrivo' );
	var dep = f( 'partenza' );
	var guests = f( 'ospiti' );
	var total = f( 'totale' );
	var email = f( 'email' );
	var send = f( 'invia' );
	var check = form.querySelector( '.lu3g-new__check' );
	var timer = null;
	var seq = 0;

	function addDay( s ) {
		var x = new Date( s + 'T00:00:00Z' );
		x.setUTCDate( x.getUTCDate() + 1 );
		return x.toISOString().slice( 0, 10 );
	}

	function say( text, tone ) {
		check.textContent = text;
		check.className = 'lu3g-new__check' + ( tone ? ' is-' + tone : '' );
	}

	function refresh() {
		if ( arr.value ) {
			dep.min = addDay( arr.value );
			if ( dep.value && dep.value <= arr.value ) {
				dep.value = '';
			}
		}
		if ( ! unit.value || ! arr.value || ! dep.value ) {
			say( '', '' );
			return;
		}
		var mine = ++seq;
		say( 'Controllo le date in Beds24…', 'wait' );
		var url = new URL( form.dataset.rest, window.location.href );
		url.searchParams.set( 'alloggio', unit.value );
		url.searchParams.set( 'arrivo', arr.value );
		url.searchParams.set( 'partenza', dep.value );
		url.searchParams.set( 'ospiti', guests.value || '1' );
		fetch( url.toString(), { credentials: 'same-origin', headers: { 'X-WP-Nonce': form.dataset.nonce } } )
			.then( function ( r ) {
				return r.json();
			} )
			.then( function ( d ) {
				if ( mine !== seq ) {
					return; // nel frattempo le date sono cambiate
				}
				if ( ! d || ! d.ok ) {
					say( '', '' );
					return;
				}
				var nights = d.notti + ( 1 === d.notti ? ' notte' : ' notti' );
				total.placeholder = d.totale || 'scrivi il totale';
				if ( d.errore ) {
					say( nights + '. Non riesco a controllare la disponibilità: ' + d.errore, 'warn' );
				} else if ( d.occupate && d.occupate.length ) {
					say( nights + '. Non sono libere: ' + d.occupate.slice( 0, 6 ).join( ', ' ) + ( d.occupate.length > 6 ? '…' : '' ) + '. Scegli altre date.', 'error' );
				} else {
					say( nights + ', date libere.' + ( d.listino ? ' Prezzo del listino: ' + d.listino + '.' : ' Prezzo del listino non disponibile: scrivi il totale.' ), 'ok' );
				}
			} )
			.catch( function () {
				if ( mine === seq ) {
					say( '', '' );
				}
			} );
	}

	// notti già occupate dell'alloggio, segnate nel calendario delle date (0.10.2)
	var busySeq = 0;
	function loadBusy() {
		if ( ! form.dataset.avail || ! unit.value ) {
			return;
		}
		var mine = ++busySeq;
		var from = new Date();
		from.setDate( from.getDate() - 30 );
		var to = new Date();
		to.setDate( to.getDate() + 365 );
		var url = new URL( form.dataset.avail, window.location.href );
		url.searchParams.set( 'dimora', unit.value );
		url.searchParams.set( 'da', from.toISOString().slice( 0, 10 ) );
		url.searchParams.set( 'a', to.toISOString().slice( 0, 10 ) );
		fetch( url.toString(), { credentials: 'same-origin' } )
			.then( function ( r ) {
				return r.json();
			} )
			.then( function ( d ) {
				if ( mine !== busySeq ) {
					return;
				}
				var set = new Set( ( d && d.non_disponibili ) || [] );
				[ arr, dep ].forEach( function ( el ) {
					el.lu3gBusy = set;
					if ( el.lu3gDpRefresh ) {
						el.lu3gDpRefresh();
					}
				} );
			} )
			.catch( function () {} );
	}
	unit.addEventListener( 'change', loadBusy );
	loadBusy();

	function later() {
		clearTimeout( timer );
		timer = setTimeout( refresh, 350 );
	}

	[ unit, arr, dep, guests ].forEach( function ( el ) {
		el.addEventListener( 'change', later );
	} );
	guests.addEventListener( 'input', later );

	// la conferma via email ha senso solo con un indirizzo
	function syncMail() {
		var has = email.value.trim() !== '';
		send.disabled = ! has;
		send.closest( 'label' ).classList.toggle( 'is-off', ! has );
	}
	email.addEventListener( 'input', syncMail );
	syncMail();

	form.addEventListener( 'submit', function () {
		var btn = form.querySelector( '[type="submit"]' );
		btn.disabled = true;
		btn.textContent = 'Inserisco…';
	} );

	refresh();
} )();
