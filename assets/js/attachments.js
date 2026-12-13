/**
 * Choosing files for a document.
 *
 * Everything here is form state. Picking a file adds a row, removing one takes
 * it away, and neither touches the database — the set of attachments is
 * whatever the form says when Save is pressed, the same as every other field
 * on the screen.
 *
 * There are two views of that one list: the section on the document and the
 * panel beside it. Only one of them carries the fields that get submitted —
 * every row in both would post every file twice — so what happens in either
 * has to happen in both. This is the same arrangement field-sync uses for the
 * text pairs, written out here because a list is added to and removed from
 * rather than typed into.
 */
( function () {
	'use strict';

	var strings = window.PoliteReminderFiles || {};

	var views = Array.prototype.slice.call( document.querySelectorAll( '[data-pr-files]' ) );

	if ( ! views.length ) {
		return;
	}

	/**
	 * One view: its list, its message, and the row it copies.
	 *
	 * The markup for a row comes from a row, not from a string in here — each
	 * view ships a hidden one to clone, so the two views keep their own shapes
	 * without this knowing anything about either.
	 */
	var panes = views.map( function ( view ) {
		var list = view.querySelector( '[data-pr-file-list]' );
		var template = view.querySelector( '[data-pr-file-template]' );

		if ( template ) {
			template.parentNode.removeChild( template );
			template.removeAttribute( 'data-pr-file-template' );
			template.removeAttribute( 'hidden' );
		}

		return {
			view: view,
			list: list,
			empty: view.querySelector( '[data-pr-files-empty]' ),
			template: template,
		};
	} ).filter( function ( pane ) {
		return pane.list && pane.template;
	} );

	if ( ! panes.length ) {
		return;
	}

	function attached() {
		return Array.prototype.map.call(
			panes[ 0 ].list.querySelectorAll( '[data-pr-file]' ),
			function ( row ) {
				return parseInt( row.getAttribute( 'data-pr-file' ), 10 );
			}
		);
	}

	function settle() {
		panes.forEach( function ( pane ) {
			var any = pane.list.querySelectorAll( '[data-pr-file]' ).length > 0;

			pane.list.hidden = ! any;

			if ( pane.empty ) {
				pane.empty.hidden = any;
			}
		} );
	}

	function row( pane, file ) {
		var item = pane.template.cloneNode( true );
		var name = item.querySelector( '.pr-file-name, .pr-doc-file-name' );
		var kind = item.querySelector( '.pr-file-kind, .pr-doc-file-kind' );
		var size = item.querySelector( '.pr-file-size, .pr-doc-file-size' );
		var link = item.querySelector( 'a' );
		var id = item.querySelector( 'input[type="hidden"]' );

		item.setAttribute( 'data-pr-file', String( file.id ) );

		if ( id ) {
			id.value = String( file.id );
			id.disabled = false;
		}

		if ( name ) {
			name.textContent = file.name;
		}

		if ( link ) {
			link.href = file.url;
		}

		if ( kind ) {
			kind.textContent = file.kind;
		}

		if ( size ) {
			size.textContent = file.size;
		}

		return item;
	}

	function add( file ) {
		panes.forEach( function ( pane ) {
			pane.list.appendChild( row( pane, file ) );
		} );
	}

	function drop( id ) {
		panes.forEach( function ( pane ) {
			var item = pane.list.querySelector( '[data-pr-file="' + id + '"]' );

			if ( item ) {
				item.parentNode.removeChild( item );
			}
		} );
	}

	/**
	 * What the library hands back, in the shape a row wants.
	 *
	 * The size and the kind are worked out here rather than asked of the
	 * server, so a file appears the moment it is chosen. They are the same two
	 * values PHP writes on the next page load, from the same two facts — the
	 * filename and the byte count — so the row does not change under you when
	 * the page is saved.
	 */
	function describe( item ) {
		var attributes = item.toJSON ? item.toJSON() : item;
		var filename = attributes.filename || attributes.name || '';
		var dot = filename.lastIndexOf( '.' );

		return {
			id: attributes.id,
			name: attributes.title || filename,
			url: attributes.url || '',
			kind: dot > -1 ? filename.slice( dot + 1 ).toUpperCase().slice( 0, 5 ) : '',
			size: attributes.filesizeHumanReadable || '',
		};
	}

	var frame = null;

	function choose() {
		if ( ! window.wp || ! window.wp.media ) {
			window.alert( strings.missing || 'The media library is not available on this screen.' );

			return;
		}

		/*
		 * One frame, opened again. Making a new one per click leaks a modal
		 * and its listeners every time, and the library takes a moment to
		 * build.
		 */
		if ( ! frame ) {
			frame = window.wp.media( {
				title: strings.title || 'Choose files',
				button: { text: strings.button || 'Attach' },
				multiple: 'add',
			} );

			frame.on( 'select', function () {
				var already = attached();

				frame.state().get( 'selection' ).forEach( function ( item ) {
					var file = describe( item );

					// Selecting the same file twice is one attachment. It is
					// the same file.
					if ( ! file.id || already.indexOf( file.id ) > -1 ) {
						return;
					}

					already.push( file.id );
					add( file );
				} );

				settle();
			} );
		}

		frame.open();
	}

	/*
	 * Delegated from the page rather than bound per button, because both views
	 * offer both actions and rows come and go.
	 */
	document.addEventListener( 'click', function ( event ) {
		if ( ! event.target.closest ) {
			return;
		}

		if ( event.target.closest( '[data-pr-file-add]' ) ) {
			event.preventDefault();
			choose();

			return;
		}

		var remove = event.target.closest( '[data-pr-file-remove]' );

		if ( ! remove ) {
			return;
		}

		event.preventDefault();

		var item = remove.closest( '[data-pr-file]' );

		if ( item ) {
			drop( item.getAttribute( 'data-pr-file' ) );
			settle();
		}
	} );

	settle();
}() );
