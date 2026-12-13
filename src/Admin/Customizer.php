<?php
/**
 * The document's look, in the Customizer.
 *
 * @package PoliteReminder
 */

declare( strict_types=1 );

namespace PoliteReminder\Admin;

use PoliteReminder\Domain\Template;
use PoliteReminder\Support\Settings;
use WP_Customize_Color_Control;
use WP_Customize_Manager;
use WP_Customize_Media_Control;

defined( 'ABSPATH' ) || exit;

/**
 * A "Polite Reminder" panel in WordPress's Customizer, previewed on the
 * document itself.
 *
 * The things that are visual — the template, the logo, the colours, the
 * faces, and what the documents are called — are the things worth changing
 * with the result in front of you, which is what the Customizer is for.
 * They are stored in the plugin's own settings option, so this and the
 * Settings screen read and write the same values.
 *
 * Registering anything here is also what brings the Customise link back
 * to the admin bar on a block theme, which hides it until a plugin has a
 * use for it.
 */
final class Customizer {

	public const PANEL = 'polite_reminder';

	public const SECTION_DOCUMENTS = 'polite_reminder_documents';
	public const SECTION_COLOURS   = 'polite_reminder_colours';
	public const SECTION_FONTS     = 'polite_reminder_fonts';
	public const SECTION_RESET     = 'polite_reminder_reset';

	private const OPTION = 'polite_reminder_settings';

	public function register(): void {
		add_action( 'customize_register', [ $this, 'controls' ] );
		add_action( 'customize_preview_init', [ $this, 'preview' ] );
		add_action( 'customize_controls_enqueue_scripts', [ $this, 'pane' ] );
	}

	/**
	 * The URL that opens the Customizer on a document, with this panel open.
	 */
	public static function url( string $previewing ): string {
		return add_query_arg(
			[
				'url'       => rawurlencode( $previewing ),
				'autofocus' => [ 'panel' => self::PANEL ],
			],
			admin_url( 'customize.php' )
		);
	}

	/**
	 * Every setting this panel holds, with its default — the one list the
	 * controls and the preview work from.
	 *
	 * @return array<string, mixed>
	 */
	public static function defaults(): array {
		return [ 'logo_id' => 0 ] + self::resettable();
	}

	/**
	 * What the reset button puts back: everything but the logo. A logo is
	 * the business's, not a look, and a button that resets colours should
	 * not take the company's logo off its invoices.
	 *
	 * @return array<string, mixed>
	 */
	public static function resettable(): array {
		$defaults = [
			'document_template' => Template::ORIGINAL,
			'estimate_noun'     => '',
			'invoice_noun'      => '',
			'document_font'     => Settings::FONT_SYSTEM,
		];

		foreach ( array_keys( Settings::colour_places() ) as $place ) {
			$defaults[ 'colour_' . $place ] = Settings::default_colour( $place );
		}

		foreach ( array_keys( Settings::font_places() ) as $place ) {
			$defaults[ 'font_' . $place ] = '';
		}

		return $defaults;
	}

	public function controls( WP_Customize_Manager $customizer ): void {
		$customizer->add_panel(
			self::PANEL,
			[
				'title'    => __( 'Polite Reminder', 'polite-reminder' ),
				'priority' => 1,
			]
		);

		foreach (
			[
				self::SECTION_DOCUMENTS => __( 'Template and logo', 'polite-reminder' ),
				self::SECTION_COLOURS   => __( 'Colours', 'polite-reminder' ),
				self::SECTION_FONTS     => __( 'Fonts', 'polite-reminder' ),
				self::SECTION_RESET     => __( 'Reset', 'polite-reminder' ),
			] as $section => $title
		) {
			$customizer->add_section( $section, [ 'panel' => self::PANEL, 'title' => $title ] );
		}

		$this->documents( $customizer );
		$this->colours( $customizer );
		$this->fonts( $customizer );

		$customizer->add_control(
			// No setting of its own, and said so: a control whose setting does not exist is hidden, and its section with it.
			new ResetControl( $customizer, 'polite_reminder_reset', [ 'section' => self::SECTION_RESET, 'settings' => [] ] )
		);
	}

	private function documents( WP_Customize_Manager $customizer ): void {
		$this->setting(
			$customizer,
			'document_template',
			static fn( $value ): string => in_array( (string) $value, Template::available(), true ) ? (string) $value : Template::ORIGINAL,
			'refresh'
		);
		// A choice of one is no choice: the picker waits for a second template, as on the Settings page.
		if ( count( Template::available() ) > 1 ) {
			$customizer->add_control(
				self::id( 'document_template' ),
				[
					'section' => self::SECTION_DOCUMENTS,
					'label'   => __( 'Template', 'polite-reminder' ),
					'type'    => 'radio',
					'choices' => array_combine( Template::available(), array_map( [ Template::class, 'label' ], Template::available() ) ),
				]
			);
		}

		$this->setting( $customizer, 'logo_id', 'absint', 'refresh' );
		$customizer->add_control(
			new WP_Customize_Media_Control(
				$customizer,
				self::id( 'logo_id' ),
				[
					'section'   => self::SECTION_DOCUMENTS,
					'label'     => __( 'Logo', 'polite-reminder' ),
					'mime_type' => 'image',
				]
			)
		);

		foreach (
			[
				'estimate_noun' => [ __( 'What an estimate is called', 'polite-reminder' ), __( 'Estimate', 'polite-reminder' ) ],
				'invoice_noun'  => [ __( 'What an invoice is called', 'polite-reminder' ), __( 'Invoice', 'polite-reminder' ) ],
			] as $key => [ $label, $placeholder ]
		) {
			$this->setting( $customizer, $key, 'sanitize_text_field', 'refresh' );
			$customizer->add_control(
				self::id( $key ),
				[
					'section'     => self::SECTION_DOCUMENTS,
					'label'       => $label,
					'type'        => 'text',
					'input_attrs' => [ 'placeholder' => $placeholder ],
				]
			);
		}
	}

	private function colours( WP_Customize_Manager $customizer ): void {
		$status = Settings::status_places();

		foreach ( Settings::colour_places() as $place => $label ) {
			// A title over the status indicators, in the same list: a control that only draws a heading.
			if ( array_key_first( $status ) === $place ) {
				$customizer->add_control(
					new HeadingControl(
						$customizer,
						'polite_reminder_status_heading',
						[
							'section'  => self::SECTION_COLOURS,
							'settings' => [],
							'label'    => __( 'Status indicators', 'polite-reminder' ),
						]
					)
				);
			}

			$customizer->add_setting(
				new ColourSetting(
					$customizer,
					self::id( 'colour_' . $place ),
					[
						'type'       => 'option',
						'capability' => Menu::CAPABILITY,
						'default'    => Settings::default_colour( $place ),
						// The preview repaints its own places; one an add-on adds reloads it.
						'transport'  => in_array( $place, [ 'button', 'tool', 'page', 'yes', 'no', 'open', 'warn' ], true ) ? 'postMessage' : 'refresh',
					]
				)
			);
			$customizer->add_control(
				new WP_Customize_Color_Control(
					$customizer,
					self::id( 'colour_' . $place ),
					[
						'section' => self::SECTION_COLOURS,
						'label'   => $label,
					]
				)
			);
		}
	}

	private function fonts( WP_Customize_Manager $customizer ): void {
		$faces = array_map( static fn( array $font ): string => $font['label'], Settings::fonts() );

		$this->setting(
			$customizer,
			'document_font',
			static fn( $value ): string => isset( Settings::fonts()[ (string) $value ] ) ? (string) $value : Settings::FONT_SYSTEM,
			'postMessage'
		);
		$customizer->add_control(
			self::id( 'document_font' ),
			[
				'section' => self::SECTION_FONTS,
				'label'   => __( 'Body text', 'polite-reminder' ),
				'type'    => 'select',
				'choices' => $faces,
			]
		);

		foreach ( Settings::font_places() as $place => $label ) {
			$this->setting(
				$customizer,
				'font_' . $place,
				static fn( $value ): string => isset( Settings::fonts()[ (string) $value ] ) ? (string) $value : '',
				'postMessage'
			);
			$customizer->add_control(
				self::id( 'font_' . $place ),
				[
					'section' => self::SECTION_FONTS,
					'label'   => $label,
					'type'    => 'select',
					'choices' => [ '' => __( 'Same as body text', 'polite-reminder' ) ] + $faces,
				]
			);
		}
	}

	/**
	 * The script that answers the controls in the preview without a reload:
	 * each colour worked into the tints the page derives from it, and the
	 * faces.
	 */
	public function preview(): void {
		wp_enqueue_script(
			'polite-reminder-customize-preview',
			plugins_url( 'assets/js/customize-preview.js', \PoliteReminder\PLUGIN_FILE ),
			[ 'customize-preview' ],
			(string) filemtime( plugin_dir_path( \PoliteReminder\PLUGIN_FILE ) . 'assets/js/customize-preview.js' ),
			true
		);

		wp_localize_script(
			'polite-reminder-customize-preview',
			'PoliteReminderCustomize',
			[
				'option'   => self::OPTION,
				'accents'  => array_combine( Template::all(), array_map( [ Template::class, 'accent' ], Template::all() ) ),
				'template' => Settings::document_template(),
				'fonts'    => array_map( static fn( array $font ): string => $font['stack'], Settings::fonts() ),
				'places'   => array_keys( Settings::font_places() ),
			]
		);
	}

	/**
	 * The script behind the reset button in the pane: it sets every setting
	 * of the panel back to its default, in the preview, for Publish to keep.
	 */
	public function pane(): void {
		wp_enqueue_script(
			'polite-reminder-customize-controls',
			plugins_url( 'assets/js/customize-controls.js', \PoliteReminder\PLUGIN_FILE ),
			[ 'customize-controls' ],
			(string) filemtime( plugin_dir_path( \PoliteReminder\PLUGIN_FILE ) . 'assets/js/customize-controls.js' ),
			true
		);

		$defaults = [];

		foreach ( self::resettable() as $key => $default ) {
			$defaults[ self::id( $key ) ] = $default;
		}

		wp_localize_script( 'polite-reminder-customize-controls', 'PoliteReminderCustomizeDefaults', $defaults );
	}

	/**
	 * One key of the settings option, as a Customizer setting.
	 *
	 * @param callable $sanitize
	 */
	private function setting( WP_Customize_Manager $customizer, string $key, callable $sanitize, string $transport ): void {
		$customizer->add_setting(
			self::id( $key ),
			[
				'type'              => 'option',
				'capability'        => Menu::CAPABILITY,
				'default'           => self::defaults()[ $key ],
				'transport'         => $transport,
				'sanitize_callback' => $sanitize,
			]
		);
	}

	private static function id( string $key ): string {
		return self::OPTION . '[' . $key . ']';
	}
}
