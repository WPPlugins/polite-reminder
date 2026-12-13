<?php
/**
 * Posted form fields, cleaned as they are read.
 *
 * @package PoliteReminder
 */

declare( strict_types=1 );

namespace PoliteReminder\Support;

defined( 'ABSPATH' ) || exit;

/**
 * What a refused form is drawn again from. Each value is cleaned the
 * moment it is read, so nothing raw reaches a transient or a line.
 *
 * The caller has already checked the nonce and the capability.
 */
final class Input {

	/**
	 * The named fields of the posted form, cleaned: the rich-text ones
	 * through the allowlist, the rest as plain text that keeps its line
	 * breaks (an address is typed on several lines).
	 *
	 * Only the names asked for are read. A field that was not posted, or
	 * that came as a list, is left out; nothing else the form sent is looked at.
	 *
	 * @param string[] $names The fields the form is drawn again from.
	 * @param string[] $rich  Those of them that carry formatting.
	 * @return array<string, string>
	 */
	public static function scalars( array $names, array $rich = [] ): array {
		$clean = [];

		foreach ( $names as $name ) {
			$name = sanitize_key( (string) $name );

			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- the caller verified it.
			if ( '' === $name || ! isset( $_POST[ $name ] ) || ! is_scalar( $_POST[ $name ] ) ) {
				continue;
			}

			if ( in_array( $name, $rich, true ) ) {
				// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- the caller verified it; cleaned by RichText::clean().
				$clean[ $name ] = RichText::clean( wp_unslash( (string) $_POST[ $name ] ) );

				continue;
			}

			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- the caller verified it.
			$clean[ $name ] = sanitize_textarea_field( wp_unslash( $_POST[ $name ] ) );
		}

		return $clean;
	}

	/**
	 * The document form's line rows, every field cleaned as the rows are
	 * read (clean_row()): the description through the allowlist, everything
	 * else as one line of text. The figures are read as numbers afterwards.
	 *
	 *
	 * A plain list, in the order the rows were posted. The editor numbers its
	 * rows from 0 in the order shown, so a row's place in the list is its
	 * number; whatever key a form gave a row is not kept.
	 *
	 * @return array<int, array<string, string>>
	 */
	public static function lines(): array {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- the caller verified it; every row goes through clean_row() on this line, and array_values() drops the keys.
		return isset( $_POST['lines'] ) && is_array( $_POST['lines'] ) ? array_values( array_map( [ self::class, 'clean_row' ], wp_unslash( $_POST['lines'] ) ) ) : [];
	}

	/**
	 * A posted list of record ids (people[], attachments[]): whole numbers
	 * above zero, as a plain list. The keys are not kept, and neither is
	 * anything that is not a number.
	 *
	 * @return int[]
	 */
	public static function ids( string $field ): array {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- the caller verified it.
		return isset( $_POST[ $field ] ) && is_array( $_POST[ $field ] ) ? self::whole( map_deep( wp_unslash( $_POST[ $field ] ), 'absint' ) ) : [];
	}

	/**
	 * The record ids a form ticked, posted as field[id]: each id as a whole
	 * number above zero, with '1' beside it. A key that is not an id is not kept.
	 *
	 * @return array<int, string>
	 */
	public static function ticked( string $field ): array {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- the caller verified it.
		$posted = isset( $_POST[ $field ] ) && is_array( $_POST[ $field ] ) ? map_deep( wp_unslash( $_POST[ $field ] ), 'sanitize_text_field' ) : [];
		$ticked = [];

		foreach ( array_keys( $posted ) as $id ) {
			$id = absint( $id );

			if ( $id > 0 ) {
				$ticked[ $id ] = '1';
			}
		}

		return $ticked;
	}

	/**
	 * A list of words for each record, posted as field[id][]: each id as a
	 * whole number above zero, each list plain lines of text. A key that is
	 * not an id is not kept, and neither is anything nested deeper.
	 *
	 * @return array<int, string[]>
	 */
	public static function lists_by_id( string $field ): array {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- the caller verified it.
		$posted = isset( $_POST[ $field ] ) && is_array( $_POST[ $field ] ) ? map_deep( wp_unslash( $_POST[ $field ] ), 'sanitize_text_field' ) : [];
		$lists  = [];

		foreach ( $posted as $id => $list ) {
			$id = absint( $id );

			if ( $id > 0 && is_array( $list ) ) {
				$lists[ $id ] = array_values( array_filter( $list, 'is_string' ) );
			}
		}

		return $lists;
	}

	/**
	 * The whole numbers above zero in a list already cleaned with absint, as
	 * a plain list: no keys kept, nothing nested.
	 *
	 * @param mixed $cleaned
	 * @return int[]
	 */
	public static function whole( $cleaned ): array {
		$ids = [];

		foreach ( (array) $cleaned as $one ) {
			if ( is_int( $one ) && $one > 0 ) {
				$ids[] = $one;
			}
		}

		return $ids;
	}

	/**
	 * One posted line row, cleaned: keys as keys, the description as rich
	 * text, every other field as a line of plain text. Anything that is not
	 * a row comes back as an empty one.
	 *
	 * @param mixed $row What was posted for the row.
	 * @return array<string, string>
	 */
	public static function clean_row( $row ): array {
		$clean = [];

		if ( ! is_array( $row ) ) {
			return $clean;
		}

		foreach ( $row as $field => $value ) {
			if ( ! is_scalar( $value ) ) {
				continue;
			}

			$field = sanitize_key( (string) $field );

			$clean[ $field ] = 'description' === $field ? RichText::clean( (string) $value ) : sanitize_text_field( (string) $value );
		}

		return $clean;
	}
}
