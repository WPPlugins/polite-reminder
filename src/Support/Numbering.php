<?php
/**
 * Handing out document numbers.
 *
 * @package PoliteReminder
 */

declare( strict_types=1 );

namespace PoliteReminder\Support;

use PoliteReminder\Domain\DocumentType;
use PoliteReminder\Install\Schema;

defined( 'ABSPATH' ) || exit;

/**
 * The next number in a series, given out once and only once.
 *
 * Two people issuing an invoice in the same second must not be handed the same
 * number. A read-then-write around an option loses that race quietly, and the
 * duplicate is found weeks later by an accountant rather than by anybody who
 * could still explain it. So the increment is a single UPDATE, and the number
 * it produces is read back from the same statement.
 *
 * Numbers are given out when a document is issued, not when a draft is
 * started. An abandoned draft that has already eaten a number leaves a gap in
 * the sequence, and gaps in an invoice sequence are exactly what an auditor
 * asks about.
 */
final class Numbering {

	private const OPTION = 'polite_reminder_numbering';

	/**
	 * Take the next number in a type's series.
	 *
	 * @return array{number: string, series: string, sequence: int}
	 */
	public static function take( string $type, ?string $on = null ): array {
		$series   = self::series( $type, $on );
		$padding  = self::padding( $type );
		$sequence = self::increment( $series );
		$number   = self::render( $series, $sequence, $padding );

		/*
		 * And not a number some document already has.
		 *
		 * The counter and the documents can disagree: numbers come in from
		 * another system with a set of documents, or a business sets the
		 * series to carry on from the wrong place, and either way the counter
		 * is behind what is already filed. Handing out a number twice is the
		 * one mistake here nobody can sort out afterwards — a hand-typed
		 * duplicate is refused on the save, and this is the same rule for the
		 * ones given out automatically.
		 *
		 * The counter is moved past everything in the series in one go rather
		 * than stepped through the gap: a series 400 behind would otherwise
		 * take 400 queries to catch up, once per document issued.
		 */
		if ( self::taken( $number ) ) {
			self::catch_up( $series );

			$sequence = self::increment( $series );
			$number   = self::render( $series, $sequence, $padding );

			/*
			 * Then a short walk, for what the jump could not see: a number
			 * whose middle is not a plain figure, or one taken by another
			 * request between the two statements above.
			 */
			for ( $tries = 0; $tries < 50 && self::taken( $number ); $tries++ ) {
				$sequence = self::increment( $series );
				$number   = self::render( $series, $sequence, $padding );
			}
		}

		return [
			'number'   => $number,
			'series'   => $series,
			'sequence' => $sequence,
		];
	}

	/**
	 * Whether a document already carries this number.
	 */
	private static function taken( string $number ): bool {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table.
		return null !== $wpdb->get_var(
			$wpdb->prepare(
				'SELECT id FROM %i WHERE number = %s LIMIT 1',
				Schema::table( 'documents' ),
				$number
			)
		);
	}

	/**
	 * Move a series past every number already filed under it.
	 *
	 * The figures are read out of the numbers themselves rather than out of
	 * the sequence column: a document brought in from elsewhere has a number
	 * and no sequence, which is exactly the case this exists for.
	 *
	 * GREATEST, so two requests catching up at once cannot wind each other
	 * back. CAST stops at the first character that is not a digit, so a
	 * series with something after the number still reads the figure.
	 */
	private static function catch_up( string $series ): void {
		global $wpdb;

		$at = strpos( $series, '{number}' );

		if ( false === $at ) {
			return;
		}

		$prefix = substr( $series, 0, $at );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table.
		$highest = (int) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT MAX( CAST( SUBSTRING( number, %d ) AS UNSIGNED ) ) FROM %i WHERE number LIKE %s',
				strlen( $prefix ) + 1,
				Schema::table( 'documents' ),
				$wpdb->esc_like( $prefix ) . '%'
			)
		);

		if ( $highest <= 0 ) {
			return;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table.
		$wpdb->query(
			$wpdb->prepare(
				'UPDATE %i SET next_number = GREATEST( next_number, %d ) WHERE series = %s',
				self::table(),
				$highest + 1,
				$series
			)
		);
	}

	/**
	 * What the next number would be, without taking it.
	 *
	 * For showing a draft what it is going to be called. It is a peek, not a
	 * promise: another document issued first will take it.
	 */
	public static function peek( string $type ): string {
		return self::render( self::series( $type ), self::next( $type ), self::padding( $type ) );
	}

	/**
	 * The sequence a series is up to.
	 */
	public static function next( string $type ): int {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table.
		$next = $wpdb->get_var(
			$wpdb->prepare( 'SELECT next_number FROM %i WHERE series = %s', self::table(), self::series( $type ) )
		);

		return null === $next ? 1 : (int) $next;
	}

	/**
	 * The series a type is currently numbering into.
	 *
	 * Date tokens are resolved here, so a format carrying a year produces a
	 * different series each January and the sequence restarts on its own.
	 */
	public static function series( string $type, ?string $on = null ): string {
		$format = self::format( $type );
		// The document's own date where there is one: the series a document belongs to is decided by when it is dated, not when Save was pressed.
		$day    = null === $on ? '' : Dates::say( 'Y-m-d', $on );
		$day    = '' === $day ? (string) wp_date( 'Y-m-d' ) : $day;

		return str_replace(
			[ '{year}', '{yy}', '{month}' ],
			[
				substr( $day, 0, 4 ),
				substr( $day, 2, 2 ),
				substr( $day, 5, 2 ),
			],
			$format
		);
	}

	/**
	 * The fixed part of a series, before the number itself.
	 *
	 * "INV-", or "INV-2026-" where the format carries a year. It is a setting
	 * rather than something typed per document: a series with two prefixes in
	 * it is not a series, and the one place to decide what a business calls
	 * its invoices is the place that decides it for all of them.
	 */
	public static function prefix( string $type ): string {
		$series = self::series( $type );
		$at     = strpos( $series, '{number}' );

		return false === $at ? '' : substr( $series, 0, $at );
	}

	/**
	 * And whatever comes after it, which is usually nothing.
	 */
	public static function suffix( string $type ): string {
		$series = self::series( $type );
		$at     = strpos( $series, '{number}' );

		return false === $at ? '' : substr( $series, $at + strlen( '{number}' ) );
	}

	/**
	 * A number with the series' own prefix and suffix put back around it.
	 *
	 * What somebody typed into the field that shows only the middle. Given
	 * the whole number by a paste — "INV-1126" into a box already labelled
	 * INV- — it is not doubled: reading it as INV-INV-1126 would be obeying
	 * the keystrokes rather than the person.
	 */
	public static function wrap( string $type, string $middle ): string {
		$middle = trim( $middle );

		if ( '' === $middle ) {
			return '';
		}

		$prefix = self::prefix( $type );
		$suffix = self::suffix( $type );

		if ( '' !== $prefix && str_starts_with( $middle, $prefix ) ) {
			$middle = substr( $middle, strlen( $prefix ) );
		}

		if ( '' !== $suffix && str_ends_with( $middle, $suffix ) ) {
			$middle = substr( $middle, 0, -strlen( $suffix ) );
		}

		return $prefix . $middle . $suffix;
	}

	/**
	 * The middle of a number: what is left with the series' own prefix and
	 * suffix taken off.
	 *
	 * A number that does not belong to the current series is returned whole.
	 * Documents arrive from other systems and an add-on's kind of bill keeps
	 * its number when it becomes an invoice, so "does not match the format" is an
	 * ordinary state and not a fault to correct.
	 */
	public static function middle( string $type, string $number ): ?string {
		$prefix = self::prefix( $type );
		$suffix = self::suffix( $type );

		if ( '' === $number ) {
			return '';
		}

		if ( '' !== $prefix && ! str_starts_with( $number, $prefix ) ) {
			return null;
		}

		if ( '' !== $suffix && ! str_ends_with( $number, $suffix ) ) {
			return null;
		}

		$middle = substr( $number, strlen( $prefix ) );

		return '' === $suffix ? $middle : substr( $middle, 0, -strlen( $suffix ) );
	}

	/**
	 * Which series a type numbers into: its own, unless an add-on's type
	 * shares another's (DocumentType::series()). Two types that are one
	 * document under two headings share one, so the number survives the
	 * change — a series each would mean a document changing its name on the
	 * way, or two documents holding the same number under two prefixes.
	 */
	public static function series_type( string $type ): string {
		return DocumentType::series( $type );
	}

	public static function format( string $type ): string {
		$type    = self::series_type( $type );
		$formats = get_option( self::OPTION, [] );
		$format  = is_array( $formats ) ? (string) ( $formats[ $type ]['format'] ?? '' ) : '';

		if ( '' === trim( $format ) || ! str_contains( $format, '{number}' ) ) {
			// A format with nowhere to put the number would hand every
			// document the same name, so a broken setting falls back rather
			// than being obeyed.
			return DocumentType::default_format( $type );
		}

		return $format;
	}

	/**
	 * Set what a series is called, keeping whatever follows the number.
	 *
	 * The screen offers the part before the number, because that is the part
	 * businesses have an opinion about. A format with something after it —
	 * set by a filter, or by hand — keeps it.
	 */
	/**
	 * The part of the format before the number as it is typed, tokens and
	 * all ("INV-{year}-"): what the settings field shows and saves. Showing
	 * the resolved prefix ("INV-2026-") meant any Save of that page wrote
	 * this year into the format, and the series stopped restarting each
	 * January.
	 *
	 * @return array{0: string, 1: string} Before the number, and after it.
	 */
	public static function typed( string $type ): array {
		$format = self::format( $type );
		$at     = strpos( $format, '{number}' );

		return false === $at ? [ '', '' ] : [ substr( $format, 0, $at ), substr( $format, $at + strlen( '{number}' ) ) ];
	}

	public static function set_prefix( string $type, string $prefix, ?int $padding = null ): void {
		$type    = self::series_type( $type );
		$formats = get_option( self::OPTION, [] );
		$formats = is_array( $formats ) ? $formats : [];

		$prefix = trim( $prefix );

		$formats[ $type ] = [
			'format'  => '' === $prefix ? DocumentType::default_format( $type ) : $prefix . '{number}' . self::typed( $type )[1],
			'padding' => null === $padding ? self::padding( $type ) : max( 1, min( 12, $padding ) ),
		];

		update_option( self::OPTION, $formats, false );
	}

	public static function padding( string $type ): int {
		$type    = self::series_type( $type );
		$formats = get_option( self::OPTION, [] );
		$padding = is_array( $formats ) ? (int) ( $formats[ $type ]['padding'] ?? 0 ) : 0;

		return $padding > 0 && $padding <= 12 ? $padding : 4;
	}

	/**
	 * Set where a series should carry on from.
	 *
	 * For an install continuing a sequence that started somewhere else, which
	 * is most of them — a business moving to this plugin has invoice numbers
	 * already and cannot start again at one.
	 */
	public static function set_next( string $type, int $next ): void {
		global $wpdb;

		$series = self::series( $type );
		$next   = max( 1, $next );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table.
		$wpdb->query(
			$wpdb->prepare(
				'INSERT INTO %i (series, next_number) VALUES (%s, %d) '
				. 'ON DUPLICATE KEY UPDATE next_number = %d',
				self::table(),
				$series,
				$next,
				$next
			)
		);
	}

	/**
	 * Take one from the series, atomically.
	 */
	private static function increment( string $series ): int {
		global $wpdb;

		$table = self::table();

		// Two statements, but the one that matters is a single UPDATE: the row
		// is read and written inside it, so two callers cannot both see the
		// same starting value. The INSERT only ever creates a series once, and
		// IGNORE means the loser of that race carries on without an error.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table.
		$wpdb->query( $wpdb->prepare( 'INSERT IGNORE INTO %i (series, next_number) VALUES (%s, 1)', $table, $series ) );

		// Known not to have it, so not asked: each failed try is logged as a database error.
		if ( is_a( $wpdb, 'WP_SQLite_DB' ) ) {
			return self::increment_in_transaction( $series );
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table.
		$moved = $wpdb->query(
			$wpdb->prepare( 'UPDATE %i SET next_number = LAST_INSERT_ID(next_number + 1) WHERE series = %s', $table, $series )
		);

		if ( false === $moved ) {
			return self::increment_in_transaction( $series );
		}

		// LAST_INSERT_ID() with an argument returns what was just stored, so
		// the number this caller was given is one below it.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the counter just moved; a cached answer would be wrong.
		$taken = (int) $wpdb->get_var( 'SELECT LAST_INSERT_ID()' ) - 1;

		return max( 1, $taken );
	}

	/**
	 * The same, for a database without LAST_INSERT_ID( expr ).
	 *
	 * WordPress Playground runs on SQLite, which has no such function: the
	 * UPDATE above failed, LAST_INSERT_ID() then answered with whatever it
	 * last held, and the same number was handed out again and again. Here the
	 * increment and the read share one transaction, which SQLite begins by
	 * taking the write lock, so nobody can move the counter between them.
	 * If even this fails, nothing is handed out: a guessed number is worse
	 * than a refused issue.
	 */
	private static function increment_in_transaction( string $series ): int {
		global $wpdb;

		$table = self::table();

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table, read inside the transaction that moved it.
		$wpdb->query( 'START TRANSACTION' );

		$moved = $wpdb->query( $wpdb->prepare( 'UPDATE %i SET next_number = next_number + 1 WHERE series = %s', $table, $series ) );
		$now   = false === $moved ? null : $wpdb->get_var( $wpdb->prepare( 'SELECT next_number FROM %i WHERE series = %s', $table, $series ) );

		if ( null === $now ) {
			$wpdb->query( 'ROLLBACK' );
			throw new \RuntimeException( 'The number counter could not be advanced: ' . esc_html( $wpdb->last_error ) );
		}

		$wpdb->query( 'COMMIT' );
		// phpcs:enable

		return max( 1, (int) $now - 1 );
	}

	private static function render( string $series, int $sequence, int $padding ): string {
		return str_replace( '{number}', str_pad( (string) $sequence, $padding, '0', STR_PAD_LEFT ), $series );
	}

	private static function table(): string {
		return Schema::table( 'document_counters' );
	}
}
