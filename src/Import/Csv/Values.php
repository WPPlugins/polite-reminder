<?php
/**
 * What a cell says, read as the thing it is: an amount, a date, a status.
 *
 * @package PoliteReminder
 */

declare( strict_types=1 );

namespace PoliteReminder\Import\Csv;

use PoliteReminder\Domain\DocumentStatus;
use PoliteReminder\Domain\DocumentType;
use PoliteReminder\Domain\Payment;
use PoliteReminder\Support\Countries;

defined( 'ABSPATH' ) || exit;

/**
 * A CSV has no types. "1.234,50", "£1,234.50" and "(1234.5)" are one amount
 * written three ways; "03/04/2026" is March or April depending on who wrote
 * it. Each reader here takes what people and programs actually write, and
 * says nothing — '' or null — rather than guess at what it cannot read.
 */
final class Values {

	public const DAY_FIRST   = 'dmy';
	public const MONTH_FIRST = 'mdy';

	/**
	 * An amount as a plain decimal: "1234.50", "-12.5", or '' when it is not one.
	 *
	 * Where a comma and a point are both there, the later one is the
	 * decimal mark. A comma alone is a decimal mark unless three digits
	 * follow it, which is how thousands are written; a point alone is one
	 * unless there are several.
	 */
	public static function amount( string $cell ): string {
		$text     = trim( $cell );
		$negative = false;

		// Accountants' negatives: (12.50) and 12.50-.
		if ( 1 === preg_match( '/^\((.+)\)$/', $text, $inside ) ) {
			$negative = true;
			$text     = $inside[1];
		}

		$text = (string) preg_replace( '/[^\d.,\-]/u', '', $text );

		if ( str_starts_with( $text, '-' ) || str_ends_with( $text, '-' ) ) {
			$negative = true;
		}

		$text = str_replace( '-', '', $text );

		if ( 1 !== preg_match( '/\d/', $text ) ) {
			return '';
		}

		$point = strrpos( $text, '.' );
		$comma = strrpos( $text, ',' );

		if ( false !== $point && false !== $comma ) {
			$mark = $point > $comma ? '.' : ',';
		} elseif ( false !== $comma ) {
			$mark = 1 === substr_count( $text, ',' ) && 3 !== strlen( $text ) - $comma - 1 ? ',' : '';
		} else {
			$mark = 1 === substr_count( $text, '.' ) ? '.' : '';
		}

		if ( '' === $mark ) {
			$text = str_replace( [ '.', ',' ], '', $text );
		} else {
			$text = str_replace( $mark, '.', str_replace( '.' === $mark ? ',' : '.', '', $text ) );
		}

		$text = trim( $text, '.' ) === $text ? $text : '0' . rtrim( $text, '.' );
		$text = str_starts_with( $text, '.' ) ? '0' . $text : $text;

		if ( 1 !== preg_match( '/^\d+(\.\d+)?$/', $text ) ) {
			return '';
		}

		return ( $negative && 1 === preg_match( '/[1-9]/', $text ) ? '-' : '' ) . $text;
	}

	/**
	 * A day as Y-m-d, or null.
	 *
	 * @param string $order Which comes first where it could be either: DAY_FIRST or MONTH_FIRST.
	 */
	public static function date( string $cell, string $order = self::DAY_FIRST ): ?string {
		$text = trim( $cell );

		if ( '' === $text ) {
			return null;
		}

		// The year first is never in doubt.
		if ( 1 === preg_match( '/^(\d{4})[-\/.](\d{1,2})[-\/.](\d{1,2})(\D|$)/', $text, $found ) ) {
			return self::day( (int) $found[1], (int) $found[2], (int) $found[3] );
		}

		if ( 1 === preg_match( '/^(\d{1,2})[-\/.](\d{1,2})[-\/.](\d{2}|\d{4})(\D|$)/', $text, $found ) ) {
			$year = (int) $found[3];
			$year = $year < 100 ? $year + ( $year > 69 ? 1900 : 2000 ) : $year;

			return self::MONTH_FIRST === $order
				? self::day( $year, (int) $found[1], (int) $found[2] )
				: self::day( $year, (int) $found[2], (int) $found[1] );
		}

		// A month in words: 17 Nov 2026, November 17, 2026, 17-Nov-26.
		if ( 1 === preg_match( '/[a-z]{3}/i', $text ) ) {
			$when = strtotime( str_replace( '-', ' ', $text ) . ' UTC' );

			return false === $when ? null : gmdate( 'Y-m-d', $when );
		}

		return null;
	}

	/**
	 * Which comes first in a file's dates, from the dates themselves: a
	 * first part over twelve is a day, a second part over twelve means the
	 * first was a month. Null when nothing settles it.
	 *
	 * @param string[] $cells
	 */
	public static function date_order( array $cells ): ?string {
		foreach ( $cells as $cell ) {
			if ( 1 !== preg_match( '/^\s*(\d{1,2})[-\/.](\d{1,2})[-\/.]\d{2,4}/', $cell, $found ) ) {
				continue;
			}

			if ( (int) $found[1] > 12 ) {
				return self::DAY_FIRST;
			}

			if ( (int) $found[2] > 12 ) {
				return self::MONTH_FIRST;
			}
		}

		return null;
	}

	/**
	 * A document's status as it is stored here, whether the other system
	 * counted it paid, and anything to say in the History.
	 *
	 * Paid is not a status here — it is worked out from the payments — so a
	 * paid invoice is a pending one the import settles. A word that is not
	 * known is kept in the History and the document left pending: issued,
	 * and in front of somebody who can say what it was.
	 *
	 * @return array{status: string, settled: bool, remark: string}
	 */
	public static function status( string $cell, string $type ): array {
		$word     = strtolower( trim( (string) preg_replace( '/[^a-z ]+/i', ' ', $cell ) ) );
		$word     = (string) preg_replace( '/\s+/', ' ', $word );
		$estimate = DocumentType::ESTIMATE === $type;
		$known    = static fn( string $status, bool $settled = false ): array => [
			'status'  => $status,
			'settled' => $settled,
			'remark'  => '',
		];

		if ( '' === $word ) {
			return $known( DocumentStatus::PENDING );
		}

		if ( in_array( $word, [ 'draft', 'unsent', 'not sent', 'awaiting approval' ], true ) ) {
			return $known( DocumentStatus::DRAFT );
		}

		if ( in_array( $word, [ 'paid', 'paid in full', 'fully paid', 'complete', 'completed', 'closed', 'settled' ], true ) ) {
			return $estimate ? $known( DocumentStatus::ACCEPTED ) : $known( DocumentStatus::PENDING, true );
		}

		if ( in_array( $word, [ 'accepted', 'approved', 'won', 'invoiced', 'converted' ], true ) ) {
			return $known( $estimate ? DocumentStatus::ACCEPTED : DocumentStatus::PENDING );
		}

		if ( in_array( $word, [ 'declined', 'rejected', 'lost', 'refused' ], true ) ) {
			return $known( $estimate ? DocumentStatus::DECLINED : DocumentStatus::ARCHIVED );
		}

		if ( in_array( $word, [ 'sent', 'open', 'unpaid', 'pending', 'outstanding', 'overdue', 'past due', 'due', 'viewed', 'partial', 'partially paid', 'part paid', 'partiallypaid', 'partial deposit', 'awaiting payment', 'authorised', 'authorized', 'submitted', 'expired', 'issued' ], true ) ) {
			return $known( DocumentStatus::PENDING );
		}

		$remark = sprintf(
			/* translators: %s: a document's status as a file named it. */
			__( 'Its status in the file was "%s".', 'polite-reminder' ),
			trim( $cell )
		);

		if ( in_array( $word, [ 'void', 'voided', 'cancelled', 'canceled', 'deleted', 'written off', 'write off', 'archived', 'uncollectible', 'bad debt' ], true ) ) {
			return [
				'status'  => DocumentStatus::ARCHIVED,
				'settled' => false,
				'remark'  => $remark,
			];
		}

		return [
			'status'  => DocumentStatus::PENDING,
			'settled' => false,
			'remark'  => $remark,
		];
	}

	/** How a payment was made, as one of the methods here. */
	public static function method( string $cell ): string {
		$word = strtolower( trim( $cell ) );

		return match ( true ) {
			'' === $word                                                                        => Payment::OTHER,
			str_contains( $word, 'paypal' )                                                     => Payment::PAYPAL,
			1 === preg_match( '/card|stripe|visa|master|amex|credit|debit|square/', $word )    => Payment::CARD,
			1 === preg_match( '/bank|transfer|bacs|wire|ach|eft|sepa|faster|giro/', $word )    => Payment::TRANSFER,
			1 === preg_match( '/che(que|ck)/', $word )                                          => Payment::CHEQUE,
			str_contains( $word, 'cash' )                                                       => Payment::CASH,
			default                                                                             => Payment::OTHER,
		};
	}

	/** A country as its two-letter code, from the code or from its name. '' when it is neither. */
	public static function country( string $cell ): string {
		$text = trim( $cell );

		if ( Countries::is_valid( strtoupper( $text ) ) ) {
			return strtoupper( $text );
		}

		$wanted = strtolower( $text );
		$wanted = [ 'uk' => 'united kingdom', 'usa' => 'united states', 'us' => 'united states', 'great britain' => 'united kingdom', 'england' => 'united kingdom', 'scotland' => 'united kingdom', 'wales' => 'united kingdom' ][ $wanted ] ?? $wanted;

		foreach ( Countries::all() as $code => $name ) {
			if ( strtolower( (string) $name ) === $wanted ) {
				return (string) $code;
			}
		}

		return '';
	}

	private static function day( int $year, int $month, int $day ): ?string {
		return checkdate( $month, $day, $year ) ? sprintf( '%04d-%02d-%02d', $year, $month, $day ) : null;
	}
}
