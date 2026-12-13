/**
 * Keeping one value level in two places.
 *
 * The estimate's title, number and dates are written on the document and also
 * shown in the panel beside it. They are one value each, not two: the document
 * carries the field the save reads, and the panel carries a copy with no name
 * on it, so only one of the pair is ever submitted.
 *
 * Everything sharing a data-pr-sync name follows everything else with the same
 * name. Delegated from the document rather than bound per field, because the
 * pairs are rendered by two different views and a line added later should not
 * have to remember to register itself.
 */
( function () {
	'use strict';

	var ATTRIBUTE = 'data-pr-sync';

	function partners( field ) {
		return document.querySelectorAll(
			'[' + ATTRIBUTE + '="' + field.getAttribute( ATTRIBUTE ).replace( /"/g, '' ) + '"]'
		);
	}

	/*
	 * Some of these pairs are inputs and some are rich regions, which hold
	 * their words in innerHTML and have no value at all. Reading the wrong one
	 * gives undefined, which assigns cleanly and wipes the partner — so which
	 * property carries the words is asked once, here.
	 */
	function read( field ) {
		return field.isContentEditable ? field.innerHTML : field.value;
	}

	function write( field, words ) {
		if ( field.isContentEditable ) {
			field.innerHTML = words;

			return;
		}

		field.value = words;
	}

	function follow( event ) {
		var source = event.target.closest ? event.target.closest( '[' + ATTRIBUTE + ']' ) : null;

		if ( ! source ) {
			return;
		}

		var words = read( source );

		Array.prototype.forEach.call( partners( source ), function ( field ) {
			/*
			 * Only when it differs. Assigning to an input the browser is not
			 * being typed into is harmless, but assigning to one that is puts
			 * the caret at the end — and these fire on every keystroke. For a
			 * rich region it is worse than the caret: rewriting innerHTML
			 * under the cursor collapses the selection to nothing.
			 */
			if ( field !== source && read( field ) !== words ) {
				write( field, words );
			}
		} );
	}

	// Both, because a date input answers to one and not always the other:
	// picking from the calendar is a change, typing into it is an input.
	document.addEventListener( 'input', follow );
	document.addEventListener( 'change', follow );
}() );
