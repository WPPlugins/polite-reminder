<?php
/**
 * How a date is written out.
 *
 * @package PoliteReminder
 */

declare( strict_types=1 );

namespace PoliteReminder\Support;

defined( 'ABSPATH' ) || exit;

/**
 * One format for every date this plugin writes in words.
 *
 * Not WordPress's own date_format setting: that is for a blog, it is "F j, Y"
 * out of the box whatever the site's language, and a quotation and an invoice
 * are documents that go outside the business. It is the plugin's own setting
 * (Localisation › Dates and paper, `Settings::date_format()`), which starts
 * from the country the site is in. It was fixed at "2 September, 2026" until
 * 24 Nov 2026, and a site installed before then keeps that until it chooses.
 */
final class Dates {

	/**
	 * A date in words, from a Y-m-d or a MySQL datetime.
	 */
	public static function written( ?string $date ): string {
		if ( null === $date || '' === trim( $date ) ) {
			return '';
		}

		// A bare date has no time on it, and mysql2date wants one.
		$stamp = 10 === strlen( trim( $date ) ) ? trim( $date ) . ' 00:00:00' : $date;

		return (string) mysql2date( self::format(), $stamp );
	}

	/**
	 * The same, with the time after it.
	 *
	 * For the history, where two entries on one day need telling apart.
	 */
	public static function written_at( ?string $stamp ): string {
		if ( null === $stamp || '' === trim( $stamp ) ) {
			return '';
		}

		return (string) mysql2date( self::format() . ' ' . (string) get_option( 'time_format', 'H:i' ), $stamp );
	}

	/**
	 * A calendar date in any format, as the date it is.
	 *
	 * A stored date is a day, not a moment. Handing wp_date() the timestamp
	 * of its midnight in UTC moved it into the site's time zone first, so
	 * west of Greenwich every such date came out the day before: an email
	 * "due by 29 November" for an invoice due on the 30th, a document dated
	 * the 1st numbered in the previous month's series. Formatted in UTC it is
	 * the day it says, with the month names still in the site's language.
	 */
	public static function say( string $format, ?string $date ): string {
		if ( null === $date || 1 !== preg_match( '/^\d{4}-\d{2}-\d{2}/', trim( $date ) ) ) {
			return '';
		}

		$stamp = strtotime( substr( trim( $date ), 0, 10 ) . ' 00:00:00 UTC' );

		return false === $stamp ? '' : (string) wp_date( $format, $stamp, new \DateTimeZone( 'UTC' ) );
	}

	/**
	 * A calendar date moved by days, weeks, months or years ("+30 days",
	 * "-1 month"), as Y-m-d — counted on the calendar, never through a clock.
	 */
	public static function shift( string $date, string $by ): string {
		$stamp = strtotime( substr( trim( $date ), 0, 10 ) . ' 00:00:00 UTC ' . $by );

		return false === $stamp ? substr( trim( $date ), 0, 10 ) : gmdate( 'Y-m-d', $stamp );
	}

	public static function format(): string {
		/**
		 * Filters how dates are written out.
		 *
		 * @param string $format A PHP date format.
		 */
		return (string) apply_filters( 'polite_reminder_date_format', Settings::date_format() );
	}
}
