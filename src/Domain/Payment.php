<?php
/**
 * Money received against a document.
 *
 * @package PoliteReminder
 */

declare( strict_types=1 );

namespace PoliteReminder\Domain;

use PoliteReminder\Support\AddedFields;

defined( 'ABSPATH' ) || exit;

/**
 * One payment.
 *
 * The amount is in minor units and signed. A refund is a payment of a negative
 * amount rather than a second kind of thing: it is the same fact — money moved
 * — and a separate table for it would mean every balance is two sums and one
 * of them eventually gets forgotten.
 */
final class Payment {

	public const CARD     = 'card';
	public const PAYPAL   = 'paypal';
	public const TRANSFER = 'transfer';
	public const CASH     = 'cash';
	public const CHEQUE   = 'cheque';
	public const OTHER    = 'other';

	public function __construct(
		public readonly ?int $id = null,
		public readonly int $document_id = 0,
		public readonly int $amount = 0,
		public readonly ?string $paid_on = null,
		public readonly string $method = self::TRANSFER,
		public readonly string $reference = '',
		public readonly ?string $note = null,
		public readonly int $recorded_by = 0,
		public readonly ?string $created_at = null,
		mixed ...$added,
	) {
		$this->added = $added;
	}

	/**
	 * What add-ons keep on the payment, by field (Support\AddedFields). Given
	 * to the constructor by name, as any field is, and read back by name.
	 *
	 * @var array<string, mixed>
	 */
	public readonly array $added;

	/**
	 * A field an add-on keeps on the payment: what it holds, or what the field
	 * starts as. Null for a name nothing has added.
	 *
	 * @return mixed
	 */
	public function __get( string $name ) {
		return AddedFields::value( AddedFields::PAYMENT, $name, $this->added );
	}

	public function __isset( string $name ): bool {
		return null !== $this->__get( $name );
	}

	/**
	 * @return string[]
	 */
	public static function methods(): array {
		return [ self::TRANSFER, self::CARD, self::PAYPAL, self::CASH, self::CHEQUE, self::OTHER ];
	}

	public static function is_valid_method( string $method ): bool {
		return in_array( $method, self::methods(), true );
	}

	public static function method_label( string $method ): string {
		$label = match ( $method ) {
			self::CARD   => __( 'Card', 'polite-reminder' ),
			self::PAYPAL => __( 'PayPal', 'polite-reminder' ),
			self::CASH   => __( 'Cash', 'polite-reminder' ),
			// Spelled the business's way: a cheque in Britain is a check in the United States.
			self::CHEQUE => 'US' === \PoliteReminder\Support\Region::country() ? __( 'Check', 'polite-reminder' ) : __( 'Cheque', 'polite-reminder' ),
			self::OTHER  => __( 'Other', 'polite-reminder' ),
			default      => __( 'Bank transfer', 'polite-reminder' ),
		};

		/**
		 * Filters what a way of paying is called. An add-on whose payments
		 * carry a method of its own names it here.
		 *
		 * @param string $label  What it is called.
		 * @param string $method The method, as stored.
		 */
		return (string) apply_filters( 'polite_reminder_payment_method_label', $label, $method );
	}

	/**
	 * The method as it reads inside a sentence: "by bank transfer", "by PayPal".
	 *
	 * The labels are capitalised for a list, and the history lower-cased them
	 * to sit in a sentence. Right for a common noun and wrong for a name — it
	 * wrote "by paypal" the day PayPal became a method.
	 */
	public static function method_in_sentence( string $method ): string {
		$label = self::method_label( $method );

		return self::PAYPAL === $method ? $label : \PoliteReminder\Support\Words::in_sentence( $label );
	}

	public function is_refund(): bool {
		return $this->amount < 0;
	}

	/**
	 * @param array<string, mixed> $row
	 */
	public static function from_row( array $row ): self {
		$method = (string) ( $row['method'] ?? self::TRANSFER );

		/*
		 * A payment is made one of the ways in methods(), and one that says
		 * otherwise is read as a transfer — unless an add-on that wrote it
		 * says it is its own, and keeps it as stored.
		 */
		if ( ! self::is_valid_method( $method ) ) {
			/**
			 * Filters what a payment is read as when its stored method is
			 * not one of the known ones. Answering with the stored method
			 * keeps it.
			 *
			 * @param string               $read   The method it is read as.
			 * @param string               $stored The method as stored.
			 * @param array<string, mixed> $row    The stored row.
			 */
			$read   = (string) apply_filters( 'polite_reminder_payment_method_unknown', self::TRANSFER, $method, $row );
			$method = self::is_valid_method( $read ) || $read === $method ? $read : self::TRANSFER;
		}

		return new self(
			// What add-ons keep on it first: PHP takes an unpacked list only ahead of named arguments.
			...AddedFields::read( AddedFields::PAYMENT, $row ),
			id: isset( $row['id'] ) ? (int) $row['id'] : null,
			document_id: (int) ( $row['document_id'] ?? 0 ),
			amount: (int) ( $row['amount'] ?? 0 ),
			paid_on: isset( $row['paid_on'] ) && '' !== (string) $row['paid_on'] ? (string) $row['paid_on'] : null,
			method: $method,
			reference: (string) ( $row['reference'] ?? '' ),
			note: isset( $row['note'] ) && '' !== (string) $row['note'] ? (string) $row['note'] : null,
			recorded_by: (int) ( $row['recorded_by'] ?? 0 ),
			created_at: isset( $row['created_at'] ) && '' !== (string) $row['created_at'] ? (string) $row['created_at'] : null,
		);
	}

	/**
	 * @return array<string, mixed>
	 */
	public function to_row(): array {
		return [
			'document_id' => $this->document_id,
			'amount'      => $this->amount,
			'paid_on'     => $this->paid_on,
			'method'      => $this->method,
			'reference'   => $this->reference,
			'note'        => $this->note,
			'recorded_by' => $this->recorded_by,
		] + AddedFields::stored( AddedFields::PAYMENT, $this->added );
	}
}
