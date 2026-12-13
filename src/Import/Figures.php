<?php
/**
 * The little arithmetic a reader needs that Decimal does not do: a
 * percentage and a factor as whole numbers, and division.
 *
 * @package PoliteReminder
 */

declare( strict_types=1 );

namespace PoliteReminder\Import;

use PoliteReminder\Support\Decimal;

defined( 'ABSPATH' ) || exit;

/**
 * Other systems add up in ways this plugin does not: prices with the tax
 * already in them, a percentage on a line, one rate for a whole document.
 * Turning those into lines here takes a division now and then, and Decimal
 * has none.
 *
 * Whole numbers throughout — a float is how a penny is lost. A percentage
 * is worked in ten-thousandths of one per cent, so a hundred per cent is
 * 1,000,000; and one plus a percentage, as a factor to multiply or divide
 * by, is that many millionths.
 */
final class Figures {

	/** A whole number with so many decimal places, as a decimal: places( 1200000, 6 ) is "1.2". */
	public static function places( int $value, int $places ): string {
		$text = str_pad( (string) abs( $value ), $places + 1, '0', STR_PAD_LEFT );

		return ( $value < 0 ? '-' : '' ) . Decimal::tidy( substr( $text, 0, -$places ) . '.' . substr( $text, -$places ) );
	}

	/** An amount divided by a factor given in millionths, to four places. */
	public static function divided( string $amount, int $by ): string {
		$scaled = Decimal::to_minor( $amount, 4 );
		$result = intdiv( abs( $scaled ) * 1000000 + intdiv( $by, 2 ), max( 1, $by ) );

		return self::places( $scaled < 0 ? -$result : $result, 4 );
	}

	/** Two percentages off, one after the other, as one. */
	public static function both( int $first, int $second ): int {
		return $first + $second - intdiv( $first * $second + 500000, 1000000 );
	}

	/**
	 * The rate that turns a base into a tax, as a percentage in
	 * ten-thousandths: rate( 4000000, 20000000 ) is 200000, twenty per cent.
	 * Both in the same units. Nought when there is no base.
	 */
	public static function rate( int $tax, int $base ): int {
		return $base <= 0 ? 0 : intdiv( $tax * 1000000 + intdiv( $base, 2 ), $base );
	}
}
