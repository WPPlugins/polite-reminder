<?php
/**
 * A payment as another system kept it.
 *
 * @package PoliteReminder
 */

declare( strict_types=1 );

namespace PoliteReminder\Import;

use PoliteReminder\Domain\Payment;

defined( 'ABSPATH' ) || exit;

final class PaymentRecord {

	/**
	 * @param string $document_source_id The source's id for the invoice it paid.
	 * @param string $amount             A decimal in the invoice's currency; negative for a refund.
	 * @param string $method             One of Payment's methods.
	 */
	public function __construct(
		public readonly string $source_id,
		public readonly string $document_source_id,
		public readonly string $amount,
		public readonly ?string $paid_on = null,
		public readonly string $method = Payment::OTHER,
		public readonly string $reference = '',
		public readonly ?string $note = null,
	) {}
}
