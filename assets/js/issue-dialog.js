/**
 * The question before a document is issued to Pending when that emails the
 * client: who it goes to, and Issue without sending. Shared by the editor
 * (status.js) and the lists (list-status.js); PHP's side is
 * Admin\IssueDialog.
 *
 * window.PoliteReminderIssue.ask( client, type ) resolves to null for
 * Cancel, or to { how, to }: how is 'send' or 'quiet', or '' when there was
 * nothing to ask (the notification is off, or nobody receives it), and to is
 * the addresses left ticked.
 */
( function () {
	'use strict';

	var settings = window.PoliteReminderIssueDialog || {};

	function element( tag, className, text ) {
		var made = document.createElement( tag );

		if ( className ) {
			made.className = className;
		}

		if ( undefined !== text ) {
			made.textContent = text;
		}

		return made;
	}

	function button( text, primary ) {
		var made = element( 'button', 'button' + ( primary ? ' button-primary' : '' ), text );
		made.type = 'button';

		return made;
	}

	// Links open in a new tab: leaving here would lose what is typed in the editor.
	function link( href, text, className ) {
		var made = element( 'a', className || '', text );
		made.href = href;
		made.target = '_blank';
		made.rel = 'noopener';

		return made;
	}

	function draw( question, settle ) {
		var dialog = element( 'dialog', 'pr-dialog pr-issue' );
		dialog.setAttribute( 'aria-labelledby', 'pr-issue-title' );

		var title = element( 'h2', 'pr-dialog-title', question.title );
		title.id = 'pr-issue-title';
		dialog.appendChild( title );

		var body = element( 'div', 'pr-dialog-body' );
		var lead = element( 'p', 'pr-issue-lead' );
		lead.appendChild( document.createTextNode( question.before ) );
		lead.appendChild( link( question.settings, question.name ) );
		lead.appendChild( document.createTextNode( question.after ) );
		body.appendChild( lead );

		var list = element( 'ul', 'pr-issue-list' );
		var boxes = [];

		question.people.forEach( function ( person ) {
			var row = element( 'li' );
			var label = element( 'label' );
			var box = element( 'input' );
			box.type = 'checkbox';
			box.checked = true;
			box.value = person.address;
			boxes.push( box );

			var words = element( 'span' );

			if ( person.name ) {
				words.appendChild( element( 'span', 'pr-issue-name', person.name ) );
			}

			words.appendChild( element( 'span', person.name ? 'pr-issue-address' : 'pr-issue-name', person.address ) );
			label.appendChild( box );
			label.appendChild( words );
			row.appendChild( label );
			list.appendChild( row );
		} );

		body.appendChild( list );
		dialog.appendChild( body );

		var acts = element( 'div', 'pr-dialog-acts' );
		var cancel = button( settings.cancel || 'Cancel' );
		var quiet = button( settings.quiet || 'Issue without sending' );
		var send = button( settings.send || 'Issue and send', true );

		acts.appendChild( link( question.contacts, question.edit, 'pr-issue-edit' ) );
		acts.appendChild( cancel );
		acts.appendChild( quiet );
		acts.appendChild( send );
		dialog.appendChild( acts );

		// Nobody ticked is not a send: the button that says it sends waits for somebody.
		list.addEventListener( 'change', function () {
			send.disabled = ! boxes.some( function ( box ) {
				return box.checked;
			} );
		} );

		var answered = false;

		function answer( value ) {
			if ( answered ) {
				return;
			}

			answered = true;
			dialog.close();
			dialog.remove();
			settle( value );
		}

		cancel.addEventListener( 'click', function () {
			answer( null );
		} );

		quiet.addEventListener( 'click', function () {
			answer( { how: 'quiet', to: [] } );
		} );

		send.addEventListener( 'click', function () {
			answer( {
				how: 'send',
				to: boxes.filter( function ( box ) {
					return box.checked;
				} ).map( function ( box ) {
					return box.value;
				} ),
			} );
		} );

		// Escape is Cancel.
		dialog.addEventListener( 'close', function () {
			answer( null );
		} );

		// Inside .wrap, where the dialog's styles are.
		( document.querySelector( '.wrap' ) || document.body ).appendChild( dialog );
		dialog.showModal();
		send.focus();
	}

	function ask( client, type ) {
		var body = new window.FormData();
		body.append( 'action', settings.action || '' );
		body.append( '_wpnonce', settings.nonce || '' );
		body.append( 'client', String( client || 0 ) );
		body.append( 'type', type || '' );

		return window.fetch( settings.ajaxUrl || '', {
			method: 'POST',
			credentials: 'same-origin',
			body: body,
		} ).then( function ( response ) {
			return response.json();
		} ).then( function ( result ) {
			if ( ! result || ! result.success ) {
				throw new Error( 'refused' );
			}

			if ( ! result.data.ask ) {
				return { how: '', to: [] };
			}

			return new Promise( function ( settle ) {
				draw( result.data, settle );
			} );
		} );
	}

	window.PoliteReminderIssue = { ask: ask };
}() );
