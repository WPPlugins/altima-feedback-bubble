/* Altima Feedback Bubble admin screens. */
( function () {
	'use strict';
	var cfg = window.FeedbackBubbleAdmin || {};

	function ready( fn ) {
		if ( document.readyState !== 'loading' ) {
			fn();
		} else {
			document.addEventListener( 'DOMContentLoaded', fn );
		}
	}

	ready( function () {
		// Confirm destructive links/buttons.
		document.addEventListener( 'click', function ( e ) {
			var a = e.target.closest( '.fbubble-confirm' );
			if ( a && ! window.confirm( a.getAttribute( 'data-confirm' ) || cfg.confirm ) ) { // eslint-disable-line no-alert
				e.preventDefault();
			}
		} );

		// Confirm bulk delete.
		document.querySelectorAll( '.fbubble-wrap form' ).forEach( function ( f ) {
			f.addEventListener( 'submit', function ( e ) {
				var sel = f.querySelector( 'select[name="action"]' );
				var sel2 = f.querySelector( 'select[name="action2"]' );
				var v = ( sel && sel.value !== '-1' ) ? sel.value : ( sel2 ? sel2.value : '' );
				if ( v === 'delete' && ! window.confirm( cfg.bulkDel ) ) { // eslint-disable-line no-alert
					e.preventDefault();
				}
			} );
		} );

		// Select-all-on-click fields (new agent key).
		document.querySelectorAll( '.fbubble-select-all' ).forEach( function ( input ) {
			input.addEventListener( 'click', function () {
				input.select();
			} );
		} );

		// Copy buttons.
		document.querySelectorAll( '.fbubble-copy' ).forEach( function ( btn ) {
			btn.addEventListener( 'click', function () {
				var target = document.getElementById( btn.getAttribute( 'data-target' ) );
				if ( ! target ) {
					return;
				}
				var details = target.closest( 'details' );
				if ( details ) {
					details.open = true;
				}
				var text = target.value;
				var done = function () {
					var old = btn.textContent;
					btn.textContent = cfg.copied || 'Copied';
					setTimeout( function () {
						btn.textContent = old;
					}, 1600 );
				};
				if ( navigator.clipboard && window.isSecureContext ) {
					navigator.clipboard.writeText( text ).then( done );
				} else {
					target.select();
					document.execCommand( 'copy' );
					done();
				}
			} );
		} );

		// Settings tabs.
		var tabs = document.querySelectorAll( '.fbubble-tabs .nav-tab' );
		if ( tabs.length ) {
			var show = function ( name ) {
				var found = false;
				tabs.forEach( function ( t ) {
					var on = t.getAttribute( 'data-tab' ) === name;
					found = found || on;
					t.classList.toggle( 'nav-tab-active', on );
				} );
				if ( ! found ) {
					name = tabs[ 0 ].getAttribute( 'data-tab' );
					tabs[ 0 ].classList.add( 'nav-tab-active' );
				}
				document.querySelectorAll( '.fbubble-tab-panel' ).forEach( function ( p ) {
					p.hidden = p.getAttribute( 'data-panel' ) !== name;
				} );
				var ref = document.querySelector( 'input[name="_wp_http_referer"]' );
				if ( ref ) {
					ref.value = ref.value.split( '#' )[ 0 ] + '#' + name;
				}
			};
			tabs.forEach( function ( t ) {
				t.addEventListener( 'click', function ( e ) {
					e.preventDefault();
					var name = t.getAttribute( 'data-tab' );
					history.replaceState( null, '', '#' + name );
					show( name );
				} );
			} );
			show( ( window.location.hash || '#general' ).slice( 1 ) );
		}

		// Colour picker.
		if ( window.jQuery && window.jQuery.fn.wpColorPicker ) {
			window.jQuery( '.fbubble-color' ).wpColorPicker();
		}

		// Board drag & drop.
		var dragged = null;
		document.querySelectorAll( '.fbubble-cardx' ).forEach( function ( card ) {
			card.addEventListener( 'dragstart', function ( e ) {
				dragged = card;
				card.classList.add( 'is-dragging' );
				e.dataTransfer.effectAllowed = 'move';
				e.dataTransfer.setData( 'text/plain', card.getAttribute( 'data-id' ) );
			} );
			card.addEventListener( 'dragend', function () {
				card.classList.remove( 'is-dragging' );
				dragged = null;
			} );
		} );
		document.querySelectorAll( '.fbubble-col' ).forEach( function ( col ) {
			col.addEventListener( 'dragover', function ( e ) {
				e.preventDefault();
				col.classList.add( 'is-over' );
			} );
			col.addEventListener( 'dragleave', function () {
				col.classList.remove( 'is-over' );
			} );
			col.addEventListener( 'drop', function ( e ) {
				e.preventDefault();
				col.classList.remove( 'is-over' );
				if ( ! dragged ) {
					return;
				}
				var card = dragged;
				var from = card.closest( '.fbubble-col' );
				if ( from === col ) {
					return;
				}
				var body = col.querySelector( '.fbubble-col-body' );
				body.insertBefore( card, body.firstChild );
				var fd = new FormData();
				fd.append( 'action', 'feedback_bubble_set_status' );
				fd.append( 'nonce', cfg.nonce );
				fd.append( 'id', card.getAttribute( 'data-id' ) );
				fd.append( 'status', col.getAttribute( 'data-status' ) );
				card.classList.add( 'is-saving' );
				fetch( cfg.ajaxUrl, { method: 'POST', body: fd, credentials: 'same-origin' } )
					.then( function ( r ) {
						return r.json();
					} )
					.then( function ( res ) {
						if ( ! res || ! res.success ) {
							throw new Error( 'fail' );
						}
						card.classList.remove( 'is-saving' );
						[ from, col ].forEach( function ( c ) {
							var n = c.querySelector( 'h2 .count' );
							if ( n ) {
								n.textContent = c.querySelectorAll( '.fbubble-cardx' ).length;
							}
						} );
					} )
					.catch( function () {
						from.querySelector( '.fbubble-col-body' ).appendChild( card );
						card.classList.remove( 'is-saving' );
						window.alert( cfg.failed ); // eslint-disable-line no-alert
					} );
			} );
		} );
	} );
}() );
