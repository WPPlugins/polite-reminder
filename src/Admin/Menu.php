<?php
/**
 * Admin menu.
 *
 * @package PoliteReminder
 */

declare( strict_types=1 );

namespace PoliteReminder\Admin;

use PoliteReminder\Domain\DocumentType;
use PoliteReminder\Admin\Screen\Settings as SettingsScreen;
use PoliteReminder\Support\Words;
defined( 'ABSPATH' ) || exit;

/**
 * Registers the admin menu and its screens.
 *
 * One top-level entry with everything underneath, rather than four separate
 * top-level items. A plugin taking four slots in the sidebar is antisocial,
 * and grouping leaves room for Payments and Reports later without the menu
 * growing sideways.
 */
final class Menu {

	/**
	 * Slug of the top-level page. Also the slug of the Invoices screen, since
	 * WordPress makes the first submenu item point at the parent.
	 */
	public const SLUG = 'polite-reminder';

	/**
	 * Who can see any of this.
	 *
	 * A single constant for now. Invoicing wants finer control eventually —
	 * a bookkeeper who can raise invoices but not change tax rates — at which
	 * point this becomes a set of custom capabilities mapped onto roles. One
	 * constant now makes that one change later rather than a dozen.
	 */
	public const CAPABILITY = 'manage_options';

	public function register(): void {
		add_action( 'admin_menu', [ $this, 'add_pages' ] );
		add_action( 'admin_enqueue_scripts', [ $this, 'menu_icon_style' ] );
		add_filter( 'admin_title', [ $this, 'editing_title' ], 10, 2 );

		/*
		 * And on the bar, front and back. The screens are two clicks from
		 * anywhere else on the site otherwise — out to the dashboard, then in
		 * again — and somebody looking at their own site who wants to raise an
		 * invoice for what they are looking at should not have to leave first.
		 */
		add_action( 'admin_bar_menu', [ $this, 'add_bar_menu' ], 80 );
		add_action( 'admin_bar_init', [ $this, 'bar_icon_style' ] );

		add_action( 'admin_init', [ $this, 'welcome_once' ] );
		add_action( 'admin_enqueue_scripts', [ $this, 'point_menu_at_start' ] );
	}

	/** Set on activation, so the next admin page is Getting started, once. */
	public const WELCOME_OPTION = 'polite_reminder_welcome';

	/**
	 * Straight after activation, to Getting started rather than the plugins
	 * list — once, and only for a site not yet set up. Not for a bulk
	 * activation, which is somebody activating several things at once.
	 */
	public function welcome_once(): void {
		if ( ! get_option( self::WELCOME_OPTION ) ) {
			return;
		}

		// Left for the admin's own next page: not taken by a background request or by somebody who cannot set the plugin up.
		if ( wp_doing_ajax() || ! current_user_can( self::CAPABILITY ) ) {
			return;
		}

		delete_option( self::WELCOME_OPTION );

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- reading where we are, not acting on it.
		if ( isset( $_GET['activate-multi'] ) || SettingsScreen::setup_done() ) {
			return;
		}

		wp_safe_redirect( SettingsScreen::start_url() );
		exit;
	}

	/**
	 * Until setup is done, the plugin's own menu item opens Getting started.
	 *
	 * The top-level item always links to its first submenu, the dashboard,
	 * and WordPress gives no hook to point it elsewhere without also moving
	 * the submenu; so its link is changed on the page, and the Dashboard
	 * entry under it still goes to the dashboard. Without script it is the
	 * dashboard, as it always was.
	 */
	public function point_menu_at_start(): void {
		if ( ! current_user_can( self::CAPABILITY ) || SettingsScreen::setup_done() ) {
			return;
		}

		wp_register_script( 'polite-reminder-menu', false, [], \PoliteReminder\VERSION, true );
		wp_enqueue_script( 'polite-reminder-menu' );
		wp_add_inline_script(
			'polite-reminder-menu',
			sprintf(
				'(function(){var a=document.querySelector("#toplevel_page_%1$s > a");if(a){a.href=%2$s;}}());',
				esc_js( self::SLUG ),
				wp_json_encode( SettingsScreen::start_url() )
			)
		);
	}

	/**
	 * The plugin's own menu on the admin bar, mirroring the sidebar.
	 *
	 * @param \WP_Admin_Bar $bar The admin bar.
	 */
	public function add_bar_menu( $bar ): void {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			return;
		}

		$bar->add_node(
			[
				'id'    => self::SLUG,
				'title' => '<span class="ab-icon" aria-hidden="true"></span><span class="ab-label">'
					. esc_html__( 'Polite Reminder', 'polite-reminder' ) . '</span>',
				'href'  => SettingsScreen::setup_done() ? admin_url( 'admin.php?page=' . self::SLUG ) : SettingsScreen::start_url(),
			]
		);

		/*
		 * The same screens in the same order as the sidebar. Two lists that
		 * are meant to agree and are written out twice will not agree for
		 * long — the first thing added to one and not the other is the moment
		 * they stop being the same menu.
		 */
		foreach ( $this->screens() as $slug => $screen ) {
			$bar->add_node(
				[
					'parent' => self::SLUG,
					'id'     => self::SLUG . '-bar-' . $slug,
					'title'  => esc_html( $screen['menu'] ),
					'href'   => admin_url( 'admin.php?page=' . $slug ),
				]
			);
		}

		/*
		 * And on WordPress's "+ New", after Post, Media, Page and User (the
		 * owner, 24 Nov 2026), named as the business names them. Nothing shows
		 * where the site has no "+ New" — an item whose parent is missing is
		 * left out of the bar.
		 */
		$new = [
			'estimate' => [ Words::singular(), Kind::of( DocumentType::ESTIMATE )->url( [ 'action' => 'new' ] ) ],
			'invoice'  => [ Words::invoice(), Kind::of( DocumentType::INVOICE )->url( [ 'action' => 'new' ] ) ],
			'client'   => [ __( 'Client', 'polite-reminder' ), admin_url( 'admin.php?page=' . self::SLUG . '-clients&action=new' ) ],
		];

		foreach ( $new as $what => [ $title, $href ] ) {
			$bar->add_node(
				[
					'parent' => 'new-content',
					'id'     => self::SLUG . '-new-' . $what,
					'title'  => esc_html( $title ),
					'href'   => $href,
				]
			);
		}
	}

	/**
	 * The browser tab, while a document is open for editing.
	 *
	 * "Invoices ‹ Polite Reminder" on every one of them tells somebody with
	 * three tabs open nothing about which is which. The number and the subject
	 * do, and they are how anybody refers to a document out loud.
	 *
	 * The heading on the screen still names the screen — that was settled
	 * earlier and is right: a page called INV-1126 tells you what you are
	 * looking at only if you already know. A tab is the other case, where
	 * there is room for one thing and it has to be the identifying one.
	 *
	 * @param string $admin_title The whole title, page and site together.
	 * @param string $title       The page's own part of it.
	 */
	public function editing_title( string $admin_title, string $title ): string {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- naming a tab, not acting.
		if ( ! current_user_can( self::CAPABILITY ) ) {
			return $admin_title;
		}

		$page   = isset( $_GET['page'] ) ? sanitize_text_field( wp_unslash( $_GET['page'] ) ) : '';
		$action = isset( $_GET['action'] ) ? sanitize_key( wp_unslash( $_GET['action'] ) ) : '';

		if ( 'edit' !== $action ) {
			return $admin_title;
		}

		$kind = Kind::from_request();

		if ( $page !== $kind->page ) {
			return $admin_title;
		}

		$id = isset( $_GET[ $kind->param ] ) ? (int) $_GET[ $kind->param ] : 0;
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		if ( $id <= 0 ) {
			return $admin_title;
		}

		$document = ( new \PoliteReminder\Repository\DocumentRepository() )->find( $id );

		if ( null === $document ) {
			return $admin_title;
		}

		/*
		 * Marked as the editing screen. The client's copy of the same document
		 * carries the same number and subject, and two tabs reading
		 * "INV-1126 – Rig survey and repl…" are two tabs nobody can tell
		 * apart — the word that separates them has to be at the front, where
		 * a narrow tab still shows it.
		 */
		$named = sprintf(
			/* translators: %s: a document's number and subject. */
			__( 'Edit %s', 'polite-reminder' ),
			\PoliteReminder\Front\View\DocumentPage::tab_title( $document )
		);

		// Swapped into the title WordPress built rather than rebuilt, so
		// whatever else is in it — the site's name, the network's — stays.
		$at = strpos( $admin_title, $title );

		return false === $at
			? $named
			: substr_replace( $admin_title, $named, $at, strlen( $title ) );
	}

	/**
	 * The submenu screens, in the order they appear.
	 *
	 * Invoices first because it is the screen you open most; Estimates next
	 * because that is the order the work happens in.
	 *
	 * An add-on's type of document has no entry and no screens of its own. It
	 * lives on the invoices screen — see Kind, which points it there.
	 *
	 * @return array<string, array{title: string, menu: string, callback: string|callable}>
	 */
	private function screens(): array {
		/**
		 * Filters the plugin's screens, in menu order: slug => title, menu
		 * label and callback — a method of this class by name, or any
		 * callable. An add-on adds a screen of its own here.
		 *
		 * @param array<string, array{title: string, menu: string, callback: string|callable}> $screens
		 */
		return (array) apply_filters( 'polite_reminder_admin_screens', $this->own_screens() );
	}

	/**
	 * @return array<string, array{title: string, menu: string, callback: string}>
	 */
	private function own_screens(): array {
		return [
			/*
			 * The dashboard has the plugin's own slug, so the top-level menu
			 * item lands on it. add_menu_page() makes a submenu repeating the
			 * parent's title and registering one with the same slug renames it
			 * rather than adding a second — which is why whichever screen goes
			 * first has to be the one holding that slug.
			 *
			 * It used to be Invoices. Estimates now come before them, because
			 * that is the order the work happens in: you quote, then you bill.
			 */
			self::SLUG => [
				'title'    => __( 'Dashboard', 'polite-reminder' ),
				'menu'     => __( 'Dashboard', 'polite-reminder' ),
				'callback' => 'render_dashboard',
			],
			self::SLUG . '-estimates' => [
				'title'    => Words::plural(),
				'menu'     => Words::plural(),
				'callback' => 'render_estimates',
			],
			self::SLUG . '-invoices' => [
				'title'    => __( 'Invoices', 'polite-reminder' ),
				'menu'     => __( 'Invoices', 'polite-reminder' ),
				'callback' => 'render_invoices',
			],
			self::SLUG . '-clients' => [
				'title'    => __( 'Clients', 'polite-reminder' ),
				'menu'     => __( 'Clients', 'polite-reminder' ),
				'callback' => 'render_clients',
			],
			// Above Settings, where WordPress keeps its own Tools.
			self::SLUG . '-tools' => [
				'title'    => __( 'Tools', 'polite-reminder' ),
				'menu'     => __( 'Tools', 'polite-reminder' ),
				'callback' => 'render_tools',
			],
			self::SLUG . '-settings' => [
				'title'    => __( 'Settings', 'polite-reminder' ),
				'menu'     => __( 'Settings', 'polite-reminder' ),
				'callback' => 'render_settings',
			],
		];
	}

	/**
	 * Whether the screen WordPress is drawing is one of this plugin's pages,
	 * for somebody allowed to use it.
	 *
	 * Decided from the screen itself, not from the page named in the address:
	 * a submenu page's screen id ends "_page_" and its slug, whatever the
	 * parent menu's title became when it was made into the id's first half.
	 */
	public static function is_our_screen( \WP_Screen $screen, string $slug ): bool {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			return false;
		}

		return str_ends_with( $screen->id, '_page_' . $slug );
	}

	public function add_pages(): void {
		add_menu_page(
			__( 'Polite Reminder', 'polite-reminder' ),
			__( 'Polite Reminder', 'polite-reminder' ),
			self::CAPABILITY,
			self::SLUG,
			/*
			 * The dashboard, the same as the submenu that shares this slug.
			 *
			 * Both registrations hook the same page, so both callbacks run —
			 * which is why leaving this one pointing at invoices drew the
			 * invoices list and then the dashboard underneath it.
			 */
			[ $this, 'render_dashboard' ],
			'none',
			56
		);

		/*
		 * add_menu_page() already created a submenu entry repeating the parent's
		 * title. Registering a submenu with the same slug renames it — which is
		 * why the dashboard shares the parent slug rather than having its own.
		 */
		foreach ( $this->screens() as $slug => $screen ) {
			add_submenu_page(
				self::SLUG,
				$screen['title'],
				$screen['menu'],
				self::CAPABILITY,
				$slug,
				is_string( $screen['callback'] ) && method_exists( $this, $screen['callback'] ) ? [ $this, $screen['callback'] ] : $screen['callback']
			);
		}

	}

	/* ---------------------------------------------------------------------
	 * Screens
	 *
	 * Placeholders. Each becomes a list table or a form as its phase lands.
	 * ------------------------------------------------------------------ */

	public function render_dashboard(): void {
		( new \PoliteReminder\Admin\Screen\Dashboard() )->render();
	}

	public function render_invoices(): void {
		$this->documents( DocumentType::INVOICE );
	}

	public function render_estimates(): void {
		$this->documents( DocumentType::ESTIMATE );
	}

	/**
	 * The same screen, told which kind it is looking at.
	 *
	 * One list, one editor and one save for both. What differs between them is
	 * small — the word, the page, the date they are answered by — and it is
	 * written down in Kind rather than being a second copy of three files that
	 * drift apart a fix at a time.
	 */
	private function documents( string $type ): void {
		( new \PoliteReminder\Admin\Screen\Documents( null, null, null, Kind::of( $type ) ) )->render();
	}

	public function render_clients(): void {
		( new \PoliteReminder\Admin\Screen\Clients() )->render();
	}

	public function render_tools(): void {
		( new \PoliteReminder\Admin\Screen\Tools() )->render();
	}

	public function render_settings(): void {
		( new \PoliteReminder\Admin\Screen\Settings() )->render();
	}

	/**
	 * Shared placeholder body, with the environment shown so a staging tab is
	 * never mistaken for a live one.
	 */
	private function placeholder( string $heading, string $message ): void {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to view this page.', 'polite-reminder' ), '', [ 'response' => 403 ] );
		}

		printf(
			'<div class="wrap"><h1>%s</h1><p>%s</p><p><code>%s &middot; PHP %s &middot; WordPress %s &middot; plugin %s</code></p></div>',
			esc_html( $heading ),
			esc_html( $message ),
			esc_html( strtoupper( wp_get_environment_type() ) ),
			esc_html( PHP_VERSION ),
			esc_html( get_bloginfo( 'version' ) ),
			esc_html( \PoliteReminder\VERSION )
		);
	}

	/**
	 * The menu mark.
	 *
	 * Kept as raw SVG rather than a data URI because it is used as a CSS mask,
	 * not an image — see menu_icon_style().
	 */
	private function icon_svg(): string {
		/*
		 * Drawn as strokes on an unfilled shape.
		 *
		 * A CSS mask reads only the alpha channel and ignores colour entirely,
		 * so the stroke colour below is irrelevant — what matters is that the
		 * interior is unfilled and therefore transparent. An earlier version
		 * had a filled body with the flap stroked over it; both were opaque, so
		 * the mask painted them identically and it rendered as a white box.
		 */
		return '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 20 20" fill="none"'
			. ' stroke="#000" stroke-width="1.7" stroke-linejoin="round" stroke-linecap="round">'
			. '<rect x="2.2" y="4.9" width="15.6" height="11.2" rx="1.8"/>'
			. '<path d="M2.9 6.2 10 11.4l7.1-5.2"/>'
			. '</svg>';
	}


	/**
	 * Colour the menu mark to match whatever admin scheme is in use.
	 *
	 * WordPress renders a data-URI menu icon as a CSS background-image, and a
	 * background image cannot be recoloured — so a dark mark stays dark on the
	 * dark sidebar and effectively disappears. Dashicons avoid this by being a
	 * font, which CSS can colour freely.
	 *
	 * Passing 'none' for the icon leaves an empty element, which we then paint
	 * with currentColor through a mask. The shape comes from the mask, the
	 * colour from the admin scheme, so it dims, brightens on hover and turns
	 * white when current exactly like every core icon — under any scheme,
	 * including the ones that are not blue.
	 */
	/**
	 * The same mark on the admin bar, by the same trick.
	 *
	 * Attached to the bar's own stylesheet rather than printed on a head hook.
	 * The bar appears in three places — admin, the front end, and the client's
	 * copy of a document, which builds its own head and fires neither wp_head
	 * nor admin_head — so a printed tag reached two of the three and the third
	 * showed an empty span where the icon should be. Every one of them enqueues
	 * admin-bar, because that is what draws the bar.
	 */
	public function bar_icon_style(): void {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			return;
		}

		$mask = 'url("data:image/svg+xml;base64,' . base64_encode( $this->icon_svg() ) . '")';

		wp_add_inline_style(
			'admin-bar',
			sprintf(
				/*
				 * The row is laid out rather than left to line boxes. Core sits
				 * a dashicon on the text baseline with padding, which a mask
				 * has no baseline to sit on — so the two were centred by
				 * different rules and neither agreed with the other. One flex
				 * row centres both against the same middle.
				 */
				'#wpadminbar #wp-admin-bar-%1$s > .ab-item {
					display: flex;
					align-items: center;
				}
				#wpadminbar #wp-admin-bar-%1$s > .ab-item .ab-icon {
					width: 18px;
					height: 18px;
					padding: 0;
					margin: 0 6px 0 0;
					background-color: currentColor;
					-webkit-mask: %2$s no-repeat center;
					mask: %2$s no-repeat center;
					-webkit-mask-size: 18px 18px;
					mask-size: 18px 18px;
				}
				#wpadminbar #wp-admin-bar-%1$s > .ab-item .ab-icon:before { content: ""; }',
				esc_attr( self::SLUG ),
				$mask
			)
		);
	}

	public function menu_icon_style(): void {
		$mask = 'url("data:image/svg+xml;base64,' . base64_encode( $this->icon_svg() ) . '")';

		// On the admin menu's own stylesheet, which every admin page loads.
		wp_add_inline_style(
			'admin-menu',
			sprintf(
			'#toplevel_page_%1$s .wp-menu-image {
				background-color: currentColor;
				opacity: .73;
				-webkit-mask: %2$s no-repeat center;
				mask: %2$s no-repeat center;
				-webkit-mask-size: 20px 20px;
				mask-size: 20px 20px;
			}
			#toplevel_page_%1$s:hover .wp-menu-image,
			#toplevel_page_%1$s.current .wp-menu-image,
			#toplevel_page_%1$s.wp-has-current-submenu .wp-menu-image {
				opacity: 1;
			}',
			esc_attr( self::SLUG ),
			$mask
			)
		);
	}
}
