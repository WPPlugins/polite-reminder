<?php
/**
 * Where a document has got to.
 *
 * @package PoliteReminder
 */

declare( strict_types=1 );

namespace PoliteReminder\Domain;

defined( 'ABSPATH' ) || exit;

/**
 * The states a document can be in, and what they are called.
 *
 * Four of them are stored, because somebody decided them. Two more are shown
 * but never stored, because nothing decides them: a document does not become
 * expired by anything happening, it becomes expired by a date going by, which
 * no code runs for. Storing those would need a scheduled job whose only purpose
 * is to make a value catch up with the calendar, and which is wrong for however
 * long it has been since it last ran.
 */
final class DocumentStatus {

	/* Stored. */
	public const DRAFT    = 'draft';
	public const PENDING  = 'pending';
	public const ACCEPTED = 'accepted';
	public const DECLINED = 'declined';
	public const PAID     = 'paid';
	public const ARCHIVED = 'archived';

	/* Worked out on reading, never written. */
	public const EXPIRED   = 'expired';
	public const OVERDUE   = 'overdue';

	/*
	 * Money has been received and it is not all of it. Worked out from what
	 * was paid rather than stored, for the same reason expired is: nothing
	 * happens to make a document part paid except a payment arriving, and the
	 * payment is already recorded. A stored copy would be a second answer able
	 * to disagree with the first.
	 */
	public const PART_PAID = 'part_paid';

	/**
	 * The statuses a person can set.
	 *
	 * @return string[]
	 */
	public static function settable( string $type ): array {
		return match ( $type ) {
			DocumentType::ESTIMATE => [ self::DRAFT, self::PENDING, self::ACCEPTED, self::DECLINED, self::ARCHIVED ],
			/*
			 * An invoice is not agreed to, it is paid. Accepted and declined
			 * are answers to a question, and an invoice is not asking one.
			 *
			 * Paid is not on the list either, and that is the point of it: a
			 * document is paid when the money has been recorded against it,
			 * not when somebody says so. Setting it by hand produced a
			 * document reading PAID with a full balance still outstanding —
			 * two facts on one screen disagreeing, and the balance is the one
			 * that is actually owed. Record the payment; the status follows.
			 */
			default => [ self::DRAFT, self::PENDING, self::ARCHIVED ],
		};
	}

	/**
	 * Everything a list can be filtered by, including the derived ones.
	 *
	 * @return string[]
	 */
	public static function filterable( string $type ): array {
		/*
		 * The derived ones differ by kind, because the date they are read
		 * from differs: an estimate runs out of the day it was valid until,
		 * an invoice runs past the day it was due.
		 */
		$derived = DocumentType::ESTIMATE === $type
			? [ self::EXPIRED ]
			/*
			 * Paid is here rather than among the settable ones, because it is
			 * worked out from what has been received. It is still a view — it
			 * is the view most people open the screen for.
			 */
			: [ self::OVERDUE, self::PAID ];

		/*
		 * And part paid, on the kinds that take money. An estimate is not paid
		 * anything — it is agreed to — so offering the filter there would be a
		 * filter that never matches.
		 */
		if ( DocumentType::ESTIMATE !== $type ) {
			$derived[] = self::PART_PAID;
		}

		return array_merge( self::settable( $type ), $derived );
	}

	/**
	 * The statuses this document can be set to now.
	 *
	 * Draft only until it is issued. Once a document has a number it has
	 * been sent somewhere: put back to draft, its link stopped opening for
	 * the client holding it — a paid invoice's own link pointing at a
	 * 404 — and the list called it "Not issued" beside its own number. A
	 * document issued by mistake is archived, not unissued.
	 *
	 * @return string[]
	 */
	public static function choices( Document $document ): array {
		$all = self::settable( $document->type );

		// One already sitting in draft with a number (from before this rule) keeps the choice it shows.
		return $document->is_issued() && self::DRAFT !== $document->status
			? array_values( array_diff( $all, [ self::DRAFT ] ) )
			: $all;
	}

	/** Whether this document can be set to the status now. */
	public static function can_become( Document $document, string $status ): bool {
		return in_array( $status, self::choices( $document ), true );
	}

	public static function is_settable( string $status, string $type ): bool {
		return in_array( $status, self::settable( $type ), true );
	}

	/**
	 * What a status is called.
	 */
	public static function label( string $status, string $type = '' ): string {
		$label = self::plain_label( $status );

		/**
		 * Filters what a status is called on a document of a type. An
		 * add-on's type may read its statuses in words of its own.
		 *
		 * @param string $label  What it is called.
		 * @param string $status The status.
		 * @param string $type   The document's type, or '' where none is in question.
		 */
		return (string) apply_filters( 'polite_reminder_status_label', $label, $status, $type );
	}

	private static function plain_label( string $status ): string {
		return match ( $status ) {
			self::PENDING   => __( 'Pending', 'polite-reminder' ),
			self::ACCEPTED  => __( 'Accepted', 'polite-reminder' ),
			self::DECLINED  => __( 'Declined', 'polite-reminder' ),
			self::PAID      => __( 'Paid', 'polite-reminder' ),
			self::ARCHIVED  => __( 'Archived', 'polite-reminder' ),
			self::EXPIRED   => __( 'Expired', 'polite-reminder' ),
			self::OVERDUE   => __( 'Overdue', 'polite-reminder' ),
			self::PART_PAID => __( 'Part paid', 'polite-reminder' ),
			default         => __( 'Draft', 'polite-reminder' ),
		};
	}

	/**
	 * What each status is trying to tell you, in a sentence.
	 */
	public static function description( string $status, string $type = '' ): string {
		/**
		 * Filters the sentence that says what a status means on a document
		 * of a type.
		 *
		 * @param string $sentence The sentence.
		 * @param string $status   The status.
		 * @param string $type     The document's type, or '' where none is in question.
		 */
		return (string) apply_filters( 'polite_reminder_status_description', self::plain_description( $status, $type ), $status, $type );
	}

	private static function plain_description( string $status, string $type ): string {
		/*
		 * Statements, not descriptions of a mood (the owner, 24 Nov 2026).
		 * Pending is "Issued", not "Sent": a document is pending once it has
		 * its number and its link, whether or not anything has been emailed.
		 */
		if ( self::PENDING === $status && '' !== $type && DocumentType::ESTIMATE !== $type ) {
			return __( 'Issued. Awaiting payment.', 'polite-reminder' );
		}

		return match ( $status ) {
			self::PENDING   => __( 'Issued. Awaiting the client\'s answer.', 'polite-reminder' ),
			self::ACCEPTED  => __( 'Accepted by the client.', 'polite-reminder' ),
			self::DECLINED  => __( 'Declined by the client.', 'polite-reminder' ),
			self::PAID      => __( 'Paid in full.', 'polite-reminder' ),
			self::ARCHIVED  => __( 'Removed from the list. The record is kept.', 'polite-reminder' ),
			self::EXPIRED   => __( 'Not answered by its valid-until date.', 'polite-reminder' ),
			self::OVERDUE   => __( 'Unpaid after its due date.', 'polite-reminder' ),
			self::PART_PAID => __( 'Part of the total has been paid.', 'polite-reminder' ),
			default         => __( 'Not issued. The client cannot open it.', 'polite-reminder' ),
		};
	}

	/**
	 * The tint a status is shown in, from the shared palette.
	 */
	public static function tone( string $status ): string {
		return match ( $status ) {
			self::PENDING   => 'blue',
			self::ACCEPTED  => 'green',
			self::PAID      => 'green',
			self::DECLINED  => 'red',
			self::EXPIRED   => 'amber',
			// Redder than expired, because an estimate running out costs
			// nothing and an invoice running late is money that has not come.
			self::OVERDUE   => 'red',
			self::ARCHIVED  => 'purple',
			/*
			 * Amber. Money has come and more is owed, which is neither the
			 * green of settled nor the red of nothing arriving — it is the
			 * halfway state, and amber is what this palette says halfway in.
			 */
			self::PART_PAID => 'amber',
			default         => 'grey',
		};
	}

	/**
	 * Whether a document in this state is still waiting on the client.
	 *
	 * Which is what makes it capable of expiring: an accepted estimate does
	 * not stop being accepted because the date it was valid until went by.
	 */
	public static function is_open( string $status ): bool {
		return self::PENDING === $status;
	}

	/**
	 * Where an archived document should go back to.
	 *
	 * Archiving is a single status, so the decision it replaces would normally
	 * be lost. It does not have to be: the document already records when it
	 * was sent, accepted or declined, and those timestamps say where it had
	 * got to. Restoring reads them rather than guessing at Draft.
	 */
	public static function restored( Document $document ): string {
		/*
		 * Not paid, however it was once marked. Paid is worked out from the
		 * money now, so restoring a document to it would write a status
		 * nothing can maintain — and if the money is there, the document
		 * shows paid without being told to.
		 */
		if ( null !== $document->paid_at && DocumentType::ESTIMATE === $document->type ) {
			return self::PAID;
		}

		if ( null !== $document->accepted_at ) {
			return self::ACCEPTED;
		}

		if ( null !== $document->declined_at ) {
			return self::DECLINED;
		}

		return null !== $document->sent_at ? self::PENDING : self::DRAFT;
	}
}
