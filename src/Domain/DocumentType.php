<?php
/**
 * The kinds of document.
 *
 * @package PoliteReminder
 */

declare( strict_types=1 );

namespace PoliteReminder\Domain;

use PoliteReminder\Support\Words;

defined( 'ABSPATH' ) || exit;

/**
 * What a document is called, and how it is numbered.
 *
 * They share a table because they share a shape. What differs is the label, the
 * number series, and what is allowed to happen next — and that lives here
 * rather than being scattered through the screens as `if type === invoice`.
 *
 * This plugin has two: an estimate and an invoice. An add-on can name more
 * (`polite_reminder_document_types`), each with what it is called, how it is
 * numbered and whether it is a bill; what such a document does beyond that
 * is the add-on's own to write. A stored document of a type nobody names any
 * more is left alone: no list, total or screen here counts it.
 */
final class DocumentType {

	public const ESTIMATE = 'estimate';
	public const INVOICE  = 'invoice';

	/**
	 * The types an add-on has named, by slug.
	 *
	 * @return array<string, array{label: string, plural: string, format: string, series: string, bill: bool}>
	 */
	public static function added(): array {
		/**
		 * Filters the kinds of document beyond an estimate and an invoice.
		 *
		 * Each is slug => [
		 *   'label'  => what one is called,
		 *   'plural' => what several are called,
		 *   'format' => the number format it starts with, such as "CN-{number}",
		 *   'series' => the type whose number series it shares, or '' for its own,
		 *   'bill'   => whether the client owes it, as they owe an invoice,
		 * ].
		 *
		 * @param array<string, array<string, mixed>> $types
		 */
		$types = (array) apply_filters( 'polite_reminder_document_types', [] );
		$out   = [];

		foreach ( $types as $slug => $type ) {
			$slug = sanitize_key( (string) $slug );

			if ( '' === $slug || self::ESTIMATE === $slug || self::INVOICE === $slug || ! is_array( $type ) ) {
				continue;
			}

			$out[ $slug ] = [
				'label'  => (string) ( $type['label'] ?? $slug ),
				'plural' => (string) ( $type['plural'] ?? $type['label'] ?? $slug ),
				'format' => (string) ( $type['format'] ?? '' ),
				'series' => (string) ( $type['series'] ?? '' ),
				'bill'   => ! empty( $type['bill'] ),
			];
		}

		return $out;
	}

	/**
	 * @return string[]
	 */
	public static function all(): array {
		return array_merge( [ self::ESTIMATE, self::INVOICE ], array_keys( self::added() ) );
	}

	public static function is_valid( string $type ): bool {
		return in_array( $type, self::all(), true );
	}

	/**
	 * A type a document can be stored as.
	 */
	public static function is_stored( string $type ): bool {
		return self::is_valid( $type );
	}

	/**
	 * Whether the client owes this kind, as they owe an invoice: it has a
	 * balance, a date it is due by and payments taken against it.
	 */
	public static function is_bill( string $type ): bool {
		return self::INVOICE === $type || ( self::added()[ $type ]['bill'] ?? false );
	}

	/**
	 * Every kind the client owes: an invoice, and an add-on's that says so.
	 *
	 * @return string[]
	 */
	public static function bills(): array {
		return array_values( array_filter( self::all(), [ self::class, 'is_bill' ] ) );
	}

	public static function label( string $type ): string {
		return match ( true ) {
			self::INVOICE === $type         => Words::invoice(),
			isset( self::added()[ $type ] ) => self::added()[ $type ]['label'],
			default                         => Words::singular(),
		};
	}

	public static function plural( string $type ): string {
		return match ( true ) {
			self::INVOICE === $type         => __( 'Invoices', 'polite-reminder' ),
			isset( self::added()[ $type ] ) => self::added()[ $type ]['plural'],
			default                         => Words::plural(),
		};
	}

	/**
	 * The type whose number series a type numbers into: its own, unless an
	 * add-on's type shares another's so that the number survives a change
	 * from one heading to the other.
	 */
	public static function series( string $type ): string {
		$shared = self::added()[ $type ]['series'] ?? '';

		return '' !== $shared && $shared !== $type && self::is_valid( $shared ) ? $shared : $type;
	}

	/**
	 * The number format a type starts with.
	 *
	 * `{number}` is the sequence; `{year}` and `{yy}` make the series restart
	 * each year, because the series key is the format with the dates already
	 * filled in. Someone wanting EST-2026-0001 gets a fresh run every January
	 * without a scheduled job to reset anything.
	 */
	public static function default_format( string $type ): string {
		$added = self::added()[ $type ]['format'] ?? '';

		if ( '' !== $added && str_contains( $added, '{number}' ) ) {
			return $added;
		}

		return self::ESTIMATE === $type ? 'EST-{number}' : 'INV-{number}';
	}
}
