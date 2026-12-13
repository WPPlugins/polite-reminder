<?php
/**
 * The ways a document can be laid out.
 *
 * @package PoliteReminder
 */

declare( strict_types=1 );

namespace PoliteReminder\Domain;

defined( 'ABSPATH' ) || exit;

/**
 * The looks a document can take, chosen once in the settings.
 *
 * Original is the sheet every install has. Others are registered by an
 * add-on through the polite_reminder_templates filter, each with its label,
 * the accent its palette is built from, the page colour behind the sheet,
 * whether the sheet is landscape, and the faces it needs. A stored template
 * that is no longer registered (the add-on switched off) reads as Original,
 * and the stored choice is kept for when it comes back.
 */
final class Template {

	public const ORIGINAL = 'original';

	/**
	 * Every registered template, keyed by slug.
	 *
	 * @return array<string, array{label: string, accent: string, page: string, landscape: bool, fonts: string[]}>
	 */
	private static function registry(): array {
		$original = [
			self::ORIGINAL => [
				'label'     => __( 'Original', 'polite-reminder' ),
				'accent'    => '#2f4a7d',
				'page'      => '#dfe3e9',
				'landscape' => false,
				'fonts'     => [],
			],
		];

		/**
		 * Filters the document templates.
		 *
		 * @param array<string, array<string, mixed>> $templates Slug => label, accent, page, landscape, fonts.
		 */
		$templates = (array) apply_filters( 'polite_reminder_templates', $original );

		// Original is always there: it is what everything falls back to.
		return array_map(
			static fn( $one ): array => [
				'label'     => (string) ( $one['label'] ?? '' ),
				'accent'    => (string) ( $one['accent'] ?? '#2f4a7d' ),
				'page'      => (string) ( $one['page'] ?? '#dfe3e9' ),
				'landscape' => (bool) ( $one['landscape'] ?? false ),
				'fonts'     => array_values( array_map( 'strval', (array) ( $one['fonts'] ?? [] ) ) ),
			],
			$original + array_filter( $templates, 'is_array' )
		);
	}

	/**
	 * @return string[]
	 */
	public static function all(): array {
		return array_keys( self::registry() );
	}

	/**
	 * The templates this site may choose from — the registered ones.
	 *
	 * @return string[]
	 */
	public static function available(): array {
		return self::all();
	}

	public static function is_valid( string $template ): bool {
		return isset( self::registry()[ $template ] );
	}

	public static function label( string $template ): string {
		return self::registry()[ $template ]['label'] ?? self::registry()[ self::ORIGINAL ]['label'];
	}

	/** The one colour the template's palette is built from. */
	public static function accent( string $template ): string {
		return self::registry()[ $template ]['accent'] ?? self::registry()[ self::ORIGINAL ]['accent'];
	}

	/** The colour of the page behind the sheet, as the template's stylesheet has it. */
	public static function page( string $template ): string {
		return self::registry()[ $template ]['page'] ?? self::registry()[ self::ORIGINAL ]['page'];
	}

	/** Whether the sheet is wider than it is tall. */
	public static function is_landscape( string $template ): bool {
		return self::registry()[ $template ]['landscape'] ?? false;
	}

	/**
	 * The faces a template sets its own words in, which the page then has to
	 * carry.
	 *
	 * @return string[]
	 */
	public static function fonts( string $template ): array {
		return self::registry()[ $template ]['fonts'] ?? [];
	}
}
