<?php
/**
 * Formatted text on a document line.
 *
 * @package PoliteReminder
 */

declare( strict_types=1 );

namespace PoliteReminder\Support;

defined( 'ABSPATH' ) || exit;

/**
 * What formatting a line description is allowed to carry.
 *
 * Storing HTML is a commitment paid for in several places — it has to be
 * sanitised coming in, and then rendered by the PDF, the email, the
 * client-facing page and any export. So the allowlist is deliberately short:
 * everything on it is something all four can be relied on to render, and
 * nothing is on it because a browser happened to produce it.
 *
 * Anything not on the list is stripped, not escaped. A description that
 * displays a literal <script> tag to a client is not better than one that
 * silently loses it.
 */
final class RichText {

	/**
	 * @return array<string, array<string, bool>>
	 */
	public static function allowed(): array {
		$allowed = [
			'strong' => [],
			'b'      => [],
			'em'     => [],
			'i'      => [],
			'u'      => [],
			'br'     => [],
			'p'      => [],
			'ul'     => [],
			'ol'     => [],
			'li'     => [],
			'a'      => [
				'href'   => true,
				'title'  => true,
				'target' => true,
				'rel'    => true,
			],
			'img'    => [
				'src'    => true,
				'alt'    => true,
				'width'  => true,
				'height' => true,
				'class'  => true,
			],
		];

		/**
		 * Filters the tags allowed in a document line description.
		 *
		 * Anything added here has to be renderable by the PDF and the email as
		 * well as the browser.
		 *
		 * @param array<string, array<string, bool>> $allowed
		 */
		return (array) apply_filters( 'polite_reminder_line_allowed_html', $allowed );
	}

	/**
	 * Elements whose contents go with them.
	 *
	 * Stripping the tags alone leaves what was inside as ordinary text, so
	 * "<script>alert(1)</script>Parts" becomes "alert(1)Parts" — not dangerous,
	 * but printed on an invoice in front of a customer.
	 */
	private const STRIP_WHOLE = [ 'script', 'style', 'iframe', 'object', 'embed', 'noscript', 'template' ];

	/**
	 * Clean a submitted description.
	 */
	public static function clean( string $html ): string {
		foreach ( self::STRIP_WHOLE as $element ) {
			$html = (string) preg_replace( '#<' . $element . '\b[^>]*>.*?</' . $element . '\s*>#is', '', $html );
			$html = (string) preg_replace( '#<' . $element . '\b[^>]*/?>#i', '', $html );
		}

		$html = wp_kses( $html, self::allowed() );
		$html = self::drop_broken_links( $html );

		// A browser leaves a stray break behind when the last line is deleted,
		// and an empty paragraph looks like a blank line on a printed invoice.
		$html = (string) preg_replace( '#(<br\s*/?>|\s|&nbsp;)+$#i', '', $html );
		$html = (string) preg_replace( '#<p>(\s|&nbsp;|<br\s*/?>)*</p>#i', '', $html );

		return trim( $html );
	}

	/**
	 * Clean it, and give it back the shape it was written in.
	 *
	 * clean() makes a block of writing safe; this makes it read the way it was
	 * typed. They are separate on purpose, because clean() runs on the way in
	 * as well as on the way out and this must only ever run on the way out — a
	 * value that comes back from storage already wrapped in paragraphs it was
	 * never saved with is a value that has quietly changed.
	 *
	 * The problem it fixes: WordPress's own editor stores paragraphs as blank
	 * lines rather than as <p> tags — that is the convention, and wpautop is
	 * the other half of it, applied at display. Without it a set of terms with
	 * a bank account in it comes out as one unbroken wall, which is exactly
	 * what happened to the default terms the moment there were any: fourteen
	 * newlines and not one of them survived the trip to the page.
	 *
	 * Safe on writing that already has its own block tags — wpautop leaves
	 * those alone — so it does not matter whether a document's words came from
	 * the settings editor, the region on the sheet, or a plain textarea five
	 * versions ago.
	 */
	public static function flow( string $html ): string {
		return trim( wpautop( self::clean( $html ) ) );
	}

	/**
	 * Unwrap links that no longer point anywhere sensible.
	 *
	 * kses removes a disallowed protocol but keeps what followed it, so
	 * href="javascript:alert(1)" is left as href="alert(1)" — harmless, and a
	 * link to nowhere. The words are worth keeping; the link is not.
	 */
	private static function drop_broken_links( string $html ): string {
		return (string) preg_replace_callback(
			'#<a\b([^>]*)>(.*?)</a>#is',
			static function ( array $match ): string {
				preg_match( '/href\s*=\s*(["\'])(.*?)\1/i', $match[1], $href );

				$url = trim( html_entity_decode( $href[2] ?? '' ) );

				return 1 === preg_match( '#^(https?://|mailto:|/|\#)#i', $url )
					? '<a' . $match[1] . '>' . $match[2] . '</a>'
					: $match[2];
			},
			$html
		) ?: $html;
	}

	/**
	 * The same text with the formatting taken off.
	 *
	 * For anywhere a description has to be one plain line: a list column, a
	 * search index, a CSV export, the subject of an email.
	 */
	public static function plain( string $html ): string {
		// Block ends become spaces first, or "one</li><li>two" reads as
		// "onetwo" once the tags are gone.
		// Both ends of a block, not just the closing one: "…inspection</strong><ul>"
		// has no closing block before the list, so the last word of the
		// sentence and the first of the list ran together.
		$text = (string) preg_replace( '#<(p|li|ul|ol|div)\b[^>]*>#i', ' ', $html );
		$text = (string) preg_replace( '#</(p|li|ul|ol|div)>#i', ' ', $text );
		$text = (string) preg_replace( '#<br\s*/?>#i', ' ', $text );
		$text = wp_strip_all_tags( $text );

		// Entities become the characters they stand for first. A description
		// holding only &nbsp; is a blank line, and it does not look like one
		// while it is still six literal characters.
		$text = html_entity_decode( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$text = str_replace( "\u{00A0}", ' ', $text );

		return trim( (string) preg_replace( '/\s+/u', ' ', $text ) );
	}

	/**
	 * Whether a description has anything in it at all.
	 *
	 * Markup on its own is not content: a line holding only an empty list is
	 * an empty line, however many tags it takes to say so.
	 */
	public static function is_empty( string $html ): bool {
		return '' === self::plain( $html ) && ! str_contains( strtolower( $html ), '<img' );
	}
}
