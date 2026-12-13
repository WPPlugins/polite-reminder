<?php
/**
 * Working out a palette from one colour.
 *
 * @package PoliteReminder
 */

declare( strict_types=1 );

namespace PoliteReminder\Support;

defined( 'ABSPATH' ) || exit;

/**
 * Enough colour arithmetic to build a document palette from a single hex.
 *
 * Somebody picking their brand colour should not also have to pick the four
 * shades around it, or work out whether their text ought to be white. Those
 * are derived, and the ink is chosen by measuring contrast rather than by
 * guessing — a mid-yellow brand with white text on it is unreadable, and it is
 * exactly the case a person picking a colour will not think to check.
 */
final class Colour {

	/**
	 * A hex colour, or an empty string if it is not one.
	 *
	 * Accepts three or six digits, with or without the hash, in either case.
	 */
	public static function normalise( string $value ): string {
		$hex = strtolower( ltrim( trim( $value ), '#' ) );

		if ( 1 === preg_match( '/^[0-9a-f]{3}$/', $hex ) ) {
			$hex = $hex[0] . $hex[0] . $hex[1] . $hex[1] . $hex[2] . $hex[2];
		}

		return 1 === preg_match( '/^[0-9a-f]{6}$/', $hex ) ? '#' . $hex : '';
	}

	/**
	 * @return array{0: int, 1: int, 2: int}
	 */
	private static function rgb( string $hex ): array {
		$hex = self::normalise( $hex );

		if ( '' === $hex ) {
			return [ 0, 0, 0 ];
		}

		return [
			(int) hexdec( substr( $hex, 1, 2 ) ),
			(int) hexdec( substr( $hex, 3, 2 ) ),
			(int) hexdec( substr( $hex, 5, 2 ) ),
		];
	}

	/**
	 * Two colours blended, by weight of the second.
	 *
	 * Mixed in plain sRGB rather than a perceptual space. It is what CSS's own
	 * colour-mix does by default and what every existing shade in this palette
	 * was picked by eye to match, so a derived shade sits where a hand-picked
	 * one would.
	 */
	public static function mix( string $base, string $with, float $weight ): string {
		$weight = max( 0.0, min( 1.0, $weight ) );
		$a      = self::rgb( $base );
		$b      = self::rgb( $with );

		$channels = [];

		foreach ( [ 0, 1, 2 ] as $i ) {
			$channels[] = str_pad(
				dechex( (int) round( $a[ $i ] * ( 1 - $weight ) + $b[ $i ] * $weight ) ),
				2,
				'0',
				STR_PAD_LEFT
			);
		}

		return '#' . implode( '', $channels );
	}

	/**
	 * The same colour at a different lightness, keeping its hue and its bite.
	 *
	 * Mixing towards white does not do this. A navy mixed 92% into white comes
	 * out a neutral grey — the hue survives and the saturation does not, so a
	 * "pale blue" panel reads as a grey one. Moving lightness in HSL keeps the
	 * colour recognisably itself all the way up.
	 */
	public static function at_lightness( string $hex, float $lightness ): string {
		[ $h, $sat ] = self::hsl( $hex );

		return self::from_hsl( $h, $sat, max( 0.0, min( 1.0, $lightness ) ) );
	}

	/**
	 * @return array{0: float, 1: float, 2: float} Hue in degrees, saturation and lightness 0–1.
	 */
	private static function hsl( string $hex ): array {
		[ $r, $g, $b ] = array_map( static fn( int $v ): float => $v / 255, self::rgb( $hex ) );

		$max   = max( $r, $g, $b );
		$min   = min( $r, $g, $b );
		$light = ( $max + $min ) / 2;
		$delta = $max - $min;

		if ( 0.0 === $delta ) {
			return [ 0.0, 0.0, $light ];
		}

		$sat = $delta / ( 1 - abs( 2 * $light - 1 ) );

		$hue = match ( true ) {
			$max === $r => fmod( ( $g - $b ) / $delta, 6 ),
			$max === $g => ( $b - $r ) / $delta + 2,
			default     => ( $r - $g ) / $delta + 4,
		};

		$hue *= 60;

		return [ $hue < 0 ? $hue + 360 : $hue, $sat, $light ];
	}

	private static function from_hsl( float $hue, float $sat, float $light ): string {
		$c = ( 1 - abs( 2 * $light - 1 ) ) * $sat;
		$x = $c * ( 1 - abs( fmod( $hue / 60, 2 ) - 1 ) );
		$m = $light - $c / 2;

		[ $r, $g, $b ] = match ( true ) {
			$hue < 60  => [ $c, $x, 0.0 ],
			$hue < 120 => [ $x, $c, 0.0 ],
			$hue < 180 => [ 0.0, $c, $x ],
			$hue < 240 => [ 0.0, $x, $c ],
			$hue < 300 => [ $x, 0.0, $c ],
			default    => [ $c, 0.0, $x ],
		};

		$out = '';

		foreach ( [ $r, $g, $b ] as $channel ) {
			$out .= str_pad( dechex( (int) round( ( $channel + $m ) * 255 ) ), 2, '0', STR_PAD_LEFT );
		}

		return '#' . $out;
	}

	/**
	 * Relative luminance, as WCAG defines it.
	 */
	public static function luminance( string $hex ): float {
		$channels = [];

		foreach ( self::rgb( $hex ) as $value ) {
			$part       = $value / 255;
			$channels[] = $part <= 0.03928 ? $part / 12.92 : ( ( $part + 0.055 ) / 1.055 ) ** 2.4;
		}

		return 0.2126 * $channels[0] + 0.7152 * $channels[1] + 0.0722 * $channels[2];
	}

	public static function contrast( string $a, string $b ): float {
		$one = self::luminance( $a );
		$two = self::luminance( $b );

		return ( max( $one, $two ) + 0.05 ) / ( min( $one, $two ) + 0.05 );
	}

	/**
	 * The same colour, darkened until it can be read on a pale background.
	 *
	 * A brand colour has two jobs on a document: filling a block, and being
	 * the colour of small text. The second is the one that catches people out
	 * — a yellow that looks fine behind a total is 1.7:1 as a word on white,
	 * which is no word at all. This walks it towards black in small steps and
	 * stops at the first shade that clears the target.
	 */
	public static function readable_on( string $colour, string $background = '#ffffff', float $target = 4.5 ): string {
		$colour = self::normalise( $colour );

		if ( '' === $colour ) {
			return $colour;
		}

		$towards = self::luminance( $background ) > 0.5 ? '#000000' : '#ffffff';

		for ( $step = 0; $step <= 20; $step++ ) {
			$candidate = self::mix( $colour, $towards, $step * 0.05 );

			if ( self::contrast( $candidate, $background ) >= $target ) {
				return $candidate;
			}
		}

		return $towards;
	}

	/**
	 * White or near-black, whichever can actually be read on this colour.
	 */
	public static function readable_ink( string $background, string $dark = '#131822' ): string {
		return self::contrast( $background, '#ffffff' ) >= self::contrast( $background, $dark )
			? '#ffffff'
			: $dark;
	}
}
