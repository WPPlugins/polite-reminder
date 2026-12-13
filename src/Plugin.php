<?php
/**
 * Plugin container.
 *
 * @package PoliteReminder
 */

declare( strict_types=1 );

namespace PoliteReminder;

use PoliteReminder\Admin\Customizer;
use PoliteReminder\Admin\Menu;
use PoliteReminder\Admin\HistoryTrail;
use PoliteReminder\Admin\StatusUpdate;
use PoliteReminder\Admin\Styles;
use PoliteReminder\Admin\ClientCreate;
use PoliteReminder\Admin\ClientSearch;
use PoliteReminder\Admin\Screen\Clients;
use PoliteReminder\Admin\Screen\Documents as DocumentsScreen;
use PoliteReminder\Admin\Screen\Settings as SettingsScreen;
use PoliteReminder\Admin\Screen\Dashboard as DashboardScreen;
use PoliteReminder\Admin\UserSearch;
use PoliteReminder\Front\Router;
use PoliteReminder\Install\Installer;
use PoliteReminder\Mail\Notifier;

defined( 'ABSPATH' ) || exit;

/**
 * Wires the plugin together.
 *
 * Everything hangs off boot(). Nothing runs at file scope, so classes stay
 * loadable — and unit-testable — without WordPress having started.
 */
final class Plugin {

	private static ?self $instance = null;

	private bool $booted = false;

	private function __construct() {}

	public static function instance(): self {
		return self::$instance ??= new self();
	}

	public function boot(): void {
		if ( $this->booted ) {
			return;
		}

		$this->booted = true;

		// Catches installs updated by uploading files, which never fire the
		// activation hook.
		Installer::maybe_upgrade();

		if ( ! Installer::ready() ) {
			add_action( 'admin_notices', [ Installer::class, 'notice' ] );

			return;
		}

		/*
		 * Not inside is_admin(): what a client is worth and whether it can be
		 * deleted are facts about the data, and a REST call or a WP-CLI script
		 * asking has to get the same answer a screen does.
		 *
		 * This is PoliteReminder\Documents, not the screen of the same name.
		 * The screen was imported unaliased above, which shadowed this class
		 * and quietly pointed both of these lines at the screen — so the two
		 * filters this registers were never attached, and the screen was
		 * registered twice.
		 */
		( new Documents() )->register();

		// Not inside an is_admin() check either: the rewrite rules have to
		// exist on both sides, or the first admin request after activation
		// flushes them away again.
		( new Router() )->register();
		( new \PoliteReminder\Pdf\FileCache() )->register();

		/*
		 * Not inside is_admin(): a client accepting an estimate happens on the
		 * front end, and a payment can be recorded by anything that calls the
		 * repository — WP-CLI, an import, a future API. The notifications hang
		 * off actions, so they have to be listening wherever those fire.
		 */
		( new Notifier() )->register();

		/*
		 * Not inside is_admin(), because one of its hooks is the admin bar and
		 * the bar is on the front end too — a menu that vanishes the moment you
		 * look at your own site is a menu you stop reaching for. Everything
		 * else it registers hangs off admin_menu, admin_head or admin_title,
		 * none of which fire out here.
		 */
		( new Menu() )->register();

		/*
		 * Not inside is_admin() either: the Customizer's controls register
		 * on the admin side, but its preview is the client's page.
		 */
		( new Customizer() )->register();
		\PoliteReminder\Admin\IssueDialog::register_choice();

		if ( is_admin() ) {
			( new Styles() )->register();
			( new Clients() )->register();
			( new DocumentsScreen() )->register();
			( new SettingsScreen() )->register();
			( new DashboardScreen() )->register();
			( new \PoliteReminder\Admin\DashboardWidget() )->register();
			( new ClientSearch() )->register();
			( new ClientCreate() )->register();
			( new StatusUpdate() )->register();
			( new \PoliteReminder\Admin\FailedMail() )->register();
			( new \PoliteReminder\Admin\IssueDialog() )->register();
			\PoliteReminder\Admin\Screen\Tools::register();
			( new HistoryTrail() )->register();
			( new UserSearch() )->register();
			add_action( 'admin_notices', [ Installer::class, 'notice' ] );
		}

		/**
		 * Fires once Polite Reminder has loaded.
		 *
		 * @param Plugin $plugin The plugin instance.
		 */
		// When this version arrived: the support report leaves out errors logged by the one before it.
		\PoliteReminder\Support\SupportReport::note_version();

		do_action( 'polite_reminder_loaded', $this );
	}
}
