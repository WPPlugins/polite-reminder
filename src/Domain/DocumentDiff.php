<?php
/**
 * Describing what changed on a document.
 *
 * @package PoliteReminder
 */

declare( strict_types=1 );

namespace PoliteReminder\Domain;

use PoliteReminder\Support\RichText;
use PoliteReminder\Support\Dates;

defined( 'ABSPATH' ) || exit;

/**
 * Turns two versions of a document into something a person can read.
 *
 * The history is for people, so it records "Valid until 30 September to 14
 * October" rather than a column name and a raw date. It is also read months
 * later, in an argument about what was agreed, by somebody who no longer
 * remembers any of it — which is the reason for the two rules below.
 *
 * Nothing here reads a password. That a password was set or taken off is
 * worth recording; what it was is not, and a trail is exactly the place
 * somebody would go looking for it.
 *
 * Long prose is recorded as having changed rather than quoted in full. A set
 * of terms is a page, and two of them in every entry makes a history nobody
 * can read to find the one line that matters.
 */
final class DocumentDiff {

	/** How much of a block of writing goes in the trail before it is cut. */
	private const PROSE = 90;

	/**
	 * @return array<int, array{label: string, from: string, to: string}>
	 */
	public static function between( Document $old, Document $new ): array {
		$changes = [];

		foreach ( self::fields() as $key => $label ) {
			$before = self::render( $key, $old );
			$after  = self::render( $key, $new );

			if ( $before !== $after ) {
				$changes[] = [
					'label' => $label,
					'from'  => $before,
					'to'    => $after,
				];
			}
		}

		return $changes;
	}

	/**
	 * The fields worth a line in the history.
	 *
	 * Status is not among them. It gets an entry of its own, because "what has
	 * this document been through" is the question the trail is opened with,
	 * and a status buried among six other edited fields is a status you have
	 * to hunt for.
	 *
	 * Nor are the totals: they are worked out from the lines, so recording
	 * them as well would report one change twice and invite the two to
	 * disagree.
	 *
	 * @return array<string, string>
	 */
	private static function fields(): array {
		$fields = [
			'type'            => __( 'Document type', 'polite-reminder' ),
			'number'          => __( 'Number', 'polite-reminder' ),
			'subject'         => __( 'Title', 'polite-reminder' ),
			'issue_date'      => __( 'Date', 'polite-reminder' ),
			'valid_until'     => __( 'Valid until', 'polite-reminder' ),
			'due_date'        => __( 'Due', 'polite-reminder' ),
			'reference'       => __( 'Reference', 'polite-reminder' ),
			'accept_action'   => __( 'On acceptance', 'polite-reminder' ),
			'accept_redirect' => __( 'Redirect on acceptance', 'polite-reminder' ),
			'notes'           => __( 'Notes', 'polite-reminder' ),
			'terms'           => __( 'Terms', 'polite-reminder' ),
			'public_token'    => __( 'Link ending', 'polite-reminder' ),
			'access_password' => __( 'Password', 'polite-reminder' ),
		];

		/**
		 * Filters the fields worth a line in a document's history: key =>
		 * what it is called there, in the order they are listed. An add-on
		 * with a field of its own on a document adds it here, and says how
		 * its value reads at polite_reminder_history_value.
		 *
		 * @param array<string, string> $fields
		 */
		return (array) apply_filters( 'polite_reminder_history_fields', $fields );
	}

	private static function render( string $key, Document $document ): string {
		$blank = __( 'not set', 'polite-reminder' );

		/**
		 * Filters how a field's value reads in a document's history. Null
		 * leaves it to be read here: an add-on answers for a field it added
		 * at polite_reminder_history_fields.
		 *
		 * @param string|null $value    The value as it reads, or null.
		 * @param string      $key      The field.
		 * @param Document    $document The version of the document being read.
		 */
		$added = apply_filters( 'polite_reminder_history_value', null, $key, $document );

		if ( is_string( $added ) ) {
			return $added;
		}

		switch ( $key ) {
			/*
			 * Whether, not what. A password on a document is a thing the
			 * sender has to be able to read back, which is why it is stored as
			 * typed — but the history is a different place with different
			 * readers, and nothing that opens the document belongs in it.
			 */
			case 'access_password':
				return null === $document->access_password
					? __( 'none', 'polite-reminder' )
					: __( 'set', 'polite-reminder' );

			case 'type':
				return DocumentType::label( $document->type );

			case 'accept_action':
				return AcceptAction::label( $document->accept_action );

			case 'accept_redirect':
				return $document->{$key}
					? __( 'on', 'polite-reminder' )
					: __( 'off', 'polite-reminder' );

			case 'issue_date':
			case 'valid_until':
			case 'due_date':
				$date = $document->{$key};

				return null === $date
					? $blank
					: Dates::written( $date );

			case 'notes':
			case 'terms':
				return self::shortened( (string) ( $document->{$key} ?? '' ), $blank );

			default:
				$value = $document->{$key} ?? null;

				return ( null === $value || '' === $value ) ? $blank : (string) $value;
		}
	}

	/**
	 * A block of writing, short enough to read in a list.
	 *
	 * Tags out first, then cut on a word: an entry that ends mid-tag would be
	 * escaped into the page as visible markup, and one that ends mid-word
	 * reads as a fault rather than as an abbreviation.
	 */
	private static function shortened( string $html, string $blank ): string {
		$text = RichText::plain( $html );

		if ( '' === $text ) {
			return $blank;
		}

		if ( mb_strlen( $text ) <= self::PROSE ) {
			return $text;
		}

		$cut   = mb_substr( $text, 0, self::PROSE );
		$space = mb_strrpos( $cut, ' ' );

		if ( false !== $space && $space > self::PROSE / 2 ) {
			$cut = mb_substr( $cut, 0, $space );
		}

		return $cut . '…';
	}
}
