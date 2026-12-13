<?php
/**
 * Normalised keys used to spot the same client entered twice.
 *
 * @package PoliteReminder
 */

declare( strict_types=1 );

namespace PoliteReminder\Domain;

defined( 'ABSPATH' ) || exit;

/**
 * Turns what someone typed into something two entries can be compared on.
 *
 * The same yard gets entered as "Plymouth Boatyard Ltd", "plymouth boatyard",
 * and "The Plymouth Boat Yard Limited". None of those are equal as strings and
 * all of them are the same customer, so matching happens on a reduced form
 * rather than on the name itself. The original is never touched: it is what
 * appears on the invoice.
 */
final class MatchKey {

	/**
	 * Bump whenever the reduction below changes.
	 *
	 * Stored keys are only comparable to each other while they were built the
	 * same way. Changing the rules without rebuilding leaves old clients keyed
	 * one way and new ones another, and the two never match — which looks
	 * exactly like duplicate detection working, and is not.
	 */
	public const VERSION = 2;

	/**
	 * Legal forms and joining words, dropped before comparing.
	 *
	 * Deliberately broad and deliberately international, because the plugin
	 * has no idea where it is installed. Dropping a word that turns out to be
	 * part of a real name costs a warning someone dismisses; keeping one costs
	 * a duplicate nobody spots.
	 */
	private const NOISE = [
		'the', 'and',
		'ltd', 'limited', 'llp', 'lp', 'llc', 'inc', 'incorporated',
		'corp', 'corporation', 'co', 'company', 'plc', 'holdings', 'group',
		'gmbh', 'mbh', 'ag', 'kg', 'ohg', 'ug',
		'sarl', 'sas', 'sa', 'sprl', 'eurl',
		'bv', 'nv', 'cv', 'vof',
		'oy', 'oyj', 'ab', 'as', 'asa', 'aps', 'kb', 'hb',
		'spa', 'srl', 'snc', 'sas',
		'sl', 'slu', 'sau',
		'pty', 'pte', 'sdn', 'bhd',
		'kk', 'gk',
		'dba', 'ta',
	];

	/**
	 * The shortest reduced name worth matching on.
	 *
	 * Below this the key stops identifying anyone: two letters would pair a
	 * dozen unrelated clients and train people to click through the warning.
	 */
	private const MIN_LENGTH = 3;

	/**
	 * A name reduced to its distinguishing words, or '' if nothing survives.
	 */
	public static function for_name( ?string $name ): string {
		$name = trim( (string) $name );

		if ( '' === $name ) {
			return '';
		}

		if ( function_exists( 'remove_accents' ) ) {
			$name = remove_accents( $name );
		}

		$name = strtolower( $name );
		$name = str_replace( [ '&', '+' ], ' and ', $name );

		// Punctuation carries no meaning here: "o'brien" and "obrien" are one
		// person, and so are "smith-jones" and "smith jones".
		$name = (string) preg_replace( '/[^a-z0-9]+/', ' ', $name );

		$words = array_values( array_filter( explode( ' ', $name ), static fn( string $w ): bool => '' !== $w ) );

		// A run of single letters is a dotted abbreviation that lost its dots:
		// "S.A.R.L." arrives here as "s a r l" and has to become "sarl" before
		// the legal forms below can recognise it.
		$words = self::join_initials( $words );

		$kept = array_values(
			array_filter( $words, static fn( string $word ): bool => ! in_array( $word, self::NOISE, true ) )
		);

		// A name made entirely of noise ("The Company") still has to match
		// something, so fall back to the whole name rather than nothing.
		if ( [] === $kept ) {
			$kept = $words;
		}

		/*
		 * Joined without spaces, because where the spaces fall is exactly what
		 * varies: the same yard is entered as "Boat Yard" and "Boatyard", and
		 * the same person as "O'Brien" and "OBrien". Keeping the words apart
		 * would treat every one of those as a different customer.
		 */
		$key = implode( '', $kept );

		return strlen( $key ) >= self::MIN_LENGTH ? $key : '';
	}

	/**
	 * Collapse runs of single letters into one word.
	 *
	 * @param string[] $words
	 * @return string[]
	 */
	private static function join_initials( array $words ): array {
		$out = [];
		$run = '';

		foreach ( $words as $word ) {
			if ( 1 === strlen( $word ) ) {
				$run .= $word;
				continue;
			}

			if ( '' !== $run ) {
				$out[] = $run;
				$run   = '';
			}

			$out[] = $word;
		}

		if ( '' !== $run ) {
			$out[] = $run;
		}

		return $out;
	}

	/**
	 * A tax number stripped to the characters that identify it.
	 *
	 * "GB 123 456 789", "gb123456789" and "GB-123-456-789" are one registration.
	 */
	public static function for_tax_number( ?string $number ): string {
		$key = strtoupper( (string) preg_replace( '/[^A-Za-z0-9]+/', '', (string) $number ) );

		return strlen( $key ) >= self::MIN_LENGTH ? $key : '';
	}

	/**
	 * An email reduced to what two entries can be compared on.
	 */
	public static function for_email( ?string $email ): string {
		$email = strtolower( trim( (string) $email ) );

		return str_contains( $email, '@' ) ? $email : '';
	}
}
