<?php
/**
 * Laying out an address for a document.
 *
 * @package PoliteReminder
 */

declare( strict_types=1 );

namespace PoliteReminder\Support;

defined( 'ABSPATH' ) || exit;

/**
 * One shape, and it works wherever the document is going.
 *
 * The town, the county and the postcode each get a line, and the country goes
 * last.
 *
 *     9 Hangar Lane
 *     Plymouth
 *     Devon
 *     PL6 8DW
 *     United Kingdom
 *
 * Which is how an envelope is written and how the Royal Mail asks for it. I
 * combined the last three into "Plymouth, Devon PL6 8DW" on a misreading and
 * was told plainly; it is recorded here because the combined form looks tidier
 * on screen and is the wrong answer.
 *
 * The country is the addition. It was dropped altogether, which is fine until
 * a document leaves the country it was written in.
 *
 * Not per country, with one exception. Getting Britain, America and Germany
 * each exactly right means a table of conventions that is wrong for the fourth
 * country somebody trades with and silently wrong for the fortieth. This is
 * legible everywhere and canonical nowhere, which is the right trade for a
 * document a person reads rather than a machine sorts.
 *
 * The exception is the United States, where the city, state and ZIP code are
 * one line — "Raleigh, NC 27605" — on every envelope and letterhead, and three
 * lines read as an address written by somebody from elsewhere (the owner's
 * decision, 26 Nov 2026).
 *
 *     1120 Oberlin Road
 *     Raleigh, NC 27605
 *     United States
 */
final class PostalAddress {

	/**
	 * The lines of an address, in the order they should be printed.
	 *
	 * @param array<string, string|null> $address
	 * @return string[]
	 */
	public static function lines( array $address, bool $with_country = true ): array {
		$get = static function ( string $key ) use ( $address ): string {
			$value = $address[ $key ] ?? null;

			return is_string( $value ) ? trim( $value ) : '';
		};

		/*
		 * A postcode is a code. Lower case reads as a typo on a document, and
		 * the double spaces people leave when they type one are invisible in a
		 * form field and obvious in print.
		 */
		$postcode = strtoupper( (string) preg_replace( '/\s+/', ' ', $get( 'postcode' ) ) );

		$place = 'US' === strtoupper( $get( 'country' ) )
			? [ self::american( $get( 'city' ), $get( 'region' ), $postcode ) ]
			: [ $get( 'city' ), $get( 'region' ), $postcode ];

		$lines = [
			$get( 'name' ),
			$get( 'line1' ),
			$get( 'line2' ),
			...$place,
		];

		if ( $with_country ) {
			$lines[] = (string) ( Countries::name( $get( 'country' ) ) ?? '' );
		}

		return array_values( array_filter( array_map( 'trim', $lines ), 'strlen' ) );
	}

	/**
	 * "Raleigh, NC 27605": the comma only where there is a city and something
	 * after it, so a missing part leaves no stray punctuation.
	 */
	private static function american( string $city, string $state, string $zip ): string {
		$rest = trim( $state . ' ' . $zip );

		return '' !== $city && '' !== $rest ? $city . ', ' . $rest : $city . $rest;
	}

	/**
	 * What the state line of an address is called where it is: a state in
	 * America and Australia, a province in Canada, a county in Britain and
	 * Ireland, and a region anywhere else.
	 */
	public static function region_label( string $country ): string {
		return match ( strtoupper( $country ) ) {
			'US', 'AU' => __( 'State', 'polite-reminder' ),
			'CA'       => __( 'Province', 'polite-reminder' ),
			'GB', 'IE' => __( 'County', 'polite-reminder' ),
			default    => __( 'Region', 'polite-reminder' ),
		};
	}

	/**
	 * What the code at the end of an address is called where it is: a ZIP
	 * code in America, a postcode in Britain, Ireland, Australia and New
	 * Zealand, and a postal code anywhere else.
	 */
	public static function postcode_label( string $country ): string {
		return match ( strtoupper( $country ) ) {
			'US'                   => __( 'ZIP code', 'polite-reminder' ),
			'GB', 'IE', 'AU', 'NZ' => __( 'Postcode', 'polite-reminder' ),
			default                => __( 'Postal code', 'polite-reminder' ),
		};
	}

	/**
	 * Both, for every country that has its own words, and under '' for the
	 * rest — what the settings screen hands its script so the labels follow
	 * the country as it is picked.
	 *
	 * @return array{region: array<string, string>, postcode: array<string, string>}
	 */
	public static function labels(): array {
		$labels = [ 'region' => [], 'postcode' => [] ];

		foreach ( [ '', 'US', 'AU', 'CA', 'GB', 'IE', 'NZ' ] as $country ) {
			$labels['region'][ $country ]   = self::region_label( $country );
			$labels['postcode'][ $country ] = self::postcode_label( $country );
		}

		return $labels;
	}
}
