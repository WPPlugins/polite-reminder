<?php
/**
 * Pages a caching plugin must not keep.
 *
 * @package PoliteReminder
 */

declare( strict_types=1 );

namespace PoliteReminder\Support;

defined( 'ABSPATH' ) || exit;

/**
 * The client's copy of a document, and any page an add-on draws for a
 * client, change the moment somebody pays or answers, and say different
 * things to different people.
 * The no-cache headers keep browsers and proxies from keeping them, but a
 * page-caching plugin decides from inside WordPress and reads its own
 * signals: a cached copy showed a paid invoice as still to pay.
 *
 * DONOTCACHEPAGE is read by WP Super Cache, W3 Total Cache, WP Rocket,
 * WP Fastest Cache and most others; LiteSpeed Cache takes an action.
 */
final class PageCache {

	public static function refuse(): void {
		nocache_headers();

		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- the caching plugins' own name for it.
		}

		do_action( 'litespeed_control_set_nocache', 'polite-reminder' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- LiteSpeed Cache's own hook.
	}
}
