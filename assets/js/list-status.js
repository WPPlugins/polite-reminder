/**
 * Changing a status from the list.
 *
 * Setting a status is a decision rather than an edit — a client rings up and
 * says yes — so it is written straight away and nothing else about the
 * document is touched. The same endpoint the editing screen uses.
 *
 * A native select rather than the custom listbox the editor has. In a table it
 * is the better control: it opens where the pointer is, it works from the
 * keyboard without anything being written to make it, and on a phone it is
 * the operating system's own picker rather than a menu that has to be told
 * how to behave on a small screen.
 */
( function () {
	'use strict';

	var settings = window.PoliteReminderListStatus || {};

	function chipOf( select ) {
		return select.closest( '.pr-status-pick' );
	}

	/**
	 * Put the chip in the tone the server says it is now.
	 *
	 * From the response rather than from what was chosen: setting a document
	 * back to pending when its date has gone by makes it expired, and the
	 * server is the only thing that knows that.
	 */
	function repaint( chip, tone ) {
		Array.prototype.slice.call( chip.classList ).forEach( function ( name ) {
			if ( 0 === name.indexOf( 'pr-status-chip-' ) ) {
				chip.classList.remove( name );
			}
		} );

		chip.classList.add( 'pr-status-chip-' + tone );
	}

	/**
	 * Say what went wrong, beside the control that did it.
	 *
	 * Failures only. A row in a list is a long way from wherever a notice
	 * would appear, and a refusal has nothing that shows it: the control goes
	 * back to what it was, which looks exactly like nothing having happened.
	 *
	 * A save needs no sentence. The chip repaints itself in the tone of the
	 * status it now is, in front of the pointer that just changed it — saying
	 * it again in words is a second thing to read and then wait out.
	 */
	function say( chip, message ) {
		/*
		 * Beside the chip, not inside it. The chip is a bordered pill around
		 * one word; a sentence put in there stretches the border around the
		 * message and stops it being a chip at all.
		 */
		var cell = chip.parentNode;
		var note = cell.querySelector( '.pr-status-said' );

		if ( ! note ) {
			note = document.createElement( 'span' );
			note.className = 'pr-status-said';
			cell.appendChild( note );
		}

		// It stays. A failure is not news you want to have missed.
		note.textContent = message;
	}

	/**
	 * And take it away again once the thing it was about has been put right.
	 */
	function hush( chip ) {
		var note = chip.parentNode.querySelector( '.pr-status-said' );

		if ( note ) {
			note.remove();
		}
	}

	/*
	 * The key that moved the select, if a key did. A closed select on Windows
	 * and Linux fires change on every arrow and letter, so one press of Down
	 * on a draft issued it. A change made that way waits for Enter, and is
	 * put back if focus leaves or Escape is pressed; a change picked from the
	 * open list (pointer, or Enter in it) is acted on at once.
	 */
	var keyed = null;

	function selectOf( target ) {
		return target && target.closest ? target.closest( '.pr-status-select' ) : null;
	}

	// The option that was showing, by position: a derived status (Expired, Overdue, Paid) has an empty value, so putting the value back put nothing back.
	function remember( select ) {
		select.setAttribute( 'data-was-index', String( select.selectedIndex ) );
	}

	function wasIndexOf( select ) {
		var at = parseInt( select.getAttribute( 'data-was-index' ) || '', 10 );

		return isNaN( at ) ? select.selectedIndex : at;
	}

	function putBack( select ) {
		select.removeAttribute( 'data-pending' );
		select.selectedIndex = wasIndexOf( select );
	}

	document.addEventListener( 'pointerdown', function () {
		keyed = null;
	}, true );

	document.addEventListener( 'keydown', function ( event ) {
		var select = selectOf( event.target );

		if ( ! select ) {
			return;
		}

		// Opening the list (Alt+Down, F4, Space) is not a choice: what is picked in it comes with Enter or a click.
		keyed = event.altKey || 'F4' === event.key || ' ' === event.key ? null : event.key;

		if ( '1' !== select.getAttribute( 'data-pending' ) ) {
			return;
		}

		if ( 'Enter' === event.key ) {
			event.preventDefault();
			select.removeAttribute( 'data-pending' );
			act( select );
		} else if ( 'Escape' === event.key ) {
			putBack( select );
		}
	} );

	document.addEventListener( 'focusout', function ( event ) {
		var select = selectOf( event.target );

		if ( select && '1' === select.getAttribute( 'data-pending' ) ) {
			putBack( select );
		}
	} );

	document.addEventListener( 'change', function ( event ) {
		var select = selectOf( event.target );

		if ( ! select ) {
			return;
		}

		var key = keyed;
		keyed = null;

		if ( null !== key && 'Enter' !== key ) {
			select.setAttribute( 'data-pending', '1' );

			return;
		}

		select.removeAttribute( 'data-pending' );
		act( select );
	} );

	function act( select ) {
		if ( '' === select.value ) {
			putBack( select );

			return;
		}

		var chip = chipOf( select );
		var wasIndex = wasIndexOf( select );

		/*
		 * Off Draft to Pending, where the notification is on and somebody
		 * receives it, asks who to email first, or nobody
		 * (issue-dialog.js). Anything else is saved without a question.
		 */
		var asking = '0' === select.getAttribute( 'data-issued' ) && '1' === select.getAttribute( 'data-notifies' ) && 'pending' === select.value && window.PoliteReminderIssue;

		if ( asking ) {
			window.PoliteReminderIssue.ask( select.getAttribute( 'data-client' ), select.getAttribute( 'data-type' ) ).then( function ( choice ) {
				if ( null === choice ) {
					select.selectedIndex = wasIndex;

					return;
				}

				save( select, chip, wasIndex, choice );
			} ).catch( function () {
				select.selectedIndex = wasIndex;
				say( chip, settings.failed );
			} );

			return;
		}

		save( select, chip, wasIndex, null );
	}

	function save( select, chip, wasIndex, choice ) {
		select.disabled = true;

		var body = new window.FormData();
		body.append( 'action', settings.action || '' );
		body.append( '_wpnonce', settings.nonce || '' );
		body.append( 'document', select.getAttribute( 'data-document' ) || '' );
		body.append( 'status', select.value );
		body.append( 'row', '1' );

		if ( choice && choice.how ) {
			body.append( 'pr_issue', choice.how );
			choice.to.forEach( function ( address ) {
				body.append( 'pr_issue_to[]', address );
			} );
		}

		window.fetch( settings.ajaxUrl || '', {
			method: 'POST',
			credentials: 'same-origin',
			body: body,
		} ).then( function ( response ) {
			return response.json();
		} ).then( function ( result ) {
			select.disabled = false;

			if ( ! result || ! result.success ) {
				/*
				 * Back to what it was. A control left showing a status the
				 * document does not have is worse than the refusal — you would
				 * walk away believing it.
				 */
				select.selectedIndex = wasIndex;

				say( chip, ( result && result.data && result.data.message ) || settings.failed );

				return;
			}

			/*
			 * The whole row, drawn again by the server: issuing a draft
			 * gives it a number, dates and different actions, and a chip
			 * alone left the rest of the row saying Draft. Swapped only when
			 * it has the columns the row it replaces has — a list elsewhere
			 * with fewer keeps its row and just repaints the chip.
			 */
			var row = select.closest( 'tr' );

			if ( row && result.data.row ) {
				var holder = document.createElement( 'tbody' );
				holder.innerHTML = result.data.row;

				var fresh = holder.querySelector( 'tr' );

				if ( fresh && fresh.cells.length === row.cells.length ) {
					row.replaceWith( fresh );

					var again = fresh.querySelector( '.pr-status-select' );

					if ( again ) {
						again.setAttribute( 'data-was', again.value );
						remember( again );

						if ( result.data.unsent ) {
							say( chipOf( again ), settings.unsent );
						}

						// Where the keyboard was, so the next change is one key away.
						again.focus();
					}

					return;
				}
			}

			repaint( chip, result.data.tone );
			select.setAttribute( 'data-was', result.data.status );

			/*
			 * A document whose date has gone by comes back expired however it
			 * was set. The option for that is not on the list — it cannot be
			 * chosen — so it is put in front of the others and selected, the
			 * same as when the page was drawn.
			 */
			if ( result.data.derived ) {
				var derived = select.querySelector( 'option[value=""]' );

				if ( ! derived ) {
					derived = document.createElement( 'option' );
					derived.value = '';
					derived.disabled = true;
					select.insertBefore( derived, select.firstChild );
				}

				derived.textContent = result.data.label;
				derived.selected = true;
			}

			chip.title = result.data.description || '';
			remember( select );
			hush( chip );

			if ( result.data.unsent ) {
				say( chip, settings.unsent );
			}
		} ).catch( function () {
			select.disabled = false;
			select.selectedIndex = wasIndex;

			say( chip, settings.failed );
		} );
	}

	// What each one was, so a refusal has something to go back to.
	document.querySelectorAll( '.pr-status-select' ).forEach( function ( select ) {
		select.setAttribute( 'data-was', select.value );
		remember( select );
	} );
}() );
