<?php
/**
 * When the plugin is deleted from a site.
 *
 * Nothing is removed unless Tools › Delete Data's "When the plugin is
 * deleted" box is ticked: deleting a plugin is one click, and invoices are
 * records a business has to keep. Unticked, the tables and settings stay
 * where they are, and installing the plugin again finds them.
 *
 * @package PoliteReminder
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

require_once __DIR__ . '/src/Install/Eraser.php';

$polite_reminder_erase = static function (): void {
	$settings = get_option( 'polite_reminder_settings', [] );

	if ( ! is_array( $settings ) || empty( $settings['delete_on_uninstall'] ) ) {
		return;
	}

	( new \PoliteReminder\Install\Eraser() )->everything();
};

if ( is_multisite() ) {
	// Each site keeps its own tables and its own answer.
	foreach ( get_sites( [ 'fields' => 'ids', 'number' => 0 ] ) as $polite_reminder_site ) {
		switch_to_blog( (int) $polite_reminder_site );
		$polite_reminder_erase();
		restore_current_blog();
	}
} else {
	$polite_reminder_erase();
}
