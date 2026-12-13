<?php
/**
 * Options every request reads, loaded with the rest.
 *
 * @package PoliteReminder
 */

declare( strict_types=1 );

namespace PoliteReminder\Support;

defined( 'ABSPATH' ) || exit;

/**
 * Puts options read on every request into WordPress's autoloaded set.
 *
 * Several were written with autoload off, so every page of the host site
 * paid a lookup each for a few small values. Writing them differently now
 * does nothing for a site that already has them — update_option() leaves
 * autoload alone when the value is unchanged — so the flag is put right
 * here, once: after that they are in the autoloaded set, and this finds
 * nothing to do without asking the database anything.
 */
final class Autoload {

	/**
	 * The names already put right, itself autoloaded. Without it an option
	 * not yet written — never in the autoloaded set — would be looked for on
	 * every request, which is the cost this exists to remove.
	 */
	private const CHECKED = 'polite_reminder_autoload_checked';

	/**
	 * An option ensure() looks after, read from the autoloaded set.
	 *
	 * get_option() looks a missing option up in the database on every
	 * request — WordPress forgets that it is missing between them — and a
	 * site that has never sent a test email has no such option. Once
	 * ensure() has run, a name it looks after that is not
	 * in the autoloaded set does not exist.
	 */
	public static function read( string $name, mixed $default = false ): mixed {
		if ( ! function_exists( 'wp_set_options_autoload' ) ) {
			return get_option( $name, $default );
		}

		$loaded = wp_load_alloptions();

		return array_key_exists( $name, $loaded ) ? maybe_unserialize( $loaded[ $name ] ) : $default;
	}

	/**
	 * @param string[] $names
	 */
	public static function ensure( array $names ): void {
		if ( ! function_exists( 'wp_set_options_autoload' ) ) {
			return;
		}

		$loaded  = wp_load_alloptions();
		$checked = isset( $loaded[ self::CHECKED ] ) ? (array) maybe_unserialize( $loaded[ self::CHECKED ] ) : [];
		$wrong   = array_values(
			array_filter(
				$names,
				static fn( string $name ): bool => ! array_key_exists( $name, $loaded ) && ! in_array( $name, $checked, true )
			)
		);

		if ( [] === $wrong ) {
			return;
		}

		update_option( self::CHECKED, array_values( array_unique( array_merge( $checked, $wrong ) ) ), true );

		// Only those that exist: one that does not is written autoloaded when it is.
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
		$stored = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT option_name FROM {$wpdb->options} WHERE option_name IN (" . implode( ',', array_fill( 0, count( $wrong ), '%s' ) ) . ')',
				...$wrong
			)
		);

		if ( [] !== $stored ) {
			wp_set_options_autoload( $stored, true );
		}
	}
}
