<?php
/**
 * Changing a document's status without saving the whole form.
 *
 * @package PoliteReminder;
 */

declare( strict_types=1 );

namespace PoliteReminder\Admin;

use PoliteReminder\Domain\Document;
use PoliteReminder\Domain\DocumentStatus;
use PoliteReminder\Domain\DocumentType;
use PoliteReminder\Domain\Event;
use PoliteReminder\Repository\ClientRepository;
use PoliteReminder\Repository\DocumentRepository;
use PoliteReminder\Repository\EventStore;

defined( 'ABSPATH' ) || exit;

/**
 * Setting a status is a decision, not an edit.
 *
 * A client rings up and says yes; recording that should not mean saving a
 * document you were half way through changing, nor should it be lost because
 * you wandered off without pressing Save. So the dropdown writes it straight
 * away and leaves everything else alone.
 */
final class StatusUpdate {

	public const ACTION = 'polite_reminder_set_status';
	public const NONCE  = 'polite_reminder_status';

	private DocumentRepository $documents;

	public function __construct( ?DocumentRepository $documents = null ) {
		$this->documents = $documents ?? new DocumentRepository();
	}

	public function register(): void {
		add_action( 'wp_ajax_' . self::ACTION, [ $this, 'handle' ] );
	}

	public function handle(): void {
		if ( ! current_user_can( Menu::CAPABILITY ) ) {
			wp_send_json_error( [ 'message' => __( 'Not allowed.', 'polite-reminder' ) ], 403 );
		}

		check_ajax_referer( self::NONCE );

		// What the issue dialog chose, read here under the check above and handed over.
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- verified above.
		IssueDialog::choose(
			isset( $_POST['pr_issue'] ) ? sanitize_key( wp_unslash( $_POST['pr_issue'] ) ) : '',
			isset( $_POST['pr_issue_to'] ) ? (array) map_deep( wp_unslash( $_POST['pr_issue_to'] ), 'sanitize_email' ) : []
		);
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		$id     = isset( $_POST['document'] ) ? (int) $_POST['document'] : 0;
		$status = isset( $_POST['status'] ) ? sanitize_key( wp_unslash( $_POST['status'] ) ) : '';

		$document = $id > 0 ? $this->documents->find( $id ) : null;

		if ( ! $document instanceof Document ) {
			wp_send_json_error( [ 'message' => __( 'That document no longer exists.', 'polite-reminder' ) ], 404 );
		}

		if ( ! DocumentStatus::can_become( $document, $status ) ) {
			wp_send_json_error( [ 'message' => __( 'That is not a status this document can be set to.', 'polite-reminder' ) ], 400 );
		}

		$saved = $this->documents->set_status( $document, $status );
		$shown = $saved->display_status();

		// In the history, as the editor's Save records it: a status set from the list left no trace.
		if ( $saved->status !== $document->status ) {
			( new EventStore() )->change(
				Event::DOCUMENT,
				(int) $saved->id,
				[
					[
						'label' => __( 'Status', 'polite-reminder' ),
						'from'  => DocumentStatus::label( $document->status, $document->type ),
						'to'    => DocumentStatus::label( $saved->status, $saved->type ),
					],
				]
			);
		}

		wp_send_json_success(
			[
				'status'      => $saved->status,
				'shown'       => $shown,
				'label'       => DocumentStatus::label( $shown, $saved->type ),
				'tone'        => DocumentStatus::tone( $shown ),
				'description' => DocumentStatus::description( $shown, $saved->type ),
				/*
				 * No message. A status that saved says so by being the status
				 * it now is: the chip repaints in front of the pointer that
				 * just changed it. A sentence repeating that is a second thing
				 * to read and then wait out.
				 *
				 * A refusal still sends one, because a refusal has nothing
				 * that shows it — the control goes back to what it was, which
				 * looks exactly like nothing having happened.
				 */
				'derived'     => $shown !== $saved->status,
				// Issued, and its email could not be sent: the one success that is said, because nothing else shows it.
				'unsent'      => [] !== \PoliteReminder\Mail\Notifier::unannounced( (int) $saved->id ),
				// Asked for by the list only: the editor shows the document itself.
				'row'         => empty( $_POST['row'] ) ? '' : ( new DocumentsListTable(
					$this->documents,
					new ClientRepository(),
					Kind::of( DocumentType::ESTIMATE === $saved->type ? DocumentType::ESTIMATE : DocumentType::INVOICE ),
					null,
					'',
					null,
					'polite-reminder-list'
				) )->row( $saved ),
			]
		);
	}
}
