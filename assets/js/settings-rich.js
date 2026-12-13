/**
 * The plugin's editor, on the settings screen.
 *
 * The same behaviour as the regions on the document editor, carried by the
 * same markup — a toolbar of data-command buttons, a contenteditable region,
 * and a hidden field the save actually reads. It is its own small script
 * because the document's lives inside document-lines.js, twelve hundred lines
 * of line-table wiring this screen has no use for.
 *
 * The server recalculates nothing here: what is in the hidden field is what
 * is saved, cleaned through the same allowlist as every rich field.
 */
( function () {
	'use strict';

	var config = window.PoliteReminderSettingsRich || {};

	/**
	 * Copy the region into the hidden field the form submits.
	 */
	function sync( editable ) {
		var name = editable.getAttribute( 'data-pr-rich' );
		var box = editable.closest( '.pr-editor' );
		var field = box ? box.querySelector( '[data-pr-rich-value="' + name.replace( /"/g, '' ) + '"]' ) : null;

		if ( field ) {
			field.value = editable.innerHTML.trim();
		}

		editable.classList.toggle( 'pr-editor-empty', editable.textContent.trim() === '' );
	}

	function escapeHtml( text ) {
		var div = document.createElement( 'div' );

		div.textContent = text;

		return div.innerHTML;
	}

	/**
	 * Apply a formatting command to the selection.
	 *
	 * execCommand is deprecated and every browser still implements it — the
	 * same trade the document editor makes, behind one function for the same
	 * reason: replacing it later touches one place.
	 */
	function format( editable, command ) {
		editable.focus();

		var commands = {
			bold: 'bold',
			italic: 'italic',
			underline: 'underline',
			bullets: 'insertUnorderedList',
			numbers: 'insertOrderedList'
		};

		if ( commands[ command ] ) {
			document.execCommand( commands[ command ], false, null );
			sync( editable );

			return;
		}

		if ( command === 'link' ) {
			insertLink( editable );
		}
	}

	function insertLink( editable ) {
		var existing = document.getSelection();
		var selected = existing ? existing.toString() : '';
		var url = window.prompt( config.linkPrompt || 'Address', 'https://' );

		if ( ! url ) {
			return;
		}

		// Only ordinary web and mail addresses. A javascript: URL typed into
		// this box would be a link the client's browser runs.
		if ( ! /^(https?:|mailto:)/i.test( url ) ) {
			window.alert( config.linkInvalid || 'That does not look like a web address.' );

			return;
		}

		editable.focus();

		if ( selected === '' ) {
			document.execCommand( 'insertHTML', false, '<a href="' + escapeHtml( url ) + '">' + escapeHtml( url ) + '</a>' );
		} else {
			document.execCommand( 'createLink', false, url );
		}

		sync( editable );
	}

	/*
	 * The command runs from mousedown, prevented — not from click.
	 *
	 * A click on a button is a mousedown that moves focus, then a click. Run
	 * the command from the click and it executes inside the browser's own
	 * focus handling, where Chrome reports success and applies nothing — the
	 * identical call a moment later works. Preventing the mousedown keeps the
	 * region focused and its selection live, and the command runs in a state
	 * nothing is halfway through changing.
	 */
	document.addEventListener( 'mousedown', function ( event ) {
		var tool = event.target.closest( '.pr-settings-editor .pr-editor-button' );

		if ( ! tool ) {
			return;
		}

		event.preventDefault();

		var box = tool.closest( '.pr-editor' );
		var editable = box ? box.querySelector( '[contenteditable]' ) : null;

		if ( editable ) {
			format( editable, tool.getAttribute( 'data-command' ) );
		}
	} );

	document.addEventListener( 'input', function ( event ) {
		if ( event.target.matches && event.target.matches( '.pr-settings-editor [data-pr-rich]' ) ) {
			sync( event.target );
		}
	} );

	/*
	 * Paste as words, not as somebody else's markup. Terms pasted out of a
	 * word processor arrive dressed in its spans and styles, none of which
	 * survive the allowlist anyway — inserting the plain text is the same
	 * result without the surprise in between.
	 */
	document.addEventListener( 'paste', function ( event ) {
		var editable = event.target.closest ? event.target.closest( '.pr-settings-editor [data-pr-rich]' ) : null;

		if ( ! editable || ! event.clipboardData ) {
			return;
		}

		event.preventDefault();
		document.execCommand( 'insertText', false, event.clipboardData.getData( 'text/plain' ) );
		sync( editable );
	} );

	// Enter makes a paragraph, shift-Enter a line break — the distinction the
	// document's spacing is built on.
	document.execCommand( 'defaultParagraphSeparator', false, 'p' );
}() );
