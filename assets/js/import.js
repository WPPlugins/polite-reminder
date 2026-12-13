/**
 * Tools › Import: a check, an import or an undo, a request at a time.
 *
 * The page is one box. A button in it says what it does (data-pr-import);
 * this asks the site for that, puts the answer in the box, and asks again
 * while the answer says there is more. What a step does, and what the box
 * shows after it, are the site's: nothing here knows what an import is.
 *
 * A request that fails is not retried by itself. The box says the run
 * stopped and offers Continue, which asks for the same thing without
 * starting it again: the site carries on from the last step that finished.
 */
( function () {
	'use strict';

	var config = window.PoliteReminderImport;
	var box    = document.getElementById( 'pr-import' );

	if ( ! config || ! box || ! box.dataset.source ) {
		return;
	}

	/*
	 * CSV files, which are chosen and matched before there is anything to
	 * check. Choosing a file sends it at once; and on a file's matching,
	 * choosing a column shows what that column holds on the file's first row.
	 */
	box.addEventListener( 'change', function ( event ) {
		var changed = event.target;

		if ( changed.matches( 'input[type=file][data-pr-upload]' ) && changed.files.length ) {
			changed.form.submit();

			return;
		}

		var form = changed.closest( 'form[data-pr-first]' );

		if ( form && changed.matches( 'select[name^="map["]' ) ) {
			var first  = JSON.parse( form.dataset.prFirst );
			var sample = changed.closest( 'tr' ).querySelector( '.pr-csv-sample' );

			sample.textContent = '' === changed.value ? '' : ( first[ Number( changed.value ) ] || '' );
		}
	} );

	// What is under way, or '' when nothing is.
	var doing = '';

	function stopped( does, message ) {
		var note = document.createElement( 'div' );
		var text = document.createElement( 'p' );
		var acts = document.createElement( 'p' );
		var more = document.createElement( 'button' );

		note.className = 'notice notice-error inline pr-import-notice';
		note.setAttribute( 'role', 'alert' );
		text.textContent = message || config.stopped[ does ];
		note.appendChild( text );

		more.type = 'button';
		more.className = 'button button-primary';
		more.textContent = config.resume;
		more.dataset.prImport = does;
		more.dataset.prResume = '1';

		acts.className = 'pr-import-acts';
		acts.appendChild( more );

		box.replaceChildren( note, acts );

		doing = '';
	}

	function ask( does, fresh ) {
		var body = new URLSearchParams();

		doing = does;

		body.set( 'action', config.action );
		body.set( '_wpnonce', config.nonce );
		body.set( 'source', box.dataset.source );
		body.set( 'does', does );

		if ( fresh ) {
			body.set( 'fresh', '1' );
		}

		fetch( config.ajaxUrl, { method: 'POST', credentials: 'same-origin', body: body } )
			.then( function ( response ) {
				return response.json();
			} )
			.then( function ( answer ) {
				if ( ! answer || ! answer.success || ! answer.data ) {
					stopped( does, answer && answer.data && answer.data.message );

					return;
				}

				if ( answer.data.redirect ) {
					doing = '';
					window.location.href = answer.data.redirect;

					return;
				}

				box.innerHTML = answer.data.html;

				if ( answer.data.more ) {
					ask( does, false );
				} else {
					doing = '';
				}
			} )
			.catch( function () {
				stopped( does, '' );
			} );
	}

	box.addEventListener( 'click', function ( event ) {
		var button = event.target.closest( '[data-pr-import]' );

		if ( ! button ) {
			return;
		}

		event.preventDefault();

		if ( doing ) {
			return;
		}

		if ( button.dataset.prConfirm && ! window.confirm( button.dataset.prConfirm ) ) {
			return;
		}

		// The first answer is a couple of seconds away: nothing else in the box can be pressed meanwhile.
		box.querySelectorAll( 'button, a.button' ).forEach( function ( control ) {
			control.classList.add( 'disabled' );
			control.setAttribute( 'aria-disabled', 'true' );
		} );

		ask( button.dataset.prImport, ! button.dataset.prResume );
	} );

	// A check writes nothing and can be left; an import or an undo left half way is said first.
	window.addEventListener( 'beforeunload', function ( event ) {
		if ( doing && 'check' !== doing ) {
			event.preventDefault();
			event.returnValue = '';
		}
	} );

	if ( box.dataset.auto ) {
		ask( box.dataset.auto, true );
	}
}() );
