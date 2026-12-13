<?php
/**
 * What a person entered on one line of a document.
 *
 * @package PoliteReminder
 */

declare( strict_types=1 );

namespace PoliteReminder\Domain;

use PoliteReminder\Support\AddedFields;

defined( 'ABSPATH' ) || exit;

/**
 * The typed half of a line, before any arithmetic.
 *
 * Separate from the calculated half on purpose: this is what somebody is
 * responsible for and what a form round-trips, and everything else about a
 * line is worked out from it. Keeping them apart is what makes it impossible
 * to save a total that does not follow from its own inputs.
 */
final class LineInput {

	public const DISCOUNT_NONE    = 'none';
	public const DISCOUNT_PERCENT = 'percent';
	public const DISCOUNT_AMOUNT  = 'amount';

	public const TASK    = 'task';
	public const PRODUCT = 'product';
	public const LABOUR  = 'labour';

	/**
	 * Something bought for the job and passed on: skip hire, materials, a
	 * permit. One figure, the price charged — no rate times a quantity —
	 * under a header of its own, Expenses (the owner, 25 Nov 2026: "Skip
	 * hire" under Tasks with a rate and a quantity read oddly).
	 */
	public const EXPENSE = 'expense';

	/**
	 * What a line can be, in the order the editor offers them.
	 */
	public const KINDS = [ self::TASK, self::PRODUCT, self::LABOUR, self::EXPENSE ];

	/**
	 * @param string $quantity  Decimal string, up to four places.
	 * @param string $unit_rate Decimal string, up to six places.
	 * @param string $tax_rate  Percentage as a decimal string: "20", "17.5", "0".
	 */
	public function __construct(
		/**
		 * The line's identity, kept across saves.
		 *
		 * Lines are replaced wholesale when a document is saved, so the row id
		 * is not stable and anything referring to a line by it is orphaned
		 * the next time somebody presses Save. This is minted once and
		 * carried through the form.
		 */
		public readonly string $uid = '',
		public readonly string $description = '',
		public readonly string $quantity = '1',
		public readonly string $unit_rate = '0',
		public readonly ?string $unit = null,
		public readonly string $discount_type = self::DISCOUNT_NONE,
		public readonly string $discount_percent = '0',
		public readonly int $discount_amount = 0,
		public readonly ?int $tax_rate_id = null,
		public readonly string $tax_rate = '0',
		public readonly ?string $tax_name = null,
		public readonly int $sort_order = 0,
		/**
		 * Task, product, labour or expense. A product carries a unit of its
		 * own; labour is counted in hours; an expense is one figure.
		 */
		public readonly string $kind = self::TASK,
		mixed ...$added,
	) {
		$this->added = $added;
	}

	/**
	 * What add-ons keep on the line, by field (Support\AddedFields). Given
	 * to the constructor by name, as any field is, and read back by name.
	 *
	 * @var array<string, mixed>
	 */
	public readonly array $added;

	/**
	 * A field an add-on keeps on the line: what it holds, or what the field
	 * starts as. Null for a name nothing has added.
	 *
	 * @return mixed
	 */
	public function __get( string $name ) {
		return AddedFields::value( AddedFields::LINE, $name, $this->added );
	}

	public function __isset( string $name ): bool {
		return null !== $this->__get( $name );
	}

	/** Whether the line is part of what the document comes to. */
	public function counts(): bool {
		/**
		 * Filters whether a line is part of what its document comes to:
		 * every line is, unless an add-on says otherwise.
		 *
		 * @param bool      $counts Whether it counts.
		 * @param LineInput $line   The line.
		 */
		return (bool) apply_filters( 'polite_reminder_line_counts', true, $this );
	}

	/**
	 * What follows the quantity where it is printed: "hrs" on labour, a
	 * product's own unit, nothing on a task.
	 *
	 * A task's unit is not shown even when it has one. Lines brought in from
	 * other systems arrive with units nobody here chose, and they were never
	 * printed; a kind is what says a unit is meant to be read.
	 */
	public function unit_word(): string {
		return match ( $this->kind ) {
			self::LABOUR  => '1' === \PoliteReminder\Support\Decimal::tidy( $this->quantity )
				? __( 'hr', 'polite-reminder' )
				: __( 'hrs', 'polite-reminder' ),
			self::PRODUCT => (string) $this->unit,
			default       => '',
		};
	}

	/**
	 * A kind as stored, or a task where it is not one this knows.
	 */
	public static function kind_of( mixed $kind ): string {
		return in_array( $kind, self::KINDS, true ) ? (string) $kind : self::TASK;
	}

	/**
	 * A copy with some fields changed.
	 *
	 * Named-argument unpacking over every property, rather than a constructor
	 * call listing each one. A hand-written copy silently drops whatever it
	 * does not mention, which is exactly how the first note written on a line
	 * vanished the moment the line was saved — the repository rebuilt the
	 * input to renumber it and did not know the field existed. Adding a
	 * property now carries it everywhere by itself.
	 *
	 * @param array<string, mixed> $changes
	 */
	public function with( array $changes ): self {
		$fields = get_object_vars( $this );
		$added  = $fields['added'];

		unset( $fields['added'] );

		// What add-ons keep on it goes across by name with the rest.
		return new self( ...array_merge( $fields, $added, $changes ) );
	}

	public function has_percentage_discount(): bool {
		return self::DISCOUNT_PERCENT === $this->discount_type;
	}

	public function has_fixed_discount(): bool {
		return self::DISCOUNT_AMOUNT === $this->discount_type;
	}

	/**
	 * A line with nothing on it, which a form will always produce a few of.
	 */
	public function is_empty(): bool {
		return \PoliteReminder\Support\RichText::is_empty( $this->description )
			&& ( '0' === trim( $this->unit_rate ) || '' === trim( $this->unit_rate ) );
	}
}
