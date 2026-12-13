/**
 * Which wording a document is using, said out loud while you change it.
 *
 * The notes and the terms on the document, where the site has default wording
 * for them: the box shows the default greyed while it is empty, and this offers
 * the way back to it once words of the document's own are written. (It was a
 * panel under the document carrying a copy of each, until D7.)
 *
 * Empty means the default applies. There is no third state stored, so there is
 * nothing here to set: going back to the default is emptying the box.
 */
( function () {
	'use strict';

	var panels = document.querySelectorAll( '[data-pr-wording]' );

	if ( ! panels.length ) {
		return;
	}

	Array.prototype.forEach.call( panels, function ( panel ) {
		var box = panel.querySelector( '[data-pr-sync]' );
		var onDefault = panel.querySelector( '[data-pr-wording-default]' );
		var onOwn = panel.querySelector( '[data-pr-wording-own]' );
		var reset = panel.querySelector( '[data-pr-wording-reset]' );

		if ( ! box ) {
			return;
		}

		/*
		 * The box is a rich region, which holds its words in innerHTML and has
		 * no value. What matters here is only whether there are any words —
		 * an empty one is full of markup a browser left behind, so it is the
		 * text that is asked about, not the HTML.
		 */
		function written() {
			return '' !== box.textContent.trim() || null !== box.querySelector( 'img' );
		}

		function settle() {
			var own = written();

			if ( onDefault ) {
				onDefault.hidden = own;
			}

			if ( onOwn ) {
				onOwn.hidden = ! own;
			}

			if ( reset ) {
				reset.hidden = ! own;
			}
		}

		/*
		 * Both copies, not just this one. Clearing the panel's box has to
		 * clear the one on the document too, and the document's is the one
		 * with the name on it — the one the save reads. Dispatching the event
		 * rather than assigning to its partner directly leaves field-sync as
		 * the only thing that knows how the pairs are wired.
		 */
		if ( reset ) {
			reset.addEventListener( 'click', function () {
				box.innerHTML = '';
				box.dispatchEvent( new Event( 'input', { bubbles: true } ) );
				settle();
				box.focus();
			} );
		}

		/*
		 * On the panel's box and on the document's, because either one can be
		 * typed into and the state is about the value, not about which copy
		 * was touched. The document's copy fires this too — the listener is on
		 * the page, and field-sync has already levelled them by the time it
		 * runs.
		 */
		document.addEventListener( 'input', function ( event ) {
			var source = event.target.closest
				? event.target.closest( '[data-pr-sync]' )
				: null;

			if ( source && source.getAttribute( 'data-pr-sync' ) === box.getAttribute( 'data-pr-sync' ) ) {
				settle();
			}
		} );

		settle();
	} );
}() );
