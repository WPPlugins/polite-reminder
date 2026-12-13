<?php
/**
 * The document as the client sees it.
 *
 * @package PoliteReminder
 */

declare( strict_types=1 );

namespace PoliteReminder\Front\View;

use PoliteReminder\Domain\Client;
use PoliteReminder\Domain\Document;
use PoliteReminder\Domain\DocumentLine;
use PoliteReminder\Domain\LineInput;
use PoliteReminder\Domain\AcceptAction;
use PoliteReminder\Domain\DocumentStatus;
use PoliteReminder\Domain\DocumentType;
use PoliteReminder\Domain\Money;
use PoliteReminder\Domain\Template;
use PoliteReminder\Pdf\DocumentFile;
use PoliteReminder\Repository\DocumentRepository;
use PoliteReminder\Repository\PaymentRepository;
use PoliteReminder\Support\Attachments;
use PoliteReminder\Support\Dates;
use PoliteReminder\Support\Html;
use PoliteReminder\Support\Colour;
use PoliteReminder\Support\Decimal;
use PoliteReminder\Support\PostalAddress;
use PoliteReminder\Support\PublicLink;
use PoliteReminder\Support\RichText;
use PoliteReminder\Support\Settings;
use PoliteReminder\Support\Region;
use PoliteReminder\Support\Words;

defined( 'ABSPATH' ) || exit;

/**
 * One document, standalone, printable.
 *
 * Everything here is escaped on the way out and nothing is trusted on the way
 * in. The two rich text fields go through the same allowlist the editor saved
 * them with rather than being printed raw — belt and braces, because this is
 * the one page in the plugin a stranger can open.
 */
final class DocumentPage {

	/**
	 * How large a logo is ever drawn, in pixels.
	 *
	 * Public because the settings screen sizes its preview box from them. A
	 * preview drawn to one limit and a document drawn to another is a preview
	 * of nothing — you would pick a logo that looked right in the box and find
	 * it smaller on the invoice.
	 */
	public const LOGO_WIDEST  = 340;
	public const LOGO_TALLEST = 110;


	/**
	 * @param array<int, DocumentLine> $lines
	 * @param array{token: string, nonce: string} $context
	 */
	/** The document being drawn, for whatever a hook on a line needs to know of it. */
	private ?Document $document = null;

	/**
	 * Whether each line has a cell at its head on the client's copy.
	 *
	 * Held on the page rather than passed down: the column exists or it does
	 * not, and every part that draws the table — the heading, the gutter, the
	 * colspans under it — has to agree about that.
	 */
	private bool $gutter = true;

	/**
	 * Say whether each line has a cell at its head, for a render that draws
	 * part of a document rather than all of it: the editor's "add a line"
	 * template is one row and no document.
	 */
	public function gutter( bool $on ): self {
		$this->gutter = $on;

		return $this;
	}

	/** Whether each line has a cell at its head on this render. */
	public function has_gutter(): bool {
		return $this->gutter;
	}

	private string $client_name = '';

	/**
	 * Where each face-for-a-place lands on paper. The screen answers the
	 * same question with custom properties in document.css.
	 */
	private const PLACE_SELECTORS = [
		'heading'  => '.pr-title',
		'subject'  => '.pr-subject',
		'labels'   => '.pr-prose h2, .pr-pay h2, .pr-files-doc h2, .pr-items .pr-section-head th, .pr-party-label, .pr-facts dt, .pr-headline span',
		'address'  => '.pr-party-body',
		'lines'    => '.pr-items td.pr-c-desc',
		'money'    => '.pr-c-num, .pr-sums td, .pr-headline strong',
		'notes'    => '.pr-prose-notes p, .pr-prose-notes li',
		'terms'    => '.pr-prose-terms p, .pr-prose-terms li',
		'pay'      => '.pr-pay p, .pr-pay li',
		'foot'     => '.pr-foot-link',
	];

	/**
	 * Set when the document is being edited rather than read.
	 *
	 * The same table either way — this only fills the cells with fields.
	 */
	private ?object $editor = null;

	/**
	 * Set when the document is being drawn for a PDF rather than a screen.
	 *
	 * The same document, minus everything you cannot do to a piece of paper.
	 * A PDF is what somebody keeps, forwards and files; anything that can
	 * still be answered belongs to the live link.
	 */
	private bool $printing = false;

	/**
	 * Whether the table has a Unit column: on the client's copy, only when a
	 * line is a product. The editor always has it, shown once one is.
	 */
	private bool $units = false;

	/**
	 * Render the document as something that can be changed.
	 */
	/** The document being drawn, once its body has begun. */
	public function document(): ?Document {
		return $this->document;
	}

	/** Who the client is called on this page, for an add-on that names them. */
	public function client_name(): string {
		return $this->client_name;
	}

	/** Whether this is the copy for paper, where nothing can be pressed. */
	public function is_printing(): bool {
		return $this->printing;
	}

	/** Whether this is the editor's sheet, which only somebody who works here sees. */
	public function is_editing(): bool {
		return null !== $this->editor;
	}

	/**
	 * Whether the client's copy gives each line a cell at its head, for
	 * something to be put in (`polite_reminder_line_gutter_content`).
	 */
	public static function line_gutter( Document $document ): bool {
		/**
		 * Filters whether the client's copy of a document gives each line a
		 * cell at its head. The editing screen always has one.
		 *
		 * @param bool     $on       Whether it does.
		 * @param Document $document The document.
		 */
		return (bool) apply_filters( 'polite_reminder_line_gutter', false, $document );
	}

	/**
	 * Whether this document can be paid on the page it is read on. Nothing
	 * in this plugin takes a payment, so the answer is no unless an add-on
	 * says otherwise.
	 */
	public static function payable( Document $document ): bool {
		// Only what the client owes is paid: an add-on's type that is not a bill never is.
		if ( DocumentType::ESTIMATE !== $document->type && ! DocumentType::is_bill( $document->type ) ) {
			return false;
		}

		/**
		 * Filters whether a document can be paid on its page.
		 *
		 * @param bool     $payable
		 * @param Document $document
		 */
		return (bool) apply_filters( 'polite_reminder_payable', false, $document );
	}

	/** The editing screen's field-maker, when this is the editor rather than the client's page. */
	public function editor(): ?object {
		return $this->editor;
	}

	public function editable( object $editor ): self {
		$this->editor = $editor;

		return $this;
	}

	/**
	 * Render the document as something to be printed.
	 */
	public function printable(): self {
		$this->printing = true;

		return $this;
	}

	public function render( Document $document, ?Client $client, array $lines, array $context ): void {
		$this->client_name = (string) ( $document->bill_to['name'] ?? ( $client?->display_name() ?? __( 'You', 'polite-reminder' ) ) );

		$currency = $document->currency;
		$noun     = $this->noun( $document );

		$confirm = isset( $_GET['confirm'] ) ? sanitize_key( wp_unslash( $_GET['confirm'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- which question to show; nothing is changed.
		$confirm = in_array( $confirm, [ 'accept', 'decline' ], true ) ? $confirm : '';
		/**
		 * Filters whether the question is put on the page at all, so an
		 * add-on can keep the client's answer from being given by somebody
		 * who is not the client.
		 *
		 * @param bool     $may      True to offer Accept and Decline.
		 * @param Document $document The document.
		 */
		$open    = $this->is_open( $document ) && (bool) apply_filters( 'polite_reminder_client_may_answer', true, $document );

		// An answer refused for a stale page is asked again, open, with what was typed.
		$again = self::stale_answer( $context );

		if ( '' !== $again ) {
			$confirm = $again;
		}


		echo '<!doctype html><html ';
		language_attributes();
		echo '>';
		/*
		 * Both conditions, not just is_admin_bar_showing(). That function
		 * answers true outright when is_admin() is true, before it looks at
		 * who is asking, and it ends in a filter any plugin can flip. Neither
		 * is a fact about the visitor. Whether to show a bar is somebody
		 * else's business; whether a stranger is served admin assets is ours,
		 * so it is settled here rather than borrowed.
		 */
		$bar = is_user_logged_in() && is_admin_bar_showing();

		echo '<head><meta charset="' . esc_attr( get_bloginfo( 'charset' ) ) . '">';
		echo '<meta name="viewport" content="width=device-width, initial-scale=1">';
		echo '<meta name="robots" content="noindex, nofollow, noarchive">';
		echo '<title>' . esc_html( self::tab_title( $document ) ) . '</title>';

		/*
		 * Inlined rather than linked. It is one small stylesheet, the page is
		 * usually opened once from an email, and a document that arrives
		 * unstyled because a stylesheet 404'd behind a CDN is worse than the
		 * request it saves.
		 */
		self::print_style( 'polite-reminder-document', $this->styles() . $this->palette() );

		$this->admin_bar_head( $bar );

		$template = Settings::document_template();

		echo '</head><body class="pr-page pr-t-' . esc_attr( $template ) . ( $bar ? ' admin-bar' : '' ) . '">';

		$this->action_bar( $document, $noun, $open, $context );

		$this->desk( $document, '' !== $confirm && $open ? $confirm : '', $open, $context );

		/**
		 * Fires straight after the section above the sheet: where an add-on
		 * prints the script for a panel it drew there. Here rather
		 * than at the foot, so a browser painting the top first does not show
		 * the panel opening and snapping shut.
		 *
		 * @param Document $document The document.
		 */
		do_action( 'polite_reminder_document_page_after_desk', $document );

		if ( $open && '' === $confirm ) {
			self::print_script( 'polite-reminder-document-ask', $this->ask_script() );
		}

		printf( '<main class="pr-sheet pr-sheet-%s">', esc_attr( self::sheet_tone( $document ) ) );

		$this->sheet( $document, $client, $lines, $context );

		$this->payment_details( $document );
		$this->closing( $document, $open, $context );

		/**
		 * Fires where the reading ends, after the terms: where an add-on
		 * offers its own action again, as an estimate offers Accept.
		 *
		 * @param Document     $document The document.
		 * @param DocumentPage $page     This page.
		 */
		do_action( 'polite_reminder_document_closing', $document, $this );

		$this->colophon( $document, $context );

		echo '</main>';

		/**
		 * Fires at the foot of the client's page, after the sheet: where
		 * an add-on prints scripts of its own.
		 *
		 * @param Document       $document The document.
		 * @param DocumentLine[] $lines    Its lines.
		 */
		do_action( 'polite_reminder_document_page_footer', $document, $lines );

		if ( $this->hands_over( $document, $open ) ) {
			self::print_script( 'polite-reminder-document-handover', $this->handover_script() );
		}

		$this->admin_bar_foot( $bar );
		$this->customizer_foot();

		echo '</body></html>';
	}

	/**
	 * The page somebody gets when a document is behind a password.
	 *
	 * It says nothing about the document. Not its number, not its total, not
	 * who it is for and not what it is for — a page that names the client is a
	 * page that has already answered the interesting question to anybody who
	 * guessed the address. All it says is that there is something here and
	 * what to type.
	 *
	 * The business's name is on it, because somebody who has been sent a link
	 * and a code needs to know they are in the right place, and the name of
	 * the company that sent it is not a secret from the person it was sent to.
	 */
	/**
	 * The answer posted from a page that had expired, or ''.
	 *
	 * @param array<string, mixed> $context
	 */
	private static function stale_answer( array $context ): string {
		if ( ( empty( $context['stale'] ) && empty( $context['changed'] ) ) || ! isset( $_POST['pr_decision'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- refilling a refused form.
			return '';
		}

		$decision = sanitize_key( wp_unslash( $_POST['pr_decision'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing

		return in_array( $decision, [ 'accept', 'decline' ], true ) ? $decision : '';
	}

	/**
	 * What was typed into a refused form, to put back.
	 */
	public static function posted( string $field, bool $multiline = false ): string {
		if ( ! isset( $_POST[ $field ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- refilling a refused form.
			return '';
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- refilling a refused form.
		return $multiline ? sanitize_textarea_field( wp_unslash( $_POST[ $field ] ) ) : sanitize_text_field( wp_unslash( $_POST[ $field ] ) );
	}

	/**
	 * @param string $wrong 'wrong' for a password that does not match, 'locked' for too many tries, '' for none.
	 */
	public function locked( Document $document, string $wrong ): void {
		echo '<!doctype html><html ';
		language_attributes();
		echo '>';
		echo '<head><meta charset="' . esc_attr( get_bloginfo( 'charset' ) ) . '">';
		echo '<meta name="viewport" content="width=device-width, initial-scale=1">';
		echo '<meta name="robots" content="noindex, nofollow, noarchive">';
		printf( '<title>%s</title>', esc_html__( 'Password needed', 'polite-reminder' ) );
		self::print_style( 'polite-reminder-document', $this->styles() . $this->palette() );
		echo '</head><body class="pr-page pr-page-locked">';

		echo '<main class="pr-sheet pr-locked">';

		printf( '<p class="pr-locked-who">%s</p>', esc_html( Settings::business_name() ) );

		printf(
			'<h1 class="pr-locked-title">%s</h1>',
			esc_html(
				sprintf(
					/* translators: %s: what the document is called, lower case. */
					__( 'This %s is password protected', 'polite-reminder' ),
					// Its own word: an invoice said "This estimate" (D40).
					Words::in_sentence( self::noun( $document ) )
				)
			)
		);

		printf(
			'<p class="pr-locked-ask">%s</p>',
			esc_html__( 'Enter the password you were sent to read it.', 'polite-reminder' )
		);

		echo '<form method="post" class="pr-locked-form">';

		wp_nonce_field( \PoliteReminder\Front\Router::PASSWORD_NONCE, 'pr_password_nonce', false );

		printf(
			'<label class="pr-hidden" for="pr-password">%s</label>',
			esc_html__( 'Password', 'polite-reminder' )
		);

		printf(
			'<input type="password" id="pr-password" name="pr_password" autocomplete="off"'
			. ' autofocus %s />',
			'' !== $wrong ? 'aria-invalid="true" aria-describedby="pr-password-wrong"' : ''
		);

		printf( '<button type="submit" class="pr-btn pr-btn-yes">%s</button>', esc_html__( 'Open', 'polite-reminder' ) );

		echo '</form>';

		if ( '' !== $wrong ) {
			printf(
				'<p class="pr-locked-wrong" id="pr-password-wrong" role="alert">%s</p>',
				'locked' === $wrong
					? esc_html__( 'Too many attempts. Try again in a few minutes.', 'polite-reminder' )
					: esc_html__( 'That password does not open this document. Check it and try again.', 'polite-reminder' )
			);
		}

		echo '</main></body></html>';
	}

	/* ---------------------------------------------------------------------
	 * The admin bar
	 *
	 * The page is rendered standalone, so wp_head() and wp_footer() never run
	 * — which is the point, since wp_head() would pull the whole theme's
	 * stylesheet into a document that must not depend on the theme. Throwing
	 * out the admin bar with it was wrong, though: it is how somebody who
	 * works here gets from a client's link back to editing the thing.
	 *
	 * So the bar's own assets are printed, and nothing else. A client, who is
	 * not logged in, gets no extra bytes at all.
	 * ------------------------------------------------------------------ */

	private function admin_bar_head( bool $showing ): void {
		if ( ! $showing ) {
			return;
		}

		wp_enqueue_style( 'admin-bar' );

		/*
		 * The rule that pushes the page down by the height of the fixed bar,
		 * which normally rides on wp_head — a hook this page never fires.
		 *
		 * Added directly rather than through either of core's two routes.
		 * _admin_bar_bump_cb() has been deprecated since 6.4 and prints its
		 * notice straight across the top of the document, and its replacement,
		 * wp_enqueue_admin_bar_bump_styles(), returns without doing anything
		 * unless that callback is still hooked to wp_head — which it cannot be
		 * here, so the bump would go missing and the bar would sit on top of
		 * the page.
		 *
		 * A theme declaring its own admin-bar callback is positioning the bar
		 * itself, so leave that alone, exactly as core does.
		 */
		$positions_its_own = false;

		if ( current_theme_supports( 'admin-bar' ) ) {
			$support           = get_theme_support( 'admin-bar' );
			$callback          = $support[0]['callback'] ?? '_admin_bar_bump_cb';
			$positions_its_own = '_admin_bar_bump_cb' !== $callback;
		}

		if ( ! $positions_its_own ) {
			wp_add_inline_style(
				'admin-bar',
				'@media screen { html { margin-top: 32px !important; } }'
				. '@media screen and ( max-width: 782px ) { html { margin-top: 46px !important; } }'
			);
		}

		wp_print_styles( 'admin-bar' );
	}

	/**
	 * What the Customizer's preview needs from a page: its script, and the
	 * settings it prints in the footer. A theme's page gets both from
	 * wp_footer; this page never calls that, so it prints them itself.
	 */
	private function customizer_foot(): void {
		if ( ! is_customize_preview() || ! isset( $GLOBALS['wp_customize'] ) ) {
			return;
		}

		wp_print_scripts( [ 'customize-preview', 'polite-reminder-customize-preview' ] );
		$GLOBALS['wp_customize']->customize_preview_settings();
	}

	private function admin_bar_foot( bool $showing ): void {
		if ( ! $showing ) {
			return;
		}

		wp_enqueue_script( 'admin-bar' );
		wp_print_scripts( 'admin-bar' );
		wp_admin_bar_render();
	}

	/**
	 * What the client is asked, between the bar and the sheet.
	 *
	 * The accept or decline question and whatever an add-on asks, in that order, each
	 * its own box on the page rather than part of the paper. The owner's call:
	 * the sheet is the document somebody was sent, and neither of these is.
	 * They have been drawn inside it, and for a while they were a dialog over
	 * it; the owner wants no pop-ups on the document. How the document stands
	 * is part of the document, and stays in the sheet under the facts.
	 *
	 * Nothing at all when there is nothing to say — an open quotation nobody
	 * has pressed anything on goes straight from the bar to the sheet. A
	 * folded panel an add-on draws counts as something, because its button
	 * on the bar unfolds it here.
	 *
	 * @param string                              $confirm 'accept', 'decline', or '' when nothing is being asked.
	 * @param array{token: string, nonce: string} $context
	 */
	private function desk( Document $document, string $confirm, bool $open, array $context ): void {
		ob_start();

		/*
		 * The question asked by ?confirm= is drawn open: that is the page a
		 * browser without script lands on. Otherwise, while the document is
		 * still open, both questions are in the page folded, and the ask
		 * script slides the one asked for open in place, with no page load
		 * for a question that was always just a question.
		 */
		if ( '' !== $confirm ) {
			$this->confirm_panel( $document, $confirm, $context );
		} elseif ( $open ) {
			$this->confirm_panel( $document, 'accept', $context, true );
			$this->confirm_panel( $document, 'decline', $context, true );
		}

		/**
		 * Fires inside the section above the sheet, after the questions:
		 * where an add-on draws a panel of its own. Nothing drawn here
		 * and nothing asked, the section is left out altogether.
		 *
		 * @param Document                            $document The document.
		 * @param array{token: string, nonce: string} $context  The public link's token and the page's nonce.
		 * @param DocumentPage                        $page     The page being drawn.
		 */
		do_action( 'polite_reminder_document_desk', $document, $context, $this );

		$inside = (string) ob_get_clean();

		if ( '' === $inside ) {
			return;
		}

		echo '<div class="pr-desk">' . wp_kses( $inside, Html::allowed() ) . '</div>';
	}

	/**
	 * The document itself: who it is between, what is on it, what it comes to.
	 *
	 * Split out so the editor can render the same thing. The screen somebody
	 * edits an estimate on and the page their client reads it on were drifting
	 * apart a shade at a time, and every match had to be made by hand — twice,
	 * in two stylesheets. One method draws it now.
	 *
	 * @param array<int, DocumentLine>            $lines
	 * @param array{token: string, nonce: string} $context
	 */
	/**
	 * The whole sheet: the heading and everything under it.
	 *
	 * The heading belongs to the document as much as the lines do, so the
	 * editor needs it too. The client's page draws the same thing — what it
	 * tells and asks the client has already gone above the sheet by the time
	 * this runs, so nothing comes between the heading and the body any more.
	 *
	 * @param DocumentLine[]                     $lines
	 * @param array{token: string, nonce: string} $context
	 */
	public function sheet( Document $document, ?Client $client, array $lines, array $context ): void {
		$this->heading( $document, $this->noun( $document ) );

		$this->body( $document, $client, $lines, $context );
	}

	public function body( Document $document, ?Client $client, array $lines, array $context ): void {
		$this->gutter   = self::line_gutter( $document );
		$this->document = $document;

		if ( '' === $this->client_name ) {
			$this->client_name = (string) ( $document->bill_to['name'] ?? ( $client?->display_name() ?? __( 'You', 'polite-reminder' ) ) );
		}

		$this->summary( $document, $client, $this->noun( $document ) );

		/*
		 * What became of it, under the facts rather than above them: the
		 * document says who it is between and what it comes to, and then how
		 * it stands. On the editing screen it says the one thing the status
		 * control cannot — not that it was accepted, but when, and by whom.
		 * The client's page says it here too: the owner tried it above the
		 * sheet and wanted it back in the document.
		 */
		$this->state_banner( $document );

		$this->lines( $lines, $document->currency, $context );
		$this->totals( $document, $lines, $document->currency );

		$this->files( $document );
		/*
		 * The hint is only for a document with no default behind it. Where
		 * there is one, the editor shows the default itself — set back, and
		 * laid out the way the client will read it — rather than a hint
		 * describing it. A default squeezed into a placeholder attribute is a
		 * single unbroken string, because that is all an attribute can hold,
		 * and a page of terms rendered as one is unreadable.
		 */
		$this->prose(
			'notes',
			__( 'Notes', 'polite-reminder' ),
			$this->wording( (string) $document->notes, Settings::default_notes( $document->type ) ),
			__( 'Anything the client should read alongside the prices', 'polite-reminder' ),
			Settings::default_notes( $document->type )
		);
		$this->prose(
			'terms',
			__( 'Terms', 'polite-reminder' ),
			$this->wording( (string) $document->terms, Settings::default_terms( $document->type ) ),
			__( 'What this is offered on — validity, payment, what is not included', 'polite-reminder' ),
			Settings::default_terms( $document->type )
		);

		/**
		 * Fires after the terms, on the client's copy, on paper and in the
		 * editor: where an add-on prints a section of its own.
		 *
		 * @param Document     $document The document.
		 * @param DocumentPage $page     The page being drawn.
		 */
		do_action( 'polite_reminder_document_after_terms', $document, $this );
	}

	/**
	 * What the document says, or what it says by default.
	 *
	 * Empty means the default applies — there is no third state stored, and
	 * there does not need to be: emptying the box is how a document goes back
	 * to saying what everything else says.
	 *
	 * Not while editing. The box has to show what this document actually holds
	 * or the first save would turn the default into an override — you would
	 * open a document that says nothing of its own, see the default sitting in
	 * the field, press Save, and it would be that document's words from then
	 * on. The default is shown as the placeholder instead, which is the same
	 * words in the same place and saves nothing.
	 */
	private function wording( string $own, string $fallback ): string {
		if ( null !== $this->editor ) {
			return $own;
		}

		return RichText::is_empty( $own ) ? $fallback : $own;
	}

	/**
	 * The files that came with it.
	 *
	 * Straight after the figures, ahead of the notes and the terms. A drawing
	 * or a specification is part of what is being quoted for rather than
	 * something appended to it, and a reader who wants to see the survey
	 * before reading the terms should not have to get past the terms to find
	 * it.
	 *
	 * Nothing at all when there is nothing attached — except while editing,
	 * where this section is one of the two places files are added, and so has
	 * to be there before there are any.
	 */
	private function files( Document $document ): void {
		$files   = Attachments::for_document( $document );
		$editing = null !== $this->editor;

		if ( [] === $files && ! $editing ) {
			return;
		}

		/*
		 * While editing this is a second view of one list — the panel in the
		 * sidebar is the other. The rows here carry no field: only one of the
		 * two can post the attachments or every file would be submitted twice,
		 * and the panel's rows are the ones with the names on them.
		 * attachments.js keeps the pair level, the way field-sync keeps the
		 * text pairs level.
		 */
		printf(
			'<section class="pr-files-doc%s"%s>',
			$editing ? ' pr-files-edit' : '',
			$editing ? ' data-pr-files' : ''
		);
		printf( '<h2>%s</h2>', esc_html__( 'Attachments', 'polite-reminder' ) );

		printf(
			'<ul class="pr-doc-files"%s%s>',
			$editing ? ' data-pr-file-list' : '',
			$editing && [] === $files ? ' hidden' : ''
		);

		foreach ( $files as $file ) {
			echo wp_kses( $this->file_row( $file, $editing ), Html::allowed() );
		}

		if ( $editing ) {
			// The row the script copies for anything added after the page was
			// drawn. Lifted out of the list as soon as it has been read.
			echo wp_kses(
				$this->file_row(
					[
						'id'   => 0,
						'name' => '',
						'url'  => '',
						'kind' => '',
						'size' => '',
					],
					true,
					true
				),
				Html::allowed()
			);
		}

		echo '</ul>';

		if ( $editing ) {
			/*
			 * Not "nothing attached yet", which said what the empty list in
			 * front of you already said. This says the one thing about an
			 * empty section you cannot see from looking at it: that the client
			 * is not looking at it. Beside the button, and gone as soon as
			 * there is a file — at which point it is no longer true.
			 *
			 * It names the section, because that is what disappears. Said as
			 * "not shown until you add one" it read as being about the file,
			 * which is the one thing it is not about — a file you have not
			 * added is not shown anywhere by definition.
			 */
			printf(
				'<p class="pr-files-doc-add"><button type="button" class="pr-file-add" data-pr-file-add>'
				. '<span class="pr-file-add-mark" aria-hidden="true">+</span>%1$s</button>'
				. '<span class="pr-files-hint" data-pr-files-empty%2$s>%3$s</span></p>',
				esc_html__( 'Choose or upload a file', 'polite-reminder' ),
				[] === $files ? '' : ' hidden',
				esc_html__( 'Hidden on the client\'s copy until a file is added', 'polite-reminder' )
			);
		}

		echo '</section>';
	}

	/**
	 * One attached file, as the document lists it.
	 *
	 * A new tab, because the document is the thing being read and opening a
	 * PDF over the top of it costs a page load to get back to. Nothing about
	 * the link says "download": some of these open in the browser and some do
	 * not, and which is which is the browser's business, not this page's.
	 *
	 * @param array{id: int, name: string, url: string, kind: string, size: string} $file
	 */
	private function file_row( array $file, bool $editing = false, bool $template = false ): string {
		$out = sprintf(
			'<li class="pr-doc-file"%1$s%2$s>',
			$editing ? sprintf( ' data-pr-file="%d"', (int) $file['id'] ) : '',
			$template ? ' data-pr-file-template hidden' : ''
		);

		$out .= sprintf(
			'<a href="%1$s" target="_blank" rel="noopener">'
			. '<span class="pr-doc-file-kind">%2$s</span>'
			. '<span class="pr-doc-file-what"><span class="pr-doc-file-name">%3$s</span>'
			. '<span class="pr-doc-file-size">%4$s</span></span>'
			. '<span class="pr-doc-file-go" aria-hidden="true">%5$s</span>%6$s</a>',
			esc_url( $file['url'] ),
			esc_html( $file['kind'] ),
			esc_html( $file['name'] ),
			esc_html( $file['size'] ),
			$this->printing ? '' : $this->open_icon(),
			/*
			 * Said out loud for a screen reader, and not at all on paper — a
			 * printed page has no tabs to open anything in, and the class that
			 * hides this on screen is a screen stylesheet's.
			 */
			$this->printing
				? ''
				: sprintf(
					'<span class="pr-hidden">%s</span>',
					esc_html__( '(opens in a new tab)', 'polite-reminder' )
				)
		);

		if ( $editing ) {
			$out .= sprintf(
				'<button type="button" class="pr-doc-file-drop" data-pr-file-remove title="%1$s">'
				. '<span aria-hidden="true">&times;</span>'
				. '<span class="pr-hidden">%1$s</span></button>',
				esc_attr__( 'Remove this file', 'polite-reminder' )
			);
		}

		return $out . '</li>';
	}

	/**
	 * The mark on a link that leaves the page.
	 */
	private function open_icon(): string {
		return '<svg width="14" height="14" viewBox="0 0 16 16" fill="none" stroke="currentColor" '
			. 'stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" '
			. 'focusable="false"><path d="M6.5 2.5H3.5A1.5 1.5 0 0 0 2 4v8.5A1.5 1.5 0 0 0 3.5 14H12a1.5 1.5 0 0 0 1.5-1.5v-3"></path>'
			. '<path d="M9.5 2.5H13.5V6.5"></path><path d="M7 9L13.5 2.5"></path></svg>';
	}

	/* ---------------------------------------------------------------------
	 * Pieces
	 * ------------------------------------------------------------------ */

	/**
	 * @param array{token: string, nonce: string} $context
	 */
	private function action_bar( Document $document, string $noun, bool $open, array $context ): void {
		$here = PublicLink::url( $document->type, $context['token'] );

		echo '<div class="pr-bar"><div class="pr-bar-in">';

		/*
		 * The left is a place to go, the right is something to do. Keeping
		 * that split means a link back to the client's own dashboard drops in
		 * beside the title without landing among the buttons that accept a
		 * quotation, which is not a neighbourhood a navigation link belongs in.
		 */
		echo '<div class="pr-bar-nav">';

		/**
		 * Fires at the start of the document bar, before the title.
		 *
		 * Where an add-on puts a link back to a page of its own.
		 *
		 * @param Document $document The document being shown.
		 */
		do_action( 'polite_reminder_document_bar_nav', $document );

		/*
		 * The number and the figure, together, beside the buttons. Scrolled
		 * past the top of a long quotation the bar was the only thing on
		 * screen and it said nothing a person deciding needed — the amount
		 * they are deciding about belongs next to the buttons that decide it.
		 */
		printf(
			'<span class="pr-bar-title"><span class="pr-bar-kind">%1$s</span> %2$s</span>',
			esc_html( $noun ),
			esc_html( $document->display_number() )
		);

		/*
		 * What is to be paid now, while an invoice has something owing (D32):
		 * the total on a part-paid invoice was a figure nobody
		 * was being asked for.
		 */
		$figure = DocumentType::is_bill( $document->type ) && $document->is_issued() && $document->balance() > 0
			? self::payable_amount( $document )
			: $document->gross_total;

		printf(
			'<span class="pr-bar-total">%s</span>',
			esc_html( ( new Money( $figure, $document->currency ) )->format() )
		);

		$this->bar_state( $document );

		echo '</div>';

		echo '<div class="pr-bar-acts">';

		/*
		 * No Edit or Customise here, though the bar once had both for
		 * whoever could use them (the owner, 24 Nov 2026): the person
		 * reading a document's own page is looking at the client's copy, and
		 * the buttons read as the client's. WordPress's admin bar above it
		 * carries "Edit" and "Customize" for staff.
		 */
		/*
		 * A tool, not a decision, so it is marked as one and stood apart from
		 * the two that commit somebody to something.
		 *
		 * A link rather than a button, and it downloads a real file rather than
		 * opening the print dialog. Left out entirely where the server cannot
		 * render one: a button that produces an error page is worse than no
		 * button, and the document is readable either way.
		 */
		$pdf = PublicLink::pdf_url( $document->type, $context['token'] );

		if ( '' !== $pdf && ( new DocumentFile() )->available() ) {
			printf(
				'<a class="pr-btn pr-btn-tool" href="%1$s" download>%2$s<span>%3$s</span></a>',
				esc_url( $pdf ),
				wp_kses( $this->pdf_icon(), Html::allowed() ),
				esc_html__( 'PDF', 'polite-reminder' )
			);
		}

		if ( $open ) {
			echo '<span class="pr-bar-split" aria-hidden="true"></span>';

			// Decline first, Accept in the corner: the affirmative goes where
			// a dialog would put it, and where the eye finishes.
			/*
			 * No fragment on either.
			 *
			 * They used to end in #pr-confirm, which scrolled the panel to the
			 * top of the window on arrival — under the sticky bar, with the
			 * document's own heading pushed off above it. You pressed Accept
			 * and landed somewhere in the middle of your own quotation.
			 *
			 * The panel is drawn directly under the bar, above the sheet, so a
			 * page that simply loads at the top shows the question first and
			 * the document it is about straight after it.
			 */
			printf(
				'<a class="pr-btn pr-btn-no" href="%1$s" data-pr-ask="decline">%2$s</a>',
				esc_url( add_query_arg( 'confirm', 'decline', $here ) ),
				esc_html__( 'Decline', 'polite-reminder' )
			);
			printf(
				'<a class="pr-btn pr-btn-yes" href="%1$s" data-pr-ask="accept">%2$s</a>',
				esc_url( add_query_arg( 'confirm', 'accept', $here ) ),
				esc_html__( 'Accept', 'polite-reminder' )
			);
		}

		/*
		 * Paying, in the corner. Last on the bar and the strongest thing on
		 * it: on an invoice it is the only thing the page is asking for, and
		 * on a quotation there is nothing here to compete with it.
		 *
		 * A button rather than a link, because it opens the fields in the
		 * section between the bar and the sheet — under the status message
		 * when there is one — rather than going anywhere. Without the script it
		 * is a plain anchor to the panel, which is where the link would have
		 * taken you.
		 */
		/**
		 * Fires at the end of the bar's actions: where an add-on puts a
		 * button of its own.
		 *
		 * @param Document     $document The document.
		 * @param DocumentPage $page     The page being drawn.
		 */
		do_action( 'polite_reminder_document_bar_actions', $document, $this );

		echo '</div></div></div>';
	}

	/**
	 * The state, in the bar, once it is no longer a question.
	 *
	 * Without it the bar of a decided document holds one lonely Print button
	 * and says nothing about why the other two have gone.
	 */
	private function bar_state( Document $document ): void {
		$shown = $document->display_status();

		// An invoice says where it stands too, as an estimate does (D32).
		$state = match ( true ) {
			DocumentStatus::ACCEPTED === $document->status => [ 'yes', __( 'Accepted', 'polite-reminder' ) ],
			DocumentStatus::DECLINED === $document->status => [ 'no', __( 'Declined', 'polite-reminder' ) ],
			$document->is_expired()                        => [ 'warn', __( 'Expired', 'polite-reminder' ) ],
			DocumentStatus::PAID === $shown                => [ 'yes', DocumentStatus::label( DocumentStatus::PAID, $document->type ) ],
			DocumentStatus::OVERDUE === $shown             => [ 'no', __( 'Overdue', 'polite-reminder' ) ],
			DocumentStatus::PART_PAID === $shown           => [ 'warn', DocumentStatus::label( DocumentStatus::PART_PAID, $document->type ) ],
			default                                        => null,
		};

		if ( null === $state ) {
			return;
		}

		printf(
			'<span class="pr-chip pr-chip-%1$s">%2$s</span>',
			esc_attr( $state[0] ),
			esc_html( $state[1] )
		);
	}

	/**
	 * Inline, because the page loads nothing from anywhere else.
	 *
	 * A page with an arrow into it rather than a printer: the printer said
	 * paper, and what this produces is a file.
	 */
	private function pdf_icon(): string {
		return '<svg class="pr-btn-icon" width="15" height="15" viewBox="0 0 16 16" fill="none" '
			. 'stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round" '
			. 'aria-hidden="true" focusable="false">'
			. '<path d="M9 1.5H4a1.5 1.5 0 0 0-1.5 1.5v10A1.5 1.5 0 0 0 4 14.5h8a1.5 1.5 0 0 0 1.5-1.5V6z"/>'
			. '<path d="M9 1.5V6h4.5"/>'
			. '<path d="M8 8v3.5M6.5 10 8 11.5 9.5 10"/>'
			. '</svg>';
	}

	/**
	 * Which colour the rule across the top of the sheet takes.
	 *
	 * The same idea as the editing screen — the state of the document, said in
	 * the colour of the state — but in this stylesheet's own tones rather than
	 * the admin's. A client's copy has three states worth colouring and a
	 * default, not the seven an editing screen has to distinguish.
	 *
	 * The default is the brand accent, which is what this rule has always been.
	 * A document that is simply open is not in a state worth remarking on, and
	 * the colour that belongs there is the customer's own.
	 */
	private static function sheet_tone( Document $document ): string {
		/*
		 * Translated from the status palette rather than written out again.
		 *
		 * It was a second list of which status gets which colour, and two
		 * lists disagree eventually: part paid was added to one of them and
		 * not the other, so the rule across the top of the sheet came out
		 * amber on the editing screen and pale blue on the client's copy of
		 * the same document.
		 *
		 * The admin has seven tones and the document has five, so this is a
		 * mapping and not a rename — but it is a mapping of one source, which
		 * is the part that matters. A tone added to a status from now on
		 * arrives here whether anybody remembers this file or not.
		 */
		return match ( DocumentStatus::tone( $document->display_status() ) ) {
			'green'  => 'yes',
			'red'    => 'no',
			'amber'  => 'warn',
			'purple' => 'filed',
			default  => 'open',
		};
	}

	private function heading( Document $document, string $noun ): void {
		echo '<header class="pr-head">';
		/*
		 * The logo first, then the title, in the markup. Original lays them
		 * out as a reversed row, so the title still reads first on screen;
		 * Classic stacks them, logo on top, and paper — floats, no flex —
		 * takes the order as written.
		 */

		$logo = Settings::logo_id();

		if ( $logo > 0 && $this->printing ) {
			echo '<div class="pr-logo">';
			$this->printed_logo( $logo );
			echo '</div>';
		} elseif ( $logo > 0 ) {
			echo '<div class="pr-logo">';

			/*
			 * The full size, not 'medium'. Medium is capped at 300px wide, so
			 * asking for it hands the browser a file too small to draw a logo
			 * of any size sharply on a 2x screen, and far too small to print.
			 * The size on the page is settled in CSS; srcset lets the browser
			 * pick a smaller file when the space really is small.
			 */
			echo wp_kses(
				wp_get_attachment_image(
					$logo,
					'full',
					false,
					[
						'alt'      => esc_attr( Settings::business_name() ),
						'decoding' => 'sync',

						/*
						 * Never lazy. Core stamps loading="lazy" on every
						 * attachment image, and this one is the letterhead at the
						 * top of the document — the largest paint on the page and
						 * the first thing the client should see. Deferred, the
						 * page opens with the business's name as bare alt text
						 * where its logo belongs, which reads as a site with a
						 * broken image.
						 */
						'loading'       => 'eager',
						'fetchpriority' => 'high',
						'style'         => '--pr-logo-cap: ' . self::logo_cap( $logo ) . 'px',
					]
				),
				Html::allowed()
			);

			echo '</div>';
		} else {
			printf( '<div class="pr-logo pr-logo-text">%s</div>', esc_html( Settings::business_name() ) );
		}

		echo '<div class="pr-head-text">';

		printf( '<h1 class="pr-title">%s</h1>', esc_html( $noun ) );

		if ( null !== $this->editor ) {
			printf( '<p class="pr-subject pr-subject-edit">%s</p>', wp_kses( $this->editor->subject( $document ), Html::allowed() ) );
		} elseif ( null !== $document->subject && '' !== $document->subject ) {
			printf( '<p class="pr-subject">%s</p>', esc_html( $document->subject ) );
		}

		echo '</div>';
		echo '</header>';
	}

	/**
	 * The logo as bytes, not as a link.
	 *
	 * The PDF engine is run with remote access switched off and confined to
	 * the plugin's own directory, which is the only safe way to run something
	 * that turns a document into a file: a renderer allowed to fetch URLs is a
	 * renderer that will fetch whatever a document tells it to, from inside
	 * the server, and hand back what it found. So the file is read here, where
	 * WordPress already knows where its own uploads are, and travels inside
	 * the markup.
	 *
	 * A registered size, not the original. The full-size file is what a 2x
	 * screen wants; base64 encoding it would put several megabytes of letterhead
	 * into every attachment, and the printed logo is 340px at its widest.
	 */
	private function printed_logo( int $logo ): void {
		$width = self::logo_cap( $logo );
		$file  = $this->printable_logo_file( $logo, $width );
		$bytes = '' === $file ? false : file_get_contents( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents

		if ( false === $bytes ) {
			echo esc_html( Settings::business_name() );

			return;
		}

		printf(
			'<img src="%1$s" alt="%2$s" style="width:%3$spt">',
			esc_url(
				'data:' . (string) ( wp_check_filetype( $file )['type'] ?? 'image/png' ) . ';base64,' . base64_encode( $bytes ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
				[ 'data' ]
			),
			esc_attr( Settings::business_name() ),
			esc_attr( (string) round( $width * 0.75, 1 ) )
		);
	}

	/**
	 * A copy of the letterhead the PDF engine can actually draw, or ''.
	 *
	 * Flattened onto white, resized, and written as a plain PNG — and it is
	 * worth saying why, because handing over the uploaded file looks simpler
	 * and is not.
	 *
	 * Two things go wrong with the original. It is often a WebP, because
	 * WordPress has been converting uploads to WebP for years, and whether the
	 * renderer can open one depends on how the host built its imaging library.
	 * And if it is a PNG with a transparent background — which every logo
	 * meant for a website is — the renderer hands it to ImageMagick to split
	 * the alpha channel out, so a host whose ImageMagick was built without PNG
	 * support fails to produce a document at all. Not a logo drawn wrongly: no
	 * file, on a request that was only ever asking for a quotation.
	 *
	 * Flattening removes both problems at once, and costs nothing that shows:
	 * the sheet behind the logo is white. The result is kept in uploads, so it
	 * is done once rather than once per document, and again if the logo is
	 * replaced.
	 */
	private function printable_logo_file( int $logo, int $width ): string {
		$source = $this->uploaded_logo_path( $logo, $width );

		if ( '' === $source ) {
			return '';
		}

		$uploads = wp_get_upload_dir();
		$cache   = trailingslashit( (string) $uploads['basedir'] ) . 'polite-reminder';
		$as      = $cache . '/logo-' . $logo . '-' . ( $width * 2 ) . '.png';

		if ( is_readable( $as ) && filemtime( $as ) >= filemtime( $source ) ) {
			return $as;
		}

		if ( ! wp_mkdir_p( $cache ) ) {
			return '';
		}

		// Nothing to list, where a server lists folders.
		if ( ! file_exists( $cache . '/index.php' ) ) {
			file_put_contents( $cache . '/index.php', "<?php\n// Silence is golden.\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		}

		if ( $this->flatten_onto_white( $source, $as, $width * 2 ) ) {
			return $as;
		}

		/*
		 * No GD to flatten with. Which means the site's imaging is ImageMagick,
		 * which is the library the renderer reaches for anyway — so the file it
		 * cannot open is unlikely to be the one it is about to be given.
		 */
		$mime = (string) ( wp_check_filetype( $source )['type'] ?? '' );

		return in_array( $mime, [ 'image/png', 'image/jpeg', 'image/gif' ], true ) ? $source : '';
	}

	/**
	 * The uploaded file behind the logo, checked to be one.
	 */
	private function uploaded_logo_path( int $logo, int $width ): string {
		$src = wp_get_attachment_image_src( $logo, [ $width * 2, 240 ] );

		if ( ! is_array( $src ) || '' === (string) ( $src[0] ?? '' ) ) {
			return '';
		}

		$uploads = wp_get_upload_dir();

		if ( ! empty( $uploads['error'] ) ) {
			return '';
		}

		$file = str_replace( (string) $uploads['baseurl'], (string) $uploads['basedir'], (string) $src[0] );

		/*
		 * A real file, inside the uploads directory, and not one reached by
		 * climbing out of it. The path is assembled from a URL, and a URL is
		 * the sort of thing that is one day assembled from something else.
		 */
		$file = (string) realpath( $file );
		$base = (string) realpath( (string) $uploads['basedir'] );

		if ( '' === $file || '' === $base || ! str_starts_with( $file, $base . DIRECTORY_SEPARATOR ) ) {
			return '';
		}

		/*
		 * SVG is refused rather than rasterised. A vector letterhead flattened
		 * at one size, by whichever delegate the host happens to have, is worse
		 * than the company's name set in the document's own face.
		 */
		return 'image/svg+xml' === (string) ( wp_check_filetype( $file )['type'] ?? '' ) ? '' : $file;
	}

	/**
	 * Draw an image onto a white background at a given width, as a PNG.
	 *
	 * @return bool False when there is no GD to do it with.
	 */
	private function flatten_onto_white( string $source, string $destination, int $width ): bool {
		if ( ! function_exists( 'imagecreatefromstring' ) || ! function_exists( 'imagepng' ) ) {
			return false;
		}

		$bytes = file_get_contents( $source ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents

		if ( false === $bytes ) {
			return false;
		}

		$image = @imagecreatefromstring( $bytes ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged

		if ( false === $image ) {
			return false;
		}

		$was_wide = imagesx( $image );
		$was_tall = imagesy( $image );

		if ( $was_wide < 1 || $was_tall < 1 ) {
			return false;
		}

		// Never enlarged. A logo scaled up past its own file goes soft, and a
		// soft logo on a quotation looks worse than a small sharp one.
		$wide = min( $width, $was_wide );
		$tall = max( 1, (int) round( $wide * $was_tall / $was_wide ) );

		$sheet = imagecreatetruecolor( $wide, $tall );

		if ( false === $sheet ) {
			return false;
		}

		imagefill( $sheet, 0, 0, (int) imagecolorallocate( $sheet, 255, 255, 255 ) );
		imagecopyresampled( $sheet, $image, 0, 0, 0, 0, $wide, $tall, $was_wide, $was_tall );

		$written = imagepng( $sheet, $destination );

		return $written && is_readable( $destination );
	}

	/**
	 * How wide the logo is allowed to draw.
	 *
	 * A logo cannot be made bigger than the file it came from without going
	 * soft, and a soft logo on a quotation looks worse than a small sharp one.
	 * So the cap is whichever is smaller: the design's limit, or a little more
	 * than the file's own width. A quarter over is not visible; twice over is.
	 *
	 * Upload a bigger file and it simply draws bigger — nothing to configure.
	 */
	private static function logo_cap( int $logo ): int {
		$widest  = self::LOGO_WIDEST;
		$tallest = self::LOGO_TALLEST;

		$meta   = wp_get_attachment_metadata( $logo );
		$width  = (int) ( is_array( $meta ) ? ( $meta['width'] ?? 0 ) : 0 );
		$height = (int) ( is_array( $meta ) ? ( $meta['height'] ?? 0 ) : 0 );

		if ( $width < 1 ) {
			return $widest;
		}

		$caps = [ $widest, (int) round( $width * 1.25 ) ];

		/*
		 * The height limit expressed as a width, so a tall logo is held by it
		 * without the image being given both a width and a max-height — which
		 * is how you end up needing object-fit and a letterboxed gap.
		 */
		if ( $height > 0 ) {
			$caps[] = (int) round( $tallest * $width / $height );
		}

		return (int) max( 1, min( $caps ) );
	}

	/**
	 * What happened to this document, when it is no longer a question.
	 */
	private function state_banner( Document $document ): void {
		/*
		 * Never on paper (the owner's rule, 25 Nov 2026). A coloured box
		 * saying "Paid in full" or "Accepted by…" is the page talking to
		 * whoever is reading it now; a PDF is the document itself, kept and
		 * forwarded, and its figures and its Accepted section say how it
		 * stands.
		 */
		if ( $this->printing ) {
			return;
		}

		$decided = null;

		/*
		 * An add-on's type that is not a bill says nothing of being paid.
		 * What is recorded against one is not money the client owed, and it
		 * read "Paid in full. Thank you." to a client who had paid nothing.
		 */
		$bill = DocumentType::ESTIMATE === $document->type || DocumentType::is_bill( $document->type );

		/**
		 * Filters what a bill says while money is still to come and it is not
		 * late: ahead of the part-paid line, and of the draft and archived
		 * notes. Null says nothing and leaves those to speak. Settled, overdue,
		 * accepted and declined all outrank it.
		 *
		 * @param array{tone: string, text: string}|null $state    What to say, or null for nothing.
		 * @param Document                                $document The document.
		 */
		$unpaid = $bill ? apply_filters( 'polite_reminder_document_state_unpaid', null, $document ) : null;

		if ( ! is_array( $unpaid ) || ! isset( $unpaid['tone'], $unpaid['text'] ) ) {
			$unpaid = null;
		}

		if ( DocumentStatus::ACCEPTED === $document->status ) {
			$decided = [
				'tone' => 'yes',
				'text' => null !== $document->decided_name && '' !== $document->decided_name
					/* translators: 1: person's name, 2: date */
					? sprintf( __( 'Accepted by %1$s on %2$s.', 'polite-reminder' ), $document->decided_name, $this->date( $document->accepted_at ) )
					/* translators: %s: date */
					: sprintf( __( 'Accepted on %s.', 'polite-reminder' ), $this->date( $document->accepted_at ) ),
				'link' => $this->raised_from( $document ),
			];
		} elseif ( DocumentStatus::DECLINED === $document->status ) {
			$decided = [
				'tone' => 'no',
				/* translators: %s: date */
				'text' => sprintf( __( 'Declined on %s.', 'polite-reminder' ), $this->date( $document->declined_at ) ),
			];
		} elseif ( $bill && ( $document->is_settled() || $document->declared_paid() ) ) {
			/*
			 * Settled, by what has been received rather than by what the row
			 * says. It said "Paid. Thank you." over a document with one payment
			 * against it and the rest outstanding, because it read the stamp
			 * and the stamp is set by anything that ever marked it paid.
			 *
			 * The second half of the condition is for documents marked paid
			 * before payments existed. Nothing was recorded against those and
			 * nothing can be now without inventing a date, so they are taken
			 * at their word.
			 */
			/*
			 * No date. It used to give one, taken from the paid_at stamp —
			 * which is set by whatever first marked the document paid and then
			 * never moves, so a document part paid in March and settled in
			 * June said March. The date of the last instalment is not what
			 * "paid in full" is about, and the payments are listed for anybody
			 * who wants them.
			 */
			$decided = [
				'tone' => 'yes',
				'text' => __( 'Paid in full. Thank you.', 'polite-reminder' ),
			];
		} elseif ( $document->is_overdue() ) {
			/*
			 * Late, and that is the whole of it — whether part of it came or
			 * nothing did. The two used to read differently, because part paid
			 * was checked first and caught a late document before the overdue
			 * branch could; the sender's question is the same either way, and
			 * so is the client's.
			 *
			 * Said plainly and without pressing. The person reading this is
			 * the person who owes the money and very often already knows; a
			 * page that shouts at them is a page they put off opening again.
			 */
			$decided = [
				'tone' => 'no',
				'text' => sprintf(
					/* translators: %s: the amount still owed. */
					__( 'Payment overdue. %s still outstanding.', 'polite-reminder' ),
					( new Money( $document->balance(), $document->currency ) )->format()
				),
			];
		} elseif ( null !== $unpaid ) {
			$decided = $unpaid;
		} elseif ( $bill && $document->is_part_paid() ) {
			/*
			 * Something has come and the rest is not late yet. The client
			 * needs the figure, not the word — "part paid" tells somebody
			 * nothing about what to send — and the date of the last payment,
			 * which is what they will check it against.
			 */
			$last  = ( new PaymentRepository() )->latest_for( (int) $document->id );
			$owing = ( new Money( $document->balance(), $document->currency ) )->format();

			$decided = [
				'tone' => 'part',
				'text' => null !== $last && null !== $last->paid_on
					? sprintf(
						/* translators: 1: a date, 2: the amount still owed. */
						__( 'Last payment received on %1$s. %2$s still outstanding.', 'polite-reminder' ),
						$this->date( $last->paid_on ),
						$owing
					)
					: sprintf(
						/* translators: %s: the amount still owed. */
						__( 'Part paid. %s still outstanding.', 'polite-reminder' ),
						$owing
					),
			];
		} elseif ( DocumentType::ESTIMATE === $document->type && DocumentStatus::PENDING === $document->status && $document->is_scheduled() ) {
			/*
			 * Dated ahead, so the buttons stay away until the day — and its
			 * email has already said it can be accepted online. Without this
			 * the page simply had no way to answer and no word why (D39).
			 */
			$decided = [
				'tone' => 'warn',
				'text' => sprintf(
					/* translators: 1: what the business calls an estimate, lower case, 2: date */
					__( 'This %1$s can be accepted from %2$s.', 'polite-reminder' ),
					Words::in_sentence( self::noun( $document ) ),
					$this->date( $document->issue_date )
				),
			];
		} elseif ( $document->is_expired() ) {
			$decided = [
				'tone' => 'warn',
				/* translators: %s: date */
				'text' => sprintf( __( 'This expired on %s. Please ask us for a fresh one.', 'polite-reminder' ), $this->date( $document->valid_until ) ),
			];
		} elseif ( DocumentStatus::ARCHIVED === $document->status ) {
			/*
			 * Like the draft banner, only ever seen by somebody who works here:
			 * an archived document's link is closed to everyone else. Worth
			 * saying for the same reason — the page looks live, and the only
			 * thing telling you it is not is this.
			 */
			$decided = [
				'tone' => 'filed',
				'text' => __( 'Archived — this is not visible to the client. Its link no longer opens.', 'polite-reminder' ),
			];
		} elseif ( DocumentStatus::DRAFT === $document->status ) {
			/*
			 * Only ever seen on the editing screen: a draft has no public
			 * address, so nobody but the person writing it can reach one. Which
			 * is the thing worth saying — the document looks finished long
			 * before it has been sent, and the difference between written and
			 * sent is a whole step somebody can walk past.
			 */
			$decided = [
				'tone' => 'draft',
				'text' => __( 'Draft — this is not visible to the client. Its link does not open until it is issued.', 'polite-reminder' ),
			];
		}

		/**
		 * Filters how the document says it stands: its tone and its words.
		 *
		 * @param array{tone: string, text: string, link?: mixed}|null $decided  What will be said, or null for nothing.
		 * @param Document                                             $document The document.
		 */
		$decided = apply_filters( 'polite_reminder_document_state', $decided, $document );

		if ( is_array( $decided ) && isset( $decided['tone'], $decided['text'] ) ) {
			$link = $decided['link'] ?? null;

			printf(
				'<p class="pr-state pr-state-%1$s">%2$s%3$s</p>',
				esc_attr( (string) $decided['tone'] ),
				esc_html( (string) $decided['text'] ),
				is_array( $link ) ? sprintf( ' <a href="%1$s">%2$s</a>', esc_url( (string) $link['url'] ), esc_html( (string) $link['text'] ) ) : ''
			);
		}

		/**
		 * Fires under how the document stands: where an add-on adds a line
		 * of its own.
		 *
		 * @param Document     $document The document.
		 * @param DocumentPage $page     The page being drawn.
		 */
		do_action( 'polite_reminder_document_state_after', $document, $this );
	}

	/**
	 * The invoice raised from an accepted estimate, where the client can
	 * open it: the answer to what follows acceptance (D38). A draft or an
	 * archived one has no link a client could follow, so it is not offered.
	 *
	 * @return array{url: string, text: string}|null
	 */
	private function raised_from( Document $estimate ): ?array {
		if ( null === $estimate->id ) {
			return null;
		}

		$open = array_filter(
			( new DocumentRepository() )->children( (int) $estimate->id ),
			static fn( Document $child ): bool => DocumentType::ESTIMATE !== $child->type
				&& ! in_array( $child->status, [ DocumentStatus::DRAFT, DocumentStatus::ARCHIVED ], true )
				&& null !== $child->public_token && '' !== $child->public_token
		);

		$latest = end( $open );

		if ( false === $latest ) {
			return null;
		}

		return [
			'url'  => PublicLink::url( $latest->type, (string) $latest->public_token ),
			/* translators: 1: what the business calls the document, e.g. invoice, 2: its number. */
			'text' => trim( sprintf( __( 'View %1$s %2$s', 'polite-reminder' ), Words::in_sentence( self::noun( $latest ) ), $latest->number ) ),
		];
	}

	/**
	 * The step between pressing Accept and it being accepted.
	 *
	 * A link, a panel and a submit button rather than a dialog, so it works
	 * with no JavaScript at all — which is the state a fair number of email
	 * clients and locked-down office browsers open a link in. Accepting a
	 * quotation is a commitment; it should take a deliberate second press,
	 * and it should not be something a preloading proxy can do by fetching a
	 * link on the client's behalf, which is why the decision is a POST.
	 *
	 * @param array{token: string, nonce: string} $context
	 */
	private function confirm_panel( Document $document, string $decision, array $context, bool $folded = false ): void {
		$accepting = 'accept' === $decision;

		/*
		 * Folded, it waits in the page for the ask script and carries its own
		 * id, since both questions are there at once; the anchor the buttons'
		 * ?confirm= links end in belongs to the one drawn open.
		 */
		printf(
			// Named by its question and described by its note, so a screen reader landing in the name field says what is being asked.
			'<form id="%1$s" class="pr-confirm pr-confirm-%2$s" method="post" aria-labelledby="pr-confirm-title-%4$s" aria-describedby="pr-confirm-note-%4$s"%3$s>',
			$folded ? 'pr-ask-' . esc_attr( $decision ) : 'pr-confirm',
			$accepting ? 'yes' : 'no',
			$folded ? ' hidden data-pr-question="' . esc_attr( $decision ) . '"' : '',
			esc_attr( $decision )
		);
		printf(
			'<h2 class="pr-confirm-title" id="pr-confirm-title-%1$s">%2$s</h2>',
			esc_attr( $decision ),
			esc_html( $accepting ? __( 'Accept this?', 'polite-reminder' ) : __( 'Decline this?', 'polite-reminder' ) )
		);

		$lower = Words::in_sentence( self::noun( $document ) );

		printf( '<p class="pr-confirm-note" id="pr-confirm-note-%s">', esc_attr( $decision ) );
		echo esc_html(
			$accepting
				/* translators: %s: what the business calls an estimate, lower case. */
				? sprintf( __( 'The %s will be marked as accepted, with your name and today\'s date.', 'polite-reminder' ), $lower )
				/* translators: %s: what the business calls an estimate, lower case. */
				: sprintf( __( 'The %s will be marked as declined.', 'polite-reminder' ), $lower )
		);
		echo '</p>';

		$again = ! $folded && $decision === self::stale_answer( $context );

		if ( $again ) {
			printf(
				'<p class="pr-stale" role="alert">%s</p>',
				esc_html(
					empty( $context['changed'] )
						? __( 'This page had expired and your answer was not recorded. Press the button again.', 'polite-reminder' )
						/* translators: %s: what the business calls an estimate, lower case. */
						: sprintf( __( 'This %s was changed after you opened it, and your answer was not recorded. Read it again before answering.', 'polite-reminder' ), $lower )
				)
			);
		}

		printf(
			'<label class="pr-field"><span>%1$s</span><input type="text" name="pr_name" autocomplete="name" value="%2$s"%3$s></label>',
			esc_html__( 'Your name', 'polite-reminder' ),
			esc_attr( $again ? self::posted( 'pr_name' ) : '' ),
			// Accepting is recorded "with your name", so it needs one (D41).
			$accepting ? ' required' : ''
		);

		if ( $accepting ) {
			/**
			 * Fires in the Accept panel, under the name: where an add-on
			 * adds fields of its own.
			 *
			 * @param Document     $document The estimate being accepted.
			 * @param DocumentPage $page     The page being drawn.
			 */
			do_action( 'polite_reminder_accept_fields', $document, $this );
		}

		if ( ! $accepting ) {
			/*
			 * The whole width, unlike the name above it. A name is a few words
			 * and a box sized for a paragraph invites one; this is the
			 * paragraph, and a three-line box two fifths of the width of the
			 * panel it sits in looks like somewhere to put a word.
			 */
			printf(
				'<label class="pr-field pr-field-wide"><span>%1$s</span><textarea name="pr_reason" rows="3" placeholder="%2$s">%3$s</textarea></label>',
				esc_html__( 'Reason for declining', 'polite-reminder' ),
				esc_attr__( 'Optional', 'polite-reminder' ),
				esc_textarea( $again ? self::posted( 'pr_reason', true ) : '' )
			);
		}

		printf( '<input type="hidden" name="pr_decision" value="%s">', esc_attr( $decision ) );
		printf( '<input type="hidden" name="pr_version" value="%s">', esc_attr( \PoliteReminder\Support\Offer::version( $document ) ) );
		printf( '<input type="hidden" name="pr_nonce" value="%s">', esc_attr( $context['nonce'] ) );

		echo '<div class="pr-confirm-acts">';

		printf(
			'<button type="submit" class="pr-btn %1$s">%2$s</button>',
			$accepting ? 'pr-btn-yes' : 'pr-btn-no',
			esc_html( $accepting ? __( 'Yes, accept it', 'polite-reminder' ) : __( 'Yes, decline it', 'polite-reminder' ) )
		);

		/*
		 * And a way back out.
		 *
		 * A link to the document without the confirm argument, so it is the
		 * page as it was — not history.back(), which does nothing when the
		 * link was opened in a fresh tab, and not a script, because the way
		 * out of a form asking somebody to commit to something is the last
		 * place to depend on one.
		 */
		printf(
			'<a class="pr-confirm-off" href="%1$s"%3$s>%2$s</a>',
			esc_url( PublicLink::url( $document->type, $context['token'] ) ),
			esc_html__( 'Cancel', 'polite-reminder' ),
			$folded ? ' data-pr-ask-close' : ''
		);

		echo '</div>';

		echo '</form>';
	}

	private function summary( Document $document, ?Client $client, string $noun ): void {
		echo '<section class="pr-summary">';

		/*
		 * Addresses first, facts second — left and right on a wide screen.
		 *
		 * Who it is for is what a client checks before anything else, and it
		 * is where every invoice convention puts it. It also has to be left if
		 * the thing is ever printed and posted: a window envelope only shows
		 * the left of the sheet, and an address on the right is an address
		 * nobody can read without opening it.
		 */
		echo '<div class="pr-parties">';

		$this->party(
			__( 'From', 'polite-reminder' ),
			Settings::business_name(),
			Settings::business_address_lines()
		);

		$name = (string) ( $document->bill_to['name'] ?? ( $client?->display_name() ?? '' ) );

		/*
		 * The client's address as it is now, not as it was.
		 *
		 * It used to be copied onto the document when it was issued, so that a
		 * client changing theirs did not rewrite what had already been sent.
		 * That is a defensible rule and it is not the one wanted here: a
		 * document shows where the client is, and correcting a client's
		 * address should correct every document that names them rather than
		 * leaving the old one on record with no way to see why.
		 *
		 * What is stored on older documents is kept and used when there is no
		 * client to ask — one deleted since, most likely — because it is then
		 * the only record of where the thing was sent.
		 */
		if ( $client instanceof Client && $client->has_address() ) {
			$there = $client->address_lines();
		} elseif ( isset( $document->bill_to['address'] ) && is_array( $document->bill_to['address'] ) ) {
			$there = PostalAddress::lines( $document->bill_to['address'] );
		} else {
			$there = (array) ( $document->bill_to['lines'] ?? [] );
		}

		$there = is_array( $there ) ? $there : [];

		/*
		 * Nobody to address it to: no block at all on the client's copy,
		 * rather than "To" over an empty name and a rule (D42). The editor
		 * keeps it — that is where the client is chosen.
		 */
		if ( null !== $this->editor || '' !== trim( $name ) || [] !== array_filter( array_map( 'trim', array_map( 'strval', $there ) ), 'strlen' ) ) {
			$this->party(
				__( 'To', 'polite-reminder' ),
				$name,
				$there,
				null === $this->editor ? null : $this->editor->client( $document, $client )
			);
		}

		echo '</div>';

		echo '<div class="pr-facts-card">';
		echo '<dl class="pr-facts">';

		/*
		 * The number and the total are an invoice's, on every kind of bill.
		 *
		 * The heading at the top says which document this is; these two are
		 * about the money, and the money does not change when the heading
		 * does — the number is the same number and the total is the same
		 * total. Saying the heading again on each made the card the loudest
		 * thing on the page.
		 */
		$money_noun = $this->money_noun( $document );

		if ( null !== $this->editor ) {
			$this->fact_field( __( 'Date', 'polite-reminder' ), $this->editor->date( 'issue_date', $document->issue_date ) );
			/* translators: %s: what the document is called, such as Invoice. */
			$this->fact_field( sprintf( __( '%s number', 'polite-reminder' ), $money_noun ), $this->editor->number( $document ) );
			// A date to answer or pay by is an estimate's and a bill's. Nothing is due on anything else.
			if ( DocumentType::ESTIMATE === $document->type || DocumentType::is_bill( $document->type ) ) {
				$this->fact_field(
					$this->deadline_label( $document ),
					$this->editor->date( $this->deadline_field( $document ), $document->{$this->deadline_field( $document )} )
				);
			}
		} else {
			$this->fact( __( 'Date', 'polite-reminder' ), $this->date( $document->issue_date ) );
			/* translators: %s: what the document is called, such as Invoice. */
			$this->fact( sprintf( __( '%s number', 'polite-reminder' ), $money_noun ), $document->display_number() );

			$by = DocumentType::ESTIMATE === $document->type || DocumentType::is_bill( $document->type ) ? $document->{$this->deadline_field( $document )} : null;

			if ( null !== $by ) {
				$this->fact(
					$this->deadline_label( $document ),
					$this->date( $by ),
					$this->days_left( $document )
				);
			}
		}

		/*
		 * Not on an estimate. A customer's reference is their purchase order
		 * number, and you are given one after the work is agreed, not while
		 * you are still asking for it.
		 */
		if ( DocumentType::ESTIMATE !== $document->type ) {
			if ( null !== $this->editor ) {
				$this->fact_field( __( 'Your reference', 'polite-reminder' ), $this->editor->reference( $document ) );
			} elseif ( null !== $document->reference && '' !== $document->reference ) {
				$this->fact( __( 'Your reference', 'polite-reminder' ), $document->reference );
			}
		}

		/**
		 * Filters the facts drawn after the document's own, label to value.
		 *
		 * @param array<string, string> $facts
		 * @param Document              $document
		 */
		foreach ( (array) apply_filters( 'polite_reminder_document_facts', [], $document ) as $label => $value ) {
			$this->fact( (string) $label, (string) $value );
		}

		echo '</dl>';

		printf(
			'<p class="pr-headline"><span>%1$s</span><strong>%2$s</strong></p>',
			/* translators: %s: what the document is called, such as Invoice. */
			esc_html( sprintf( __( '%s total', 'polite-reminder' ), $money_noun ) ),
			esc_html( ( new Money( $document->gross_total, $document->currency ) )->format() )
		);

		echo '</div>';

		echo '</section>';
	}

	/**
	 * @param array<int, string> $address
	 */
	private function party( string $label, string $name, array $address, ?string $control = null ): void {
		printf( '<div class="pr-party%s">', null === $control ? '' : ' pr-party-edit' );
		printf( '<span class="pr-party-label">%s</span>', esc_html( $label ) );
		printf( '<div class="pr-party-body"%s>', null === $control ? '' : ' data-pr-address' );

		if ( null === $control ) {
			printf( '<strong>%s</strong>', esc_html( $name ) );
		} else {
			echo wp_kses( $control, Html::allowed() );
		}

		foreach ( $address as $line ) {
			if ( '' === trim( (string) $line ) ) {
				continue;
			}

			// Classed, so the editing screen can replace exactly these when the
			// client changes and nothing else inside the block.
			printf( '<span class="pr-party-line">%s</span>', esc_html( (string) $line ) );
		}

		echo '</div></div>';
	}

	/**
	 * A fact you can change, in the place the fact is stated.
	 */
	private function fact_field( string $label, string $control ): void {
		printf(
			'<div><dt>%s</dt><dd class="pr-fact-edit">%s</dd></div>',
			esc_html( $label ),
			wp_kses( $control, Html::allowed() )
		);
	}

	private function fact( string $label, string $value, string $note = '' ): void {
		if ( '' === $value ) {
			return;
		}

		/*
		 * Each pair in a row of its own — a div, which a definition list may
		 * hold. On screen the row is invisible (display: contents) and the
		 * grid sees the pairs; on paper it is a table row, so a label that
		 * wraps takes its value down with it instead of being drawn over
		 * the next label, and the rules under the two join.
		 */
		printf(
			'<div><dt>%1$s</dt><dd>%2$s%3$s</dd></div>',
			esc_html( $label ),
			esc_html( $value ),
			'' === $note ? '' : sprintf( '<span class="pr-fact-note">%s</span>', esc_html( $note ) )
		);
	}

	/**
	 * How long is left, in words.
	 *
	 * A date is a fact somebody has to do arithmetic on. "Twelve days left" is
	 * the thing they were working out, and it applies the gentle pressure a
	 * quotation is entitled to apply without ever overstating it.
	 *
	 * Only while it is still a question — counting down an estimate that has
	 * already been accepted is just noise.
	 */
	private function days_left( Document $document ): string {
		$by = $document->{$this->deadline_field( $document )};

		/*
		 * Paid is worked out, not stored: a settled invoice is still pending
		 * underneath, and "30 days left" under the due date of an invoice
		 * marked paid in full is a countdown to nothing.
		 */
		if ( DocumentStatus::PENDING !== $document->status || null === $by || DocumentStatus::PAID === $document->display_status() ) {
			return '';
		}

		$today = (int) strtotime( (string) wp_date( 'Y-m-d' ) . ' 00:00:00' );
		$until = (int) strtotime( $by . ' 00:00:00' );

		if ( false === $until ) {
			return '';
		}

		$days = (int) round( ( $until - $today ) / DAY_IN_SECONDS );

		/*
		 * A day already gone is said on an invoice and not on an estimate.
		 *
		 * A lapsed estimate is over — the banner says so and counting the days
		 * since would be rubbing it in. An overdue invoice is not over, it is
		 * outstanding, and how long it has been outstanding is the single most
		 * useful thing on the page for the person who owes it.
		 */
		if ( $days < 0 ) {
			return DocumentType::ESTIMATE === $document->type
				? ''
				: sprintf(
					/* translators: %s: a number of days. */
					_n( '%s day overdue', '%s days overdue', abs( $days ), 'polite-reminder' ),
					number_format_i18n( abs( $days ) )
				);
		}

		if ( 0 === $days ) {
			return DocumentType::ESTIMATE === $document->type
				? __( 'today is the last day', 'polite-reminder' )
				: __( 'due today', 'polite-reminder' );
		}

		return sprintf(
			/* translators: %s: a number of days. */
			_n( '%s day left', '%s days left', $days, 'polite-reminder' ),
			number_format_i18n( $days )
		);
	}

	/**
	 * @param array<int, DocumentLine> $lines
	 */
	/**
	 * @param array<int, DocumentLine> $lines
	 * @param array{token: string, nonce: string} $context
	 */
	private function lines( array $lines, string $currency, array $context ): void {
		// Nothing to draw for a client. On the editing screen the empty table
		// is the thing the first line is added to, so it is drawn regardless.
		if ( [] === $lines && null === $this->editor ) {
			return;
		}

		/*
		 * A line that does not count is not on the document unless
		 * something says to draw it: the editing screen always does.
		 */
		if ( null === $this->editor ) {
			$lines = array_values(
				array_filter(
					$lines,
					/**
					 * Filters whether a line is drawn on the client's copy.
					 *
					 * @param bool         $shown Whether it counts towards the total.
					 * @param DocumentLine $line  The line.
					 * @param DocumentPage $page  The page being drawn.
					 */
					fn( DocumentLine $line ): bool => (bool) apply_filters( 'polite_reminder_line_shown', $line->input->counts(), $line, $this )
				)
			);
		}

		$taxed = null !== $this->editor || $this->any_tax( $lines );

		/*
		 * And the tax column likewise. Almost every estimate is written at one
		 * rate throughout, and a dropdown repeating "VAT 20%" down every line
		 * is the widest column on the table saying the same thing four times.
		 * It is drawn out only when the lines actually differ; otherwise one
		 * control under the table sets them all.
		 */
		$mixed_tax = null !== $this->editor && $this->mixed_tax( $lines );

		/*
		 * Wrapped, so a table too wide for a phone scrolls inside its own box
		 * rather than making the whole document slide sideways. Five pixels of
		 * overflow was enough to do that, on the screen most clients open the
		 * link on.
		 */
		echo '<div class="pr-items-wrap">';
		printf( '<table class="pr-items%s">', $mixed_tax ? ' pr-shows-taxes' : '' );

		$this->units = [] !== array_filter( $lines, static fn( DocumentLine $line ): bool => LineInput::PRODUCT === $line->input->kind );

		/*
		 * A section a kind of line, each under a header of its own, in the
		 * order its first line was added (the owner's design, 24 Nov 2026).
		 * One table still, so a column is one column the whole way down.
		 * Numbered as drawn: the editor's fields are named by position, and
		 * the form posts them in the order they are on the page.
		 */
		$at = 0;

		foreach ( self::sections( $lines ) as $kind => $members ) {
			$this->section_head( $kind, $taxed );

			foreach ( $members as $line ) {
				$this->row( $line, $at++, $currency, $taxed, $context );
			}
		}

		echo '</table>';

		if ( null !== $this->editor ) {
			echo wp_kses( $this->editor->line_actions( $mixed_tax, $this->one_rate( $lines ) ), Html::allowed() );
		}

		echo '</div>';
	}

	/**
	 * The lines by kind, a kind where its first line is.
	 *
	 * @param array<int, DocumentLine> $lines
	 * @return array<string, array<int, DocumentLine>>
	 */
	public static function sections( array $lines ): array {
		$sections = [];

		foreach ( $lines as $line ) {
			$sections[ $line->input->kind ][] = $line;
		}

		return $sections;
	}

	/**
	 * The header over a kind's lines: its name, and its columns in its own
	 * words — Price for a product, Hours for labour.
	 *
	 * A tbody, not a thead: a table has one thead, and this is one header a
	 * section. Public so the editor's template for a new section is drawn
	 * by the same code.
	 */
	public function section_head( string $kind, bool $taxed ): void {
		$words = self::section_words()[ $kind ] ?? self::section_words()[ LineInput::TASK ];

		printf( '<tbody class="pr-section-head" data-kind="%s">', esc_attr( $kind ) );

		// The space above it, as a line has: none above the first.
		printf( '<tr class="pr-line-gap pr-section-gap"><td colspan="%d"></td></tr>', (int) $this->columns( $taxed ) );

		echo '<tr class="pr-section-row">';

		/*
		 * Over both the gutter and the description, so the name
		 * starts at the table's edge — level with the Notes and Terms bars
		 * below, which are the same kind of label.
		 */
		printf( '<th class="pr-c-desc" scope="col"%s>', $this->gutter_column() ? ' colspan="2"' : '' );

		if ( null !== $this->editor ) {
			echo wp_kses( $this->editor->section_handle(), Html::allowed() );
		}

		echo esc_html( $words[0] ) . '</th>';

		/*
		 * An expense is one figure. On the client's copy and on paper that
		 * figure is the Amount, so neither Rate nor Qty is headed or filled
		 * in — "Skip hire, 1 × £207.00" says nothing "Skip hire, £207.00"
		 * does not. The editor heads the box it is typed in.
		 */
		if ( LineInput::EXPENSE === $kind && null === $this->editor ) {
			$words[1] = '';
		}

		// Rate before quantity: the price of the thing, then how many of it.
		printf( '<th class="pr-c-num" scope="col">%s</th>', esc_html( $words[1] ) );
		printf( '<th class="pr-c-num pr-c-qty" scope="col">%s</th>', esc_html( $words[2] ) );

		if ( $this->units_column() ) {
			printf( '<th class="pr-c-num pr-c-unit" scope="col">%s</th>', LineInput::PRODUCT === $kind ? esc_html__( 'Unit', 'polite-reminder' ) : '' );
		}

		if ( $taxed ) {
			printf(
				'<th class="pr-c-num%s" scope="col">%s</th>',
				null !== $this->editor ? ' pr-c-tax' : '',
				esc_html__( 'Tax', 'polite-reminder' )
			);
		}

		printf( '<th class="pr-c-num" scope="col">%s</th>', esc_html__( 'Amount', 'polite-reminder' ) );
		echo '</tr></tbody>';
	}

	/**
	 * Each kind's header: its name, what its rate is called, what its
	 * quantity is called.
	 *
	 * @return array<string, array{0: string, 1: string, 2: string}>
	 */
	public static function section_words(): array {
		return [
			LineInput::TASK    => [ __( 'Tasks', 'polite-reminder' ), __( 'Rate', 'polite-reminder' ), __( 'Qty', 'polite-reminder' ) ],
			LineInput::PRODUCT => [ __( 'Products', 'polite-reminder' ), __( 'Price', 'polite-reminder' ), __( 'Qty', 'polite-reminder' ) ],
			LineInput::LABOUR  => [ Region::labour_word(), __( 'Rate', 'polite-reminder' ), __( 'Hours', 'polite-reminder' ) ],
			// One figure, typed as a price in the editor; the client's copy heads neither column (section_head()).
			LineInput::EXPENSE => [ __( 'Expenses', 'polite-reminder' ), __( 'Price', 'polite-reminder' ), '' ],
		];
	}

	/**
	 * Whether there is a Unit column. The editor always has one, hidden
	 * until a line is a product, since a line can become one at any moment.
	 */
	private function units_column(): bool {
		return null !== $this->editor || $this->units;
	}

	/**
	 * Whether the lines are taxed at more than one rate.
	 *
	 * @param DocumentLine[] $lines
	 */
	private function mixed_tax( array $lines ): bool {
		return count( $this->rates( $lines ) ) > 1;
	}

	/**
	 * The rate the whole document is at, when there is only one.
	 *
	 * A document with no lines yet counts as being at the default rate rather
	 * than at no rate: the control under the table has to say something, and
	 * what it says is what the first line will be written at.
	 *
	 * @param DocumentLine[] $lines
	 */
	private function one_rate( array $lines ): string {
		$rates = $this->rates( $lines );

		return 1 === count( $rates ) ? (string) reset( $rates ) : Settings::default_tax_rate();
	}

	/**
	 * The distinct tax rates on the lines.
	 *
	 * @param DocumentLine[] $lines
	 * @return array<int, string>
	 */
	private function rates( array $lines ): array {
		return array_values(
			array_unique(
				array_map(
					fn( DocumentLine $line ): string => $this->tidy_number( $line->input->tax_rate ),
					$lines
				)
			)
		);
	}

	/**
	 * The totals box on its own, for a document as it would stand: what
	 * an add-on redraws when it changes which lines count.
	 *
	 * @param array<int, DocumentLine> $lines
	 */
	public function sums( Document $document, array $lines ): string {
		ob_start();
		$this->totals( $document, $lines, $document->currency );

		return (string) ob_get_clean();
	}

	/**
	 * @param array<int, DocumentLine> $lines
	 */
	private function totals( Document $document, array $lines, string $currency ): void {
		$row = static fn( string $label, int $amount, bool $strong = false, string $class = '' ): array => [
			'label'  => $label,
			'amount' => new Money( $amount, $currency ),
			'strong' => $strong,
			'class'  => $class,
		];

		// After discounts: each line's is a row of its own in the column above.
		$rows = [ 'subtotal' => $row( __( 'Subtotal', 'polite-reminder' ), $document->net_total ) ];

		foreach ( $this->tax_rows( $lines, $currency ) as $at => $tax ) {
			$rows[ 'tax-' . $at ] = [
				'label'  => $tax['label'],
				'amount' => $tax['amount'],
				'strong' => false,
				'class'  => '',
			];
		}

		/*
		 * The total is the bottom line until money has come against it, and
		 * then the balance is. Somebody reading an invoice with money against
		 * it is looking for one figure — what to send — and leaving the full
		 * total as the emphasised one asks them to do the subtraction
		 * themselves and risk sending it twice.
		 */
		$owing = 0 !== $document->paid_total;

		$rows['total'] = $row( __( 'Total', 'polite-reminder' ), $document->gross_total, ! $owing );

		/*
		 * Shown as it moves the balance: money received is a negative against
		 * what is owed, which is how it reads on every statement anybody has
		 * seen. A refund makes the figure positive again, and needs no
		 * separate line to say so.
		 */
		if ( $owing ) {
			$rows['paid'] = $row(
				$document->paid_total < 0
					? __( 'Refunded', 'polite-reminder' )
					: __( 'Paid', 'polite-reminder' ),
				-$document->paid_total,
				false,
				'pr-sum-paid'
			);

			$rows['balance'] = $row( __( 'Balance due', 'polite-reminder' ), $document->balance(), true );
		}

		/**
		 * Filters the rows of a document's totals, on its page, its PDF and
		 * wherever the box is redrawn. Keyed subtotal, tax-N, total, and once
		 * money has come against it paid and balance; the emphasised row is
		 * the one to send. An add-on adds, drops or rewords rows here. The
		 * editor's script has its own way in, filterSums().
		 *
		 * @param array<string, array{label: string, amount: Money, strong: bool, class: string}> $rows     The rows, in order.
		 * @param Document                                                                        $document The document.
		 */
		$rows = (array) apply_filters( 'polite_reminder_document_sums', $rows, $document );

		echo '<div class="pr-sums"><table>';

		foreach ( $rows as $one ) {
			if ( is_array( $one ) && isset( $one['label'] ) && ( $one['amount'] ?? null ) instanceof Money ) {
				$this->sum( (string) $one['label'], $one['amount'], ! empty( $one['strong'] ), (string) ( $one['class'] ?? '' ) );
			}
		}

		echo '</table></div>';
	}

	private function sum( string $label, Money $amount, bool $strong = false, string $class = '' ): void {
		printf(
			'<tr class="%1$s"><th>%2$s</th><td>%3$s</td></tr>',
			esc_attr( trim( ( $strong ? 'pr-sum-total ' : '' ) . $class ) ),
			esc_html( $label ),
			esc_html( $amount->format() )
		);
	}

	/**
	 * Tax, named the way it was charged.
	 *
	 * Grouped by rate rather than shown as one figure, because a document with
	 * standard-rated and zero-rated lines on it has to show which was which —
	 * that is most of what the client's bookkeeper is looking for.
	 *
	 * @param array<int, DocumentLine> $lines
	 * @return array<int, array{label: string, amount: Money}>
	 */
	private function tax_rows( array $lines, string $currency ): array {
		$groups = [];

		foreach ( $lines as $line ) {
			// Tax on a line that does not count is tax on nothing.
			if ( 0 === $line->totals->tax_total || ! $line->input->counts() ) {
				continue;
			}

			$rate = $line->input->tax_rate;
			$name = $line->input->tax_name ?? __( 'Tax', 'polite-reminder' );
			$key  = $name . '|' . $rate;

			$groups[ $key ] ??= [ 'name' => $name, 'rate' => $rate, 'tax' => 0 ];
			$groups[ $key ]['tax'] += $line->totals->tax_total;
		}

		$rows = [];

		foreach ( $groups as $group ) {
			/*
			 * "VAT 20%" is what a lot of people name the rate, and appending
			 * the rate to it gives "VAT 20% 20%". Only state the rate when the
			 * name has not already said it.
			 */
			$label = 1 === preg_match( '/\d/', $group['name'] )
				? $group['name']
				: sprintf( '%1$s %2$s%%', $group['name'], $this->tidy_number( $group['rate'] ) );

			$rows[] = [
				'label'  => $label,
				'amount' => new Money( $group['tax'], $currency ),
			];
		}

		return $rows;
	}

	/**
	 * A section of prose under the figures.
	 *
	 * Empty ones are left out of the client's copy and kept on the editing
	 * screen — a heading with nothing under it is noise to read and the only
	 * place there is to type on the screen that writes it.
	 */
	private function prose( string $field, string $heading, string $html, string $placeholder = '', string $default = '' ): void {
		if ( null === $this->editor && RichText::is_empty( $html ) ) {
			return;
		}

		$resettable = null !== $this->editor && '' !== $default;

		printf(
			'<section class="pr-prose pr-prose-%1$s"%2$s>',
			esc_attr( $field ),
			// wording.js finds the box and the way back to the default inside this.
			$resettable ? ' data-pr-wording="' . esc_attr( $field ) . '"' : ''
		);
		printf( '<h2>%s</h2>', esc_html( $heading ) );

		if ( null !== $this->editor ) {
			echo wp_kses( $this->editor->prose( $field, $html, $placeholder, $default ), Html::allowed() );

			/*
			 * The way back to the site's wording, which was in the Notes and
			 * Terms panels under the document until they went (D7). The
			 * default itself is shown greyed in the empty box, so the state
			 * needs no sentence; this is only the button.
			 */
			if ( $resettable ) {
				printf(
					'<p class="pr-wording-act"><button type="button" class="button-link pr-wording-reset" data-pr-wording-reset%1$s>%2$s</button></p>',
					RichText::is_empty( $html ) ? ' hidden' : '',
					esc_html__( 'Use the default', 'polite-reminder' )
				);
			}
		} else {
			echo wp_kses( RichText::flow( $html ), RichText::allowed() );
		}

		echo '</section>';
	}

	private function payment_details( Document $document ): void {
		$details = Settings::payment_details();

		if ( RichText::is_empty( $details ) ) {
			return;
		}

		// Nor anything else that is not a bill, whatever the setting: where to send money has no place on it.
		if ( DocumentType::ESTIMATE !== $document->type && ! DocumentType::is_bill( $document->type ) ) {
			return;
		}

		// Nobody pays an estimate. Bank details in front of somebody who has
		// not agreed to anything yet are noise at best.
		// Every kind of bill carries them, as an invoice does.
		if ( 'both' !== Settings::payment_details_on() && ! DocumentType::is_bill( $document->type ) ) {
			return;
		}

		// Nor somebody who has paid: a sort code under "Paid in full" invites a second payment.
		if ( null === $this->editor && DocumentStatus::PAID === $document->display_status() ) {
			return;
		}

		echo '<section class="pr-pay">';
		printf( '<h2>%s</h2>', esc_html__( 'Payment details', 'polite-reminder' ) );
		echo wp_kses( RichText::flow( $details ), RichText::allowed() );
		echo '</section>';
	}

	/**
	 * Whether pressing Accept here is going to move somebody somewhere else.
	 *
	 * Only then is there a handover to cover. An estimate that stays put after
	 * being accepted already shows its answer in place, and interrupting that
	 * with a full-screen wait would be ceremony over nothing.
	 */
	private function hands_over( Document $document, bool $open ): bool {
		if ( $this->printing || null !== $this->editor || ! $open ) {
			return false;
		}

		if ( DocumentType::ESTIMATE !== $document->type || ! $document->accept_redirect ) {
			return false;
		}

		return null !== AcceptAction::raises( AcceptAction::resolve( $document->accept_action ) );
	}

	/**
	 * Hold the moment between pressing Accept and landing on the invoice.
	 *
	 * The server answers this in a few tens of milliseconds, which sounds like
	 * a good thing and reads as a glitch: the page somebody was deciding on is
	 * gone before they have registered pressing anything, replaced by a
	 * different document. The complaint was that it was too quick, twice, and
	 * it is right.
	 *
	 * So the wait is put where a wait belongs — on the press, in front of
	 * something that says what is happening — rather than on the arrival,
	 * where it would be a page that loads slowly for no visible reason. The
	 * form is held for a beat while a panel confirms the acceptance, and only
	 * then submitted.
	 *
	 * Deliberately not on a timer the server controls: no meta refresh, no
	 * interstitial URL. Both put a page in the history that forwards on sight,
	 * and the back button out of the invoice then bounces straight back to it.
	 *
	 * A browser running no script submits immediately, exactly as before. The
	 * pause is an embellishment on a working flow, never a step in it.
	 */
	private function handover_script(): string {
		$words = wp_json_encode(
			[
				'said' => sprintf(
					/* translators: %s: what the business calls an estimate, lowercase. */
					__( 'Your %s is accepted', 'polite-reminder' ),
					Words::lower()
				),
				'next' => __( 'Bringing up your invoice…', 'polite-reminder' ),
			]
		);

		return '( function () {
	var form = document.querySelector( \'.pr-confirm-yes\' );

	if ( ! form ) {
		return;
	}

	var words = ' . $words . ';
	var going = false;

	/*
	 * Long enough to register as a moment rather than a flicker. A bar counts
	 * it out, because two seconds of a static message is a page somebody
	 * starts to suspect, and two seconds of something visibly finishing is a
	 * page they wait for.
	 */
	var wait = 2200;

	/*
	 * On the document, not the form, so it hears the submit after every
	 * check on the form itself has had its say: listening on the form, it ran
	 * before the signature\'s check and submitted anyway once the bar had
	 * filled, signature or no (review A11, 26 Nov 2026).
	 */
	document.addEventListener( \'submit\', function ( event ) {
		if ( event.target !== form || ( event.defaultPrevented && ! going ) ) {
			return;
		}

		// A second press while the veil is up must not start a second submit.
		if ( going ) {
			event.preventDefault();

			return;
		}

		going = true;
		event.preventDefault();

		var veil = document.createElement( \'div\' );

		veil.className = \'pr-going\';
		veil.setAttribute( \'role\', \'status\' );

		var inner = document.createElement( \'div\' );

		inner.className = \'pr-going-in\';

		var tick = document.createElement( \'span\' );

		tick.className = \'pr-going-tick\';
		tick.setAttribute( \'aria-hidden\', \'true\' );
		tick.textContent = \'\\u2713\';

		var said = document.createElement( \'p\' );

		said.className = \'pr-going-said\';
		said.textContent = words.said;

		var next = document.createElement( \'p\' );

		next.className = \'pr-going-next\';
		next.textContent = words.next;

		var bar = document.createElement( \'span\' );

		bar.className = \'pr-going-bar\';
		bar.setAttribute( \'aria-hidden\', \'true\' );

		var fill = document.createElement( \'i\' );

		// Set here rather than in the stylesheet so the bar and the wait cannot
		// drift apart: one number, and the other follows it.
		fill.style.animationDuration = wait + \'ms\';
		bar.appendChild( fill );

		inner.appendChild( tick );
		inner.appendChild( said );
		inner.appendChild( next );
		inner.appendChild( bar );
		veil.appendChild( inner );
		document.body.appendChild( veil );
		document.body.classList.add( \'pr-going-on\' );

		// A plain form.submit(), which does not fire this handler again.
		window.setTimeout( function () {
			form.submit();
		}, wait );
	} );
}() );';
	}

	/**
	 * The decision, again, where the reading ends.
	 *
	 * The bar at the top is for somebody who has already made their mind up.
	 * Anybody reading the thing properly finishes at the terms, and having to
	 * scroll back to the top to say yes is a step between wanting to accept
	 * and accepting.
	 *
	 * @param array{token: string, nonce: string} $context
	 */
	private function closing( Document $document, bool $open, array $context ): void {
		if ( ! $open ) {
			return;
		}

		$here = PublicLink::url( $document->type, $context['token'] );

		echo '<section class="pr-close">';
		printf(
			'<p class="pr-close-ask">%s</p>',
			/* translators: %s: what the business calls an estimate, lower case. */
			esc_html( sprintf( __( 'Accept this %s?', 'polite-reminder' ), Words::in_sentence( self::noun( $document ) ) ) )
		);
		printf(
			'<p class="pr-close-note">%s</p>',
			esc_html__( 'Nothing is charged on acceptance.', 'polite-reminder' )
		);

		echo '<div class="pr-close-acts">';
		printf(
			'<a class="pr-btn pr-btn-no" href="%1$s" data-pr-ask="decline">%2$s</a>',
			esc_url( add_query_arg( 'confirm', 'decline', $here ) . '#pr-confirm' ),
			esc_html__( 'Decline', 'polite-reminder' )
		);
		printf(
			'<a class="pr-btn pr-btn-accept" href="%1$s" data-pr-ask="accept">%2$s</a>',
			esc_url( add_query_arg( 'confirm', 'accept', $here ) . '#pr-confirm' ),
			esc_html__( 'Accept', 'polite-reminder' )
		);
		echo '</div></section>';
	}

	/**
	 * @param array{token: string, nonce: string} $context
	 */
	private function colophon( Document $document, array $context ): void {
		$registration = Settings::business_registration();
		$email        = Settings::business_email();
		$phone        = Settings::business_phone();
		$website      = Settings::business_website();

		echo '<footer class="pr-foot">';

		if ( '' !== $registration ) {
			printf( '<p class="pr-foot-legal">%s</p>', esc_html( $registration ) );
		}

		echo '<p class="pr-foot-contact">';

		if ( '' !== $website ) {
			printf( '<a href="%1$s">%2$s</a>', esc_url( $website ), esc_html( (string) wp_parse_url( $website, PHP_URL_HOST ) ?: $website ) );
		}

		if ( '' !== $email ) {
			printf( '<a href="%1$s">%2$s</a>', esc_url( 'mailto:' . $email ), esc_html( $email ) );
		}

		if ( '' !== $phone ) {
			printf( '<span>%s</span>', esc_html( $phone ) );
		}

		echo '</p>';

		/*
		 * Print only. Once this is a PDF in somebody's downloads the bar is
		 * gone and so is every way back to the live page — where the thing can
		 * actually be accepted, and where it is up to date.
		 */
		$here = PublicLink::url( $document->type, $context['token'] );

		if ( '' !== $here ) {
			printf(
				'<p class="pr-foot-url">%1$s <span>%2$s</span></p>',
				esc_html__( 'View online:', 'polite-reminder' ),
				esc_html( $here )
			);
		}

		echo '</footer>';
	}

	/* ---------------------------------------------------------------------
	 * Small things
	 * ------------------------------------------------------------------ */

	/**
	 * Whether the client is being asked to decide anything.
	 *
	 * Only an estimate asks. An invoice is not a question — there is nothing
	 * on it to accept or decline, and offering the two buttons would be
	 * offering to negotiate a debt.
	 */
	private function is_open( Document $document ): bool {
		return DocumentType::ESTIMATE === $document->type
			&& DocumentStatus::PENDING === $document->status
			&& ! $document->is_expired()
			&& ! $document->is_scheduled();
	}

	/**
	 * What this document is called.
	 *
	 * An estimate asks the settings, because what to call it is a setting: a
	 * yard sends quotations and an agency sends proposals, and the whole
	 * document follows that word. An invoice is an invoice — nobody has a
	 * house word for it, and a client reading one needs to know it is a bill.
	 */
	/**
	 * The date a document is answered by, and what to call it.
	 *
	 * An estimate is good until a day; an invoice is owed by one. Two facts,
	 * two columns, and calling either of them by the other's name would be
	 * telling the client something nobody promised.
	 */
	private function deadline_field( Document $document ): string {
		return DocumentType::ESTIMATE === $document->type ? 'valid_until' : 'due_date';
	}

	private function deadline_label( Document $document ): string {
		return DocumentType::ESTIMATE === $document->type
			? __( 'Valid until', 'polite-reminder' )
			: __( 'Due', 'polite-reminder' );
	}

	public static function noun( Document $document ): string {
		return DocumentType::ESTIMATE === $document->type
			? Settings::estimate_noun()
			: DocumentType::label( $document->type );
	}

	/**
	 * What to call the money on this document.
	 *
	 * Any kind of bill's number and total are an invoice's number and total. The
	 * heading at the top of the sheet is what says which document it is; these
	 * are about what is owed, and that does not change when the heading does.
	 */

	/**
	 * Opening and closing by sliding, not by appearing — shared by the
	 * accept and decline questions and any panel an add-on folds, so the page has one
	 * movement. Shown in one frame, a panel landed at full height and the
	 * whole document below it jumped down at once, which read as the page
	 * breaking rather than as something opening.
	 *
	 * Height alone is not enough: collapsed, a panel's own padding and border
	 * would still stand there as a strip, so they collapse with it. Nothing
	 * moves for somebody who has asked their device for less motion.
	 *
	 * Returned as the inside of an IIFE, so each script carries its own copy
	 * and neither leaves anything on the page's global scope.
	 */
	public static function slide_js(): string {
		return <<<'JS'
				var still = window.matchMedia && window.matchMedia( '(prefers-reduced-motion: reduce)' ).matches;
				var KEYS  = [ 'height', 'paddingTop', 'paddingBottom', 'marginBottom', 'borderTopWidth', 'borderBottomWidth', 'opacity' ];

				function slide( panel, show ) {
					var mine = ( panel.prTurn || 0 ) + 1;

					panel.prTurn = mine;
					panel.hidden = false;

					if ( still ) {
						panel.hidden = ! show;

						return;
					}

					// Measured before anything is set, so this is the panel at rest.
					var looks = window.getComputedStyle( panel );
					var open  = {
						height: panel.offsetHeight + 'px',
						paddingTop: looks.paddingTop,
						paddingBottom: looks.paddingBottom,
						marginBottom: looks.marginBottom,
						borderTopWidth: looks.borderTopWidth,
						borderBottomWidth: looks.borderBottomWidth,
						opacity: '1'
					};
					var shut  = {
						height: '0px',
						paddingTop: '0px',
						paddingBottom: '0px',
						marginBottom: '0px',
						borderTopWidth: '0px',
						borderBottomWidth: '0px',
						opacity: '0'
					};
					var from  = show ? shut : open;
					var to    = show ? open : shut;
					var i;

					panel.style.overflow   = 'hidden';
					panel.style.transition = 'none';

					for ( i = 0; i < KEYS.length; i++ ) {
						panel.style[ KEYS[ i ] ] = from[ KEYS[ i ] ];
					}

					void panel.offsetHeight;

					panel.style.transition = 'height 280ms ease, padding 280ms ease, margin 280ms ease, border-width 280ms ease, opacity 220ms ease';

					for ( i = 0; i < KEYS.length; i++ ) {
						panel.style[ KEYS[ i ] ] = to[ KEYS[ i ] ];
					}

					function settle() {
						if ( mine !== panel.prTurn ) {
							return;
						}

						panel.removeEventListener( 'transitionend', ended );

						for ( i = 0; i < KEYS.length; i++ ) {
							panel.style[ KEYS[ i ] ] = '';
						}

						panel.style.overflow   = '';
						panel.style.transition = '';
						panel.hidden           = ! show;
					}

					function ended( event ) {
						if ( event.target === panel && 'height' === event.propertyName ) {
							settle();
						}
					}

					panel.addEventListener( 'transitionend', ended );

					// In case the transition never reports back — a tab in the
					// background, or a height that did not change.
					window.setTimeout( settle, 400 );
				}

		JS;
	}

	/**
	 * Accept and Decline, answered in place.
	 *
	 * The buttons on the bar and at the foot slide the question asked for
	 * open above the document, and close the other one if it is open. Cancel
	 * empties the fields and slides it shut. The buttons are still links to
	 * ?confirm=, so without this script they load the page with the question
	 * drawn open, as they always did.
	 *
	 * Focus lands on the name field rather than the button that commits:
	 * opening a question one keystroke from answering it is not asking.
	 */
	public function ask_script(): string {
		return '(function () {' . self::slide_js() . <<<'JS'
				var panels = {
					accept: document.querySelector( '[data-pr-question="accept"]' ),
					decline: document.querySelector( '[data-pr-question="decline"]' )
				};

				/*
				 * Each Accept or Decline says whether its question is open, and
				 * Cancel puts the keyboard back on the one that opened it rather
				 * than leaving it on a field that has just slid away.
				 */
				function triggers( key ) {
					return document.querySelectorAll( '[data-pr-ask="' + key + '"]' );
				}

				function expanded( key, open ) {
					Array.prototype.forEach.call( triggers( key ), function ( trigger ) {
						trigger.setAttribute( 'aria-expanded', open ? 'true' : 'false' );
					} );
				}

				// After the page is read: the buttons at the foot come after this script.
				function mark() {
					Object.keys( panels ).forEach( function ( key ) {
						if ( panels[ key ] ) {
							Array.prototype.forEach.call( triggers( key ), function ( trigger ) {
								trigger.setAttribute( 'aria-controls', panels[ key ].id );
							} );
							expanded( key, ! panels[ key ].hidden );
						}
					} );
				}

				if ( 'loading' === document.readyState ) {
					document.addEventListener( 'DOMContentLoaded', mark );
				} else {
					mark();
				}

				function empty( panel ) {
					Array.prototype.forEach.call( panel.querySelectorAll( 'input:not([type=hidden]), textarea' ), function ( field ) {
						field.value = '';
					} );
				}

				document.addEventListener( 'click', function ( event ) {
					var ask = event.target.closest ? event.target.closest( '[data-pr-ask]' ) : null;

					if ( ask ) {
						var want = panels[ ask.getAttribute( 'data-pr-ask' ) ];

						if ( ! want ) {
							return;
						}

						event.preventDefault();

						Object.keys( panels ).forEach( function ( key ) {
							var other = panels[ key ];

							if ( other && other !== want && ! other.hidden ) {
								empty( other );
								slide( other, false );
								expanded( key, false );
							}
						} );

						if ( want.hidden ) {
							slide( want, true );
						}

						want.prOpener = ask;
						expanded( ask.getAttribute( 'data-pr-ask' ), true );

						( want.closest( '.pr-desk' ) || want ).scrollIntoView( { block: 'start', behavior: 'smooth' } );

						var name = want.querySelector( 'input[name="pr_name"]' );

						if ( name ) {
							name.focus( { preventScroll: true } );
						}

						return;
					}

					var off = event.target.closest ? event.target.closest( '[data-pr-ask-close]' ) : null;
					var shut = off ? off.closest( '[data-pr-question]' ) : null;

					if ( ! shut ) {
						return;
					}

					event.preventDefault();
					empty( shut );
					slide( shut, false );
					expanded( shut.getAttribute( 'data-pr-question' ), false );

					var shown = function ( el ) {
						return !! el && el.getClientRects().length > 0;
					};
					var back  = shown( shut.prOpener ) ? shut.prOpener : Array.prototype.filter.call( triggers( shut.getAttribute( 'data-pr-question' ) ), shown )[ 0 ];

					if ( back ) {
						back.focus();
					}
				} );
			}());
			JS;
	}

	/**
	 * What is to be paid now: the balance, or less where an add-on asks
	 * for part of it first.
	 *
	 * The same figure the sums emphasise, because an add-on's button that
	 * charges something other than the emphasised figure on the document is
	 * a button nobody should press.
	 */
	public static function payable_amount( Document $document ): int {
		$balance = $document->balance();

		/**
		 * Filters how much of a bill is to be paid now. Never more than
		 * the balance, nor less than nothing.
		 *
		 * @param int      $amount   In minor units; the balance unless filtered.
		 * @param Document $document The document.
		 */
		$amount = (int) apply_filters( 'polite_reminder_payable_amount', $balance, $document );

		return max( 0, min( $amount, $balance ) );
	}

	/**
	 * What the browser tab says: the number, and what the job is.
	 *
	 * A row of tabs all reading "Invoice" tells somebody with three documents
	 * open nothing about which is which, and the type is on the sheet in type
	 * large enough to read. The number identifies it and the subject says what
	 * it is for, which is how anybody refers to one out loud.
	 */
	public static function tab_title( Document $document ): string {
		$subject = trim( (string) ( $document->subject ?? '' ) );
		$number  = $document->display_number();

		return '' === $subject
			? $number
			/* translators: 1: the document number, 2: what the document is for. */
			: sprintf( _x( '%1$s – %2$s', 'document number and subject', 'polite-reminder' ), $number, $subject );
	}

	public function money_noun( Document $document ): string {
		if ( DocumentType::ESTIMATE === $document->type ) {
			return Settings::estimate_noun();
		}

		// Every kind of bill is numbered as an invoice; anything else has a number, and a word, of its own.
		return DocumentType::label( DocumentType::is_bill( $document->type ) ? DocumentType::INVOICE : $document->type );
	}

	private function date( ?string $date ): string {
		if ( null === $date || '' === $date ) {
			return '';
		}

		return Dates::written( $date );
	}

	/**
	 * How many columns the table has.
	 *
	 * The gutter, description, rate, quantity and amount always, and tax when
	 * the document has any. Counted rather than written out, because it is a
	 * colspan in two places and the two used to be kept in step by hand.
	 */
	/**
	 * Whether the table has a column to the left of the description.
	 *
	 * On the editing screen it holds the line number and the drag handle,
	 * so it is always there while a document is edited; on the copy the
	 * client reads, only where line_gutter() says. Paper never has it:
	 * nothing on a printed page is clickable.
	 */
	private function gutter_column(): bool {
		return ! $this->printing && ( $this->gutter || null !== $this->editor );
	}

	/**
	 * The row for a line's discount, under the line and inside its box.
	 *
	 * In the editor: the figure under the description and what it takes off
	 * under the amount, hidden until the line has one (its ⋯ menu shows it).
	 * On the client's copy and the PDF, only where there is one: "10%
	 * discount" — said in the terms it was given in, since a client given
	 * ten percent wants to see ten percent — and what it took off, below
	 * nought, in the Amount column.
	 *
	 * A cell for every column the line has, so the box's edges and the
	 * columns' widths are the line's own.
	 */
	private function discount_row( DocumentLine $line, int $index, string $currency, bool $taxed ): void {
		$editor = $this->editor;
		$input  = $line->input;

		if ( null === $editor && 0 === $line->totals->discount_total ) {
			return;
		}

		if ( null !== $editor ) {
			printf( '<tr class="pr-discount-row"%s>', $editor->has_discount( $input ) ? '' : ' hidden' );
		} else {
			echo '<tr class="pr-discount-row">';
		}

		if ( $this->gutter_column() ) {
			echo '<td class="pr-c-note"></td>';
		}

		if ( null !== $editor ) {
			echo '<td class="pr-c-desc">' . wp_kses( $editor->discount( $index, $input ), Html::allowed() ) . '</td>';
		} else {
			printf(
				'<td class="pr-c-desc"><span class="pr-discount-name">%s</span></td>',
				esc_html(
					$input->has_percentage_discount()
						/* translators: %s: percentage */
						? sprintf( __( '%s%% discount', 'polite-reminder' ), $this->tidy_number( $input->discount_percent ) )
						: __( 'Discount', 'polite-reminder' )
				)
			);
		}

		echo '<td class="pr-c-num pr-c-rate"></td><td class="pr-c-num pr-c-qty"></td>';

		if ( $this->units_column() ) {
			echo '<td class="pr-c-num pr-c-unit"></td>';
		}

		if ( $taxed ) {
			printf( '<td class="pr-c-num pr-c-pct%s"></td>', null !== $editor ? ' pr-c-tax' : '' );
		}

		if ( null !== $editor ) {
			echo '<td class="pr-c-num pr-c-amount">' . wp_kses( $editor->discount_amount(), Html::allowed() ) . '</td></tr>';
		} else {
			printf(
				'<td class="pr-c-num pr-c-amount">%s</td></tr>',
				esc_html( ( new Money( -$line->totals->discount_total, $currency ) )->format() )
			);
		}
	}

	private function columns( bool $taxed ): int {
		return ( $this->gutter_column() ? 5 : 4 ) + ( $taxed ? 1 : 0 ) + ( $this->units_column() ? 1 : 0 );
	}

	/**
	 * Trailing zeros off a decimal typed by hand.
	 *
	 * "2.000" is a quantity of two, and printing it as typed makes a document
	 * look like it was generated by something that did not care.
	 */
	private function tidy_number( string $value ): string {
		return Decimal::tidy( $value );
	}

	/**
	 * One line, and whatever an add-on hangs under it.
	 *
	 * Public so the editor can render a blank one into its "add a line"
	 * template through exactly the same code the table uses — a second copy of
	 * this markup is how the two screens came apart last time.
	 *
	 * @param array{token?: string, nonce?: string} $context
	 */
	public function row( DocumentLine $line, int $index, string $currency, bool $taxed, array $context = [] ): void {
		$context = array_merge( [ 'token' => '', 'nonce' => '' ], $context );

		$input = $line->input;
		$uid   = (string) $input->uid;

		/*
		 * A tbody per line, holding the gap above it, the line itself, and the
		 * rows an add-on hangs under it. A table may have as many as it likes,
		 * and this makes a line one element — which is what adding, removing
		 * and dragging one all need it to be. Three rows loose in a shared
		 * tbody are three things to keep in step, and the editor got them out
		 * of step the first time it moved one.
		 */
		// The kind as a class, so the editor can show a product's fields on a
		// product and the column of units only where a line has one.
		/**
		 * Fires before a line: where an add-on draws a row of its own above
		 * it.
		 *
		 * @param DocumentLine $line    The line about to be drawn.
		 * @param DocumentPage $page    The page being drawn.
		 * @param int          $columns How many columns the table has.
		 */
		do_action( 'polite_reminder_line_before', $line, $this, $this->columns( $taxed ) );

		printf(
			'<tbody class="pr-line pr-kind-%1$s%2$s">',
			esc_attr( $input->kind ),
			/**
			 * Filters extra classes on a line, each with its leading space.
			 *
			 * @param string       $classes
			 * @param DocumentLine $line
			 * @param DocumentPage $page
			 */
			esc_attr( (string) apply_filters( 'polite_reminder_line_classes', '', $line, $this ) )
		);

		/*
		 * The gap above the line. border-spacing would be simpler and is
		 * wrong: it spaces every pair of rows, including a line and the rows
		 * under it, which puts a white channel between the two things that
		 * most need to look joined.
		 */
		printf( '<tr class="pr-line-gap"><td colspan="%d"></td></tr>', (int) $this->columns( $taxed ) );

		/**
		 * Fires inside a line, above its figures: where an add-on draws rows
		 * of its own. Rows here move with the line.
		 *
		 * @param DocumentLine $line    The line.
		 * @param DocumentPage $page    The page being drawn.
		 * @param int          $columns How many columns the table has.
		 */
		do_action( 'polite_reminder_line_top', $line, $this, $this->columns( $taxed ) );

		// Every line where the document has a gutter — not only the lines with
		// something in it. Except on paper, which has none.
		/*
		 * The line says it has a discount row under it, for the paper: the
		 * PDF engine has no :has(), and the two rows are drawn as one box.
		 */
		printf(
			'<tr class="%s%s">',
			$this->printing || ! $this->gutter ? 'pr-row' : 'pr-has-gutter',
			null === $this->editor && 0 !== $line->totals->discount_total ? ' pr-has-discount' : ''
		);

		if ( $this->gutter_column() ) {
			echo '<td class="pr-c-note">';

			/*
			 * The gutter reads top to bottom: what an add-on puts there,
			 * which line it is, and the handle to move it. Wrapped so the three
			 * can be spread down the height of the line rather than stacked at the
			 * top of it — a table cell will not do that on its own.
			 */
			if ( null !== $this->editor ) {
				echo '<span class="pr-gutter">';
			}

			/*
			 * What goes at the head of the line, where the document has a
			 * gutter at all. The cell stays either way on the editing screen:
			 * it also holds the line number and the drag handle.
			 */
			if ( $this->gutter ) {
				/**
				 * Filters what is drawn at the head of a line, in its gutter.
				 *
				 * @param string       $html What to draw.
				 * @param string       $uid  The line.
				 * @param DocumentPage $page The page being drawn.
				 */
				echo wp_kses( (string) apply_filters( 'polite_reminder_line_gutter_content', '', $uid, $this ), Html::allowed() );
			}

			if ( null !== $this->editor ) {
				echo wp_kses( $this->editor->gutter( $index, $input ), Html::allowed() );
				echo '</span>';
			}

			echo '</td>';
		}

		echo '<td class="pr-c-desc">';

		if ( null !== $this->editor ) {
			echo wp_kses( $this->editor->description( $index, $input ), Html::allowed() );
		} else {
			/**
			 * Filters a line's description on the client's copy: where an
			 * add-on puts a control of its own beside it.
			 *
			 * @param string       $html The description, cleaned.
			 * @param DocumentLine $line The line.
			 * @param DocumentPage $page The page being drawn.
			 */
			echo wp_kses( (string) apply_filters( 'polite_reminder_line_description', RichText::clean( $input->description ), $line, $this ), Html::allowed() );
		}

		echo '</td>';
		/*
		 * Through Decimal, not (float) — everything else in this plugin
		 * counts money in exact minor units, and a rate printed by a
		 * different route is a rate that eventually disagrees with the
		 * amount beside it by a penny.
		 */
		// Each figure named, so a phone can set the line out as a sentence (D34).
		printf(
			'<td class="pr-c-num pr-c-rate">%s</td>',
			null !== $this->editor
				? wp_kses( $this->editor->rate( $index, $input ), Html::allowed() )
				// An expense's one figure is its Amount: nothing here.
				: ( LineInput::EXPENSE === $input->kind ? '' : esc_html( ( new Money( Decimal::to_minor( $input->unit_rate, Money::exponent( $currency ) ), $currency ) )->format() ) )
		);
		/*
		 * Centred, unlike the money either side of it. A quantity is a count,
		 * usually one or two characters, and right-aligned it sat hard against
		 * the far edge of a column headed by a word twice its width — the 1
		 * ended up under the Y of QTY. Nothing here needs decimal points to
		 * line up: the figures that do are the rate and the amount.
		 */
		printf(
			'<td class="pr-c-num pr-c-qty">%s</td>',
			null !== $this->editor
				? wp_kses( $this->editor->quantity( $index, $input ), Html::allowed() )
				/**
				 * Filters a line's quantity on the client's copy, for an add-on
				 * that draws it another way.
				 *
				 * @param string       $html The quantity, escaped.
				 * @param DocumentLine $line The line.
				 * @param DocumentPage $page The page being drawn.
				 */
				: wp_kses( (string) apply_filters( 'polite_reminder_line_quantity', LineInput::EXPENSE === $input->kind ? '' : esc_html( $this->tidy_number( $input->quantity ) ), $line, $this ), Html::allowed() )
		);

		// What a product is counted in; the header says Hours for labour.
		if ( $this->units_column() ) {
			printf(
				'<td class="pr-c-num pr-c-unit">%s</td>',
				null !== $this->editor
					? wp_kses( $this->editor->unit( $index, $input ), Html::allowed() )
					: esc_html( LineInput::PRODUCT === $input->kind ? (string) $input->unit : '' )
			);
		}

		if ( $taxed ) {
			printf(
				'<td class="pr-c-num pr-c-pct%s">%s</td>',
				null !== $this->editor ? ' pr-c-tax' : '',
				null !== $this->editor
					? wp_kses( $this->editor->tax( $index, $input ), Html::allowed() )
					: esc_html( '0' === $input->tax_rate ? '—' : $this->tidy_number( $input->tax_rate ) . '%' )
			);
		}

		/*
		 * The amount before any discount on the line. The discount is a row
		 * of its own under it, below nought, so the column — the line and
		 * what came off it — adds up to the Subtotal underneath, which is
		 * after discounts. Net here with the discount said again in words
		 * left a column that did not sum to its own subtotal; the line
		 * before discount with a Discount row in the totals as well said the
		 * same ten pounds twice.
		 */
		printf(
			'<td class="pr-c-num pr-c-amount">%s</td>',
			null !== $this->editor
				? wp_kses( $this->editor->amount(), Html::allowed() )
				: esc_html( ( new Money( $line->totals->subtotal, $currency ) )->format() )
		);
		echo '</tr>';

		$this->discount_row( $line, $index, $currency, $taxed );

		if ( ! $this->printing ) {
			/**
			 * Filters rows drawn under a line, inside its box: whole table
			 * rows, each spanning the table's columns. Not on paper.
			 *
			 * @param string                              $html    The rows.
			 * @param string                              $uid     The line.
			 * @param int                                 $index   Its position in the form, on the editing screen.
			 * @param array{token: string, nonce: string} $context The public link's token and the page's nonce.
			 * @param DocumentPage                        $page    The page being drawn.
			 * @param int                                 $columns How many columns the table has.
			 */
			echo wp_kses( (string) apply_filters( 'polite_reminder_line_rows_after', '', $uid, $index, $context, $this, (int) $this->columns( $taxed ) ), Html::allowed() );
		}

		/**
		 * Fires inside a line, under everything else in it: where an add-on
		 * draws rows of its own.
		 *
		 * @param DocumentLine $line    The line.
		 * @param DocumentPage $page    The page being drawn.
		 * @param int          $columns How many columns the table has.
		 */
		do_action( 'polite_reminder_line_bottom', $line, $this, $this->columns( $taxed ) );

		echo '</tbody>';
	}

	/**
	 * @param array<int, DocumentLine> $lines
	 */
	private function any_tax( array $lines ): bool {
		foreach ( $lines as $line ) {
			if ( 0 !== $line->totals->tax_total ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * The whole accent palette, worked out from the one colour that was set.
	 *
	 * Emitted after the stylesheet so it overrides the defaults in it, and as
	 * custom properties so one declaration reaches the letterhead edge, the
	 * total band, both Accept buttons, the links and the focus rings.
	 *
	 * The ink is measured, not assumed. White on a mid-yellow brand is
	 * unreadable, and it is precisely the case somebody picking a colour will
	 * not think to check.
	 */
	private function palette(): string {
		$accent = Settings::accent_colour();

		$values = [
			'--doc-accent'         => $accent,
			'--doc-accent-lift'    => Colour::mix( $accent, '#ffffff', 0.15 ),
			/*
			 * Lightened in HSL, not mixed into white. Mixing keeps the hue and
			 * loses the saturation, so a navy "pale blue" panel comes out a
			 * neutral grey — which is what it was doing.
			 */
			'--doc-accent-soft'    => Colour::at_lightness( $accent, 0.94 ),
			'--doc-accent-edge'    => Colour::at_lightness( $accent, 0.82 ),
			'--doc-accent-ink'     => Colour::readable_on( $accent, '#ffffff' ),
			/*
			 * Neutral, with none of the brand in it. Carrying a fifth of the
			 * accent gave a near-black with a colour cast, which beside a
			 * white sheet reads as a colour that could not decide what it was.
			 * The chrome is a frame; the brand belongs on the document.
			 */
			'--doc-chrome'         => '#22262d',
			'--doc-on-accent'      => Colour::readable_ink( $accent ),
			'--doc-on-accent-soft' => Colour::mix(
				Colour::readable_ink( $accent ),
				$accent,
				0.28
			),
			'--doc-font'           => Settings::font_stack(),
		];

		/*
		 * The other colours, only where one was chosen: the stylesheet's
		 * own defaults stand otherwise. Each brings the tints the page
		 * derives from it, worked out here as the accent's are.
		 */
		$button = Settings::colour( 'button' );

		if ( '' !== $button ) {
			$values['--doc-button']      = $button;
			$values['--doc-button-lift'] = Colour::mix( $button, '#ffffff', 0.15 );
			$values['--doc-on-button']   = Colour::readable_ink( $button );
		}

		// The PDF and Edit buttons, outlined on the dark bar: the colour, and it faded into the bar.
		$tool = Settings::colour( 'tool' );

		if ( '' !== $tool ) {
			$values['--doc-tool']      = $tool;
			$values['--doc-tool-edge'] = Colour::mix( $tool, '#22262d', 0.5 );
			$values['--doc-tool-soft'] = Colour::mix( $tool, '#22262d', 0.86 );
		}

		foreach ( [ 'yes', 'no', 'warn' ] as $state ) {
			$colour = Settings::colour( $state );

			if ( '' !== $colour ) {
				$values[ '--doc-' . $state ]           = $colour;
				$values[ '--doc-' . $state . '-soft' ] = Colour::at_lightness( $colour, 0.95 );
				$values[ '--doc-' . $state . '-line' ] = Colour::at_lightness( $colour, 0.86 );
				$values[ '--doc-' . $state . '-edge' ] = Colour::at_lightness( $colour, 0.82 );
			}
		}

		// Pending is only ever the pale strip across the top of the sheet.
		$open = Settings::colour( 'open' );

		if ( '' !== $open ) {
			$values['--doc-open-line'] = Colour::at_lightness( $open, 0.86 );
		}

		foreach ( Settings::font_places() as $place => $label ) {
			$font = Settings::font_for( $place );

			if ( '' !== $font ) {
				$values[ '--doc-font-' . $place ] = Settings::fonts()[ $font ]['stack'];
			}
		}

		/**
		 * Filters the document's custom properties: where an add-on that
		 * adds a colour place puts what the page derives from it.
		 *
		 * @param array<string, string> $values Value keyed by property name.
		 */
		$values = (array) apply_filters( 'polite_reminder_document_palette', $values );

		$css = '';

		foreach ( $values as $name => $value ) {
			$name = (string) $name;

			if ( 1 !== preg_match( '/^--doc-[a-z0-9-]+$/', $name ) ) {
				continue;
			}

			$css .= $name . ':' . preg_replace( '/[;{}<>]/', '', (string) $value ) . ';';
		}

		/*
		 * The page is set on the body, where a template sets its own, so
		 * that a chosen colour beats the template's rather than being
		 * shadowed by it.
		 */
		$body = '';
		$page = Settings::colour( 'page' );

		if ( '' !== $page ) {
			$body .= '--doc-page:' . $page . ';--doc-page-glow:' . Colour::mix( $page, '#ffffff', 0.5 ) . ';';
		}

		return ':root{' . $css . '}' . ( '' === $body ? '' : 'body.pr-page{' . $body . '}' );
	}

	/**
	 * The whole document as one standalone page, for a renderer to turn into
	 * a PDF.
	 *
	 * Returned rather than echoed, because nothing is being served: the caller
	 * hands the markup to Dompdf, which hands back bytes. Deliberately the same
	 * code that draws the client's page — the numbers, the order of the
	 * columns, the wording of every label. A second view class written to
	 * produce "the same document" is a second document, and it starts to
	 * disagree with the first the week after it is written.
	 *
	 * @param DocumentLine[] $lines
	 */
	public function printed( Document $document, ?Client $client, array $lines ): string {
		$this->printing = true;

		$noun = $this->noun( $document );

		ob_start();

		echo '<!doctype html><html><head><meta charset="utf-8">';
		printf( '<title>%s</title>', esc_html( self::tab_title( $document ) ) );
		echo '</head><body class="pr-t-' . esc_attr( Settings::document_template() ) . '">';

		echo '<div class="pr-sheet">';

		$this->heading( $document, $noun );
		$this->body( $document, $client, $lines, [ 'token' => '', 'nonce' => '' ] );
		$this->payment_details( $document );

		/*
		 * Inside the sheet, so its clear reaches the totals. When the prose
		 * beside them is the shorter, the totals are the sheet's last thing
		 * and a float; the engine clears only floats with the same parent,
		 * and outside the sheet this line ran through the Paid row.
		 */
		$this->printed_foot( $document );

		echo '</div>';

		echo '</body></html>';

		return (string) ob_get_clean();
	}

	/**
	 * Where the reading ends: the link back to the live document.
	 *
	 * Somebody who was sent the attachment rather than the link still has a way
	 * to reach the document and answer it, which is the whole point of there
	 * being one. Printed as text rather than linked, because this is the copy
	 * that gets printed, and a blue word nobody can click is not an address.
	 *
	 * The running foot — which document, which sheet — is not here. It is
	 * stamped on each sheet by the renderer, which is the only thing that knows
	 * how many sheets there turned out to be.
	 */
	/**
	 * A sheet that is not a document, on paper, in the documents' own
	 * dress: the letterhead with the logo, who it is from and to, a card of
	 * facts with one figure at its foot, and whatever the caller has to
	 * say under them. What an add-on prints a sheet of its own
	 * on, so it looks like it came from the same business as its invoices.
	 *
	 * @param string                           $title    The heading, such as "Statement".
	 * @param array<string, string>            $facts    Label => value, in the card.
	 * @param array{0: string, 1: string}|null $headline The card's figure: its label and the figure.
	 * @param string                           $body     Markup for the rest of the sheet, already escaped.
	 * @param string                           $css      Unused: styles for the markup go to the renderer with print_css().
	 */
	public function paper( string $title, ?Client $client, array $facts, ?array $headline, string $body, string $css = '' ): string {
		unset( $css );

		$this->printing = true;

		ob_start();

		echo '<!doctype html><html><head><meta charset="utf-8">';
		printf( '<title>%s</title>', esc_html( $title ) );
		echo '</head><body class="pr-t-' . esc_attr( Settings::document_template() ) . '">';
		echo '<div class="pr-sheet">';

		$this->heading( new Document(), $title );

		echo '<section class="pr-summary"><div class="pr-parties">';

		$this->party( __( 'From', 'polite-reminder' ), Settings::business_name(), Settings::business_address_lines() );

		if ( $client instanceof Client ) {
			$this->party( __( 'To', 'polite-reminder' ), $client->display_name(), $client->has_address() ? $client->address_lines() : [] );
		}

		echo '</div><div class="pr-facts-card"><dl class="pr-facts">';

		foreach ( $facts as $label => $value ) {
			$this->fact( (string) $label, (string) $value );
		}

		echo '</dl>';

		if ( null !== $headline ) {
			printf( '<p class="pr-headline"><span>%1$s</span><strong>%2$s</strong></p>', esc_html( $headline[0] ), esc_html( $headline[1] ) );
		}

		echo '</div></section>';

		echo wp_kses( $body, Html::allowed() );

		$registration = Settings::business_registration();

		if ( '' !== $registration ) {
			printf( '<p class="pr-foot-legal">%s</p>', esc_html( $registration ) );
		}

		echo '</div></body></html>';

		return (string) ob_get_clean();
	}

	private function printed_foot( Document $document ): void {
		$token = (string) ( $document->public_token ?? '' );

		if ( '' !== $token ) {
			/*
			 * Only what the reader can do there now (D51). It promised
			 * accepting on estimates long since answered or expired, and an
			 * invoice never said it could be paid.
			 */
			$noun   = Words::in_sentence( self::noun( $document ) );
			$answer = DocumentType::ESTIMATE === $document->type
				? $this->is_open( $document )
				: self::payable( $document );

			if ( DocumentType::ESTIMATE === $document->type ) {
				$sentence = $answer
					/* translators: %s: what the business calls an estimate, lower case. */
					? sprintf( __( 'This %s is online, where you can accept it:', 'polite-reminder' ), $noun )
					/* translators: %s: what the business calls an estimate, lower case. */
					: sprintf( __( 'This %s is online:', 'polite-reminder' ), $noun );
			} else {
				$sentence = $answer
					/* translators: %s: what the document is called, such as "invoice". */
					? sprintf( __( 'This %s is online, where you can pay it:', 'polite-reminder' ), $noun )
					/* translators: %s: what the document is called, such as "invoice". */
					: sprintf( __( 'This %s is online:', 'polite-reminder' ), $noun );
			}

			/**
			 * Filters the sentence at the foot of the paper copy that says
			 * the document is online, before its address.
			 *
			 * @param string   $sentence What it says.
			 * @param Document $document The document.
			 * @param bool     $answer   Whether it can be accepted, or paid, there now.
			 */
			$sentence = (string) apply_filters( 'polite_reminder_printed_foot_sentence', $sentence, $document, $answer );

			printf(
				'<p class="pr-foot-link">%1$s <span>%2$s</span></p>',
				esc_html( $sentence ),
				esc_html( PublicLink::url( $document->type, $token ) )
			);
		}

		/*
		 * The registration line, as the web page's footer has it. A VAT or
		 * tax number belongs on the copy that gets filed (D50).
		 */
		$registration = Settings::business_registration();

		if ( '' !== $registration ) {
			printf( '<p class="pr-foot-legal">%s</p>', esc_html( $registration ) );
		}
	}

	/**
	 * The stylesheet for paper.
	 *
	 * Its own file rather than document.css. The screen's stylesheet is
	 * written for a browser — grid for the summary block, `:has()` for the
	 * hover states, flexbox throughout — and the PDF engine understands none
	 * of those. It is a CSS 2.1 renderer, so paper gets CSS 2.1.
	 *
	 * That the layout is written twice is the price of the engine, and it buys
	 * something back: the PDF does not silently change shape the next time a
	 * screen rule is adjusted.
	 */
	private function print_styles(): string {
		$css = '';

		$path = plugin_dir_path( \PoliteReminder\PLUGIN_FILE ) . 'assets/css/pdf.css';
		$css .= is_readable( $path ) ? (string) file_get_contents( $path ) : ''; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents

		/**
		 * Filters the paper's stylesheet, after pdf.css: where an added
		 * template's rules for the PDF engine go.
		 *
		 * @param string $css      What an add-on appends.
		 * @param string $template The template in use.
		 */
		$css .= (string) apply_filters( 'polite_reminder_pdf_css', '', Settings::document_template() );

		/*
		 * The paper, and turning it, are the one thing a template cannot do
		 * from a rule scoped to itself: @page is global. The engine takes the
		 * paper size from CSS over the size the renderer was given, so pdf.css
		 * says A4 and this, after it, says what the site chose.
		 */
		$css .= sprintf(
			'@page { size: %1$s %2$s; }',
			'letter' === Settings::paper() ? 'letter' : 'A4',
			Template::is_landscape( Settings::document_template() ) ? 'landscape' : 'portrait'
		);

		/*
		 * The chosen faces, from the same files the page uses: the engine
		 * reads a TrueType file through @font-face as a browser does, given
		 * the directory (which the renderer lets it into). System is the
		 * engine's own DejaVu Sans.
		 */
		$css .= Settings::font_faces( plugin_dir_path( \PoliteReminder\PLUGIN_FILE ) . 'assets/fonts/', Settings::fonts_in_use() );
		$css .= 'body { font-family: "' . Settings::paper_family() . '"; }';

		/*
		 * Each selector under the template's body class, so a chosen face
		 * outranks the face the template's own rules set for the place —
		 * Classic's serif for its title — as the screen's var() fallbacks do.
		 */
		$under = 'body.pr-t-' . Settings::document_template() . ' ';

		foreach ( self::PLACE_SELECTORS as $place => $selectors ) {
			if ( '' !== Settings::font_for( $place ) ) {
				$css .= $under . implode( ', ' . $under, explode( ', ', $selectors ) ) . ' { font-family: "' . Settings::paper_family( $place ) . '"; }';
			}
		}

		return $css;
	}

	/**
	 * The document's own stylesheet, for anywhere else that draws one.
	 *
	 * The editor renders the same document, so it needs the same rules — and
	 * needs them from here rather than from a copy that has to be kept in step
	 * by hand.
	 */
	/**
	 * Styles for this page, through WordPress's own queue. The page never
	 * calls wp_head(), which would bring the theme with it, so it prints
	 * what it registers itself. Taken off the queue again afterwards, so a
	 * second page drawn in the same request (a test, a preview) has them too.
	 */
	private static function print_style( string $handle, string $css ): void {
		wp_register_style( $handle, false, [], \PoliteReminder\VERSION );
		wp_add_inline_style( $handle, $css );
		wp_print_styles( $handle );

		$styles       = wp_styles();
		$styles->done = array_values( array_diff( $styles->done, [ $handle ] ) );
		wp_deregister_style( $handle );
	}

	/** A script of this page's own, printed where it is called, as print_style() does styles. */
	private static function print_script( string $handle, string $js ): void {
		wp_register_script( $handle, false, [], \PoliteReminder\VERSION, false );
		wp_add_inline_script( $handle, $js );
		wp_print_scripts( $handle );

		$scripts       = wp_scripts();
		$scripts->done = array_values( array_diff( $scripts->done, [ $handle ] ) );
		wp_deregister_script( $handle );
	}

	/**
	 * The styles a printed sheet is set in, handed to the PDF engine
	 * beside the markup rather than written into it: pdf.css and the
	 * template's, then the caller's own, then the
	 * palette.
	 */
	public function print_css( string $extra = '' ): string {
		$this->printing = true;

		return $this->print_styles() . $extra . $this->palette();
	}

	public function stylesheet(): string {
		return \PoliteReminder\Support\Css::compact( $this->styles() ) . $this->palette();
	}

	/**
	 * document.css, then the templates' rules after it. Every template rule
	 * is scoped to the page's `pr-t-` class, so Classic, the editor and
	 * anything else that borrows this stylesheet are untouched by them.
	 */
	private function styles(): string {
		/*
		 * The bundled faces the document is set in, from the plugin's own
		 * files — every face in the Customizer's preview, where any of them
		 * can be chosen next, and only the ones in use anywhere else, so a
		 * client's page does not fetch fonts it will never show.
		 */
		$css = Settings::font_faces(
			plugins_url( 'assets/fonts/', \PoliteReminder\PLUGIN_FILE ),
			is_customize_preview() ? [] : Settings::fonts_in_use()
		);

		$path = plugin_dir_path( \PoliteReminder\PLUGIN_FILE ) . 'assets/css/document.css';
		$css .= is_readable( $path ) ? (string) file_get_contents( $path ) : ''; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents

		/**
		 * Filters the document's stylesheet, after document.css: where an
		 * added template's rules go. Inlined with the rest, so an add-on
		 * appends a string here rather than enqueueing a file the page never
		 * prints.
		 *
		 * @param string $css      What an add-on appends.
		 * @param string $template The template in use.
		 */
		$css .= (string) apply_filters( 'polite_reminder_document_css', '', Settings::document_template() );

		return $css;
	}
}
