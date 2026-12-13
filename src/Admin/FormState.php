<?php
/**
 * Carries a rejected submission across a redirect.
 *
 * @package PoliteReminder
 */

declare( strict_types=1 );

namespace PoliteReminder\Admin;

defined( 'ABSPATH' ) || exit;

/**
 * Holds errors and what was typed, for exactly one request.
 *
 * A rejected save still has to answer a POST with a redirect, or refreshing
 * resubmits it. But redirecting throws away the submission — so the work is
 * parked here, keyed to the user, and collected once by the screen that
 * renders next. Query parameters would not do: the values can be long, and a
 * failed address would end up in the browser history.
 */
final class FormState {

	private const TTL = 300;

	private static function key(): string {
		return 'polite_reminder_form_' . get_current_user_id();
	}

	/**
	 * The names of the fields a refused form is drawn again from: the
	 * screen's own list, and any an add-on draws on that form.
	 *
	 * @param string   $form  'document' or 'client'.
	 * @param string[] $names The screen's own fields.
	 * @return string[]
	 */
	public static function fields( string $form, array $names ): array {
		/**
		 * Filters which fields of a refused form are kept, cleaned, to draw
		 * it again. A field not named here is not read from the form.
		 *
		 * @param string[] $names Field names.
		 * @param string   $form  'document' or 'client'.
		 */
		$names = apply_filters( 'polite_reminder_redrawn_fields', $names, $form );

		return array_values( array_filter( (array) $names, 'is_string' ) );
	}

	/**
	 * @param array<string, string> $errors  Message keyed by field name.
	 * @param array<string, mixed>  $values  What was submitted.
	 * @param array<int, array>     $matches Possible duplicates to warn about.
	 */
	public static function stash( array $errors, array $values, array $matches = [] ): void {
		set_transient(
			self::key(),
			[
				'errors'  => $errors,
				'values'  => $values,
				'matches' => $matches,
			],
			self::TTL
		);
	}

	/**
	 * Whether this POST reached PHP's max_input_vars, and so was cut short.
	 *
	 * PHP stops reading a form at that many fields — 1,000 by default, about
	 * 110 lines of an invoice — and drops the rest without a word. Saving
	 * what arrived deleted the lines that did not and lowered the total. A
	 * post with exactly the limit is taken as cut short too: it cannot be
	 * told apart, and refusing it costs one more press of Save.
	 */
	public static function cut_short(): bool {
		$limit = (int) ini_get( 'max_input_vars' );

		if ( $limit <= 0 ) {
			return false;
		}

		$fields = 0;

		array_walk_recursive(
			$_POST, // phpcs:ignore WordPress.Security.NonceVerification.Missing -- counted, not read.
			static function () use ( &$fields ): void {
				++$fields;
			}
		);

		return $fields >= $limit;
	}

	/**
	 * Read and clear. Called once per render; a second call sees nothing,
	 * so a later refresh does not resurrect old errors.
	 *
	 * @return array{errors: array<string, string>, values: array<string, mixed>, matches: array<int, array>}
	 */
	public static function take(): array {
		$stashed = get_transient( self::key() );

		if ( ! is_array( $stashed ) ) {
			return [
				'errors'  => [],
				'values'  => [],
				'matches' => [],
			];
		}

		delete_transient( self::key() );

		return [
			'errors'  => is_array( $stashed['errors'] ?? null ) ? $stashed['errors'] : [],
			'values'  => is_array( $stashed['values'] ?? null ) ? $stashed['values'] : [],
			'matches' => is_array( $stashed['matches'] ?? null ) ? $stashed['matches'] : [],
		];
	}
}
