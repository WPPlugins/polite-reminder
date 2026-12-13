<?php
/**
 * Stylesheets as they are sent, not as they are written.
 *
 * @package PoliteReminder
 */

declare( strict_types=1 );

namespace PoliteReminder\Support;

defined( 'ABSPATH' ) || exit;

/**
 * Comments and indentation taken out of a stylesheet printed into a page.
 *
 * The admin sheet is printed inline on every one of the plugin's screens,
 * where a browser cannot cache it, and nearly half of it was the comments
 * explaining it — 185 KB a page, 101 KB without them. It stays inline rather
 * than becoming a file: where it is printed decides which of core's rules it
 * wins a tie against, and a file of its own would load somewhere else.
 *
 * Only comments and the space around line breaks go. Nothing in these sheets
 * puts an asterisk inside a string or a url(), which is the one place a
 * comment marker could be anything else; tests/css.test.php checks that the
 * rules come out the same.
 */
final class Css {

	public static function compact( string $css ): string {
		$css = (string) preg_replace( '#/\*.*?\*/#s', '', $css );

		return trim( (string) preg_replace( '/\s*\n\s*/', "\n", $css ) );
	}
}
