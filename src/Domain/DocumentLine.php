<?php
/**
 * A stored line of a document.
 *
 * @package PoliteReminder
 */

declare( strict_types=1 );

namespace PoliteReminder\Domain;

use PoliteReminder\Support\AddedFields;

defined( 'ABSPATH' ) || exit;

/**
 * What somebody typed, and what it came to, kept together once stored.
 *
 * The totals are not recalculated on reading. A document issued two years ago
 * has to keep saying what it said, whatever the rates have done since.
 */
final class DocumentLine {

	public function __construct(
		public readonly ?int $id,
		public readonly int $document_id,
		public readonly LineInput $input,
		public readonly LineTotals $totals,
	) {}

	/**
	 * @param array<string, mixed> $row
	 */
	public static function from_row( array $row ): self {
		return new self(
			id: isset( $row['id'] ) ? (int) $row['id'] : null,
			document_id: (int) ( $row['document_id'] ?? 0 ),
			input: new LineInput(
				// What add-ons keep on it first: PHP takes an unpacked list only ahead of named arguments.
				...AddedFields::read( AddedFields::LINE, $row ),
				uid: (string) ( $row['uid'] ?? '' ),
				description: (string) ( $row['description'] ?? '' ),
				quantity: (string) ( $row['quantity'] ?? '1' ),
				unit_rate: (string) ( $row['unit_rate'] ?? '0' ),
				unit: self::text( $row['unit'] ?? null ),
				discount_type: (string) ( $row['discount_type'] ?? LineInput::DISCOUNT_NONE ),
				discount_percent: (string) ( $row['discount_percent'] ?? '0' ),
				discount_amount: (int) ( $row['discount_amount'] ?? 0 ),
				tax_rate_id: isset( $row['tax_rate_id'] ) && '' !== $row['tax_rate_id'] ? (int) $row['tax_rate_id'] : null,
				tax_rate: (string) ( $row['tax_rate'] ?? '0' ),
				tax_name: self::text( $row['tax_name'] ?? null ),
				sort_order: (int) ( $row['sort_order'] ?? 0 ),
				kind: LineInput::kind_of( $row['kind'] ?? null ),
			),
			totals: new LineTotals(
				subtotal: (int) ( $row['subtotal'] ?? 0 ),
				discount_total: (int) ( $row['discount_total'] ?? 0 ),
				net_total: (int) ( $row['net_total'] ?? 0 ),
				tax_total: (int) ( $row['tax_total'] ?? 0 ),
				gross_total: (int) ( $row['gross_total'] ?? 0 ),
			),
		);
	}

	/**
	 * @return array<string, mixed>
	 */
	public function to_row(): array {
		return array_merge(
			[
				'document_id'      => $this->document_id,
				'sort_order'       => $this->input->sort_order,
				'uid'              => $this->input->uid,
				'kind'             => $this->input->kind,
				'description'      => $this->input->description,
				'quantity'         => $this->input->quantity,
				'unit'             => $this->input->unit,
				'unit_rate'        => $this->input->unit_rate,
				'discount_type'    => $this->input->discount_type,
				'discount_percent' => $this->input->discount_percent,
				'discount_amount'  => $this->input->discount_amount,
				'tax_rate_id'      => $this->input->tax_rate_id,
				'tax_rate'         => $this->input->tax_rate,
				'tax_name'         => $this->input->tax_name,
			],
			AddedFields::stored( AddedFields::LINE, $this->input->added ),
			$this->totals->to_row()
		);
	}

	private static function text( mixed $value ): ?string {
		$value = null === $value ? '' : trim( (string) $value );

		return '' === $value ? null : $value;
	}
}
