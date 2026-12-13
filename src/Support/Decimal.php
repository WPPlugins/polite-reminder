<?php
/**
 * Exact decimal arithmetic, without floats and without assuming bcmath.
 *
 * @package PoliteReminder
 */

declare( strict_types=1 );

namespace PoliteReminder\Support;

use InvalidArgumentException;

defined( 'ABSPATH' ) || exit;

/**
 * Multiplying a quantity by a rate, exactly.
 *
 * Line totals are quantity times unit rate, and both carry decimals: 2.5 metres
 * at 3.499 a metre. Done in floating point that is 8.7475000000000005 and the
 * penny it rounds to is a coin toss. Done in integers it overflows the moment
 * somebody quotes a large quantity at a sub-penny rate.
 *
 * So the numbers stay strings and the arithmetic is done a digit at a time.
 * bcmath would do the same job, but it is an extension and a plugin cannot
 * assume a host has it — and a second code path that only runs on some hosts is
 * a second code path that only gets tested on some hosts. There is one path.
 * bcmath earns its keep in the tests instead, as something to check against.
 */
final class Decimal {

	/** Digits after the point that a stored value may carry. */
	public const MAX_SCALE = 12;

	/**
	 * The product of two decimal strings, exact, unrounded.
	 */
	public static function multiply( string $a, string $b ): string {
		[ $a_neg, $a_digits, $a_scale ] = self::parse( $a );
		[ $b_neg, $b_digits, $b_scale ] = self::parse( $b );

		$digits = self::multiply_digits( $a_digits, $b_digits );

		return self::compose( $a_neg !== $b_neg, $digits, $a_scale + $b_scale );
	}

	/**
	 * Multiply by a power of ten, exactly — positive places make it bigger.
	 *
	 * Named for what it does rather than which way the point moves, because
	 * "shift by two" reads as either and gets used as both. Percentages need
	 * it: a rate of 20 applied to a value is that value times 20, then times
	 * ten to the minus two. No division anywhere, so there is nothing to round
	 * before the one rounding that is meant to happen.
	 */
	public static function multiply_by_power_of_ten( string $value, int $places ): string {
		[ $negative, $digits, $scale ] = self::parse( $value );

		return self::compose( $negative, $digits, $scale - $places );
	}

	/**
	 * Round to a number of decimal places, half away from zero.
	 *
	 * Half up on the absolute value, which is what invoices are expected to do
	 * and what every accountant checking one will assume.
	 */
	public static function round( string $value, int $scale ): string {
		if ( $scale < 0 ) {
			throw new InvalidArgumentException( 'Scale cannot be negative.' );
		}

		[ $negative, $digits, $current ] = self::parse( $value );

		if ( $current <= $scale ) {
			return self::compose( $negative, $digits, $current );
		}

		$cut  = $current - $scale;
		$keep = substr( $digits, 0, -$cut );
		$keep = '' === $keep ? '0' : $keep;

		// Only the first dropped digit decides, because the digits are exact:
		// there is no accumulated error further down to worry about.
		// Dropping more places than there are digits (0.0005 to two places),
		// the first one dropped is a nought that was never written down.
		$length = strlen( $digits );

		if ( $cut <= $length && (int) $digits[ $length - $cut ] >= 5 ) {
			$keep = self::add_one( $keep );
		}

		return self::compose( $negative, $keep, $scale );
	}

	/**
	 * A decimal string as a whole number of minor units.
	 *
	 * The single rounding step: everything above this is exact, everything
	 * below it is an integer.
	 */
	public static function to_minor( string $value, int $exponent ): int {
		$scaled = self::round( self::multiply_by_power_of_ten( $value, $exponent ), 0 );

		return (int) $scaled;
	}

	/**
	 * Whether a string is a decimal number this class will accept.
	 */
	/**
	 * Trailing zeros off a stored decimal.
	 *
	 * A quantity is stored as 1.0000 and typed as 1. Anywhere a stored number
	 * is shown back to somebody — a field, a printed line, a history entry —
	 * it should be the number they typed, not the shape the column keeps it
	 * in. This had been written out three times, in two views and a screen,
	 * before anything needed it a fourth.
	 */
	public static function tidy( string $value ): string {
		if ( ! str_contains( $value, '.' ) ) {
			return $value;
		}

		$trimmed = rtrim( rtrim( $value, '0' ), '.' );

		return '' === $trimmed ? '0' : $trimmed;
	}

	public static function is_valid( string $value ): bool {
		return 1 === preg_match( '/^-?\d+(\.\d+)?$/', trim( $value ) );
	}

	/**
	 * @return array{0: bool, 1: string, 2: int} Negative, digits, scale.
	 */
	private static function parse( string $value ): array {
		$value = trim( $value );

		if ( '' === $value ) {
			$value = '0';
		}

		if ( ! self::is_valid( $value ) ) {
			throw new InvalidArgumentException( sprintf( '"%s" is not a decimal number.', esc_html( $value ) ) );
		}

		$negative = str_starts_with( $value, '-' );
		$value    = ltrim( $value, '-' );

		[ $whole, $fraction ] = array_pad( explode( '.', $value, 2 ), 2, '' );

		$digits = ltrim( $whole . $fraction, '0' );
		$digits = '' === $digits ? '0' : $digits;

		return [ $negative, $digits, strlen( $fraction ) ];
	}

	/**
	 * Put a digit string back together with a point in it.
	 */
	private static function compose( bool $negative, string $digits, int $scale ): string {
		if ( $scale < 0 ) {
			$digits .= str_repeat( '0', -$scale );
			$scale   = 0;
		}

		$digits = str_pad( $digits, $scale + 1, '0', STR_PAD_LEFT );

		$whole    = substr( $digits, 0, strlen( $digits ) - $scale );
		$fraction = 0 === $scale ? '' : substr( $digits, -$scale );

		$whole = ltrim( $whole, '0' );
		$whole = '' === $whole ? '0' : $whole;

		// One spelling for zero. "0.00" and "0" are the same number, and two
		// spellings of it means two things that fail to compare equal.
		if ( 0 === self::compare_to_zero( $digits ) ) {
			return '0';
		}

		$out = '' === $fraction ? $whole : $whole . '.' . $fraction;

		return $negative ? '-' . $out : $out;
	}

	private static function compare_to_zero( string $digits ): int {
		return '' === ltrim( $digits, '0' ) ? 0 : 1;
	}

	/**
	 * Long multiplication, the way it is done on paper.
	 */
	private static function multiply_digits( string $a, string $b ): string {
		$a_len  = strlen( $a );
		$b_len  = strlen( $b );
		$result = array_fill( 0, $a_len + $b_len, 0 );

		for ( $i = $a_len - 1; $i >= 0; $i-- ) {
			$carry  = 0;
			$a_digit = (int) $a[ $i ];

			for ( $j = $b_len - 1; $j >= 0; $j-- ) {
				$at  = $i + $j + 1;
				$sum = $result[ $at ] + $a_digit * (int) $b[ $j ] + $carry;

				$result[ $at ] = $sum % 10;
				$carry         = intdiv( $sum, 10 );
			}

			$result[ $i ] += $carry;
		}

		$digits = ltrim( implode( '', $result ), '0' );

		return '' === $digits ? '0' : $digits;
	}

	/**
	 * Add one to a digit string, carrying as far as it needs to.
	 */
	private static function add_one( string $digits ): string {
		for ( $i = strlen( $digits ) - 1; $i >= 0; $i-- ) {
			if ( '9' !== $digits[ $i ] ) {
				$digits[ $i ] = (string) ( (int) $digits[ $i ] + 1 );

				return $digits;
			}

			$digits[ $i ] = '0';
		}

		return '1' . $digits;
	}
}
