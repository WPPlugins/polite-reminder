/**
 * Tools › Delete Data: the question, asked in a dialog.
 *
 * A button on the page names the dialog it opens (data-pr-dialog). Inside,
 * the button that deletes stays shut until the word in the box is the word
 * it asks for; Enter in the box presses it once it is open, and does nothing
 * before. The box is emptied whenever the dialog opens or closes, so the
 * word is typed afresh every time.
 *
 * The site checks the word again. This only keeps the button honest.
 */
( function () {
	'use strict';

	document.querySelectorAll( '[data-pr-dialog]' ).forEach( function ( opener ) {
		var dialog = document.getElementById( opener.dataset.prDialog );

		if ( ! dialog || 'function' !== typeof dialog.showModal ) {
			return;
		}

		var word   = dialog.querySelector( '[data-pr-word]' );
		var button = dialog.querySelector( '.pr-button-danger' );

		function typed() {
			return word.value.trim() === word.dataset.prWord;
		}

		function shut() {
			word.value = '';
			button.disabled = true;
		}

		// Shut on the way in as well as on the way out: a browser restoring a page can put the word back in the box.
		opener.addEventListener( 'click', function () {
			shut();
			dialog.showModal();
			word.focus();
		} );

		word.addEventListener( 'input', function () {
			button.disabled = ! typed();
		} );

		// Enter would otherwise press the form's first button, which is Cancel.
		word.addEventListener( 'keydown', function ( event ) {
			if ( 'Enter' !== event.key ) {
				return;
			}

			event.preventDefault();

			if ( typed() ) {
				button.click();
			}
		} );

		dialog.addEventListener( 'close', shut );
	} );
}() );
