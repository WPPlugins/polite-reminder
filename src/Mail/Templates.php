<?php
/**
 * The notifications, as the business has written them.
 *
 * Each one is a subject and a body, both written with the shortcodes in
 * Tokens, both editable and both resettable to what shipped. The defaults are
 * here rather than in the database, so an install that has never opened the
 * settings screen still sends properly worded email, and so a plugin update
 * can improve the wording for everybody who has not overridden it.
 *
 * Each notification carries two messages: one HTML, one plain text. The
 * format setting decides which is sent, and the editor shows the one that
 * will be — editing a version that is not the one going out is how wording
 * gets fixed in the wrong place and stays wrong in the right one.
 *
 * @package PoliteReminder
 */

declare( strict_types=1 );

namespace PoliteReminder\Mail;

use PoliteReminder\Support\Notifications;
use PoliteReminder\Support\RichText;
use PoliteReminder\Support\Settings;
use PoliteReminder\Support\Words;

defined( 'ABSPATH' ) || exit;

final class Templates {

	/*
	 * The email's colours, in one place: the layout, the letters the plugin
	 * composes and the templates it styles all take them from here. The
	 * small print was #77808f, 4.0:1 on white at 12px; #616a7a passes, and
	 * is the document's own muted grey (D58).
	 */
	public const INK   = '#131822';
	public const BODY  = '#3d4450';
	public const MUTED = '#616a7a';
	public const LINE  = '#e9ebef';

	public const FORMAT_HTML  = 'html';
	public const FORMAT_PLAIN = 'plain';

	/** Where the overrides live, inside the plugin's one option. */
	private const KEY = 'notify_templates';

	/**
	 * What ships, per event.
	 *
	 * @return array<string, array{subject: string, body_html: string, body_plain: string}>
	 */
	public static function defaults(): array {
		$noun = Words::lower();

		$defaults = [
			'estimate_sent'     => [
				'subject'    => '[document_type] [document_number] from [business_name]',
				'body_html'  => sprintf(
					/* translators: %s: what the business calls an estimate, lowercase. */
					__(
						"<h3>Your %1\$s is ready</h3>\n<p>Dear [contact_name],</p>\n<p>[business_name] has prepared %1\$s [document_number] for you.</p>\n<p><strong>[document_subject]</strong></p>\n<p>[note]</p>\n<table>\n<tr><th>[document_type]</th><td>[document_number]</td></tr>\n<tr><th>Valid until</th><td>[document_valid]</td></tr>\n<tr><th>Total</th><td>[document_total]</td></tr>\n</table>\n<p><a href=\"[document_url]\" class=\"button\">View your %1\$s</a></p>\n<p>You can accept or decline it online. If you have any questions, reply to this email.</p>",
						'polite-reminder'
					),
					$noun
				),
				'body_plain' => sprintf(
					/* translators: %s: what the business calls an estimate, lowercase. */
					__(
						"Dear [contact_name],\n\nYour %1\$s [document_number] from [business_name] is ready to view.\n\n[document_subject]\n\n[note]\n\nView it here: [document_url]\n\nIt is valid until [document_valid]. The total is [document_total].\n\nYou can accept or decline it on that page. If you have any questions, reply to this email.",
						'polite-reminder'
					),
					$noun
				),
			],
			'invoice_sent'      => [
				'subject'    => '[document_type] [document_number] from [business_name]',
				/*
				 * Sent for an invoice and for any type an add-on names, so it
				 * names whichever this is (D53).
				 */
				'body_html'  => __(
					"<h3>Your [document_noun] is ready</h3>\n<p>Dear [contact_name],</p>\n<p>[document_type] [document_number] from [business_name] is ready to view.</p>\n<p><strong>[document_subject]</strong></p>\n<p>[note]</p>\n<table>\n<tr><th>[document_type]</th><td>[document_number]</td></tr>\n<tr><th>Due</th><td>[document_due]</td></tr>\n<tr><th>Total</th><td>[document_total]</td></tr>\n</table>\n<p><a href=\"[document_url]\" class=\"button\">View your [document_noun]</a></p>\n<p>If you have any questions, reply to this email.</p>",
					'polite-reminder'
				),
				'body_plain' => __(
					"Dear [contact_name],\n\n[document_type] [document_number] from [business_name] is ready to view.\n\n[document_subject]\n\n[note]\n\nView it here: [document_url]\n\nThe total is [document_total] and payment is due by [document_due].\n\nIf you have any questions, reply to this email.",
					'polite-reminder'
				),
			],
			'invoice_reminder'  => [
				'subject'    => __( '[document_type] [document_number] from [business_name] — payment due', 'polite-reminder' ),
				'body_html'  => __(
					"<h3>[document_type] [document_number] is due</h3>\n<p>Dear [contact_name],</p>\n<p>This is a reminder that [document_noun] [document_number] from [business_name] [due_status].</p>\n<p>[note]</p>\n<table>\n<tr><th>[document_type]</th><td>[document_number]</td></tr>\n<tr><th>Due</th><td>[document_due]</td></tr>\n<tr><th>Outstanding</th><td>[amount_due]</td></tr>\n</table>\n<p><a href=\"[document_url]\" class=\"button\">View and pay [document_noun]</a></p>\n<p>If payment has been sent already, please ignore this message. If you have any questions, reply to this email.</p>",
					'polite-reminder'
				),
				'body_plain' => __(
					"Dear [contact_name],\n\nThis is a reminder that [document_noun] [document_number] from [business_name] [due_status].\n\n[amount_due] is outstanding.\n\n[note]\n\nView and pay it here: [document_url]\n\nIf payment has been sent already, please ignore this message. If you have any questions, reply to this email.",
					'polite-reminder'
				),
			],
			'estimate_accepted' => [
				'subject'    => sprintf(
					/* translators: %s: what the business calls an estimate. */
					__( '%s [document_number] accepted', 'polite-reminder' ),
					Words::singular()
				),
				'body_html'  => sprintf(
					/* translators: %s: what the business calls an estimate, lowercase. */
					__(
						"<h3>Your %1\$s has been accepted</h3>\n<p>[client_name] accepted %1\$s [document_number].</p>\n<table>\n<tr><th>Client</th><td>[client_name]</td></tr>\n<tr><th>Accepted by</th><td>[contact_name]</td></tr>\n<tr><th>[document_type]</th><td>[document_number]</td></tr>\n<tr><th>Value</th><td>[document_total]</td></tr>\n<tr><th>Raised</th><td>[raised]</td></tr>\n</table>\n<p><a href=\"[edit_url]\" class=\"button\">Open in the editor</a></p>",
						'polite-reminder'
					),
					$noun
				),
				'body_plain' => sprintf(
					/* translators: %s: what the business calls an estimate, lowercase. */
					__(
						"[client_name] accepted the %1\$s [document_number].\n\nAccepted by: [contact_name]\nValue: [document_total]\nRaised: [raised]\n\nOpen it in the editor: [edit_url]",
						'polite-reminder'
					),
					$noun
				),
			],
		];

		/**
		 * Filters the notification wording that ships with the plugin.
		 *
		 * @param array<string, array{subject: string, body_html: string, body_plain: string}> $defaults
		 */
		return apply_filters( 'polite_reminder_notification_defaults', $defaults );
	}

	/**
	 * One notification, the business's version where there is one.
	 *
	 * @return array{subject: string, body_html: string, body_plain: string}
	 */
	public static function get( string $event ): array {
		$default = self::defaults()[ $event ] ?? [ 'subject' => '', 'body_html' => '', 'body_plain' => '' ];
		$stored  = self::all()[ $event ] ?? [];

		// Overrides saved before there were two formats hold one body, under
		// 'body'. It was written as HTML, so that is what it counts as.
		$html = $stored['body_html'] ?? $stored['body'] ?? null;

		return [
			'subject'    => self::pick( $stored['subject'] ?? null, $default['subject'] ),
			'body_html'  => self::pick( $html, $default['body_html'] ),
			'body_plain' => self::pick( $stored['body_plain'] ?? null, $default['body_plain'] ),
		];
	}

	/**
	 * An override only counts when it has something in it.
	 *
	 * Somebody who empties the subject field and saves has not asked for an
	 * email with no subject; they have asked for the default back. Storing the
	 * empty string would send a nameless message to a client.
	 */
	private static function pick( ?string $stored, string $default ): string {
		$stored = null === $stored ? '' : trim( $stored );

		return '' === $stored ? $default : $stored;
	}

	/** Whether this event has been edited at all. */
	public static function is_edited( string $event ): bool {
		$stored = self::all()[ $event ] ?? [];

		foreach ( [ 'subject', 'body', 'body_html', 'body_plain' ] as $field ) {
			if ( '' !== trim( (string) ( $stored[ $field ] ?? '' ) ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * @return array<string, array{subject?: string, body?: string}>
	 */
	public static function all(): array {
		$stored = Settings::get( self::KEY, [] );

		return is_array( $stored ) ? $stored : [];
	}

	public static function save( string $event, string $subject, string $body, string $format ): void {
		if ( ! Notifications::is_valid( $event ) ) {
			return;
		}

		$all      = self::all();
		$existing = $all[ $event ] ?? [];

		// A legacy single-body override becomes the HTML one it always was.
		if ( isset( $existing['body'] ) && ! isset( $existing['body_html'] ) ) {
			$existing['body_html'] = $existing['body'];
		}

		unset( $existing['body'] );

		$default = self::defaults()[ $event ] ?? [];
		$field   = self::FORMAT_PLAIN === $format ? 'body_plain' : 'body_html';

		/*
		 * An override only when it differs from what shipped.
		 *
		 * A browser submits a textarea with CRLF line endings whatever it was
		 * given, so pressing Update without touching a character came back
		 * seven bytes longer than the default and was stored as a
		 * customisation. Every notification anybody opened and saved — which
		 * includes saving only to tick Enabled — wore "customised" from then
		 * on, and Reset to Default appeared for a template nobody had
		 * changed.
		 *
		 * Normalising first, then comparing, makes the label honest and makes
		 * it self-healing: a save that matches the default clears the
		 * override rather than writing another copy of it. Empty already
		 * means "use what shipped" everywhere that reads these.
		 */
		$subject = self::normalise( $subject );
		$body    = self::normalise( $body );

		$existing['subject'] = $subject === self::normalise( (string) ( $default['subject'] ?? '' ) ) ? '' : $subject;
		$existing[ $field ]  = $body === self::normalise( (string) ( $default[ $field ] ?? '' ) ) ? '' : $body;

		$all[ $event ] = $existing;

		Settings::set( self::KEY, $all );
	}

	/**
	 * The same words however they were typed.
	 *
	 * Line endings only. Trailing space at the end of a line is somebody's
	 * business and not ours to tidy, but CR is an artefact of the form post
	 * rather than anything anybody wrote.
	 */
	private static function normalise( string $text ): string {
		return trim( str_replace( [ "\r\n", "\r" ], "\n", $text ) );
	}

	/** Put one back to what shipped, by forgetting the override. */
	public static function reset( string $event ): void {
		$all = self::all();

		unset( $all[ $event ] );

		Settings::set( self::KEY, $all );
	}

	/* -----------------------------------------------------------------------
	 * The layout
	 * -------------------------------------------------------------------- */

	/** Where a customised layout lives, inside the plugin's one option. */
	private const LAYOUT_KEY = 'notify_layout';

	/**
	 * The HTML that wraps every notification.
	 *
	 * One layout rather than one per notification, because a design is one
	 * decision: edit it once and every message wears it. A notification's own
	 * message lands where [content] is, so somebody who wants to design each
	 * email in full can reduce the layout to [content] alone and write whole
	 * documents in the message editors.
	 */
	public static function layout(): string {
		$stored = trim( (string) Settings::get( self::LAYOUT_KEY, '' ) );

		return '' !== $stored && str_contains( $stored, '[content]' ) ? $stored : self::default_layout();
	}

	public static function layout_is_edited(): bool {
		return '' !== trim( (string) Settings::get( self::LAYOUT_KEY, '' ) );
	}

	/**
	 * Keep a customised layout, or refuse it.
	 *
	 * A layout without [content] would send the same email whatever happened,
	 * which is a mistake to catch at save rather than in a client's inbox.
	 */
	public static function save_layout( string $layout ): bool {
		$layout = trim( $layout );

		if ( '' === $layout ) {
			self::reset_layout();

			return true;
		}

		if ( ! str_contains( $layout, '[content]' ) ) {
			return false;
		}

		Settings::set( self::LAYOUT_KEY, self::clean_layout( $layout ) );

		return true;
	}

	public static function reset_layout(): void {
		Settings::set( self::LAYOUT_KEY, '' );
	}

	/**
	 * The layout that ships: the client-facing document\'s design language in
	 * email-safe form. Colour spent once on the button, the accent as a rule
	 * at the top rather than a filled band, hierarchy from type over
	 * hairlines. Tables and inline styles throughout, because email rendering
	 * has no stylesheet and a dozen clients that each discard something
	 * different.
	 */
	public static function default_layout(): string {
		$ink   = self::INK;
		$body  = self::BODY;
		$muted = self::MUTED;
		$line  = self::LINE;

		return '<!doctype html>
<html>
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="color-scheme" content="light">
<meta name="supported-color-schemes" content="light">
<title>[subject]</title>
</head>
<body style="margin:0;padding:0;background:#f2f4f7;">
<div style="display:none;max-height:0;overflow:hidden;opacity:0;">[preview_text]</div>
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background:#f2f4f7;">
<tr><td align="center" style="padding:32px 14px;">
<table role="presentation" width="600" cellpadding="0" cellspacing="0" border="0" style="width:100%;max-width:600px;background:#ffffff;border:1px solid ' . $line . ';border-radius:12px;overflow:hidden;">
<tr><td style="background:[accent_colour];height:4px;line-height:4px;font-size:0;">&nbsp;</td></tr>
<tr><td style="padding:26px 40px 0;font-family:-apple-system,\'Segoe UI\',Roboto,Helvetica,Arial,sans-serif;font-size:17px;font-weight:700;letter-spacing:-0.01em;color:' . $ink . ';">[logo]</td></tr>
<tr><td style="padding:22px 40px 10px;font-family:-apple-system,\'Segoe UI\',Roboto,Helvetica,Arial,sans-serif;font-size:15px;line-height:1.65;color:' . $body . ';">
[content]
</td></tr>
<tr><td style="padding:20px 40px 26px;font-family:-apple-system,\'Segoe UI\',Roboto,Helvetica,Arial,sans-serif;font-size:12px;line-height:1.7;color:' . $muted . ';border-top:1px solid ' . $line . ';">[footer]</td></tr>
</table>
</td></tr>
</table>
</body>
</html>';
	}

	/**
	 * A layout as it may be kept: a whole email document, cleaned through
	 * layout_allowed(), for everybody who can save one. Scripts, event
	 * handlers and anything else off the list are taken out.
	 *
	 * wp_kses() writes a ">" in a <style> block as "&gt;", which would break
	 * a child selector; it is put back there and nowhere else. Nothing in a
	 * style block can open a tag by then: kses has already read every "<".
	 */
	public static function clean_layout( string $layout ): string {
		$clean = wp_kses( $layout, self::layout_allowed() );

		return (string) preg_replace_callback(
			'#(<style\b[^>]*>)(.*?)(</style>)#is',
			static fn( array $m ): string => $m[1] . str_replace( '&gt;', '>', $m[2] ) . $m[3],
			$clean
		);
	}

	/**
	 * What an email layout may contain: the post allowlist, with the parts of
	 * a whole document (html, head, meta, title, style, body) and the table
	 * attributes email clients still lay out by.
	 *
	 * @return array<string, array<string, bool>>
	 */
	public static function layout_allowed(): array {
		$allowed = wp_kses_allowed_html( 'post' );

		$document = [
			'html'   => [ 'lang' => true, 'dir' => true, 'xmlns' => true ],
			'head'   => [],
			'meta'   => [ 'charset' => true, 'name' => true, 'content' => true, 'http-equiv' => true ],
			'title'  => [],
			'style'  => [ 'type' => true, 'media' => true ],
			'body'   => [ 'style' => true, 'class' => true, 'bgcolor' => true, 'dir' => true ],
			'center' => [],
		];

		foreach ( $document as $tag => $attributes ) {
			$allowed[ $tag ] = array_merge( $allowed[ $tag ] ?? [], $attributes );
		}

		$layout = [ 'role', 'width', 'height', 'cellpadding', 'cellspacing', 'border', 'align', 'valign', 'bgcolor', 'style', 'class' ];

		foreach ( [ 'table', 'thead', 'tbody', 'tr', 'td', 'th', 'div', 'span', 'p', 'a', 'img' ] as $tag ) {
			$allowed[ $tag ] = array_merge( $allowed[ $tag ] ?? [], array_fill_keys( $layout, true ) );
		}

		/**
		 * Filters the tags and attributes an email layout may contain.
		 *
		 * @param array<string, array<string, bool>> $allowed
		 */
		return (array) apply_filters( 'polite_reminder_layout_allowed_html', $allowed );
	}

	/**
	 * What a notification body may contain.
	 *
	 * Its own list rather than RichText's. That one governs a line on a
	 * document — a description beside a price — and widening it so an email
	 * could carry a heading would have let every invoice line carry one too.
	 * These are two different kinds of writing that happen to both be rich
	 * text, and sharing an allowlist between them means the narrower use keeps
	 * being widened by the broader one.
	 *
	 * @return array<string, array<string, bool>>
	 */
	public static function allowed_html(): array {
		$allowed = RichText::allowed();

		foreach ( [ 'h1', 'h2', 'h3', 'h4' ] as $heading ) {
			$allowed[ $heading ] = [];
		}

		$allowed['blockquote'] = [];
		$allowed['hr']         = [];

		/*
		 * A small table, for the details block: label in the th, value in the
		 * td, one row per fact. The postman styles it as a ledger — hairlines,
		 * labels muted, values right-aligned — so the template stays readable
		 * in the editor and arrives looking designed.
		 */
		foreach ( [ 'table', 'tbody', 'tr', 'th', 'td' ] as $tag ) {
			$allowed[ $tag ] = [];
		}

		// class="button" on a link renders it as the message's one button.
		$allowed['a']['class'] = true;

		/**
		 * Filters the tags a notification body may contain.
		 *
		 * @param array<string, array<string, bool>> $allowed
		 */
		return (array) apply_filters( 'polite_reminder_notification_allowed_html', $allowed );
	}

	/* -----------------------------------------------------------------------
	 * Sending in the chosen format
	 * -------------------------------------------------------------------- */

	public static function format(): string {
		return self::FORMAT_PLAIN === Settings::get( 'notify_format', self::FORMAT_HTML )
			? self::FORMAT_PLAIN
			: self::FORMAT_HTML;
	}

	/**
	 * The body as plain text.
	 *
	 * Links become "text (address)", because a plain-text message with the
	 * href thrown away is a message telling somebody to click something that
	 * is not there. Everything else is stripped and the whitespace tidied, so
	 * a body written with paragraph tags does not arrive as one long line.
	 */
	public static function to_text( string $html ): string {
		$text = preg_replace(
			'#<a\b[^>]*href=(["\'])(.*?)\1[^>]*>(.*?)</a>#is',
			'$3 ($2)',
			$html
		);

		// A details row reads "Invoice: INV-0042", not "InvoiceINV-0042".
		$text = preg_replace( '#</th>#i', ': ', (string) $text );
		$text = preg_replace( '#</(p|h[1-6]|div|li|tr)>#i', "\n\n", (string) $text );
		$text = preg_replace( '#<br\s*/?>#i', "\n", (string) $text );
		$text = wp_strip_all_tags( (string) $text );
		$text = html_entity_decode( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' );

		// Three or more blank lines is somebody's spacing, not a paragraph.
		$text = preg_replace( "/\n{3,}/", "\n\n", $text );

		return trim( (string) $text );
	}
}
