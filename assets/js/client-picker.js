/**
 * Choosing which client a document is for.
 *
 * A box you can type in and a list you can scroll — both, because either alone
 * is wrong for one of the two people using it. Somebody with two thousand
 * clients needs to type; somebody with nine needs to see the nine without
 * having to remember how one of them is spelled. A search box that stays empty
 * until you guess right is a field you have to already know the answer to use.
 *
 * There is more than one of these on the screen: the one on the document, in
 * the place the client's name is printed, and the one in the Client panel.
 * They are copies of a single choice, not two choices — the value is submitted
 * once, from a hidden input the document carries, and every field on the page
 * writes into that one and is redrawn from it.
 */
( function () {
	'use strict';

	var config = window.PoliteReminderClients || {};
	var WAIT = 180;

	/** The one input that is actually submitted. */
	var chosenId;

	/** Every copy of the field on the page. */
	var fields = [];

	/**
	 * Results already fetched, by search term. Shared, because the two fields
	 * are asking the same question of the same list.
	 */
	var cache = {};

	function ready() {
		chosenId = document.getElementById( 'pr-client-id' );

		if ( ! chosenId ) {
			return;
		}

		Array.prototype.forEach.call( document.querySelectorAll( '[data-pr-client]' ), function ( root ) {
			var one = build( root );

			if ( one ) {
				fields.push( one );
			}
		} );

		document.addEventListener( 'click', function ( event ) {
			if ( ! event.target.closest( '[data-pr-client]' ) ) {
				fields.forEach( close );
				fields.forEach( closeAdding );
			}
		} );
	}

	/**
	 * Wire one copy of the field, and hand back what the rest of this needs to
	 * know about it.
	 */
	function build( root ) {
		var box = root.querySelector( '.pr-client-search' );
		var list = root.querySelector( '.pr-client-results' );

		if ( ! box || ! list ) {
			return null;
		}

		var one = {
			root: root,
			box: box,
			list: list,
			clear: root.querySelector( '.pr-client-clear' ),
			chosen: box.value,
			options: [],
			active: -1,
			timer: null,
			request: null,
			pointerInside: false
		};

		box.addEventListener( 'focus', function () {
			if ( box.value !== '' ) {
				box.select();
			}

			/*
			 * Everybody, not the one already chosen. Searching for what is in
			 * the box would open the list on a single row — the client already
			 * on the document — which is the one answer nobody opening this
			 * needs.
			 */
			look( one, '' );
		} );

		box.addEventListener( 'input', function () {
			look( one, box.value.trim() );
		} );

		box.addEventListener( 'keydown', function ( event ) {
			onKey( one, event );
		} );

		box.addEventListener( 'blur', function () {
			/*
			 * Leaving without picking restores what was chosen, so a half-typed
			 * search cannot look like a change that was made — but not while
			 * the pointer is over the list, since dragging its scrollbar takes
			 * focus out of the box on some browsers.
			 */
			window.setTimeout( function () {
				if ( ! one.pointerInside ) {
					box.value = one.chosen;
					close( one );
				}
			}, 120 );
		} );

		list.addEventListener( 'mousedown', function ( event ) {
			var item = event.target.closest( '[data-id]' );

			if ( ! item ) {
				return;
			}

			// So the box keeps focus and the blur handler does not undo this.
			event.preventDefault();
			take( item );
		} );

		list.addEventListener( 'mousemove', function ( event ) {
			var item = event.target.closest( '[data-id]' );

			if ( item ) {
				highlight( one, one.options.indexOf( item ) );
			}
		} );

		list.addEventListener( 'mouseenter', function () {
			one.pointerInside = true;
		} );

		list.addEventListener( 'mouseleave', function () {
			one.pointerInside = false;
		} );

		if ( one.clear ) {
			one.clear.addEventListener( 'click', function ( event ) {
				event.preventDefault();
				choose( '', '', [], null );
				box.focus();
			} );
		}

		wireAdding( one );

		showClear( one );

		return one;
	}

	/**
	 * The little form behind the plus.
	 *
	 * It lives inside the document's own form, so every control in it is a
	 * type="button" and none of them carries a name — otherwise adding a
	 * client would post the estimate. Enter is caught for the same reason:
	 * pressing it in a text input submits the form it is in, and the form it
	 * is in is the estimate.
	 */
	function wireAdding( one ) {
		one.add = one.root.querySelector( '.pr-client-add' );
		one.form = one.root.querySelector( '.pr-client-new' );

		if ( ! one.add || ! one.form ) {
			return;
		}

		one.newName = one.form.querySelector( '.pr-client-new-name' );
		one.newEmail = one.form.querySelector( '.pr-client-new-email' );
		one.said = one.form.querySelector( '.pr-client-new-said' );
		one.held = one.form.querySelector( '.pr-client-new-held' );

		one.add.addEventListener( 'click', function ( event ) {
			event.preventDefault();

			if ( one.form.hidden ) {
				openAdding( one );
			} else {
				closeAdding( one );
			}
		} );

		one.form.querySelector( '.pr-client-new-cancel' ).addEventListener( 'click', function ( event ) {
			event.preventDefault();
			closeAdding( one );
			one.box.focus();
		} );

		one.form.querySelector( '.pr-client-new-save' ).addEventListener( 'click', function ( event ) {
			event.preventDefault();
			create( one );
		} );

		[ one.newName, one.newEmail ].forEach( function ( input ) {
			input.addEventListener( 'keydown', function ( event ) {
				if ( 'Enter' === event.key ) {
					// Not the estimate.
					event.preventDefault();
					create( one );
				}

				if ( 'Escape' === event.key ) {
					event.preventDefault();
					closeAdding( one );
					one.box.focus();
				}
			} );
		} );
	}

	function openAdding( one ) {
		fields.forEach( function ( other ) {
			close( other );

			if ( other !== one ) {
				closeAdding( other );
			}
		} );

		one.form.hidden = false;
		one.add.setAttribute( 'aria-expanded', 'true' );

		/*
		 * Whatever was typed into the search is almost always the name being
		 * looked for and not found, so it is carried across rather than typed
		 * again — but only when it is not the name of somebody already chosen.
		 */
		if ( one.newName.value === '' && one.box.value !== '' && one.box.value !== one.chosen ) {
			one.newName.value = one.box.value;
		}

		one.newName.focus();
		one.newName.select();
	}

	function closeAdding( one ) {
		if ( ! one.form ) {
			return;
		}

		one.form.hidden = true;
		one.add.setAttribute( 'aria-expanded', 'false' );
		say( one, '' );
		forget( one );
	}

	/**
	 * Clear the advice about who is already on the list.
	 *
	 * On every close and before every attempt, because it is about the name
	 * that was in the box when it was written — left up, it would be advice
	 * about a name nobody is typing any more.
	 */
	function forget( one ) {
		if ( one.held ) {
			one.held.innerHTML = '';
			one.held.hidden = true;
		}
	}

	function say( one, message ) {
		if ( ! one.said ) {
			return;
		}

		one.said.textContent = message;
		one.said.hidden = message === '';
	}

	/**
	 * Write the client, then choose them.
	 *
	 * The answer comes back in the shape a search result has, so the choosing
	 * is the same choosing — the name lands in every copy of the field and the
	 * address under it, without this knowing how either of those works.
	 */
	function create( one, anyway ) {
		var name = one.newName.value.trim();

		if ( name === '' ) {
			say( one, config.needName || '' );
			one.newName.focus();

			return;
		}

		say( one, '' );
		forget( one );

		var body = new window.FormData();
		body.append( 'action', config.add || '' );
		body.append( '_wpnonce', config.addNonce || '' );
		body.append( 'name', name );
		body.append( 'email', one.newEmail.value.trim() );

		if ( anyway ) {
			body.append( 'allow_duplicate', '1' );
		}

		one.form.classList.add( 'pr-is-working' );

		window.fetch( config.ajaxUrl, {
			method: 'POST',
			credentials: 'same-origin',
			body: body
		} ).then( function ( response ) {
			return response.json();
		} ).then( function ( payload ) {
			one.form.classList.remove( 'pr-is-working' );

			if ( ! payload || ! payload.success ) {
				say( one, ( payload && payload.data && payload.data.message ) || config.addFailed );

				return;
			}

			/*
			 * Held, not refused. Somebody of this name is already on the list,
			 * so they are shown and nothing has been written — the choice of
			 * which one you meant, or neither, is one only the person typing
			 * can make.
			 */
			if ( payload.data.held ) {
				advise( one, payload.data.message, payload.data.matches || [] );

				return;
			}

			choose( payload.data.id, payload.data.name, payload.data.address || [], payload.data.terms );

			one.newName.value = '';
			one.newEmail.value = '';

			closeAdding( one );
		} ).catch( function () {
			one.form.classList.remove( 'pr-is-working' );
			say( one, config.addFailed );
		} );
	}

	function look( one, term ) {
		window.clearTimeout( one.timer );

		if ( Object.prototype.hasOwnProperty.call( cache, term ) ) {
			draw( one, cache[ term ] );

			return;
		}

		one.timer = window.setTimeout( function () {
			search( one, term );
		}, WAIT );
	}

	function search( one, term ) {
		if ( ! config.ajaxUrl ) {
			return;
		}

		// The previous search is abandoned rather than raced: results arriving
		// out of order would show the answer to a question already changed.
		if ( one.request && one.request.abort ) {
			one.request.abort();
		}

		var url = config.ajaxUrl
			+ '?action=' + encodeURIComponent( config.action )
			+ '&_wpnonce=' + encodeURIComponent( config.nonce )
			+ '&term=' + encodeURIComponent( term );

		var controller = window.AbortController ? new window.AbortController() : null;
		one.request = controller;

		window.fetch( url, { credentials: 'same-origin', signal: controller ? controller.signal : undefined } )
			.then( function ( response ) {
				return response.json();
			} )
			.then( function ( payload ) {
				var data = ( payload && payload.data ) || {};
				var answer = {
					results: data.results || [],
					total: typeof data.total === 'number' ? data.total : ( data.results || [] ).length
				};

				cache[ term ] = answer;

				// Only if it is still the question being asked. A slow reply to
				// an earlier term must not overwrite a later one's list.
				if ( term === one.box.value.trim() || ( term === '' && document.activeElement === one.box ) ) {
					draw( one, answer );
				}
			} )
			.catch( function () {
				// An abandoned search is not a failure worth reporting.
			} );
	}

	function draw( one, answer ) {
		var results = answer.results;

		one.list.innerHTML = '';
		one.options = [];
		one.active = -1;

		if ( results.length === 0 ) {
			one.list.appendChild( note( 'pr-client-none', config.none || 'No matching clients' ) );
			open( one );

			return;
		}

		results.forEach( function ( client, at ) {
			var item = document.createElement( 'li' );
			item.id = one.box.id + '-option-' + client.id;
			item.setAttribute( 'data-id', client.id );
			item.setAttribute( 'data-name', client.name );
			item.setAttribute( 'data-address', ( client.address || [] ).join( '\n' ) );
			item.setAttribute( 'data-terms', null === client.terms || undefined === client.terms ? '' : client.terms );
			item.setAttribute( 'role', 'option' );

			var name = document.createElement( 'strong' );
			name.textContent = client.name;
			item.appendChild( name );

			if ( client.note ) {
				var detail = document.createElement( 'span' );
				detail.textContent = client.note;
				item.appendChild( detail );
			}

			// The one already on the document, so opening the list shows you
			// where you are in it rather than starting from nowhere.
			if ( String( client.id ) === String( chosenId.value ) ) {
				item.setAttribute( 'aria-selected', 'true' );
				one.active = at;
			}

			one.list.appendChild( item );
			one.options.push( item );
		} );

		/*
		 * What is being shown, out of what there is. A capped list with nothing
		 * saying so is a list that looks complete and is not — and the answer
		 * to it is not a longer list, it is typing a letter.
		 */
		if ( answer.total > results.length ) {
			one.list.appendChild(
				note(
					'pr-client-more',
					( config.more || 'Showing %1$s of %2$s — type to narrow it down' )
						.replace( '%1$s', results.length )
						.replace( '%2$s', answer.total )
				)
			);
		}

		open( one );

		if ( one.active >= 0 ) {
			highlight( one, one.active );
		}
	}

	function note( className, text ) {
		var item = document.createElement( 'li' );
		item.className = className;
		item.textContent = text;

		return item;
	}

	function highlight( one, to ) {
		if ( one.options.length === 0 ) {
			return;
		}

		if ( to < 0 ) {
			to = one.options.length - 1;
		} else if ( to >= one.options.length ) {
			to = 0;
		}

		if ( one.active >= 0 && one.options[ one.active ] ) {
			one.options[ one.active ].classList.remove( 'pr-is-active' );
		}

		one.active = to;
		one.options[ one.active ].classList.add( 'pr-is-active' );
		one.box.setAttribute( 'aria-activedescendant', one.options[ one.active ].id );

		// 'nearest', so moving down one row scrolls by one row rather than
		// throwing the highlighted client to the middle of the list.
		if ( one.options[ one.active ].scrollIntoView ) {
			one.options[ one.active ].scrollIntoView( { block: 'nearest' } );
		}
	}

	function onKey( one, event ) {
		if ( event.key === 'Escape' ) {
			one.box.value = one.chosen;
			close( one );

			return;
		}

		if ( event.key === 'ArrowDown' || event.key === 'ArrowUp' ) {
			event.preventDefault();

			if ( one.list.hidden ) {
				look( one, one.box.value.trim() );

				return;
			}

			highlight( one, one.active + ( event.key === 'ArrowDown' ? 1 : -1 ) );

			return;
		}

		if ( event.key === 'Home' && ! one.list.hidden ) {
			event.preventDefault();
			highlight( one, 0 );

			return;
		}

		if ( event.key === 'End' && ! one.list.hidden ) {
			event.preventDefault();
			highlight( one, one.options.length - 1 );

			return;
		}

		/*
		 * Enter takes the highlighted client and goes no further. Without the
		 * preventDefault it also submits the form, so choosing somebody from
		 * the list saved the whole estimate.
		 */
		if ( event.key === 'Enter' && ! one.list.hidden && one.active >= 0 ) {
			event.preventDefault();
			take( one.options[ one.active ] );
		}
	}

	function take( item ) {
		var address = item.getAttribute( 'data-address' ) || '';

		choose(
			item.getAttribute( 'data-id' ),
			item.getAttribute( 'data-name' ),
			address === '' ? [] : address.split( '\n' ),
			item.getAttribute( 'data-terms' )
		);
	}

	/**
	 * Move an invoice's due date to the new client's payment terms — only
	 * while it is still the date the old terms proposed. A date somebody
	 * typed is theirs and stays.
	 */
	function proposeDue( terms ) {
		var due = document.getElementById( 'pr-due_date' );
		var issued = document.getElementById( 'pr-issue_date' );

		if ( ! due || ! issued || ! issued.value ) {
			return;
		}

		var site = parseInt( chosenId.getAttribute( 'data-pr-site-terms' ), 10 ) || 0;
		var was = parseInt( chosenId.getAttribute( 'data-pr-terms' ), 10 );
		var now = parseInt( terms, 10 );

		was = isNaN( was ) ? site : was;
		now = isNaN( now ) ? site : now;
		chosenId.setAttribute( 'data-pr-terms', now );

		if ( was === now || due.value !== after( issued.value, was ) ) {
			return;
		}

		due.value = after( issued.value, now );
		due.dispatchEvent( new Event( 'change', { bubbles: true } ) );
	}

	/** A Y-m-d date so many days after another, counted in UTC so no clock change moves it. */
	function after( day, days ) {
		var parts = day.split( '-' );
		var at = new Date( Date.UTC( +parts[ 0 ], +parts[ 1 ] - 1, +parts[ 2 ] + days ) );

		return at.toISOString().slice( 0, 10 );
	}

	/**
	 * Set the choice, everywhere it is shown.
	 */
	function choose( id, name, address, terms ) {
		chosenId.value = id;
		proposeDue( terms );
		// Announced, for anything that follows the client, such as an add-on's own field.
		chosenId.dispatchEvent( new Event( 'change', { bubbles: true } ) );

		fields.forEach( function ( one ) {
			one.box.value = name;
			one.chosen = name;
			close( one );
			showClear( one );
		} );

		showAddress( address );
		showLinks( id );

		var panel = document.querySelector( '.pr-box-client-name' );

		if ( panel ) {
			panel.textContent = name;
		}
	}

	/**
	 * Show who is already on the list, and both ways past it.
	 *
	 * Each match is a button that chooses that client. Under them is one that
	 * writes the new record regardless, because two clients can honestly
	 * share a name and only the person typing knows whether these are two
	 * Smiths or one Smith twice.
	 */
	function advise( one, message, matches ) {
		if ( ! one.held ) {
			return;
		}

		one.held.innerHTML = '';

		var lead = document.createElement( 'p' );
		lead.className = 'pr-client-new-lead';
		lead.textContent = message || '';
		one.held.appendChild( lead );

		matches.forEach( function ( client ) {
			var row = document.createElement( 'button' );
			row.type = 'button';
			row.className = 'pr-client-new-match';
			row.title = config.useThis || '';

			var who = document.createElement( 'span' );
			who.className = 'pr-client-new-match-name';
			who.textContent = client.name;
			row.appendChild( who );

			if ( client.note ) {
				var note = document.createElement( 'span' );
				note.className = 'pr-client-new-match-note';
				note.textContent = client.note;
				row.appendChild( note );
			}

			row.addEventListener( 'click', function ( event ) {
				event.preventDefault();

				choose( client.id, client.name, client.address || [], client.terms );

				one.newName.value = '';
				one.newEmail.value = '';

				closeAdding( one );
			} );

			one.held.appendChild( row );
		} );

		var anyway = document.createElement( 'button' );
		anyway.type = 'button';
		anyway.className = 'button pr-client-new-anyway';
		anyway.textContent = config.anyway || '';

		anyway.addEventListener( 'click', function ( event ) {
			event.preventDefault();
			create( one, true );
		} );

		one.held.appendChild( anyway );

		one.held.hidden = false;
	}

	/**
	 * Point the way-through links at whoever is chosen now.
	 *
	 * The addresses are built in PHP with __ID__ where the id goes, because
	 * how an admin address is put together is not something this should be
	 * carrying a second opinion about. With nobody chosen the pair is hidden
	 * rather than left pointing at the last client looked at.
	 */
	function showLinks( id ) {
		var to = String( id || '' );

		Array.prototype.forEach.call( document.querySelectorAll( '[data-pr-client-links]' ), function ( links ) {
			if ( to === '' || to === '0' ) {
				links.hidden = true;

				return;
			}

			var view = links.querySelector( '.pr-client-link-view' );

			if ( view ) {
				view.href = ( links.getAttribute( 'data-record' ) || '' ).replace( '__ID__', to );
			}

			links.hidden = false;
		} );
	}

	/**
	 * Put the chosen client's address wherever one is printed.
	 *
	 * The document draws it from the record when the page is built, so choosing
	 * somebody else left the last client's address sitting under the new one's
	 * name — a document addressed to one company at another's premises, and it
	 * stayed that way until the page was reloaded.
	 */
	function showAddress( lines ) {
		Array.prototype.forEach.call( document.querySelectorAll( '[data-pr-address]' ), function ( where ) {
			Array.prototype.forEach.call( where.querySelectorAll( '.pr-party-line' ), function ( line ) {
				line.remove();
			} );

			( lines || [] ).forEach( function ( text ) {
				var line = document.createElement( 'span' );
				line.className = 'pr-party-line';
				line.textContent = text;
				where.appendChild( line );
			} );
		} );
	}

	function showClear( one ) {
		if ( one.clear ) {
			one.clear.hidden = chosenId.value === '' || chosenId.value === '0';
		}
	}

	function open( one ) {
		one.list.hidden = false;
		one.box.setAttribute( 'aria-expanded', 'true' );
	}

	function close( one ) {
		window.clearTimeout( one.timer );
		one.list.hidden = true;
		one.list.innerHTML = '';
		one.options = [];
		one.active = -1;
		one.box.setAttribute( 'aria-expanded', 'false' );
		one.box.removeAttribute( 'aria-activedescendant' );
	}

	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', ready );
	} else {
		ready();
	}
}() );
