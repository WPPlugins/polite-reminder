<?php
/**
 * The reset button in the Customizer.
 *
 * @package PoliteReminder
 */

declare( strict_types=1 );

namespace PoliteReminder\Admin;

use WP_Customize_Control;

defined( 'ABSPATH' ) || exit;

/*
 * Its own file, loaded when the Customizer asks for it: the class it extends
 * exists only while the Customizer is running, and a file the plugin loads
 * at boot cannot extend it.
 */
/**
 * A button, not a setting: pressing it puts every setting of the panel
 * back to its default in the preview. Nothing is saved until Publish.
 */
final class ResetControl extends WP_Customize_Control {

	public $type = 'polite_reminder_reset';

	public function render_content(): void {
		printf(
			'<button type="button" class="button" data-pr-customize-reset>%s</button>',
			esc_html__( 'Reset to the defaults', 'polite-reminder' )
		);
	}
}
