/**
 * The status control: a chip that says where the document is, and opens a list
 * of everywhere else it could be.
 *
 * It writes to a hidden input and stops there. It used to save the moment it
 * was changed, on the grounds that setting a status is a decision rather than
 * an edit — but a screen where one control commits by itself and every other
 * one waits for Save is a screen you have to remember the rules of. This is a
 * form; Save is what applies it.
 */
( function () {
	'use strict';

	var value;

	/** The button showing where the document is, and the list it opens. */
	var now;
	var list;
	var choices = [];

	/** Which choice the keyboard is on, or -1. */
	var active = -1;

	/**
	 * The status as it is stored, which is not always the one showing.
	 *
	 * The banner under the heading says when the document was accepted or
	 * declined. That is a fact about the saved document, so the moment the
	 * control is set to something else it describes something that is no longer
	 * the case — "Accepted on 2 September" above a control reading Declined.
	 * It goes until the two agree again.
	 */
	var saved;

	/**
	 * Whether the list is showing.
	 *
	 * Kept here rather than read back off the element. Reading `list.hidden`
	 * to decide whether to open or close looks like the same thing and is not:
	 * it made the button a toggle whose state came from the DOM at the moment
	 * of the click, and it came back already open — so the button closed what
	 * it had just been asked to open, and the list never appeared. One variable
	 * says what this script did, which is the only thing it should be asking.
	 */
	var showing = false;

	function ready() {
		value = document.getElementById( 'pr-status-value' );
		now = document.querySelector( '.pr-pick-now' );
		list = document.querySelector( '.pr-pick-list' );

		if ( ! value || ! now || ! list ) {
			return;
		}

		saved = value.value;
		choices = Array.prototype.slice.call( list.querySelectorAll( '[data-status]' ) );

		now.addEventListener( 'click', function ( event ) {
			event.preventDefault();
			event.stopPropagation();

			if ( showing ) {
				close();
			} else {
				open();
			}
		} );

		now.addEventListener( 'keydown', onKey );
		list.addEventListener( 'keydown', onKey );

		list.addEventListener( 'click', function ( event ) {
			var choice = event.target.closest( '[data-status]' );

			if ( choice ) {
				apply( choice.getAttribute( 'data-status' ) );
				close();
				now.focus();
			}
		} );

		list.addEventListener( 'mousemove', function ( event ) {
			var choice = event.target.closest( '[data-status]' );

			if ( choice ) {
				highlight( choices.indexOf( choice ) );
			}
		} );

		document.addEventListener( 'click', function ( event ) {
			if ( ! event.target.closest( '.pr-pick' ) ) {
				close();
			}
		} );

		/*
		 * A save that issues a document to Pending emails the client when
		 * its notification is on: the dialog asks who, or none at all
		 * (issue-dialog.js). Nothing is asked otherwise — the owner's call,
		 * 25 Nov 2026: with the notification off it simply goes to Pending.
		 */
		var form = value.form;

		if ( form && '0' === form.getAttribute( 'data-issued' ) ) {
			var answered = false;

			form.addEventListener( 'submit', function ( event ) {
				if ( answered || event.defaultPrevented || 'pending' !== value.value || '1' !== form.getAttribute( 'data-notifies' ) || ! window.PoliteReminderIssue ) {
					return;
				}

				event.preventDefault();

				var submitter = event.submitter || null;
				var client = form.querySelector( '[name="client_id"]' );
				var type = form.querySelector( '[name="document_type"]' );

				window.PoliteReminderIssue.ask( client ? client.value : 0, type ? type.value : '' ).then( function ( choice ) {
					if ( null === choice ) {
						return;
					}

					form.querySelectorAll( '.pr-issue-field' ).forEach( function ( old ) {
						old.remove();
					} );

					var fields = choice.how ? [ [ 'pr_issue', choice.how ] ].concat( choice.to.map( function ( address ) {
						return [ 'pr_issue_to[]', address ];
					} ) ) : [];

					fields.forEach( function ( pair ) {
						var input = document.createElement( 'input' );
						input.type = 'hidden';
						input.className = 'pr-issue-field';
						input.name = pair[ 0 ];
						input.value = pair[ 1 ];
						form.appendChild( input );
					} );

					answered = true;

					if ( form.requestSubmit ) {
						form.requestSubmit( submitter && submitter.form === form ? submitter : undefined );
					} else {
						form.submit();
					}
				} ).catch( function () {
					window.alert( ( window.PoliteReminderIssueDialog || {} ).failed || 'Not saved. Try again.' );
				} );
			} );
		}

		/*
		 * Nothing is painted on load. The server has already drawn the chip,
		 * the rule across the sheet and the tick in the list, and it drew them
		 * from the status the document actually is — which is not always the
		 * one stored against it. An estimate past its valid-until date is
		 * stored as pending and is expired.
		 *
		 * Painting from the stored value here undid that on every load: the
		 * page arrived amber and this turned it blue a moment later, which
		 * looked exactly like a caching problem and was not.
		 */
	}

	function open() {
		showing = true;
		list.hidden = false;
		now.setAttribute( 'aria-expanded', 'true' );

		// On whatever is set, so the arrow keys start from where the document
		// is rather than from the top of a list it is already somewhere in.
		highlight( Math.max( 0, choices.findIndex( function ( choice ) {
			return choice.getAttribute( 'data-status' ) === value.value;
		} ) ) );
	}

	function close() {
		showing = false;
		list.hidden = true;
		now.setAttribute( 'aria-expanded', 'false' );
		highlight( -1 );
	}

	function highlight( to ) {
		choices.forEach( function ( choice, at ) {
			choice.classList.toggle( 'pr-is-active', at === to );
		} );

		active = to;

		if ( to >= 0 && choices[ to ].scrollIntoView ) {
			choices[ to ].scrollIntoView( { block: 'nearest' } );
		}
	}

	function onKey( event ) {
		if ( event.key === 'Escape' && showing ) {
			event.preventDefault();
			close();
			now.focus();

			return;
		}

		if ( event.key === 'ArrowDown' || event.key === 'ArrowUp' ) {
			event.preventDefault();

			if ( ! showing ) {
				open();

				return;
			}

			var step = event.key === 'ArrowDown' ? 1 : -1;
			var to = active + step;

			highlight( to < 0 ? choices.length - 1 : to % choices.length );

			return;
		}

		/*
		 * Enter and Space take the highlighted one. preventDefault on both:
		 * this button is inside the estimate form, and without it Enter submits
		 * the whole thing rather than setting a status.
		 */
		if ( ( event.key === 'Enter' || event.key === ' ' ) && showing && active >= 0 ) {
			event.preventDefault();
			apply( choices[ active ].getAttribute( 'data-status' ) );
			close();
			now.focus();
		}
	}

	function apply( status ) {
		if ( status === value.value ) {
			return;
		}

		value.value = status;
		paint( status );
	}

	/**
	 * Say where the document is: the chip's word and the colour it is in.
	 */
	function paint( status ) {
		var chosen = choices.filter( function ( choice ) {
			return choice.getAttribute( 'data-status' ) === status;
		} )[0];

		if ( ! chosen ) {
			return;
		}

		var badge = chosen.querySelector( '.pr-badge' );

		now.querySelector( '.pr-pick-name' ).textContent = badge.textContent;

		/*
		 * The tone is read off the choice's own badge rather than from a table
		 * repeated here, so a status added on the server needs nothing added to
		 * this file. Only the dot changes colour: the button is a button, and
		 * repainting the whole of it is what made it stop looking like one.
		 */
		var tone = ( badge.className.match( /pr-badge-([a-z]+)/ ) || [ , 'grey' ] )[1];

		// Only the tone class is swapped; everything else the button is stays.
		now.className = now.className.replace( /\bpr-pick-(?!now\b|name\b|caret\b)[a-z]+\b/g, '' ).trim()
			+ ' pr-pick-' + tone;

		tint( tone );

		var banner = document.querySelector( '.pr-sheet-edit .pr-state' );

		if ( banner ) {
			banner.hidden = status !== saved;
		}

		choices.forEach( function ( choice ) {
			choice.setAttribute( 'aria-selected', choice === chosen ? 'true' : 'false' );
		} );
	}

	/**
	 * Colour the rule across the top of the sheet.
	 */
	function tint( tone ) {
		var sheet = document.querySelector( '.pr-sheet-edit' );

		if ( ! sheet ) {
			return;
		}

		sheet.className = sheet.className.replace( /\bpr-tone-[a-z]+\b/g, '' ).trim() + ' pr-tone-' + tone;
	}

	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', ready );
	} else {
		ready();
	}
}() );
