<?php
/**
 * Plugin Name:       Polite Reminder
 * Plugin URI:        https://polite-reminder.com
 * Description:       Estimates, invoices and payments for WordPress. Built on real database tables.
 * Version:           1.0.1
 * Requires at least: 6.4
 * Requires PHP:      8.1
 * Author:            Polite Reminder
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       polite-reminder
 * Domain Path:       /languages
 *
 * @package PoliteReminder
 */

declare( strict_types=1 );

namespace PoliteReminder;

defined( 'ABSPATH' ) || exit;

const VERSION     = '1.0.1';
const PLUGIN_FILE = __FILE__;

/*
 * The oldest version of the separate add-on that works with this version.
 * The add-on reads it and stands down below it; nothing in this plugin
 * needs the add-on. Raised whenever a hook an add-on relied on here is
 * changed or taken away.
 */
const NEEDS_ADDON = '1.0.1';

define( 'POLITE_REMINDER_PATH', plugin_dir_path( __FILE__ ) );
define( 'POLITE_REMINDER_URL', plugin_dir_url( __FILE__ ) );

/*
 * mbstring is used throughout, and WordPress stands in for only two of its
 * functions. Where a site has not got it the plugin says so and does nothing
 * else, rather than failing part of the way through a screen.
 */
if ( ! extension_loaded( 'mbstring' ) ) {
	add_action(
		'admin_notices',
		static function (): void {
			if ( current_user_can( 'activate_plugins' ) ) {
				printf(
					'<div class="notice notice-error"><p>%s</p></div>',
					esc_html__( 'Polite Reminder needs PHP\'s mbstring extension, which this site does not have. Ask your host to switch it on.', 'polite-reminder' )
				);
			}
		}
	);

	return;
}

/*
 * Autoloading.
 *
 * Composer is preferred, but the plugin must also run where only the source
 * tree has been uploaded — plenty of hosts have no shell, let alone Composer.
 * The fallback maps PoliteReminder\Foo\Bar to src/Foo/Bar.php.
 */
if ( is_readable( __DIR__ . '/vendor/autoload.php' ) ) {
	require_once __DIR__ . '/vendor/autoload.php';
} else {
	spl_autoload_register(
		static function ( string $class ): void {
			if ( ! str_starts_with( $class, __NAMESPACE__ . '\\' ) ) {
				return;
			}

			$path = __DIR__ . '/src/'
				. str_replace( '\\', '/', substr( $class, strlen( __NAMESPACE__ ) + 1 ) )
				. '.php';

			if ( is_readable( $path ) ) {
				require_once $path;
			}
		}
	);
}

register_activation_hook( __FILE__, [ Install\Installer::class, 'activate' ] );

add_action( 'plugins_loaded', static fn() => Plugin::instance()->boot(), 5 );
