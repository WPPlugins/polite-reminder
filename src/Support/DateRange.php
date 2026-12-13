<?php
/**
 * How far back a screen is looking.
 *
 * @package PoliteReminder
 */

declare( strict_types=1 );

namespace PoliteReminder\Support;

defined( 'ABSPATH' ) || exit;

/**
 * The spans a record can be narrowed to, and what each one means as a date.
 *
 * Ordered shortest to longest, because they are offered on a slider and a
 * slider is a line: dragging right has to mean further back, every time, or the
 * control is lying about being a continuum.
 *
 * Six of them, not the nine it started with. A week and a month were stops that
 * would be empty on most clients — a business bills a client a few times a year,
 * and a range that reliably shows nothing teaches you to distrust that end of
 * the track. Five and ten years went for the opposite reason: neither would ever
 * differ from three years or from all time by enough to change an answer.
 *
 * The stops are fixed rather than derived from the data. A list built from what
 * exists — the way the month and client filters on the list screens are built —
 * would put the handle in a different place on every client, and a control that
 * moves between screens is not one you learn.
 */
final class DateRange {

	public const FALLBACK = 'all';

	/**
	 * Every stop, in order, as slug => label.
	 *
	 * @return array<string, string>
	 */
	public static function all(): array {
		return [
			'1m'  => __( 'Last month', 'polite-reminder' ),
			'3m'  => __( 'Last 3 months', 'polite-reminder' ),
			'6m'  => __( 'Last 6 months', 'polite-reminder' ),
			'1y'  => __( 'Last year', 'polite-reminder' ),
			'3y'  => __( 'Last 3 years', 'polite-reminder' ),
			'all' => __( 'All time', 'polite-reminder' ),
		];
	}

	/**
	 * A slug that is one of ours, or the fallback.
	 *
	 * These arrive in a query string, so the question is not what somebody
	 * meant by an unknown one — it is that nobody moving the slider could have
	 * sent it.
	 */
	public static function valid( string $slug ): string {
		return isset( self::all()[ $slug ] ) ? $slug : self::FALLBACK;
	}

	public static function label( string $slug ): string {
		return self::all()[ self::valid( $slug ) ];
	}

	/**
	 * Where this stop sits on the slider.
	 */
	public static function position( string $slug ): int {
		return (int) array_search( self::valid( $slug ), array_keys( self::all() ), true );
	}

	/**
	 * The stop at a position, for reading the slider back.
	 */
	public static function at( int $position ): string {
		$slugs = array_keys( self::all() );

		return $slugs[ $position ] ?? self::FALLBACK;
	}

	/**
	 * The earliest date a stop includes, as Y-m-d.
	 *
	 * Empty for all time, which is the absence of a filter rather than a very
	 * old date — a date would need choosing, and any choice is wrong for the
	 * business that has been going longer than it.
	 *
	 * Counted from the site's today rather than the database server's, so a
	 * span that ends "now" ends when the person reading it thinks it does.
	 */
	public static function since( string $slug ): string {
		$slug = self::valid( $slug );

		if ( self::FALLBACK === $slug ) {
			return '';
		}

		$offsets = [
			'1m' => '-1 month',
			'3m' => '-3 months',
			'6m' => '-6 months',
			'1y' => '-1 year',
			'3y' => '-3 years',
		];

		$today = (string) wp_date( 'Y-m-d' );

		return Dates::shift( $today, $offsets[ $slug ] );
	}
}
