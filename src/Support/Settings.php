<?php
/**
 * Site-wide defaults.
 *
 * @package PoliteReminder
 */

declare( strict_types=1 );

namespace PoliteReminder\Support;

use PoliteReminder\Domain\DocumentType;
use PoliteReminder\Domain\Template;

defined( 'ABSPATH' ) || exit;

/**
 * What a new document inherits when nothing more specific says otherwise.
 *
 * One option holding an array rather than a row per setting: these are read
 * together on every document screen, and a single autoloaded option is one
 * lookup instead of a dozen.
 *
 * Every getter has a real default, so the plugin works before anybody visits
 * the settings screen. A blank install that cannot raise an estimate until it
 * has been configured is a blank install nobody gets past.
 */
final class Settings {

	private const OPTION = 'polite_reminder_settings';

	/**
	 * @return array<string, mixed>
	 */
	public static function all(): array {
		$stored = get_option( self::OPTION, [] );

		return is_array( $stored ) ? $stored : [];
	}

	public static function get( string $key, mixed $default = null ): mixed {
		return self::all()[ $key ] ?? $default;
	}

	public static function set( string $key, mixed $value ): void {
		self::update( [ $key => $value ] );
	}

	/**
	 * Several at once, in one write.
	 *
	 * The settings screen saves a dozen fields together; a dozen calls to
	 * set() is a dozen option writes, each re-reading and re-serialising the
	 * whole array, for one press of Save.
	 *
	 * @param array<string, mixed> $values
	 */
	public static function update( array $values ): void {
		$before = self::all();

		update_option( self::OPTION, array_merge( $before, $values ), true );

		/**
		 * Fires after the settings are saved.
		 *
		 * @param array<string, mixed> $before The settings as they were.
		 * @param array<string, mixed> $values What was saved over them.
		 */
		do_action( 'polite_reminder_settings_updated', $before, $values );
	}

	/* ---------------------------------------------------------------------
	 * Who the document is from
	 *
	 * Every one of these falls back to something the site already knows, so a
	 * document raised before anybody opened the settings screen still says who
	 * sent it. A quotation with a blank sender is not a lesser quotation, it
	 * is an unusable one.
	 * ------------------------------------------------------------------ */

	public static function business_name(): string {
		$name = trim( (string) self::get( 'business_name', '' ) );

		return '' !== $name ? $name : (string) get_bloginfo( 'name' );
	}

	/**
	 * The sender's address, as typed, one line per line.
	 *
	 * Kept for installs that filled this in before there were fields, and
	 * used only when the fields are empty. It was free text on the grounds
	 * that the sender's address appears in one place and every country lays
	 * one out differently — which made it the only address on a document the
	 * plugin did not arrange, agreeing with the client's above it by luck.
	 */
	public static function business_address(): string {
		return trim( (string) self::get( 'business_address', '' ) );
	}

	/**
	 * The sender's address, arranged.
	 *
	 * The fields when they are filled in, and whatever was typed into the old
	 * box when they are not — so an install that had an address before there
	 * were fields keeps printing it until somebody fills them in.
	 *
	 * @return string[]
	 */
	public static function business_address_lines(): array {
		$address = [
			'line1'    => (string) self::get( 'business_line1', '' ),
			'line2'    => (string) self::get( 'business_line2', '' ),
			'city'     => (string) self::get( 'business_city', '' ),
			'region'   => (string) self::get( 'business_region', '' ),
			'postcode' => (string) self::get( 'business_postcode', '' ),
			'country'  => (string) self::get( 'business_country', '' ),
		];

		$lines = PostalAddress::lines( $address );

		if ( [] !== $lines ) {
			return $lines;
		}

		return array_values( array_filter( array_map( 'trim', explode( "\n", self::business_address() ) ), 'strlen' ) );
	}

	public static function business_email(): string {
		$email = trim( (string) self::get( 'business_email', '' ) );

		return '' !== $email ? $email : (string) get_option( 'admin_email', '' );
	}

	public static function business_phone(): string {
		return trim( (string) self::get( 'business_phone', '' ) );
	}

	public static function business_website(): string {
		$site = trim( (string) self::get( 'business_website', '' ) );

		return '' !== $site ? $site : (string) home_url( '/' );
	}

	/**
	 * The small print under the document: company number, VAT number, EORI.
	 */
	public static function business_registration(): string {
		return trim( (string) self::get( 'business_registration', '' ) );
	}

	/**
	 * How to pay, as rich text.
	 *
	 * Not modelled as bank fields. Sort code and account number are British;
	 * an IBAN and BIC are European; a routing number is American; and plenty
	 * of businesses want to say "card details on request" instead. A rich
	 * text block prints whatever the business actually needs to say.
	 */
	public static function payment_details(): string {
		return trim( (string) self::get( 'payment_details', '' ) );
	}

	/**
	 * Whether an event is emailed.
	 *
	 * Off unless it is switched on. A new install switches on the four
	 * everyday ones (Installer::start_with_notifications_on()); anything else
	 * is a decision somebody makes once they have looked at what goes out.
	 */
	public static function notify_on( string $event ): bool {
		$all = self::get( 'notify', [] );

		return is_array( $all ) && ! empty( $all[ $event ] );
	}

	/**
	 * Whether a notification carries its document as a PDF.
	 *
	 * On until somebody turns it off (the owner, 2 Dec 2026): the opposite
	 * of notify_on(), and for the opposite reason. Whether anything is sent
	 * at all is a decision to make on purpose; once it is being sent, the
	 * invoice attached is what an accounts department expects to find, and
	 * leaving it off is the choice. So a notification nobody has opened,
	 * and one saved before there was a box, both attach.
	 */
	public static function notify_pdf( string $event ): bool {
		$all = self::get( 'notify_pdf', [] );

		return ! is_array( $all ) || ! array_key_exists( $event, $all ) || ! empty( $all[ $event ] );
	}

	/**
	 * Which events are switched on, as stored.
	 *
	 * @return array<string, bool>
	 */
	public static function notifications(): array {
		$all = self::get( 'notify', [] );

		return is_array( $all ) ? array_map( 'boolval', $all ) : [];
	}

	/**
	 * Where the notifications addressed to the business are sent.
	 *
	 * Its own setting because the business email is public-facing — it is on
	 * every document — and the address somebody wants pinged about payments is
	 * often a private one.
	 */
	public static function notify_admin_email(): string {
		$own = trim( (string) self::get( 'notify_admin_email', '' ) );

		return '' !== $own ? $own : self::business_email();
	}

	/**
	 * The one colour the document's palette is built from.
	 *
	 * Fixed, and no longer a setting. It was a colour picker on a screen where
	 * every other field is a fact about the business — and the palette derived
	 * from it has to keep body text at 4.5:1 on five tinted backgrounds, which
	 * a freely chosen hue cannot be trusted to do. Each template names its
	 * own instead, and Original's is the value every install was already on.
	 */
	public static function accent_colour(): string {
		$own = self::colour( 'accent' );

		// The key the accent had for a day before the other colours joined it.
		if ( '' === $own ) {
			$own = Colour::normalise( (string) self::get( 'accent_colour', '' ) );
		}

		return '' !== $own ? $own : Template::accent( self::document_template() );
	}

	/**
	 * The places a colour can be chosen for, with what each is called.
	 *
	 * Named for what the colour does, not for what the stylesheet calls it:
	 * "accent" meant nothing to the owner, and what it colours is the links
	 * and the highlighted panels. The status colours are named for the
	 * statuses: green is accepted or paid, red is declined or overdue, the
	 * pale strip across the top of an open document is pending, and amber is
	 * part paid (and an expired estimate).
	 *
	 * @return array<string, string>
	 */
	public static function colour_places(): array {
		/**
		 * Filters the places a colour can be chosen for, before the status
		 * indicators. An add-on with something of its own on the document
		 * adds a place for it, or renames one it widens.
		 *
		 * @param array<string, string> $places Label keyed by place.
		 */
		return (array) apply_filters(
			'polite_reminder_colour_places',
			[
				'button' => __( 'Accept button', 'polite-reminder' ),
				'tool'   => __( 'PDF button', 'polite-reminder' ),
				'page'   => __( 'Page background', 'polite-reminder' ),
			]
		) + self::status_places();
	}

	/**
	 * The status indicators, the second group of colours: green, red, the
	 * pale strip of a pending document, and amber.
	 *
	 * @return array<string, string>
	 */
	public static function status_places(): array {
		return [
			'yes'  => __( 'Accepted or paid', 'polite-reminder' ),
			'no'   => __( 'Declined or overdue', 'polite-reminder' ),
			'open' => __( 'Pending', 'polite-reminder' ),
			'warn' => __( 'Part paid', 'polite-reminder' ),
		];
	}

	/** A chosen colour for a place, as #rrggbb, or '' for the default. */
	public static function colour( string $place ): string {
		return Colour::normalise( (string) self::get( 'colour_' . $place, '' ) );
	}

	/**
	 * What a place's colour comes to when nothing is chosen for it — the
	 * colour a control shows, and the one a choice equal to it is stored
	 * as '' again for.
	 *
	 * The Accept button comes to the accent, and the accent comes to the
	 * template's; a place an add-on adds, to what it says; the PDF button
	 * is white on the bar. The status colours are the stylesheet's. Pending is only ever a
	 * pale strip, so its default is a blue whose pale tint is the strip's.
	 */
	public static function default_colour( string $place ): string {
		return match ( $place ) {
			'accent'  => Template::accent( self::document_template() ),
			'button'  => self::accent_colour(),
			'tool'    => '#ffffff',
			'page'    => Template::page( self::document_template() ),
			'yes'     => '#1c6b46',
			'no'      => '#97303a',
			'open'    => '#3b6fb6',
			'warn'    => '#7d5a1c',
			/**
			 * Filters what a colour place an add-on adds comes to when
			 * nothing is chosen for it.
			 *
			 * @param string $colour A hex colour, or '' for the stylesheet's own.
			 * @param string $place  The place.
			 */
			default   => (string) apply_filters( 'polite_reminder_default_colour', '', $place ),
		};
	}

	/**
	 * The places a face can be chosen for besides the body text.
	 *
	 * @return array<string, string>
	 */
	public static function font_places(): array {
		/**
		 * Filters the places a face can be chosen for besides the body
		 * text. An add-on with writing of its own on the document adds a
		 * place for it.
		 *
		 * @param array<string, string> $places Label keyed by place.
		 */
		return (array) apply_filters(
			'polite_reminder_font_places',
			[
				'heading' => __( 'Heading', 'polite-reminder' ),
				'subject' => __( 'Subject', 'polite-reminder' ),
				'labels'  => __( 'Section headings', 'polite-reminder' ),
				'address' => __( 'Addresses', 'polite-reminder' ),
				'lines'   => __( 'Line items', 'polite-reminder' ),
				'money'   => __( 'Amounts', 'polite-reminder' ),
				'notes'   => __( 'Notes', 'polite-reminder' ),
				'terms'   => __( 'Terms', 'polite-reminder' ),
				'pay'     => __( 'Payment details', 'polite-reminder' ),
				'foot'    => __( 'Footer', 'polite-reminder' ),
			]
		);
	}

	/** The face chosen for a place, or '' for the body text's. */
	public static function font_for( string $place ): string {
		$font = (string) self::get( 'font_' . $place, '' );

		return isset( self::fonts()[ $font ] ) ? $font : '';
	}

	/** The family name paper sets a place in: its own face's, the body's, or the engine's sans. */
	public static function paper_family( string $place = '' ): string {
		$font = '' === $place ? self::document_font() : self::font_for( $place );

		if ( '' === $font ) {
			$font = self::document_font();
		}

		return self::fonts()[ $font ]['family'] ?? 'DejaVu Sans';
	}

	public const FONT_SYSTEM = 'system';

	/**
	 * The faces a document can be set in.
	 *
	 * System is the reader's own, and DejaVu Sans on paper. The rest ship
	 * with the plugin as TrueType files under assets/fonts — static Regular,
	 * Bold and (for the two body serifs) Italic instances of open-licence
	 * families, so the web page and the PDF use the very same face and
	 * nothing is fetched from anybody's server while a client reads an
	 * invoice. Each family's OFL text sits beside its files.
	 *
	 * They cover the Latin-script languages and most of them Cyrillic; not
	 * Greek, Arabic, Hebrew or the Asian scripts. A browser fills the gaps
	 * from the system, the PDF engine cannot — a business writing in those
	 * scripts stays on System.
	 *
	 * @return array<string, array{label: string, stack: string, family?: string, files?: array<string, string>}>
	 */
	public static function fonts(): array {
		$bundled = [
			'inter'            => [ 'Inter', [ 'regular', 'bold' ], 'sans-serif' ],
			'ibm-plex-sans'    => [ 'IBM Plex Sans', [ 'regular', 'bold' ], 'sans-serif' ],
			'source-sans-3'    => [ 'Source Sans 3', [ 'regular', 'bold' ], 'sans-serif' ],
			'nunito'           => [ 'Nunito', [ 'regular', 'bold' ], 'sans-serif' ],
			'source-serif-4'   => [ 'Source Serif 4', [ 'regular', 'bold', 'italic' ], 'serif' ],
			'lora'             => [ 'Lora', [ 'regular', 'bold', 'italic' ], 'serif' ],
			'playfair-display' => [ 'Playfair Display', [ 'regular', 'bold' ], 'serif' ],
			'ibm-plex-mono'    => [ 'IBM Plex Mono', [ 'regular', 'bold' ], 'monospace' ],
		];

		$fonts = [
			self::FONT_SYSTEM => [
				'label' => __( 'System', 'polite-reminder' ),
				'stack' => '-apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, "Helvetica Neue", Arial, sans-serif',
			],
		];

		foreach ( $bundled as $slug => [ $family, $styles, $generic ] ) {
			$files = [];

			foreach ( $styles as $style ) {
				$files[ $style ] = $slug . '-' . $style . '.ttf';
			}

			$fonts[ $slug ] = [
				'label'  => $family,
				'family' => $family,
				'stack'  => '"' . $family . '", ' . $generic,
				'files'  => $files,
			];
		}

		return $fonts;
	}

	/**
	 * The @font-face rules for the bundled faces, with the files at $base —
	 * a URL for the browser, a directory for the PDF engine. All of them,
	 * or only the ones the document is set in.
	 *
	 * @param string[] $only Slugs, or [] for every face.
	 */
	public static function font_faces( string $base, array $only = [] ): string {
		$css = '';

		foreach ( self::fonts() as $slug => $font ) {
			if ( ! isset( $font['files'] ) || ( [] !== $only && ! in_array( $slug, $only, true ) ) ) {
				continue;
			}

			foreach ( $font['files'] as $style => $file ) {
				/*
				 * A browser is offered the WOFF2 copy first, a third the size
				 * of the TrueType file. The PDF engine reads TrueType only, so
				 * a directory — the engine's base — is given that alone.
				 */
				$woff2 = (string) preg_replace( '/\.ttf$/', '.woff2', $file );
				$web   = str_contains( $base, '://' ) && $woff2 !== $file && is_readable( plugin_dir_path( \PoliteReminder\PLUGIN_FILE ) . 'assets/fonts/' . $woff2 );

				$css .= sprintf(
					'@font-face{font-family:"%1$s";font-style:%2$s;font-weight:%3$s;font-display:swap;src:%4$surl("%5$s") format("truetype");}',
					$font['family'],
					'italic' === $style ? 'italic' : 'normal',
					'bold' === $style ? '700' : '400',
					$web ? 'url("' . $base . $woff2 . '") format("woff2"),' : '',
					$base . $file
				);
			}
		}

		return $css;
	}

	/**
	 * The faces the document is set in: the body's, and every place given
	 * one of its own — the ones a page has to carry.
	 *
	 * @return string[]
	 */
	public static function fonts_in_use(): array {
		$slugs = [ self::document_font() ];

		// A template's own faces — Classic's serif titles, names and totals — unless told otherwise.
		$slugs = array_merge( $slugs, Template::fonts( self::document_template() ) );

		foreach ( array_keys( self::font_places() ) as $place ) {
			$font = self::font_for( $place );

			if ( '' !== $font ) {
				$slugs[] = $font;
			}
		}

		return array_values( array_unique( $slugs ) );
	}

	public static function document_font(): string {
		$font = (string) self::get( 'document_font', self::FONT_SYSTEM );

		return isset( self::fonts()[ $font ] ) ? $font : self::FONT_SYSTEM;
	}

	/** The CSS font stack the documents are set in. */
	public static function font_stack(): string {
		return self::fonts()[ self::document_font() ]['stack'];
	}



	/** Which of the document templates the documents are drawn in. */
	public static function document_template(): string {
		/**
		 * Filters the stored template's name as it is read, for an add-on
		 * that renamed one of its own.
		 *
		 * @param string $template The name as stored.
		 */
		$template = (string) apply_filters( 'polite_reminder_stored_template', (string) self::get( 'document_template', Template::ORIGINAL ) );

		/*
		 * A template that is no longer registered — its add-on switched off —
		 * reads as Original. The choice stays stored, so it comes back with
		 * the add-on.
		 */
		return in_array( $template, Template::available(), true ) ? $template : Template::ORIGINAL;
	}

	/**
	 * Which documents carry the payment block.
	 *
	 * Invoices by default, because nobody pays an estimate. Putting a sort
	 * code in front of somebody who has not agreed to anything yet is at best
	 * noise and at worst presumptuous.
	 */
	public static function payment_details_on(): string {
		$where = (string) self::get( 'payment_details_on', 'invoice' );

		return in_array( $where, [ 'invoice', 'both' ], true ) ? $where : 'invoice';
	}

	public static function logo_id(): int {
		return max( 0, (int) self::get( 'logo_id', 0 ) );
	}

	/**
	 * What the business calls an estimate.
	 *
	 * A yard sends quotations, an agency sends proposals, a builder sends
	 * estimates. It is the same document, and the word on it belongs to the
	 * business rather than to us.
	 */
	public static function estimate_noun(): string {
		return Words::singular();
	}

	/**
	 * The site's currency. Until one is saved, the currency of the country
	 * the site is in (`Region::currency()`): a new install used to start in
	 * pounds wherever it was.
	 */
	public static function currency(): string {
		$currency = strtoupper( (string) self::get( 'currency', '' ) );

		return 1 === preg_match( '/^[A-Z]{3}$/', $currency ) ? $currency : Region::currency();
	}

	/**
	 * Write down the currency, date format and paper worked out from the
	 * country, where none is saved. Until then they follow Company Info's
	 * country and the site's language, and a business that set its country
	 * after its first invoices had its next ones in another currency, with
	 * nothing said.
	 */
	public static function hold_regional(): void {
		$held = [];

		if ( 1 !== preg_match( '/^[A-Z]{3}$/', strtoupper( (string) self::get( 'currency', '' ) ) ) ) {
			$held['currency'] = self::currency();
		}

		if ( ! in_array( (string) self::get( 'date_format', '' ), self::date_formats(), true ) ) {
			$held['date_format'] = self::date_format();
		}

		if ( ! in_array( (string) self::get( 'paper_size', '' ), [ 'a4', 'letter' ], true ) ) {
			$held['paper_size'] = self::paper();
		}

		if ( [] !== $held ) {
			self::update( $held );
		}
	}

	/**
	 * The ways a date can be written, keyed by PHP date format.
	 *
	 * @return string[]
	 */
	public static function date_formats(): array {
		return [ 'j F Y', 'j F, Y', 'F j, Y', 'd/m/Y', 'm/d/Y', 'd.m.Y', 'Y-m-d' ];
	}

	/**
	 * How a date is written on documents, in emails and on the screens. Until
	 * one is chosen, the month first in the United States and the day first
	 * everywhere else.
	 */
	public static function date_format(): string {
		$format = (string) self::get( 'date_format', '' );

		if ( in_array( $format, self::date_formats(), true ) ) {
			return $format;
		}

		return 'US' === Region::country() ? 'F j, Y' : 'j F Y';
	}

	/**
	 * The paper a PDF is printed on: "a4" or "letter". Until one is chosen,
	 * the paper of the country the site is in.
	 */
	public static function paper(): string {
		$paper = (string) self::get( 'paper_size', '' );

		return in_array( $paper, [ 'a4', 'letter' ], true ) ? $paper : Region::paper();
	}

	/**
	 * Days from issue to due, when the client has no preference of its own.
	 */
	public static function payment_terms(): int {
		return max( 0, (int) self::get( 'payment_terms', 30 ) );
	}

	/**
	 * Days from issue to due for one client: their own terms where the
	 * client record has any, the site's otherwise.
	 *
	 * Every place a due date is proposed asks this. The client's field was
	 * saved, listed and diffed, and nothing read it, so a client on 14 days
	 * was billed on 30 and every reminder ran a fortnight late.
	 */
	public static function payment_terms_for( int $client_id ): int {
		$client = $client_id > 0 ? ( new \PoliteReminder\Repository\ClientRepository() )->find( $client_id ) : null;

		return null !== $client && null !== $client->payment_terms
			? max( 0, $client->payment_terms )
			: self::payment_terms();
	}

	/**
	 * How long an estimate stands, in days.
	 */
	public static function estimate_validity(): int {
		return max( 0, (int) self::get( 'estimate_validity', 30 ) );
	}

	/**
	 * The tax rate a new line starts with, as a percentage string.
	 */
	/**
	 * What a new document says by default, until it says something of its own.
	 *
	 * Formatted, like the fields they stand in for. Terms are a list of
	 * conditions more often than they are a paragraph, and a default that
	 * could not be a list would be a default nobody used.
	 */
	public static function default_notes( string $type = DocumentType::ESTIMATE ): string {
		return self::wording( 'notes', $type );
	}

	public static function default_terms( string $type = DocumentType::ESTIMATE ): string {
		return self::wording( 'terms', $type );
	}

	/**
	 * The default wording for one kind of document.
	 *
	 * Two sets, because they are two different pieces of writing. What an
	 * estimate is offered on — how long the price stands, what is excluded,
	 * what happens on acceptance — is not what an invoice is billed on, and
	 * for as long as they shared a field a business could have one or the
	 * other and not both.
	 *
	 * Any kind of bill reads the invoice's. The legacy key is the
	 * fallback for both: an install that wrote its terms before there were
	 * two sets keeps printing them on everything until somebody separates
	 * them.
	 *
	 * An add-on's type that is not a bill has none (the owner, 18 Nov 2026).
	 * One read the invoice's, and so a document giving money back said
	 * "Payment is due on collection". It says what is typed on it.
	 */
	private static function wording( string $field, string $type ): string {
		// Neither an estimate nor a bill: an add-on's type says what is typed on it.
		if ( DocumentType::ESTIMATE !== $type && ! DocumentType::is_bill( $type ) ) {
			return '';
		}

		$for  = DocumentType::ESTIMATE === $type ? 'estimate' : 'invoice';
		$own  = trim( (string) self::get( $for . '_' . $field, '' ) );

		return '' !== $own ? $own : trim( (string) self::get( 'default_' . $field, '' ) );
	}

	/* ---------------------------------------------------------------------
	 * How money reads
	 *
	 * Every one of these answers "leave it alone" until somebody sets it, and
	 * the code is the thing they fall back to. A currency has a symbol, a
	 * number of decimal places and — through WordPress's own locale — a pair
	 * of separators already; these exist for the cases where that is not
	 * enough. Two countries sharing a currency do not always punctuate it the
	 * same way, and a business writing to one of them wants its convention
	 * rather than its server's.
	 * ------------------------------------------------------------------ */

	/** What the reader sees, where the code's own symbol is not wanted. */
	public static function currency_symbol(): string {
		return trim( (string) self::get( 'currency_symbol', '' ) );
	}

	/** Whether the symbol leads the number or follows it. */
	public static function symbol_after(): bool {
		return 'after' === self::get( 'currency_position', 'before' );
	}

	public static function decimal_separator(): string {
		return (string) self::get( 'decimal_separator', '' );
	}

	public static function thousand_separator(): string {
		return (string) self::get( 'thousand_separator', '' );
	}

	/**
	 * How many decimal places, where the currency's own count is not wanted.
	 *
	 * Null rather than a number when unset, because zero is an answer: a
	 * business pricing in whole yen and one that has not decided are not the
	 * same thing, and an int getter cannot tell them apart.
	 */
	public static function currency_decimals(): ?int {
		$places = self::get( 'currency_decimals', '' );

		return '' === $places || null === $places ? null : max( 0, min( 4, (int) $places ) );
	}

	/**
	 * Whether accepting an estimate raises a draft invoice.
	 *
	 * On by default: the work has been agreed, and the next thing anybody does
	 * is bill for it. A draft rather than a sent one, because what to charge
	 * and when to send it is a decision somebody here still makes.
	 */
	public static function invoice_on_accept(): bool {
		return (bool) self::get( 'invoice_on_accept', true );
	}

	/**
	 * Whether a new estimate offers to send the client straight to what its
	 * acceptance raises.
	 *
	 * Off by default. Accepting is the client's decision and the page that
	 * confirms it is the answer to it — moving them on to a bill in the same
	 * breath reads as being sold to at the moment of agreeing, and a business
	 * that wants it can say so once here rather than being opted in.
	 *
	 * A default for new estimates rather than a rule over old ones, like the
	 * validity and payment terms beside it: an estimate already written has
	 * an answer of its own, and a setting changed today must not quietly
	 * change what a document sitting in somebody's inbox will do.
	 */
	public static function redirect_on_accept(): bool {
		return (bool) self::get( 'accept_redirect', false );
	}

	public static function default_tax_rate(): string {
		$rate = (string) self::get( 'default_tax_rate', '0' );

		return Decimal::is_valid( $rate ) ? $rate : '0';
	}

	public static function default_tax_name(): string {
		return (string) self::get( 'default_tax_name', '' );
	}
}
