<?php
/**
 * An estimate, an invoice, or a type of document an add-on names.
 *
 * @package PoliteReminder
 */

declare( strict_types=1 );

namespace PoliteReminder\Domain;

use PoliteReminder\Support\AddedFields;

defined( 'ABSPATH' ) || exit;

/**
 * One document, without its lines.
 *
 * Lines are fetched separately on purpose. A list of two hundred invoices does
 * not want two hundred queries for lines nobody is going to look at, and the
 * totals it does want are already on the row.
 */
final class Document {

	/** How close to its valid-until date an estimate counts as expiring soon. */
	public const EXPIRING_DAYS = 7;

	/**
	 * @param array<string, string> $bill_to Address as it was when issued.
	 */
	public function __construct(
		public readonly ?int $id = null,
		public readonly string $type = DocumentType::ESTIMATE,
		public readonly string $status = DocumentStatus::DRAFT,
		public readonly ?int $parent_id = null,
		public readonly int $client_id = 0,
		public readonly string $number = '',
		public readonly string $number_series = '',
		public readonly int $number_sequence = 0,
		public readonly string $currency = '',
		public readonly ?string $issue_date = null,
		public readonly ?string $valid_until = null,
		/** What happens when this is accepted; '' follows the site setting. */
		public readonly string $accept_action = AcceptAction::INHERIT,
		/** Whether the client is sent to whatever was raised. */
		public readonly bool $accept_redirect = false,
		public readonly ?string $due_date = null,
		public readonly ?string $reference = null,
		public readonly ?string $subject = null,
		public readonly ?string $notes = null,
		public readonly ?string $terms = null,
		public readonly array $bill_to = [],
		/** @var int[] Media library ids, in the order they should be listed. */
		public readonly array $attachments = [],
		public readonly ?string $public_token = null,
		public readonly ?string $access_password = null,
		public readonly ?string $decided_name = null,
		public readonly ?string $decided_ip = null,
		public readonly ?string $decline_reason = null,
		public readonly int $net_total = 0,
		public readonly int $discount_total = 0,
		public readonly int $tax_total = 0,
		public readonly int $gross_total = 0,
		/** What has been received against it, in minor units. */
		public readonly int $paid_total = 0,
		public readonly ?string $sent_at = null,
		public readonly ?string $accepted_at = null,
		public readonly ?string $declined_at = null,
		public readonly ?string $paid_at = null,
		public readonly ?string $created_at = null,
		public readonly ?string $updated_at = null,
		mixed ...$added,
	) {
		$this->added = $added;
	}

	/**
	 * What add-ons keep on the document, by field (Support\AddedFields).
	 * Given to the constructor by name, as any field is, and read back by
	 * name: `$document->some_field`.
	 *
	 * @var array<string, mixed>
	 */
	public readonly array $added;

	/**
	 * A field an add-on keeps on the document: what it holds, or what the
	 * field starts as. Null for a name nothing has added.
	 *
	 * @return mixed
	 */
	public function __get( string $name ) {
		return AddedFields::value( AddedFields::DOCUMENT, $name, $this->added );
	}

	public function __isset( string $name ): bool {
		return null !== $this->__get( $name );
	}

	/**
	 * @param array<string, mixed> $row
	 */
	public static function from_row( array $row ): self {
		$bill_to = $row['bill_to'] ?? null;

		if ( is_string( $bill_to ) ) {
			$decoded = json_decode( $bill_to, true );
			$bill_to = is_array( $decoded ) ? $decoded : [];
		}

		$attachments = $row['attachments'] ?? null;

		if ( is_string( $attachments ) ) {
			$decoded     = json_decode( $attachments, true );
			$attachments = is_array( $decoded ) ? $decoded : [];
		}

		return new self(
			// What add-ons keep on it first: PHP takes an unpacked list only ahead of named arguments.
			...AddedFields::read( AddedFields::DOCUMENT, $row ),
			id: isset( $row['id'] ) ? (int) $row['id'] : null,
			type: (string) ( $row['type'] ?? DocumentType::ESTIMATE ),
			status: (string) ( $row['status'] ?? DocumentStatus::DRAFT ),
			parent_id: isset( $row['parent_id'] ) && '' !== $row['parent_id'] ? (int) $row['parent_id'] : null,
			client_id: (int) ( $row['client_id'] ?? 0 ),
			number: (string) ( $row['number'] ?? '' ),
			number_series: (string) ( $row['number_series'] ?? '' ),
			number_sequence: (int) ( $row['number_sequence'] ?? 0 ),
			currency: strtoupper( (string) ( $row['currency'] ?? '' ) ),
			issue_date: self::date( $row['issue_date'] ?? null ),
			valid_until: self::date( $row['valid_until'] ?? null ),
			due_date: self::date( $row['due_date'] ?? null ),
			reference: self::text( $row['reference'] ?? null ),
			subject: self::text( $row['subject'] ?? null ),
			notes: self::text( $row['notes'] ?? null ),
			terms: self::text( $row['terms'] ?? null ),
			bill_to: is_array( $bill_to ) ? $bill_to : [],
			attachments: self::ids( is_array( $attachments ) ? $attachments : [] ),
			public_token: self::text( $row['public_token'] ?? null ),
			access_password: self::text( $row['access_password'] ?? null ),
			decided_name: self::text( $row['decided_name'] ?? null ),
			decided_ip: self::text( $row['decided_ip'] ?? null ),
			decline_reason: self::text( $row['decline_reason'] ?? null ),
			accept_action: AcceptAction::is_valid( (string) ( $row['accept_action'] ?? '' ) )
				? (string) ( $row['accept_action'] ?? '' )
				: AcceptAction::INHERIT,
			accept_redirect: (bool) ( $row['accept_redirect'] ?? false ),
			net_total: (int) ( $row['net_total'] ?? 0 ),
			discount_total: (int) ( $row['discount_total'] ?? 0 ),
			tax_total: (int) ( $row['tax_total'] ?? 0 ),
			gross_total: (int) ( $row['gross_total'] ?? 0 ),
			paid_total: (int) ( $row['paid_total'] ?? 0 ),
			sent_at: self::text( $row['sent_at'] ?? null ),
			accepted_at: self::text( $row['accepted_at'] ?? null ),
			declined_at: self::text( $row['declined_at'] ?? null ),
			paid_at: self::text( $row['paid_at'] ?? null ),
			created_at: self::text( $row['created_at'] ?? null ),
			updated_at: self::text( $row['updated_at'] ?? null ),
		);
	}

	/**
	 * @return array<string, mixed>
	 */
	public function to_row(): array {
		return [
			'type'               => $this->type,
			'status'             => $this->status,
			'parent_id'          => $this->parent_id,
			'client_id'          => $this->client_id,
			'number'             => $this->number,
			'number_series'      => $this->number_series,
			'number_sequence'    => $this->number_sequence,
			'currency'           => $this->currency,
			'issue_date'         => $this->issue_date,
			'valid_until'        => $this->valid_until,
			'accept_action'      => $this->accept_action,
			'accept_redirect'    => $this->accept_redirect ? 1 : 0,
			'due_date'           => $this->due_date,
			'reference'          => $this->reference,
			'subject'            => $this->subject,
			'notes'              => $this->notes,
			'terms'              => $this->terms,
			'bill_to'            => [] === $this->bill_to ? null : (string) wp_json_encode( $this->bill_to ),
			'attachments'        => [] === $this->attachments ? null : (string) wp_json_encode( $this->attachments ),
			'net_total'          => $this->net_total,
			'discount_total'     => $this->discount_total,
			'tax_total'          => $this->tax_total,
			'gross_total'        => $this->gross_total,
			/*
			 * paid_total is not here on purpose.
			 *
			 * It is written by PaymentRepository, one column at a time, when a
			 * payment is added or taken off. Sending it through an ordinary
			 * save would mean any stale copy of a document — and every screen
			 * holds one for the length of a request — could carry an old total
			 * back over a payment taken since. The same trap save_lines() has,
			 * and this is the one field where the newer value never comes from
			 * the object being saved.
			 */
			/*
			 * Written by an ordinary save, unlike the token. The box on the
			 * screen shows what is set, so what is in it is what is meant —
			 * emptying it is how a password is taken off, and that has to be a
			 * thing a save can do.
			 */
			'access_password'    => $this->access_password,
			'sent_at'            => $this->sent_at,
			'accepted_at'        => $this->accepted_at,
			'declined_at'        => $this->declined_at,
			'paid_at'            => $this->paid_at,
		] + AddedFields::stored( AddedFields::DOCUMENT, $this->added );
	}

	/**
	 * A copy with some fields changed.
	 *
	 * @param array<string, mixed> $changes
	 */
	public function with( array $changes ): self {
		$row       = $this->to_row();
		$row['id'] = $this->id;

		/*
		 * And the fields to_row() leaves out.
		 *
		 * to_row() is what a save writes, and several facts about a document
		 * are deliberately not written by an ordinary save: the address is
		 * minted by token_for(), the decision is recorded by the client's own
		 * page, and paid_total is kept in step by PaymentRepository one column
		 * at a time. Leaving them out of the row is right.
		 *
		 * Leaving them out of a *copy* is not. They are still facts about this
		 * document, and a copy that has forgotten them is a copy that reports
		 * no payments, no address and nobody having accepted anything — which
		 * is what the editing screen was rendering, because it draws the sheet
		 * from $existing->with( $changes ) and the sheet asks the document
		 * what has been paid.
		 */
		foreach ( [ 'public_token', 'decided_name', 'decided_ip', 'decline_reason', 'created_at', 'updated_at' ] as $kept ) {
			$row[ $kept ] = $this->{$kept};
		}

		$row['paid_total'] = $this->paid_total;

		// bill_to and attachments round-trip through JSON in to_row(), so an
		// array handed in here has to survive rather than being re-encoded
		// twice — json_encode of a JSON string is a quoted JSON string, and
		// what comes back out of it is not a list.
		foreach ( [ 'bill_to', 'attachments' ] as $encoded ) {
			if ( ! array_key_exists( $encoded, $changes ) ) {
				continue;
			}

			$row[ $encoded ] = is_array( $changes[ $encoded ] )
				? (string) wp_json_encode( $changes[ $encoded ] )
				: $changes[ $encoded ];

			unset( $changes[ $encoded ] );
		}

		return self::from_row( array_merge( $row, $changes ) );
	}

	public function is_draft(): bool {
		return DocumentStatus::DRAFT === $this->status;
	}

	public function is_issued(): bool {
		return '' !== $this->number;
	}

	/**
	 * An accepted estimate: what an invoice is created from by hand, where
	 * accepting it raised nothing. Whether something has been raised from it
	 * already is the repository's to say.
	 */
	public function can_be_invoiced(): bool {
		return null !== $this->id && DocumentType::ESTIMATE === $this->type && DocumentStatus::ACCEPTED === $this->status;
	}

	/**
	 * Whether the date it was valid until has gone by with no answer.
	 *
	 * Worked out rather than stored, so it is never one scheduled job behind
	 * the calendar. Only a document still waiting on the client can expire.
	 */
	/**
	 * Pending, and running out within so many days: the estimates worth a
	 * nudge before they expire.
	 */
	public function is_expiring( int $days = self::EXPIRING_DAYS, ?string $today = null ): bool {
		if ( DocumentType::ESTIMATE !== $this->type || null === $this->valid_until || ! DocumentStatus::is_open( $this->status ) ) {
			return false;
		}

		$today ??= (string) wp_date( 'Y-m-d' );

		return $this->valid_until >= $today && $this->valid_until <= \PoliteReminder\Support\Dates::shift( $today, '+' . $days . ' days' );
	}

	public function is_expired( ?string $today = null ): bool {
		if ( DocumentType::ESTIMATE !== $this->type ) {
			return false;
		}

		if ( null === $this->valid_until || ! DocumentStatus::is_open( $this->status ) ) {
			return false;
		}

		return $this->valid_until < ( $today ?? (string) wp_date( 'Y-m-d' ) );
	}

	/**
	 * Whether the day it was due to be paid has gone by with no payment.
	 *
	 * The same shape as expiry and a different word, because they are
	 * different facts read from different dates: an estimate runs out of the
	 * day it was valid until, an invoice runs past the day it was due. An
	 * estimate that lapses has cost nothing; an invoice that lapses is money
	 * that has not arrived.
	 *
	 * Worked out rather than stored, for the reason every derived status is:
	 * nothing happens on the due date, so a stored value would be wrong for
	 * however long it had been since a job last ran.
	 */
	public function is_overdue( ?string $today = null ): bool {
		// Only a bill is owed by a date: nothing else has anything of the client's to be late.
		if ( ! DocumentType::is_bill( $this->type ) || null === $this->due_date ) {
			return false;
		}

		/*
		 * Read from the money, not from the stored status.
		 *
		 * It asked whether the status was still open, which meant pending and
		 * nothing else — so a document part paid, or one somebody had marked
		 * paid without the money being recorded, was never late however long
		 * the date had gone by. is_part_paid() already ignores the stored
		 * status and reads the totals; the two disagreeing is what let a
		 * document be part paid and not overdue at the same time.
		 *
		 * Something owed, on a document that has gone out, past the day it was
		 * due. A draft is owed nothing yet and an archived one is out of the
		 * way on purpose.
		 */
		if ( $this->is_draft() || DocumentStatus::ARCHIVED === $this->status ) {
			return false;
		}

		if ( $this->balance() <= 0 || $this->declared_paid() ) {
			return false;
		}

		return $this->due_date < ( $today ?? (string) wp_date( 'Y-m-d' ) );
	}

	/**
	 * Whether it is dated for a day that has not arrived.
	 *
	 * Worked out, like expiry. Nothing sends it when the day comes — that is
	 * still to be built — so the label says the date is ahead rather than
	 * claiming something is queued.
	 */
	public function is_scheduled( ?string $today = null ): bool {
		if ( null === $this->issue_date || DocumentStatus::ARCHIVED === $this->status ) {
			return false;
		}

		return $this->issue_date > ( $today ?? (string) wp_date( 'Y-m-d' ) );
	}

	/**
	 * What is still owed, in minor units.
	 *
	 * Never below zero. An overpayment is somebody else's problem to sort out
	 * and not a negative amount due, which would read on the document as money
	 * owed back and is a different conversation.
	 */
	public function balance(): int {
		return max( 0, $this->gross_total - $this->paid_total );
	}

	public function is_settled(): bool {
		return $this->gross_total > 0 && $this->paid_total >= $this->gross_total;
	}

	/**
	 * Marked paid by hand, with nothing recorded against it.
	 *
	 * Paid is worked out from the money now, and a row still saying paid with
	 * no payments on it is either a document from before that rule or one
	 * something set directly. Taken at its word: somebody said the money
	 * arrived, and there is nothing to contradict them.
	 *
	 * A payment that does not cover the total is a contradiction, and the
	 * money wins — that document is part paid whatever the row says.
	 */
	public function declared_paid(): bool {
		return DocumentStatus::PAID === $this->status && 0 === $this->paid_total;
	}

	/**
	 * Something has been paid, but not all of it.
	 *
	 * The ordinary state of a bill paid in stages, between the first payment
	 * and the last.
	 */
	public function is_part_paid(): bool {
		return $this->paid_total > 0 && ! $this->is_settled();
	}

	/**
	 * What this document's state should be called, derived states included.
	 */
	public function display_status(): string {
		/*
		 * What has been received outranks what somebody set, the same way a
		 * date that has gone by does. A document settled in full is paid
		 * whatever its row says, and one with a payment against it is not
		 * "pending" — it is part paid, which is a different thing to see in a
		 * list.
		 */
		if ( ( $this->is_settled() || $this->declared_paid() ) && ! $this->is_draft() ) {
			return DocumentStatus::PAID;
		}

		/*
		 * Late outranks part paid.
		 *
		 * Both are true of an invoice with a payment against it that has gone
		 * past its date, and a chip holds one word. The one worth showing is
		 * the one somebody has to act on: part paid says money came, overdue
		 * says money is late, and only the second needs doing something about.
		 */
		if ( $this->is_expired() ) {
			return DocumentStatus::EXPIRED;
		}

		if ( $this->is_overdue() ) {
			return DocumentStatus::OVERDUE;
		}

		if ( $this->is_part_paid() && ! $this->is_draft() && DocumentStatus::ARCHIVED !== $this->status ) {
			return DocumentStatus::PART_PAID;
		}

		return $this->status;
	}

	/**
	 * What to call this document before it has a number.
	 */
	public function display_number(): string {
		return '' !== $this->number
			? $this->number
			: sprintf(
				/* translators: %s: the document type, such as "Estimate". */
				__( '%s (draft)', 'polite-reminder' ),
				DocumentType::label( $this->type )
			);
	}

	public function total(): Money {
		return new Money( $this->gross_total, $this->currency );
	}

	/**
	 * A list of media ids, whatever shape it arrived in.
	 *
	 * Positive integers, in order, each one once. The same file attached twice
	 * is one attachment — it is the same file — and a zero is what a lost or
	 * mistyped id casts to, which would draw an entry pointing at nothing.
	 *
	 * @param array<int|string, mixed> $values
	 *
	 * @return int[]
	 */
	private static function ids( array $values ): array {
		$ids = [];

		foreach ( $values as $value ) {
			$id = (int) $value;

			if ( $id > 0 && ! in_array( $id, $ids, true ) ) {
				$ids[] = $id;
			}
		}

		return $ids;
	}

	private static function text( mixed $value ): ?string {
		$value = null === $value ? '' : trim( (string) $value );

		return '' === $value ? null : $value;
	}

	private static function date( mixed $value ): ?string {
		$value = self::text( $value );

		if ( null === $value || str_starts_with( $value, '0000-00-00' ) ) {
			return null;
		}

		return substr( $value, 0, 10 );
	}
}
