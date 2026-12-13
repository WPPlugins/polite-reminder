<?php
/**
 * Something that happened.
 *
 * @package PoliteReminder
 */

declare( strict_types=1 );

namespace PoliteReminder\Domain;

defined( 'ABSPATH' ) || exit;

/**
 * One entry in the trail, whatever it happened to.
 *
 * Immutable by design — there is no with(), because nothing here is ever
 * revised. A trail that can be edited is not a trail.
 *
 * The subject is a kind and an id rather than a foreign key per kind. A
 * client's history and a document's are the same shape: somebody did
 * something at a time, and either wrote a sentence about it or changed some
 * fields. Split across two tables they are the same reading, filtering and
 * counting written twice.
 */
final class Event {

	public const CLIENT   = 'client';
	public const DOCUMENT = 'document';

	/** Somebody wrote it down. Never shown outside the admin. */
	public const TYPE_NOTE = 'note';

	/** The record came into being. */
	public const TYPE_CREATED = 'created';

	/** Fields were edited, and the trail says which. */
	public const TYPE_CHANGE = 'change';

	/** It was given a number and became something that could be sent. */
	public const TYPE_ISSUED = 'issued';

	/** Its status moved, by hand or by the calendar. */
	public const TYPE_STATUS = 'status';

	/**
	 * Money arrived, or was taken back off.
	 *
	 * Its own kind rather than a status. A status says where a document has
	 * got to; a payment is a fact about money, it is the thing an argument
	 * about an invoice is usually about, and filed under "Status" it sat among
	 * entries that answer a different question.
	 */
	public const TYPE_PAYMENT = 'payment';

	/**
	 * Money that went back to the client: a refund, entered as a payment of a
	 * negative amount.
	 *
	 * Apart from a payment rather than under it, and in the colour money
	 * leaving wears in the payments panel. The two read differently at a
	 * glance, which is the whole use of a coloured trail.
	 */
	public const TYPE_CREDIT = 'credit';

	/**
	 * Something was taken off the document: a line or a payment, say.
	 *
	 * Its own kind because it is the one people go back through a history
	 * looking for — what is not here any more, and who took it off. A removed
	 * payment is not a credit either: a credit is money that went back to the
	 * client and shows on the account as such, where a removal says the money
	 * was never there.
	 */
	public const TYPE_DELETED = 'deleted';

	/**
	 * The other side did something: accepted or declined, say.
	 *
	 * Its own kind rather than a change, because it is the only kind nobody
	 * here did — and when you are looking for what the client has actually
	 * done, everything else is noise.
	 */
	public const TYPE_CLIENT = 'client-action';

	/** A file came or went. */
	public const TYPE_FILE = 'file';

	/**
	 * The client opened it, the first time they did.
	 *
	 * Only the first. A view per page load would be a trail of refreshes with
	 * the document's own history somewhere inside it, and the thing actually
	 * worth knowing — that it has been seen at all, and when — is answered
	 * once and then never again.
	 */
	public const TYPE_VIEW = 'view';

	/**
	 * @param array<int, array{label: string, from: string, to: string}>|null $changes
	 */
	public function __construct(
		public readonly ?int $id = null,
		public readonly string $subject_type = self::CLIENT,
		public readonly int $subject_id = 0,
		public readonly ?int $user_id = null,
		public readonly string $type = self::TYPE_NOTE,
		public readonly ?string $body = null,
		public readonly ?array $changes = null,
		public readonly ?string $created_at = null,
	) {}

	public function is_note(): bool {
		return self::TYPE_NOTE === $this->type;
	}

	public function is_change(): bool {
		return self::TYPE_CHANGE === $this->type;
	}

	/**
	 * Who did it.
	 *
	 * Falls back rather than showing a blank: a deleted account should not
	 * erase the fact that somebody did this, and something the system did on
	 * its own should say so rather than look like nobody.
	 */
	public function author(): string {
		if ( null === $this->user_id ) {
			return __( 'System', 'polite-reminder' );
		}

		$user = get_userdata( $this->user_id );

		return $user ? ( $user->display_name ?: $user->user_login ) : __( 'A deleted user', 'polite-reminder' );
	}

	public function author_id(): ?int {
		return $this->user_id;
	}

	/**
	 * @param array<string, mixed> $row
	 */
	public static function from_row( array $row ): self {
		$changes = null;

		if ( ! empty( $row['changes'] ) && is_string( $row['changes'] ) ) {
			$decoded = json_decode( $row['changes'], true );
			$changes = is_array( $decoded ) ? $decoded : null;
		} elseif ( isset( $row['changes'] ) && is_array( $row['changes'] ) ) {
			$changes = $row['changes'];
		}

		return new self(
			id:           isset( $row['id'] ) ? (int) $row['id'] : null,
			subject_type: (string) ( $row['subject_type'] ?? self::CLIENT ),
			subject_id:   (int) ( $row['subject_id'] ?? 0 ),
			user_id:      ! empty( $row['user_id'] ) ? (int) $row['user_id'] : null,
			type:         (string) ( $row['type'] ?? self::TYPE_NOTE ),
			body:         isset( $row['body'] ) && '' !== trim( (string) $row['body'] ) ? (string) $row['body'] : null,
			changes:      $changes,
			created_at:   isset( $row['created_at'] ) ? (string) $row['created_at'] : null,
		);
	}

	/**
	 * @return array<string, mixed>
	 */
	public function to_row(): array {
		return [
			'subject_type' => $this->subject_type,
			'subject_id'   => $this->subject_id,
			'user_id'      => $this->user_id,
			'type'         => $this->type,
			'body'         => $this->body,
			'changes'      => null === $this->changes ? null : (string) wp_json_encode( $this->changes ),
		];
	}
}
