<?php
/**
 * Counting tries inside a window of time.
 *
 * @package PoliteReminder
 */

declare( strict_types=1 );

namespace PoliteReminder\Support;

defined( 'ABSPATH' ) || exit;

/**
 * How many times something has been tried since the first try in a window.
 *
 * The window runs from the first try and is not restarted by the ones after
 * it, which a plain counter kept in a transient would do: set_transient()
 * sets the expiry afresh on every write, so a steady trickle of guesses
 * kept the count alive for ever and the limit never lifted. The count and
 * its end are stored together, so this works the same with an object cache
 * as without one.
 */
final class Attempts {

	/** Tries so far in the window, or nought once it has ended. */
	public static function count( string $key ): int {
		$held = get_transient( self::key( $key ) );

		return is_array( $held ) && isset( $held[0], $held[1] ) && (int) $held[1] > time() ? (int) $held[0] : 0;
	}

	/** One more try, opening a window of `$seconds` if none is open. */
	public static function add( string $key, int $seconds ): void {
		$held  = get_transient( self::key( $key ) );
		$until = is_array( $held ) && isset( $held[0], $held[1] ) && (int) $held[1] > time() ? (int) $held[1] : time() + $seconds;
		$count = is_array( $held ) && (int) ( $held[1] ?? 0 ) > time() ? (int) $held[0] : 0;

		set_transient( self::key( $key ), [ $count + 1, $until ], max( 1, $until - time() ) );
	}

	/**
	 * One more try, and whether it is past `$limit` in the window — for the
	 * things that are refused once there have been too many, rather than
	 * counted only when they fail.
	 */
	public static function over( string $key, int $limit, int $seconds ): bool {
		self::add( $key, $seconds );

		return self::count( $key ) > $limit;
	}

	public static function clear( string $key ): void {
		delete_transient( self::key( $key ) );
	}

	/** Short and fixed-length: a transient's name has a length limit. */
	private static function key( string $key ): string {
		return 'pr_tries_' . md5( $key );
	}
}
