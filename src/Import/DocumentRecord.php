<?php
/**
 * An estimate or an invoice as another system kept it.
 *
 * @package PoliteReminder
 */

declare( strict_types=1 );

namespace PoliteReminder\Import;

use PoliteReminder\Domain\DocumentStatus;
use PoliteReminder\Domain\DocumentType;

defined( 'ABSPATH' ) || exit;

final class DocumentRecord {

	/**
	 * @param string       $type             A DocumentType.
	 * @param string       $status           A status this plugin stores: draft, pending, accepted, declined or archived.
	 *                                       Paid, part paid, overdue and expired are worked out here from the payments
	 *                                       and the dates, so a source's own word for them is not carried.
	 * @param string       $client_source_id The source's id for the client, '' for none.
	 * @param string       $parent_source_id The source's id for the estimate an invoice was raised from, '' for none.
	 * @param string       $number           As the other system printed it; '' for a draft.
	 * @param LineRecord[] $lines
	 * @param string|null  $expected_total   The total the other system showed, a decimal, for checking ours against.
	 * @param bool         $settled          The other system counted it paid in full, whatever its payments add up to.
	 * @param string       $remark           Something to say in the History that has no field here, e.g. a write-off.
	 * @param string[]     $or_total         Other totals that would be as right as `$expected_total`, for a source
	 *                                       whose stored figure may be one of two things. Ours matching any is a match.
	 * @param ClientRecord|null $client      Who it is for, where the document itself says: a file of invoices names
	 *                                       the client on every row, and there may be no file of clients beside it.
	 *                                       Made the first time it is met, if no client is yet known by that id.
	 * @param bool         $no_items         The other system held no line items for it, whatever `$lines` has: a
	 *                                       reader may still have made lines of its own from figures beside the
	 *                                       document (shipping, a fee). See Importer::paid_over().
	 */
	public function __construct(
		public readonly string $source_id,
		public readonly string $type = DocumentType::INVOICE,
		public readonly string $status = DocumentStatus::DRAFT,
		public readonly string $client_source_id = '',
		public readonly string $parent_source_id = '',
		public readonly string $number = '',
		public readonly string $currency = '',
		public readonly ?string $issue_date = null,
		public readonly ?string $due_date = null,
		public readonly ?string $valid_until = null,
		public readonly ?string $reference = null,
		public readonly ?string $subject = null,
		public readonly ?string $notes = null,
		public readonly ?string $terms = null,
		public readonly array $lines = [],
		public readonly ?string $expected_total = null,
		public readonly bool $settled = false,
		public readonly ?string $created_at = null,
		public readonly string $remark = '',
		public readonly ?ClientRecord $client = null,
		public readonly array $or_total = [],
		public readonly bool $no_items = false,
	) {}
}
