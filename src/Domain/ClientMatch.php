<?php
/**
 * An existing client that looks like the one being entered.
 *
 * @package PoliteReminder
 */

declare( strict_types=1 );

namespace PoliteReminder\Domain;

defined( 'ABSPATH' ) || exit;

/**
 * A possible duplicate, and why it is thought to be one.
 *
 * The reasons travel with the match on purpose. "Looks like a duplicate" asks
 * someone to go and compare two records themselves; "the same VAT number"
 * lets them decide without leaving the page.
 */
final class ClientMatch {

	/** Two clients cannot share these by accident. */
	public const CERTAIN = 'certain';

	/** The same name once punctuation and legal form are set aside. */
	public const LIKELY = 'likely';

	/**
	 * @param string[] $reasons
	 */
	public function __construct(
		public readonly Client $client,
		public readonly string $confidence,
		public readonly array $reasons,
	) {}

	public function is_certain(): bool {
		return self::CERTAIN === $this->confidence;
	}

	/**
	 * Sort comparator: the strongest match first, then the oldest record,
	 * because the older of two duplicates is usually the one to keep.
	 */
	public static function strongest_first( self $a, self $b ): int {
		if ( $a->confidence !== $b->confidence ) {
			return $a->is_certain() ? -1 : 1;
		}

		return (int) $a->client->id <=> (int) $b->client->id;
	}
}
