<?php
/**
 * Looking at another part of a document's trail without reloading the screen.
 *
 * @package PoliteReminder
 */

declare( strict_types=1 );

namespace PoliteReminder\Admin;

use PoliteReminder\Admin\View\DocumentForm;
use PoliteReminder\Domain\Document;
use PoliteReminder\Repository\ClientRepository;
use PoliteReminder\Repository\DocumentRepository;

defined( 'ABSPATH' ) || exit;

/**
 * Choosing a kind of entry, or a page of them, is reading — not editing.
 *
 * It was a link, which reloaded the whole screen: a note half written in the
 * box above the trail went with it, and so did every other unsaved change on
 * a form that is mostly fields. Looking at what happened to a document should
 * not cost you what you were in the middle of saying about it.
 *
 * The links are still links. This answers with the markup they would have
 * arrived at, and the script puts it in place of the trail; with no script
 * they navigate as before and nothing is lost but the convenience.
 */
final class HistoryTrail {

	public const ACTION = 'polite_reminder_trail';
	public const NONCE  = 'polite_reminder_trail';

	private DocumentRepository $documents;

	private ClientRepository $clients;

	public function __construct( ?DocumentRepository $documents = null, ?ClientRepository $clients = null ) {
		$this->documents = $documents ?? new DocumentRepository();
		$this->clients   = $clients ?? new ClientRepository();
	}

	public function register(): void {
		add_action( 'wp_ajax_' . self::ACTION, [ $this, 'handle' ] );
	}

	public function handle(): void {
		if ( ! current_user_can( Menu::CAPABILITY ) ) {
			wp_send_json_error( [ 'message' => __( 'Not allowed.', 'polite-reminder' ) ], 403 );
		}

		check_ajax_referer( self::NONCE );

		$id = isset( $_POST['document'] ) ? (int) $_POST['document'] : 0;

		$document = $id > 0 ? $this->documents->find( $id ) : null;

		if ( ! $document instanceof Document ) {
			wp_send_json_error( [ 'message' => __( 'That document no longer exists.', 'polite-reminder' ) ], 404 );
		}

		$filter = isset( $_POST['history'] ) ? sanitize_key( wp_unslash( $_POST['history'] ) ) : '';

		/*
		 * A kind it does not recognise is read as "everything" rather than
		 * refused. The links only ever send the kinds that exist, so anything
		 * else is a hand-made request, and the honest answer to "show me the
		 * xyz entries" is the whole trail.
		 */
		if ( ! DocumentForm::is_history_kind( $filter ) ) {
			$filter = '';
		}

		$page = isset( $_POST['history_page'] ) ? max( 1, (int) $_POST['history_page'] ) : 1;

		/*
		 * Rendered with the kind the document is, because the markup carries
		 * links back to its own screen: asked as an estimate, an invoice's
		 * pager would point at the estimates list.
		 */
		$form = new DocumentForm( $this->documents, $this->clients, null, Kind::of( $document->type ) );

		/*
		 * Caught and closed before the answer is sent, not inside the call
		 * that sends it. wp_send_json() ends the request from inside whatever
		 * buffer is open, and a buffer still open at that point is one nobody
		 * closes.
		 */
		$level = ob_get_level();

		ob_start();
		$form->trail( $id, $filter, $page );

		$html = ob_get_level() > $level ? (string) ob_get_clean() : '';

		wp_send_json_success( [ 'html' => $html ] );
	}
}
