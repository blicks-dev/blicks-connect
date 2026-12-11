/**
 * Settings → Blicks Connect: the screen's small behaviours.
 *
 * - Copy buttons (`data-bc-copy` names the element whose text to copy).
 * - A confirmation before revoking (`data-bc-confirm` holds the question).
 * - The line under an access area says what the chosen level allows (`data-bc-means` on each
 *   level's radio input, read into the element its group's `aria-describedby` names).
 *
 * Everything works without it except Copy, whose buttons are hidden until this runs.
 */
( function () {
	'use strict';

	var settings = window.blicksConnectAdmin || {};

	function copyText( text ) {
		if ( navigator.clipboard && window.isSecureContext ) {
			return navigator.clipboard.writeText( text );
		}

		return new Promise( function ( resolve, reject ) {
			var area = document.createElement( 'textarea' );
			area.value = text;
			area.setAttribute( 'readonly', '' );
			area.style.position = 'fixed';
			area.style.opacity = '0';
			document.body.appendChild( area );
			area.select();

			try {
				if ( document.execCommand( 'copy' ) ) {
					resolve();
				} else {
					reject( new Error( 'copy' ) );
				}
			} catch ( error ) {
				reject( error );
			} finally {
				document.body.removeChild( area );
			}
		} );
	}

	function announce( message ) {
		if ( window.wp && window.wp.a11y && window.wp.a11y.speak ) {
			window.wp.a11y.speak( message );
		}
	}

	function onCopy( button ) {
		var target = document.getElementById( button.getAttribute( 'data-bc-copy' ) );

		if ( ! target ) {
			return;
		}

		var label = button.querySelector( '.bc-copy-label' );
		var original = label ? label.textContent : '';

		copyText( target.textContent.trim() ).then(
			function () {
				button.classList.add( 'is-done' );

				if ( label ) {
					label.textContent = settings.copied || 'Copied';
				}

				announce( settings.copied || 'Copied' );

				window.setTimeout( function () {
					button.classList.remove( 'is-done' );

					if ( label ) {
						label.textContent = original;
					}
				}, 2000 );
			},
			function () {
				announce( settings.copyFailed || 'Could not copy. Select the text and copy it yourself.' );
			}
		);
	}

	document.addEventListener( 'click', function ( event ) {
		var target = event.target;

		if ( ! ( target instanceof Element ) ) {
			return;
		}

		var copy = target.closest( '[data-bc-copy]' );

		if ( copy ) {
			event.preventDefault();
			onCopy( copy );

			return;
		}

		var confirmable = target.closest( '[data-bc-confirm]' );

		if ( confirmable && ! window.confirm( confirmable.getAttribute( 'data-bc-confirm' ) ) ) {
			event.preventDefault();
		}
	} );

	document.addEventListener( 'change', function ( event ) {
		var target = event.target;

		if ( ! ( target instanceof HTMLElement ) ) {
			return;
		}

		if ( target.matches( 'input[data-bc-means]' ) ) {
			var group = target.closest( '[aria-describedby]' );
			var line = group ? document.getElementById( group.getAttribute( 'aria-describedby' ) ) : null;

			if ( line ) {
				line.textContent = target.getAttribute( 'data-bc-means' );
			}
		}
	} );

	document.querySelectorAll( '.bc [data-bc-copy]' ).forEach( function ( button ) {
		button.hidden = false;
	} );
} )();
