<?php
/**
 * Work written to the database whole or not at all.
 *
 * @package PoliteReminder
 */

declare( strict_types=1 );

namespace PoliteReminder\Support;

defined( 'ABSPATH' ) || exit;

/**
 * One database transaction around a piece of work, however deeply the work
 * asks for one.
 *
 * MySQL has no nested transactions: a START TRANSACTION inside an open one
 * commits the open one first. Saving a document's lines wants its own, and
 * so does a caller that saves a document and then its lines, so only
 * the outermost call here begins, commits or rolls back; an inner one just
 * runs, and anything it throws rolls back the whole.
 *
 * A request that dies part way — a timeout, a fatal error — closes the
 * connection with the transaction open, and MySQL rolls it back itself.
 */
final class Transaction {

	private static int $depth = 0;

	/**
	 * @template T
	 * @param callable(): T $work
	 * @return T
	 */
	public static function run( callable $work ): mixed {
		global $wpdb;

		if ( self::$depth > 0 ) {
			++self::$depth;

			try {
				return $work();
			} finally {
				--self::$depth;
			}
		}

		$wpdb->query( 'START TRANSACTION' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		self::$depth = 1;

		try {
			$done = $work();
		} catch ( \Throwable $failed ) {
			self::$depth = 0;
			$wpdb->query( 'ROLLBACK' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

			throw $failed;
		}

		self::$depth = 0;
		$wpdb->query( 'COMMIT' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		return $done;
	}

	/**
	 * A write that did not happen, as an error: $wpdb returns false and
	 * carries on, so a line that failed to insert was simply not there.
	 */
	public static function wrote( mixed $result ): void {
		global $wpdb;

		if ( false === $result ) {
			throw new \RuntimeException( 'A database write failed: ' . ( '' !== (string) $wpdb->last_error ? esc_html( (string) $wpdb->last_error ) : 'no reason given' ) );
		}
	}
}
