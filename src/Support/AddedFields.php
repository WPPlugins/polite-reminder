<?php
/**
 * Fields an add-on keeps on this plugin's own records.
 *
 * @package PoliteReminder
 */

declare( strict_types=1 );

namespace PoliteReminder\Support;

defined( 'ABSPATH' ) || exit;

/**
 * A client, a document, a line, a payment and an entry in the history each
 * have the fields this plugin gives them. An add-on that needs one more on any of them names it
 * here (`polite_reminder_added_fields`) instead of keeping a table of its
 * own beside each: the column is made with the table, the value is read
 * with the record and written with it, and the record hands it back by
 * name. What the field means is the add-on's.
 *
 * With the add-on switched off its fields are not named, so this plugin
 * neither reads nor writes them: a column already there keeps what it holds.
 */
final class AddedFields {

	public const CLIENT   = 'clients';
	public const DOCUMENT = 'documents';
	public const LINE     = 'document_lines';
	public const PAYMENT  = 'payments';
	public const EVENT    = 'events';

	/**
	 * The fields added to a kind of record, by name.
	 *
	 * @return array<string, array{sql: string, cast: string, default: mixed}>
	 */
	public static function of( string $record ): array {
		/**
		 * Filters the fields add-ons keep on a kind of record. Each is
		 * name => [
		 *   'sql'     => the column's definition, such as "tinyint(1) NOT NULL DEFAULT 0",
		 *   'cast'    => 'bool', 'int', 'string' or 'nullable' (a string, or null),
		 *   'default' => what a record reads as where the column holds nothing,
		 * ].
		 *
		 * @param array<string, array<string, mixed>> $fields
		 * @param string                              $record 'clients', 'documents', 'document_lines', 'payments' or 'events'.
		 */
		$fields = (array) apply_filters( 'polite_reminder_added_fields', [], $record );
		$out    = [];

		foreach ( $fields as $name => $field ) {
			$name = sanitize_key( (string) $name );

			if ( '' === $name || ! is_array( $field ) || 1 !== preg_match( '/^[A-Za-z0-9_(), \'.-]+$/', (string) ( $field['sql'] ?? '' ) ) ) {
				continue;
			}

			$cast = (string) ( $field['cast'] ?? 'string' );

			$out[ $name ] = [
				'sql'     => (string) $field['sql'],
				'cast'    => in_array( $cast, [ 'bool', 'int', 'string', 'nullable' ], true ) ? $cast : 'string',
				'default' => $field['default'] ?? null,
			];
		}

		return $out;
	}

	/**
	 * The added fields' values out of a stored row, each as its kind.
	 *
	 * @param array<string, mixed> $row
	 * @return array<string, mixed>
	 */
	public static function read( string $record, array $row ): array {
		$out = [];

		foreach ( self::of( $record ) as $name => $field ) {
			$out[ $name ] = array_key_exists( $name, $row ) && null !== $row[ $name ]
				? self::cast( $row[ $name ], $field['cast'] )
				: $field['default'];
		}

		return $out;
	}

	/**
	 * The added fields as they are stored, from what a record holds.
	 *
	 * @param array<string, mixed> $held
	 * @return array<string, mixed>
	 */
	public static function stored( string $record, array $held ): array {
		$out = [];

		foreach ( self::of( $record ) as $name => $field ) {
			$value = array_key_exists( $name, $held ) ? $held[ $name ] : $field['default'];

			$out[ $name ] = match ( true ) {
				null === $value && 'nullable' === $field['cast'] => null,
				'bool' === $field['cast']                         => $value ? 1 : 0,
				'int' === $field['cast']                          => (int) $value,
				default                                           => (string) $value,
			};
		}

		return $out;
	}

	/**
	 * One added field's value on a record: what it holds, or what the field
	 * starts as. Null for a name nothing has added.
	 *
	 * @param array<string, mixed> $held
	 * @return mixed
	 */
	public static function value( string $record, string $name, array $held ) {
		if ( array_key_exists( $name, $held ) ) {
			return $held[ $name ];
		}

		return self::of( $record )[ $name ]['default'] ?? null;
	}

	/**
	 * The added columns, as lines of a table's definition for dbDelta.
	 */
	public static function columns( string $record ): string {
		$sql = '';

		foreach ( self::of( $record ) as $name => $field ) {
			$sql .= "\n\t\t\t" . $name . ' ' . $field['sql'] . ',';
		}

		return $sql;
	}

	/**
	 * @param mixed $value
	 * @return mixed
	 */
	private static function cast( $value, string $cast ) {
		return match ( $cast ) {
			'bool'  => (bool) $value,
			'int'   => (int) $value,
			default => (string) $value,
		};
	}
}
