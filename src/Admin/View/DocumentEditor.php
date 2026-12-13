<?php
/**
 * The fields that turn a document into a document you can change.
 *
 * @package PoliteReminder
 */

declare( strict_types=1 );

namespace PoliteReminder\Admin\View;

use PoliteReminder\Admin\Menu;
use PoliteReminder\Domain\Client;
use PoliteReminder\Domain\Document;
use PoliteReminder\Domain\DocumentType;
use PoliteReminder\Domain\LineInput;
use PoliteReminder\Domain\Money;
use PoliteReminder\Support\RichText;
use PoliteReminder\Support\Numbering;
use PoliteReminder\Support\Settings;
use PoliteReminder\Support\Region;

use PoliteReminder\Support\Dates;
use PoliteReminder\Support\Decimal;

defined( 'ABSPATH' ) || exit;

/**
 * The editable contents of a document, in the document's own shape.
 *
 * The document draws itself; this fills its parts with fields. That way the
 * editor and the page the client reads are the same page, laid out by the same
 * code, and cannot drift apart a shade at a time the way they did when each
 * drew its own.
 *
 * Every class name here is load-bearing: the line script finds the fields by
 * them, works out the totals from them, and reorders rows by them.
 */
final class DocumentEditor {

	/** @var array<string, string>|null */
	private ?array $rates = null;

	/**
	 * @param array<string, string> $errors What the last save rejected.
	 * @param array<string, mixed>  $values What was typed when it did.
	 */
	public function __construct(
		private readonly array $errors = [],
		private readonly array $values = [],
	) {}

	/* ---------------------------------------------------------------------
	 * The document
	 * ------------------------------------------------------------------ */

	/**
	 * What this estimate is about, where the client reads it as the heading.
	 *
	 * The label is there but not shown: the placeholder names the field while
	 * it is empty, and a field set in the document's own heading type needs no
	 * caption once it has something in it.
	 */
	public function subject( Document $document ): string {
		return sprintf(
			'<label class="screen-reader-text" for="pr-subject">%s</label>'
			. '<input type="text" id="pr-subject" name="subject" class="pr-f pr-f-subject"'
			. ' data-pr-sync="subject" value="%s" placeholder="%s" />',
			esc_html__( 'Subject', 'polite-reminder' ),
			esc_attr( (string) ( $this->values['subject'] ?? $document->subject ?? '' ) ),
			esc_attr__( 'What this is for', 'polite-reminder' )
		);
	}

	/**
	 * Which client this is for, in the place their name appears.
	 *
	 * The address under it is not a field. It belongs to the client record,
	 * and a second copy that could be edited here is a second copy that can
	 * disagree with the first.
	 */
	public function client( Document $document, ?Client $client, string $instance = 'doc' ): string {
		$error    = $this->errors['client_id'] ?? null;
		$selected = (int) ( $this->values['client_id'] ?? $document->client_id );

		/*
		 * The value is submitted once, from the copy on the document, and every
		 * other copy of this field writes into that one. Two inputs named
		 * client_id would both be posted and the winner would be whichever the
		 * browser sent last — the same reason the panel's other fields carry no
		 * name. Everything else here is per-instance, because ids have to be.
		 */
		$out = sprintf(
			'<div class="pr-client-field%1$s" data-pr-client>'
			. '<label class="screen-reader-text" for="pr-client-search-%8$s">%2$s</label>'
			. '<input type="search" id="pr-client-search-%8$s" class="pr-f pr-f-client pr-client-search"'
			. ' autocomplete="off" value="%3$s" placeholder="%4$s" role="combobox"'
			. ' aria-expanded="false" aria-autocomplete="list" aria-controls="pr-client-list-%8$s"%5$s />'
			. '<button type="button" class="pr-client-clear" aria-label="%6$s" hidden>'
			. '<span class="dashicons dashicons-no-alt" aria-hidden="true"></span></button>'
			/*
			 * Somebody new, without leaving what you are writing.
			 *
			 * type="button" on every control in here, and not one of them
			 * carries a name. They sit inside the document's own form, so a
			 * name would post them with the estimate and a plain button would
			 * submit it — which is a saved estimate every time you meant to
			 * add a client.
			 */
			. '<button type="button" class="pr-client-add" aria-label="%9$s" title="%9$s" aria-expanded="false">'
			. '<span class="dashicons dashicons-plus-alt2" aria-hidden="true"></span></button>'
			. '<ul class="pr-client-results" id="pr-client-list-%8$s" role="listbox" hidden></ul>'
			. '<div class="pr-client-new" hidden>'
			. '<p class="pr-client-new-head">%9$s</p>'
			. '<input type="text" class="pr-f pr-client-new-name" placeholder="%10$s" autocomplete="off" />'
			. '<input type="email" class="pr-f pr-client-new-email" placeholder="%11$s" autocomplete="off" />'
			. '<p class="pr-client-new-said" role="alert" hidden></p>'
			. '<div class="pr-client-new-acts">'
			. '<button type="button" class="button button-primary pr-client-new-save">%12$s</button>'
			. '<button type="button" class="button pr-client-new-cancel">%13$s</button>'
			. '</div>'
			/*
			 * Where anybody already on the list is shown. Advice, not a
			 * refusal: two clients can honestly share a name, so the choice
			 * of which one you meant — or neither — stays yours.
			 *
			 * Below the buttons, because it is the answer to having pressed
			 * one. Above them it read as a third option offered before the
			 * question had been asked.
			 */
			. '<div class="pr-client-new-held" hidden></div>'
			. '<p class="pr-client-new-note">%14$s</p>'
			. '</div>'
			. '%7$s'
			. '%15$s'
			. '</div>',
			null === $error ? '' : ' pr-has-error',
			esc_html__( 'Client', 'polite-reminder' ),
			esc_attr( $client instanceof Client ? $client->display_name() : '' ),
			esc_attr__( 'Search or browse clients', 'polite-reminder' ),
			null === $error ? '' : ' aria-invalid="true" aria-describedby="pr-client_id-error"',
			esc_attr__( 'Choose a different client', 'polite-reminder' ),
			'doc' === $instance
				? sprintf(
					'<input type="hidden" name="client_id" id="pr-client-id" value="%d" data-pr-terms="%d" data-pr-site-terms="%d" />',
					$selected,
					Settings::payment_terms_for( $selected ),
					Settings::payment_terms()
				)
				: '',
			esc_attr( $instance ),
			esc_attr__( 'Add a new client', 'polite-reminder' ),
			esc_attr__( 'Name', 'polite-reminder' ),
			esc_attr__( 'Email (Optional)', 'polite-reminder' ),
			esc_html__( 'Add client', 'polite-reminder' ),
			esc_html__( 'Cancel', 'polite-reminder' ),
			esc_html__( 'Other details can be added on the client record.', 'polite-reminder' ),
			'panel' === $instance ? self::client_links( $client ) : ''
		);

		if ( null !== $error ) {
			$out .= sprintf( '<p class="pr-error" id="pr-client_id-error">%s</p>', esc_html( $error ) );
		}

		return $out;
	}

	/**
	 * The way through to whoever the document is for.
	 *
	 * On the panel only. The same field is drawn on the document itself, where
	 * a pair of admin links under the client's name would be two things the
	 * client's copy does not have printed on it — this panel is the place for
	 * what is about the record rather than on it.
	 *
	 * Drawn for the client already chosen and rewritten by the picker when a
	 * different one is, so it is right without a reload and right without the
	 * script. __ID__ is what the script swaps: the address is built here, by
	 * the thing that knows how admin addresses are built.
	 */
	private static function client_links( ?Client $client ): string {
		$record = add_query_arg(
			[ 'page' => Menu::SLUG . '-clients', 'client' => '__ID__' ],
			admin_url( 'admin.php' )
		);

		$id = $client instanceof Client ? (string) (int) $client->id : '';

		// One way in: the client's page, where the client is read and changed.
		return sprintf(
			'<p class="pr-client-links" data-pr-client-links data-record="%1$s"%2$s>'
			. '<a class="pr-client-link-view" href="%3$s">%4$s</a>'
			. '</p>',
			esc_url( $record ),
			'' === $id ? ' hidden' : '',
			esc_url( str_replace( '__ID__', $id, $record ) ),
			esc_html__( 'View client', 'polite-reminder' )
		);
	}

	/**
	 * A date, where the document states one.
	 */
	public function date( string $name, ?string $value ): string {
		$error = $this->errors[ $name ] ?? null;

		$out = sprintf(
			'<input type="date" id="pr-%1$s" name="%1$s" class="pr-f pr-f-date%2$s"'
			. ' data-pr-sync="%1$s" value="%3$s"%4$s />',
			esc_attr( $name ),
			null === $error ? '' : ' pr-has-error',
			esc_attr( (string) ( $this->values[ $name ] ?? $value ?? '' ) ),
			null === $error ? '' : sprintf( ' aria-invalid="true" aria-describedby="pr-%s-error"', esc_attr( $name ) )
		);

		if ( null !== $error ) {
			$out .= sprintf( '<p class="pr-error" id="pr-%s-error">%s</p>', esc_attr( $name ), esc_html( $error ) );
		}

		return $out;
	}

	/**
	 * The number, which can be set by hand — the middle of it, anyway.
	 *
	 * The prefix is a setting. What a business calls its invoices is decided
	 * once for all of them, and a series with two prefixes in it is not a
	 * series; so it is shown here, beside the box, and not typed into it.
	 *
	 * The rest is typed, because businesses arrive with numbers already and a
	 * field that refuses to be corrected makes those impossible to record.
	 * Left blank it takes the next in the series, which the placeholder shows.
	 *
	 * A number that does not match the current series — brought in from
	 * somewhere else, or kept when an add-on's kind of bill became an invoice — is
	 * shown whole and edited whole. That is an ordinary state, not a fault to
	 * correct on somebody's behalf.
	 */
	public function number( Document $document ): string {
		$error = $this->errors['number'] ?? null;

		$out = $this->numbered(
			'pr-number',
			'number',
			(string) ( $this->values['number'] ?? $document->number ),
			$document->type,
			'pr-f pr-f-number' . ( null === $error ? '' : ' pr-has-error' )
		);

		if ( null !== $error ) {
			$out .= sprintf( '<p class="pr-error">%s</p>', esc_html( $error ) );
		}

		return $out;
	}

	/**
	 * A number field: the series' prefix, then the part that is typed.
	 *
	 * The prefix is drawn rather than posted. What comes back is the middle,
	 * and the save puts the prefix on from the settings — a hidden field
	 * carrying it would be a setting the browser could argue with.
	 *
	 * @param string $id    The input's id, and what the label points at.
	 * @param string $name  Its posted name, or '' for the mirror in the panel.
	 * @param string $class Classes for the input.
	 */
	public function numbered( string $id, string $name, string $value, string $type, string $class ): string {
		$middle = Numbering::middle( $type, $value );
		$prefix = Numbering::prefix( $type );

		// A number from another series is edited whole, prefix and all.
		if ( null === $middle ) {
			$middle = $value;
			$prefix = '';
		}

		$input = sprintf(
			'<input type="text" id="%1$s"%2$s class="%3$s" data-pr-sync="number" value="%4$s" placeholder="%5$s" autocomplete="off" />',
			esc_attr( $id ),
			'' === $name ? '' : sprintf( ' name="%s"', esc_attr( $name ) ),
			esc_attr( $class ),
			esc_attr( $middle ),
			esc_attr( (string) Numbering::middle( $type, Numbering::peek( $type ) ) )
		);

		if ( '' === $prefix ) {
			return $input;
		}

		return sprintf(
			'<span class="pr-numbered"><span class="pr-numbered-prefix">%s</span>%s</span>',
			esc_html( $prefix ),
			$input
		);
	}

	/**
	 * The same field again, somewhere else on the screen.
	 *
	 * No name, so it is never submitted. There is one input per value that the
	 * save reads — the one on the document — and this is a second view of it,
	 * kept level by a script that copies between anything sharing a sync name.
	 * Two inputs both called `number` would both be posted and the winner would
	 * be whichever the browser sent last, which is not a thing to leave to a
	 * browser.
	 *
	 * It also means the panel degrades to nothing useful rather than to
	 * something wrong if the script does not run: the document still edits.
	 */
	/**
	 * The client's own reference, on the document.
	 *
	 * Their purchase order number. It was printed and never offered — a fact
	 * on a document with no field anywhere that could put it there, so the
	 * only way to set one was to duplicate a document that already had one.
	 */
	public function reference( Document $document ): string {
		return sprintf(
			'<input type="text" id="pr-reference" name="reference" class="pr-f pr-f-number"'
			. ' data-pr-sync="reference" value="%s" placeholder="%s" autocomplete="off" />',
			esc_attr( (string) ( $this->values['reference'] ?? $document->reference ?? '' ) ),
			esc_attr__( 'Their PO number', 'polite-reminder' )
		);
	}

	public function mirror( string $sync, string $type, string $value, string $placeholder = '' ): string {
		return sprintf(
			'<input type="%1$s" id="pr-side-%2$s" class="pr-input" data-pr-sync="%2$s"'
			. ' value="%3$s"%4$s />',
			esc_attr( $type ),
			esc_attr( $sync ),
			esc_attr( $value ),
			'' === $placeholder ? '' : sprintf( ' placeholder="%s"', esc_attr( $placeholder ) )
		);
	}

	/**
	 * Notes or terms, in the place they are read.
	 *
	 * The same rich region the line descriptions use. It was a plain textarea,
	 * on the grounds that the save read these two fields with
	 * sanitize_textarea_field and a control accepting more than the field
	 * stores loses the difference in silence. That was true and the fix was
	 * the wrong way round: terms are a list of conditions and notes are prose,
	 * and both want a bulleted list more than the descriptions do. The save
	 * reads them through the allowlist now, so the control can offer what the
	 * field will keep.
	 */
	public function prose( string $field, string $value, string $placeholder, string $default = '' ): string {
		return $this->rich(
			$field,
			(string) ( $this->values[ $field ] ?? $value ),
			$placeholder,
			'pr-prose-rich',
			sprintf( 'name="%s"', esc_attr( $field ) ),
			$default
		);
	}

	/**
	 * A block of writing that can be formatted, and the field that carries it.
	 *
	 * One shape for both places this appears — on the document and in the
	 * panel beside it — and the same shape the descriptions use, so the
	 * toolbar, the pasting and the mirroring in document-lines.js work on all
	 * three without knowing what they are editing.
	 *
	 * A contenteditable is not a form control and posts nothing, hence the
	 * companion input. The panel's copy passes no name for it, so only one of
	 * the pair is ever submitted — the same arrangement the mirrored text
	 * fields use.
	 */
	public function rich( string $sync, string $value, string $placeholder, string $class, string $named = '', string $default = '' ): string {
		$out = '<div class="pr-editor ' . esc_attr( $class ) . '">';

		$out .= '<div class="pr-editor-tools" role="toolbar" aria-label="' . esc_attr__( 'Formatting', 'polite-reminder' ) . '">';

		foreach (
			[
				[ 'bold', 'editor-bold', __( 'Bold', 'polite-reminder' ) ],
				[ 'italic', 'editor-italic', __( 'Italic', 'polite-reminder' ) ],
				[ 'underline', 'editor-underline', __( 'Underline', 'polite-reminder' ) ],
				[ 'bullets', 'editor-ul', __( 'Bulleted list', 'polite-reminder' ) ],
				[ 'numbers', 'editor-ol', __( 'Numbered list', 'polite-reminder' ) ],
				[ 'link', 'admin-links', __( 'Insert link', 'polite-reminder' ) ],
			] as [ $command, $icon, $label ]
		) {
			$out .= sprintf(
				'<button type="button" class="pr-editor-button" data-command="%s" aria-label="%s" title="%s">'
				. '<span class="dashicons dashicons-%s" aria-hidden="true"></span></button>',
				esc_attr( $command ),
				esc_attr( $label ),
				esc_attr( $label ),
				esc_attr( $icon )
			);
		}

		$out .= '</div>';

		/*
		 * Through flow(), so the box shows the same paragraphs the client's
		 * copy does. Words written in the settings editor arrive as blank
		 * lines rather than as tags, and a region that showed them as one
		 * unbroken block would be showing something the document does not say.
		 */
		$cleaned = RichText::flow( $value );
		$ghost   = RichText::is_empty( $default ) ? '' : RichText::flow( $default );

		/*
		 * The default behind the box, laid out rather than described.
		 *
		 * It was the placeholder, which is one string in an attribute and can
		 * hold no paragraphs at all — so a page of terms showed as an unbroken
		 * wall in the very place you go to read it. This is the same words
		 * with their own paragraphs and lists, set back, sitting behind an
		 * empty region and lifted the moment anything is typed.
		 *
		 * Behind, not in: putting the default inside the editable region would
		 * make it this document's own words on the first Save, whether or not
		 * anybody meant to change anything.
		 *
		 * The two are stacked in one grid cell, which is what keeps the box as
		 * tall as whichever is taller — the default it is showing, or what is
		 * being typed over it.
		 */
		$out .= '<div class="pr-rich-stack">';

		if ( '' !== $ghost ) {
			$out .= sprintf( '<div class="pr-rich-ghost" aria-hidden="true">%s</div>', $ghost );
		}

		$out .= sprintf(
			'<div class="pr-rich%1$s" contenteditable="true" role="textbox" aria-multiline="true"'
			. ' data-pr-rich="%2$s" data-pr-sync="%2$s" aria-label="%3$s"%4$s>%5$s</div>',
			'' === trim( wp_strip_all_tags( $cleaned ) ) ? ' pr-editor-empty' : '',
			esc_attr( $sync ),
			esc_attr( $placeholder ),
			// Only when there is no default to show instead of it.
			'' === $ghost ? sprintf( ' data-placeholder="%s"', esc_attr( $placeholder ) ) : '',
			$cleaned
		);

		$out .= '</div>';

		$out .= sprintf(
			'<input type="hidden" class="pr-rich-value" data-pr-rich-value="%1$s" %2$s value="%3$s" />',
			esc_attr( $sync ),
			$named,
			esc_attr( $cleaned )
		);

		return $out . '</div>';
	}

	/* ---------------------------------------------------------------------
	 * The lines
	 * ------------------------------------------------------------------ */

	/**
	 * The button that puts another line on the document.
	 *
	 * Under the table, where the next line is going to appear — not in a
	 * toolbar at the top, which is the other end of the page from its result.
	 */
	public function add_line(): string {
		$items = '';

		foreach ( self::kinds() as $kind => [ $label ] ) {
			$items .= sprintf(
				'<li role="none"><button type="button" role="menuitem" class="pr-add-kind" data-kind="%s">%s</button></li>',
				esc_attr( $kind ),
				esc_html( $label )
			);
		}

		/**
		 * Filters what else the Add a line menu offers, under the kinds of
		 * line. An add-on adds items of its own here.
		 *
		 * @param string $html List items, each holding one button.
		 */
		$more = (string) apply_filters( 'polite_reminder_add_line_menu', '' );

		if ( '' !== $more ) {
			$items .= '<li role="separator" class="pr-add-menu-rule"></li>' . $more;
		}

		return sprintf(
			'<span class="pr-add-line-field">'
			. '<button type="button" class="button pr-add-line" aria-haspopup="menu" aria-expanded="false" aria-controls="pr-add-menu">'
			. '<span class="dashicons dashicons-plus-alt2" aria-hidden="true"></span>%1$s'
			. '<span class="dashicons dashicons-arrow-down-alt2 pr-add-line-caret" aria-hidden="true"></span></button>'
			. '<ul class="pr-add-menu" id="pr-add-menu" role="menu" aria-label="%1$s" hidden>%2$s</ul>'
			. '</span>%3$s',
			esc_html__( 'Add a line', 'polite-reminder' ),
			$items,
			self::line_menu()
		);
	}

	/**
	 * What the ⋯ at the end of a line offers: a discount, and whatever
	 * an add-on adds. Taking the line off is the bin under it.
	 *
	 * One menu for every line, placed beside whichever ⋯ opened it, as the
	 * Add a line menu is. A copy per line would be a list in the markup of
	 * every line for a menu that is open on one at a time.
	 */
	public static function line_menu(): string {
		return sprintf(
			'<ul class="pr-add-menu pr-line-menu" id="pr-line-menu" role="menu" aria-label="%1$s" hidden>'
			. '<li role="none"><button type="button" role="menuitem" class="pr-line-menu-discount">'
			. '<span class="dashicons dashicons-tag" aria-hidden="true"></span>%2$s</button></li>'
			. '%3$s'
			. '</ul>',
			esc_attr__( 'Line options', 'polite-reminder' ),
			esc_html__( 'Add a discount', 'polite-reminder' ),
			/**
			 * Filters what else a line's ⋯ menu offers, under the discount. Each
			 * item is a list item holding a button of class
			 * pr-line-menu-extra with a data-action; the script tells the
			 * line which was chosen.
			 *
			 * @param string $html
			 */
			(string) apply_filters( 'polite_reminder_line_menu', '' )
		);
	}

	/**
	 * The kinds of line, in the order they are offered, and what each is
	 * called.
	 *
	 * @return array<string, array{0: string}>
	 */
	public static function kinds(): array {
		return [
			LineInput::TASK    => [ __( 'Task', 'polite-reminder' ) ],
			LineInput::PRODUCT => [ __( 'Product', 'polite-reminder' ) ],
			LineInput::LABOUR  => [ Region::labour_word() ],
			LineInput::EXPENSE => [ __( 'Expense', 'polite-reminder' ) ],
		];
	}

	/**
	 * What you can do to the table, under it.
	 *
	 * The tax control is here because it is one decision about the document,
	 * not a decision per line. The discount is the opposite and lives on the
	 * line it comes off.
	 */
	public function line_actions( bool $mixed_tax, string $one_rate ): string {
		return sprintf(
			'<div class="pr-lines-actions">%1$s<span class="pr-lines-options">%2$s</span></div>',
			$this->add_line(),
			$this->document_tax( $mixed_tax, $one_rate )
		);
	}

	/**
	 * The rate the whole document is at.
	 *
	 * One control instead of a column, because almost every estimate is
	 * written at one rate throughout and a dropdown repeating "VAT 20%" down
	 * every line was the widest column on the table saying the same thing four
	 * times over.
	 *
	 * The last option is the way out of it: choosing it opens the column and
	 * lets the lines differ. Choosing a rate again closes the column and puts
	 * every line back on that rate — which is the only honest thing it can do,
	 * since a document showing one rate has to be at one rate.
	 */
	private function document_tax( bool $mixed, string $one_rate ): string {
		$out = sprintf(
			'<span class="pr-doc-tax-field"><label for="pr-doc-tax">%s</label>'
			. '<select id="pr-doc-tax" class="pr-doc-tax">',
			esc_html__( 'Tax', 'polite-reminder' )
		);

		$rates = $this->rates();

		if ( ! array_key_exists( $one_rate, $rates ) ) {
			$rates[ $one_rate ] = sprintf( '%s%%', $one_rate );
		}

		foreach ( $rates as $rate => $label ) {
			$out .= sprintf(
				'<option value="%s"%s>%s</option>',
				esc_attr( (string) $rate ),
				$mixed ? '' : selected( (string) $rate, $one_rate, false ),
				esc_html( $label )
			);
		}

		return $out . sprintf(
			'<option value="mixed"%s>%s</option></select></span>',
			$mixed ? ' selected' : '',
			esc_html__( 'Different per line…', 'polite-reminder' )
		) ;
	}


	/**
	 * Which line this is, and the handle to move it.
	 *
	 * Printed after whatever an add-on puts in the gutter, so it reads top
	 * to bottom: the add-on's part, which line it is, what moves it.
	 */
	public function gutter( int $index, LineInput $line ): string {
		/*
		 * Nothing to see. A line is dragged by taking hold of the line, which
		 * is what a pointer tries first anyway — the handle was a second thing
		 * to find before you could do the obvious one, and the number beside
		 * it answered a question nobody asks: a line's position is where it is
		 * on the page.
		 *
		 * The handle stays, unseen, because it is the only way to reorder from
		 * a keyboard. Dragging is a pointer gesture and has no keyboard
		 * equivalent, so taking the button out would take arrow-key reordering
		 * with it and leave no way at all. It appears when it is focused,
		 * which is exactly when somebody needs it and never otherwise.
		 */
		return sprintf(
			'<span class="pr-line-move">'
			. '<button type="button" class="pr-drag" aria-label="%1$s" title="%1$s">'
			. '<span class="dashicons dashicons-move" aria-hidden="true"></span></button>'
			. '</span>',
			esc_attr__( 'Move this line: use the arrow keys', 'polite-reminder' )
		);
	}

	/**
	 * The description, its toolbar, and the discount that sits under it.
	 *
	 * The discount lives here rather than in a column of its own because this
	 * is where the client reads it — "less 15%" under the line it came off —
	 * and a field is easiest to understand in the place its result appears.
	 */
	public function description( int $index, LineInput $line ): string {
		// What the line is. Its section's header says so on the page.
		$out = sprintf(
			'<input type="hidden" class="pr-line-kind-value" name="lines[%1$d][kind]" value="%2$s" />',
			$index,
			esc_attr( $line->kind )
		);

		$out .= '<div class="pr-editor">';

		$out .= '<div class="pr-editor-tools" role="toolbar" aria-label="' . esc_attr__( 'Formatting', 'polite-reminder' ) . '">';

		foreach (
			[
				[ 'bold', 'editor-bold', __( 'Bold', 'polite-reminder' ) ],
				[ 'italic', 'editor-italic', __( 'Italic', 'polite-reminder' ) ],
				[ 'underline', 'editor-underline', __( 'Underline', 'polite-reminder' ) ],
				[ 'bullets', 'editor-ul', __( 'Bulleted list', 'polite-reminder' ) ],
				[ 'numbers', 'editor-ol', __( 'Numbered list', 'polite-reminder' ) ],
				[ 'link', 'admin-links', __( 'Insert link', 'polite-reminder' ) ],
				[ 'image', 'format-image', __( 'Insert image', 'polite-reminder' ) ],
			] as [ $command, $icon, $label ]
		) {
			$out .= sprintf(
				'<button type="button" class="pr-editor-button" data-command="%s" aria-label="%s" title="%s">'
				. '<span class="dashicons dashicons-%s" aria-hidden="true"></span></button>',
				esc_attr( $command ),
				esc_attr( $label ),
				esc_attr( $label ),
				esc_attr( $icon )
			);
		}

		$out .= '</div>';

		$out .= sprintf(
			'<div class="pr-line-description" contenteditable="true" role="textbox" aria-multiline="true"'
			. ' aria-label="%s" data-placeholder="%s">%s</div>',
			esc_attr__( 'Description', 'polite-reminder' ),
			esc_attr__( 'What is being supplied or done', 'polite-reminder' ),
			wp_kses( $line->description, RichText::allowed() )
		);

		// The editable region cannot be submitted, so it is mirrored into a
		// field that can be. The uid goes with it: without it the repository
		// mints a new one and anything an add-on keeps by the line's uid is orphaned.
		$out .= sprintf(
			'<input type="hidden" class="pr-line-uid" name="lines[%d][uid]" value="%s" />',
			$index,
			esc_attr( $line->uid )
		);

		$out .= sprintf(
			'<input type="hidden" class="pr-line-description-value" name="lines[%d][description]" value="%s" />',
			$index,
			esc_attr( $line->description )
		);

		/*
		 * A task's unit rides along unseen: lines brought in from other systems
		 * carry one, and saving the document must not lose it. A product's is
		 * typed, in the Unit column.
		 */
		if ( LineInput::PRODUCT !== $line->kind ) {
			$out .= sprintf( '<input type="hidden" class="pr-line-unit" name="lines[%d][unit]" value="%s" />', $index, esc_attr( (string) $line->unit ) );
		}

		/**
		 * Filters what follows a line's description on the editing screen:
		 * where an add-on puts controls of its own for the line.
		 *
		 * @param string    $html
		 * @param int       $index The line's position in the form.
		 * @param LineInput $line  The line.
		 */
		$out .= (string) apply_filters( 'polite_reminder_line_editor_options', '', $index, $line );

		return $out . '</div>';
	}

	/**
	 * A product's unit, in the Unit column. Nothing for any other kind: a
	 * task's unit rides along in a hidden field under its description.
	 */
	public function unit( int $index, LineInput $line ): string {
		return LineInput::PRODUCT === $line->kind ? self::unit_field( $index, (string) $line->unit ) : '';
	}

	/**
	 * The box itself, for a line or for the script's template.
	 */
	public static function unit_field( int|string $index, string $unit ): string {
		// Labelled out of sight: the column's head names it, except on a phone.
		return sprintf(
			'<label class="pr-unit-label" for="pr-line-%1$s-unit">%3$s</label>'
			. '<input type="text" id="pr-line-%1$s-unit" class="pr-f pr-line-unit" name="lines[%1$s][unit]" value="%2$s" maxlength="32" autocomplete="off" />',
			esc_attr( (string) $index ),
			esc_attr( $unit ),
			esc_html__( 'Unit', 'polite-reminder' )
		);
	}

	/**
	 * A section's handle, for moving it from a keyboard. Unseen until it
	 * is focused, as a line's is: a pointer drags the header itself.
	 */
	public function section_handle(): string {
		return sprintf(
			'<span class="pr-section-move"><button type="button" class="pr-drag pr-section-drag" aria-label="%1$s" title="%1$s">'
			. '<span class="dashicons dashicons-move" aria-hidden="true"></span></button></span>',
			esc_attr__( 'Move this section: use the arrow keys', 'polite-reminder' )
		);
	}

	/**
	 * Whether a line has a discount worth showing its row for.
	 */
	public static function has_discount( LineInput $line ): bool {
		if ( LineInput::DISCOUNT_NONE === $line->discount_type ) {
			return false;
		}

		return $line->has_fixed_discount() ? 0 !== $line->discount_amount : 0.0 !== (float) $line->discount_percent;
	}

	/**
	 * The discount on a line: its figure, and whether that is a percentage
	 * or an amount.
	 *
	 * On a row of its own under the line (the owner, 24 Nov 2026), offered
	 * from the line's ⋯ menu, and with what it takes off in the Amount
	 * column — the line reads down as the client's copy does. It replaced a
	 * small "+ Discount" under the description, which was hard to see and
	 * left the line's amount saying nothing about the discount.
	 */
	public function discount( int $index, LineInput $line ): string {
		$is_amount = $line->has_fixed_discount();
		$has       = self::has_discount( $line );

		$value = $is_amount
			? ( new Money( $line->discount_amount, Settings::currency() ) )->format( false )
			: self::tidy( $line->discount_percent );

		$unit = static fn( string $type, string $text, string $label, bool $on ): string => sprintf(
			'<button type="button" class="pr-discount-unit" data-type="%1$s" aria-pressed="%2$s" aria-label="%3$s" title="%3$s">%4$s</button>',
			esc_attr( $type ),
			$on ? 'true' : 'false',
			esc_attr( $label ),
			esc_html( $text )
		);

		return sprintf(
			'<span class="pr-line-discount">'
			. '<label class="pr-discount-label" for="pr-line-%1$d-discount">%2$s</label>'
			. '<span class="pr-discount-box">'
			. '<input type="text" inputmode="decimal" id="pr-line-%1$d-discount" class="pr-f pr-line-discount-value"'
			. ' name="lines[%1$d][discount_value]" value="%3$s" placeholder="0" autocomplete="off" />'
			. '<span class="pr-discount-units" role="group" aria-label="%4$s">%5$s%6$s</span>'
			. '</span>'
			. '<input type="hidden" class="pr-line-discount-type" name="lines[%1$d][discount_type]" value="%7$s" />'
			. '</span>',
			$index,
			esc_html__( 'Discount', 'polite-reminder' ),
			esc_attr( $has ? $value : '' ),
			esc_attr__( 'Discount in', 'polite-reminder' ),
			$unit( LineInput::DISCOUNT_PERCENT, '%', __( 'Discount percentage', 'polite-reminder' ), ! $is_amount ),
			$unit( LineInput::DISCOUNT_AMOUNT, Money::symbol( Settings::currency() ), __( 'Discount amount', 'polite-reminder' ), $is_amount ),
			esc_attr( $is_amount ? LineInput::DISCOUNT_AMOUNT : LineInput::DISCOUNT_PERCENT )
		);
	}

	/**
	 * What the discount takes off, in the Amount column, and the button that
	 * takes the discount away again. The script fills in the figure.
	 */
	public function discount_amount(): string {
		return sprintf(
			'<span class="pr-line-discount-total">%1$s</span>'
			. '<button type="button" class="pr-remove-discount" aria-label="%2$s" title="%2$s">'
			. '<span class="dashicons dashicons-no-alt" aria-hidden="true"></span></button>',
			esc_html( ( new Money( 0, Settings::currency() ) )->format() ),
			esc_attr__( 'Remove the discount', 'polite-reminder' )
		);
	}

	/**
	 * The quantity. What it is counted in is its section's header (Hours)
	 * or the Unit column beside it.
	 */
	public function quantity( int $index, LineInput $line ): string {
		return $this->figure( $index, 'quantity', self::tidy( $line->quantity ), 'pr-f pr-line-quantity', '1', __( 'Quantity', 'polite-reminder' ) );
	}

	public function rate( int $index, LineInput $line ): string {
		return $this->figure( $index, 'unit_rate', self::tidy( $line->unit_rate ), 'pr-f pr-line-rate', '0', __( 'Rate', 'polite-reminder' ) );
	}

	private function figure( int $index, string $name, string $value, string $class, string $placeholder, string $label ): string {
		return sprintf(
			'<input type="text" inputmode="decimal" id="pr-line-%1$d-%2$s" class="%4$s"'
			. ' name="lines[%1$d][%2$s]" value="%3$s" placeholder="%5$s" aria-label="%6$s" />',
			$index,
			esc_attr( $name ),
			esc_attr( $value ),
			esc_attr( $class ),
			esc_attr( $placeholder ),
			esc_attr( $label )
		);
	}

	public function tax( int $index, LineInput $line ): string {
		$out = sprintf(
			'<select id="pr-line-%1$d-tax" class="pr-f pr-line-tax" name="lines[%1$d][tax_rate]" aria-label="%2$s">',
			$index,
			esc_attr__( 'Tax rate', 'polite-reminder' )
		);

		$rates   = $this->rates();
		$current = self::tidy( $line->tax_rate );

		// A rate a document was written with stays selectable even after
		// somebody removes it from the list, or reopening an old estimate
		// quietly changes what it says.
		if ( ! array_key_exists( $current, $rates ) ) {
			$rates[ $current ] = $line->tax_name ?? sprintf( '%s%%', $current );
		}

		foreach ( $rates as $rate => $label ) {
			$out .= sprintf(
				'<option value="%s" data-rate="%s"%s>%s</option>',
				esc_attr( (string) $rate ),
				esc_attr( (string) $rate ),
				selected( (string) $rate, $current, false ),
				esc_html( $label )
			);
		}

		$out .= sprintf(
			'</select><input type="hidden" class="pr-line-tax-name" name="lines[%d][tax_name]" value="%s" />',
			$index,
			esc_attr( (string) $line->tax_name )
		);

		return $out;
	}

	public function amount(): string {
		return sprintf(
			'<span class="pr-line-total">%s</span>'
			. '<button type="button" class="pr-line-menu-button" aria-haspopup="menu" aria-expanded="false" aria-controls="pr-line-menu" aria-label="%2$s" title="%2$s">'
			. '<span class="dashicons dashicons-ellipsis" aria-hidden="true"></span></button>'
			// Taking the line off is its own button under the ⋯ (the owner, 25 Nov 2026), not an item on the menu.
			. '<button type="button" class="pr-line-bin" aria-label="%3$s" title="%3$s">'
			. '<span class="dashicons dashicons-trash" aria-hidden="true"></span></button>',
			esc_html( ( new Money( 0, Settings::currency() ) )->format() ),
			esc_attr__( 'Line options', 'polite-reminder' ),
			esc_attr__( 'Remove this line', 'polite-reminder' )
		);
	}

	/**
	 * @return array<string, string>
	 */
	private function rates(): array {
		if ( null !== $this->rates ) {
			return $this->rates;
		}

		/**
		 * Filters the tax rates offered on a document line.
		 *
		 * Keyed by percentage as a decimal string. The list is whatever the
		 * Tax panel on Localisation holds, with the old built-in trio
		 * standing in until something is configured.
		 *
		 * @param array<string, string> $rates
		 */
		$this->rates = (array) apply_filters(
			'polite_reminder_line_tax_rates',
			( new \PoliteReminder\Repository\TaxRateRepository() )->choices()
		);

		return $this->rates;
	}

	/**
	 * Trailing zeros off a stored decimal, so a field shows what was typed.
	 */
	public static function tidy( string $value ): string {
		return Decimal::tidy( $value );
	}
}
