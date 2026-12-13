<?php
/**
 * The calculated half of a document line.
 *
 * @package PoliteReminder
 */

declare( strict_types=1 );

namespace PoliteReminder\Domain;

defined( 'ABSPATH' ) || exit;

/**
 * Every figure a line contributes, in minor units.
 *
 * All five are stored rather than derived, because every one of them is
 * printed somewhere — on the document, in a list, in a report — and a figure
 * shown must be the figure stored. Recomputing on read is how two screens end
 * up disagreeing by a penny.
 */
final class LineTotals {

	public function __construct(
		public readonly int $subtotal,
		public readonly int $discount_total,
		public readonly int $net_total,
		public readonly int $tax_total,
		public readonly int $gross_total,
	) {}

	public static function zero(): self {
		return new self( 0, 0, 0, 0, 0 );
	}

	/**
	 * @return array<string, int>
	 */
	public function to_row(): array {
		return [
			'subtotal'       => $this->subtotal,
			'discount_total' => $this->discount_total,
			'net_total'      => $this->net_total,
			'tax_total'      => $this->tax_total,
			'gross_total'    => $this->gross_total,
		];
	}
}
