<?php
/**
 * What happens when a client says yes.
 *
 * @package PoliteReminder
 */

declare( strict_types=1 );

namespace PoliteReminder\Domain;

use PoliteReminder\Support\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Which document an accepted estimate raises.
 *
 * One question, and only one. Whether the client is then sent to what was
 * raised is a second question with its own answer — see Document's
 * accept_redirect — because it is not a choice between them: being redirected
 * to whichever document was raised is a perfectly ordinary thing to want, and
 * the first version of this made it unsayable by putting "redirect" in the
 * same list as the documents and making them exclusive.
 *
 * INHERIT is the default and is not the same as any of the others: it means
 * "whatever the settings say", so changing the setting later moves every
 * estimate that never had an opinion, and only those.
 */
final class AcceptAction {

	/** Whatever the site setting says. */
	public const INHERIT = '';

	/** An invoice. */
	public const INVOICE = 'invoice';

	/** Nothing. The estimate is accepted and that is all. */
	public const NONE = 'none';

	/**
	 * The actions an add-on has added, by slug: each raises a type of
	 * document of the add-on's own.
	 *
	 * @return array<string, array{raises: string, label: string, phrase: string, description: string}>
	 */
	private static function added(): array {
		/**
		 * Filters what else accepting an estimate can create, beyond an
		 * invoice or nothing. Each is slug => [
		 *   'raises'      => the type of document it creates,
		 *   'label'       => what the choice is called,
		 *   'phrase'      => the same inside a sentence, such as "an order confirmation",
		 *   'description' => a sentence under the choice,
		 * ]. Whether the editor offers one is polite_reminder_accept_actions.
		 *
		 * @param array<string, array<string, string>> $actions
		 */
		$actions = (array) apply_filters( 'polite_reminder_accept_action_types', [] );
		$out     = [];

		foreach ( $actions as $slug => $action ) {
			$slug = sanitize_key( (string) $slug );

			if ( '' === $slug || in_array( $slug, [ self::INHERIT, self::INVOICE, self::NONE ], true ) || ! is_array( $action ) ) {
				continue;
			}

			$out[ $slug ] = [
				'raises'      => (string) ( $action['raises'] ?? '' ),
				'label'       => (string) ( $action['label'] ?? $slug ),
				'phrase'      => (string) ( $action['phrase'] ?? $action['label'] ?? $slug ),
				'description' => (string) ( $action['description'] ?? '' ),
			];
		}

		return $out;
	}

	/**
	 * @return string[]
	 */
	public static function all(): array {
		return array_merge( [ self::INHERIT, self::INVOICE ], array_keys( self::added() ), [ self::NONE ] );
	}

	/**
	 * The choices the estimate editor offers, in order.
	 *
	 * @return string[]
	 */
	public static function offered(): array {
		/**
		 * Filters the choices of what accepting an estimate creates that
		 * the editor offers.
		 *
		 * @param string[] $actions
		 */
		$offered = (array) apply_filters( 'polite_reminder_accept_actions', [ self::INHERIT, self::INVOICE, self::NONE ] );

		return array_values( array_filter( self::all(), static fn( string $one ): bool => in_array( $one, $offered, true ) ) );
	}

	public static function is_valid( string $action ): bool {
		return in_array( $action, self::all(), true );
	}

	/**
	 * What this estimate will actually raise, with the setting folded in.
	 *
	 * Never returns INHERIT. Everything downstream wants to know what happens,
	 * not where the answer came from.
	 */
	public static function resolve( string $action ): string {
		if ( self::INHERIT !== $action && self::is_valid( $action ) ) {
			return $action;
		}

		return Settings::invoice_on_accept() ? self::INVOICE : self::NONE;
	}

	/**
	 * The kind of document an action raises, if it raises one.
	 */
	public static function raises( string $action ): ?string {
		$action = self::resolve( $action );

		if ( self::INVOICE === $action ) {
			return DocumentType::INVOICE;
		}

		$type = self::added()[ $action ]['raises'] ?? '';

		return '' !== $type && DocumentType::is_valid( $type ) ? $type : null;
	}

	public static function label( string $action ): string {
		return match ( true ) {
			self::INVOICE === $action         => __( 'Invoice', 'polite-reminder' ),
			self::NONE === $action            => __( 'None', 'polite-reminder' ),
			isset( self::added()[ $action ] ) => self::added()[ $action ]['label'],
			default                           => __( 'Site default', 'polite-reminder' ),
		};
	}

	/**
	 * The same thing said inside a sentence.
	 *
	 * A label is the start of a line and is capitalised for it; dropped into
	 * the middle of a sentence that capital is wrong, and lowercasing the
	 * label in place would be wrong in every language where the two are not
	 * the same word.
	 */
	public static function phrase( string $action ): string {
		return match ( true ) {
			self::INVOICE === $action         => __( 'an invoice', 'polite-reminder' ),
			isset( self::added()[ $action ] ) => self::added()[ $action ]['phrase'],
			default                           => __( 'nothing', 'polite-reminder' ),
		};
	}

	public static function description( string $action ): string {
		return match ( true ) {
			self::INVOICE === $action         => __( 'Created as a draft to review before sending.', 'polite-reminder' ),
			self::NONE === $action            => __( 'No document is created automatically.', 'polite-reminder' ),
			isset( self::added()[ $action ] ) => self::added()[ $action ]['description'],
			default                           => sprintf(
				/* translators: %s: what the site setting currently creates, such as "an invoice". */
				__( 'The site setting creates %s.', 'polite-reminder' ),
				self::phrase( self::resolve( self::INHERIT ) )
			),
		};
	}
}
