/**
 * The trail, swapped in place rather than reloaded.
 *
 * Choosing a kind of entry or a page of them was a link, and a link reloads
 * the screen: a note half written in the box above went with it, and so did
 * every other unsaved change on a form that is mostly fields.
 *
 * The links are left as links and their clicks intercepted, so a browser that
 * never runs this navigates as it always did. The address is kept in step with
 * pushState, which means a filtered trail is still a place you can send
 * somebody and Back still does what Back should.
 */
( function () {
	'use strict';

	var config = window.PoliteReminderTrail || {};

	function region() {
		return document.querySelector( '[data-pr-trail]' );
	}

	/**
	 * The view a link is asking for, read off its own address.
	 */
	function asked( href ) {
		var url = new URL( href, window.location.origin );

		return {
			history: url.searchParams.get( 'history' ) || '',
			page: url.searchParams.get( 'history_page' ) || '1'
		};
	}

	function load( view, then ) {
		var box = region();

		if ( ! box ) {
			return;
		}

		/*
		 * Marked as loading rather than emptied. Emptying it collapses the
		 * panel and everything below jumps up the page, which for a swap that
		 * takes a moment is a worse read than the old entries sitting there a
		 * moment longer.
		 */
		box.setAttribute( 'aria-busy', 'true' );

		var body = new URLSearchParams();

		body.set( 'action', config.action || '' );
		body.set( '_ajax_nonce', config.nonce || '' );
		body.set( 'document', config.document || '0' );
		body.set( 'history', view.history );
		body.set( 'history_page', view.page );

		window.fetch( config.ajaxUrl, {
			method: 'POST',
			credentials: 'same-origin',
			headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' },
			body: body.toString()
		} )
			.then( function ( response ) {
				return response.json();
			} )
			.then( function ( said ) {
				if ( ! said || ! said.success || ! said.data || 'string' !== typeof said.data.html ) {
					throw new Error( 'no trail' );
				}

				box.innerHTML = said.data.html;
				box.removeAttribute( 'aria-busy' );

				if ( then ) {
					then();
				}
			} )
			.catch( function () {
				/*
				 * Left to the link. Something is wrong with the request and
				 * the address it was going to still works, so the fallback is
				 * the thing the click would have done anyway.
				 */
				box.removeAttribute( 'aria-busy' );
				window.location.href = view.href || window.location.href;
			} );
	}

	function onClick( event ) {
		if ( event.defaultPrevented || event.metaKey || event.ctrlKey || event.shiftKey || 1 === event.button ) {
			return;
		}

		var box = region();

		if ( ! box ) {
			return;
		}

		var link = event.target.closest ? event.target.closest( 'a' ) : null;

		if ( ! link || ! box.contains( link ) ) {
			return;
		}

		// Only the two sets of links the trail draws for itself.
		if ( ! link.closest( '.pr-history-filters' ) && ! link.closest( '.pr-history-pages' ) ) {
			return;
		}

		event.preventDefault();

		var view = asked( link.href );

		view.href = link.href;

		load( view, function () {
			window.history.pushState( { prTrail: true }, '', link.href );
		} );
	}

	function onPop() {
		if ( ! region() ) {
			return;
		}

		// Back and Forward move between views of the trail, so the trail has
		// to follow them — pushing an address and then ignoring it is worse
		// than never having pushed one.
		load( asked( window.location.href ) );
	}

	function start() {
		if ( ! window.fetch || ! window.URLSearchParams || ! config.ajaxUrl ) {
			return;
		}

		document.addEventListener( 'click', onClick );
		window.addEventListener( 'popstate', onPop );
	}

	if ( 'loading' === document.readyState ) {
		document.addEventListener( 'DOMContentLoaded', start );
	} else {
		start();
	}
}() );
