<?php
/**
 * The client-facing side of a document.
 *
 * @package PoliteReminder
 */

declare( strict_types=1 );

namespace PoliteReminder\Front;

use PoliteReminder\Admin\Kind;
use PoliteReminder\Admin\Menu;
use PoliteReminder\Domain\AcceptAction;
use PoliteReminder\Domain\Document;
use PoliteReminder\Domain\DocumentStatus;
use PoliteReminder\Domain\DocumentType;
use PoliteReminder\Front\View\DocumentPage;
use PoliteReminder\Pdf\DocumentFile;
use PoliteReminder\Pdf\RenderFailed;
use PoliteReminder\Repository\ClientRepository;
use PoliteReminder\Repository\DocumentRepository;
use PoliteReminder\Domain\Event;
use PoliteReminder\Repository\EventStore;
use PoliteReminder\Support\Attempts;
use PoliteReminder\Support\Countries;
use PoliteReminder\Support\DocumentPassword;
use PoliteReminder\Support\PageCache;
use PoliteReminder\Support\PublicLink;
use PoliteReminder\Support\Settings;
use PoliteReminder\Support\Shown;
use PoliteReminder\Support\Visitor;

defined( 'ABSPATH' ) || exit;

/**
 * Serves a document at its public link, and takes the client's answer.
 *
 * The page is rendered standalone rather than through the theme. A quotation
 * is a document, not a post: it has to read the same whether the site runs a
 * magazine theme with a sticky header or a page builder that sets its own
 * typography, and a client should be able to print it without printing a
 * navigation menu. Going through the theme means the document looks different
 * on every site the plugin is installed on, which is the one thing a document
 * cannot afford.
 */
final class Router {

	public const NONCE = 'polite_reminder_decision';

	/** The password form's own nonce. The page refuses every cache, so it is never stale from one. */
	public const PASSWORD_NONCE = 'polite_reminder_document_password';

	/**
	 * The document being served, for the admin bar to point at.
	 */
	private ?Document $serving = null;

	/** An answer was posted to a version of the estimate that has since changed. */
	private bool $changed = false;

	public function register(): void {
		add_action( 'init', [ $this, 'add_rules' ] );
		add_filter( 'query_vars', [ $this, 'add_query_var' ] );
		add_action( 'template_redirect', [ $this, 'serve' ] );
		add_action( 'admin_bar_menu', [ $this, 'add_edit_link' ], 80 );
		add_action( 'admin_bar_menu', [ $this, 'order_bar' ], 1000 );
	}

	/**
	 * On a document's page, the plugin's menu, Customize and Edit side by
	 * side, in that order (the owner, 24 Nov 2026), where the first of them
	 * stood. They are added by three different hooks — Customize by
	 * WordPress at 40, the other two at 80 — so they arrive scattered among
	 * the comments and New.
	 *
	 * The bar is drawn in the order items were added, so every top-level
	 * item from the first of the three on is taken off and put back: the
	 * three first, then the rest as they were. Only the top level moves; a
	 * menu's own items find their parent by id wherever they are.
	 *
	 * @param \WP_Admin_Bar $bar The admin bar.
	 */
	public function order_bar( $bar ): void {
		if ( null === $this->serving ) {
			return;
		}

		$wanted = [ Menu::SLUG, 'customize', 'polite-reminder-edit' ];
		$top    = array_filter( (array) $bar->get_nodes(), static fn( object $node ): bool => empty( $node->parent ) );
		$ids    = array_keys( $top );
		$found  = array_values( array_intersect( $ids, $wanted ) );

		if ( count( $found ) < 2 ) {
			return;
		}

		$moved = array_slice( $ids, (int) array_search( $found[0], $ids, true ) );

		foreach ( $moved as $id ) {
			$bar->remove_node( $id );
		}

		foreach ( array_merge( array_values( array_intersect( $wanted, $ids ) ), array_diff( $moved, $wanted ) ) as $id ) {
			$bar->add_node( (array) $top[ $id ] );
		}
	}

	/**
	 * A way back to the editor from the page the client sees.
	 *
	 * The whole reason the admin bar is kept on this page: somebody who works
	 * here opens the link to check what was sent, spots something, and should
	 * not have to go and find the record by hand.
	 *
	 * @param \WP_Admin_Bar $bar The admin bar.
	 */
	public function add_edit_link( $bar ): void {
		if ( null === $this->serving || null === $this->serving->id ) {
			return;
		}

		if ( ! current_user_can( Menu::CAPABILITY ) ) {
			return;
		}

		/*
		 * The kind this document actually is, rather than estimates for
		 * everything. Both the wording and the link were hard-coded, so
		 * standing on an invoice the bar offered "Edit estimate" and the link
		 * opened the estimate screen — which then looked up an invoice's id
		 * among estimates and found nothing.
		 */
		$kind = Kind::of( $this->serving->type );

		$bar->add_node(
			[
				'id'    => 'polite-reminder-edit',
				'title' => esc_html(
					sprintf(
						/* translators: %s: what this kind of document is called, lower case. */
						__( 'Edit %s', 'polite-reminder' ),
						$kind->lower()
					)
				),
				'href'  => admin_url(
					sprintf(
						'admin.php?page=%s&action=edit&%s=%d',
						$kind->page,
						$kind->param,
						(int) $this->serving->id
					)
				),
			]
		);
	}

	public function add_rules(): void {
		PublicLink::register_rules();
		PublicLink::flush_if_stale();
	}

	/**
	 * @param array<int, string> $vars
	 * @return array<int, string>
	 */
	public function add_query_var( array $vars ): array {
		$vars[] = PublicLink::QUERY_VAR;
		$vars[] = PublicLink::QUERY_PDF;
		$vars[] = PublicLink::QUERY_MOVED;

		return $vars;
	}

	public function serve(): void {
		$token = self::asked( PublicLink::QUERY_VAR );

		if ( '' === $token ) {
			return;
		}

		$documents = new DocumentRepository();

		/*
		 * Thirty wrong addresses a quarter of an hour, then every ending
		 * typed by hand ("smith-refit") is a 404 to that visitor, right ones
		 * included, so the answer says nothing. Those can be found by
		 * working through names; a random one cannot, and is still served —
		 * behind a proxy or a CDN that WordPress has not been told about,
		 * every visitor has the same address, and locking everything would
		 * lock every client out at once.
		 */
		$misses = 'document-link|' . (string) Visitor::ip();

		if ( ! PublicLink::is_random( $token ) && Attempts::count( $misses ) >= 30 ) {
			$this->not_found();

			return;
		}

		/*
		 * Somebody who works here can open a draft or an archived document at
		 * its public address; nobody else can. It is the only way to look at
		 * what the client will see before they can see it, and the banner on
		 * the page says plainly that they cannot yet.
		 */
		$document = $documents->find_by_token( $token, current_user_can( Menu::CAPABILITY ) );

		/*
		 * A wrong token is a 404, not a message. "No such document" and "that
		 * document exists but this is not its link" have to be indistinguishable
		 * from outside, or the difference is an oracle for guessing.
		 */
		if ( null === $document ) {
			Attempts::add( $misses, 15 * MINUTE_IN_SECONDS );
			$this->not_found();

			return;
		}

		/*
		 * Arrived at an address the type used to go by — "invoice" before the
		 * business called them bills — so sent on to where it is now. Only
		 * once the token is known good, so a guess at an old address learns
		 * nothing a guess at the new one would not.
		 */
		if ( '' !== self::asked( PublicLink::QUERY_MOVED ) && ! self::posted() ) {
			$here = '' !== self::asked( PublicLink::QUERY_PDF )
				? PublicLink::pdf_url( $document->type, $token )
				: PublicLink::url( $document->type, $token );

			if ( '' !== $here ) {
				wp_safe_redirect( $here, 301 );
				exit;
			}
		}

		/*
		 * Before anything is served or posted, and before the PDF branch — a
		 * document with a password on it is closed by every door or by none.
		 * The posts used to come first, so an answer, or anything an add-on
		 * takes by post, could be sent to a protected document by anybody
		 * with its link.
		 */
		if ( ! DocumentPassword::unlocked( $document ) ) {
			$this->ask_for_password( $document, $token );
		}

		$stale = false;

		if ( self::posted() ) {
			$nonce = isset( $_POST['pr_nonce'] ) ? sanitize_text_field( wp_unslash( $_POST['pr_nonce'] ) ) : '';

			if ( false !== wp_verify_nonce( $nonce, self::NONCE ) ) {
				/**
				 * Fires when the client's page is posted to, after the password
				 * and before an answer is read: where an add-on takes a post
				 * of its own. A handler that acts redirects and exits.
				 *
				 * @param Document $document The document.
				 * @param string   $token    Its public token.
				 */
				do_action( 'polite_reminder_public_post', $document, $token );

				$document = $this->decide( $documents, $document, $token );
			} else {
				/*
				 * A post whose nonce does not check is handled by nobody, this
				 * plugin's answer and an add-on's handlers alike. Usually a page
				 * left open too long: it comes back with what was typed and says
				 * why (`stale` in the context), carrying a fresh nonce.
				 */
				$stale = '' !== $nonce;
			}
		}

		if ( '' !== self::asked( PublicLink::QUERY_PDF ) ) {
			$this->send_pdf( $document );
		}

		$this->serving = $document;

		$this->record_first_view( $document );

		$client = ( new ClientRepository() )->find( $document->client_id );

		/*
		 * Never in an index. The link is unguessable, which is worth nothing if
		 * a crawler that was sent one publishes it — and the header covers the
		 * crawlers that ignore the meta tag.
		 */
		header( 'X-Robots-Tag: noindex, nofollow', true );
		PageCache::refuse();
		status_header( 200 );

		$shown = Shown::document( $document );

		( new DocumentPage() )->render(
			$shown,
			$client,
			Shown::lines( $shown, $documents->lines( (int) $document->id ) ),
			[
				'token' => $token,
				'nonce' => wp_create_nonce( self::NONCE ),
				'stale'   => $stale,
				'changed' => $this->changed,
			]
		);

		exit;
	}

	/**
	 * That the client has opened it, the first time they do.
	 *
	 * Three things are not a client opening it, and all three would otherwise
	 * be recorded as one:
	 *
	 * Somebody who works here pressing View. That happens before the link is
	 * even sent, and it would answer the one question this record exists for —
	 * "have they seen it?" — with yes, wrongly, on every document.
	 *
	 * A mail client, chat app or security scanner fetching the link. They open
	 * everything that passes through them, seconds after sending and from an
	 * address nowhere near the person it was sent to.
	 *
	 * And a document nobody could have been sent yet: a draft, which only
	 * staff can open at all.
	 *
	 * Only the first opening is recorded. A view per page load would be a
	 * trail of refreshes with the document's history somewhere inside it, and
	 * the thing worth knowing is answered once.
	 */
	private function record_first_view( Document $document ): void {
		if ( current_user_can( Menu::CAPABILITY ) || $document->is_draft() ) {
			return;
		}

		$agent = Visitor::agent();

		if ( Visitor::is_machine( $agent ) ) {
			return;
		}

		$address = Visitor::ip();
		$seen    = Visitor::describe( $agent );
		$country = Visitor::country();
		// What this document is: an invoice's first view was being written up as an estimate's.
		$noun    = DocumentType::label( $document->type );

		( new EventStore() )->record_first(
			Event::DOCUMENT,
			(int) $document->id,
			Event::TYPE_VIEW,
			null === $address
				? sprintf(
					/* translators: %s: the kind of document, as the business calls it. */
					__( '%s viewed for the first time.', 'polite-reminder' ),
					$noun
				)
				: sprintf(
					/* translators: 1: the kind of document, as the business calls it. 2: an IP address. */
					__( '%1$s viewed for the first time by %2$s.', 'polite-reminder' ),
					$noun,
					$address
				),
			array_values(
				array_filter(
					[
						/*
						 * Only when something already knew. A country nothing
						 * could place is left out rather than written as
						 * "Unknown" — a fact that is missing reads better than
						 * a fact that says it does not know.
						 */
						null === $country ? null : [
							'label' => __( 'Country', 'polite-reminder' ),
							'from'  => '',
							'to'    => trim( Visitor::flag( $country ) . ' ' . (string) Countries::name( $country ) ),
						],
						[
							'label' => __( 'Device', 'polite-reminder' ),
							'from'  => '',
							/* translators: 1: a platform, such as iPhone. 2: a browser. 3: phone, tablet or computer. */
							'to'    => sprintf( __( '%1$s — %2$s (%3$s)', 'polite-reminder' ), $seen['platform'], $seen['browser'], $seen['kind'] ),
						],
						[
							'label' => __( 'Agent', 'polite-reminder' ),
							'from'  => '',
							'to'    => $agent,
						],
					]
				)
			),
			EventStore::NOBODY
		);
	}

	/**
	 * The guess, or '' once too many wrong ones have been made; a wrong one
	 * is counted.
	 */
	private static function counted( Document $document, string $given ): string {
		/*
		 * Ten tries a quarter of an hour, per document and address. The
		 * link is the lock; the password behind it is often short, and
		 * with no limit it could be run through in minutes.
		 *
		 * And fifty an hour for the document, from wherever they come.
		 * Ten per address alone is no limit to somebody with many
		 * addresses; this one is, at the cost of the client waiting an
		 * hour if their link is being guessed at.
		 */
		$here = 'document-password|' . (int) $document->id . '|' . (string) Visitor::ip();
		$all  = 'document-password|' . (int) $document->id;

		if ( Attempts::count( $here ) >= 10 || Attempts::count( $all ) >= 50 ) {
			return '';
		}

		if ( ! DocumentPassword::matches( $document, $given ) ) {
			Attempts::add( $here, 15 * MINUTE_IN_SECONDS );
			Attempts::add( $all, HOUR_IN_SECONDS );
		}

		return $given;
	}

	/**
	 * Stop, and ask for the password.
	 *
	 * Takes the answer on the way in: this is the same request the visitor
	 * made, so getting it right lands them on the thing they asked for rather
	 * than on the document's front page.
	 */
	private function ask_for_password( Document $document, string $token ): void {
		$wrong = '';

		$nonce = isset( $_POST['pr_password_nonce'] ) ? sanitize_text_field( wp_unslash( $_POST['pr_password_nonce'] ) ) : '';

		// A post without the form's nonce is not an answer: the form is drawn again with a fresh one.
		if ( false !== wp_verify_nonce( $nonce, self::PASSWORD_NONCE ) ) {
			if ( isset( $_POST['pr_password'] ) ) {
				$typed = sanitize_text_field( wp_unslash( $_POST['pr_password'] ) );

				$given = self::counted( $document, $typed );

				if ( '' !== $given && DocumentPassword::matches( $document, $given ) ) {
					DocumentPassword::remember( $document );

					/*
					 * Redirected rather than served here, so the password is not
					 * sitting in a form somebody can re-submit with the back
					 * button, and so a refresh does not re-post it.
					 */
					wp_safe_redirect( $this->here( $document, $token ) );
					exit;
				}

				// Said as it is: the right password, refused for the lockout, was answered "does not open this document".
				$wrong = '' !== $typed && '' === $given ? 'locked' : 'wrong';
			}
		}

		header( 'X-Robots-Tag: noindex, nofollow', true );
		PageCache::refuse();
		status_header( 401 );

		( new DocumentPage() )->locked( $document, $wrong );

		exit;
	}

	/**
	 * The address this request was for, so answering the password returns to it.
	 */
	private function here( Document $document, string $token ): string {
		return '' !== self::asked( PublicLink::QUERY_PDF )
			? PublicLink::pdf_url( $document->type, $token )
			: PublicLink::url( $document->type, $token );
	}

	/**
	 * Send the document as a file, and stop.
	 *
	 * Rendered on the request rather than kept, because a stored copy is a copy
	 * that can be out of date: an estimate is edited until it is accepted, and
	 * a client who downloads it twice a week apart should get what the document
	 * says now, not what it said the first time somebody pressed the button.
	 * It takes a fraction of a second and nobody does it in a loop.
	 */
	/**
	 * Whether this is a PDF too many from one address: thirty in ten
	 * minutes. Each is drawn afresh, which takes the server a second or
	 * more, so a link asked for in a loop was a way to keep it busy.
	 * Nobody who works here is counted.
	 */
	public static function pdfs_too_often(): bool {
		return ! current_user_can( Menu::CAPABILITY ) && Attempts::over( 'pdf|' . (string) Visitor::ip(), 30, 10 * MINUTE_IN_SECONDS );
	}

	private function send_pdf( Document $document ): void {
		if ( self::pdfs_too_often() ) {
			wp_die(
				esc_html__( 'Too many attempts. Try again in a few minutes.', 'polite-reminder' ),
				'',
				[ 'response' => 429 ]
			);
		}

		$file = new DocumentFile();

		try {
			$pdf = $file->bytes( $document );
		} catch ( RenderFailed $e ) {
			/*
			 * The client asked for a file and there is not going to be one.
			 * Said plainly, with the link to the page that does work, rather
			 * than as a 500 — nothing they can do about it either way, and a
			 * blank error page from a supplier does not read well.
			 */
			wp_die(
				esc_html__( 'Sorry — this document could not be turned into a PDF just now. It is still readable on the page you came from.', 'polite-reminder' ),
				esc_html__( 'PDF unavailable', 'polite-reminder' ),
				[ 'response' => 503 ]
			);
		}

		PageCache::refuse();
		header( 'X-Robots-Tag: noindex, nofollow', true );
		header( 'Content-Type: application/pdf' );
		header( 'Content-Length: ' . strlen( $pdf ) );

		/*
		 * attachment, not inline. The button says PDF, and what somebody wants
		 * from it is a file they can attach to something else — a browser tab
		 * showing a PDF is the page they already had.
		 */
		header(
			sprintf(
				'Content-Disposition: attachment; filename="%s"',
				str_replace( '"', '', $file->filename( $document ) )
			)
		);

		// The renderer's own output is the only thing that should be in this
		// response, whatever a theme or another plugin has already printed.
		while ( ob_get_level() > 0 ) {
			ob_end_clean();
		}

		/*
		 * The bytes of a PDF, sent as application/pdf. Binary output is not
		 * HTML and has no escaping that would leave it a working file.
		 */
		echo $pdf; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- binary PDF data, not HTML.

		exit;
	}

	/**
	 * Accept or decline, then redirect.
	 *
	 * Redirecting after the write is what stops a refresh re-submitting, and
	 * stops the browser's back button offering to send the decision again —
	 * on a page whose whole purpose is a decision somebody makes once.
	 */
	private function decide( DocumentRepository $documents, Document $document, string $token ): Document {
		$decision = isset( $_POST['pr_decision'] )
			? sanitize_key( wp_unslash( $_POST['pr_decision'] ) )
			: '';

		$nonce = isset( $_POST['pr_nonce'] )
			? sanitize_text_field( wp_unslash( $_POST['pr_nonce'] ) )
			: '';

		if ( ! wp_verify_nonce( $nonce, self::NONCE ) ) {
			return $document;
		}

		if ( ! in_array( $decision, [ 'accept', 'decline' ], true ) ) {
			return $document;
		}

		// The client's answer is the client's: not given from a preview of their area (see DocumentPage's filter).
		if ( ! (bool) apply_filters( 'polite_reminder_client_may_answer', true, $document ) ) {
			return $document;
		}

		/*
		 * Only an open document can be answered. An estimate already accepted,
		 * already declined, or past its date is not a question any more, and a
		 * stale tab left open on somebody's second monitor should not be able
		 * to overturn a decision that was already made.
		 */
		if ( ! $this->is_open( $document ) ) {
			return $document;
		}

		// Only an estimate is a question. A posted answer to an invoice marked it accepted and took it out of the reminders.
		if ( DocumentType::ESTIMATE !== $document->type ) {
			return $document;
		}

		// An answer to the estimate as it was when the page was drawn, not as it is now: the page comes back saying so (review A10).
		$version = isset( $_POST['pr_version'] ) ? sanitize_key( wp_unslash( $_POST['pr_version'] ) ) : '';

		if ( '' !== $version && ! hash_equals( \PoliteReminder\Support\Offer::version( $document ), $version ) ) {
			$this->changed = true;

			return $document;
		}

		$name = isset( $_POST['pr_name'] )
			? sanitize_text_field( wp_unslash( $_POST['pr_name'] ) )
			: '';

		$reason = isset( $_POST['pr_reason'] )
			? sanitize_textarea_field( wp_unslash( $_POST['pr_reason'] ) )
			: '';

		/**
		 * Filters the document just before the client's answer is recorded,
		 * for an add-on that changes it first.
		 *
		 * @param Document $document The document, still open.
		 * @param string   $decision 'accept' or 'decline'.
		 */
		$fixed    = apply_filters( 'polite_reminder_document_before_answer', $document, $decision );
		$document = $fixed instanceof Document ? $fixed : $document;

		$answered = $documents->record_decision(
			$document,
			'accept' === $decision ? DocumentStatus::ACCEPTED : DocumentStatus::DECLINED,
			mb_substr( $name, 0, 191 ),
			mb_substr( $reason, 0, 2000 )
		);

		wp_safe_redirect( $this->after_answering( $documents, $answered, $decision, $token ) );
		exit;
	}

	/**
	 * Where somebody goes once they have answered.
	 *
	 * Back to the document they were reading, unless the estimate said to send
	 * them to the invoice — in which case they land on the bill for what they
	 * have just agreed to, which is the point of choosing that.
	 *
	 * The invoice has to be one they can actually open. It is issued before
	 * this runs, but a raise that failed, a setting that says raise nothing,
	 * or an invoice still sitting as a draft all end here — and every one of
	 * them means sending somebody to a page that will turn them away. The
	 * estimate is the honest place to land in that case: it says accepted, and
	 * the invoice will follow.
	 */
	private function after_answering(
		DocumentRepository $documents,
		Document $document,
		string $decision,
		string $token
	): string {
		$here = PublicLink::url( $document->type, $token );

		if ( 'accept' !== $decision ) {
			return $here;
		}

		if ( ! $document->accept_redirect ) {
			return $here;
		}

		// Whichever kind of bill was raised: the redirect is its own answer, whatever the bill is headed.
		$invoice = null;

		foreach ( DocumentType::bills() as $bill ) {
			$invoice = $documents->children( (int) $document->id, $bill )[0] ?? null;

			if ( $invoice instanceof Document ) {
				break;
			}
		}

		if ( ! $invoice instanceof Document || ! $invoice->is_issued() ) {
			return $here;
		}

		$their_copy = null !== $invoice->public_token && PublicLink::is_token( $invoice->public_token )
			? PublicLink::url( $invoice->type, $invoice->public_token )
			: '';

		/*
		 * A plain address, with nothing appended. What just happened is said on
		 * the way here, on the panel that covers the estimate while the invoice
		 * is fetched — so the invoice itself is only ever the invoice, and its
		 * URL is one somebody can keep.
		 */
		return '' === $their_copy ? $here : $their_copy;
	}

	/**
	 * Whether the document is still a question.
	 */
	private function is_open( Document $document ): bool {
		if ( DocumentStatus::PENDING !== $document->status ) {
			return false;
		}

		return ! $document->is_expired() && ! $document->is_scheduled();
	}

	private function not_found(): void {
		global $wp_query;

		if ( $wp_query instanceof \WP_Query ) {
			$wp_query->set_404();
		}

		status_header( 404 );
		PageCache::refuse();
	}

	/**
	 * One of the link's own variables from the address, as a line of text.
	 * WordPress hands over a list when the address repeats one (?pr_document[]=),
	 * and a list is not a link: it reads as nothing.
	 */
	private static function asked( string $name ): string {
		$value = get_query_var( $name, '' );

		return is_scalar( $value ) ? sanitize_text_field( (string) $value ) : '';
	}

	private static function posted(): bool {
		return isset( $_SERVER['REQUEST_METHOD'] ) && 'POST' === sanitize_text_field( wp_unslash( (string) $_SERVER['REQUEST_METHOD'] ) );
	}
}
