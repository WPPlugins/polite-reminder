/**
 * The client's page: one form, saved by its one Save. What is here is the
 * small things around the fields — a person has no contact, "everything"
 * ticks every email, a site user found by searching, the history narrowed
 * in place, and the actions on a person done without leaving the page.
 */
( function () {
	'use strict';

	var config = window.PoliteReminderClient;

	if ( ! config ) {
		return;
	}

	function failed( where ) {
		var old = where.querySelector( '.pr-edit-failed' );

		if ( old ) {
			old.remove();
		}

		var note = document.createElement( 'div' );
		var text = document.createElement( 'p' );

		note.className = 'notice notice-error inline pr-edit-failed';
		note.setAttribute( 'role', 'alert' );
		text.textContent = config.failed;
		note.appendChild( text );
		where.prepend( note );
	}

	/* ---------------------------------------------------------------------
	 * The details: a business has a contact, a person does not
	 * ------------------------------------------------------------------ */

	function syncType( root ) {
		var type = root.querySelector( 'select[name=type]' );

		if ( ! type ) {
			return;
		}

		var individual = 'individual' === type.value;
		var label = root.querySelector( '.pr-name-label' );

		if ( label ) {
			label.textContent = individual ? config.names.individual : config.names.business;
		}

		root.querySelectorAll( '.pr-business-only' ).forEach( function ( row ) {
			row.hidden = individual;
		} );
	}

	document.addEventListener( 'change', function ( event ) {
		if ( event.target.matches( 'select[name=type]' ) ) {
			syncType( event.target.closest( 'form' ) );
		}

		if ( event.target.matches( '.pr-default-toggle' ) ) {
			syncDefaults( event.target.closest( '.pr-events' ) );
		}
	} );

	/* ---------------------------------------------------------------------
	 * People
	 * ------------------------------------------------------------------ */

	function syncDefaults( root ) {
		if ( ! root ) {
			return;
		}

		root.querySelectorAll( '.pr-default-toggle' ).forEach( function ( toggle ) {
			var cell = toggle.closest( '.pr-events' );

			cell.querySelectorAll( 'input[type=checkbox]:not(.pr-default-toggle)' ).forEach( function ( box ) {
				// Everything means every one of them: shown ticked, and held there.
				if ( toggle.checked ) {
					box.checked = true;
				}

				box.disabled = toggle.checked;
			} );

			cell.classList.toggle( 'pr-events-all', toggle.checked );
		} );
	}

	/** A site user to add, searched for rather than listed: a list stopped at 500 with no warning. */
	var searchTimer = null;
	var searching = null;

	document.addEventListener( 'input', function ( event ) {
		if ( ! event.target.matches( '#pr-user-search' ) ) {
			return;
		}

		var search = event.target;
		var results = document.getElementById( 'pr-user-results' );
		var term = search.value.trim();

		window.clearTimeout( searchTimer );

		if ( term.length < 2 ) {
			results.hidden = true;
			results.innerHTML = '';
			search.setAttribute( 'aria-expanded', 'false' );

			return;
		}

		searchTimer = window.setTimeout( function () {
			if ( searching ) {
				searching.abort();
			}

			searching = new AbortController();

			var url = config.ajaxUrl
				+ '?action=' + encodeURIComponent( config.users.action )
				+ '&_wpnonce=' + encodeURIComponent( config.users.nonce )
				+ '&term=' + encodeURIComponent( term );

			fetch( url, { credentials: 'same-origin', signal: searching.signal } )
				.then( function ( r ) {
					return r.json();
				} )
				.then( function ( payload ) {
					var found = ( payload && payload.data && payload.data.results ) || [];

					results.innerHTML = '';

					if ( ! found.length ) {
						var none = document.createElement( 'li' );
						none.className = 'pr-user-none';
						none.textContent = config.users.none;
						results.appendChild( none );
					}

					found.forEach( function ( user ) {
						var item = document.createElement( 'li' );
						item.setAttribute( 'role', 'option' );
						item.tabIndex = 0;
						item.innerHTML = '<strong></strong><span></span>';
						item.querySelector( 'strong' ).textContent = user.name;
						item.querySelector( 'span' ).textContent = user.login + ' · ' + user.email;
						item.pr_user = user;
						results.appendChild( item );
					} );

					results.hidden = false;
					search.setAttribute( 'aria-expanded', 'true' );
				} )
				.catch( function () {} );
		}, 250 );
	} );

	function chooseUser( user ) {
		var search = document.getElementById( 'pr-user-search' );
		var chosen = document.querySelector( '.pr-user-chosen' );

		document.getElementById( 'pr-new-user' ).value = user ? String( user.id ) : '0';
		chosen.querySelector( '.pr-user-chosen-name' ).textContent = user ? user.name + ' (' + user.login + ')' : '';
		chosen.hidden = ! user;
		search.hidden = !! user;
		search.value = '';
		document.getElementById( 'pr-user-results' ).hidden = true;
		search.setAttribute( 'aria-expanded', 'false' );
	}

	document.addEventListener( 'click', function ( event ) {
		var option = event.target.closest( '.pr-user-results li[role=option]' );

		if ( option ) {
			chooseUser( option.pr_user );

			return;
		}

		if ( event.target.closest( '.pr-user-clear' ) ) {
			chooseUser( null );

			return;
		}

		if ( ! event.target.closest( '.pr-user-search' ) ) {
			var results = document.getElementById( 'pr-user-results' );

			if ( results ) {
				results.hidden = true;
			}
		}
	} );

	document.addEventListener( 'keydown', function ( event ) {
		var option = event.target.closest && event.target.closest( '.pr-user-results li[role=option]' );

		if ( option && ( 'Enter' === event.key || ' ' === event.key ) ) {
			event.preventDefault();
			chooseUser( option.pr_user );
		}
	} );

	/* ---------------------------------------------------------------------
	 * The history, narrowed and lengthened in place
	 * ------------------------------------------------------------------ */

	document.addEventListener( 'click', function ( event ) {
		var filter = event.target.closest( '.pr-timeline-filter' );

		if ( filter ) {
			event.preventDefault();

			var wrap = filter.closest( '.inside' );
			var kind = filter.getAttribute( 'data-filter' );

			wrap.querySelectorAll( '.pr-timeline-filter' ).forEach( function ( link ) {
				var on = link === filter;

				link.classList.toggle( 'current', on );

				if ( on ) {
					link.setAttribute( 'aria-current', 'true' );
				} else {
					link.removeAttribute( 'aria-current' );
				}
			} );

			wrap.querySelectorAll( '.pr-timeline-entry' ).forEach( function ( entry ) {
				var matches = '' === kind || entry.getAttribute( 'data-kind' ) === kind;
				var later = entry.hasAttribute( 'data-later' ) && ! wrap.hasAttribute( 'data-all' ) && '' === kind;

				entry.hidden = ! matches || later;
			} );

			var moreLink = wrap.querySelector( '.pr-timeline-more' );

			if ( moreLink ) {
				moreLink.hidden = '' !== kind || wrap.hasAttribute( 'data-all' );
			}

			return;
		}

		var more = event.target.closest( '[data-pr-more]' );

		if ( more ) {
			var holder = more.closest( '.inside' );

			holder.setAttribute( 'data-all', '' );
			holder.querySelectorAll( '.pr-timeline-entry[data-later]' ).forEach( function ( entry ) {
				entry.hidden = false;
			} );
			more.closest( '.pr-timeline-more' ).hidden = true;
		}
	} );

	/* ---------------------------------------------------------------------
	 * People's actions, done in place
	 *
	 * Remove on a row, the links an add-on puts in its column, and Add: each is posted and
	 * answered with the People panel drawn again. Only what the action
	 * changed is taken from it — the message, each row's state in that column,
	 * rows gone and rows new — so anything ticked on the page and not yet
	 * saved stays as it is.
	 * ------------------------------------------------------------------ */

	function send( args ) {
		var body = new FormData();

		args.client = String( config.client );
		Object.keys( args ).forEach( function ( key ) {
			body.append( key, args[ key ] );
		} );

		return fetch( config.ajaxUrl, { method: 'POST', credentials: 'same-origin', body: body } )
			.then( function ( response ) {
				return response.json();
			} )
			.then( function ( payload ) {
				if ( ! payload || ! payload.success ) {
					throw new Error( 'refused' );
				}

				return payload.data;
			} );
	}

	function reconcile( panel, html ) {
		var drawn = document.createElement( 'div' );
		var list = panel.querySelector( '.pr-people-list' );
		var fresh = null;

		drawn.innerHTML = html;
		fresh = drawn.querySelector( '.pr-people-list' );
		panel.querySelector( '.pr-people-said' ).innerHTML = drawn.querySelector( '.pr-people-said' ).innerHTML;

		if ( ! list || ! fresh ) {
			if ( fresh ) {
				panel.querySelector( '.pr-people-said' ).after( fresh );
				syncDefaults( fresh );
			}

			return;
		}

		list.querySelectorAll( '[data-pr-row]' ).forEach( function ( row ) {
			var again = fresh.querySelector( '[data-pr-row="' + row.getAttribute( 'data-pr-row' ) + '"]' );
			var state = row.querySelector( '.pr-person-state' );

			if ( ! again ) {
				row.remove();

				return;
			}

			if ( state && again.querySelector( '.pr-person-state' ) ) {
				state.innerHTML = again.querySelector( '.pr-person-state' ).innerHTML;
			}
		} );

		// Somebody new goes where the server put them, after whoever they follow.
		var after = list.querySelector( '.pr-person-head' );

		fresh.querySelectorAll( '[data-pr-row]' ).forEach( function ( row ) {
			var here = list.querySelector( '[data-pr-row="' + row.getAttribute( 'data-pr-row' ) + '"]' );

			if ( ! here ) {
				here = document.importNode( row, true );
				after.after( here );
				syncDefaults( here );
			}

			after = here;
		} );
	}

	document.addEventListener( 'click', function ( event ) {
		var link = event.target.closest( 'a[data-pr-ajax]' );

		if ( ! link ) {
			return;
		}

		event.preventDefault();

		var confirmText = link.getAttribute( 'data-pr-confirm' );

		if ( confirmText && ! window.confirm( confirmText ) ) {
			return;
		}

		var args = {};

		try {
			args = JSON.parse( link.getAttribute( 'data-pr-args' ) || '{}' );
		} catch ( e ) {}

		args.action = link.getAttribute( 'data-pr-ajax' );
		args._ajax_nonce = link.getAttribute( 'data-pr-nonce' );

		var panel = link.closest( '[data-pr-panel=people]' );

		link.classList.add( 'pr-busy' );

		send( args ).then( function ( result ) {
			reconcile( panel, result.html );
		} ).catch( function () {
			link.classList.remove( 'pr-busy' );
			failed( panel.querySelector( '.pr-people-said' ) );
		} );
	} );

	function addPerson( button ) {
		var panel = button.closest( '[data-pr-panel=people]' );
		var said = panel.querySelector( '.pr-people-add-said' );
		var name = panel.querySelector( '#pr-new-name' );
		var email = panel.querySelector( '#pr-new-email' );
		var user = panel.querySelector( '#pr-new-user' );

		button.disabled = true;
		said.innerHTML = '';

		send( {
			action: button.getAttribute( 'data-pr-add' ),
			_ajax_nonce: button.getAttribute( 'data-pr-nonce' ),
			new_name: name.value,
			new_email: email.value,
			new_wp_user_id: user.value
		} ).then( function ( result ) {
			button.disabled = false;

			if ( result.error ) {
				var note = document.createElement( 'div' );
				var text = document.createElement( 'p' );

				note.className = 'notice notice-error inline';
				note.setAttribute( 'role', 'alert' );
				text.textContent = result.error;
				note.appendChild( text );
				said.appendChild( note );

				return;
			}

			reconcile( panel, result.html );
			name.value = '';
			email.value = '';
			chooseUser( null );
			name.focus();
		} ).catch( function () {
			button.disabled = false;
			failed( said );
		} );
	}

	document.addEventListener( 'click', function ( event ) {
		var button = event.target.closest( '[data-pr-add]' );

		if ( button ) {
			event.preventDefault();
			addPerson( button );
		}
	} );

	// Enter in somebody new's fields adds them, rather than saving the page.
	document.addEventListener( 'keydown', function ( event ) {
		if ( 'Enter' === event.key && event.target.matches && event.target.matches( '#pr-new-name, #pr-new-email' ) ) {
			event.preventDefault();
			addPerson( event.target.closest( '[data-pr-panel=people]' ).querySelector( '[data-pr-add]' ) );
		}
	} );

	/* ---------------------------------------------------------------------
	 * A client that cannot be deleted: Delete says why, where notices go
	 * ------------------------------------------------------------------ */

	document.addEventListener( 'click', function ( event ) {
		var blocked = event.target.closest( '[data-pr-blocked]' );

		if ( ! blocked ) {
			return;
		}

		event.preventDefault();

		var old = document.querySelector( '.pr-delete-blocked' );
		var note = document.createElement( 'div' );
		var text = document.createElement( 'p' );

		if ( old ) {
			old.remove();
		}

		note.className = 'notice notice-error pr-delete-blocked';
		note.setAttribute( 'role', 'alert' );
		text.textContent = blocked.getAttribute( 'data-pr-blocked' );
		note.appendChild( text );
		document.querySelector( '.wp-header-end' ).after( note );
	} );

	document.querySelectorAll( '#pr-client-form' ).forEach( function ( form ) {
		syncType( form );
		syncDefaults( form );
	} );

	/*
	 * The state and ZIP code labels, renamed for the country as it is picked
	 * (D26) - from the words the country select carries, as Company Info does.
	 */
	document.querySelectorAll( 'select[data-pr-address-labels]' ).forEach( function ( country ) {
		var words = JSON.parse( country.getAttribute( 'data-pr-address-labels' ) );

		function rename( field, list ) {
			var label = document.querySelector( 'label[for="' + field + '"]' );

			if ( label ) {
				label.textContent = list[ country.value ] || list[ '' ];
			}
		}

		country.addEventListener( 'change', function () {
			rename( 'pr-address_region', words.region );
			rename( 'pr-address_postcode', words.postcode );
		} );
	} );
}() );
