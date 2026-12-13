<?php
/**
 * What the business calls its documents.
 *
 * @package PoliteReminder
 */

declare( strict_types=1 );

namespace PoliteReminder\Support;

defined( 'ABSPATH' ) || exit;

/**
 * One place the noun comes from.
 *
 * A yard sends quotations, an agency sends proposals, a builder sends
 * estimates. It is the same document, and having the client-facing page say
 * Quotation while every screen behind it says Estimate is worse than either
 * word on its own — it reads as two different things.
 *
 * The plural is derived, not asked for. A second field beside every noun was
 * two questions where the reader has one answer, and the answer it wanted was
 * the obvious one almost every time. `pluralise()` handles the cases an "s"
 * alone gets wrong — a sibilant takes "es", a consonant and a "y" take "ies"
 * — and anything it still gets wrong can be corrected with the filter below,
 * which is what a filter is for.
 *
 * The lowercase forms are folded rather than stored, which is right for
 * English and for most of the languages this is likely to meet. A language
 * where case does not work that way can filter them.
 */
final class Words {

	public static function singular(): string {
		$word = trim( (string) Settings::get( 'estimate_noun', '' ) );

		/**
		 * Filters the singular noun for an estimate.
		 *
		 * @param string $word The configured noun.
		 */
		return (string) apply_filters(
			'polite_reminder_estimate_noun',
			'' !== $word ? $word : __( 'Estimate', 'polite-reminder' )
		);
	}

	/**
	 * What an invoice is called, when the business calls it something else.
	 */
	public static function invoice(): string {
		$word = trim( (string) Settings::get( 'invoice_noun', '' ) );

		/**
		 * Filters the noun for an invoice.
		 *
		 * @param string $word The configured noun.
		 */
		return (string) apply_filters(
			'polite_reminder_invoice_noun',
			'' !== $word ? $word : __( 'Invoice', 'polite-reminder' )
		);
	}

	/** The button that makes an invoice from an accepted estimate. */
	public static function create_invoice(): string {
		/* translators: %s: what the business calls an invoice, lower case. */
		return sprintf( __( 'Create %s', 'polite-reminder' ), self::in_sentence( self::invoice() ) );
	}

	public static function plural(): string {
		$configured = trim( (string) Settings::get( 'estimate_noun', '' ) );

		// Only guess for a word somebody actually chose. Left alone, the
		// default plural is a translated string, not English plus an "s".
		$word = '' !== $configured
			? self::pluralise( $configured )
			: __( 'Estimates', 'polite-reminder' );

		/**
		 * Filters the plural noun for estimates.
		 *
		 * @param string $word The configured plural.
		 */
		return (string) apply_filters( 'polite_reminder_estimate_noun_plural', $word );
	}

	public static function lower(): string {
		return self::in_sentence( self::singular() );
	}

	public static function lower_plural(): string {
		return self::in_sentence( self::plural() );
	}

	/**
	 * A name in a sentence with "a" or "an" in front: "an estimate", "a
	 * quotation". The name is the business's own, so the article cannot be
	 * part of a translated string. By the first letter, which is right for
	 * every name anybody has typed here; a language that does it otherwise
	 * filters it.
	 */
	public static function with_article( string $word ): string {
		$word    = self::in_sentence( $word );
		$article = 1 === preg_match( '/^[aeiou]/i', $word ) ? __( 'an', 'polite-reminder' ) : __( 'a', 'polite-reminder' );

		/**
		 * Filters a name with its indefinite article.
		 *
		 * @param string $phrase  "an estimate".
		 * @param string $word    The name as it is written in a sentence.
		 */
		return (string) apply_filters( 'polite_reminder_with_article', $article . ' ' . $word, $word );
	}

	/**
	 * A name such as "Invoice" as it is written inside a sentence.
	 *
	 * Lower case in English. Not in German, where a noun keeps its capital
	 * wherever it stands, and lowercasing it is a spelling mistake.
	 */
	public static function in_sentence( string $word ): string {
		/**
		 * Filters whether a name is lowercased inside a sentence.
		 *
		 * @param bool   $lower Whether to lowercase it. True by default.
		 * @param string $word  The name, as it is written on its own.
		 */
		return apply_filters( 'polite_reminder_lowercase_in_sentence', true, $word ) ? mb_strtolower( $word ) : $word;
	}

	/**
	 * More than one of whatever the business calls it.
	 *
	 * English, and only the three rules that between them cover the words
	 * anybody actually types here: quote, quotation, proposal, estimate,
	 * invoice, survey, quote sheet. A sibilant takes "es" because "quotes"
	 * and "quotees" are not the same mistake; a consonant and a "y" take
	 * "ies" so a survey does not become a "surveys" spelled "surveies".
	 *
	 * Only the last word is inflected — it is "quote sheets", not "quotes
	 * sheet" — and the case of the last letter is followed, so a noun typed
	 * in capitals does not come back with a lowercase ending stuck on it.
	 *
	 * A language this does not suit filters the result rather than fighting
	 * it. There is no rule set here that would be right for more than one.
	 */
	public static function pluralise( string $word ): string {
		$parts = preg_split( '/\s+/', $word ) ?: [ $word ];
		$last  = (string) array_pop( $parts );

		if ( '' === $last ) {
			return $word;
		}

		$lower  = mb_strtolower( $last );
		$suffix = 's';

		if ( 1 === preg_match( '/(s|x|z|ch|sh)$/u', $lower ) ) {
			$suffix = 'es';
		} elseif ( 1 === preg_match( '/[^aeiou]y$/u', $lower ) ) {
			$last   = mb_substr( $last, 0, -1 );
			$suffix = 'ies';
		}

		// Follow the word rather than imposing on it: INVOICE pluralises to
		// INVOICES, not INVOICEs.
		$tail = mb_substr( $last, -1 );

		if ( '' !== $tail && mb_strtoupper( $tail ) === $tail && mb_strtolower( $tail ) !== $tail ) {
			$suffix = mb_strtoupper( $suffix );
		}

		$parts[] = $last . $suffix;

		return implode( ' ', $parts );
	}
}
