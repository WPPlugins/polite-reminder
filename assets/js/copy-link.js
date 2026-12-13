/**
 * The clipboard beside the document's address on the editor's bar copies
 * the address. It is hidden until this runs.
 *
 * The clipboard turns to a tick and "Copied" shows beside it for two
 * seconds, so it is plain something happened. A browser that refuses
 * the clipboard API (it wants a secure page) gets the older copy command.
 */
( function () {
	'use strict';

	document.querySelectorAll( '.pr-permalink-copy[data-pr-copy]' ).forEach( function ( button ) {
		var icon  = button.querySelector( '.dashicons' );
		var said  = button.querySelector( '.pr-permalink-copied' );
		var timer = 0;

		button.hidden = false;

		function copied() {
			button.classList.add( 'pr-is-copied' );
			icon.classList.replace( 'dashicons-clipboard', 'dashicons-yes' );
			said.textContent = said.getAttribute( 'data-pr-copied' );

			window.clearTimeout( timer );
			timer = window.setTimeout( function () {
				button.classList.remove( 'pr-is-copied' );
				icon.classList.replace( 'dashicons-yes', 'dashicons-clipboard' );
				said.textContent = '';
			}, 2000 );
		}

		function the_old_way( text ) {
			var area = document.createElement( 'textarea' );

			area.value = text;
			area.setAttribute( 'readonly', '' );
			area.style.position = 'fixed';
			area.style.opacity = '0';
			document.body.appendChild( area );
			area.select();

			var done = document.execCommand( 'copy' );

			document.body.removeChild( area );
			button.focus();

			if ( done ) {
				copied();
			}
		}

		button.addEventListener( 'click', function () {
			var text = button.getAttribute( 'data-pr-copy' );

			if ( navigator.clipboard && window.isSecureContext ) {
				navigator.clipboard.writeText( text ).then( copied, function () {
					the_old_way( text );
				} );
			} else {
				the_old_way( text );
			}
		} );
	} );
}() );
