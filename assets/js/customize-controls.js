/**
 * The reset button in the Customizer's pane.
 *
 * It sets each of the panel's settings back to its default, which the
 * preview answers at once. Nothing is saved by this: Publish keeps it,
 * closing the Customizer discards it, the same as any other change.
 */
( function ( api ) {
	'use strict';

	var defaults = window.PoliteReminderCustomizeDefaults || {};

	function reset() {
		Object.keys( defaults ).forEach( function ( id ) {
			api( id, function ( setting ) {
				setting.set( defaults[ id ] );
			} );
		} );
	}

	document.addEventListener( 'click', function ( event ) {
		var button = event.target.closest ? event.target.closest( '[data-pr-customize-reset]' ) : null;

		if ( button ) {
			reset();
		}
	} );
}( window.wp.customize ) );
