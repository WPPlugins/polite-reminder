<?php
/**
 * The estimate form.
 *
 * @package PoliteReminder
 */

declare( strict_types=1 );

namespace PoliteReminder\Admin\View;

use PoliteReminder\Admin\ClientCreate;
use PoliteReminder\Admin\ClientSearch;
use PoliteReminder\Admin\FormState;
use PoliteReminder\Admin\HistoryTrail;
use PoliteReminder\Admin\Kind;
use PoliteReminder\Admin\Menu;
use PoliteReminder\Admin\Ui;
use PoliteReminder\Domain\AcceptAction;
use PoliteReminder\Domain\Client;
use PoliteReminder\Domain\Document;
use PoliteReminder\Domain\DocumentStatus;
use PoliteReminder\Domain\DocumentType;
use PoliteReminder\Domain\DocumentLine;
use PoliteReminder\Domain\LineInput;
use PoliteReminder\Domain\Money;
use PoliteReminder\Domain\Payment;
use PoliteReminder\Domain\Totals;
use PoliteReminder\Front\View\DocumentPage;
use PoliteReminder\Domain\Event;
use PoliteReminder\Repository\EventStore;
use PoliteReminder\Repository\ClientRepository;
use PoliteReminder\Repository\DocumentRepository;
use PoliteReminder\Repository\PaymentRepository;
use PoliteReminder\Support\Dates;
use PoliteReminder\Support\Numbering;
use PoliteReminder\Pdf\DocumentFile;
use PoliteReminder\Mail\Notifier;
use PoliteReminder\Mail\Postman;
use PoliteReminder\Repository\RecipientRepository;
use PoliteReminder\Support\Notifications;
use PoliteReminder\Support\PublicLink;
use PoliteReminder\Support\Settings;
use PoliteReminder\Support\Words;

use PoliteReminder\Support\Decimal;
use PoliteReminder\Support\Html;

defined( 'ABSPATH' ) || exit;

/**
 * Writing an estimate.
 */
final class DocumentForm {

	private DocumentRepository $documents;
	private ClientRepository $clients;
	private EventStore $events;

	/** @var array<string, string> */
	private array $errors = [];

	/** @var array<string, mixed> */
	private array $values = [];

	private Kind $kind;

	public function __construct(
		DocumentRepository $documents,
		ClientRepository $clients,
		?EventStore $events = null,
		?Kind $kind = null
	) {
		$this->documents = $documents;
		$this->clients   = $clients;
		$this->events    = $events ?? new EventStore();
		$this->kind      = $kind ?? Kind::of( DocumentType::ESTIMATE );
	}

	/**
	 * @param DocumentLine[] $lines
	 */
	/**
	 * Register the panels beneath the document as meta boxes.
	 *
	 * Called from current_screen, because Screen Options is drawn in the admin
	 * header: a box registered at render time can be dragged and collapsed but
	 * never hidden, which is the one thing this is for.
	 *
	 * Which panels apply is decided here rather than inside each one. They used
	 * to return early — an unsaved document has no
	 * payments — and a box registered for a panel that prints nothing is an
	 * empty box with a title on it.
	 *
	 * The bodies are the existing panel methods, drawn through Ui::inside()
	 * so they leave their own wrapper off and use the box's.
	 */
	public function register_boxes( \WP_Screen $screen, ?Document $document ): void {
		$saved = $document instanceof Document && null !== $document->id;
		$money = $this->kind->takes_money();

		Ui::sortable_support( $screen->id );

		// Payments are taken against a bill. An add-on's type that is not one has a panel of the add-on's instead.
		$bill = $document instanceof Document && DocumentType::is_bill( $document->type );

		/*
		 * Keyed by the ids the panels already had, not new ones. Those ids are
		 * what the scripts reach for, what the trail's links point at
		 * and what several rules are written against — a box called something
		 * else would be a box none of them could find.
		 */
		$boxes = [
			'pr-box-status'      => [ __( 'Information', 'polite-reminder' ), true, 'pr-panel-rows' ],
			'pr-accepted-panel'  => [ __( 'On acceptance', 'polite-reminder' ), ! $money, '' ],
			'pr-payments-panel'  => [ __( 'Payments', 'polite-reminder' ), $money && $saved && $bill, '' ],
			/*
			 * Only on a document that has been issued. Before that it has no
			 * number and no public address, so there is nothing to send and
			 * nowhere for the link to point.
			 */
			'pr-box-send'        => [ __( 'Send', 'polite-reminder' ), $saved && $document instanceof Document && $document->is_issued(), '' ],
			'pr-box-history'     => [ __( 'History', 'polite-reminder' ), true, '' ],
		];

		/**
		 * Filters the editor's panels: id => [ title, whether it applies,
		 * class ]. An added panel's body is drawn at
		 * polite_reminder_document_box.
		 *
		 * @param array<string, array{0: string, 1: bool, 2: string}> $boxes
		 * @param Document|null                                      $document
		 */
		$boxes = (array) apply_filters( 'polite_reminder_document_boxes', $boxes, $document );

		/*
		 * A panel the person's saved order has never seen goes where it was
		 * registered, not to the bottom. do_meta_boxes() draws the saved
		 * order first and everything else after it, so a panel an add-on adds
		 * after somebody once dragged theirs about would otherwise sit below
		 * History for ever.
		 */
		$ids = array_keys( $boxes );

		add_filter(
			'get_user_option_meta-box-order_' . $screen->id,
			static function ( $order ) use ( $ids ) {
				if ( ! is_array( $order ) || empty( $order['normal'] ) ) {
					return $order;
				}

				$saved = array_values( array_filter( explode( ',', (string) $order['normal'] ) ) );

				foreach ( $ids as $at => $id ) {
					if ( in_array( $id, $saved, true ) ) {
						continue;
					}

					// After the nearest panel before it that the saved order has.
					$position = 0;

					for ( $before = $at - 1; $before >= 0; $before-- ) {
						$found = array_search( $ids[ $before ], $saved, true );

						if ( false !== $found ) {
							$position = $found + 1;
							break;
						}
					}

					array_splice( $saved, $position, 0, [ $id ] );
				}

				$order['normal'] = implode( ',', $saved );

				return $order;
			},
			20
		);

		foreach ( $boxes as $id => [ $title, $applies, $class ] ) {
			if ( ! $applies ) {
				continue;
			}

			add_meta_box(
				$id,
				$title,
				function ( Document $document ) use ( $id ): void {
					Ui::inside( fn() => $this->box_body( $id, $document ) );
				},
				$screen,
				'normal'
			);

			/*
			 * The class the panel used to put on its own wrapper. The wrapper
			 * is core's now, and this is the hook core gives for saying what
			 * goes on it.
			 *
			 * The answer is looked up when the filter runs rather than closed
			 * over here, and the hook is added once. A closure would be a
			 * filter per registration, all of them still hooked and all still
			 * answering with what was true when they were made — so a screen
			 * rendered twice in one process got the first render's answer.
			 */
			$hook = 'postbox_classes_' . $screen->id . '_' . $id;

			self::$box_classes[ $hook ] = $class;

			if ( ! has_filter( $hook, [ self::class, 'box_classes' ] ) ) {
				add_filter( $hook, [ self::class, 'box_classes' ] );
			}
		}
	}

	/**
	 * What a box asked to be classed as, on the render it asked for it.
	 *
	 * @var array<string, string>
	 */
	private static array $box_classes = [];

	/**
	 * @param string[] $classes Classes core is about to put on the box.
	 * @return string[]
	 */
	public static function box_classes( $classes ): array {
		$classes = is_array( $classes ) ? $classes : [];
		$want    = self::$box_classes[ current_filter() ] ?? '';

		if ( '' !== $want ) {
			$classes[] = $want;
		}

		return $classes;
	}

	/**
	 * The body of one box, which is the panel that used to draw itself.
	 *
	 * The document arrives from do_meta_boxes(), which hands every callback
	 * whatever it was given — so this is the same object render() normalised,
	 * new ones included, rather than something to be worked out again here.
	 */
	private function box_body( string $id, Document $document ): void {
		$client = $document->client_id > 0 ? $this->clients->find( $document->client_id ) : null;

		match ( $id ) {
			'pr-box-status'     => $this->status_panel( $document, $client ),
			'pr-accepted-panel' => $this->accepted_panel( $document ),
			'pr-payments-panel' => $this->payments_panel( $document ),
			'pr-box-send'       => $this->send_panel( $document ),
			'pr-box-history'    => $this->history_panel( $document ),
			/**
			 * Fires for a panel an add-on put on the editor.
			 *
			 * @param string               $id       The panel.
			 * @param Document             $document The document.
			 * @param array<string, mixed> $values   What the form last posted, when it bounced.
			 * @param array<string, string> $errors  What was wrong with it.
			 */
			default             => do_action( 'polite_reminder_document_box', $id, $document, $this->values, $this->errors ),
		};
	}

	public function render( ?Document $estimate, array $lines, string $save_action ): void {
		$is_new    = null === $estimate;
		/*
		 * A new one is dated today and answered by a date its own kind
		 * understands: an estimate is good until a day, an invoice is owed by
		 * one, and how far ahead each sits is a setting of its own.
		 */
		// A new document may be started for a client.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- choosing what to draw.
		$for = null === $estimate && isset( $_GET['client'] ) ? absint( $_GET['client'] ) : 0;
		$for = $for > 0 && null !== $this->clients->find( $for ) ? $for : 0;

		$ahead = $this->kind->is_invoice() ? Settings::payment_terms_for( $for ) : Settings::estimate_validity();
		$by    = (string) wp_date( 'Y-m-d', strtotime( '+' . $ahead . ' days' ) );

		if ( null === $estimate ) {
			$blank = new Document(
				type: $this->kind->type,
				client_id: $for,
				currency: Settings::currency(),
				issue_date: (string) wp_date( 'Y-m-d' ),
				valid_until: $this->kind->is_invoice() ? null : $by,
				due_date: $this->kind->is_invoice() ? $by : null,
			);

			/**
			 * Filters the document a new one starts out as in the editor,
			 * before anything is typed: where an add-on gives a field of its
			 * own the value new documents begin with.
			 *
			 * @param Document $blank The document, not yet saved.
			 */
			$started  = apply_filters( 'polite_reminder_new_document', $blank );
			$estimate = $started instanceof Document ? $started : $blank;
		}

		$stashed      = FormState::take();
		$this->errors = $stashed['errors'];
		$this->values = $stashed['values'];

		// A brand new estimate starts with a line, because the first thing
		// anybody does is type one and an empty table asks them to find a
		// button first.
		/*
		 * A refused save comes back with the lines as they were typed, not
		 * as they were last saved: the table is most of the work on this
		 * screen, and a missing client used to cost all of it.
		 */
		if ( isset( $this->values['lines'] ) && is_array( $this->values['lines'] ) ) {
			$currency = $estimate?->currency ?? Settings::currency();
			$lines    = array_map(
				static fn( LineInput $input ): DocumentLine => new DocumentLine( id: null, document_id: (int) ( $estimate?->id ?? 0 ), input: $input, totals: Totals::for_line( $input, $currency ) ),
				\PoliteReminder\Admin\Screen\Documents::lines_from_rows( $this->values['lines'] )
			);
		}

		if ( [] === $lines && $is_new ) {
			$lines = [ self::blank_line() ];
		}

		$client = $estimate->client_id > 0 ? $this->clients->find( $estimate->client_id ) : null;

		echo '<div class="wrap">';
		/*
		 * The screen is what the title names, not the record. A page called
		 * EST-0503 tells you what you are looking at only if you already know,
		 * and the number is on the screen twice over besides.
		 */
		printf(
			'<h1 class="wp-heading-inline">%s</h1>',
			esc_html(
				$is_new
					/* translators: %s: what the business calls an estimate. */
					? sprintf( __( 'Add New %s', 'polite-reminder' ), $this->kind->singular() )
					/* translators: %s: what the business calls an estimate. */
					: sprintf( __( 'Edit %s', 'polite-reminder' ), $this->kind->singular() )
			)
		);
		/*
		 * Beside the heading, where WordPress has put "Add New" on every list
		 * and edit screen since 4.4 — so somebody who has just finished one
		 * estimate can start the next without going back to the list first.
		 */
		$another = in_array( $this->kind->type, Kind::startable(), true ) ? [ 'action' => 'new', $this->kind->param => null ] : [];

		/**
		 * Filters the query arguments of the editor's Add New link, beside
		 * the heading. An empty array leaves the link off.
		 *
		 * @param array<string, mixed> $args     Query arguments for the screen's URL.
		 * @param Document             $document The document being edited.
		 */
		$another = (array) apply_filters( 'polite_reminder_add_new_args', $another, $estimate );

		if ( ! $is_new && [] !== $another ) {
			printf(
				'<a href="%s" class="page-title-action">%s</a>',
				esc_url( $this->url( $another ) ),
				esc_html(
					sprintf(
						/* translators: %s: what the business calls an estimate. */
						__( 'Add New %s', 'polite-reminder' ),
						$this->kind->singular()
					)
				)
			);
		}

		echo '<hr class="wp-header-end" />';

		$this->form( $estimate, $client, $lines, $is_new, $save_action );

		wp_nonce_field( 'closedpostboxes', 'closedpostboxesnonce', false );
		wp_nonce_field( 'meta-box-order', 'meta-box-order-nonce', false );

		echo '</div>';

		$this->scripts( $estimate );
	}

	/**
	 * @param DocumentLine[] $lines
	 */
	private function form( Document $estimate, ?Client $client, array $lines, bool $is_new, string $save_action ): void {
		/*
		 * Whether it has a number yet, and whether issuing it emails the
		 * client: status.js asks before a save that would issue it, as the
		 * list's dropdown does.
		 */
		printf(
			'<form method="post" action="%1$s" id="pr-estimate-form" class="pr-estimate-form" data-issued="%2$d" data-notifies="%3$d">',
			esc_url( admin_url( 'admin-post.php' ) ),
			$estimate->is_issued() ? 1 : 0,
			'' !== Notifier::issue_event( $estimate->type ) && Settings::notify_on( Notifier::issue_event( $estimate->type ) ) ? 1 : 0
		);
		wp_nonce_field( $save_action );
		printf( '<input type="hidden" name="action" value="%s" />', esc_attr( $save_action ) );

		/*
		 * Which kind this is. One save action serves both, and it is reached
		 * through admin-post.php, which carries none of the admin page the
		 * rest of the screens are identified by — so the form has to say.
		 */
		printf( '<input type="hidden" name="document_type" value="%s" />', esc_attr( $this->kind->type ) );
		printf( '<input type="hidden" name="document_id" value="%d" />', (int) $estimate->id );

		/*
		 * The status is set in two places — beside the subject and in the
		 * sidebar — so neither select is the form control. They both write
		 * here, which means there is one answer whichever was used, and a
		 * browser with the script broken saves the status unchanged rather
		 * than saving whichever copy happened to come last in the markup.
		 */
		/*
		 * The status as it was drawn goes too, so the save can tell a status
		 * somebody chose from one the form is merely carrying: a client can
		 * accept while the editor sits open, and Save must not write pending
		 * back over their answer. After a refused save the field holds what
		 * was chosen, so fixing the error and saving again keeps the choice.
		 */
		printf(
			'<input type="hidden" name="status" id="pr-status-value" value="%1$s" /><input type="hidden" name="status_was" value="%2$s" />',
			esc_attr( (string) ( $this->values['status'] ?? $estimate->status ) ),
			esc_attr( $estimate->status )
		);

		$this->toolbar( $estimate, $is_new );

		echo '<div class="pr-layout"><div class="pr-main">';

		if ( isset( $this->errors['lines'] ) ) {
			printf( '<p class="pr-error pr-lines-error">%s</p>', esc_html( (string) $this->errors['lines'] ) );
		}

		$this->sheet( $estimate, $client, $lines );

		echo '</div>';

		/*
		 * The panels below the document. They were wrapped in a .pr-side, which
		 * had not been a sidebar since the layout became one column — the name
		 * outlived the thing by long enough to mislead somebody reading it.
		 */
		$screen = get_current_screen();

		do_meta_boxes(
			$screen instanceof \WP_Screen ? $screen->id : '',
			'normal',
			$estimate
		);

		echo '</div>';

		echo '</form>';
	}

	/**
	 * The document's public address, and the part of it you can change.
	 *
	 * Only once it has one. A draft is not reachable at any address on purpose,
	 * and offering to edit an address that does not resolve is offering to edit
	 * nothing.
	 *
	 * The base is printed rather than made editable, because it is not this
	 * document's to change — it belongs to the site and to the filter that
	 * names it. Only the ending is a field.
	 */
	/**
	 * A way to look at what the client will see.
	 *
	 * Only once it has been issued. A draft has no public address on purpose,
	 * so a View button on one would open a 404 — and the person most likely to
	 * press it is the person about to send the link.
	 */
	private function view_button( Document $estimate ): void {
		if ( ! $estimate->is_issued() ) {
			return;
		}

		$link = PublicLink::url( $estimate->type, ( new DocumentRepository() )->token_for( $estimate ) );

		if ( '' === $link ) {
			return;
		}

		/*
		 * Same tab, no external icon. The client-facing page keeps the admin
		 * bar with an Edit node for whoever is logged in, so the trip back is
		 * one click — a new tab per glance leaves a row of them.
		 */
		printf(
			'<a href="%1$s" class="button pr-nav-view"><span class="dashicons dashicons-visibility" aria-hidden="true"></span>%2$s</a>',
			esc_url( $link ),
			esc_html__( 'View', 'polite-reminder' )
		);
	}

	private function permalink_row( Document $estimate ): void {
		if ( ! $estimate->is_issued() ) {
			return;
		}

		$token = ( new DocumentRepository() )->token_for( $estimate );

		if ( '' === $token ) {
			return;
		}

		/*
		 * Read only, and not a field at all. This is where the document lives;
		 * changing where it lives is a different kind of act from looking at
		 * the address, and it belongs with the other things about the document
		 * that can be changed rather than on the bar you read it from.
		 */
		$url = PublicLink::url( $estimate->type, $token );

		/*
		 * The address opens the client's copy, and the clipboard to its
		 * right copies it, saying "Copied" when it has (the owner, 24 Nov
		 * 2026; assets/js/copy-link.js). The clipboard is hidden until the
		 * script shows it, so it is never a button that does nothing.
		 */
		printf(
			'<span class="pr-permalink"><span class="pr-permalink-label">%1$s</span>'
			. '<a class="pr-permalink-url" href="%2$s"><span class="pr-permalink-text">%3$s</span></a>'
			. '<button type="button" class="pr-permalink-copy" data-pr-copy="%2$s" title="%4$s" aria-label="%4$s" hidden>'
			. '<span class="dashicons dashicons-clipboard" aria-hidden="true"></span>'
			. '<span class="pr-permalink-copied" aria-live="polite" data-pr-copied="%5$s"></span>'
			. '</button></span>',
			esc_html__( 'Permalink', 'polite-reminder' ),
			esc_url( $url ),
			esc_html( $url ),
			esc_attr__( 'Copy the link', 'polite-reminder' ),
			esc_attr__( 'Copied', 'polite-reminder' )
		);
	}

	/**
	 * The client, as a way to get to their record.
	 */
	private function client_link( Document $estimate ): string {
		$client = $this->clients->find( $estimate->client_id );

		if ( null === $client ) {
			return '<span class="pr-fact-value pr-muted">' . esc_html__( 'Not set', 'polite-reminder' ) . '</span>';
		}

		return sprintf(
			'<a class="pr-fact-value" href="%s">%s</a>',
			esc_url( admin_url( 'admin.php?page=' . Menu::SLUG . '-clients&client=' . (int) $client->id ) ),
			esc_html( $client->display_name() )
		);
	}

	/**
	 * The bar that stays put, with the one save button on it.
	 */
	private function toolbar( Document $estimate, bool $is_new ): void {
		/*
		 * What is on this bar is what you do to the record: look at it, copy
		 * it, delete it, save it. Everything the document says is typed on the
		 * document, and the status is set in the sidebar, where it sits beside
		 * the sentence explaining what it means — it was in both places, which
		 * is one place too many for a thing with one value.
		 *
		 * Two elements, like the client screen: the outer one sticks and
		 * carries the padding, the inner one is the row and carries the rule.
		 * One element cannot do both — the padding would be above the line.
		 */
		echo '<div class="pr-nav"><div class="pr-nav-plain"><div class="pr-nav-save">';

		/*
		 * The number this one would be given is not on the bar.
		 *
		 * It was there while issuing was a button, as the thing that button
		 * would do. Issuing follows the status now, so the number is not
		 * promised by anything on this screen — a draft saved ten times and
		 * never sent would be promised ten different numbers, each of them
		 * whatever the counter happened to be on that afternoon.
		 */

		/*
		 * The bar reads left to right as where the document lives and a way to
		 * look at it — then, after the gap, the things you do to it. What it is
		 * for is written on the document, under its heading, which is where it
		 * appears on the copy the client reads.
		 */
		if ( ! $is_new ) {
			$this->permalink_row( $estimate );
		}

		/*
		 * On both screens. The status is what issues a document now, so it is
		 * the one control on this bar that a new one most needs — and the two
		 * screens were different shapes for no reason a person writing an
		 * estimate would recognise.
		 */
		$this->status_control( $estimate );

		/*
		 * The way across, immediately left of the file. It is the last thing
		 * on the bar that is about this document — outside the issued check,
		 * because a draft can be linked to something too.
		 */
		$this->switch_buttons( $estimate );

		/*
		 * Copy (and Delete, on a draft), just left of the PDF (the owner,
		 * 24 Nov 2026).
		 */
		if ( ! $is_new ) {
			// Delete only while it is a draft: an issued document is archived, so its number and its payments stay on record.
			foreach (
				array_filter(
					[
						'duplicate' => [ __( 'Duplicate', 'polite-reminder' ), 'admin-page', false ],
						'delete'    => $estimate->is_issued() ? null : [ __( 'Delete', 'polite-reminder' ), 'trash', true ],
					]
				) as $action => [ $label, $icon, $destructive ]
			) {
				printf(
					'<a href="%s" class="button pr-icon-button%s"%s aria-label="%s" title="%s">'
					. '<span class="dashicons dashicons-%s" aria-hidden="true"></span></a>',
					esc_url(
						wp_nonce_url(
							$this->url( [ 'action' => $action, $this->kind->param => (int) $estimate->id ] ),
							\PoliteReminder\Admin\Screen\Documents::row_nonce( $action, (int) $estimate->id )
						)
					),
					$destructive ? ' pr-icon-danger' : '',
					$destructive
						? sprintf(
							' onclick="return confirm(%s)"',
							esc_attr(
								wp_json_encode(
									sprintf(
										/* translators: %s: the estimate number or name. */
										__( 'Delete %s permanently? This cannot be undone.', 'polite-reminder' ),
										$estimate->display_number()
									)
								)
							)
						)
						: '',
					esc_attr( $label ),
					esc_attr( $label ),
					esc_attr( $icon )
				);
			}
		}

		/*
		 * The token is minted here if the document has not got one yet, which
		 * covers everything issued before there was a client-facing page to
		 * link to. It is one UPDATE, once, and never again.
		 */
		if ( $estimate->is_issued() ) {
			$token = ( new DocumentRepository() )->token_for( $estimate );

			/*
			 * The same file the client downloads, from the same address —
			 * so what is checked here is what they get, rather than a second
			 * rendering that could differ.
			 *
			 * Left out where the server cannot render one, for the same reason
			 * it is left off the client's page: a button that produces an
			 * error is worse than no button.
			 */
			$pdf = PublicLink::pdf_url( $estimate->type, $token );

			if ( '' !== $pdf && ( new DocumentFile() )->available() ) {
				/*
				 * It says PDF. It was the icon alone, which asks somebody to
				 * know what a dashicon of a page means before they can find
				 * the thing they came for — and the two buttons either side of
				 * it are icons too, so it read as one of a row of shapes
				 * rather than as the file everybody asks for by name.
				 */
				printf(
					'<a href="%1$s" class="button pr-nav-pdf" download title="%2$s">'
					. '<span class="dashicons dashicons-pdf" aria-hidden="true"></span>%3$s</a> ',
					esc_url( $pdf ),
					esc_attr__( 'Download PDF', 'polite-reminder' ),
					esc_html__( 'PDF', 'polite-reminder' )
				);
			}
		}

		/*
		 * View, beside Save (the owner, 24 Nov 2026): it was a
		 * plain button at the start of the row and was lost there. Looking
		 * at the client's copy is what somebody does straight after saving.
		 */
		if ( ! $is_new ) {
			$this->view_button( $estimate );
		}

		/*
		 * One button, and it says Save.
		 *
		 * There were three between them — "Save and issue", "Save draft" and
		 * "Save" — which made issuing a second thing to remember on the way
		 * past, and made the new screen and the editing screen offer different
		 * words for the same act. What happens to the document is said by the
		 * status beside this, which is the control that means it.
		 */
		submit_button( __( 'Save', 'polite-reminder' ), 'primary', 'submit', false );

		echo '</div></div></div>';
	}

	/**
	 * The status control. Rendered where it is useful, which is more than once.
	 *
	 * Only the statuses somebody decides. Expired and dated-ahead come from
	 * the calendar, and offering them would let a person choose a state the
	 * dates immediately contradict.
	 */
	/**
	 * Where the document has got to, and how to say it has got somewhere else.
	 *
	 * It was a native select, full width and filled with the status colour. A
	 * form control was doing the work of a label: the thing you look at when
	 * you open this screen is where the document stands, and that was being
	 * said by a forty-pixel coloured slab with a browser's own arrow on it.
	 * The sentence under it then said the same thing again in words.
	 *
	 * So the state is a state — a dot in its colour and its name — and it
	 * happens to open a list. The colour moved to the dot: one small mark of it
	 * reads as a status, a filled box reads as a warning about something.
	 *
	 * The list carries each status's sentence beside it, which is where that
	 * sentence is actually worth reading: at the moment you are deciding, not
	 * underneath the answer you already gave.
	 */
	private function status_control( Document $estimate ): void {
		$current = (string) ( $this->values['status'] ?? $estimate->status );

		/*
		 * What the button says is what the document is, which is not always
		 * what it is set to. An estimate past its valid-until date is stored as
		 * pending and is expired, and a bar reading "Pending" in blue over a
		 * sheet with an amber rule across it is the screen disagreeing with
		 * itself about the only fact it is there to state.
		 *
		 * The list still offers what can be set, with the stored one ticked —
		 * because that is the truth too: it is pending, and the date has
		 * overtaken it.
		 */
		$shown = $estimate->display_status();

		echo '<div class="pr-pick">';

		/*
		 * A button on a bar of buttons, shaped like its neighbours by core's
		 * own button class — but tinted, because this one is not a thing you do
		 * to the document, it is what the document is. There was a dot doing
		 * that job while the button stayed white; a dot is what you need when
		 * the thing it sits on cannot take the colour itself, and this one can.
		 */
		printf(
			'<button type="button" class="button pr-pick-now pr-pick-%1$s"'
			. ' aria-haspopup="listbox" aria-expanded="false">'
			. '<span class="pr-pick-name">%2$s</span>'
			. '<span class="pr-pick-caret" aria-hidden="true"></span>'
			. '<span class="screen-reader-text">%3$s</span></button>',
			esc_attr( DocumentStatus::tone( $shown ) ),
			esc_html( DocumentStatus::label( $shown, $estimate->type ) ),
			esc_attr__( 'Change the status', 'polite-reminder' )
		);

		echo '<div class="pr-pick-list" role="listbox" hidden>';

		/*
		 * What it is, when that is not what it is set to.
		 *
		 * The button reads PART PAID and the tick sits on PENDING, and both
		 * are true — money has come and the client has still not settled it —
		 * but a menu that says two things and explains neither reads as a
		 * fault. This is the sentence that reconciles them, and it is not a
		 * choice: nobody sets a document to part paid, a payment does.
		 */
		if ( $shown !== $current ) {
			printf(
				'<p class="pr-pick-state">'
				. '<span class="pr-badge pr-badge-%1$s">%2$s</span>'
				. '<span class="pr-pick-why">%3$s</span></p>',
				esc_attr( DocumentStatus::tone( $shown ) ),
				esc_html( DocumentStatus::label( $shown, $estimate->type ) ),
				esc_html( DocumentStatus::description( $shown, $estimate->type ) )
			);
		}

		foreach ( DocumentStatus::choices( $estimate ) as $status ) {
			/*
			 * Archived is set apart. It is not a fifth thing that can happen to
			 * an estimate, it is filing one away, and a row of five equal
			 * choices invites it to be pressed by somebody aiming at Declined.
			 */
			printf(
				'<button type="button" class="pr-pick-choice%1$s" role="option" data-status="%2$s"'
				. ' aria-selected="%3$s">'
				. '<span class="pr-badge pr-badge-%4$s">%5$s</span>'
				. '<span class="pr-pick-why">%6$s</span></button>',
				DocumentStatus::ARCHIVED === $status ? ' pr-pick-apart' : '',
				esc_attr( $status ),
				$status === $current ? 'true' : 'false',
				esc_attr( DocumentStatus::tone( $status ) ),
				esc_html( DocumentStatus::label( $status, $estimate->type ) ),
				esc_html( DocumentStatus::description( $status, $estimate->type ) )
			);
		}

		echo '</div></div>';
	}

	/**
	 * The document, as the client will read it, with fields in it.
	 *
	 * Not a stack of panels containing the same facts in a different order.
	 * Every field is in the place its result appears, which means there is one
	 * thing on the screen to look at and no translating between what you are
	 * typing and what is being made.
	 *
	 * @param DocumentLine[] $lines
	 */
	private function sheet( Document $estimate, ?Client $client, array $lines ): void {
		/*
		 * The rule across the top of the sheet takes the status's colour. It is
		 * the brand accent on the client's copy, where there is one document
		 * and no status to report; here it is the one piece of the screen big
		 * enough to say where this one stands without a word on it.
		 */
		printf(
			'<div class="pr-sheet pr-sheet-edit pr-tone-%s">',
			esc_attr( DocumentStatus::tone( $estimate->display_status() ) )
		);

		( new DocumentPage() )
			->editable( new DocumentEditor( $this->errors, $this->values ) )
			->sheet( $estimate, $client, $lines, [ 'token' => '', 'nonce' => '' ] );

		echo '</div>';

		$this->line_template( DocumentPage::line_gutter( $estimate ) );

		/**
		 * Fires after the editor's sheet: where an add-on prints a script of
		 * its own.
		 *
		 * @param Document $document The document.
		 */
		do_action( 'polite_reminder_document_editor_footer', $estimate );
	}

	/**
	 * An empty line, ready to be typed into.
	 */
	private static function blank_line(): DocumentLine {
		$input = new LineInput(
			tax_rate: Settings::default_tax_rate(),
			tax_name: Settings::default_tax_name()
		);

		return new DocumentLine(
			id: null,
			document_id: 0,
			input: $input,
			totals: Totals::for_line( $input, Settings::currency() )
		);
	}

	/**
	 * The blank line the Add button clones.
	 *
	 * In a template element so the browser does not try to make sense of table
	 * rows sitting outside a table, and so its fields are never submitted.
	 */
	private function line_template( bool $gutter ): void {
		echo '<template id="pr-line-template">';

		ob_start();
		( new DocumentPage() )
			->editable( new DocumentEditor() )
			->gutter( $gutter )
			->row( self::blank_line(), 0, Settings::currency(), true );
		$markup = (string) ob_get_clean();

		/*
		 * The index is a placeholder the script fills in with the real
		 * position.
		 *
		 * There was a third substitution here, for the number a line used to
		 * carry beside its handle — matched through its own class rather than
		 * as a bare `>1<`, which had matched the first stray 1 in the markup
		 * on any line that had one. Lines are not numbered any more, so the
		 * rule it was guarding against has nothing left to guard.
		 */
		echo wp_kses(
			str_replace(
				[ 'lines[0]', 'pr-line-0-' ],
				[ 'lines[__INDEX__]', 'pr-line-__INDEX__-' ],
				$markup
			),
			Html::allowed()
		);

		echo '</template>';

		// What a line gains when it is a product: a box for its unit.
		printf(
			'<template id="pr-line-unit-template">%s</template>',
			wp_kses( DocumentEditor::unit_field( '__INDEX__', '' ), Html::allowed() )
		);

		// The header a kind's first line brings with it.
		foreach ( array_keys( DocumentEditor::kinds() ) as $kind ) {
			ob_start();
			( new DocumentPage() )
				->editable( new DocumentEditor() )
				->gutter( $gutter )
				->section_head( $kind, true );

			printf( '<template id="pr-section-template-%s">%s</template>', esc_attr( $kind ), wp_kses( (string) ob_get_clean(), Html::allowed() ) );
		}
	}
	private function status_panel( Document $estimate, ?Client $client ): void {
		Ui::panel(
			__( 'Information', 'polite-reminder' ),
			function () use ( $estimate ) {
				/*
				 * Only what does not print. The client, the reference, the
				 * number, the dates, the attachments, the notes and the terms
				 * are all on the document above, and were drawn here a second
				 * time as copies (D7, 11 Nov 2026): a page twice as long, with
				 * every field in it twice.
				 *
				 * What the document is, and the piece of work it belongs to.
				 */
				$type_control = $this->type_control( $estimate );

				// Only with something in it: an empty row drew a blank strip and a rule above the password.
				if ( '' !== $type_control || has_action( 'polite_reminder_document_client_fields' ) ) {
					echo '<div class="pr-details">';

					if ( '' !== $type_control ) {
						Ui::field( __( 'Document type', 'polite-reminder' ), $type_control, 'pr-change_type' );
					}

					/**
					 * Fires in the panel's first row: where an add-on puts a field
					 * of its own beside the client.
					 *
					 * @param Document             $document The document.
					 * @param array<string, mixed> $values   What the form last posted, when it bounced.
					 */
					do_action( 'polite_reminder_document_client_fields', $estimate, $this->values );

					echo '</div>';
				}

				/*
				 * Where the document lives and what it asks for on the way in.
				 * The address itself is on the bar; this is the part of it that
				 * is this document's to change, and changing it stops the old
				 * link working.
				 *
				 * The password beside it because it is the same question: this
				 * is the way in, and this is what it wants. Empty means none,
				 * which is the whole of switching it off. Shown rather than
				 * starred out — it is a code the sender has to read back to tell
				 * a client, and one that can only be replaced and never looked
				 * up gets written on a note beside the screen instead.
				 */
				echo '<div class="pr-details">';

				if ( $estimate->is_issued() ) {
					Ui::field(
						__( 'Link ending', 'polite-reminder' ),
						sprintf(
							'<input type="text" id="pr-side-public_token" name="public_token"'
							. ' class="pr-input" value="%s"'
							. ' spellcheck="false" autocapitalize="off" autocomplete="off" />',
							esc_attr( (string) ( $this->values['public_token'] ?? ( new DocumentRepository() )->token_for( $estimate ) ) )
						),
						'pr-side-public_token'
					);
				}

				// The password: empty is none. Shown, not starred out: it is read back to the client.
				Ui::field(
					__( 'Password (Optional)', 'polite-reminder' ),
					sprintf(
						'<span class="pr-field-inline">'
						. '<input type="text" id="pr-side-access_password" name="access_password"'
						. ' class="pr-input" value="%1$s" placeholder="%2$s"'
						. ' spellcheck="false" autocapitalize="off" autocomplete="off" />'
						. '<span class="pr-field-note">%3$s</span></span>',
						esc_attr( (string) ( $this->values['access_password'] ?? $estimate->access_password ?? '' ) ),
						esc_attr__( 'None', 'polite-reminder' ),
						esc_html__( 'If entered, the client needs it to open the link.', 'polite-reminder' )
					),
					'pr-side-access_password',
					''
				);

				/**
				 * Fires in the document's "way in" panel, after the link
				 * ending and the password.
				 *
				 * @param Document             $document The document.
				 * @param array<string, mixed> $values   What the form last posted, when it bounced.
				 */
				do_action( 'polite_reminder_document_access_fields', $estimate, $this->values );

				echo '</div>';

				/**
				 * Fires in the document's details panel: where an add-on puts a
				 * field of its own.
				 *
				 * @param Document             $document The document.
				 * @param array<string, mixed> $values   What the form last posted, when it bounced.
				 */
				do_action( 'polite_reminder_document_detail_fields', $estimate, $this->values );

				$this->linked_row( $estimate );

				/*
				 * Archived hides where the document had got to, so it says so
				 * rather than leaving somebody to wonder what restoring does.
				 */
				if ( DocumentStatus::ARCHIVED === $estimate->status ) {
					printf(
						'<p class="pr-panel-note">%s</p>',
						esc_html(
							sprintf(
								/* translators: %s: the status it would go back to. */
								__( 'Set the status back to %s to restore it.', 'polite-reminder' ),
								DocumentStatus::label( DocumentStatus::restored( $estimate ) )
							)
						)
					);
				}
			},
			'pr-box-status',
			/*
			 * Ruled rows. A class the panel opts into rather than a rule keyed
			 * to its id: any panel laid out as a set of questions wants the
			 * lines, and a rule that has to be remembered by id is a rule the
			 * next panel silently misses.
			 */
			'pr-panel-rows'
		);
	}

	/**
	 * The files that go with the document.
	 *
	 * Its own box rather than a row in Information, because it is a list that
	 * grows and the panel above it is a set of fields that does not.
	 *
	 * Every attached file is a hidden input, so the set and its order are
	 * whatever the form says at the moment Save is pressed — the same as every
	 * other field on this screen. Nothing is written when a file is chosen or
	 * dropped, which means backing out of a change is closing the page, and a
	 * file removed by mistake is a file still attached until you save.
	 */
	/**
	 * What happens the moment a client says yes.
	 *
	 * On estimates only. An invoice is not accepted — it is paid — so a panel
	 * asking what to do when this one is accepted would be a question with no
	 * answer on half the screens it appeared on.
	 *
	 * Per document rather than only in the settings, because the answer is not
	 * the same for every job. A refit wants its invoice in front of the
	 * client while they are still saying yes; a fifty-pound part does not, and
	 * sending somebody straight to one reads as a demand rather than
	 * a thank-you. The setting stays as what to do when nothing here has an
	 * opinion.
	 */
	private function accepted_panel( Document $estimate ): void {
		/*
		 * Estimates only. The guard asked whether this was an invoice, which
		 * another kind of bill is not, so the panel was on that screen too — asking
		 * what to do when a document nobody accepts is accepted.
		 */
		if ( $this->kind->takes_money() ) {
			return;
		}

		Ui::panel(
			__( 'On acceptance', 'polite-reminder' ),
			function () use ( $estimate ) {
				/*
				 * One question here — which document to raise — and Redirect
				 * below it, because it is not an alternative to it. Whether
				 * the client is sent to what was raised is true of whichever
				 * was chosen. They were all one list once, which made them
				 * exclusive.
				 */
				printf( '<h3 class="pr-subhead">%s</h3>', esc_html__( 'Create', 'polite-reminder' ) );

				$chosen = (string) ( $this->values['accept_action'] ?? $estimate->accept_action );

				if ( ! AcceptAction::is_valid( $chosen ) ) {
					$chosen = AcceptAction::INHERIT;
				}

				echo '<div class="pr-accept">';

				foreach ( AcceptAction::offered() as $action ) {
					printf(
						'<label class="pr-accept-choice">'
						. '<input type="radio" name="accept_action" value="%1$s"%2$s data-pr-accept />'
						. '<span class="pr-accept-what">%3$s</span>'
						. '<span class="pr-accept-why">%4$s</span>'
						. '</label>',
						esc_attr( $action ),
						$action === $chosen ? ' checked' : '',
						esc_html( AcceptAction::label( $action ) ),
						esc_html( AcceptAction::description( $action ) )
					);
				}

				/**
				 * Fires under the choices of what accepting creates, before
				 * Redirect.
				 *
				 * @param Document              $estimate The estimate.
				 * @param string                $chosen   The choice made.
				 * @param array<string, mixed>  $values   What the form last posted, when it bounced.
				 * @param array<string, string> $errors   What was wrong with it.
				 */
				do_action( 'polite_reminder_accept_panel_after', $estimate, $chosen, $this->values, $this->errors );

				echo '</div>';
				$this->redirect_field( $estimate );

				/**
				 * Fires at the foot of the On acceptance panel, after Redirect:
				 * where an add-on asks questions of its own about accepting.
				 *
				 * @param Document              $estimate The estimate.
				 * @param array<string, mixed>  $values   What the form last posted, when it bounced.
				 * @param string                $chosen   What accepting creates, as chosen.
				 * @param array<string, string> $errors   What was wrong with it.
				 */
				do_action( 'polite_reminder_accept_panel_end', $estimate, $this->values, $chosen, $this->errors );
			},
			'pr-accepted-panel'
		);
	}

	/**
	 * Whether the client lands on what was raised.
	 *
	 * Its own answer rather than one of the choices above, because it is not
	 * an alternative to any of them. A checkbox: it is true or it is not, and
	 * it is true of whichever document was chosen.
	 */
	private function redirect_field( Document $estimate ): void {
		/*
		 * A new estimate starts from the site setting; one that has been saved
		 * owns its own answer. The setting is a default rather than a rule for
		 * the same reason the validity and payment terms are: changing it today
		 * must not change what a document already sitting in somebody's inbox
		 * will do when they press Accept.
		 */
		$on = array_key_exists( 'accept_redirect', $this->values )
			? (bool) $this->values['accept_redirect']
			: ( null === $estimate->id ? Settings::redirect_on_accept() : $estimate->accept_redirect );

		/*
		 * No heading over it. The checkbox says "Redirect the client to the
		 * document on acceptance", so a heading reading "Redirect" above it
		 * was the same word twice with nothing between them — a label for a
		 * section of one control that already labels itself.
		 */

		printf(
			'<label class="pr-accept-choice pr-accept-also">'
			. '<input type="checkbox" name="accept_redirect" value="1"%1$s />'
			. '<span class="pr-accept-what">%2$s</span>'
			. '<span class="pr-accept-why">%3$s</span>'
			. '</label>',
			$on ? ' checked' : '',
			esc_html__( 'Redirect the client to the document on acceptance', 'polite-reminder' ),
			esc_html__( 'The document is issued at once and can be viewed and paid. Otherwise it is created as a draft.', 'polite-reminder' )
		);
	}

	/**
	 * What has been paid, and what is still owed.
	 *
	 * Not on estimates. An estimate is agreed to rather than paid, and a
	 * payments panel there would be a ledger for money nobody has asked for.
	 *
	 * Not on a document that has never been saved either: a payment is
	 * recorded against an id, and there is not one yet.
	 */
	private function payments_panel( Document $document ): void {
		// Only a bill takes payments.
		if ( ! $this->kind->takes_money() || null === $document->id || ! DocumentType::is_bill( $document->type ) ) {
			return;
		}

		Ui::panel(
			__( 'Payments', 'polite-reminder' ),
			function () use ( $document ) {
				$payments = ( new PaymentRepository() )->for_document( (int) $document->id );

				echo '<div class="pr-details pr-money">';

				Ui::fact( __( 'Total', 'polite-reminder' ), ( new Money( $document->gross_total, $document->currency ) )->format() );
				Ui::fact( __( 'Paid', 'polite-reminder' ), ( new Money( $document->paid_total, $document->currency ) )->format() );

				/*
				 * The balance, said last and said plainly. It is the number
				 * somebody opened this panel for, and it is the one figure
				 * here that is worked out rather than recorded.
				 */
				printf(
					'<div class="pr-detail-field pr-balance"><span class="pr-field-label">%s</span>'
					. '<span class="pr-fact-value pr-balance-value">%s</span></div>',
					esc_html__( 'Balance', 'polite-reminder' ),
					esc_html( ( new Money( $document->balance(), $document->currency ) )->format() )
				);

				echo '</div>';

				printf( '<h3 class="pr-subhead">%s</h3>', esc_html__( 'Received', 'polite-reminder' ) );

				if ( [] === $payments ) {
					printf(
						'<p class="pr-empty">%s</p>',
						esc_html__( 'No payments recorded.', 'polite-reminder' )
					);
				} else {
					echo '<ul class="pr-payments">';

					foreach ( $payments as $payment ) {
						$this->payment_row( $document, $payment );
					}

					echo '</ul>';
				}

				/**
				 * Fires in a document's Payments panel, between what has been
				 * received and recording a payment.
				 *
				 * @param Document $document The document the panel is for.
				 */
				do_action( 'polite_reminder_payments_panel_middle', $document );

				printf( '<h3 class="pr-subhead">%s</h3>', esc_html__( 'Record a payment', 'polite-reminder' ) );

				$this->payment_form( $document );
			},
			'pr-payments-panel'
		);
	}

	/**
	 * One payment, drawn the way a history entry is drawn.
	 *
	 * It is the same kind of thing: something that happened on a date, by
	 * somebody, that cannot be edited afterwards — only recorded or removed.
	 * Giving the two the same shape means one idiom to learn rather than two,
	 * and the colour carries the fact that matters at a glance: money in is
	 * green, money back out is red.
	 */
	private function payment_row( Document $document, Payment $payment ): void {
		$refund = $payment->is_refund();

		/**
		 * Filters how a payment reads in a document's list of them. An add-on
		 * that makes payments of another sort words them here; 'flag', if
		 * not empty, is shown beside the type as a chip of its own.
		 *
		 * @param array{type: string, how: string, said: string[], remove: string, confirm: string, flag: string} $words
		 * @param Payment  $payment  The payment.
		 * @param Document $document The document it is listed on.
		 */
		$words = (array) apply_filters(
			'polite_reminder_payment_row',
			[
				'type'    => $refund ? __( 'Refund', 'polite-reminder' ) : __( 'Payment', 'polite-reminder' ),
				'how'     => Payment::method_label( $payment->method ),
				'said'    => array_filter( [ $payment->reference, (string) ( $payment->note ?? '' ) ], static fn( string $part ): bool => '' !== $part ),
				'remove'  => __( 'Remove this payment', 'polite-reminder' ),
				'confirm' => __( 'Remove this payment? The document is saved with it gone.', 'polite-reminder' ),
				'flag'    => '',
			],
			$payment,
			$document
		);

		$said = array_map( 'strval', (array) ( $words['said'] ?? [] ) );
		$flag = (string) ( $words['flag'] ?? '' );

		printf(
			'<li class="pr-payment %1$s">'
			. '<button type="submit" class="pr-payment-off" name="drop_payment" value="%2$d" title="%3$s" aria-label="%3$s" onclick="return confirm(this.getAttribute(\'data-confirm\'))" data-confirm="%10$s">'
			. '<span class="dashicons dashicons-no-alt" aria-hidden="true"></span></button>'
			. '<p class="pr-payment-meta">'
			. '<span class="pr-payment-type">%4$s</span>%11$s'
			. '<strong>%5$s</strong> %6$s'
			. '</p>'
			. '<p class="pr-payment-body"><span class="pr-payment-much">%7$s</span>%8$s</p>'
			. '<p class="pr-payment-kept">%9$s</p>'
			. '</li>',
			$refund ? 'pr-payment-back' : 'pr-payment-in',
			(int) $payment->id,
			esc_attr( (string) ( $words['remove'] ?? '' ) ),
			esc_html( (string) ( $words['type'] ?? '' ) ),
			esc_html( self::when( $payment->paid_on ) ),
			esc_html( (string) ( $words['how'] ?? '' ) ),
			esc_html( ( new Money( $payment->amount, $document->currency ) )->format() ),
			[] === $said ? '' : '<span class="pr-payment-what">' . esc_html( implode( ' · ', $said ) ) . '</span>',
			esc_html( self::kept( $payment ) ),
			esc_attr( (string) ( $words['confirm'] ?? '' ) ),
			'' === $flag ? '' : '<span class="pr-payment-type pr-payment-flag">' . esc_html( $flag ) . '</span>'
		);
	}

	/**
	 * When the payment was entered, and by whom.
	 *
	 * The date a payment was received and the date somebody typed it in are
	 * different facts and are often different days — a transfer that landed on
	 * Friday is reconciled on Monday. The first is the accounting date and
	 * leads the row; this is the audit trail, which is what answers "who put
	 * that there" three months later.
	 */
	public static function kept( Payment $payment ): string {
		$who  = 0 === $payment->recorded_by ? null : get_userdata( $payment->recorded_by );
		$when = self::when( null === $payment->created_at ? null : substr( $payment->created_at, 0, 10 ) );

		if ( '' === $when ) {
			return '';
		}

		/**
		 * Filters the two sentences that say when a payment was entered: one
		 * with a date, one with a date and a name.
		 *
		 * @param array{0: string, 1: string} $formats
		 * @param Payment                     $payment
		 */
		$formats = (array) apply_filters(
			'polite_reminder_payment_kept',
			[
				/* translators: %s: a date. */
				__( 'Recorded %s', 'polite-reminder' ),
				/* translators: 1: a date, 2: a person's name. */
				__( 'Recorded %1$s by %2$s', 'polite-reminder' ),
			],
			$payment
		);

		return $who instanceof \WP_User
			? sprintf( (string) ( $formats[1] ?? '%1$s' ), $when, $who->display_name )
			: sprintf( (string) ( $formats[0] ?? '%s' ), $when );
	}

	public static function when( ?string $date ): string {
		if ( null === $date || '' === $date ) {
			return '';
		}

		return Dates::written( $date );
	}

	/**
	 * Recording one.
	 *
	 * Inside the document's own form, so every control carries a name the save
	 * knows and nothing here submits on its own. A payment is written by the
	 * ordinary Save, which means the figures on the panel and the document are
	 * never briefly out of step with each other.
	 */
	private function payment_form( Document $document ): void {
		echo '<div class="pr-details pr-payment-new">';

		Ui::field(
			__( 'Amount', 'polite-reminder' ),
			sprintf(
				// payment_once: one recording per drawing of the form, so a double click or a second press during a slow save records it once (review A8).
				'<input type="text" inputmode="decimal" id="pr-payment_amount" name="payment_amount" class="pr-f" value="" autocomplete="off" placeholder="%s" /><input type="hidden" name="payment_once" value="' . esc_attr( wp_generate_uuid4() ) . '" />%s',
				esc_attr( ( new Money( $document->balance(), $document->currency ) )->amount() ),
				null === ( $this->errors['payment_amount'] ?? null )
					? ''
					: '<p class="pr-error">' . esc_html( (string) $this->errors['payment_amount'] ) . '</p>'
			),
			'pr-payment_amount'
		);

		Ui::field(
			__( 'Date received', 'polite-reminder' ),
			sprintf(
				'<input type="date" id="pr-payment_on" name="payment_on" class="pr-f" value="%s" />',
				esc_attr( (string) wp_date( 'Y-m-d' ) )
			),
			'pr-payment_on'
		);

		$methods = '';

		foreach ( Payment::methods() as $method ) {
			$methods .= sprintf(
				'<option value="%s">%s</option>',
				esc_attr( $method ),
				esc_html( Payment::method_label( $method ) )
			);
		}

		Ui::field(
			__( 'Method', 'polite-reminder' ),
			'<select id="pr-payment_method" name="payment_method" class="pr-f">' . $methods . '</select>',
			'pr-payment_method'
		);

		Ui::field(
			__( 'Reference', 'polite-reminder' ),
			'<input type="text" id="pr-payment_reference" name="payment_reference" class="pr-f" value="" autocomplete="off" />',
			'pr-payment_reference'
		);

		echo '</div>';

		/**
		 * Fires under the fields a payment is recorded with, before its
		 * button: where an add-on puts a choice of its own about the
		 * payment being typed in. What was chosen is read back at
		 * polite_reminder_typed_payment.
		 *
		 * @param Document $document The document the payment is against.
		 */
		do_action( 'polite_reminder_payment_form_end', $document );

		/*
		 * Its own button, beside the fields (D8). It is the ordinary Save,
		 * which is what records it, but the Save at the top of the page was
		 * a long scroll away from the fields it was saving.
		 */
		printf(
			'<p class="pr-send-act"><button type="submit" class="button" name="pr_record_payment" value="1">%1$s</button>'
			. '<span class="description">%2$s</span></p>',
			esc_html__( 'Record payment', 'polite-reminder' ),
			esc_html__( 'The document is saved with it. A negative amount is a refund.', 'polite-reminder' )
		);
	}

	/**
	 * Which kind of bill this is.
	 *
	 * A field like any other. Nothing else moves with it — not the number, not
	 * the dates, not the money — because two kinds of bill are the
	 * same document under two headings and changing which one it wears is a
	 * change of one column.
	 *
	 * This had a conversion behind it once, with a renumbering and a history
	 * entry and a confirmation on the bar. All of that was machinery invented
	 * for a distinction that does not exist here.
	 */
	/**
	 * The control that switches a bill between the headings it can wear, or
	 * nothing where there is only the one.
	 *
	 * Returned rather than printed, so it can stand beside the number — the two
	 * of them are what the document is called — instead of taking a rule and a
	 * row to itself.
	 */
	private function type_control( Document $document ): string {
		// Only a bill wears another bill's heading.
		if ( ! $this->kind->takes_money() || ! DocumentType::is_bill( $this->kind->type ) || ! DocumentType::is_bill( $document->type ) ) {
			return '';
		}

		if ( null === $document->id ) {
			return '';
		}

		$chosen = (string) ( $this->values['change_type'] ?? $document->type );

		/**
		 * Filters the headings a bill can be given: an invoice, and any
		 * other kind of bill an add-on names and offers. The document's own
		 * is always offered, or saving anything else on it would turn it
		 * into something else.
		 *
		 * @param string[] $types
		 */
		$types = (array) apply_filters( 'polite_reminder_invoice_types', [ DocumentType::INVOICE ] );

		if ( ! in_array( $document->type, $types, true ) ) {
			$types[] = $document->type;
		}

		// In the order the types are known in, and only kinds of bill.
		$types = array_values( array_intersect( DocumentType::bills(), $types ) );

		/*
		 * Named change_type and not document_type. That name is already the
		 * one every admin form posts to say which screen it belongs to — a
		 * second field with it would rewrite the screen's own idea of what it
		 * is looking at, and the save would redirect to the wrong list.
		 */
		if ( 1 >= count( $types ) ) {
			return '';
		}

		$options = '';

		foreach ( $types as $type ) {
			$options .= sprintf(
				'<option value="%1$s"%2$s>%3$s</option>',
				esc_attr( $type ),
				$type === $chosen ? ' selected' : '',
				esc_html( DocumentType::label( $type ) )
			);
		}

		return '<select id="pr-change_type" name="change_type" class="pr-f" data-pr-doc-type>' . $options . '</select>';
	}

	/**
	 * Send this document to the people it is for.
	 *
	 * The automatic notification goes when a document is issued, if that is
	 * switched on. This is the other half: the copy somebody sends on purpose
	 * — again, later, to one more person, or with a line explaining why.
	 *
	 * The sender is shown and not editable. Letting somebody type an arbitrary
	 * From is the single fastest way to have every invoice land in spam: the
	 * address has to be one this server is authorised to send for, and the
	 * business's own address is already the Reply-To, so a reply reaches them
	 * either way.
	 */
	private function send_panel( Document $document ): void {
		$recipients = ( new RecipientRepository() )->for_client( (int) $document->client_id );
		$event      = DocumentType::ESTIMATE === $document->type ? 'estimate_sent' : 'invoice_sent';
		$offer      = Notifications::for_sending( $document->type );

		echo '<div class="pr-send">';

		/*
		 * Which notification, chosen first because it decides what the rest
		 * of the panel is addressing. The document's own announcement is
		 * selected, which is what the button always sent before there was a
		 * choice. The pre-ticked recipients follow that default rather than
		 * the selection — re-ticking them per choice needs a round trip the
		 * panel does not make, and an address deliberately ticked should not
		 * be quietly unticked by changing the message.
		 */
		printf( '<p class="pr-send-what"><label for="pr_send_event">%s</label> ', esc_html__( 'Notification', 'polite-reminder' ) );

		echo '<select name="pr_send_event" id="pr_send_event">';

		foreach ( $offer as $key => $label ) {
			printf(
				'<option value="%1$s"%2$s>%3$s</option>',
				esc_attr( $key ),
				$key === $event ? ' selected' : '',
				esc_html( $label )
			);
		}

		echo '</select></p>';

		printf(
			'<p class="pr-send-from"><span>%1$s</span> <code>%2$s</code></p>'
			. '<p class="description">%3$s</p>',
			esc_html__( 'From', 'polite-reminder' ),
			esc_html( Postman::from_address() ),
			esc_html(
				sprintf(
					/* translators: %s: an email address. */
					__( 'Replies are delivered to %s.', 'polite-reminder' ),
					Settings::business_email()
				)
			)
		);

		echo '<fieldset class="pr-send-to"><legend>' . esc_html__( 'Send to', 'polite-reminder' ) . '</legend>';

		if ( [] === $recipients ) {
			printf(
				'<p class="description pr-send-nobody">%s</p>',
				esc_html__( 'No contacts are recorded for this client. Add one to their record, or enter an address below.', 'polite-reminder' )
			);
		}

		foreach ( $recipients as $recipient ) {
			$address = (string) $recipient->email_address();

			if ( '' === $address ) {
				continue;
			}

			$name = $recipient->display_name();

			printf(
				'<label class="pr-send-one"><input type="checkbox" name="pr_send_to[]" value="%1$s"%2$s> %3$s</label>',
				esc_attr( $address ),
				/*
				 * Ticked for whoever would have been sent it automatically, so
				 * the button does the expected thing on the first press and
				 * anybody who wants somebody else has to say so deliberately.
				 */
				$recipient->wants( $event ) ? ' checked' : '',
				esc_html( $name === $address ? $address : $name . ' — ' . $address )
			);
		}

		printf(
			'<label class="pr-send-one pr-send-other"><span class="screen-reader-text">%1$s</span>'
			. '<input type="email" name="pr_send_other" value="" placeholder="%2$s" class="regular-text"></label>',
			esc_html__( 'Another address', 'polite-reminder' ),
			esc_attr__( 'someone@example.com', 'polite-reminder' )
		);

		printf(
			'<label class="pr-send-one"><input type="checkbox" name="pr_send_copy" value="1"> %s</label>',
			esc_html__( 'Send me a copy', 'polite-reminder' )
		);

		echo '</fieldset>';

		printf(
			'<p><label class="pr-send-note-label" for="pr_send_note">%1$s</label>'
			. '<textarea id="pr_send_note" name="pr_send_note" rows="3" class="large-text" placeholder="%2$s"></textarea>'
			. '<span class="description">%3$s</span></p>',
			esc_html__( 'Add a note', 'polite-reminder' ),
			esc_attr__( 'Optional. Appears above the link in the message.', 'polite-reminder' ),
			esc_html__( 'Included in this message only. Not stored on the document.', 'polite-reminder' )
		);

		printf(
			'<p class="pr-send-act"><button type="submit" class="button button-primary" name="pr_send" value="1">%1$s</button>'
			. '<span class="description">%2$s</span></p>',
			esc_html__( 'Send', 'polite-reminder' ),
			esc_html__( 'The document is saved before the message is sent.', 'polite-reminder' )
		);

		/**
		 * Fires at the foot of the Send panel.
		 *
		 * @param Document $document The document.
		 * @param bool     $billing  Whether it is a bill: a document the client owes.
		 */
		do_action( 'polite_reminder_send_panel_after', $document, $this->kind->takes_money() && DocumentType::is_bill( $document->type ) );

		echo '</div>';
	}

	/**
	 * Everything that has happened to this document, and a place to add to it.
	 *
	 * Last on the screen, because it is the only part that is read rather than
	 * filled in — and the only part that is read when something has gone
	 * wrong, which is not most days.
	 *
	 * The note box comes before the trail rather than after it. Writing one
	 * down is the thing you came here to do; reading back is the thing you do
	 * while deciding what to write.
	 */
	/** How many entries of the trail a page shows. */
	private const HISTORY_PER_PAGE = 12;

	private function history_panel( Document $estimate ): void {
		$id = (int) $estimate->id;

		Ui::panel(
			__( 'History', 'polite-reminder' ),
			function () use ( $id ): void {
				/*
				 * A label on its own, not in a paragraph. The paragraph took
				 * core's margin above it, on top of the panel's own padding,
				 * and this was the one panel whose first line sat lower than
				 * everybody else's.
				 */
				printf(
					'<label for="pr-new-note" class="pr-block-label">%s</label>',
					esc_html__( 'Add a note', 'polite-reminder' )
				);

				printf(
					'<textarea id="pr-new-note" name="new_note" rows="3" class="widefat" placeholder="%s">%s</textarea>',
					esc_attr__( 'Called to chase; revised prices to follow on Friday', 'polite-reminder' ),
					esc_textarea( (string) ( $this->values['new_note'] ?? '' ) )
				);

				printf(
					'<p class="description">%s</p>',
					esc_html(
						sprintf(
							/* translators: %s: what the business calls an estimate, lower case. */
							__( 'Saved with the %s and never shown to the client.', 'polite-reminder' ),
							$this->kind->lower()
						)
					)
				);

				if ( 0 === $id ) {
					/*
					 * Nothing has happened to a document that does not exist,
					 * and the note written beside it is saved with it — so the
					 * box is offered and the trail is not.
					 */
					return;
				}

				/*
				 * The trail in a wrapper of its own, so choosing a kind or a
				 * page can replace just this much of the screen. Reloading the
				 * page for it threw away whatever was half typed into the form
				 * around it, which is a poor price for looking at a filter.
				 */
				echo '<div class="pr-trail" data-pr-trail>';
				$this->trail( $id, $this->history_filter(), $this->history_page() );
				echo '</div>';
			},
			'pr-box-history'
		);
	}

	/**
	 * The filters, the entries and the pager, for one view of the trail.
	 *
	 * Public and given its view rather than reading the query string, because
	 * the same markup is asked for twice: once by the screen, and once by the
	 * request that swaps it when somebody picks a different kind.
	 */
	public function trail( int $id, string $filter, int $page ): void {
		$counts = $this->events->counts( Event::DOCUMENT, $id );

		$this->history_filters( $id, $filter, $counts );

		/*
		 * A page at a time. A document worked on for a fortnight collects a
		 * hundred entries, and a panel that shows all of them is a panel you
		 * scroll past to reach everything below it — the history was the
		 * longest thing on the screen and the least often read to the end.
		 */
		$total = (int) ( '' === $filter ? ( $counts['all'] ?? 0 ) : ( $counts[ $filter ] ?? 0 ) );
		$pages = max( 1, (int) ceil( $total / self::HISTORY_PER_PAGE ) );
		$page  = min( max( 1, $page ), $pages );

		$entries = $this->events->for_subject(
			Event::DOCUMENT,
			$id,
			$filter,
			self::HISTORY_PER_PAGE,
			( $page - 1 ) * self::HISTORY_PER_PAGE
		);

		if ( [] === $entries ) {
			Ui::empty_state( __( 'No entries yet.', 'polite-reminder' ) );

			return;
		}

		echo '<ol class="pr-history">';

		foreach ( $entries as $entry ) {
			$this->history_entry( $entry );
		}

		echo '</ol>';

		$this->history_pager( $id, $filter, $page, $pages, $total );
	}

	/**
	 * Whether a string names a kind of entry the trail can be filtered to.
	 *
	 * Used by the request that swaps the trail, which has to judge what it was
	 * handed rather than trust it.
	 */
	public static function is_history_kind( string $filter ): bool {
		return '' === $filter || in_array( $filter, array_keys( self::history_kinds() ), true );
	}

	/**
	 * Which kind of entry is being looked at.
	 *
	 * A link rather than a control, so a filtered history is a place you can
	 * send somebody — and so pressing Back does what Back should.
	 */
	/**
	 * Which page of the trail is being looked at.
	 */
	private function history_page(): int {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- choosing a view.
		return isset( $_GET['history_page'] ) ? max( 1, (int) $_GET['history_page'] ) : 1;
	}

	/**
	 * Where to look next, when there is more than a page of it.
	 *
	 * Links rather than a script: a page of history is a place you can send
	 * somebody, Back does what Back should, and it works on a screen whose
	 * JavaScript has failed — which is exactly the screen somebody reads the
	 * history of a document on when something has gone wrong.
	 */
	private function history_pager( int $id, string $filter, int $page, int $pages, int $total ): void {
		if ( $pages < 2 ) {
			return;
		}

		$link = function ( int $to ) use ( $id, $filter ): string {
			return $this->url(
				array_filter(
					[
						'action'       => 'edit',
						$this->kind->param => $id,
						'history'      => $filter,
						'history_page' => $to > 1 ? $to : null,
					]
				)
			) . '#pr-box-history';
		};

		echo '<div class="pr-history-pages">';

		printf(
			'<span class="pr-history-count">%s</span>',
			esc_html(
				sprintf(
					/* translators: 1: which page, 2: how many pages, 3: how many entries altogether. */
					_n( 'Page %1$s of %2$s, %3$s entry', 'Page %1$s of %2$s, %3$s entries', $total, 'polite-reminder' ),
					number_format_i18n( $page ),
					number_format_i18n( $pages ),
					number_format_i18n( $total )
				)
			)
		);

		echo '<span class="pr-history-steps">';

		foreach (
			[
				[ __( 'Newer', 'polite-reminder' ), $page - 1, $page > 1 ],
				[ __( 'Older', 'polite-reminder' ), $page + 1, $page < $pages ],
			] as [ $label, $to, $live ]
		) {
			if ( $live ) {
				printf( '<a class="button button-small" href="%s">%s</a>', esc_url( $link( $to ) ), esc_html( $label ) );

				continue;
			}

			// Drawn either way, so the pair does not move about as you page
			// through: a button that changes place is a button you have to
			// look for twice.
			printf( '<span class="button button-small disabled" aria-hidden="true">%s</span>', esc_html( $label ) );
		}

		echo '</span></div>';
	}

	private function history_filter(): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- choosing a view.
		$filter = isset( $_GET['history'] ) ? sanitize_key( wp_unslash( $_GET['history'] ) ) : '';

		return in_array( $filter, array_keys( self::history_kinds() ), true ) ? $filter : '';
	}

	/**
	 * @return array<string, string>
	 */
	private static function history_kinds(): array {
		$kinds = [
			Event::TYPE_NOTE    => __( 'Notes', 'polite-reminder' ),
			Event::TYPE_CHANGE  => __( 'Edits', 'polite-reminder' ),
			Event::TYPE_STATUS  => __( 'Status', 'polite-reminder' ),
			Event::TYPE_PAYMENT => __( 'Payments', 'polite-reminder' ),
			Event::TYPE_CREDIT  => __( 'Credits', 'polite-reminder' ),
			Event::TYPE_DELETED => __( 'Deleted', 'polite-reminder' ),
			Event::TYPE_CLIENT  => __( 'From the client', 'polite-reminder' ),
			Event::TYPE_VIEW    => __( 'Views', 'polite-reminder' ),
			Event::TYPE_FILE    => __( 'Files', 'polite-reminder' ),
		];

		/**
		 * Filters the kinds of entry a document's History can be narrowed
		 * to, each with its label: where an add-on that writes entries of
		 * its own names them.
		 *
		 * @param array<string, string> $kinds Label keyed by event type.
		 */
		return (array) apply_filters( 'polite_reminder_history_kinds', $kinds );
	}

	/**
	 * @param array<string, int> $counts
	 */
	private function history_filters( int $id, string $current, array $counts ): void {
		$links = [ '' => [ __( 'Everything', 'polite-reminder' ), $counts['all'] ?? 0 ] ];

		foreach ( self::history_kinds() as $key => $label ) {
			/*
			 * Only the kinds that have happened. A row of filters mostly
			 * reading zero is a row of filters that tells you nothing and
			 * takes a line to do it — and "Files (0)" on a document with no
			 * files is a question nobody asked.
			 */
			if ( ( $counts[ $key ] ?? 0 ) > 0 ) {
				$links[ $key ] = [ $label, (int) $counts[ $key ] ];
			}
		}

		if ( count( $links ) < 2 ) {
			return;
		}

		echo '<ul class="subsubsub pr-history-filters">';

		$last = array_key_last( $links );

		foreach ( $links as $key => [ $label, $count ] ) {
			printf(
				'<li><a href="%s"%s>%s <span class="count">(%d)</span></a>%s</li>',
				esc_url(
					$this->url(
						array_filter(
							[
								'action'   => 'edit',
								$this->kind->param => $id,
								'history'  => $key,
							]
						)
					) . '#pr-box-history'
				),
				$current === $key ? ' class="current" aria-current="page"' : '',
				esc_html( $label ),
				(int) $count,
				$key === $last ? '' : ' |'
			);
		}

		echo '</ul>';
	}

	private function history_entry( Event $entry ): void {
		$stamp = (int) mysql2date( 'U', (string) $entry->created_at, false );

		printf( '<li class="pr-history-entry pr-history-%s">', esc_attr( $entry->type ) );

		$labels = [
			Event::TYPE_CREATED => __( 'Created', 'polite-reminder' ),
			Event::TYPE_NOTE    => __( 'Note', 'polite-reminder' ),
			Event::TYPE_CHANGE  => __( 'Edit', 'polite-reminder' ),
			Event::TYPE_ISSUED  => __( 'Issued', 'polite-reminder' ),
			Event::TYPE_STATUS  => __( 'Status', 'polite-reminder' ),
			Event::TYPE_PAYMENT => __( 'Payment', 'polite-reminder' ),
			Event::TYPE_CREDIT  => __( 'Credit', 'polite-reminder' ),
			Event::TYPE_DELETED => __( 'Deleted', 'polite-reminder' ),
			Event::TYPE_CLIENT  => __( 'Client', 'polite-reminder' ),
			Event::TYPE_VIEW    => __( 'Viewed', 'polite-reminder' ),
			Event::TYPE_FILE    => __( 'File', 'polite-reminder' ),
		];

		/**
		 * Filters the word on each kind of History entry: where an add-on
		 * that writes entries of its own names them.
		 *
		 * @param array<string, string> $labels Label keyed by event type.
		 */
		$labels = (array) apply_filters( 'polite_reminder_history_labels', $labels );

		/*
		 * A submit button rather than a link, so removing an entry goes
		 * through the same save as everything else on the screen and nothing
		 * else typed is lost on the way.
		 */
		printf(
			'<button type="submit" class="pr-history-drop" name="pr_delete_event" value="%1$d"'
			. ' title="%2$s" onclick="return confirm(%3$s)">'
			. '<span aria-hidden="true">&times;</span>'
			. '<span class="screen-reader-text">%2$s</span></button>',
			(int) $entry->id,
			esc_attr__( 'Remove this entry', 'polite-reminder' ),
			esc_attr( (string) wp_json_encode( __( 'Remove this entry from the history? This cannot be undone.', 'polite-reminder' ) ) )
		);

		echo '<div class="pr-history-meta">';
		printf( '<span class="pr-history-type">%s</span> ', esc_html( $labels[ $entry->type ] ?? $entry->type ) );
		printf( '<strong>%s</strong> ', esc_html( $entry->author() ) );
		printf(
			'<time datetime="%s" title="%s">%s</time>',
			esc_attr( (string) mysql2date( 'c', (string) $entry->created_at, false ) ),
			esc_attr( Dates::written_at( (string) $entry->created_at ) ),
			esc_html(
				sprintf(
					/* translators: %s: a length of time, such as "3 hours". */
					__( '%s ago', 'polite-reminder' ),
					human_time_diff( $stamp, (int) current_time( 'timestamp' ) ) // phpcs:ignore WordPress.DateTime.CurrentTimeTimestamp
				)
			)
		);
		echo '</div>';

		if ( $entry->is_change() ) {
			echo '<ul class="pr-history-changes">';

			foreach ( (array) $entry->changes as $change ) {
				printf(
					'<li><span class="pr-history-field">%s</span> <span class="pr-history-from">%s</span>'
					. ' <span class="pr-history-arrow" aria-hidden="true">&rarr;</span>'
					. ' <span class="pr-history-to">%s</span></li>',
					esc_html( (string) ( $change['label'] ?? '' ) ),
					esc_html( (string) ( $change['from'] ?? '' ) ),
					esc_html( (string) ( $change['to'] ?? '' ) )
				);
			}

			echo '</ul>';

			echo '</li>';

			return;
		}

		if ( $entry->is_note() ) {
			printf( '<div class="pr-history-body">%s</div>', wp_kses_post( wpautop( (string) $entry->body ) ) );
			echo '</li>';

			return;
		}

		/*
		 * Everything else is a sentence, written when it happened. A created
		 * entry has none — there is nothing to say about a thing coming into
		 * being that its own label does not already say.
		 */
		printf(
			'<p class="pr-history-body">%s</p>',
			esc_html(
				null === $entry->body
					? sprintf(
						/* translators: %s: what the business calls an estimate, lower case. */
						__( 'Created this %s.', 'polite-reminder' ),
						$this->kind->lower()
					)
					: $entry->body
			)
		);

		/*
		 * And its details under it, where it has any. A view is the one entry
		 * that is both a sentence and a set of facts — what was opened, and
		 * what it was opened on — so it gets the sentence a note gets and the
		 * list an edit gets, without the arrow, because nothing changed into
		 * anything.
		 */
		if ( null !== $entry->changes && [] !== $entry->changes ) {
			echo '<ul class="pr-history-changes pr-history-facts">';

			foreach ( $entry->changes as $fact ) {
				if ( '' === trim( (string) ( $fact['to'] ?? '' ) ) ) {
					continue;
				}

				printf(
					'<li><span class="pr-history-field">%s</span> <span class="pr-history-to">%s</span></li>',
					esc_html( (string) ( $fact['label'] ?? '' ) ),
					esc_html( (string) $fact['to'] )
				);
			}

			echo '</ul>';
		}

		echo '</li>';
	}

	/**
	 * The document at the other end, where there is one.
	 *
	 * An invoice raised from an estimate and the estimate it came from are two
	 * halves of one job, and the question "what did we quote for this?" is
	 * asked far more often from the invoice than the other way round. So both
	 * ends carry the link, and both say which way it goes.
	 */
	/**
	 * The way across to the document at the other end.
	 *
	 * On the bar rather than only in the panel. The panel says what a document
	 * is tied to, which is a fact about it; this is somewhere to go, and
	 * somewhere to go belongs on the bar with the permalink and View — the
	 * left of it, which is the half that is about where things are rather than
	 * what you do to them.
	 *
	 * It was in the panel alone, eight fields down and past a fold on most
	 * screens, which is a poor place for the one link somebody following a
	 * job from quotation to payment uses every time.
	 *
	 * Named after the document it goes to. "Invoice" is what you are looking
	 * for; the number is how you know it is the right one when an estimate has
	 * been invoiced more than once.
	 */
	private function switch_buttons( Document $document ): void {
		$linked = $this->linked_to( $document );

		/*
		 * Nothing to cross to yet: an accepted estimate whose "On acceptance"
		 * was None, or whose invoice could not be raised. The button that
		 * makes it stands where the way across will be.
		 */
		if ( [] === $linked && $document->can_be_invoiced() ) {
			printf(
				'<a href="%1$s" class="button pr-nav-switch pr-nav-create">'
				. '<span class="dashicons dashicons-plus-alt2" aria-hidden="true"></span>'
				. '<span class="pr-nav-switch-kind">%2$s</span></a>',
				esc_url(
					wp_nonce_url(
						$this->url( [ 'action' => 'invoice', $this->kind->param => (int) $document->id ] ),
						\PoliteReminder\Admin\Screen\Documents::row_nonce( 'invoice', (int) $document->id )
					)
				),
				esc_html( Words::create_invoice() )
			);
		}

		foreach ( $linked as $other ) {
			$kind = Kind::of( $other->type );

			printf(
				'<a href="%1$s" class="button pr-nav-switch" title="%2$s">'
				. '<span class="dashicons dashicons-%3$s" aria-hidden="true"></span>'
				. '<span class="pr-nav-switch-kind">%4$s</span>'
				. '<span class="pr-nav-switch-number">%5$s</span></a>',
				esc_url( $kind->url( [ 'action' => 'edit', $kind->param => (int) $other->id ] ) ),
				esc_attr(
					sprintf(
						/* translators: %s: a document number, or "Invoice (draft)". */
						__( 'Go to %s', 'polite-reminder' ),
						$other->display_number()
					)
				),
				/*
				 * The arrow points the way the work does. An estimate becomes
				 * an invoice; an invoice came from an estimate.
				 */
				null === $document->parent_id ? 'arrow-right-alt' : 'arrow-left-alt',
				esc_html( $kind->singular() ),
				esc_html( $other->display_number() )
			);
		}
	}

	/**
	 * Whatever this document is tied to, in one place.
	 *
	 * An invoice knows its estimate outright; an estimate has to ask what
	 * points at it. Both the bar and the panel need the answer, and asking
	 * twice in two shapes is how the two of them come to disagree.
	 *
	 * @return Document[]
	 */
	private function linked_to( Document $document ): array {
		if ( null === $document->id ) {
			return [];
		}

		if ( null !== $document->parent_id ) {
			$parent = $this->documents->find( (int) $document->parent_id );

			return $parent instanceof Document ? [ $parent ] : [];
		}

		return $this->documents->children( (int) $document->id );
	}

	private function linked_row( Document $document ): void {
		if ( null === $document->id ) {
			return;
		}

		$linked = $this->linked_to( $document );

		if ( [] === $linked ) {
			return;
		}

		$this->linked_facts(
			null !== $document->parent_id
				? __( 'Raised from', 'polite-reminder' )
				: __( 'Invoiced as', 'polite-reminder' ),
			$linked
		);
	}

	/**
	 * @param Document[] $documents
	 */
	private function linked_facts( string $label, array $documents ): void {
		$links = [];

		foreach ( $documents as $document ) {
			$kind = Kind::of( $document->type );

			$links[] = sprintf(
				'<a href="%s">%s</a> <span class="pr-linked-what">%s</span>',
				esc_url( $kind->url( [ 'action' => 'edit', $kind->param => (int) $document->id ] ) ),
				esc_html( $document->display_number() ),
				esc_html( DocumentStatus::label( $document->display_status(), $document->type ) )
			);
		}

		echo '<div class="pr-details">';
		Ui::field( $label, '<span class="pr-linked-docs">' . implode( '<br />', $links ) . '</span>', '', 'pr-detail-double' );
		echo '</div>';
	}

	private function scripts( Document $estimate ): void {
		// Needed before wp.media exists, which is what the image button uses.
		wp_enqueue_media();

		wp_enqueue_script(
			'polite-reminder-lines',
			plugins_url( 'assets/js/document-lines.js', \PoliteReminder\PLUGIN_FILE ),
			[ 'jquery-ui-sortable' ],
			(string) filemtime( plugin_dir_path( \PoliteReminder\PLUGIN_FILE ) . 'assets/js/document-lines.js' ),
			true
		);

		/*
		 * The same answers format() uses, rather than a second set worked out
		 * here. This used to read the currency and the locale directly, which
		 * meant a site that set a symbol or a separator on Localisation saw
		 * one format while typing and another on the document it saved.
		 */
		$how = Money::formatting( $estimate->currency );

		wp_add_inline_script(
			'polite-reminder-lines',
			'window.PoliteReminderLines = ' . wp_json_encode(
				[
					// `scale` is how many places an amount is held to and
					// `exponent` how many are shown; they part company on a
					// site that asked for whole units.
					'scale'             => $how['scale'],
					'exponent'          => $how['exponent'],
					'symbol'            => $how['symbol'],
					'symbolAfter'       => $how['symbol_after'],
					'thousands'         => $how['thousands'],
					'decimal'           => $how['decimal'],
					'linkPrompt'        => __( 'Web address to link to', 'polite-reminder' ),
					'linkInvalid'       => __( 'That does not look like a web address.', 'polite-reminder' ),
					'mediaTitle'        => __( 'Choose an image', 'polite-reminder' ),
					'mediaButton'       => __( 'Use this image', 'polite-reminder' ),
					'mediaMissing'      => __( 'The media library is not available on this screen.', 'polite-reminder' ),
					// The totals are redrawn as you type, so the words in them
					// have to come from here rather than be written into the
					// script in English.
					'subtotalLabel'     => __( 'Subtotal', 'polite-reminder' ),
					'totalLabel'        => __( 'Total', 'polite-reminder' ),
					/*
					 * The money received, which the script redraws the sums
					 * around but does not work out. It is not a function of
					 * the lines being typed, so it is handed over rather than
					 * recalculated — and without it the redraw dropped the
					 * balance the server had just rendered.
					 */
					'paid'              => (string) $estimate->paid_total,
					'paidLabel'         => __( 'Paid', 'polite-reminder' ),
					'refundedLabel'     => __( 'Refunded', 'polite-reminder' ),
					'balanceLabel'      => __( 'Balance due', 'polite-reminder' ),
					'flatten'           => __( 'The lines are at different tax rates. Apply this rate to all of them?', 'polite-reminder' ),
					'removeLine'        => __( 'Remove this line?', 'polite-reminder' ),
				]
			) . ';',
			'before'
		);

		wp_enqueue_script(
			'polite-reminder-files',
			plugins_url( 'assets/js/attachments.js', \PoliteReminder\PLUGIN_FILE ),
			[],
			(string) filemtime( plugin_dir_path( \PoliteReminder\PLUGIN_FILE ) . 'assets/js/attachments.js' ),
			true
		);

		wp_add_inline_script(
			'polite-reminder-files',
			'window.PoliteReminderFiles = ' . wp_json_encode(
				[
					'title'   => __( 'Attach files to this document', 'polite-reminder' ),
					'button'  => __( 'Attach', 'polite-reminder' ),
					'missing' => __( 'The media library is not available on this screen.', 'polite-reminder' ),
				]
			) . ';',
			'before'
		);

		wp_enqueue_script(
			'polite-reminder-issue-dialog',
			plugins_url( 'assets/js/issue-dialog.js', \PoliteReminder\PLUGIN_FILE ),
			[],
			(string) filemtime( plugin_dir_path( \PoliteReminder\PLUGIN_FILE ) . 'assets/js/issue-dialog.js' ),
			true
		);

		wp_add_inline_script( 'polite-reminder-issue-dialog', 'window.PoliteReminderIssueDialog = ' . wp_json_encode( \PoliteReminder\Admin\IssueDialog::config() ) . ';', 'before' );

		wp_enqueue_script(
			'polite-reminder-status',
			plugins_url( 'assets/js/status.js', \PoliteReminder\PLUGIN_FILE ),
			[ 'polite-reminder-issue-dialog' ],
			(string) filemtime( plugin_dir_path( \PoliteReminder\PLUGIN_FILE ) . 'assets/js/status.js' ),
			true
		);

		wp_enqueue_script(
			'polite-reminder-field-sync',
			plugins_url( 'assets/js/field-sync.js', \PoliteReminder\PLUGIN_FILE ),
			[],
			(string) filemtime( plugin_dir_path( \PoliteReminder\PLUGIN_FILE ) . 'assets/js/field-sync.js' ),
			true
		);

		/*
		 * After field-sync, and dependent on it. Both listen for input on the
		 * document; this one reads the value field-sync has just levelled, so
		 * it has to have registered its listener second. A dependency is how
		 * that is guaranteed rather than hoped for.
		 */
		wp_enqueue_script(
			'polite-reminder-wording',
			plugins_url( 'assets/js/wording.js', \PoliteReminder\PLUGIN_FILE ),
			[ 'polite-reminder-field-sync' ],
			(string) filemtime( plugin_dir_path( \PoliteReminder\PLUGIN_FILE ) . 'assets/js/wording.js' ),
			true
		);

		wp_enqueue_script(
			'polite-reminder-copy-link',
			plugins_url( 'assets/js/copy-link.js', \PoliteReminder\PLUGIN_FILE ),
			[],
			(string) filemtime( plugin_dir_path( \PoliteReminder\PLUGIN_FILE ) . 'assets/js/copy-link.js' ),
			true
		);

		/**
		 * Fires where the editor's scripts are enqueued: where an add-on
		 * adds its own. Lines' scripts can reach the totals
		 * through PoliteReminderLines.filterSums().
		 *
		 * @param Document $document The document being edited.
		 */
		do_action( 'polite_reminder_document_form_assets', $estimate );

		/*
		 * The trail's own script, and what it needs to ask for another view of
		 * it. Only on a document that exists: there is no trail to swap on one
		 * being written for the first time.
		 */
		if ( null !== $estimate->id ) {
			wp_enqueue_script(
				'polite-reminder-trail',
				plugins_url( 'assets/js/history.js', \PoliteReminder\PLUGIN_FILE ),
				[],
				(string) filemtime( plugin_dir_path( \PoliteReminder\PLUGIN_FILE ) . 'assets/js/history.js' ),
				true
			);

			wp_add_inline_script(
				'polite-reminder-trail',
				'window.PoliteReminderTrail = ' . wp_json_encode(
					[
						'ajaxUrl'  => admin_url( 'admin-ajax.php' ),
						'action'   => HistoryTrail::ACTION,
						'nonce'    => wp_create_nonce( HistoryTrail::NONCE ),
						'document' => (string) (int) $estimate->id,
					]
				) . ';',
				'before'
			);
		}

		wp_enqueue_script(
			'polite-reminder-client-picker',
			plugins_url( 'assets/js/client-picker.js', \PoliteReminder\PLUGIN_FILE ),
			[],
			(string) filemtime( plugin_dir_path( \PoliteReminder\PLUGIN_FILE ) . 'assets/js/client-picker.js' ),
			true
		);

		wp_add_inline_script(
			'polite-reminder-client-picker',
			'window.PoliteReminderClients = ' . wp_json_encode(
				[
					'ajaxUrl' => admin_url( 'admin-ajax.php' ),
					'action'  => ClientSearch::ACTION,
					'nonce'   => wp_create_nonce( ClientSearch::NONCE ),
					'none'    => __( 'No matching clients', 'polite-reminder' ),
					/* translators: 1: how many are listed, 2: how many there are altogether. */
					'more'    => __( 'Showing %1$s of %2$s. Type to narrow the list.', 'polite-reminder' ),
					// Adding one. A second action and a second nonce, because
					// writing is not reading and should not be reachable with
					// the token that only ever let you look.
					'add'     => ClientCreate::ACTION,
					'addNonce' => wp_create_nonce( ClientCreate::NONCE ),
					'addFailed' => __( 'The client could not be added.', 'polite-reminder' ),
					'needName'  => __( 'A client needs a name.', 'polite-reminder' ),
					'anyway'    => __( 'Add as a separate client', 'polite-reminder' ),
					'useThis'   => __( 'Use this client', 'polite-reminder' ),
				]
			) . ';',
			'before'
		);

		/*
		 * View opens the client's copy, which is served from what is saved —
		 * so following it with edits still in the form shows you the document
		 * as it was, not as it is on the screen you just left. It asks first,
		 * and only when there is something to lose.
		 *
		 * Bound to the form's own input rather than to beforeunload: the
		 * browser's "leave site?" dialogue cannot say what it is about, and it
		 * would fire on Save as well.
		 */
		wp_add_inline_script(
			'polite-reminder-lines',
			sprintf(
				<<<'JS'
				(function () {
					var form = document.getElementById( 'pr-estimate-form' );
					// Every way off the page that leaves the form behind: View, Duplicate, PDF, the switch buttons, the client, Add New.
					var ways = document.querySelectorAll( '.pr-nav a, .pr-client-link-view, .wp-heading-inline + .page-title-action' );
					var dirty = false;

					if ( ! form || ! ways.length ) {
						return;
					}

					[ 'input', 'change' ].forEach( function ( event ) {
						form.addEventListener( event, function () { dirty = true; } );
					} );

					form.addEventListener( 'submit', function () { dirty = false; } );

					ways.forEach( function ( way ) {
						way.addEventListener( 'click', function ( event ) {
							if ( dirty && ! window.confirm( %s ) ) {
								event.preventDefault();
							}
						} );
					} );
				}());
				JS,
				wp_json_encode(
					__( 'There are unsaved changes. The page you are about to open will not include them. Continue?', 'polite-reminder' )
				)
			)
		);

	}

	private function url( array $args = [] ): string {
		return add_query_arg(
			array_merge( [ 'page' => $this->kind->page ], $args ),
			admin_url( 'admin.php' )
		);
	}

	/**
	 * Trailing zeros are how a number is stored, not how anyone types it.
	 */
	private static function tidy( string $number ): string {
		return Decimal::tidy( $number );
	}
}
