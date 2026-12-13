<?php
/**
 * Estimates screen.
 *
 * @package PoliteReminder
 */

declare( strict_types=1 );

namespace PoliteReminder\Admin\Screen;

use PoliteReminder\Support\Words;

use PoliteReminder\Admin\DocumentsListTable;
use PoliteReminder\Admin\Kind;
use PoliteReminder\Admin\FormState;
use PoliteReminder\Admin\IssueDialog;
use PoliteReminder\Admin\Menu;
use PoliteReminder\Admin\StatusUpdate;
use PoliteReminder\Admin\View\DocumentForm;
use PoliteReminder\Domain\AcceptAction;
use PoliteReminder\Domain\Client;
use PoliteReminder\Domain\Document;
use PoliteReminder\Domain\DocumentStatus;
use PoliteReminder\Domain\DocumentLine;
use PoliteReminder\Domain\DocumentType;
use PoliteReminder\Domain\LineInput;
use PoliteReminder\Domain\Money;
use PoliteReminder\Domain\Payment;
use PoliteReminder\Domain\Totals;
use PoliteReminder\Domain\DocumentDiff;
use PoliteReminder\Domain\Event;
use PoliteReminder\Mail\Notifier;
use PoliteReminder\Repository\RecipientRepository;
use PoliteReminder\Support\Notifications;
use PoliteReminder\Repository\EventStore;
use PoliteReminder\Support\Attachments;
use PoliteReminder\Repository\ClientRepository;
use PoliteReminder\Repository\DocumentRepository;
use PoliteReminder\Repository\PaymentRepository;
use PoliteReminder\Support\Decimal;
use PoliteReminder\Support\Numbering;
use PoliteReminder\Support\Input;
use PoliteReminder\Support\RichText;
use PoliteReminder\Support\PublicLink;
use PoliteReminder\Support\Settings;
use PoliteReminder\Support\Html;

defined( 'ABSPATH' ) || exit;

/**
 * Listing, creating and editing estimates.
 */
final class Documents {

	public const SAVE_ACTION = 'polite_reminder_save_estimate';

	/**
	 * The fields the editor is drawn again from after a refused save. Only
	 * these are read for it; the lines are read separately (Input::lines()).
	 */
	private const REDRAWN = [
		'subject',
		'client_id',
		'number',
		'reference',
		'issue_date',
		'valid_until',
		'due_date',
		'notes',
		'terms',
		'status',
		'public_token',
		'access_password',
		'accept_action',
		'accept_redirect',
		'change_type',
		'new_note',
	];

	/** The nonce for one action on one document: a link to archive it cannot delete it. */
	public static function row_nonce( string $action, int $id ): string {
		return 'polite_reminder_document_' . $action . '_' . $id;
	}

	/** Transient prefix for who an issuing save emailed, read by the notice after it. */
	private const SENT_TO = 'polite_reminder_sent_to_';

	private DocumentRepository $documents;
	private ClientRepository $clients;
	private EventStore $events;

	private Kind $kind;

	/** Built when the screen is prepared, so its panels can register early. */
	private ?DocumentForm $form = null;

	/** The document being edited, found once. */
	private ?Document $editing = null;


	public function __construct(
		?DocumentRepository $documents = null,
		?ClientRepository $clients = null,
		?EventStore $events = null,
		?Kind $kind = null
	) {
		$this->documents = $documents ?? new DocumentRepository();
		$this->clients   = $clients ?? new ClientRepository();
		$this->events    = $events ?? new EventStore();
		$this->kind      = $kind ?? Kind::of( DocumentType::ESTIMATE );
	}

	public function register(): void {
		add_action( 'admin_post_' . self::SAVE_ACTION, [ $this, 'handle_save' ] );
		add_action( 'admin_init', [ $this, 'handle_row_action' ] );
		add_action( 'admin_init', [ $this, 'handle_bulk_action' ] );
		add_action( 'current_screen', [ $this, 'prepare_screen' ] );
	}

	public function prepare_screen( \WP_Screen $screen ): void {
		// Nothing is read or set up for somebody who may not manage documents.
		if ( ! current_user_can( Menu::CAPABILITY ) ) {
			return;
		}

		// Registered once for both kinds, like the save and the row actions.
		$this->kind = Kind::from_request();

		if ( ! $this->is_our_page() ) {
			return;
		}

		// And only on the screen WordPress is drawing for that page.
		if ( ! Menu::is_our_screen( $screen, $this->kind->page ) ) {
			return;
		}

		/*
		 * Only on the list. The editing screen has its own status control and
		 * its own script; loading this one there would put two things
		 * listening for a change on the same page.
		 */
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- choosing a view, not acting.
		$action = isset( $_GET['action'] ) ? sanitize_key( wp_unslash( $_GET['action'] ) ) : '';

		$is_list = 'edit' !== $action && 'new' !== $action;

		if ( ! $is_list ) {
			/*
			 * Built here rather than at render time so its panels can be
			 * registered before Screen Options is drawn — and held, rather than
			 * built twice, because render() takes the stashed values of a
			 * rejected save and a second instance would find them gone.
			 */
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- choosing a view.
			$id = isset( $_GET[ $this->kind->param ] ) ? (int) $_GET[ $this->kind->param ] : 0;

			$this->form    = new DocumentForm( $this->documents, $this->clients, $this->events, $this->kind );
			$this->editing = $id > 0 ? $this->documents->find( $id ) : null;

			$this->form->register_boxes( $screen, $this->editing );
		}

		if ( $is_list ) {
			wp_enqueue_script(
				'polite-reminder-issue-dialog',
				plugins_url( 'assets/js/issue-dialog.js', \PoliteReminder\PLUGIN_FILE ),
				[],
				(string) filemtime( plugin_dir_path( \PoliteReminder\PLUGIN_FILE ) . 'assets/js/issue-dialog.js' ),
				true
			);

			wp_add_inline_script( 'polite-reminder-issue-dialog', 'window.PoliteReminderIssueDialog = ' . wp_json_encode( \PoliteReminder\Admin\IssueDialog::config() ) . ';', 'before' );

			wp_enqueue_script(
				'polite-reminder-list-status',
				plugins_url( 'assets/js/list-status.js', \PoliteReminder\PLUGIN_FILE ),
				[ 'polite-reminder-issue-dialog' ],
				(string) filemtime( plugin_dir_path( \PoliteReminder\PLUGIN_FILE ) . 'assets/js/list-status.js' ),
				true
			);

			wp_add_inline_script(
				'polite-reminder-list-status',
				'window.PoliteReminderListStatus = ' . wp_json_encode(
					[
						'ajaxUrl' => admin_url( 'admin-ajax.php' ),
						'action'  => StatusUpdate::ACTION,
						'nonce'   => wp_create_nonce( StatusUpdate::NONCE ),
						'failed'  => __( 'Not saved. Try again.', 'polite-reminder' ),
						'unsent'  => __( 'Issued. The email could not be sent.', 'polite-reminder' ),
					]
				) . ';',
				'before'
			);
		}

		/*
		 * Both of these describe the list, so neither belongs on the editing
		 * screen — a per-page setting there is a setting for a table that is
		 * not on the page, which is how the clients screen came to offer
		 * column checkboxes on a client's record.
		 */
		if ( ! $is_list ) {
			return;
		}

		add_screen_option(
			'per_page',
			[
				'label'   => sprintf(
					/* translators: %s: what the business calls estimates, plural. */
					__( '%s per page', 'polite-reminder' ),
					$this->kind->plural()
				),
				'default' => 20,
				'option'  => $this->kind->is_invoice() ? 'polite_reminder_invoices_per_page' : 'polite_reminder_estimates_per_page',
			]
		);

		/*
		 * And the columns, which were never registered — so Screen Options on
		 * the estimates and invoices lists offered a page size and nothing
		 * else, while the table underneath had seven columns somebody might
		 * not want.
		 */
		$kind = $this->kind;

		add_filter(
			'manage_' . $screen->id . '_columns',
			static fn(): array => ( new DocumentsListTable( new DocumentRepository(), new ClientRepository(), $kind ) )->get_columns()
		);

		/*
		 * Nothing hidden to begin with. Every column here answers a question
		 * somebody asks of a list of invoices, and a column hidden by default
		 * is one most people never discover they have.
		 */
		add_filter(
			'default_hidden_columns',
			static fn( array $hidden, \WP_Screen $for ): array => $for->id === $screen->id ? [] : $hidden,
			10,
			2
		);
	}

	private function is_our_page(): bool {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- deciding which screen this is.
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';

		return $this->kind->page === $page;
	}

	/* ---------------------------------------------------------------------
	 * Routing
	 * ------------------------------------------------------------------ */

	public function render(): void {
		if ( ! current_user_can( Menu::CAPABILITY ) ) {
			wp_die( esc_html(
				sprintf(
					/* translators: %s: what the business calls estimates, lower case and plural. */
					__( 'You do not have permission to manage %s.', 'polite-reminder' ),
					$this->kind->lower_plural()
				)
			), '', [ 'response' => 403 ] );
		}

		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- choosing a view, not acting.
		$action = isset( $_GET['action'] ) ? sanitize_key( wp_unslash( $_GET['action'] ) ) : '';
		$id     = isset( $_GET[ $this->kind->param ] ) && ! is_array( $_GET[ $this->kind->param ] ) ? (int) $_GET[ $this->kind->param ] : 0;
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		if ( 'edit' === $action || 'new' === $action ) {
			$estimate = $this->editing ?? ( $id > 0 ? $this->documents->find( $id ) : null );

			/*
			 * A kind of document only an add-on knows, with the add-on
			 * switched off, is not opened as one of ours: the editor
			 * would draw it as an invoice, and a save would make it one.
			 */
			if ( $estimate instanceof Document && ! DocumentType::is_valid( $estimate->type ) ) {
				$this->render_list( 'unknown-type' );

				return;
			}
			$kind     = $this->kind->for_document( $estimate );
			// The form made when the screen was prepared is for the screen's kind; an add-on's type that is not a bill wants its own.
			$form     = $kind === $this->kind && null !== $this->form ? $this->form : new DocumentForm( $this->documents, $this->clients, $this->events, $kind );

			$this->render_notice();
			$form->render(
				$estimate,
				$this->lines_for( $estimate ),
				self::SAVE_ACTION
			);

			return;
		}

		$this->render_list();
	}

	/**
	 * @return DocumentLine[]
	 */
	private function lines_for( ?Document $estimate ): array {
		if ( ! $estimate instanceof Document ) {
			return [];
		}

		// Whole lines, not just their inputs: the editor renders the document,
		// and the document is drawn from lines with their totals on them.
		return $this->documents->lines( (int) $estimate->id );
	}

	private function render_list( string $said = '' ): void {
		$table = new DocumentsListTable( $this->documents, $this->clients, $this->kind );
		$table->prepare_items();

		echo '<div class="wrap">';
		printf( '<h1 class="wp-heading-inline">%s</h1>', esc_html( $this->kind->plural() ) );
		/**
		 * Filters the Add button beside the list's heading: an add-on's view
		 * adds its own kind of thing.
		 *
		 * @param string $html The button.
		 * @param Kind   $kind Which list.
		 */
		echo wp_kses(
			(string) apply_filters(
				'polite_reminder_list_title_action',
				sprintf(
					' <a href="%s" class="page-title-action">%s</a>',
					esc_url( $this->page_url( [ 'action' => 'new' ] ) ),
					esc_html(
						sprintf(
							/* translators: %s: what the business calls an estimate. */
							__( 'Add %s', 'polite-reminder' ),
							$this->kind->singular()
						)
					)
				),
				$this->kind
			),
			Html::allowed()
		);
		echo '<hr class="wp-header-end" />';

		$this->render_notice( $said );

		$table->views();

		echo '<form method="get">';
		printf( '<input type="hidden" name="page" value="%s" />', esc_attr( $this->kind->page ) );

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- carrying a read-only filter.
		if ( isset( $_GET['status'] ) ) {
			printf( '<input type="hidden" name="status" value="%s" />', esc_attr( sanitize_key( wp_unslash( $_GET['status'] ) ) ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- carrying a read-only filter.
		}

		/**
		 * Fires inside the list's form, so a search or a filter keeps an
		 * add-on's view.
		 *
		 * @param Kind $kind Which list.
		 */
		do_action( 'polite_reminder_list_form_fields', $this->kind );

		$table->search_box( sprintf(
				/* translators: %s: what the business calls estimates, lower case and plural. */
				__( 'Search %s', 'polite-reminder' ),
				$this->kind->lower_plural()
			), 'estimate' );
		$table->display();
		echo '</form></div>';
	}

	private function page_url( array $args = [] ): string {
		return add_query_arg(
			array_merge( [ 'page' => $this->kind->page ], $args ),
			admin_url( 'admin.php' )
		);
	}

	/* ---------------------------------------------------------------------
	 * Saving
	 * ------------------------------------------------------------------ */

	public function handle_save(): void {
		// Registered once, serving both kinds: which one is in the request.
		$this->kind = Kind::from_request();

		if ( ! current_user_can( Menu::CAPABILITY ) ) {
			wp_die( esc_html(
				sprintf(
					/* translators: %s: what the business calls estimates, lower case and plural. */
					__( 'You do not have permission to manage %s.', 'polite-reminder' ),
					$this->kind->lower_plural()
				)
			), '', [ 'response' => 403 ] );
		}

		check_admin_referer( self::SAVE_ACTION );

		// What the issue dialog chose, read here under the check above and handed over.
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- verified above.
		IssueDialog::choose(
			isset( $_POST['pr_issue'] ) ? sanitize_key( wp_unslash( $_POST['pr_issue'] ) ) : '',
			isset( $_POST['pr_issue_to'] ) ? (array) map_deep( wp_unslash( $_POST['pr_issue_to'] ), 'sanitize_email' ) : []
		);
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified above.
		$id       = isset( $_POST['document_id'] ) ? (int) $_POST['document_id'] : 0;
		$existing = $id > 0 ? $this->documents->find( $id ) : null;

		if ( $existing instanceof Document && ! DocumentType::is_valid( $existing->type ) ) {
			wp_safe_redirect( $this->page_url( [ 'message' => 'unknown-type' ] ) );
			exit;
		}

		// Nothing is saved from a form that did not arrive whole, and what is shown again is what was saved.
		if ( FormState::cut_short() ) {
			FormState::stash(
				[
					'lines' => sprintf(
						/* translators: %d: how many form fields the server accepts. */
						__( 'Nothing was saved. The server accepts %d fields in one save and this document has more. The host can raise the limit, max_input_vars.', 'polite-reminder' ),
						(int) ini_get( 'max_input_vars' )
					),
				],
				[]
			);

			wp_safe_redirect( $this->page_url( [ 'action' => $id > 0 ? 'edit' : 'new', $this->kind->param => $id ?: null, 'message' => 'invalid' ] ) );
			exit;
		}

		[ $changes, $errors ] = $this->validate( $existing );

		if ( [] !== $errors ) {
			// The lines go too: without them the screen redraws the saved ones, and everything typed into the table is gone.
			FormState::stash( $errors, $this->submitted_values() + [ 'lines' => Input::lines() ] );

			wp_safe_redirect( $this->page_url( [ 'action' => $id > 0 ? 'edit' : 'new', $this->kind->param => $id ?: null, 'message' => 'invalid' ] ) );
			exit;
		}

		$estimate = $existing instanceof Document
			? $existing->with( $changes )
			: Document::from_row( array_merge( [ 'type' => $this->kind->type ], $changes ) );

		$estimate = $this->retake_address( $existing, $estimate );

		$before = $existing instanceof Document ? $this->documents->lines( (int) $existing->id ) : [];

		/*
		 * What issuing would email waits for the end of the save: the lines,
		 * the link's ending and the status are all settled by then, and the
		 * email carries them. Sent from the middle, it gave the total before
		 * the lines (£0.00 for a new document) and a link changed a moment
		 * later.
		 */
		do_action( 'polite_reminder_hold_notifications' );

		try {
			$estimate = $this->documents->save( $estimate );

			/*
			 * Issuing is what the status says. A document saved as pending — or
			 * as one of the answers to a pending one — has gone to the client,
			 * and a document that has gone has a number, an address to read it
			 * at, and its wording frozen as it was sent. Saved as a draft it gets
			 * none of those, which is what a draft is.
			 */
			$estimate = $this->documents->issue_if_sent( $estimate, $estimate->status );

			// Lines are saved through the repository so the totals are worked out
			// rather than taken from whatever the browser computed.
			$estimate = $this->documents->save_lines( $estimate, $this->submitted_lines() );

			$this->take_payment( $estimate );
			$this->drop_payment( $estimate );

			// Accepted here is accepted: what follows acceptance follows, as it does from the list and the client's page.
			if ( DocumentStatus::ACCEPTED === $estimate->status && ( ! $existing instanceof Document || DocumentStatus::ACCEPTED !== $existing->status ) ) {
				$this->documents->after_accepting( $estimate );
			}

			/**
			 * Fires when the editor has saved a document and its lines.
			 *
			 * @param Document $document The document, saved.
			 */
			do_action( 'polite_reminder_document_saved_from_editor', $estimate );
			$this->drop_history_entry( $estimate );

			$link = $this->retoken( $estimate );

			/*
			 * After the link, not before it: the ending is written by retoken()
			 * rather than by the save, so a document recorded before that runs is
			 * recorded with the address it used to have.
			 */
			$this->record_save( $existing, $this->documents->find( (int) $estimate->id ) ?? $estimate, $before );
		} finally {
			do_action( 'polite_reminder_release_notifications' );
		}

		$message = $existing instanceof Document ? 'updated' : 'created';

		// A link that was asked for and could not be given is worth saying so
		// about: the rest of the save went through, and silently keeping the
		// old address would leave somebody thinking they had changed it.
		if ( false === $link ) {
			// Too short is refused as well as taken, and was reported as taken.
			$message = PublicLink::is_token( PublicLink::to_token( sanitize_text_field( wp_unslash( $_POST['public_token'] ?? '' ) ) ) ) ? 'link-taken' : 'link-short'; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified above.
		} elseif ( ! ( $existing instanceof Document && $existing->is_issued() ) && $estimate->is_issued() ) {
			/*
			 * Issued by this save: say so, and who was emailed. "Saved"
			 * alone, with the client already holding the document, left the
			 * one thing that could not be undone unsaid.
			 */
			$went    = Notifier::announced( (int) $estimate->id );
			$message = [] === $went ? ( [] === Notifier::unannounced( (int) $estimate->id ) ? 'issued' : 'issued-not-sent' ) : 'issued-sent';

			if ( [] !== $went ) {
				set_transient( self::SENT_TO . get_current_user_id(), $went, MINUTE_IN_SECONDS * 5 );
			}
		}

		/*
		 * And the Send button, after everything above it. Sending is the last
		 * thing the save does so the email carries what was just typed — a
		 * document sent before its own save is a document the client reads a
		 * version behind.
		 */
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified above.
		if ( isset( $_POST['pr_send'] ) ) {
			$message = $this->send_document( $estimate );
		}

		/*
		 * And back to whichever screen it now belongs on. A save can change the
		 * document's type, so redirecting to the one the form was posted from
		 * could land on an editor for a document that screen no longer has.
		 */
		$landing = Kind::of( $estimate->type );

		// Recorded from the Payments panel's own button: back to that panel, where it is now listed.
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified above.
		$anchor = isset( $_POST['pr_record_payment'] ) ? '#pr-payments-panel' : '';

		/**
		 * Filters where the editor goes after a save: back to the document,
		 * unless an add-on made something of it to go to instead.
		 *
		 * @param string   $url      The document's editor.
		 * @param Document $document The document saved.
		 */
		wp_safe_redirect(
			(string) apply_filters(
				'polite_reminder_document_saved_redirect',
				$landing->url( [ 'action' => 'edit', $landing->param => (int) $estimate->id, 'message' => $message ] ) . $anchor,
				$estimate
			)
		);
		exit;
	}

	/**
	 * Send the document to whoever was ticked, and say how it went.
	 *
	 * Addresses are taken from the form but never trusted as a list: each one
	 * has to be a real address, and the ticked ones have to belong to this
	 * document's client. A checkbox is a value in a POST, and without that
	 * check the panel is a way to send somebody else's invoice anywhere.
	 */
	private function send_document( Document $document ): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified by the caller.
		$ticked = isset( $_POST['pr_send_to'] ) && is_array( $_POST['pr_send_to'] )
			? array_values( array_filter( map_deep( wp_unslash( $_POST['pr_send_to'] ), 'sanitize_email' ), 'is_string' ) ) // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified by the caller.
			: [];

		// Only addresses this client actually has.
		$theirs = [];
		$client = $document->client_id > 0 ? ( new ClientRepository() )->find( (int) $document->client_id ) : null;

		foreach ( ( new RecipientRepository() )->for_client( (int) $document->client_id ) as $recipient ) {
			$address = strtolower( (string) $recipient->email_address() );

			if ( '' !== $address ) {
				$theirs[ $address ] = Notifier::recipient_name( $client, $recipient->display_name(), $address );
			}
		}

		$to = [];

		foreach ( $ticked as $address ) {
			$key = strtolower( $address );

			if ( ! isset( $theirs[ $key ] ) ) {
				continue;
			}

			$name = $theirs[ $key ];
			$to[] = '' === $name || $name === $address ? $address : sprintf( '%s <%s>', $name, $address );
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified by the caller.
		$other = isset( $_POST['pr_send_other'] ) && is_scalar( $_POST['pr_send_other'] ) ? sanitize_email( wp_unslash( (string) $_POST['pr_send_other'] ) ) : '';

		if ( '' !== $other && is_email( $other ) ) {
			$to[] = $other;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified by the caller.
		if ( isset( $_POST['pr_send_copy'] ) && '' !== Settings::business_email() ) {
			$to[] = Settings::business_email();
		}

		$to = array_values( array_unique( $to ) );

		if ( [] === $to ) {
			return 'send-nobody';
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified by the caller.
		$note = isset( $_POST['pr_send_note'] ) ? sanitize_textarea_field( wp_unslash( $_POST['pr_send_note'] ) ) : '';

		/*
		 * Which notification, held to the ones the panel offers for this kind
		 * of document. The value is a POST like any other, and without the
		 * check it is a way to send a client any template in the catalogue —
		 * including the ones addressed to the business about them.
		 */
		$offered = Notifications::for_sending( $document->type );

		if ( [] === $offered ) {
			return 'send-failed';
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified by the caller.
		$event = isset( $_POST['pr_send_event'] ) ? sanitize_key( wp_unslash( $_POST['pr_send_event'] ) ) : '';

		if ( ! isset( $offered[ $event ] ) ) {
			$event = (string) array_key_first( $offered );
		}

		$sent = Notifier::send_document( $document, $to, $note, $event );

		if ( 0 === $sent ) {
			return 'send-failed';
		}

		/**
		 * Fires when the Send panel has sent a notification by hand.
		 *
		 * @param Document $document The document.
		 * @param string   $event    The notification sent.
		 * @param string[] $to       Who it went to.
		 */
		do_action( 'polite_reminder_document_sent', $document, $event, $to );

		/*
		 * In the trail, with what was sent and who to. "Did they ever get it"
		 * is the question this panel exists to answer later, and now that it
		 * can send more than one thing, "sent" alone answers even less of it.
		 */
		( new EventStore() )->record(
			Event::DOCUMENT,
			(int) $document->id,
			Event::TYPE_STATUS,
			sprintf(
				/* translators: 1: the name of a notification. 2: a list of email addresses. */
				__( '%1$s sent to %2$s.', 'polite-reminder' ),
				$offered[ $event ],
				implode( ', ', $to )
			)
		);

		return 'sent';
	}

	/**
	 * What this save did, in the trail.
	 *
	 * One place rather than beside each thing that changed, because the
	 * entries have to come out in an order that reads — created first, then
	 * what it says, then what happened to it — and that order is easier to
	 * hold in one method than to keep in step across six.
	 *
	 * A save with nothing in it writes nothing. Pressing Save is not an event;
	 * changing something is.
	 *
	 * @param DocumentLine[] $before The lines as they were.
	 */
	private function record_save( ?Document $existing, Document $saved, array $before ): void {
		$id = (int) $saved->id;

		if ( ! $existing instanceof Document ) {
			$this->events->record( Event::DOCUMENT, $id, Event::TYPE_CREATED );
			$this->record_note( $id );

			return;
		}

		$changes = DocumentDiff::between( $existing, $saved );

		/*
		 * Who it is for, by name. The diff cannot say it: a client id is a
		 * number, and the name behind it lives in a repository the domain has
		 * no business reaching into — so it is added here, where the
		 * repository is already to hand.
		 */
		if ( $existing->client_id !== $saved->client_id ) {
			$changes[] = [
				'label' => __( 'Client', 'polite-reminder' ),
				'from'  => $this->client_name( $existing->client_id ),
				'to'    => $this->client_name( $saved->client_id ),
			];
		}

		$this->events->change( Event::DOCUMENT, $id, $changes );

		/*
		 * Its own entry, because "what has this been through" is the question
		 * the trail gets opened with, and a status buried among six edited
		 * fields is a status you have to hunt for.
		 */
		if ( $existing->status !== $saved->status ) {
			$this->events->record(
				Event::DOCUMENT,
				$id,
				Event::TYPE_STATUS,
				sprintf(
					/* translators: 1: previous status, 2: new status. */
					__( 'Status changed from %1$s to %2$s.', 'polite-reminder' ),
					DocumentStatus::label( $existing->status, $existing->type ),
					DocumentStatus::label( $saved->status, $saved->type )
				)
			);
		}

		$this->record_files( $id, $existing->attachments, $saved->attachments );
		$this->record_lines( $id, $before, $this->documents->lines( $id ), $existing, $saved );
		$this->record_note( $id );
	}

	/**
	 * A client by name, for the trail.
	 *
	 * Resolved now rather than stored as an id: a trail is read after the
	 * fact, and an id is only readable while the record it points at is still
	 * there.
	 */
	private function client_name( int $id ): string {
		if ( $id <= 0 ) {
			return __( 'not set', 'polite-reminder' );
		}

		$client = $this->clients->find( $id );

		return null === $client
			/* translators: %d: the id of a client record that is no longer there. */
			? sprintf( __( 'a client no longer on record (#%d)', 'polite-reminder' ), $id )
			: $client->display_name();
	}

	/**
	 * A private note, if one was written alongside the save.
	 */
	private function record_note( int $id ): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- caller verified.
		$note = isset( $_POST['new_note'] ) ? sanitize_textarea_field( wp_unslash( $_POST['new_note'] ) ) : '';

		$this->events->note( Event::DOCUMENT, $id, $note );
	}

	/**
	 * Files that came or went.
	 *
	 * By name, resolved now. The point of a trail is to be readable after the
	 * fact, and an id is only readable while the file it points at still
	 * exists — which, for a file somebody removed, it may well not.
	 *
	 * @param int[] $was
	 * @param int[] $now
	 */
	private function record_files( int $id, array $was, array $now ): void {
		foreach (
			[
				/* translators: %s: the file's name. */
				[ array_diff( $now, $was ), __( 'Attached %s.', 'polite-reminder' ) ],
				/* translators: %s: the file's name. */
				[ array_diff( $was, $now ), __( 'Removed the attachment %s.', 'polite-reminder' ) ],
			] as [ $ids, $sentence ]
		) {
			foreach ( $ids as $file_id ) {
				$file = Attachments::one( (int) $file_id );

				$this->events->record(
					Event::DOCUMENT,
					$id,
					Event::TYPE_FILE,
					sprintf(
						$sentence,
						null === $file
							/* translators: %d: the media library id of a file that is no longer there. */
							? sprintf( __( 'a file that is no longer in the library (#%d)', 'polite-reminder' ), (int) $file_id )
							: $file['name']
					)
				);
			}
		}
	}

	/**
	 * What happened to the lines.
	 *
	 * Line by line, matched on the identity each one carries, so that changing
	 * a quantity says which line's quantity changed rather than only that the
	 * total moved. "Total went up by £180" is the summary; "Rigging inspection
	 * — quantity 1 to 2" is the answer to the question somebody actually has.
	 *
	 * The total goes in as well, and last. It is the line people scan for, and
	 * it is the one that catches a change made through something other than
	 * this screen.
	 *
	 * @param DocumentLine[] $before
	 * @param DocumentLine[] $after
	 */
	private function record_lines( int $id, array $before, array $after, Document $existing, Document $saved ): void {
		$was = self::by_identity( $before );
		$now = self::by_identity( $after );

		$changes = [];

		foreach ( $now as $uid => $line ) {
			if ( ! isset( $was[ $uid ] ) ) {
				$changes[] = [
					'label' => __( 'Line added', 'polite-reminder' ),
					'from'  => '',
					'to'    => self::line_name( $line ),
				];

				continue;
			}

			$changes = array_merge( $changes, self::line_changes( $was[ $uid ], $line ) );
		}

		/*
		 * Lines that went are their own entry rather than a row inside the
		 * edit. What is not here any more is the thing people go back through
		 * a history looking for, and buried among six edited fields it was
		 * the hardest of them to find.
		 */
		$gone = [];

		foreach ( $was as $uid => $line ) {
			if ( ! isset( $now[ $uid ] ) ) {
				$gone[] = [
					'label' => __( 'Line removed', 'polite-reminder' ),
					'from'  => '',
					'to'    => self::line_name( $line ),
				];
			}
		}

		if ( [] !== $gone ) {
			$this->events->record_facts( Event::DOCUMENT, $id, Event::TYPE_DELETED, '', $gone );
		}

		/*
		 * Only when nothing else explains it.
		 *
		 * The total was on every entry that touched a line, under the line
		 * that moved it — which is the same fact twice, and the second time in
		 * bigger type. It stays for the case it was there for: a total that
		 * changed without any line changing, which is the one worth noticing
		 * because nothing else in the entry accounts for it.
		 */
		if ( [] === $changes && [] === $gone && $existing->gross_total !== $saved->gross_total ) {
			$changes[] = [
				'label' => __( 'Total', 'polite-reminder' ),
				'from'  => $existing->total()->format(),
				'to'    => $saved->total()->format(),
			];
		}

		$this->events->change( Event::DOCUMENT, $id, $changes );
	}

	/**
	 * The lines by the identity they carry.
	 *
	 * Not by position: moving a line up the page is not editing it, and
	 * matching on where it sits would report every line below the moved one as
	 * having changed into the one under it.
	 *
	 * A line with no identity is keyed by its position as a fallback — those
	 * are lines saved before identities existed, and they at least stay
	 * matched to themselves as long as nothing moves.
	 *
	 * @param DocumentLine[] $lines
	 *
	 * @return array<string, LineInput>
	 */
	private static function by_identity( array $lines ): array {
		$by = [];

		foreach ( array_values( $lines ) as $index => $line ) {
			$uid = '' !== $line->input->uid ? $line->input->uid : 'at-' . $index;

			$by[ $uid ] = $line->input;
		}

		return $by;
	}

	/**
	 * What changed on one line.
	 *
	 * @return array<int, array{label: string, from: string, to: string}>
	 */
	private static function line_changes( LineInput $was, LineInput $now ): array {
		$name = self::line_name( $was );

		$fields = [
			[ __( 'description', 'polite-reminder' ), self::line_name( $was ), self::line_name( $now ) ],
			// Tidied, because a quantity is stored as 1.0000 and typed as 1,
			// and a history that says "1.0000 to 3.0000" is a history written
			// in the shape of the column rather than the shape of the change.
			[ __( 'quantity', 'polite-reminder' ), Decimal::tidy( $was->quantity ), Decimal::tidy( $now->quantity ) ],
			[ __( 'rate', 'polite-reminder' ), Decimal::tidy( $was->unit_rate ), Decimal::tidy( $now->unit_rate ) ],
			[ __( 'tax rate', 'polite-reminder' ), Decimal::tidy( $was->tax_rate ) . '%', Decimal::tidy( $now->tax_rate ) . '%' ],
		];

		$changes = [];

		foreach ( $fields as [ $what, $from, $to ] ) {
			if ( $from === $to ) {
				continue;
			}

			$changes[] = [
				/* translators: 1: the line, by its description. 2: what changed on it, such as "quantity". */
				'label' => sprintf( __( '%1$s — %2$s', 'polite-reminder' ), $name, $what ),
				'from'  => (string) $from,
				'to'    => (string) $to,
			];
		}

		return $changes;
	}

	/**
	 * A line, by its description, short enough to be a label.
	 *
	 * Its own words rather than "line 3": the number changes when something
	 * above it is deleted, and a trail that says line 3 changed is a trail
	 * that means a different line every time it is read.
	 */
	public static function line_name( LineInput $line ): string {
		/*
		 * The first block only. A description is a heading and then whatever
		 * else needs saying, and flattening the whole of it gives a label like
		 * "Rigging inspection and report Full survey of standing rigg…" — the
		 * name of the line and then the beginning of a sentence about it,
		 * which reads as a fault.
		 */
		$first = (string) preg_split( '#</(p|li|div|h[1-6])>|<br\s*/?>#i', $line->description, 2 )[0];
		$text  = RichText::plain( $first );

		if ( '' === $text ) {
			return __( 'a line with no description', 'polite-reminder' );
		}

		return mb_strlen( $text ) > 44 ? mb_substr( $text, 0, 44 ) . '…' : $text;
	}

	/**
	 * The link ending, when the form asked for a different one.
	 *
	 * @return bool|null Null when nothing was asked for, otherwise whether it
	 *                   was given.
	 */
	private function retoken( Document $estimate ): ?bool {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- caller verified.
		$asked = isset( $_POST['public_token'] ) ? sanitize_text_field( wp_unslash( $_POST['public_token'] ) ) : '';
		$asked = PublicLink::to_token( $asked );

		/*
		 * Nothing typed means nothing to do, not "clear it". A document with no
		 * link is a document nobody can open, and the way to that should not be
		 * emptying a box by accident.
		 */
		if ( '' === $asked || $asked === $estimate->public_token ) {
			return null;
		}

		return $this->documents->set_token( $estimate, $asked );
	}

	/**
	 * The address a document is made out to, when the client has been changed.
	 *
	 * An issued document keeps a copy of the address it was sent to, so that a
	 * client who moves premises does not rewrite what is already in somebody's
	 * inbox. Changing the client is not that: it is a different company, and
	 * keeping the old one's address would address the document to one business
	 * at another's premises.
	 *
	 * A draft carries no copy at all — it reads the client record live — so
	 * emptying it is enough, and is what keeps the two in step if the client
	 * is edited before the thing is sent.
	 */
	private function retake_address( ?Document $existing, Document $estimate ): Document {
		if ( ! $existing instanceof Document || $existing->client_id === $estimate->client_id ) {
			return $estimate;
		}

		$client = $this->clients->find( $estimate->client_id );

		if ( ! $estimate->is_issued() || ! $client instanceof Client ) {
			return $estimate->with( [ 'bill_to' => [] ] );
		}

		return $estimate->with(
			[
				'bill_to' => [
					'name'  => $client->display_name(),
					'lines' => $client->address_lines(),
				],
			]
		);
	}

	/**
	 * @return array<string, string>
	 */
	private function submitted_values(): array {
		return Input::scalars( FormState::fields( 'document', self::REDRAWN ), [ 'notes', 'terms' ] );
	}

	/**
	 * @return array{0: array<string, mixed>, 1: array<string, string>}
	 */
	private function validate( ?Document $existing ): array {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- caller verified.
		$errors = [];

		$client_id = isset( $_POST['client_id'] ) ? (int) $_POST['client_id'] : 0;

		if ( $client_id <= 0 || null === $this->clients->find( $client_id ) ) {
			$errors['client_id'] = sprintf(
				/* translators: %s: what the business calls an estimate, lower case. */
				__( 'Choose a client for this %s.', 'polite-reminder' ),
				$this->kind->lower()
			);
		}

		/*
		 * All three dates, and due_date is the one that was missing.
		 *
		 * An estimate is good until a date and an invoice is owed by one, so
		 * they are different columns — and only the estimate's was ever read.
		 * Changing the due date on an invoice posted a field nothing looked
		 * at, so the value went nowhere and the page came back showing what
		 * was already stored. It looked like the save refusing the change; it
		 * was the save never seeing it.
		 */
		$dates = [];

		foreach ( [ 'issue_date', 'valid_until', 'due_date' ] as $field ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified above.
			if ( ! isset( $_POST[ $field ] ) ) {
				continue;
			}

			$dates[ $field ] = $this->posted_date( $field );

			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified above.
			if ( '' !== sanitize_text_field( wp_unslash( $_POST[ $field ] ) ) && null === $dates[ $field ] ) {
				$errors[ $field ] = __( 'That is not a date.', 'polite-reminder' );
			}
		}

		/*
		 * Any date, including one before the document is dated and one already
		 * gone by. This used to refuse a valid-until earlier than the issue
		 * date on the grounds that it is a typo every time, which it mostly is
		 * — and the once it is not, it is somebody deliberately expiring an
		 * estimate they no longer want answered, and there is no other way to
		 * do that. Refusing the deliberate case to catch the careless one is
		 * the wrong way round when the careless one is visible on the document
		 * and takes two seconds to correct.
		 */

		$status = isset( $_POST['status'] ) ? sanitize_key( wp_unslash( $_POST['status'] ) ) : '';
		$was    = isset( $_POST['status_was'] ) ? sanitize_key( wp_unslash( $_POST['status_was'] ) ) : null;

		/*
		 * The status the form was drawn with, sent back unchanged, is not a
		 * choice: the client may have accepted while the editor sat open,
		 * and Save must not write pending back over that. Only a status
		 * somebody changed is applied.
		 */
		if ( null !== $was && $status === $was ) {
			$status = '';
		}

		/*
		 * A status it already has is not a status being set.
		 *
		 * The form posts whatever the document is stored as, so a document
		 * sitting in a status that can no longer be chosen posts one — and
		 * refusing it meant the document could not be saved at all. Not the
		 * type, not the client, not a line: nothing, because a field nobody
		 * had touched was rejected on the way past.
		 *
		 * That is exactly what happened to every invoice marked paid before
		 * paid stopped being settable. "You cannot set it to this" has to
		 * mean "you cannot change it to this", or a rule about what can happen
		 * next becomes a rule that freezes what already has.
		 */
		$unchanged = $existing instanceof Document && $status === $existing->status;

		if ( '' !== $status && ! $unchanged && ! DocumentStatus::is_settable( $status, $this->kind->type ) ) {
			$errors['status'] = sprintf(
				/* translators: %s: what the business calls an estimate, lower case. */
				__( 'That is not a status a %s can be set to.', 'polite-reminder' ),
				$this->kind->lower()
			);
		} elseif ( ! $unchanged && DocumentStatus::DRAFT === $status && $existing instanceof Document && ! DocumentStatus::can_become( $existing, $status ) ) {
			$errors['status'] = sprintf(
				/* translators: %s: what the business calls an estimate, lower case. */
				__( 'An issued %s cannot be put back to draft. Archive it instead.', 'polite-reminder' ),
				$this->kind->lower()
			);
		}

		$number = $this->posted_text( 'number' );

		/*
		 * A figure that cannot be read is refused, not stored as nothing.
		 * "1,500" is the case: a comma before three digits is a thousands
		 * mark in one country and a decimal point in another, so the server
		 * refuses to guess — and the save used to turn that refusal into 0.
		 */
		$errors = array_merge( $errors, self::unreadable_figures() );

		$typed_payment = isset( $_POST['payment_amount'] ) ? trim( sanitize_text_field( wp_unslash( $_POST['payment_amount'] ) ) ) : '';

		if ( '' !== $typed_payment && null === Money::try_parse( $typed_payment, $existing?->currency ?? Settings::currency() ) ) {
			$errors['payment_amount'] = __( 'That amount could not be read. Type it as 1500 or 1500.00.', 'polite-reminder' );
		}

		/*
		 * What the field holds is the middle of the number; the series' own
		 * prefix is put back here, from the settings.
		 *
		 * From the settings and not from the form: the prefix is drawn beside
		 * the box rather than typed into it, and a hidden field carrying it
		 * would be a setting the browser could argue with.
		 *
		 * Under the type the document already has, not the one it may be
		 * changing to. A number survives one kind of bill becoming another —
		 * that is the point of the type being a field — so the prefix to put
		 * back is the one the field was drawn with.
		 */
		if ( null !== $number && '' !== $number ) {
			$was = $existing instanceof Document ? $existing->type : $this->kind->type;

			/*
			 * Unless what is there does not belong to that series at all, in
			 * which case the field held the whole number and hands it back
			 * whole. Numbers come in from other systems, and one of those must
			 * not collect a second prefix on its way through a save.
			 */
			if ( null !== Numbering::middle( $was, (string) $existing?->number ) || ! $existing instanceof Document ) {
				$number = Numbering::wrap( $was, $number );
			}
		}

		/*
		 * A draft has no number: it is given one when it is issued, and a
		 * number typed onto one would make it look issued — Send panel, View
		 * button, a link that 404s for the client — without issuing it.
		 */
		$draft = '' === $status ? ( ! $existing instanceof Document || DocumentStatus::DRAFT === $existing->status ) : DocumentStatus::DRAFT === $status;

		if ( null !== $number && $draft && $number !== (string) $existing?->number ) {
			$errors['number'] = __( 'A draft has no number. It is given one when it is issued.', 'polite-reminder' );
		}

		if ( null !== $number && $number !== (string) $existing?->number ) {
			// A number that already belongs to another document is the one
			// mistake here that cannot be shrugged off later.
			$taken = $this->documents->find_by_number( $number, (int) ( $existing?->id ?? 0 ) );

			if ( null !== $taken ) {
				$errors['number'] = __( 'Another document already has that number.', 'polite-reminder' );
			}
		}

		/*
		 * Only the dates the form actually offered. Writing all three would
		 * mean an invoice's save — which has no valid-until field — clearing
		 * the column, and an estimate's clearing the due date: absent is a
		 * form that does not ask, not an instruction to empty.
		 */
		$changes = array_merge(
			[
				'client_id'          => $client_id,
				'currency'           => $existing?->currency ?? Settings::currency(),
			],
			$dates
		);

		/*
		 * Absent means leave alone; present and empty means clear. Reading a
		 * missing field as an instruction to empty the column is how a form
		 * that stops offering a field quietly destroys what is already in it —
		 * which is exactly what happened to a subject here while it was being
		 * moved from one panel to another.
		 */
		foreach ( [ 'subject', 'notes', 'terms', 'reference' ] as $field ) {
			if ( ! isset( $_POST[ $field ] ) ) {
				continue;
			}

			$changes[ $field ] = in_array( $field, [ 'notes', 'terms' ], true )
				? $this->posted_rich( $field )
				: $this->posted_text( $field );
		}
		/*
		 * The attached files, as a list of media ids.
		 *
		 * Present and empty is how the last one comes off, which is why the
		 * panel always posts a zero alongside the rows: with only the rows
		 * carrying the name, an empty list posts nothing, and nothing is
		 * indistinguishable from a form that has no such field. Absent means
		 * exactly that second thing, and leaves what is stored alone.
		 *
		 * Nothing checks that an id is a real attachment here. It is checked
		 * where it is drawn, by asking the media library for the file — and
		 * that check has to happen there anyway, because a file can be deleted
		 * long after it was attached.
		 */
		if ( isset( $_POST['attachments'] ) ) {
			$changes['attachments'] = Input::ids( 'attachments' );
		}

		/*
		 * Only written when the form offered it. A customer reference belongs
		 * on an invoice, not an estimate — you get a purchase order after they
		 * accept, not before — so the estimate form does not show the field,
		 * and a save from it must leave what is stored alone rather than
		 * reading an absent field as an instruction to empty it.
		 */
		if ( DocumentStatus::is_settable( $status, $this->kind->type ) ) {
			$changes['status'] = $status;

			// The timestamps are what a restore reads to work out where an
			// archived document had got to, so they are written when the
			// status is set by hand as well as when it changes by itself.
			$changes = array_merge( $changes, self::stamp_for( $status, $existing ) );
		}

		if ( null !== $number ) {
			$changes['number'] = $number;
		}

		/*
		 * What happens when it is accepted. Only written when the form offered
		 * it — the invoice form has no such panel, and a save from it must
		 * leave what is stored alone rather than reading an absent field as an
		 * instruction to clear it.
		 */
		/*
		 * Which kind of bill it is, where an add-on offers more than the one.
		 * An estimate is never any of them, so the field is only read on the
		 * screens that offer it.
		 */
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified above.
		if ( isset( $_POST['change_type'] ) && $this->kind->takes_money() ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified above.
			$wanted = sanitize_key( wp_unslash( $_POST['change_type'] ) );

			// The headings the editor offers, and the one the document already wears.
			$allowed = in_array( $wanted, (array) apply_filters( 'polite_reminder_invoice_types', [ DocumentType::INVOICE ] ), true )
				|| ( $existing instanceof Document && $wanted === $existing->type );

			/*
			 * An ordinary field, whatever state the document is in. Nothing
			 * else moves with it: not the number, not the dates, not the
			 * money. Two kinds of bill are the same document under two
			 * headings, and changing which it wears is a change of one column.
			 */
			if ( $allowed && DocumentType::is_bill( $wanted ) && $existing instanceof Document && DocumentType::is_bill( $existing->type ) ) {
				$changes['type'] = $wanted;
			}
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified above.
		if ( isset( $_POST['accept_action'] ) ) {
			$action = sanitize_key( wp_unslash( $_POST['accept_action'] ) );

			// A choice the editor offers, or the one the estimate already holds.
			if ( ! in_array( $action, AcceptAction::offered(), true ) && $action !== ( $existing?->accept_action ?? '' ) ) {
				$action = AcceptAction::INHERIT;
			}

			$changes['accept_action'] = AcceptAction::is_valid( $action ) ? $action : AcceptAction::INHERIT;

			/*
			 * Read alongside the choice above, not on its own. A checkbox that
			 * is off posts nothing, so absence is what "off" looks like — and
			 * absence is also what a form without the panel looks like. The
			 * radio is what tells the two apart: it is always posted when the
			 * panel is there.
			 */
			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified above.
			$changes['accept_redirect'] = ! empty( $_POST['accept_redirect'] );
		}

		/*
		 * The password on the link. Absent leaves it alone, and present and
		 * empty is how one is taken off. Stored as typed rather than hashed;
		 * the reasoning is in Schema, beside the column.
		 */
		if ( isset( $_POST['access_password'] ) ) {
			$password = trim( sanitize_text_field( wp_unslash( $_POST['access_password'] ) ) );

			$changes['access_password'] = '' === $password ? null : mb_substr( $password, 0, 191 );
		}

		/**
		 * Filters what the editor's form changes, and what it got wrong. Where
		 * an add-on reads its own fields, and drops what the
		 * document's new type or acceptance choice can no longer carry.
		 *
		 * @param array{0: array<string, mixed>, 1: array<string, string>} $read     The changes and the errors.
		 * @param Document|null                                             $existing The document as stored, or null for a new one.
		 * @param string                                                    $type     What a new document on this screen is: the type a save makes when neither the changes nor the stored document say.
		 */
		[ $changes, $errors ] = (array) apply_filters( 'polite_reminder_document_changes', [ $changes, $errors ], $existing, $this->kind->type );
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		return [ $changes, $errors ];
	}

	/**
	 * Record a payment, if one was typed.
	 *
	 * An empty amount records nothing. The fields are on the panel whether or
	 * not anybody means to use them, so an ordinary Save of an invoice must
	 * not enter a payment of nothing against it every time.
	 */
	/**
	 * Whether this is the first time this key has been seen in a day: under
	 * a lock, since a double click sends both requests in the same instant.
	 */
	private static function first_time( string $key ): bool {
		global $wpdb;

		$lock = 'pr_' . substr( md5( $key ), 0, 40 );
		$wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 10)', $lock ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery

		try {
			if ( false !== get_transient( $key ) ) {
				return false;
			}

			set_transient( $key, 1, DAY_IN_SECONDS );

			return true;
		} finally {
			$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		}
	}

	private function take_payment( Document $document ): void {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- verified by the caller.
		$typed = isset( $_POST['payment_amount'] )
			? trim( sanitize_text_field( wp_unslash( $_POST['payment_amount'] ) ) )
			: '';

		if ( '' === $typed || null === $document->id ) {
			return;
		}

		$money = Money::try_parse( $typed, $document->currency );

		if ( null === $money || 0 === $money->minor ) {
			return;
		}

		$on = isset( $_POST['payment_on'] ) ? sanitize_text_field( wp_unslash( $_POST['payment_on'] ) ) : '';
		$method = isset( $_POST['payment_method'] ) ? sanitize_key( wp_unslash( $_POST['payment_method'] ) ) : '';
		$reference = isset( $_POST['payment_reference'] )
			? sanitize_text_field( wp_unslash( $_POST['payment_reference'] ) )
			: '';
		$once = isset( $_POST['payment_once'] ) ? sanitize_key( wp_unslash( $_POST['payment_once'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		if ( '' !== $once && ! self::first_time( 'pr_paid_' . md5( $once ) ) ) {
			return;
		}

		$payment = ( new PaymentRepository() )->add(
			new Payment(
				document_id: (int) $document->id,
				amount: $money->minor,
				paid_on: 1 === preg_match( '/^[0-9]{4}-[0-9]{2}-[0-9]{2}$/', $on ) ? $on : null,
				method: Payment::is_valid_method( $method ) ? $method : Payment::TRANSFER,
				reference: mb_substr( $reference, 0, 191 ),
				recorded_by: get_current_user_id(),
			),
			/**
			 * Filters how a payment typed into the editor is announced: the
			 * `$how` handed to polite_reminder_payment_recorded. Typed in
			 * here, so never online.
			 *
			 * @param array<string, bool> $how      Nothing, until an add-on says.
			 * @param Document            $document The document it is against.
			 * @param int                 $amount   The amount, in minor units.
			 */
			(array) apply_filters( 'polite_reminder_typed_payment', [], $document, $money->minor )
		);

		if ( null === $payment ) {
			return;
		}

		( new EventStore() )->record(
			Event::DOCUMENT,
			(int) $document->id,
			$payment->is_refund() ? Event::TYPE_CREDIT : Event::TYPE_PAYMENT,
			sprintf(
				/* translators: 1: an amount, 2: how it was paid. */
				__( 'Payment recorded: %1$s by %2$s.', 'polite-reminder' ),
				( new Money( $payment->amount, $document->currency ) )->format(),
				Payment::method_in_sentence( $payment->method )
			),
			get_current_user_id()
		);
	}

	/**
	 * Take one back off.
	 *
	 * Recording a payment against the wrong document is the mistake this is
	 * for, and correcting it must not need a second, negative, payment to
	 * cancel the first — which would leave two wrong rows in the history of a
	 * document that never saw either.
	 */
	private function drop_payment( Document $document ): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified by the caller.
		$id = isset( $_POST['drop_payment'] ) ? (int) $_POST['drop_payment'] : 0;

		if ( $id <= 0 || null === $document->id ) {
			return;
		}

		$payments = new PaymentRepository();
		$payment  = $payments->find( $id );

		// It has to belong to this document. Without that the id is a number
		// in a form, and somebody else's payment could be deleted with it.
		if ( null === $payment || (int) $payment->document_id !== (int) $document->id ) {
			return;
		}

		if ( ! $payments->delete( $id, (int) $document->id ) ) {
			return;
		}

		$much = ( new Money( $payment->amount, $document->currency ) )->format();

		/**
		 * Filters whether the removal has been written into the history
		 * already. An add-on whose payments are of another sort (one drawn
		 * from another document, say) records theirs in its own words, on
		 * both documents where there are two, and answers true.
		 *
		 * @param bool     $recorded Whether it has been.
		 * @param Payment  $payment  The payment that was removed.
		 * @param Document $document The document it was on.
		 * @param string   $much     Its amount, formatted.
		 */
		if ( apply_filters( 'polite_reminder_payment_removal_recorded', false, $payment, $document, $much ) ) {
			return;
		}

		( new EventStore() )->record(
			Event::DOCUMENT,
			(int) $document->id,
			/*
			 * Deleted, not credited. Removing a payment says the money was
			 * never there; a credit says it came and went back. Filing one as
			 * the other reports a refund nobody was paid.
			 */
			Event::TYPE_DELETED,
			/* translators: %s: an amount. */
			sprintf( __( 'Payment removed: %s.', 'polite-reminder' ), $much ),
			get_current_user_id()
		);
	}

	/**
	 * Every line figure the server would refuse, named by its line.
	 *
	 * @return array<string, string>
	 */
	private static function unreadable_figures(): array {
		$raw = Input::lines();

		foreach ( array_values( $raw ) as $index => $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}

			foreach ( [ 'quantity', 'unit_rate', 'discount_value' ] as $field ) {
				$typed = trim( (string) ( $row[ $field ] ?? '' ) );

				if ( '' !== $typed && null === Money::normalise_number( $typed ) ) {
					return [
						'lines' => sprintf(
							/* translators: 1: what was typed. 2: the line's number. */
							__( '“%1$s” on line %2$d could not be read as a number. Type it as 1500 or 1500.00.', 'polite-reminder' ),
							$typed,
							$index + 1
						),
					];
				}
			}
		}

		return [];
	}

	/**
	 * The lines as submitted, in the order they were submitted.
	 *
	 * @return LineInput[]
	 */
	private function submitted_lines(): array {
		return self::lines_from_rows( Input::lines() );
	}

	/**
	 * Lines from the form's rows: what the save reads, and what the form
	 * draws again when a save was refused.
	 *
	 * @param array<int, mixed> $raw
	 * @return LineInput[]
	 */
	public static function lines_from_rows( array $raw ): array {
		$lines = [];
		$rows  = [];

		foreach ( $raw as $index => $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}

			$tax_rate = (string) ( $row['tax_rate'] ?? '0' );
			$kind     = LineInput::kind_of( (string) ( $row['kind'] ?? '' ) );

			$lines[] = new LineInput(
				// Formatting is kept, but only the tags the allowlist knows
				// the PDF and the email can also render.
				// Carried back from the form so the line keeps its identity, and
				// with it anything an add-on keeps by its uid.
				uid: self::line_uid( (string) ( $row['uid'] ?? '' ) ),
				description: RichText::clean( (string) ( $row['description'] ?? '' ) ),
				// An expense is one figure: one of it, whatever its hidden box was made to say.
				quantity: LineInput::EXPENSE === $kind ? '1' : Totals::number( Money::normalise_number( (string) ( $row['quantity'] ?? '1' ) ) ?? '0', '0', Totals::QUANTITY_SCALE ),
				unit_rate: Totals::number( Money::normalise_number( (string) ( $row['unit_rate'] ?? '0' ) ) ?? '0', '0', Totals::UNIT_RATE_SCALE ),
				// Labour is counted in hours, so it has no unit of its own to keep.
				unit: LineInput::LABOUR === $kind ? null : self::text( mb_substr( sanitize_text_field( (string) ( $row['unit'] ?? '' ) ), 0, 32 ) ),
				discount_type: in_array( (string) ( $row['discount_type'] ?? '' ), [ LineInput::DISCOUNT_PERCENT, LineInput::DISCOUNT_AMOUNT ], true )
					? (string) $row['discount_type']
					: LineInput::DISCOUNT_NONE,
				discount_percent: Totals::number( Money::normalise_number( (string) ( $row['discount_value'] ?? '0' ) ) ?? '0', '0', Totals::RATE_SCALE ),
				discount_amount: (int) ( Money::try_parse( (string) ( $row['discount_value'] ?? '0' ), Settings::currency() )?->minor ?? 0 ),
				tax_rate_id: null,
				tax_rate: Money::normalise_number( $tax_rate ) ?? '0',
				// The label follows the rate. Trusting a hidden field alone
				// means a line whose rate was changed without JavaScript keeps
				// the wording of the rate it no longer has.
				tax_name: self::tax_name( $tax_rate, (string) ( $row['tax_name'] ?? '' ) ),
				sort_order: (int) $index,
				kind: $kind,
			);

			$rows[] = $row;
		}

		/**
		 * Filters the lines read from the editor's rows, before they are
		 * saved or drawn again. An add-on with fields of its own on a line
		 * reads them from the row the line came from.
		 *
		 * @param LineInput[]                      $lines The lines, in order.
		 * @param array<int, array<string, mixed>> $rows  The row each was read from, cleaned, in the same order.
		 */
		$filtered = apply_filters( 'polite_reminder_lines_from_form', $lines, $rows );

		return is_array( $filtered ) ? array_values( array_filter( $filtered, static fn( $line ): bool => $line instanceof LineInput ) ) : $lines;
	}

	/**
	 * The timestamp a status implies, if it does not already have one.
	 *
	 * @return array<string, string>
	 */
	private static function stamp_for( string $status, ?Document $existing ): array {
		$now = current_time( 'mysql' );

		return match ( $status ) {
			DocumentStatus::PENDING  => null === $existing?->sent_at ? [ 'sent_at' => $now ] : [],
			DocumentStatus::ACCEPTED => null === $existing?->accepted_at ? [ 'accepted_at' => $now ] : [],
			DocumentStatus::DECLINED => null === $existing?->declined_at ? [ 'declined_at' => $now ] : [],
			DocumentStatus::PAID     => null === $existing?->paid_at ? [ 'paid_at' => $now ] : [],
			default                  => [],
		};
	}

	/* ---------------------------------------------------------------------
	 * Row and bulk actions
	 * ------------------------------------------------------------------ */

	public function handle_row_action(): void {
		// Registered once, serving both kinds: which one is in the request.
		$this->kind = Kind::from_request();

		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- verified below.
		$page   = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';
		$action = isset( $_GET['action'] ) ? sanitize_key( wp_unslash( $_GET['action'] ) ) : '';
		$id     = isset( $_GET[ $this->kind->param ] ) && ! is_array( $_GET[ $this->kind->param ] ) ? (int) $_GET[ $this->kind->param ] : 0;
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		$allowed = [ 'delete', 'accept', 'decline', 'issue', 'duplicate', 'archive', 'restore', 'remind', 'invoice' ];

		if ( $this->kind->page !== $page || ! in_array( $action, $allowed, true ) || $id <= 0 ) {
			return;
		}

		if ( ! current_user_can( Menu::CAPABILITY ) ) {
			wp_die( esc_html(
				sprintf(
					/* translators: %s: what the business calls estimates, lower case and plural. */
					__( 'You do not have permission to manage %s.', 'polite-reminder' ),
					$this->kind->lower_plural()
				)
			), '', [ 'response' => 403 ] );
		}

		check_admin_referer( self::row_nonce( $action, $id ) );

		$estimate = $this->documents->find( $id );

		if ( ! $estimate instanceof Document ) {
			wp_safe_redirect( $this->page_url( [ 'message' => 'missing' ] ) );
			exit;
		}

		// An invoice made from an accepted estimate opens as the draft it is, on the invoices' own screen.
		if ( 'invoice' === $action ) {
			$invoice = $this->create_invoice( $estimate );

			if ( ! $invoice instanceof Document ) {
				wp_safe_redirect( $this->page_url( [ 'action' => 'edit', $this->kind->param => $id, 'message' => 'not-accepted' ] ) );
				exit;
			}

			$landing = Kind::of( $invoice->type );

			wp_safe_redirect( $landing->url( [ 'action' => 'edit', $landing->param => (int) $invoice->id, 'message' => 'raised' ] ) );
			exit;
		}

		$copy = null;

		$message = match ( $action ) {
			// An issued document is on record — numbered, possibly paid — and is archived, not deleted.
			'delete'    => $estimate->is_issued() ? 'delete-blocked' : ( $this->documents->delete( $id ) ? self::removed( $estimate ) : 'missing' ),
			'issue'     => $this->issue_and_report( $estimate ),
			'accept'    => $this->mark( $estimate, DocumentStatus::ACCEPTED ),
			'decline'   => $this->mark( $estimate, DocumentStatus::DECLINED ),
			'archive'   => $this->mark( $estimate, DocumentStatus::ARCHIVED ),
			'restore'   => $this->mark( $estimate, DocumentStatus::restored( $estimate ) ),
			'duplicate' => 'duplicated',
			'remind'    => $this->remind( $estimate ),
			default     => 'missing',
		};

		if ( 'duplicated' === $message ) {
			$copy = $this->documents->duplicate( $estimate );
		}

		$args = [ 'message' => $message ];

		// Deleting removes the thing the edit screen was showing, so that one
		// goes back to the list. A duplicate opens the copy, because making
		// one and staying on the original is never what was wanted.
		// A reminder comes back to where it was sent from: the list, or the dashboard (D23).
		if ( 'remind' === $action ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- the nonce was checked above.
			$from = isset( $_GET['from'] ) ? sanitize_key( wp_unslash( $_GET['from'] ) ) : '';

			wp_safe_redirect(
				'dashboard' === $from
					? add_query_arg( [ 'page' => Menu::SLUG, 'message' => $message ], admin_url( 'admin.php' ) )
					: $this->page_url( $args )
			);
			exit;
		}

		if ( 'deleted' !== $message && 'delete-blocked' !== $message ) {
			$args['action']              = 'edit';
			$args[ $this->kind->param ] = null !== $copy ? (int) $copy->id : $id;
		}

		wp_safe_redirect( $this->page_url( $args ) );
		exit;
	}

	/**
	 * An invoice from an accepted estimate, by hand: Create invoice, on the
	 * editor's bar and the list's row.
	 *
	 * For the estimate whose "On acceptance" was None, or whose invoice could
	 * not be raised when it was accepted. A draft, as one recorded here always
	 * is, to be checked and sent. Whatever was raised already is returned in
	 * its place: one estimate, one bill.
	 */
	private function create_invoice( Document $estimate ): ?Document {
		if ( ! $estimate->can_be_invoiced() ) {
			return null;
		}

		$had     = [] !== $this->documents->children( (int) $estimate->id );
		$invoice = $this->documents->invoice_from( $estimate );

		if ( ! $invoice instanceof Document || $had ) {
			return $invoice;
		}

		$this->events->record(
			Event::DOCUMENT,
			(int) $estimate->id,
			Event::TYPE_STATUS,
			/* translators: %s: a document number, or "Invoice (draft)". */
			sprintf( __( 'Draft invoice raised: %s.', 'polite-reminder' ), $invoice->display_number() )
		);

		$this->events->record(
			Event::DOCUMENT,
			(int) $invoice->id,
			Event::TYPE_CREATED,
			/* translators: %s: the estimate this came from. */
			sprintf( __( 'Raised from %s.', 'polite-reminder' ), $estimate->display_number() )
		);

		return $invoice;
	}

	/**
	 * A payment reminder, from the list's row action (D17): to whoever on the
	 * client receives payment reminders, as the Send panel would send it.
	 */
	private function remind( Document $document ): string {
		if ( ! $document->is_issued() || $document->balance() <= 0 || ! isset( Notifications::for_sending( $document->type )['invoice_reminder'] ) ) {
			return 'missing';
		}

		$to = Notifier::client_recipients( $document, 'invoice_reminder' );

		if ( [] === $to ) {
			return 'remind-nobody';
		}

		if ( 0 === Notifier::send_and_record( $document, $to, 'invoice_reminder', false ) ) {
			return 'remind-failed';
		}

		/** This action is documented in send_document() above. */
		do_action( 'polite_reminder_document_sent', $document, 'invoice_reminder', $to );

		return 'reminded';
	}

	private function issue_and_report( Document $estimate ): string {
		if ( $estimate->is_issued() ) {
			return 'already-issued';
		}

		$this->documents->issue( $estimate, $this->clients->find( $estimate->client_id ) );

		return 'issued';
	}

	private function mark( Document $estimate, string $status ): string {
		// Answering from a row says the client answered, and a client who
		// answered was sent something.
		$estimate = $this->documents->issue_if_sent( $estimate, $status );

		$this->documents->save(
			$estimate->with( array_merge( [ 'status' => $status ], self::stamp_for( $status, $estimate ) ) )
		);

		return match ( $status ) {
			DocumentStatus::ACCEPTED => 'accepted',
			DocumentStatus::DECLINED => 'declined',
			DocumentStatus::ARCHIVED => 'archived',
			default                  => 'restored',
		};
	}

	public function handle_bulk_action(): void {
		// Registered once, serving both kinds: which one is in the request.
		$this->kind = Kind::from_request();

		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- verified below.
		$page   = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';
		$action = isset( $_GET['action'] ) ? sanitize_key( wp_unslash( $_GET['action'] ) ) : '';
		$action = ( '' === $action || '-1' === $action ) && isset( $_GET['action2'] )
			? sanitize_key( wp_unslash( $_GET['action2'] ) )
			: $action;
		// The list's tick boxes are document[], whichever kind the list is of.
		$ids    = isset( $_GET['document'] ) && is_array( $_GET['document'] )
			? Input::whole( map_deep( wp_unslash( $_GET['document'] ), 'absint' ) )
			: [];
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		if ( $this->kind->page !== $page || 'delete' !== $action || [] === $ids ) {
			return;
		}

		if ( ! current_user_can( Menu::CAPABILITY ) ) {
			wp_die( esc_html(
				sprintf(
					/* translators: %s: what the business calls estimates, lower case and plural. */
					__( 'You do not have permission to manage %s.', 'polite-reminder' ),
					$this->kind->lower_plural()
				)
			), '', [ 'response' => 403 ] );
		}

		// The list table's own nonce, named for its plural.
		check_admin_referer( 'bulk-documents' );

		$kept = 0;

		foreach ( array_filter( $ids ) as $id ) {
			$document = $this->documents->find( $id );

			// Issued documents are kept: they are archived, not deleted.
			if ( $document instanceof Document && $document->is_issued() ) {
				++$kept;

				continue;
			}

			if ( $document instanceof Document && $this->documents->delete( $id ) ) {
				/** This action is documented in src/Admin/Screen/Documents.php */
				do_action( 'polite_reminder_document_removed', $document );
			}
		}

		wp_safe_redirect( $this->page_url( [ 'message' => $kept > 0 ? 'delete-partial' : 'deleted' ] ) );
		exit;
	}

	/**
	 * Remove one entry from the history.
	 *
	 * Through the same save as everything else on the screen, so a cross
	 * pressed by mistake costs nothing until Save is pressed, and nothing else
	 * typed is lost on the way. The document's id goes with it: see
	 * EventStore::forget for why the entry's own id is not enough.
	 */
	private function drop_history_entry( Document $estimate ): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- checked by the caller.
		$id = isset( $_POST['pr_delete_event'] ) ? (int) $_POST['pr_delete_event'] : 0;

		if ( $id < 1 ) {
			return;
		}

		$this->events->forget( $id, Event::DOCUMENT, (int) $estimate->id );
	}

	/**
	 * A uid from the form, or nothing.
	 *
	 * Anything that is not one is discarded rather than stored: the repository
	 * mints a fresh one for a line that arrives without, which is the right
	 * outcome for a new line and for a tampered field alike.
	 */
	public static function line_uid( string $value ): string {
		$uid = strtolower( trim( $value ) );

		return 1 === preg_match( '/^[0-9a-f]{32}$/', $uid ) ? $uid : '';
	}

	/* ---------------------------------------------------------------------
	 * Bits and pieces
	 * ------------------------------------------------------------------ */

	/**
	 * Who the save just before this page emailed, taken once.
	 *
	 * Kept for the user rather than put in the address: the redirect's query
	 * string is in the browser's history and the server's logs, and a list
	 * of a client's email addresses does not belong in either.
	 *
	 * @return string[]
	 */
	private function sent_to(): array {
		$key  = self::SENT_TO . get_current_user_id();
		$went = get_transient( $key );

		delete_transient( $key );

		return is_array( $went ) ? array_map( 'strval', $went ) : [];
	}

	private function render_notice( string $said = '' ): void {
		if ( $this->kind->is_invoice() ) {
			/** Fires where the invoices' notices are drawn, on the list and the editor, for an add-on's own. */
			do_action( 'polite_reminder_screen_notices', 'invoices' );
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- reading a message key.
		$message = '' !== $said ? $said : ( isset( $_GET['message'] ) ? sanitize_key( wp_unslash( $_GET['message'] ) ) : '' );

		/*
		 * Named for the document the notice is about, where there is one:
		 * an add-on's type is edited on the invoices' screen, and saving one
		 * said "Invoice saved."
		 */
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- choosing a word, not acting.
		$about = isset( $_GET[ $this->kind->param ] ) ? $this->documents->find( (int) $_GET[ $this->kind->param ] ) : null;
		$kind  = $this->kind->for_document( $about );

		$noun  = $kind->singular();
		$lower = $kind->lower();
		$sent  = 'issued-sent' === $message ? $this->sent_to() : [];

		// A reload after the list was taken says what is still true.
		if ( 'issued-sent' === $message && [] === $sent ) {
			$message = 'issued';
		}

		$notices = [
			'created'        => [ 'success', sprintf( /* translators: %s: what the business calls an estimate. */ __( '%s saved.', 'polite-reminder' ), $noun ) ],
			'updated'        => [ 'success', sprintf( /* translators: %s: what the business calls an estimate. */ __( '%s saved.', 'polite-reminder' ), $noun ) ],
			'link-taken'     => [ 'warning', __( 'Saved. The link ending is already in use by another document and was not changed.', 'polite-reminder' ) ],
			'link-short'     => [
				'warning',
				/* translators: %d: the fewest characters a link ending can have. */
				sprintf( __( 'Saved. A link ending needs at least %d letters or numbers, so it was not changed.', 'polite-reminder' ), PublicLink::MIN_LENGTH ),
			],
			'sent'           => [ 'success', __( 'Notification sent. Recipients are listed in the document history.', 'polite-reminder' ) ],
			'send-nobody'    => [ 'warning', __( 'Saved. No message was sent: no recipient was selected.', 'polite-reminder' ) ],
			/*
			 * A warning rather than an error, and worded for the usual cause.
			 * wp_mail refusing the message almost always means the host has no
			 * mail transport, which is a thing to go and fix rather than a
			 * fault in the document that was being saved.
			 */
			'send-failed'    => [ 'warning', __( 'Saved. The message could not be sent. Most hosts require an SMTP plugin before outgoing mail will be delivered. Use the test under Settings, Notifications to confirm.', 'polite-reminder' ) ],
			'issued'         => [ 'success', sprintf( /* translators: %s: what the business calls an estimate. */ __( '%s issued and numbered.', 'polite-reminder' ), $noun ) ],
			'issued-not-sent' => [ 'warning', sprintf( /* translators: %s: what the business calls an estimate. */ __( '%s issued and numbered. The email could not be sent. Most hosts require an SMTP plugin before outgoing mail will be delivered. Use the test under Settings, Notifications to confirm.', 'polite-reminder' ), $noun ) ],
			'issued-sent'    => [ 'success', sprintf( /* translators: 1: what the business calls an estimate. 2: a list of email addresses. */ __( '%1$s issued and sent to %2$s.', 'polite-reminder' ), $noun, implode( ', ', $sent ) ) ],
			'already-issued' => [ 'warning', sprintf( /* translators: %s: what the business calls an estimate, lower case. */ __( 'That %s already has a number.', 'polite-reminder' ), $lower ) ],
			'accepted'       => [ 'success', __( 'Marked as accepted.', 'polite-reminder' ) ],
			'declined'       => [ 'success', __( 'Marked as declined.', 'polite-reminder' ) ],
			'deleted'        => [ 'success', sprintf( /* translators: %s: what the business calls an estimate. */ __( '%s deleted.', 'polite-reminder' ), $noun ) ],
			'delete-blocked' => [ 'error', sprintf( /* translators: %s: what the business calls an estimate, lower case. */ __( 'An issued %s is archived, not deleted: its number and its payments stay on record.', 'polite-reminder' ), $lower ) ],
			'delete-partial' => [ 'warning', __( 'Drafts were deleted. Issued documents were kept: they are archived, not deleted.', 'polite-reminder' ) ],
			'duplicated'     => [ 'success', __( 'Copied. This is the new draft; the original is unchanged.', 'polite-reminder' ) ],
			'raised'         => [ 'success', sprintf( /* translators: %s: what the business calls an estimate, lower case. */ __( 'Draft created from the accepted %s.', 'polite-reminder' ), Words::lower() ) ],
			'not-accepted'   => [ 'error', sprintf( /* translators: 1: what the business calls an estimate, lower case. 2: what it calls an invoice, with its article: "an invoice". */ __( 'Only an accepted %1$s becomes %2$s.', 'polite-reminder' ), Words::lower(), Words::with_article( Words::invoice() ) ) ],
			...self::remind_notices(),
			'archived'       => [ 'success', sprintf( /* translators: %s: what the business calls an estimate. */ __( '%s archived.', 'polite-reminder' ), $noun ) ],
			'restored'       => [ 'success', sprintf( /* translators: %s: what the business calls an estimate. */ __( '%s restored to its previous status.', 'polite-reminder' ), $noun ) ],
			'missing'        => [ 'error', sprintf( /* translators: %s: what the business calls an estimate, lower case. */ __( 'That %s no longer exists.', 'polite-reminder' ), $lower ) ],
			'unknown-type'   => [ 'error', __( 'This document cannot be opened without the add-on it was made with.', 'polite-reminder' ) ],
			'invalid'        => [ 'error', __( 'Not saved. Correct the fields marked below.', 'polite-reminder' ) ],
		];

		if ( ! isset( $notices[ $message ] ) ) {
			return;
		}

		[ $type, $text ] = $notices[ $message ];

		printf(
			'<div class="notice notice-%s is-dismissible"><p>%s</p></div>',
			esc_attr( $type ),
			esc_html( $text )
		);
	}

	/**
	 * What a reminder sent from a row says afterwards: here and on the
	 * dashboard, which sends them too (D23).
	 *
	 * @return array<string, array{0: string, 1: string}>
	 */
	public static function remind_notices(): array {
		return [
			'reminded'      => [ 'success', __( 'Payment reminder sent. Recipients are listed in the document history.', 'polite-reminder' ) ],
			'remind-nobody' => [ 'warning', __( 'No reminder was sent: nobody on this client receives payment reminders.', 'polite-reminder' ) ],
			'remind-failed' => [ 'warning', __( 'The reminder could not be sent. Most hosts require an SMTP plugin before outgoing mail will be delivered. Use the test under Settings, Notifications to confirm.', 'polite-reminder' ) ],
		];
	}

	private function posted_text( string $key ): ?string {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- caller verified.
		$value = isset( $_POST[ $key ] ) ? sanitize_text_field( wp_unslash( $_POST[ $key ] ) ) : '';

		return self::text( $value );
	}

	/**
	 * A block of writing that is allowed to be formatted.
	 *
	 * Through the same allowlist as everything else that gets printed on a
	 * document, rather than through sanitize_textarea_field, which strips
	 * every tag. That is what these two fields used to be read with, and it is
	 * why they had to be edited in a plain box: a control that accepts more
	 * than the field stores loses the difference in silence, and somebody's
	 * bulleted list came back as a run-on sentence.
	 */
	private function posted_rich( string $key ): ?string {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- cleaned by RichText::clean().
		$value = isset( $_POST[ $key ] ) && is_scalar( $_POST[ $key ] ) ? RichText::clean( wp_unslash( (string) $_POST[ $key ] ) ) : '';

		return RichText::is_empty( $value ) ? null : $value;
	}

	private function posted_textarea( string $key ): ?string {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- caller verified.
		$value = isset( $_POST[ $key ] ) ? sanitize_textarea_field( wp_unslash( $_POST[ $key ] ) ) : '';

		return self::text( $value );
	}

	/**
	 * A date, or null if the field was left alone or holds something that is
	 * not one. Rejected separately by the caller, which knows the difference.
	 */
	private function posted_date( string $key ): ?string {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- caller verified.
		$value = isset( $_POST[ $key ] ) ? trim( sanitize_text_field( wp_unslash( $_POST[ $key ] ) ) ) : '';

		if ( '' === $value ) {
			return null;
		}

		$parsed = date_create_immutable_from_format( 'Y-m-d', $value );

		return false !== $parsed && $parsed->format( 'Y-m-d' ) === $value ? $value : null;
	}

	/**
	 * What to call the tax on a line.
	 *
	 * The submitted name is kept when it still belongs to the submitted rate,
	 * so a document written with wording of its own does not lose it. When it
	 * does not, the rate decides.
	 */
	private static function tax_name( string $rate, string $submitted ): ?string {
		$rate      = Money::normalise_number( $rate ) ?? '0';
		$submitted = sanitize_text_field( $submitted );

		/** This filter is documented in src/Admin/View/DocumentEditor.php */
		$rates = (array) apply_filters(
			'polite_reminder_line_tax_rates',
			( new \PoliteReminder\Repository\TaxRateRepository() )->choices()
		);

		if ( '' !== trim( $submitted ) && in_array( $submitted, array_map( 'strval', $rates ), true ) ) {
			// A known label, but it has to be the label for this rate.
			return ( $rates[ $rate ] ?? null ) === $submitted ? $submitted : self::text( (string) ( $rates[ $rate ] ?? '' ) );
		}

		// Anything else is wording this install chose, and is left alone.
		return '' !== trim( $submitted ) ? self::text( $submitted ) : self::text( (string) ( $rates[ $rate ] ?? '' ) );
	}

	private static function text( string $value ): ?string {
		$value = trim( $value );

		return '' === $value ? null : $value;
	}

	/** Somebody deleted a document, and the notice that says so. */
	private static function removed( Document $document ): string {
		/**
		 * Fires once somebody has deleted a document from the admin: not
		 * when an import's undo or a test deletes one.
		 *
		 * @param Document $document The document, as it was.
		 */
		do_action( 'polite_reminder_document_removed', $document );

		return 'deleted';
	}
}
