<?php
/**
 * One line of a document being imported.
 *
 * @package PoliteReminder
 */

declare( strict_types=1 );

namespace PoliteReminder\Import;

defined( 'ABSPATH' ) || exit;

final class LineRecord {

	/**
	 * Numbers are decimal strings, as LineInput takes them: nothing here has
	 * been through a float.
	 */
	public function __construct(
		public readonly string $description,
		public readonly string $quantity = '1',
		public readonly string $unit_rate = '0',
		public readonly string $discount_percent = '0',
		public readonly string $tax_rate = '0',
		public readonly ?string $tax_name = null,
		public readonly ?string $unit = null,
	) {}
}
