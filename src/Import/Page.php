<?php
/**
 * One read from a source: some records, and where to carry on from.
 *
 * @package PoliteReminder
 */

declare( strict_types=1 );

namespace PoliteReminder\Import;

defined( 'ABSPATH' ) || exit;

/**
 * @template T
 */
final class Page {

	/**
	 * @param list<T>                                         $records
	 * @param string                                          $after   The cursor to pass to the next read.
	 * @param bool                                            $done    Nothing follows this page.
	 * @param list<array{source_id: string, reason: string, code?: string}> $skipped What the source held and chose not to offer, and why: a sentence, and a Reason.
	 */
	public function __construct(
		public readonly array $records = [],
		public readonly string $after = '',
		public readonly bool $done = true,
		public readonly array $skipped = [],
	) {}
}
