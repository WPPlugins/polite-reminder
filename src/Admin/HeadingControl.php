<?php
/**
 * A title inside a Customizer section.
 *
 * @package PoliteReminder
 */

declare( strict_types=1 );

namespace PoliteReminder\Admin;

use WP_Customize_Control;

defined( 'ABSPATH' ) || exit;

/*
 * Its own file, loaded when the Customizer asks for it: the class it extends
 * exists only while the Customizer is running.
 */

/**
 * Not a setting: a heading over the controls that follow it, for a group
 * within a section that is not worth a section of its own.
 */
final class HeadingControl extends WP_Customize_Control {

	public $type = 'polite_reminder_heading';

	public function render_content(): void {
		printf( '<h3 class="customize-control-title" style="margin-top:12px">%s</h3>', esc_html( $this->label ) );
	}
}
