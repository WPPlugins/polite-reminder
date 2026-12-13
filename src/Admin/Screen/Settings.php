<?php
/**
 * Settings: who the business is, and what a new document inherits.
 *
 * @package PoliteReminder
 */

declare( strict_types=1 );

namespace PoliteReminder\Admin\Screen;

use PoliteReminder\Admin\FormState;
use PoliteReminder\Admin\Menu;
use PoliteReminder\Admin\Ui;
use PoliteReminder\Domain\DocumentType;
use PoliteReminder\Mail\Notifier;
use PoliteReminder\Domain\DocumentStatus;
use PoliteReminder\Domain\Document;
use PoliteReminder\Domain\Template;
use PoliteReminder\Domain\Money;
use PoliteReminder\Support\Numbering;
use PoliteReminder\Support\RichText;
use PoliteReminder\Repository\TaxRateRepository;
use PoliteReminder\Support\Words;
use PoliteReminder\Support\Notifications;
use PoliteReminder\Front\View\DocumentPage;
use PoliteReminder\Support\PostalAddress;
use PoliteReminder\Support\Settings as Store;
use PoliteReminder\Mail\Letter;
use PoliteReminder\Mail\Postman;
use PoliteReminder\Mail\Tokens;
use PoliteReminder\Mail\Templates;
use PoliteReminder\Support\Countries;
use PoliteReminder\Repository\DocumentRepository;
use PoliteReminder\Support\Html;

defined( 'ABSPATH' ) || exit;

/**
 * The settings screen.
 *
 * Saving happens on admin_post and redirects, like every other form here, so
 * a refresh cannot repeat it.
 *
 * Every field has a real default behind it, so this screen is somewhere to go
 * when you want to change something rather than a gate you must pass before
 * the plugin will work. An install that cannot raise an estimate until it has
 * been configured is an install nobody gets past.
 */
final class Settings {

	public const SAVE_ACTION = 'polite_reminder_save_settings';

	/** When a test notification first went through, for the checklist. */
	public const TESTED_OPTION = 'polite_reminder_test_delivered';

	/**
	 * The series a business can name.
	 *
	 * An add-on's type is not among them: it numbers out of a series of its
	 * own, or shares one of these.
	 *
	 * @var string[]
	 */
	private const SERIES = [ DocumentType::ESTIMATE, DocumentType::INVOICE ];

	/**
	 * The sub-pages, and the settings each one is allowed to write.
	 *
	 * The keys matter as much as the labels. The screen used to be one form
	 * that posted every setting at once, so the save could write all of them
	 * and be right. Split across pages, that same save would take the fields
	 * a page did not have, read them as empty, and store empty over the lot —
	 * changing a bank detail would blank the business address, and nothing
	 * would say so until a document went out with a corner missing.
	 *
	 * So a page declares what it owns, and the save writes that and no more.
	 * Declared here rather than in the posted form, so a submission cannot
	 * name a setting it was not shown — the same reason `posted()` reads from
	 * a fixed list instead of looping over $_POST.
	 *
	 * @return array<string, array{label: string, keys: string[], children?: array<string, mixed>}>
	 */
	private static function sections(): array {
		/**
		 * Filters the settings pages.
		 *
		 * An add-on's page carries, beside its label and keys, 'render' —
		 * callable( callable $value, array $errors, Settings $screen ) — and
		 * 'fields', its keys mapped to a callable that turns the posted text
		 * into the stored value. Only keys a page declares can be saved from it,
		 * so the list stays the server's and not the form's. 'save', if given,
		 * runs after the page's settings are stored and returns the message
		 * the screen shows. 'actions', if given, is callable(): void and
		 * draws the page's own buttons beside its heading, where Save is on
		 * a page of settings.
		 *
		 * @param array<string, array<string, mixed>> $sections
		 */
		$sections = (array) apply_filters(
			'polite_reminder_settings_sections',
			[
			'getting-started' => [
				'label' => __( 'Getting Started', 'polite-reminder' ),
				'keys'  => [],
			],
			/*
			 * Licensing, not Licence and not Account.
			 *
			 * Licence is the wrong noun: every WordPress plugin already has one
			 * — the GPL — so a page called that reads as the legal terms rather
			 * than as the key somebody paid for. Licensing names the
			 * arrangement instead of the document, which nobody mistakes for
			 * the GPL, and it is spelled the same on both sides of the Atlantic
			 * where licence and license are not.
			 *
			 * Account was the other candidate and promises more than there is:
			 * somewhere to sign in, a history, an invoice. What this page will
			 * hold is a key and what it entitles you to. If a customer portal
			 * ever appears behind it, that is the moment to rename it.
			 *
			 * Second, not tucked in with Getting started. This is something you
			 * come back to — renewal, expiry, moving to another host, releasing
			 * a site — and Getting started is a page you stop opening after the
			 * first week. What matters again later does not belong on the page
			 * you visit once.
			 *
			 * The key box is Polite Reminder Pro's, which adds the field and
			 * its save through this filter. The free plugin keeps no key and
			 * asks nothing of the store: a key does nothing without Pro, and
			 * a box that did was a question for wordpress.org's reviewers
			 * (the owner, 1 Dec 2026).
			 */
			'licensing'       => [
				'label' => __( 'Licensing', 'polite-reminder' ),
				'keys'  => [],
			],
			/*
			 * General is four pages, not one.
			 *
			 * It had grown to twenty-nine fields under three headings, which
			 * is a page nobody reads and everybody scrolls: the logo sat
			 * between the company's address and the currency, and the terms
			 * an estimate offers sat beside the terms an invoice bills on
			 * because they were the same field.
			 *
			 * A parent with no keys of its own. It is a heading in the nav
			 * and a place to send somebody, and the first of its children is
			 * what opens — a page that exists only to list its own children
			 * is a click nobody wanted.
			 */
			'general'         => [
				'label'    => __( 'General Settings', 'polite-reminder' ),
				'keys'     => [],
				'children' => [
					'company'      => [
						'label' => __( 'Company Info', 'polite-reminder' ),
						// Not the old one-box address: the page no longer shows it, and a save wrote it back empty.
						'keys'  => [
							'business_name',
							'business_line1',
							'business_line2',
							'business_city',
							'business_region',
							'business_postcode',
							'business_country',
							'business_email',
							'business_phone',
							'business_website',
							'business_registration',
							'logo_id',
						],
					],
					'localisation' => [
						'label' => __( 'Localisation', 'polite-reminder' ),
						'keys'  => [
							'currency',
							'currency_symbol',
							'currency_position',
							'decimal_separator',
							'thousand_separator',
							'currency_decimals',
							'tax_rows',
							'date_format',
							'paper_size',
						],
					],
					'templates'    => [
						'label' => __( 'Templates', 'polite-reminder' ),
						'keys'  => [ 'document_template' ],
					],
					'estimates'    => [
						'label' => sprintf(
							/* translators: %s: what the business calls an estimate. */
							__( '%s Defaults', 'polite-reminder' ),
							Words::singular()
						),
						'keys'  => [
							'estimate_noun',
							'number_prefix_estimate',
							'number_digits_estimate',
							'number_next_estimate',
							'estimate_validity',
							'invoice_on_accept',
							'accept_actions_offered',
							'no_invoice_on_accept',
							'accept_redirect',
							'estimate_notes',
							'estimate_terms',
						],
					],
					'invoices'     => [
						'label' => __( 'Invoice Defaults', 'polite-reminder' ),
						'keys'  => [
							'number_prefix_invoice',
							'number_digits_invoice',
							'number_next_invoice',
							'payment_terms',
							'invoice_notes',
							'invoice_terms',
						],
					],
				],
			],
			'payments'        => [
				'label'    => __( 'Payment Processors', 'polite-reminder' ),
				'keys'     => [],
				// Opens its own page — the list of providers — rather than
				// falling through to the first child as General settings does.
				'landing'  => true,
				'children' => [
					'bank-details' => [
						'label' => __( 'Bank Details', 'polite-reminder' ),
						'keys'  => [
							'payment_details',
							'payment_details_on',
						],
					],
				],
			],
			'notifications'   => [
				'label' => __( 'Notifications', 'polite-reminder' ),
				'keys'  => [ 'notify_format', 'notify_from_name', 'notify_admin_email' ],
			],
			'support'         => [
				'label' => __( 'Support', 'polite-reminder' ),
				'keys'  => [],
			],
			]
		);

		/*
		 * A page that offers no choice is not shown (the owner, 5 Dec 2026):
		 * Templates only once there is a second template to pick, and the
		 * list of payment processors only once there is a second processor.
		 * With one, Payment Processors opens Bank Details itself.
		 */
		if ( count( \PoliteReminder\Domain\Template::available() ) < 2 ) {
			unset( $sections['general']['children']['templates'] );
		}

		if ( isset( $sections['payments'] ) && count( (array) ( $sections['payments']['children'] ?? [] ) ) < 2 ) {
			unset( $sections['payments']['landing'] );
		}

		return $sections;
	}

	/**
	 * Every page, parents and children alike, keyed by slug.
	 *
	 * The nav is the only thing that cares about the nesting. Validating a
	 * slug, finding what a page owns and routing to it are all questions
	 * about one page, and asking them of a tree means every caller learning
	 * the tree.
	 *
	 * @return array<string, array{label: string, keys: string[]}>
	 */
	private static function pages(): array {
		$flat = [];

		foreach ( self::sections() as $slug => $section ) {
			$flat[ $slug ] = $section;

			foreach ( $section['children'] ?? [] as $child => $under ) {
				$flat[ $child ] = $under;
			}
		}

		return $flat;
	}

	/** The parent a page belongs to, or the page itself when it is one. */
	private static function branch( string $slug ): string {
		foreach ( self::sections() as $parent => $section ) {
			if ( $parent === $slug || isset( $section['children'][ $slug ] ) ) {
				return $parent;
			}
		}

		return $slug;
	}

	/**
	 * Which sub-page is being looked at.
	 *
	 * Anything unrecognised falls back rather than erroring: these arrive in a
	 * query string, and a stale bookmark is not worth a white screen.
	 */
	private static function section(): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- choosing a view.
		$asked = isset( $_GET['section'] ) ? sanitize_key( wp_unslash( $_GET['section'] ) ) : '';

		/*
		 * Getting started, which is the first tab and the one somebody opening
		 * Settings for the first time needs. General was the default because it
		 * is where the fields are — but arriving at the fields is arriving
		 * halfway through, and anybody who wants them is one click away.
		 */
		if ( ! isset( self::pages()[ $asked ] ) ) {
			return 'getting-started';
		}

		/*
		 * A parent opens its first child. General settings is a heading with
		 * no fields of its own, and a page that exists only to list the pages
		 * under it is a click nobody wanted.
		 */
		$page     = self::pages()[ $asked ];
		$children = $page['children'] ?? [];

		return [] === $children || ! empty( $page['landing'] ) ? $asked : (string) array_key_first( $children );
	}

	public function register(): void {
		add_action( 'admin_post_' . self::SAVE_ACTION, [ $this, 'handle_save' ] );
		add_action( 'admin_enqueue_scripts', [ $this, 'enqueue' ] );
	}

	public function enqueue( string $hook ): void {
		if ( ! current_user_can( Menu::CAPABILITY ) ) {
			return;
		}

		if ( ! str_contains( $hook, Menu::SLUG . '-settings' ) ) {
			return;
		}

		// The logo is picked with the media library, which is not loaded on
		// an admin page unless somebody asks for it.
		wp_enqueue_media();

		// filemtime, not the plugin version, the same as the document form's
		// scripts — an edit that does not bump the version otherwise serves
		// from the browser's cache for as long as it likes.
		wp_enqueue_script(
			'polite-reminder-settings',
			plugins_url( 'assets/js/settings.js', \PoliteReminder\PLUGIN_FILE ),
			[ 'jquery' ],
			(string) filemtime( plugin_dir_path( \PoliteReminder\PLUGIN_FILE ) . 'assets/js/settings.js' ),
			true
		);

		wp_localize_script(
			'polite-reminder-settings',
			'PoliteReminderSettings',
			[
				'title'  => __( 'Choose a logo', 'polite-reminder' ),
				'button' => __( 'Use this logo', 'polite-reminder' ),
				'copied' => __( 'Copied', 'polite-reminder' ),
			]
		);

		// The support report's Copy button. Only where the browser can: the clipboard needs a secure page.
		wp_add_inline_script(
			'polite-reminder-settings',
			'(function(){var button=document.querySelector("[data-pr-copy=\"pr-support-report\"]");if(!button||!navigator.clipboard){return;}var said=button.nextElementSibling;button.hidden=false;button.addEventListener("click",function(){navigator.clipboard.writeText(document.getElementById(button.getAttribute("data-pr-copy")).value).then(function(){said.textContent=window.PoliteReminderSettings.copied;window.setTimeout(function(){said.textContent="";},2000);});});}());'
		);

		wp_enqueue_script(
			'polite-reminder-settings-rich',
			plugins_url( 'assets/js/settings-rich.js', \PoliteReminder\PLUGIN_FILE ),
			[],
			(string) filemtime( plugin_dir_path( \PoliteReminder\PLUGIN_FILE ) . 'assets/js/settings-rich.js' ),
			true
		);

		wp_localize_script(
			'polite-reminder-settings-rich',
			'PoliteReminderSettingsRich',
			[
				'linkPrompt'  => __( 'Web address to link to', 'polite-reminder' ),
				'linkInvalid' => __( 'That does not look like a web address.', 'polite-reminder' ),
			]
		);
	}

	/* ---------------------------------------------------------------------
	 * Saving
	 * ------------------------------------------------------------------ */

	public function handle_save(): void {
		if ( ! current_user_can( Menu::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to do that.', 'polite-reminder' ), '', [ 'response' => 403 ] );
		}

		check_admin_referer( self::SAVE_ACTION );

		$errors = [];
		$values = $this->posted();

		/*
		 * Which sub-page this came from, and therefore which settings it is
		 * allowed to touch. Read from the submission but looked up here, so
		 * the list of keys is the server's and not the form's.
		 */
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- checked above.
		$posted_section = isset( $_POST['section'] ) ? sanitize_key( wp_unslash( $_POST['section'] ) ) : '';
		$sections       = self::pages();
		$section        = isset( $sections[ $posted_section ] ) ? $posted_section : 'company';
		$owned          = $sections[ $section ]['keys'];

		/*
		 * The notification and layout editors post here under the
		 * notifications section, but carry none of that page's own fields —
		 * the from name, the admin address, the format. Writing the page's
		 * keys from those posts wrote blanks: every template save cleared the
		 * sender settings and put the format back to HTML. From an editor the
		 * page owns nothing; the editor's own action does the saving.
		 */
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- checked above.
		$from_editor = 'notifications' === $section && ( isset( $_POST['notification'] ) || isset( $_POST['notify_layout_editing'] ) );

		if ( $from_editor ) {
			$owned = [];
		}

		$currency = strtoupper( trim( (string) $values['currency'] ) );

		// Each check only applies if the page that submitted actually asked
		// for the field. Otherwise saving the payment page would reject itself
		// over a currency it never showed.
		if ( in_array( 'currency', $owned, true ) && 1 !== preg_match( '/^[A-Z]{3}$/', $currency ) ) {
			$errors['currency'] = __( 'A currency is three letters, like GBP, EUR or USD.', 'polite-reminder' );
		}

		/*
		 * The two separators have to differ, or 1,234,56 is unreadable by
		 * machine and by eye. Both empty is fine — that is the locale's answer,
		 * not a pair of characters.
		 */
		if (
			in_array( 'decimal_separator', $owned, true )
			&& '' !== $values['decimal_separator']
			&& $values['decimal_separator'] === $values['thousand_separator']
		) {
			$errors['decimal_separator'] = __( 'The decimal point and the thousands separator cannot be the same character.', 'polite-reminder' );
		}

		if ( in_array( 'business_email', $owned, true ) && '' !== $values['business_email'] && ! is_email( $values['business_email'] ) ) {
			$errors['business_email'] = __( 'That does not look like an email address.', 'polite-reminder' );
		}

		// Refused, not blanked: a mistyped address quietly sent every business notification elsewhere.
		if ( in_array( 'notify_admin_email', $owned, true ) && '' !== $values['notify_admin_email'] && ! is_email( $values['notify_admin_email'] ) ) {
			$errors['notify_admin_email'] = __( 'That does not look like an email address.', 'polite-reminder' );
		}

		$tax_rows = in_array( 'tax_rows', $owned, true )
			? (array) json_decode( $values['tax_rows'], true )
			: [];

		foreach ( $tax_rows as $tax_row ) {
			$posted_rate = (string) ( $tax_row['rate'] ?? '' );

			if ( '' !== $posted_rate && 1 !== preg_match( '/^\d{1,3}(\.\d{1,4})?$/', $posted_rate ) ) {
				$errors['tax_rates'] = __( 'A tax rate is a number, like 20 or 5.5.', 'polite-reminder' );
			}

			// A named tax with no rate would be saved at 0% — and, first in the list, become the default.
			if ( '' === $posted_rate && '' !== trim( (string) ( $tax_row['name'] ?? '' ) ) ) {
				$errors['tax_rates'] = __( 'Every tax needs a rate.', 'polite-reminder' );
			}
		}

		if ( [] !== $errors ) {
			FormState::stash( $errors, $values );

			wp_safe_redirect( $this->page_url( [ 'section' => $section ] ) );
			exit;
		}

		$update = [
				'business_name'         => $values['business_name'],
				'business_address'      => $values['business_address'],
				'business_line1'        => $values['business_line1'],
				'business_line2'        => $values['business_line2'],
				'business_city'         => $values['business_city'],
				'business_region'       => $values['business_region'],
				'business_postcode'     => $values['business_postcode'],
				'business_country'      => Countries::is_valid( $values['business_country'] ) ? $values['business_country'] : '',
				'business_email'        => $values['business_email'],
				'business_phone'        => $values['business_phone'],
				'business_website'      => $values['business_website'],
				'business_registration' => $values['business_registration'],
				'logo_id'               => (int) $values['logo_id'],
				'payment_details'       => RichText::clean( $values['payment_details'] ),
				'payment_details_on'    => $values['payment_details_on'],
				'estimate_noun'         => $values['estimate_noun'],
				'currency'              => $currency,
				'currency_symbol'       => $values['currency_symbol'],
				'currency_position'     => 'after' === $values['currency_position'] ? 'after' : 'before',
				'document_template'     => in_array( $values['document_template'], Template::available(), true ) ? $values['document_template'] : Store::document_template(),
				'decimal_separator'     => $values['decimal_separator'],
				'thousand_separator'    => $values['thousand_separator'],
				/*
				 * Empty means "whatever the currency says", so it is stored as
				 * the empty string rather than cast to zero — which is itself a
				 * real answer, and the one the yen wants.
				 */
				'currency_decimals'     => '' === $values['currency_decimals']
					? ''
					: (string) min( 4, max( 0, (int) $values['currency_decimals'] ) ),
				/*
				 * Ticked means do not create, so the stored value is its
				 * opposite — and only when the form offering the box was the
				 * one submitted, so a save from a section without it leaves
				 * the setting alone.
				 */
				'invoice_on_accept'     => '' !== $values['accept_actions_offered']
					? '' === $values['no_invoice_on_accept']
					: Store::invoice_on_accept(),
				'accept_redirect'       => '' !== $values['accept_redirect'],
				// Left blank, left alone: an empty box saved 0 days, and every new invoice was due the day it was issued.
				'estimate_validity'     => '' === trim( $values['estimate_validity'] ) ? Store::estimate_validity() : max( 0, (int) $values['estimate_validity'] ),
				'payment_terms'         => '' === trim( $values['payment_terms'] ) ? Store::payment_terms() : max( 0, (int) $values['payment_terms'] ),
				'estimate_notes'        => $values['estimate_notes'],
				'estimate_terms'        => $values['estimate_terms'],
				'invoice_notes'         => $values['invoice_notes'],
				'invoice_terms'         => $values['invoice_terms'],

				/*
				 * Read from a fixed list of events rather than from whatever
				 * arrived, so a crafted form cannot switch on something that
				 * does not exist — and an unchecked box, which sends nothing
				 * at all, reads as off rather than as unchanged. That second
				 * half is the whole reason this cannot be treated like the
				 * text fields above: "absent" means "unticked" here, and it
				 * means "not on this form" everywhere else.
				 */
				'notify_format'         => Templates::FORMAT_PLAIN === $values['notify_format']
					? Templates::FORMAT_PLAIN
					: Templates::FORMAT_HTML,
				'notify_from_name'      => $values['notify_from_name'],
				'notify_admin_email'    => is_email( $values['notify_admin_email'] ) ? $values['notify_admin_email'] : '',
				// From the lists only; anything else keeps what was there.
				'date_format'           => in_array( $values['date_format'], Store::date_formats(), true ) ? $values['date_format'] : Store::date_format(),
				'paper_size'            => in_array( $values['paper_size'], [ 'a4', 'letter' ], true ) ? $values['paper_size'] : Store::paper(),
		];

		/*
		 * And only the ones this page owns. Everything else stays as it was,
		 * rather than being written back as the empty string `posted()` gives
		 * for a field that was never on the form.
		 */
		$update += self::added_values( $values );

		Store::update( array_intersect_key( $update, array_flip( $owned ) ) );

		/*
		 * The tax list lives in its own table, and the first row is mirrored
		 * into the two old default keys — everything that seeds a new line or
		 * a new document reads those, and they stay true without every reader
		 * learning about the table.
		 */
		if ( in_array( 'tax_rows', $owned, true ) ) {
			$clean = array_map(
				static fn( array $tax_row ): array => [
					'id'   => (int) ( $tax_row['id'] ?? 0 ),
					'name' => (string) ( $tax_row['name'] ?? '' ),
					'rate' => '' === (string) ( $tax_row['rate'] ?? '' ) ? '0' : (string) $tax_row['rate'],
				],
				$tax_rows
			);

			( new TaxRateRepository() )->save_all( $clean );

			Store::update(
				[
					'default_tax_name' => (string) ( $clean[0]['name'] ?? '' ),
					'default_tax_rate' => (string) ( $clean[0]['rate'] ?? '0' ),
				]
			);
		}

		/*
		 * Numbering is its own option — the series and their next numbers live
		 * with the counter that hands them out, not among the words and
		 * colours — so it is written separately rather than folded into the
		 * settings blob. It belongs to the page that shows it, for the same
		 * reason everything above does.
		 */
		/*
		 * The series belonging to the page that was submitted. It used to be
		 * both at once, keyed off a field that stood in for "the general
		 * page" — which stopped standing for anything when general became
		 * four pages and the two series moved to different ones.
		 */
		$writes = array_values(
			array_filter(
				self::SERIES,
				static fn( string $type ): bool => in_array( 'number_prefix_' . $type, $owned, true )
			)
		);

		if ( [] !== $writes ) {
			foreach ( $writes as $type ) {
				$digits = (int) $values[ 'number_digits_' . $type ];

				Numbering::set_prefix(
					$type,
					(string) $values[ 'number_prefix_' . $type ],
					$digits > 0 ? $digits : null
				);

				/*
				 * Where the series carries on from, written only when it is being
				 * moved. Saving the page is not an instruction to rewind: a
				 * document issued between the screen loading and Save being
				 * pressed would otherwise have its number handed out a second
				 * time, and duplicate invoice numbers are found weeks later by an
				 * accountant rather than by anybody who could still explain them.
				 */
				$next = (int) $values[ 'number_next_' . $type ];

				if ( $next > 0 && $next !== Numbering::next( $type ) ) {
					Numbering::set_next( $type, $next );
				}
			}
		}

		$message = 'saved';

		// An add-on page's own step after saving, with the message it chooses.
		if ( isset( $sections[ $section ]['save'] ) && is_callable( $sections[ $section ]['save'] ) ) {
			$message = sanitize_key( (string) call_user_func( $sections[ $section ]['save'], $values ) ) ?: 'saved';
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- checked above.
		$notify = isset( $_POST['notify_action'] ) ? sanitize_key( wp_unslash( $_POST['notify_action'] ) ) : '';

		// The header's Save, pressed in an editor, means what the editor's
		// own Update means. It saved nothing and said "saved".
		if ( '' === $notify && $from_editor ) {
			$notify = 'update';
		}

		if ( 'notifications' === $section && '' !== $notify ) {
			$message = $this->run_notification_action( $notify );
		}

		wp_safe_redirect( $this->page_url( [ 'section' => $section, 'message' => $message ] ) );
		exit;
	}

	/**
	 * The fields add-on pages declare, key => cleaner, from every page.
	 *
	 * @return array<string, callable>
	 */
	private static function added_fields(): array {
		$fields = [];

		foreach ( self::pages() as $page ) {
			foreach ( (array) ( $page['fields'] ?? [] ) as $key => $clean ) {
				if ( is_string( $key ) && is_callable( $clean ) ) {
					$fields[ $key ] = $clean;
				}
			}
		}

		return $fields;
	}

	/**
	 * Add-on fields as they are stored: each posted value through its page's cleaner.
	 *
	 * @param array<string, string> $values
	 * @return array<string, mixed>
	 */
	private static function added_values( array $values ): array {
		$stored = [];

		foreach ( self::added_fields() as $key => $clean ) {
			$stored[ $key ] = $clean( (string) ( $values[ $key ] ?? '' ) );
		}

		return $stored;
	}

	/**
	 * What came in, cleaned but not yet judged.
	 *
	 * Every field is read from a fixed list rather than looping over $_POST,
	 * so a form cannot introduce a setting by inventing a field name.
	 *
	 * @return array<string, string>
	 */
	private function posted(): array {
		$text = static function ( string $key ): string {
			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- checked by the caller.
			return isset( $_POST[ $key ] ) ? sanitize_text_field( wp_unslash( $_POST[ $key ] ) ) : '';
		};

		$block = static function ( string $key ): string {
			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- checked by the caller.
			return isset( $_POST[ $key ] ) ? sanitize_textarea_field( wp_unslash( $_POST[ $key ] ) ) : '';
		};

		$address = $block( 'business_address' );

		/*
		 * A separator is one character, and one of the characters people use is
		 * a space — which sanitize_text_field would trim away to nothing. So it
		 * is stripped of markup and cut to length rather than sanitised as text.
		 */
		$sep = static function ( string $key ): string {
			// wp_kses with nothing allowed, not sanitize_text_field, because that
			// one trims — and a lone space is the whole of what a French site types here.
			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified in handle_save().
			$clean = isset( $_POST[ $key ] ) && is_scalar( $_POST[ $key ] ) ? preg_replace( '/[\r\n\t\0\x0B]/', '', wp_kses( wp_unslash( (string) $_POST[ $key ] ), [] ) ) : '';

			return mb_substr( (string) $clean, 0, 2 );
		};

		/*
		 * The two default blocks are formatted, the same as the fields they
		 * stand in for on a document — so they go through the allowlist rather
		 * than through sanitize_textarea_field, which would eat the list a set
		 * of terms is usually written as.
		 */
		$rich = static function ( string $key ): string {
			// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- cleaned by RichText::clean().
			return isset( $_POST[ $key ] ) && is_scalar( $_POST[ $key ] ) ? RichText::clean( wp_unslash( (string) $_POST[ $key ] ) ) : '';
		};

		/*
		 * The payment block is rich text and is cleaned by the allowlist on
		 * the way to storage, not by sanitize_text_field, which would eat the
		 * markup it is there to carry.
		 */
		$payment = $rich( 'payment_details' );

		/*
		 * The colour input and the hex field are the same setting typed two
		 * ways. Whichever the person touched last is the one they meant, and
		 * the text field is the one that can be pasted into — so it wins when
		 * it says something different and valid.
		 */
		/*
		 * The numbering fields, which are a value per document type rather
		 * than one setting. Read from a fixed list of types for the same
		 * reason every other field is read by name: a form cannot introduce a
		 * series by inventing one.
		 */
		$series = static function ( string $field, string $type ): string {
			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified in handle_save().
			return isset( $_POST[ $field ] ) && is_array( $_POST[ $field ] ) && isset( $_POST[ $field ][ $type ] ) && is_scalar( $_POST[ $field ][ $type ] )
				? sanitize_text_field( wp_unslash( $_POST[ $field ][ $type ] ) ) // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified in handle_save().
				: '';
		};

		/*
		 * The tax list, three parallel arrays into rows. Read positionally —
		 * the columns of one visual row share an index — and a row left
		 * entirely blank is somebody clearing a line rather than an answer.
		 */
		$tax_rows = [];

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified in handle_save().
		$tax_names = isset( $_POST['tax_name'] ) && is_array( $_POST['tax_name'] ) ? map_deep( wp_unslash( $_POST['tax_name'] ), 'sanitize_text_field' ) : [];

		foreach ( array_values( $tax_names ) as $i => $tax_name ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified in handle_save().
			$ids = isset( $_POST['tax_id'] ) && is_array( $_POST['tax_id'] ) ? array_values( map_deep( wp_unslash( $_POST['tax_id'] ), 'absint' ) ) : [];
			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified in handle_save().
			$rates = isset( $_POST['tax_rate'] ) && is_array( $_POST['tax_rate'] ) ? array_values( map_deep( wp_unslash( $_POST['tax_rate'] ), 'sanitize_text_field' ) ) : [];

			$row = [
				'id'   => is_scalar( $ids[ $i ] ?? null ) ? (int) $ids[ $i ] : 0,
				'name' => is_scalar( $tax_name ) ? sanitize_text_field( (string) $tax_name ) : '',
				'rate' => is_scalar( $rates[ $i ] ?? null ) ? sanitize_text_field( (string) $rates[ $i ] ) : '',
			];

			if ( '' !== $row['name'] || '' !== $row['rate'] ) {
				$tax_rows[] = $row;
			}
		}

		$numbering = [];

		foreach ( self::SERIES as $type ) {
			$numbering[ 'number_prefix_' . $type ] = $series( 'number_prefix', $type );
			$numbering[ 'number_digits_' . $type ] = $series( 'number_digits', $type );
			$numbering[ 'number_next_' . $type ]   = $series( 'number_next', $type );
		}

		$added = [];

		foreach ( array_keys( self::added_fields() ) as $key ) {
			$added[ $key ] = $text( $key );
		}

		return $added + $numbering + [
			'payment_details_on'    => $text( 'payment_details_on' ),
			'business_name'         => $text( 'business_name' ),
			'business_address'      => $address,
			'business_line1'        => $text( 'business_line1' ),
			'business_line2'        => $text( 'business_line2' ),
			'business_city'         => $text( 'business_city' ),
			'business_region'       => $text( 'business_region' ),
			'business_postcode'     => $text( 'business_postcode' ),
			'business_country'      => $text( 'business_country' ),
			'business_email'        => $text( 'business_email' ),
			'business_phone'        => $text( 'business_phone' ),
			'business_website'      => esc_url_raw( $text( 'business_website' ) ),
			'business_registration' => $text( 'business_registration' ),
			'logo_id'               => $text( 'logo_id' ),
			'payment_details'       => $payment,
			'estimate_noun'         => $text( 'estimate_noun' ),
			'currency'              => $text( 'currency' ),
			'currency_symbol'       => $text( 'currency_symbol' ),
			'currency_position'     => $text( 'currency_position' ),
			'document_template'     => $text( 'document_template' ),
			'decimal_separator'     => $sep( 'decimal_separator' ),
			'thousand_separator'    => $sep( 'thousand_separator' ),
			'currency_decimals'     => $text( 'currency_decimals' ),
			'accept_actions_offered' => $text( 'accept_actions_offered' ),
			'no_invoice_on_accept'  => $text( 'no_invoice_on_accept' ),
			'accept_redirect'       => $text( 'accept_redirect' ),
			'estimate_validity'     => $text( 'estimate_validity' ),
			'payment_terms'         => $text( 'payment_terms' ),
			'estimate_notes'        => $rich( 'estimate_notes' ),
			'estimate_terms'        => $rich( 'estimate_terms' ),
			'invoice_notes'         => $rich( 'invoice_notes' ),
			'invoice_terms'         => $rich( 'invoice_terms' ),
			'tax_rows'              => (string) wp_json_encode( $tax_rows ),
			'date_format'           => $text( 'date_format' ),
			'paper_size'            => $text( 'paper_size' ),
			'notify_format'         => $text( 'notify_format' ),
			'notify_from_name'      => $text( 'notify_from_name' ),
			'notify_admin_email'    => $text( 'notify_admin_email' ),
		];
	}

	/* ---------------------------------------------------------------------
	 * The screen
	 * ------------------------------------------------------------------ */

	public function render(): void {
		if ( ! current_user_can( Menu::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to view this page.', 'polite-reminder' ), '', [ 'response' => 403 ] );
		}

		$state  = FormState::take();
		$errors = $state['errors'] ?? [];

		// What was typed, if a save bounced; otherwise what is stored.
		$value = static function ( string $key, string $stored ) use ( $state ): string {
			return isset( $state['values'][ $key ] ) ? (string) $state['values'][ $key ] : $stored;
		};

		$section = self::section();

		/*
		 * pages(), not sections(). section() answers with a page, and half
		 * the pages are children — General settings is a heading, and Company
		 * Info is what you actually open. sections() holds only the parents,
		 * so every child page looked itself up in a map it was not in.
		 */
		$page     = self::pages()[ $section ];
		$saveable = [] !== $page['keys'];

		/*
		 * Or it saves something that is not a key of its own. An add-on's
		 * page can be one box that changes part of a setting several pages
		 * share and none owns — so it declares no keys, and was drawn with
		 * no Save: the box could be ticked and never kept (found by the
		 * owner on staging, 25 Nov 2026). A page with buttons of its own in
		 * this row saves through those.
		 */
		if ( ! $saveable && isset( $page['save'] ) && is_callable( $page['save'] ) && ! isset( $page['actions'] ) ) {
			$saveable = true;
		}

		// The nav wants the parents: it draws the branches, and opens the one
		// the current page sits in.
		$branches = self::sections();

		echo '<div class="wrap pr-settings">';

		printf(
			'<form method="post" action="%s" class="pr-settings-form">',
			esc_url( admin_url( 'admin-post.php' ) )
		);
		printf( '<input type="hidden" name="action" value="%s">', esc_attr( self::SAVE_ACTION ) );
		printf( '<input type="hidden" name="section" value="%s">', esc_attr( $section ) );
		wp_nonce_field( self::SAVE_ACTION );

		/*
		 * The heading and Save on one row.
		 *
		 * They were two: the title with its own rule, then a strip holding a
		 * single button and a second rule, then the settings. That is a lot of
		 * empty page above the first thing anybody came here to change.
		 *
		 * Save only where there is something to save. A Save button over a
		 * page of links is a button that does nothing, and one that does
		 * nothing teaches you not to trust the ones that do — so on those
		 * pages the row is the title alone, which is the header every other
		 * admin screen has.
		 */
		echo '<div class="pr-nav"><div class="pr-nav-plain pr-nav-head"><div class="pr-nav-title">';
		/*
		 * The heading names the open page, with Settings ahead of it. Every
		 * page said only "Settings", and the one thing saying which of the
		 * twelve you were on was the highlight in the nav — on a page of
		 * fields called Notes, that is not enough to know whose notes.
		 */
		printf(
			'<h1 class="wp-heading-inline"><span class="pr-crumb">%s</span>%s</h1>',
			esc_html__( 'Settings', 'polite-reminder' ),
			esc_html( self::pages()[ $section ]['label'] )
		);
		echo '</div>';

		if ( $saveable ) {
			echo '<div class="pr-nav-save">';
			submit_button( __( 'Save', 'polite-reminder' ), 'primary', 'submit', false );
			echo '</div>';
		} elseif ( isset( self::pages()[ $section ]['actions'] ) && is_callable( self::pages()[ $section ]['actions'] ) ) {
			echo '<div class="pr-nav-save">';
			call_user_func( self::pages()[ $section ]['actions'] );
			echo '</div>';
		}

		echo '</div></div>';

		echo '<hr class="wp-header-end" />';

		$this->notices( $errors );

		echo '<div class="pr-settings-layout">';

		$this->section_nav( $section, $branches );

		echo '<div class="pr-settings-body">';

		match ( $section ) {
			'getting-started' => $this->getting_started(),
			'licensing'       => $this->licensing_page( $value ),
			'payments'        => $this->payments_page(),
			'bank-details'    => $this->bank_details_page( $value ),
			'notifications'   => $this->notifications_page( $errors ),
			'support'         => $this->support_page(),
			'localisation'    => $this->localisation_page( $value, $errors ),
			'templates'       => $this->templates_page( $value ),
			'estimates'       => $this->estimate_defaults_page( $value, $errors ),
			'invoices'        => $this->invoice_defaults_page( $value, $errors ),
			default           => isset( self::pages()[ $section ]['render'] ) && is_callable( self::pages()[ $section ]['render'] )
				? call_user_func( self::pages()[ $section ]['render'], $value, $errors, $this )
				: $this->company_page( $value, $errors ),
		};

		echo '</div></div></form></div>';
	}

	/**
	 * The list of sub-pages down the left.
	 *
	 * Links rather than tabs across the top, because there are seven of them
	 * and they will not stay at seven — a row of tabs runs out of width and
	 * wraps into two rows, which reads as two groups.
	 *
	 * @param array<string, array{label: string, keys: string[]}> $sections
	 */
	private function section_nav( string $current, array $sections ): void {
		printf(
			'<nav class="pr-settings-nav" aria-label="%s"><ul>',
			esc_attr__( 'Settings sections', 'polite-reminder' )
		);

		$open = self::branch( $current );

		foreach ( $sections as $slug => $section ) {
			$children = $section['children'] ?? [];
			$here     = $slug === $current;

			/*
			 * A parent is never the current page — section() sends it to its
			 * first child — so it is marked as the open branch instead, which
			 * is what a reader wants from a heading above an indented list.
			 */
			printf(
				'<li><a href="%1$s" class="pr-settings-link%2$s%3$s"%4$s>%5$s</a>',
				esc_url( $this->page_url( [ 'section' => $slug ] ) ),
				$here ? ' is-current' : '',
				[] !== $children && $slug === $open ? ' is-open' : '',
				$here ? ' aria-current="page"' : '',
				esc_html( $section['label'] )
			);

			/*
			 * Drawn only for the branch being looked at. All of them at once
			 * is a list of fourteen where the seven headings were the point,
			 * and a tree that never folds is not a tree.
			 */
			if ( [] !== $children && $slug === $open ) {
				echo '<ul class="pr-settings-sub">';

				foreach ( $children as $child => $under ) {
					printf(
						'<li><a href="%1$s" class="pr-settings-link%2$s"%3$s>%4$s</a></li>',
						esc_url( $this->page_url( [ 'section' => $child ] ) ),
						$child === $current ? ' is-current' : '',
						$child === $current ? ' aria-current="page"' : '',
						esc_html( $under['label'] )
					);
				}

				echo '</ul>';
			}

			echo '</li>';
		}

		echo '</ul></nav>';
	}

	/**
	 * Who the documents are from: the business, and the mark it puts on them.
	 */
	private function company_page( callable $value, array $errors ): void {
		Ui::panel(
			__( 'Your business', 'polite-reminder' ),
			function () use ( $value, $errors ): void {
				$this->business_fields( $value, $errors );
			},
			'pr-business'
		);

		Ui::panel(
			__( 'Logo', 'polite-reminder' ),
			function () use ( $value ): void {
				$this->logo_field( $value );
			},
			'pr-logo'
		);
	}

	/**
	 * One way of being paid per page, the same shape General settings takes.
	 * The page was one long panel holding the bank details and the choice
	 * of where they print — and everything added after would have gone
	 * into the same pile.
	 */
	/**
	 * Every way a client can pay, one row each, with where it stands.
	 *
	 * The parent used to fall straight through to its first page, which made
	 * that look like the only answer rather than the first of several.
	 */
	private function payments_page(): void {
		/*
		 * In the order of the nav beside it.
		 */
		$providers = [
			[
				'name'   => __( 'Bank Details', 'polite-reminder' ),
				'what'   => __( 'Your bank details, printed on each invoice for payment by transfer.', 'polite-reminder' ),
				'url'    => $this->page_url( [ 'section' => 'bank-details' ] ),
				'state'  => '' !== trim( wp_strip_all_tags( Store::payment_details() ) ) ? 'active' : 'unset',
			],
		];

		/**
		 * Filters the payment processors listed, each with its name, what it
		 * does, where it is set up and its state: active, off or unset.
		 * An add-on lists its own here.
		 *
		 * @param array<int, array{name: string, what: string, url: string, state: string}> $providers
		 */
		$providers = (array) apply_filters( 'polite_reminder_payment_providers', $providers );

		$words = [
			'active' => [ 'pr-notify-yes', __( 'Active', 'polite-reminder' ) ],
			'off'    => [ 'pr-notify-no', __( 'Off', 'polite-reminder' ) ],
			'unset'  => [ 'pr-notify-no', __( 'Not set up', 'polite-reminder' ) ],
		];

		Ui::panel(
			__( 'Payment processors', 'polite-reminder' ),
			static function () use ( $providers, $words ): void {
				echo '<ul class="pr-providers">';

				foreach ( $providers as $provider ) {
					[ $class, $word ] = $words[ $provider['state'] ] ?? $words['unset'];

					printf(
						'<li class="pr-provider"><span class="pr-provider-what">%1$s<span class="description">%2$s</span></span>'
						. '<span class="pr-notify-marks"><span class="pr-notify-state %3$s">%4$s</span></span></li>',
						'' === $provider['url']
							? '<strong>' . esc_html( $provider['name'] ) . '</strong>'
							: sprintf( '<a href="%s">%s</a>', esc_url( $provider['url'] ), esc_html( $provider['name'] ) ),
						esc_html( $provider['what'] ),
						esc_attr( $class ),
						esc_html( $word )
					);
				}

				echo '</ul>';
			},
			'pr-providers'
		);
	}

	private function bank_details_page( callable $value ): void {
		Ui::panel(
			__( 'Bank Details', 'polite-reminder' ),
			function () use ( $value ): void {
				$this->bank_details_fields( $value );
			},
			'pr-bank-details'
		);
	}

	/**
	 * The welcome, as the shop site says it: what the plugin does on the
	 * left, a drawing of a document being accepted and paid on the right,
	 * and the three steps of a job under both. The words are the site's,
	 * with the nouns the business uses, and the buttons start the work
	 * rather than sell it.
	 */
	private function hero( string $start, bool $set_up ): void {
		$estimates = Words::lower_plural();
		$money     = ( new \PoliteReminder\Domain\Money( 124800, Store::currency() ) )->format();

		echo '<section class="pr-hero"><div class="pr-hero-in"><div class="pr-hero-say">';

		// The way to the website, named by its address; the arrow says it leaves the page.
		printf(
			'<p><a class="pr-hero-eyebrow" href="https://polite-reminder.com" target="_blank" rel="noopener">%s <span aria-hidden="true">↗</span></a></p>',
			'polite-reminder.com'
		);
		printf( '<h2 class="pr-hero-title">%s</h2>', esc_html__( 'Quote, invoice and get paid.', 'polite-reminder' ) );
		printf(
			'<p class="pr-hero-lede">%s</p>',
			esc_html(
				sprintf(
					/* translators: 1: what the business calls estimates, lower case and plural; 2: invoices, likewise. */
					__( 'Create %1$s and %2$s here in WordPress. Your clients open them in a browser and accept them online, on a page carrying your name and your logo.', 'polite-reminder' ),
					$estimates,
					Words::in_sentence( Words::invoice() ) . 's'
				)
			)
		);
		printf(
			'<p class="pr-hero-acts"><a class="button button-primary button-hero" href="%1$s">%2$s</a> <a class="button button-hero" href="%3$s">%4$s</a></p>',
			esc_url( $start ),
			esc_html( $set_up ? __( 'Settings', 'polite-reminder' ) : __( 'Get started', 'polite-reminder' ) ),
			esc_url( $this->page_url( [ 'section' => 'licensing' ] ) ),
			esc_html__( 'Licensing', 'polite-reminder' )
		);

		echo '</div><div class="pr-hero-show" aria-hidden="true">';

		printf( '<img class="pr-hero-owl" src="%s" alt="" width="360" height="360" />', esc_url( plugins_url( 'assets/logo.svg', \PoliteReminder\PLUGIN_FILE ) ) );
		printf(
			'<div class="pr-hero-sheet"><div class="pr-hero-sheet-head"><span class="pr-hero-sheet-title">%1$s</span><span class="pr-hero-sheet-logo"></span></div>'
			. '<div class="pr-hero-sheet-meta"><span></span><span></span></div>'
			. '<div class="pr-hero-sheet-rows"><span></span><span></span><span></span></div>'
			. '<div class="pr-hero-sheet-sum"><span>%2$s</span></div>'
			. '<div class="pr-hero-sheet-pay">%3$s</div></div>',
			esc_html( Words::invoice() ),
			esc_html( $money ),
			esc_html(
				__( 'Download PDF', 'polite-reminder' )
			)
		);
		printf(
			'<div class="pr-hero-toast pr-hero-toast-accept"><span class="pr-hero-mark pr-hero-mark-blue">✓</span>%1$s</div>'
			. '<div class="pr-hero-toast pr-hero-toast-paid"><span class="pr-hero-mark pr-hero-mark-green">✓</span>%2$s <strong>%3$s</strong></div>',
			esc_html(
				/* translators: %s: what the business calls an estimate. */
				sprintf( __( '%s accepted', 'polite-reminder' ), Words::singular() )
			),
			esc_html__( 'Payment recorded', 'polite-reminder' ),
			esc_html( $money )
		);

		echo '</div></div>';

		$steps = [
			[
				'blue',
				/* translators: %s: what the business calls an estimate, with "a" or "an". */
				sprintf( __( 'Create %s', 'polite-reminder' ), Words::with_article( Words::singular() ) ),
				__( 'Build it line by line and send your client a link. They can view it online, download the PDF, and accept or decline it.', 'polite-reminder' ),
			],
			[
				'amber',
				/* translators: %s: what the business calls an invoice, with "a" or "an". */
				sprintf( __( 'Turn it into %s', 'polite-reminder' ), Words::with_article( Words::invoice() ) ),
				__( 'One click when they accept, with nothing retyped — the same lines, the same wording, your numbering.', 'polite-reminder' ),
			],
			[
				'green',
				__( 'Get paid', 'polite-reminder' ),
				__( 'Print your bank details on the invoice, record transfers and part payments against it, and send a reminder when one is late.', 'polite-reminder' ),
			],
		];

		printf( '<h3 class="pr-hero-band">%s</h3><ol class="pr-hero-steps">', esc_html__( 'How it works', 'polite-reminder' ) );

		foreach ( $steps as $at => [ $tone, $title, $text ] ) {
			printf(
				'<li><span class="pr-hero-step pr-hero-step-%1$s" aria-hidden="true">%2$d</span><h4>%3$s</h4><p>%4$s</p></li>',
				esc_attr( $tone ),
				(int) ( $at + 1 ),
				esc_html( $title ),
				esc_html( $text )
			);
		}

		echo '</ol></section>';
	}

	/**
	 * The setup checklist: each step, whether it is done, and where it is
	 * done. Read from what is stored, so it cannot claim a thing is done that
	 * is not.
	 *
	 * @return array<int, array{done: bool, label: string, note: string, url: string}>
	 */
	private function setup_steps(): array {
		/*
		 * Whether one exists, not how many. This runs on every admin page of
		 * the site, through the menu and the admin bar, and counting each
		 * kind by every view was some forty queries to learn a yes or no.
		 */
		$created = ( new DocumentRepository() )->any();

		$new_invoice = add_query_arg(
			[ 'page' => Menu::SLUG . '-invoices', 'action' => 'new' ],
			admin_url( 'admin.php' )
		);

		/*
		 * In the order a business sets up in: who it is, what money looks
		 * like, how it is paid, that email works, and then a document. Each
		 * links to the exact place the step is done — the logo to its own
		 * panel, the test to the test panel — rather than to a page that
		 * contains it somewhere.
		 */
		$steps = [
			[
				'done'  => '' !== trim( (string) Store::get( 'business_name', '' ) ),
				'label' => __( 'Add your business details', 'polite-reminder' ),
				'note'  => __( 'The name, address and registration printed at the top of every document.', 'polite-reminder' ),
				'url'   => $this->page_url( [ 'section' => 'company' ] ) . '#pr-business',
			],
			[
				'done'  => 0 < (int) Store::get( 'logo_id', 0 ),
				'label' => __( 'Add your logo', 'polite-reminder' ),
				'note'  => __( 'Optional, though it is the first thing a client sees.', 'polite-reminder' ),
				'url'   => $this->page_url( [ 'section' => 'company' ] ) . '#pr-logo',
			],
			[
				/*
				 * Ticked once the currency has been saved. Tax is optional —
				 * plenty of businesses charge none — so a site with no rates
				 * is not unfinished. The currency always reads as something,
				 * GBP until told otherwise, so what is asked is whether it has
				 * been stored, which only saving the Localisation page does. A
				 * saved tax rate counts too: nobody reached those without
				 * passing the currency.
				 */
				'done'  => null !== Store::get( 'currency', null ) || [] !== ( new TaxRateRepository() )->all(),
				'label' => __( 'Set your currency and tax', 'polite-reminder' ),
				'note'  => __( 'The currency every amount is shown in, and the tax rates offered on each line.', 'polite-reminder' ),
				'url'   => $this->page_url( [ 'section' => 'localisation' ] ),
			],
			[
				'done'  => '' !== trim( (string) Store::get( 'payment_details', '' ) ),
				'label' => __( 'Add your bank details', 'polite-reminder' ),
				'note'  => __( 'Printed at the foot of every invoice, for clients paying by bank transfer.', 'polite-reminder' ),
				'url'   => $this->page_url( [ 'section' => 'bank-details' ] ),
			],
			[
				// Not get_option(): on a site that has never sent a test that was a query on every page.
				'done'  => 0 < (int) \PoliteReminder\Support\Autoload::read( self::TESTED_OPTION, 0 ),
				'label' => __( 'Send a test notification', 'polite-reminder' ),
				'note'  => __( 'Confirms that this site can deliver email to your clients.', 'polite-reminder' ),
				'url'   => $this->page_url( [ 'section' => 'notifications' ] ) . '#pr-notify-test',
			],
			[
				'done'  => $created,
				'label' => __( 'Create your first invoice', 'polite-reminder' ),
				'note'  => sprintf(
					/* translators: %s: what the business calls estimates, lower case and plural. */
					__( 'Or begin with %s, if the work is not yet agreed.', 'polite-reminder' ),
					Words::lower_plural()
				),
				'url'   => $new_invoice,
			],
		];

		/**
		 * Filters the Getting started checklist. Each step has done, label,
		 * note and url. An add-on adds steps of its own.
		 *
		 * @param array<int, array<string, mixed>> $steps
		 */
		$steps = (array) apply_filters( 'polite_reminder_setup_steps', $steps );

		return $steps;
	}

	/**
	 * Whether every step of the checklist is done — until it is, the
	 * plugin's menu opens on Getting started rather than the dashboard.
	 */
	public static function setup_done(): bool {
		/*
		 * Asked up to three times a page — the welcome redirect, the menu
		 * link and the admin bar. Only a yes is kept: a step done part way
		 * through a request should still be seen, and a finished site never
		 * comes undone by anything in one.
		 */
		static $done = false;

		if ( $done ) {
			return true;
		}

		foreach ( ( new self() )->setup_steps() as $step ) {
			if ( ! $step['done'] ) {
				return false;
			}
		}

		$done = true;

		return true;
	}

	/** Getting started, the page a new install is sent to. */
	public static function start_url(): string {
		return admin_url( 'admin.php?page=' . Menu::SLUG . '-settings&section=getting-started' );
	}

	private function getting_started(): void {
		$steps = $this->setup_steps();

		$done = count( array_filter( $steps, static fn( array $step ): bool => (bool) $step['done'] ) );

		/*
		 * The hero's first button goes to the first step not yet done — the
		 * business details, on a new site — and, once every step is, to the
		 * settings it was all done in.
		 */
		$next = null;

		foreach ( $steps as $step ) {
			if ( ! $step['done'] ) {
				$next = $step['url'];
				break;
			}
		}

		$this->hero( $next ?? $this->page_url( [ 'section' => 'company' ] ), null === $next );

		Ui::panel(
			__( 'Getting started', 'polite-reminder' ),
			static function () use ( $steps, $done ): void {
				printf(
					'<div class="pr-progress"><span class="pr-progress-text">%1$s</span>'
					. '<span class="pr-progress-bar" aria-hidden="true"><span style="width:%2$.1f%%"></span></span></div>',
					esc_html(
						sprintf(
							/* translators: 1: steps finished, 2: steps in all. */
							__( '%1$d of %2$d done', 'polite-reminder' ),
							$done,
							count( $steps )
						)
					),
					(float) ( 100 * $done / max( 1, count( $steps ) ) )
				);

				echo '<ol class="pr-steps">';

				foreach ( $steps as $step ) {
					printf(
						'<li class="pr-step%1$s"><span class="pr-step-mark" aria-hidden="true">%2$s</span>'
						. '<span class="pr-step-text"><span class="pr-step-head"><a href="%3$s">%4$s</a></span>'
						. '<span class="pr-step-note">%5$s</span></span></li>',
						$step['done'] ? ' is-done' : '',
						$step['done'] ? '<span class="dashicons dashicons-yes"></span>' : '',
						esc_url( $step['url'] ),
						esc_html( $step['label'] ),
						esc_html( $step['note'] )
					);
				}

				echo '</ol>';
			},
			'pr-getting-started'
		);
	}

	/**
	 * What this is, before the list of things to do about it.
	 *
	 * Written as three things it does rather than as a category it belongs to.
	 * "An estimate and invoice plugin" is a shelf label — it tells somebody
	 * who has already installed the thing nothing at all, and the sentences
	 * after it were a list of steps, which is instructions rather than a
	 * welcome.
	 *
	 * Nothing here about who it is meant for. Whoever is reading has already
	 * installed it, and naming the sort of business it suits narrows rather
	 * than welcomes: a reader who does not recognise themselves in the list has
	 * been told on the first page they opened that this is not for them.
	 *
	 * Every claim is something the plugin actually does today. It would be very
	 * easy to write a paragraph here about chasing overdue invoices, which is
	 * the name of the thing and not yet one of its features.
	 *
	 * Shaped as a line, two halves and a grid rather than as three paragraphs.
	 * Three paragraphs is an essay somebody either reads or does not; this way
	 * the sentence answers "what is it", the halves answer "how does it go",
	 * and the grid answers "does it do the one thing I need", which is the
	 * question most people actually arrive with.
	 */

	/*
	 * The four below have nothing in them yet, and say so rather than showing
	 * an empty box. A page that looks like a feature and does nothing is worse
	 * than one that admits it is not built: the first wastes somebody's
	 * afternoon looking for the switch.
	 */

	/**
	 * The four messages, and whether each one goes.
	 *
	 * Two leave — a client is told a document is waiting for them. Two
	 * arrive — the business is told a client has done something. Grouped that
	 * way rather than by document type, because "does this reach my client"
	 * is a different question from "does this reach me", and they are the two
	 * questions somebody actually has.
	 */
	/**
	 * The notifications: which are on, how they are worded, and how they send.
	 *
	 * One event at a time, like the rest of this screen. A list of the five,
	 * and behind each of them the subject and body it will use — because a
	 * business changing the wording of its invoice email is doing one thing,
	 * and a page that puts five editors on top of each other makes it look
	 * like five.
	 */
	/**
	 * Notifications, laid out the way Sprout Invoices lays them out — the
	 * system this replaces, and the shape its user already knows. A list of
	 * the notifications with their enabled state, the standard settings, a
	 * test panel, and one editor per notification with its shortcodes beneath
	 * it.
	 */
	/**
	 * @param array<string, string> $errors
	 */
	private function notifications_page( array $errors = [] ): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- choosing what to draw, not acting.
		if ( isset( $_GET['layout'] ) ) {
			$this->layout_editor();

			return;
		}

		$editing = $this->editing_notification();

		if ( '' !== $editing ) {
			$this->notification_editor( $editing );

			return;
		}

		$this->delivery_notice();

		// What is sent with nobody pressing anything: the Send panel on a document sends any of them by hand, on or off.
		Ui::panel(
			__( 'Automatic notifications', 'polite-reminder' ),
			function (): void {
				$this->notification_list();
			},
			'pr-notify-list'
		);

		Ui::panel(
			__( 'Standard Settings', 'polite-reminder' ),
			function () use ( $errors ): void {
				$this->standard_settings( $errors );
			},
			'pr-notify-standard'
		);

		Ui::panel(
			__( 'Test Notifications', 'polite-reminder' ),
			function (): void {
				$this->test_panel();
			},
			'pr-notify-test'
		);
	}

	/**
	 * A warning while the site has no mail service configured.
	 *
	 * Shown on the notifications list, which is the screen where somebody is
	 * deciding to rely on email — the moment the warning is worth reading.
	 * It is not dismissible, because the condition it describes has not gone
	 * away; it removes itself the day an SMTP plugin is active. The `inline`
	 * class keeps it where it is printed instead of WordPress moving it to
	 * the top of the screen among the save notices.
	 */
	private function delivery_notice(): void {
		if ( Postman::transport_configured() ) {
			return;
		}

		$plugins = [
			'WP Mail SMTP' => 'https://wordpress.org/plugins/wp-mail-smtp/',
			'FluentSMTP'   => 'https://wordpress.org/plugins/fluent-smtp/',
			'Post SMTP'    => 'https://wordpress.org/plugins/post-smtp/',
		];

		$links = [];

		foreach ( $plugins as $name => $url ) {
			$links[] = sprintf(
				'<a href="%s" target="_blank" rel="noopener noreferrer">%s</a>',
				esc_url( $url ),
				esc_html( $name )
			);
		}

		printf(
			'<div class="notice notice-warning inline"><p><strong>%s</strong> %s</p><p>%s %s</p></div>',
			esc_html__( 'No SMTP plugin is detected on this site.', 'polite-reminder' ),
			esc_html__( 'Without one, WordPress sends email through the web server, and many hosts deliver it unreliably or not at all.', 'polite-reminder' ),
			esc_html__( 'Install an SMTP plugin to send through a mail service. Widely used plugins:', 'polite-reminder' ),
			wp_kses( implode( ', ', $links ), Html::allowed() )
		);
	}

	/** Which notification the screen was asked to edit, if any. */
	private function editing_notification(): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- choosing what to draw, not acting.
		$asked = isset( $_GET['notification'] ) ? sanitize_key( wp_unslash( $_GET['notification'] ) ) : '';

		return Notifications::is_valid( $asked ) ? $asked : '';
	}

	/**
	 * The notifications, each with its state and a way in.
	 *
	 * A plain list rather than a table of switches. The tick and the cross
	 * say what is enabled at a glance; changing it is done on the
	 * notification itself, beside the message it enables, which is where
	 * that decision has its context.
	 */
	private function notification_list(): void {
		$labels   = Notifications::events();
		$audience = Notifications::audiences();

		/*
		 * Grouped by who receives them, because that is the question this
		 * screen kept failing to answer: three address fields below the list
		 * all read alike until the list itself says which messages are a
		 * client's and which are yours. The admin address field points at the
		 * "To you" group by name, so the two panels explain each other.
		 */
		$groups = [
			'client'   => __( 'To your client', 'polite-reminder' ),
			'business' => __( 'To you', 'polite-reminder' ),
		];

		// The two groups side by side, folding to one column when narrow.
		echo '<div class="pr-notify-groups">';

		foreach ( $groups as $side => $heading ) {
			$events = array_filter(
				array_keys( $labels ),
				static fn( string $event ): bool => $side === ( $audience[ $event ] ?? 'client' )
			);

			if ( [] === $events ) {
				continue;
			}

			echo '<div class="pr-notify-side">';

			printf( '<h3 class="pr-notify-group">%s</h3>', esc_html( $heading ) );

			echo '<ul class="pr-notify-nav">';

			foreach ( $events as $event ) {
				$this->notification_item( $event, $labels[ $event ] );
			}

			echo '</ul></div>';
		}

		echo '</div>';
	}

	/**
	 * One notification on the list: its name, its state, and a way in.
	 *
	 * The state is a word in a chip, not a bare tick. A tick with no column
	 * head could mean enabled, customised or working, and a mark that needs
	 * the reader to guess its question is not answering it.
	 */
	private function notification_item( string $event, string $label ): void {
		$enabled = ! empty( Store::notifications()[ $event ] );
		$on      = $enabled;

		// Sent only by hand here, so neither On nor Off.
		if ( ! Notifications::sends_itself( $event ) ) {
			printf(
				'<li><a href="%1$s">%2$s</a><span class="pr-notify-marks">%3$s</span></li>',
				esc_url( $this->page_url( [ 'section' => 'notifications', 'notification' => $event ] ) ),
				esc_html( $label ),
				Templates::is_edited( $event )
					? '<span class="pr-notify-edited">' . esc_html__( 'customised', 'polite-reminder' ) . '</span>'
					: ''
			);

			return;
		}

		printf(
			'<li><a href="%1$s">%2$s</a>'
			. '<span class="pr-notify-marks">%6$s'
			. '<span class="pr-notify-state %3$s">%4$s%5$s</span>'
			. '</span></li>',
			esc_url( $this->page_url( [ 'section' => 'notifications', 'notification' => $event ] ) ),
			esc_html( $label ),
			$on ? 'pr-notify-yes' : 'pr-notify-no',
			$on ? '&#10003; ' : '',
			$on ? esc_html__( 'On', 'polite-reminder' ) : esc_html__( 'Off', 'polite-reminder' ),
			Templates::is_edited( $event )
				? '<span class="pr-notify-edited">' . esc_html__( 'customised', 'polite-reminder' ) . '</span> '
				: ''
		);
	}

	/**
	 * @param array<string, string> $errors From a save that was refused. The refusal of a mistyped
	 *                                      admin address was never shown: this had no errors to read.
	 */
	private function standard_settings( array $errors = [] ): void {
		echo '<table class="form-table pr-compact pr-stacked" role="presentation"><tbody>';

		$this->text_row(
			'notify_from_name',
			__( 'From name', 'polite-reminder' ),
			(string) Store::get( 'notify_from_name', '' ),
			[
				'class'       => 'regular-text',
				'placeholder' => Store::business_name(),
			]
		);

		/*
		 * The help only appears when there is something to explain. On a host
		 * with no usable mail domain the from address falls back to the
		 * business email itself, which the address on screen already says —
		 * the sentence is for the other case, where mail leaves on the site's
		 * own domain and replies come back somewhere else.
		 */
		$from = Postman::from_address();

		$this->row(
			'notify_sent_from',
			__( 'From email', 'polite-reminder' ),
			static function () use ( $from ): void {
				printf( '<code>%s</code>', esc_html( $from ) );
			},
			$from === Store::business_email()
				? ''
				: sprintf(
					/* translators: %s: the business email address. */
					__( 'Notification email is sent from this address on your site\'s own domain. Replies are delivered to your business email, %s.', 'polite-reminder' ),
					Store::business_email()
				)
		);

		$this->text_row(
			'notify_admin_email',
			__( 'Admin notifications', 'polite-reminder' ),
			(string) Store::get( 'notify_admin_email', '' ),
			[
				'class'       => 'regular-text',
				'error'       => $errors['notify_admin_email'] ?? '',
				'placeholder' => Store::business_email(),
				'help'        => sprintf(
					/* translators: %s: the heading of the business-facing group on the notification list. */
					__( 'The notifications listed under “%s” are delivered to this address.', 'polite-reminder' ),
					__( 'To you', 'polite-reminder' )
				),
			]
		);

		$this->row(
			'notify_format',
			__( 'Email format', 'polite-reminder' ),
			static function (): void {
				printf(
					'<select name="notify_format" id="notify_format">'
					. '<option value="html"%1$s>%2$s</option>'
					. '<option value="plain"%3$s>%4$s</option></select>',
					Templates::FORMAT_HTML === Templates::format() ? ' selected' : '',
					esc_html__( 'HTML', 'polite-reminder' ),
					Templates::FORMAT_PLAIN === Templates::format() ? ' selected' : '',
					esc_html__( 'Plain Text', 'polite-reminder' )
				);
			},
			__( 'Each notification has a separate template for each format. The editor shows the template for the format selected here.', 'polite-reminder' )
		);

		$this->row(
			'notify_layout',
			__( 'Email layout', 'polite-reminder' ),
			function (): void {
				printf(
					'<a class="button" href="%1$s">%2$s</a>%3$s',
					esc_url( $this->page_url( [ 'section' => 'notifications', 'layout' => 1 ] ) ),
					esc_html__( 'Edit Email Layout', 'polite-reminder' ),
					Templates::layout_is_edited()
						? ' <span class="pr-notify-edited">' . esc_html__( 'customised', 'polite-reminder' ) . '</span>'
						: ''
				);
			}
		);

		echo '</tbody></table>';
	}

	private function test_panel(): void {
		echo '<table class="form-table pr-compact pr-stacked" role="presentation"><tbody>';

		$this->row(
			'test_notification',
			__( 'Notification', 'polite-reminder' ),
			static function (): void {
				echo '<select name="test_notification" id="test_notification">';

				printf( '<option value="">%s</option>', esc_html__( 'Select a notification', 'polite-reminder' ) );

				/*
				 * Grouped by who receives them, under the same headings as the
				 * list above. Two can share a name — one notice to each
				 * side — and a flat list showed it twice with nothing to
				 * say which was which.
				 */
				$audience = Notifications::audiences();

				foreach (
					[
						'client'   => __( 'To your client', 'polite-reminder' ),
						'business' => __( 'To you', 'polite-reminder' ),
					] as $side => $heading
				) {
					printf( '<optgroup label="%s">', esc_attr( $heading ) );

					foreach ( Notifications::events() as $event => $label ) {
						if ( $side !== ( $audience[ $event ] ?? 'client' ) ) {
							continue;
						}

						printf(
							'<option value="%1$s">%2$s</option>',
							esc_attr( $event ),
							esc_html( $label )
						);
					}

					echo '</optgroup>';
				}

				echo '</select>';
			}
		);

		/*
		 * Where it goes, filled in with the signed-in account's address and
		 * open to any other — a test is most useful sent to the inbox that
		 * will actually receive the real thing.
		 */
		$this->text_row(
			'test_send_to',
			__( 'Send to', 'polite-reminder' ),
			(string) wp_get_current_user()->user_email,
			[
				'type'  => 'email',
				'class' => 'regular-text',
			]
		);

		echo '</tbody></table>';

		printf(
			'<p class="pr-test-acts"><button type="submit" class="button" name="notify_action" value="test">%s</button></p>',
			esc_html__( 'Send Test', 'polite-reminder' )
		);
	}

	/**
	 * The layout: the HTML document every notification is delivered inside.
	 */
	/** The way out of an editor, above it rather than under its buttons. */
	private function back_to_notifications(): void {
		printf(
			'<p class="pr-back"><a href="%1$s"><span class="dashicons dashicons-arrow-left-alt2" aria-hidden="true"></span>%2$s</a></p>',
			esc_url( $this->page_url( [ 'section' => 'notifications' ] ) ),
			esc_html__( 'Back to Notifications', 'polite-reminder' )
		);
	}

	private function layout_editor(): void {
		$this->back_to_notifications();

		Ui::panel(
			__( 'Email Layout', 'polite-reminder' ),
			function (): void {
				printf( '<input type="hidden" name="notify_layout_editing" value="1">' );

				printf(
					'<p class="description">%s</p>',
					esc_html__( 'This layout wraps every HTML notification. [content] is replaced with the notification\'s message and must remain in the layout.', 'polite-reminder' )
				);

				printf(
					'<p><label class="screen-reader-text" for="notify_layout">%1$s</label>'
					. '<textarea id="notify_layout" name="notify_layout" rows="24" class="large-text code" spellcheck="false">%2$s</textarea></p>',
					esc_html__( 'Email layout', 'polite-reminder' ),
					esc_textarea( Templates::layout() )
				);

				echo '<div class="pr-notify-acts">';

				printf(
					'<button type="submit" class="button button-primary" name="notify_action" value="update">%s</button>',
					esc_html__( 'Save', 'polite-reminder' )
				);

				printf(
					'<button type="submit" class="button" name="notify_action" value="test">%s</button>',
					esc_html__( 'Send Test', 'polite-reminder' )
				);

				if ( Templates::layout_is_edited() ) {
					printf(
						'<button type="submit" class="button pr-notify-reset" name="notify_action" value="reset">%s</button>',
						esc_html__( 'Reset to Default', 'polite-reminder' )
					);
				}

				echo '</div>';
			},
			'pr-notify-layout'
		);

		Ui::panel(
			__( 'Layout Shortcodes', 'polite-reminder' ),
			static function (): void {
				$tokens = [
					'content'            => __( 'The notification\'s message. Required.', 'polite-reminder' ),
					'subject'            => __( 'The email\'s subject line.', 'polite-reminder' ),
					'preview_text'       => __( 'The line an inbox shows beside the subject.', 'polite-reminder' ),
					'logo'               => __( 'Your logo. Your business name where no logo is set.', 'polite-reminder' ),
					'business_name'      => __( 'Your business name.', 'polite-reminder' ),
					'footer'             => __( 'Your business name, email and telephone number.', 'polite-reminder' ),
					'accent_colour'      => __( 'Your accent colour, as a hex value.', 'polite-reminder' ),
					'accent_text_colour' => __( 'White or near-black, whichever reads on the accent.', 'polite-reminder' ),
				];

				echo '<ul class="pr-tokens">';

				foreach ( $tokens as $token => $what ) {
					printf(
						'<li><code>[%1$s]</code> <span class="description">%2$s</span></li>',
						esc_html( $token ),
						esc_html( $what )
					);
				}

				echo '</ul>';
			},
			'pr-notify-layout-tokens'
		);
	}

	/**
	 * One notification: its subject, its message for the active format, and
	 * its shortcodes.
	 *
	 * Only the active format's template is shown. The other is a template for
	 * messages that are not being sent, and an editor that shows both is an
	 * editor where half the fields do nothing — the exact confusion this
	 * screen replaced.
	 */
	private function notification_editor( string $event ): void {
		$labels = Notifications::events();
		$label  = $labels[ $event ] ?? $event;
		$plain  = Templates::FORMAT_PLAIN === Templates::format();

		$this->back_to_notifications();

		Ui::panel(
			$label,
			function () use ( $event, $plain ): void {
				$template = Templates::get( $event );
				$enabled  = ! empty( Store::notifications()[ $event ] );

				printf( '<input type="hidden" name="notification" value="%s">', esc_attr( $event ) );

				echo '<table class="form-table pr-compact pr-stacked" role="presentation"><tbody>';

				// Whether it is sent at all, first: everything below it only
				// matters when it is. It sat under the subject, third on the page.
				// Sent only by hand here: no switch to draw.
				if ( Notifications::sends_itself( $event ) ) {
					$this->row(
						'notify_enabled',
						__( 'Enabled', 'polite-reminder' ),
						static function () use ( $enabled, $event ): void {
							printf(
								'<label><input type="checkbox" name="notify_enabled" value="1"%s> %s</label>',
								$enabled ? ' checked' : '',
								esc_html__( 'Send automatically', 'polite-reminder' )
							);

							$when = Notifications::when( $event );

							if ( '' !== $when ) {
								printf( '<p class="description">%s</p>', esc_html( $when ) );
							}
						}
					);
				}

				/**
				 * Fires in a notification's editor, after its switch: where
				 * an add-on puts rows of its own.
				 *
				 * @param string   $event  The notification being edited.
				 * @param Settings $screen The settings screen, for its row helpers.
				 */
				do_action( 'polite_reminder_notification_editor_rows', $event, $this );

				$this->text_row(
					'notify_subject',
					__( 'Subject', 'polite-reminder' ),
					$template['subject'],
					[ 'class' => 'large-text' ]
				);

				/*
				 * Whether the document goes with it as a PDF (the owner,
				 * 2 Dec 2026): every notification, ticked until unticked.
				 * The hidden field says the box was offered, so a form
				 * without one — the test panel — leaves the choice alone
				 * rather than reading a missing tick as "off".
				 */
				$this->row(
					'notify_pdf',
					__( 'Attachment', 'polite-reminder' ),
					static function () use ( $event ): void {
						printf(
							'<input type="hidden" name="notify_pdf_offered" value="1"><label><input type="checkbox" name="notify_pdf" id="notify_pdf" value="1"%s> %s</label>',
							Store::notify_pdf( $event ) ? ' checked' : '',
							esc_html__( 'Attach the PDF', 'polite-reminder' )
						);
					}
				);

				echo '</tbody></table>';

				printf(
					'<p class="pr-notify-body-label"><label for="notify_body">%s</label></p>',
					$plain
						? esc_html__( 'Message (Plain Text)', 'polite-reminder' )
						: esc_html__( 'Message (HTML)', 'polite-reminder' )
				);

				$body = $plain ? $template['body_plain'] : $template['body_html'];

				if ( $plain ) {
					printf(
						'<textarea id="notify_body" name="notify_body" rows="14" class="large-text">%s</textarea>',
						esc_textarea( $body )
					);
				} else {
					/*
					 * The WordPress editor with its text toolbar — bold,
					 * links, lists — and no TinyMCE. A visual editor rewrites
					 * markup as it pleases, and a template full of shortcodes
					 * is exactly the markup it pleases to rewrite.
					 */
					wp_editor(
						$body,
						'notify_body',
						[
							'textarea_name' => 'notify_body',
							'textarea_rows' => 14,
							'media_buttons' => false,
							'tinymce'       => false,
							'quicktags'     => [ 'buttons' => 'strong,em,link,ul,ol,li,code,close' ],
						]
					);

					printf(
						'<p class="description">%s</p>',
						esc_html__( 'A link with class="button" is styled as a button. A table is styled as a details list, with the label in a th and the value in a td.', 'polite-reminder' )
					);
				}

				echo '<div class="pr-notify-acts">';

				printf(
					'<button type="submit" class="button button-primary" name="notify_action" value="update">%s</button>',
					esc_html__( 'Save', 'polite-reminder' )
				);

				// No test of a notification this site cannot send. The
				// wording is still editable, so Update stays.
				printf(
					'<button type="submit" class="button" name="notify_action" value="test">%s</button>',
					esc_html__( 'Send Test', 'polite-reminder' )
				);

				if ( Templates::is_edited( $event ) ) {
					printf(
						'<button type="submit" class="button pr-notify-reset" name="notify_action" value="reset">%s</button>',
						esc_html__( 'Reset to Default', 'polite-reminder' )
					);
				}

				echo '</div>';
			},
			'pr-notify-edit'
		);

		Ui::panel(
			sprintf(
				/* translators: %s: the name of a notification. */
				__( '%s Shortcodes', 'polite-reminder' ),
				$label
			),
			function (): void {
				$this->token_reference();
			},
			'pr-notify-tokens'
		);
	}

	/** Every shortcode, with what it resolves to. */
	private function token_reference(): void {
		printf(
			'<p class="description">%s</p>',
			esc_html__( 'Use these shortcodes to customise the message. Anything in brackets that is not listed here is left as typed.', 'polite-reminder' )
		);

		echo '<ul class="pr-tokens">';

		foreach ( Tokens::catalogue() as $token => $what ) {
			printf(
				'<li><code>[%1$s]</code> <span class="description">%2$s</span></li>',
				esc_html( $token ),
				esc_html( $what )
			);
		}

		echo '</ul>';
	}

	/**
	 * A way to reach support, then the environment a reply will ask about.
	 *
	 * This page held only the three version rows — the one page named
	 * Support was the one page with no route to any.
	 */
	private function support_page(): void {
		Ui::panel(
			__( 'Support', 'polite-reminder' ),
			static function (): void {
				Ui::detail(
					__( 'Email', 'polite-reminder' ),
					'<a href="mailto:hello@polite-reminder.com">hello@polite-reminder.com</a>',
					true
				);
				Ui::detail(
					__( 'Website', 'polite-reminder' ),
					'<a href="https://polite-reminder.com" target="_blank" rel="noopener">polite-reminder.com</a>',
					true
				);

				/*
				 * A ticket on the store, with this site and its versions in the
				 * link, so it arrives with the facts we would otherwise ask for.
				 */
				$ticket = add_query_arg(
					array_filter(
						[
							'site'   => home_url( '/' ),
							'plugin' => \PoliteReminder\VERSION,
							'pro'    => defined( 'PoliteReminder\\Pro\\VERSION' ) ? (string) constant( 'PoliteReminder\\Pro\\VERSION' ) : '',
							'wp'     => get_bloginfo( 'version' ),
							'php'    => PHP_VERSION,
						]
					),
					self::store_url( 'account/support/new' )
				);

				Ui::detail(
					__( 'Ticket', 'polite-reminder' ),
					sprintf(
						'<a href="%1$s" target="_blank" rel="noopener">%2$s</a>',
						esc_url( $ticket ),
						esc_html__( 'Open a support ticket', 'polite-reminder' )
					),
					true
				);
			},
			'pr-support'
		);

		/*
		 * Everything support asks for first, as text to paste into a ticket:
		 * readable in the box without a script, and one press to copy with
		 * one. SupportReport says what goes in, and what never does.
		 */
		Ui::panel(
			__( 'Support information', 'polite-reminder' ),
			static function (): void {
				/*
				 * Read as tables, copied as text: the tables are for looking
				 * at here, the text is what reads the same pasted into a
				 * ticket or an email. Without a script there is no button,
				 * and the tables select and copy by hand.
				 */
				printf(
					'<p class="pr-support-copy"><button type="button" class="button" data-pr-copy="pr-support-report" hidden>%1$s</button> <span class="pr-support-copied" aria-live="polite"></span></p>',
					esc_html__( 'Copy for support', 'polite-reminder' )
				);

				printf( '<textarea id="pr-support-report" class="pr-support-text" hidden readonly>%s</textarea>', esc_textarea( \PoliteReminder\Support\SupportReport::text() ) );

				echo '<div class="pr-support-grid">';

				foreach ( \PoliteReminder\Support\SupportReport::sections() as $heading => $rows ) {
					$rows = array_filter( (array) $rows, static fn( $value ): bool => '' !== (string) $value );

					if ( [] === $rows ) {
						continue;
					}

					printf( '<section class="pr-support-section"><h3>%s</h3><table class="pr-support-table"><tbody>', esc_html( (string) $heading ) );

					foreach ( $rows as $label => $value ) {
						printf( '<tr><th scope="row">%1$s</th><td>%2$s</td></tr>', esc_html( (string) $label ), esc_html( (string) $value ) );
					}

					echo '</tbody></table></section>';
				}

				echo '</div>';
			},
			'pr-environment'
		);
	}

	/**
	 * Save, reset or test the notification being edited.
	 *
	 * The wording is stored through Templates rather than with the other
	 * fields above, because it is keyed by event and the settings form has one
	 * flat list of names. Saving the subject as `notify_subject` would put one
	 * notification's words where all five of them look.
	 */
	private function run_notification_action( string $wanted ): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- the caller checks the nonce.
		$event = isset( $_POST['notification'] ) ? sanitize_key( wp_unslash( $_POST['notification'] ) ) : '';

		// The Test Notifications panel names its target in a dropdown instead.
		if ( '' === $event ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- checked by the caller.
			$event = isset( $_POST['test_notification'] ) ? sanitize_key( wp_unslash( $_POST['test_notification'] ) ) : '';
		}

		$event = Notifications::is_valid( $event ) ? $event : '';

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- checked by the caller.
		if ( isset( $_POST['notify_layout_editing'] ) ) {
			if ( 'reset' === $wanted ) {
				Templates::reset_layout();

				return 'layout_reset';
			}

			// A whole email document, cleaned as it is read through the layout allowlist.
			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified in handle_save().
			$layout = isset( $_POST['notify_layout'] ) && is_scalar( $_POST['notify_layout'] ) ? wp_kses( wp_unslash( (string) $_POST['notify_layout'] ), Templates::layout_allowed() ) : '';

			if ( ! Templates::save_layout( $layout ) ) {
				return 'layout_needs_content';
			}

			if ( 'test' === $wanted ) {
				return $this->tested( $this->send_test_email( 'invoice_sent' ) );
			}

			return 'layout_updated';
		}

		if ( 'reset' === $wanted && '' !== $event ) {
			Templates::reset( $event );

			return 'notification_reset';
		}

		// The editor posts a subject; the test panel does not.
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- checked by the caller.
		$editing = '' !== $event && isset( $_POST['notify_subject'] ) && in_array( $wanted, [ 'update', 'test' ], true );

		if ( $editing ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- checked by the caller.
			$subject = sanitize_text_field( wp_unslash( $_POST['notify_subject'] ) );

			/*
			 * The body is saved into whichever format the editor was showing.
			 * In HTML it keeps its markup, cleaned to the allowlist; in plain
			 * text there is no markup to keep.
			 */
			$plain = Templates::FORMAT_PLAIN === Templates::format();

			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified in handle_save().
			$body = isset( $_POST['notify_body'] ) && is_scalar( $_POST['notify_body'] ) ? ( $plain ? sanitize_textarea_field( wp_unslash( $_POST['notify_body'] ) ) : wp_kses( wp_unslash( (string) $_POST['notify_body'] ), Templates::allowed_html() ) ) : '';

			Templates::save( $event, $subject, $body, Templates::format() );

			// A notification sent only by hand cannot be enabled, whatever was posted —
			// the editor renders no box, so a value here is a forged form.
			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- checked by the caller.
			$enabled = isset( $_POST['notify_enabled'] );

			// Sent only by hand here: the switch is not drawn, and what was stored stays.
			if ( Notifications::sends_itself( $event ) ) {
				$on           = Store::notifications();
				$on[ $event ] = $enabled;

				Store::set( 'notify', $on );
			}

			// The PDF, from a form that offered the box: unticked there is off, absent is untouched.
			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- checked by the caller.
			if ( isset( $_POST['notify_pdf_offered'] ) ) {
				$pdf           = Store::get( 'notify_pdf', [] );
				$pdf           = is_array( $pdf ) ? $pdf : [];
				// phpcs:ignore WordPress.Security.NonceVerification.Missing -- checked by the caller.
				$pdf[ $event ] = isset( $_POST['notify_pdf'] );

				Store::set( 'notify_pdf', $pdf );
			}

			/**
			 * Fires when a notification's editor is saved: where an add-on
			 * saves the rows it added.
			 *
			 * @param string $event The notification saved.
			 */
			do_action( 'polite_reminder_notification_saved', $event );
		}

		if ( 'test' !== $wanted ) {
			return 'notification_updated';
		}

		// The Test Notifications panel names an address; the editors do not,
		// and send to the signed-in account as they always have.
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- checked by the caller.
		$to = isset( $_POST['test_send_to'] ) && is_scalar( $_POST['test_send_to'] ) ? sanitize_email( wp_unslash( (string) $_POST['test_send_to'] ) ) : '';

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- checked by the caller.
		if ( isset( $_POST['test_send_to'] ) && ! is_email( $to ) ) {
			return 'test_bad_address';
		}

		return $this->tested( $this->send_test_email( $event, $to ) );
	}

	/**
	 * One message to whoever pressed the button.
	 *
	 * Addressed to the logged-in user rather than a field they type, because
	 * the question being asked is "can this site send mail at all", and an
	 * address somebody keys in wrong turns a working system into a support
	 * ticket about a broken one.
	 */
	/**
	 * The notice a test earns, remembering the first one that went through.
	 *
	 * Getting started ticks its email step on a delivered test and on
	 * nothing less, because "is email working on this host" is the question
	 * that step exists to answer, and only a send that succeeded answers it.
	 */
	private function tested( bool $sent ): string {
		if ( $sent ) {
			update_option( self::TESTED_OPTION, time(), true );
		}

		return $sent ? 'test_sent' : 'test_failed';
	}

	private function send_test_email( string $event = '', string $address = '' ): bool {
		// No test of a notification this site does not have: an add-on's, the
		// add-on switched off. This is the refusal that does not depend on
		// the button.
		if ( '' !== $event && ! Notifications::is_valid( $event ) ) {
			return false;
		}

		$user    = wp_get_current_user();
		$address = '' !== $address ? $address : (string) $user->user_email;
		$to      = [ $address ];

		/*
		 * Kept for the notice after the redirect, which names the address.
		 * A transient rather than the query string: an email address has no
		 * business in a URL, where it lands in logs and browser history.
		 */
		set_transient( 'polite_reminder_test_to_' . get_current_user_id(), $address, MINUTE_IN_SECONDS * 5 );

		/*
		 * A test of a real notification sends that notification, against a
		 * real document, so what arrives is what a client would get — tokens
		 * resolved, format applied, wording as saved a moment ago. A test that
		 * sends something else only proves the mail server works.
		 */
		if ( '' !== $event ) {
			$documents = new DocumentRepository();
			$wanted    = str_starts_with( $event, 'estimate' ) ? DocumentType::ESTIMATE : DocumentType::INVOICE;

			$found = $documents->query(
				[
					'type'     => $wanted,
					'status'   => DocumentStatus::PENDING,
					'per_page' => 1,
				]
			);

			$document = $found['items'][0] ?? null;

			if ( $document instanceof Document ) {
				$letter = Notifier::compose(
					$event,
					$document,
					$to,
					__( 'This is a test. The note from the Send panel would appear here.', 'polite-reminder' ),
					$user->display_name
				);

				if ( null !== $letter ) {
					// A test, whatever it is a test of: the record of what was sent should not show the client a notification they never got.
					return Postman::send( $letter->with( [ 'kind' => 'test' ] ) );
				}
			}
		}

		// Nothing issued to write about, or no event chosen: prove the plumbing.
		return Postman::send(
			new Letter(
				to:         $to,
				subject:    sprintf(
					/* translators: %s: the business name. */
					__( 'Test message from %s', 'polite-reminder' ),
					Store::business_name()
				),
				kind:       'test',
				heading:    __( 'This is a test', 'polite-reminder' ),
				paragraphs: [
					__( 'This test message was sent from the Polite Reminder settings screen on your site.', 'polite-reminder' ),
					__( 'If it has arrived in an inbox rather than a spam folder, estimates, invoices and reminders will be delivered the same way.', 'polite-reminder' ),
				],
				facts:      [
					__( 'Sent from', 'polite-reminder' )     => Postman::from_address(),
					__( 'Replies go to', 'polite-reminder' ) => Store::business_email(),
				],
				footnote:   __( 'No other recipient received this message.', 'polite-reminder' ),
			)
		);
	}

	/**
	 * @param array<string, string> $errors
	 */
	private function notices( array $errors ): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- reading a message flag, not acting on it.
		$message = isset( $_GET['message'] ) ? sanitize_key( wp_unslash( $_GET['message'] ) ) : '';

		if ( 'saved' === $message && [] === $errors ) {
			printf(
				'<div class="notice notice-success is-dismissible"><p>%s</p></div>',
				esc_html__( 'Settings saved.', 'polite-reminder' )
			);
		}

		if ( 'layout_updated' === $message ) {
			printf(
				'<div class="notice notice-success is-dismissible"><p>%s</p></div>',
				esc_html__( 'Layout updated.', 'polite-reminder' )
			);
		}

		if ( 'layout_reset' === $message ) {
			printf(
				'<div class="notice notice-success is-dismissible"><p>%s</p></div>',
				esc_html__( 'Layout reset to its default.', 'polite-reminder' )
			);
		}

		if ( 'layout_needs_content' === $message ) {
			printf(
				'<div class="notice notice-warning is-dismissible"><p>%s</p></div>',
				esc_html__( 'The layout was not saved. It must contain [content], which is replaced with each notification\'s message.', 'polite-reminder' )
			);
		}

		if ( 'notification_updated' === $message ) {
			printf(
				'<div class="notice notice-success is-dismissible"><p>%s</p></div>',
				esc_html__( 'Notification updated.', 'polite-reminder' )
			);
		}

		if ( 'notification_reset' === $message ) {
			printf(
				'<div class="notice notice-success is-dismissible"><p>%s</p></div>',
				esc_html__( 'Notification reset to its default.', 'polite-reminder' )
			);
		}

		if ( 'test_sent' === $message ) {
			$key  = 'polite_reminder_test_to_' . get_current_user_id();
			$sent = (string) get_transient( $key );

			delete_transient( $key );

			printf(
				'<div class="notice notice-success is-dismissible"><p>%s</p></div>',
				esc_html(
					sprintf(
						/* translators: %s: an email address. */
						__( 'Test message sent to %s. If it does not arrive within a few minutes, check the spam folder.', 'polite-reminder' ),
						'' !== $sent ? $sent : wp_get_current_user()->user_email
					)
				)
			);
		}

		if ( 'test_bad_address' === $message ) {
			printf(
				'<div class="notice notice-error is-dismissible"><p>%s</p></div>',
				esc_html__( 'That does not look like an email address.', 'polite-reminder' )
			);
		}

		/*
		 * A warning rather than an error, and worded for what actually
		 * happened: WordPress refused to hand the message over. That is
		 * usually a host with no mail transport configured, which is a thing
		 * to go and fix rather than a fault in this plugin.
		 */
		if ( 'test_failed' === $message ) {
			printf(
				'<div class="notice notice-warning is-dismissible"><p>%s</p></div>',
				esc_html__(
					'WordPress could not send the test message. Most hosts require an SMTP plugin before outgoing mail will be delivered. No other notification will be sent until that is configured.',
					'polite-reminder'
				)
			);
		}

		/**
		 * Fires where the settings screen prints its notices, for an add-on
		 * page's own messages.
		 *
		 * @param string $message The message key the save redirected with.
		 */
		do_action( 'polite_reminder_settings_notice', $message );

		if ( [] !== $errors ) {
			printf(
				'<div class="notice notice-error"><p>%s</p></div>',
				esc_html__( 'Not saved. Correct the fields marked below.', 'polite-reminder' )
			);
		}
	}

	/**
	 * @param callable(string, string): string $value
	 * @param array<string, string>            $errors
	 */
	private function business_fields( callable $value, array $errors ): void {
		/*
		 * Two columns: who and where on the left, how to reach you on the
		 * right. Eleven short fields stacked in one column left most of a wide
		 * panel empty. Below the width the pair needs, they fold back into one.
		 */
		echo '<div class="pr-columns">';
		echo '<table class="form-table pr-compact pr-stacked" role="presentation"><tbody>';

		$this->text_row(
			'business_name',
			__( 'Business name', 'polite-reminder' ),
			$value( 'business_name', (string) Store::get( 'business_name', '' ) ),
			[
				'placeholder' => get_bloginfo( 'name' ),
			]
		);

		/*
		 * The same fields a client's address has, and formatted by the same
		 * thing. It was a textarea, on the grounds that the sender's address
		 * appears in one place and every country lays one out differently —
		 * which made the sender's the only address on a document the plugin
		 * did not arrange, so it agreed with the client's above it only by
		 * whatever the person typing happened to do.
		 */
		/*
		 * A row each. City, state and ZIP shared one for a while, the way a
		 * checkout lays them out — squeezed into the 26em column the rest of
		 * the form keeps to, three fields and two labels made a tight little
		 * block that read as clutter rather than economy.
		 */
		/*
		 * The state and the ZIP code are named for the country chosen below
		 * them — and renamed as it is changed, by settings.js, from the words
		 * the select carries.
		 */
		$country = $value( 'business_country', (string) Store::get( 'business_country', '' ) );

		foreach (
			[
				'business_line1'    => __( 'Address line 1', 'polite-reminder' ),
				'business_line2'    => __( 'Address line 2', 'polite-reminder' ),
				'business_city'     => __( 'City', 'polite-reminder' ),
				'business_region'   => PostalAddress::region_label( $country ),
				'business_postcode' => PostalAddress::postcode_label( $country ),
			] as $field => $label
		) {
			$this->text_row( $field, $label, $value( $field, (string) Store::get( $field, '' ) ) );
		}

		$this->row(
			'business_country',
			__( 'Country', 'polite-reminder' ),
			function () use ( $value ): void {
				$chosen = $value( 'business_country', (string) Store::get( 'business_country', '' ) );

				printf(
					'<select name="business_country" id="business_country" data-pr-address-labels="%1$s"><option value="">%2$s</option>',
					esc_attr( (string) wp_json_encode( PostalAddress::labels() ) ),
					esc_html__( 'Not set', 'polite-reminder' )
				);

				foreach ( Countries::all() as $code => $name ) {
					printf(
						'<option value="%1$s"%2$s>%3$s</option>',
						esc_attr( $code ),
						$code === $chosen ? ' selected' : '',
						esc_html( $name )
					);
				}

				echo '</select>';
			}
		);

		echo '</tbody></table>';
		echo '<table class="form-table pr-compact pr-stacked" role="presentation"><tbody>';

		$this->text_row(
			'business_email',
			__( 'Email', 'polite-reminder' ),
			$value( 'business_email', (string) Store::get( 'business_email', '' ) ),
			[
				'type'        => 'email',
				'placeholder' => (string) get_option( 'admin_email', '' ),
				'error'       => $errors['business_email'] ?? '',
			]
		);

		$this->text_row(
			'business_phone',
			__( 'Phone', 'polite-reminder' ),
			$value( 'business_phone', Store::business_phone() )
		);

		$this->text_row(
			'business_website',
			__( 'Website', 'polite-reminder' ),
			$value( 'business_website', (string) Store::get( 'business_website', '' ) ),
			[
				'type'        => 'url',
				'placeholder' => home_url( '/' ),
			]
		);

		$this->text_row(
			'business_registration',
			__( 'Small print', 'polite-reminder' ),
			$value( 'business_registration', Store::business_registration() ),
			[
				'placeholder' => __( 'Company No. 01234567 · Tax No. 123456789', 'polite-reminder' ),
				'help'        => __( 'Printed in the footer of every document.', 'polite-reminder' ),
			]
		);

		echo '</tbody></table>';
		echo '</div>';
	}

	private function bank_details_fields( callable $value ): void {
		echo '<p class="description pr-panel-note">';
		echo esc_html__( 'Printed at the foot of every document. Bank details, card terms and similar.', 'polite-reminder' );
		echo '</p>';

		echo '<table class="form-table pr-compact pr-stacked" role="presentation"><tbody>';
		$this->row(
			'payment_details_on',
			__( 'Show it on', 'polite-reminder' ),
			static function () use ( $value ): void {
				$where = $value( 'payment_details_on', Store::payment_details_on() );

				echo '<select name="payment_details_on" id="payment_details_on">';

				foreach (
					[
						'invoice' => __( 'Invoices only', 'polite-reminder' ),
						'both'    => __( 'Invoices and estimates', 'polite-reminder' ),
					] as $key => $label
				) {
					printf(
						'<option value="%1$s"%2$s>%3$s</option>',
						esc_attr( $key ),
						selected( $where, $key, false ),
						esc_html( $label )
					);
				}

				echo '</select>';
			}
		);

		/*
		 * A row of the table like every other field, with its own label. It
		 * sat after the table with nothing but the line of help above it to
		 * hold it off the select, and when the line went the editor was left
		 * pressed against it.
		 */
		$this->row(
			'payment_details',
			__( 'Payment details', 'polite-reminder' ),
			function () use ( $value ): void {
				$this->rich_field(
					'payment_details',
					$value( 'payment_details', Store::payment_details() ),
					__( 'Payment details', 'polite-reminder' )
				);
			}
		);

		echo '</tbody></table>';
	}

	/**
	 * How money and tax read on a document.
	 *
	 * Currency is not one setting but several, and they are not all the
	 * same question: the code is what the bank calls it, the symbol is
	 * what the reader sees, and the separators are a convention that
	 * differs between two countries using the same currency.
	 */
	/**
	 * Which of the three layouts every document is drawn in.
	 *
	 * @param callable(string, string): string $value
	 */
	private function templates_page( callable $value ): void {
		Ui::panel(
			__( 'Templates', 'polite-reminder' ),
			static function () use ( $value ): void {
				$chosen = $value( 'document_template', Store::document_template() );

				echo '<fieldset class="pr-templates">';

				foreach ( Template::all() as $template ) {
					printf(
						'<label class="pr-template pr-template-%1$s"><input type="radio" name="document_template" value="%1$s"%2$s>'
						. '<span class="pr-template-look" aria-hidden="true"></span><span class="pr-template-name">%3$s</span></label>',
						esc_attr( $template ),
						$template === $chosen ? ' checked' : '',
						esc_html( Template::label( $template ) )
					);
				}

				echo '</fieldset>';
			}
		);
	}

	/**
	 * Where a plan is bought and where one is managed.
	 *
	 * Filtered rather than hard-coded so a reseller, or a move to a different
	 * store, is a line in a theme and not a fork. Both are the site's own
	 * pages: what a plan costs and what a subscription is doing belong
	 * where they can be corrected on the day they change, which is not inside
	 * a plugin somebody installed a year ago.
	 */
	public static function store_url( string $page ): string {
		return (string) apply_filters(
			'polite_reminder_store_url',
			'https://polite-reminder.com/' . $page,
			$page
		);
	}

	/**
	 * What each plan includes, and where to get one. With Polite Reminder Pro
	 * installed, its key panel comes first, through
	 * polite_reminder_licensing_page.
	 */
	private function licensing_page( callable $value ): void {
		/**
		 * Fires at the head of the Licensing page.
		 *
		 * @param callable $value  Reads a setting as the form should show it.
		 * @param Settings $screen The settings screen, for its row helpers.
		 */
		if ( has_action( 'polite_reminder_licensing_page' ) ) {
			do_action( 'polite_reminder_licensing_page', $value, $this );
		} else {
			Ui::panel(
				__( 'Your key', 'polite-reminder' ),
				static function (): void {
					printf(
						'<p>%1$s <a href="%2$s" target="_blank" rel="noopener">%3$s</a></p>',
						esc_html__( 'Install Polite Reminder Pro to enter your licence key.', 'polite-reminder' ),
						esc_url( self::store_url( 'account/downloads' ) ),
						esc_html__( 'Download Polite Reminder Pro from your account.', 'polite-reminder' )
					);
				},
				'pr-licensing'
			);
		}

		Ui::panel(
			__( 'What each plan includes', 'polite-reminder' ),
			static function (): void {
				self::plans_table();
			},
			'pr-plans'
		);
	}

	/**
	 * The three plans, side by side.
	 *
	 * The rows are what the plugin can do rather than a list of adjectives, so
	 * the table can be read as a straight answer to "what would I get". What
	 * lands in which plan is a commercial decision and lives in one array
	 * here — the markup below does not care how many plans there are or
	 * what they are called.
	 *
	 * No prices. A price printed inside a plugin is a price that goes stale on
	 * the day it changes, on every site that has not updated, and it is one
	 * fact anybody is already looking at the website for.
	 */
	private static function plans_table(): void {
		$free     = __( 'Free', 'polite-reminder' );
		$standard = __( 'Standard', 'polite-reminder' );
		// Business, under the store's slug 'pro': Pro is the plugin every plan includes.
		$pro      = __( 'Business', 'polite-reminder' );
		$agency   = __( 'Agency', 'polite-reminder' );

		/*
		 * The plans the separate add-on is sold in, as the store lists them.
		 */
		$plans = [
			$free     => __( 'All the essentials to get started.', 'polite-reminder' ),
			$standard => __( 'Extended functionality for freelancers.', 'polite-reminder' ),
			$pro      => __( 'For businesses: every feature, with priority support.', 'polite-reminder' ),
			$agency   => __( 'For agencies and developers: every feature, for your clients\' sites.', 'polite-reminder' ),
		];

		// Feature => the plans that include it. Only what is actually built.
		$features = [
			__( 'Estimates and invoices', 'polite-reminder' )              => [ $free, $standard, $pro, $agency ],
			__( 'Client records and contacts', 'polite-reminder' )         => [ $free, $standard, $pro, $agency ],
			__( 'A PDF of every document', 'polite-reminder' )             => [ $free, $standard, $pro, $agency ],
			__( 'A shareable link for every document', 'polite-reminder' ) => [ $free, $standard, $pro, $agency ],
			__( 'Email notifications', 'polite-reminder' )                 => [ $free, $standard, $pro, $agency ],
			__( 'Payments recorded manually', 'polite-reminder' )          => [ $free, $standard, $pro, $agency ],
			__( 'Payment reminders sent by hand', 'polite-reminder' )     => [ $free, $standard, $pro, $agency ],
			__( 'Attachments on documents', 'polite-reminder' )            => [ $free, $standard, $pro, $agency ],
			__( 'Password-protected documents', 'polite-reminder' )        => [ $free, $standard, $pro, $agency ],
			__( 'Your logo and business details throughout', 'polite-reminder' ) => [ $free, $standard, $pro, $agency ],
			__( 'Your own colours and fonts', 'polite-reminder' )          => [ $free, $standard, $pro, $agency ],
			__( 'Import from other invoicing software', 'polite-reminder' ) => [ $free, $standard, $pro, $agency ],
			__( 'Automatic payment reminders', 'polite-reminder' )         => [ $standard, $pro, $agency ],
			__( 'Card payments through Stripe', 'polite-reminder' )        => [ $standard, $pro, $agency ],
			__( 'PayPal payments', 'polite-reminder' )                     => [ $standard, $pro, $agency ],
			__( 'Payment receipts', 'polite-reminder' )                    => [ $standard, $pro, $agency ],
			__( 'Comments on lines', 'polite-reminder' )                   => [ $standard, $pro, $agency ],
			__( 'Document templates', 'polite-reminder' )                  => [ $standard, $pro, $agency ],
			__( 'Pre-defined line items', 'polite-reminder' )              => [ $standard, $pro, $agency ],
			__( 'Optional items on estimates', 'polite-reminder' )         => [ $standard, $pro, $agency ],
			__( 'Deposits and pro-forma invoices', 'polite-reminder' )     => [ $pro, $agency ],
			__( 'Recurring invoices', 'polite-reminder' )                  => [ $pro, $agency ],
			__( 'Credit notes', 'polite-reminder' )                        => [ $pro, $agency ],
			__( 'Projects', 'polite-reminder' )                            => [ $pro, $agency ],
			__( 'Time and expenses', 'polite-reminder' )                   => [ $pro, $agency ],
			__( 'Client area', 'polite-reminder' )                         => [ $pro, $agency ],
			__( 'WooCommerce checkout', 'polite-reminder' )                => [ $pro, $agency ],
			__( 'Signature on acceptance', 'polite-reminder' )             => [ $pro, $agency ],
			__( 'Client statements', 'polite-reminder' )                   => [ $pro, $agency ],
			__( 'Reports', 'polite-reminder' )                             => [ $pro, $agency ],
			__( 'Exports for Xero, QuickBooks Online and FreeAgent', 'polite-reminder' ) => [ $pro, $agency ],
			__( 'Priority support', 'polite-reminder' )                    => [ $pro, $agency ],
		];

		/*
		 * Which plan this install is actually on.
		 *
		 * This used to mark the free column and only the free column, because
		 * a key on its own cannot say what it bought and guessing would put
		 * the badge against the wrong one. The store answers that question now,
		 * so the column somebody is on is the column that says so.
		 */
		$names   = [
			'free'     => $free,
			'standard' => $standard,
			'pro'      => $pro,
			'agency'   => $agency,
		];
		$current = $names[ (string) apply_filters( 'polite_reminder_current_plan', 'free' ) ] ?? $free;

		/*
		 * And one plan is put forward, which is the point of showing three.
		 *
		 * It was the free column that stood out — tinted, because it is the one
		 * you are on — so the page led with the thing nobody is deciding
		 * between. Being on a plan is worth saying quietly; being worth
		 * buying is what the emphasis is for. So the tint moves to the
		 * recommendation and the free column says its piece in words.
		 *
		 * Business, as the store recommends — the plugin and the website should
		 * put the same plan forward — and only while it would be a step up:
		 * a Business or Agency site is not told to get what it has.
		 */
		$rank = array_flip( array_keys( $plans ) );
		$pick = $rank[ $current ] < $rank[ $pro ] ? $pro : '';

		echo '<div class="pr-plans-scroll"><table class="pr-plans">';

		echo '<thead><tr><td></td>';

		/*
		 * Name, sentence, and one line answering "what about this one, then".
		 *
		 * That last line is a button on a plan you could buy and the words
		 * "Your plan" on the one you are on. It was a badge over the name
		 * for a while, which was wrong twice: above the name it read as a
		 * label for the column rather than a status on the plan, and it
		 * left the free column with a hole where the other two had a button —
		 * a tinted column with a gap in it looks like something that failed to
		 * load, which is a poor thing to draw the eye to.
		 */
		/*
		 * A button only on the plans above this one. A Business site was offered
		 * "Get Standard", which is a downgrade presented as a purchase.
		 */
		foreach ( $plans as $name => $blurb ) {
			$is_current = $name === $current;
			$buyable    = $free !== $name && $rank[ $name ] > $rank[ $current ];

			if ( $is_current ) {
				$act = '<span class="pr-plan-yours">' . esc_html__( 'Your plan', 'polite-reminder' ) . '</span>';
			} elseif ( $buyable ) {
				$act = sprintf(
					/*
					 * The recommendation gets the filled button and the other
					 * gets the outline. Two primary buttons side by side are
					 * two things shouting the same volume, which is a way of
					 * recommending neither.
					 */
					'<a class="button ' . ( $name === $pick ? 'button-primary' : '' )
					. '" href="%1$s" target="_blank" rel="noopener">%2$s'
					. '<span class="screen-reader-text"> %3$s</span></a>',
					esc_url( self::store_url( 'pricing' ) ),
					sprintf(
						/* translators: %s: the name of a plan, such as Standard. */
						esc_html__( 'Get %s', 'polite-reminder' ),
						esc_html( $name )
					),
					esc_html__( '(opens in a new tab)', 'polite-reminder' )
				);
			} else {
				$act = '';
			}

			printf(
				'<th scope="col" class="%1$s">'
				. '<span class="pr-plan-chip%2$s">%3$s</span>'
				. '<span class="pr-plan-name">%4$s</span>'
				. '<span class="pr-plan-what">%5$s</span>'
				. '<span class="pr-plan-act">%6$s</span>'
				. '</th>',
				esc_attr( self::plan_classes( $name, $current, $pick ) ),
				$name === $pick ? '' : ' pr-is-blank',
				esc_html__( 'Recommended', 'polite-reminder' ),
				esc_html( $name ),
				esc_html( $blurb ),
				wp_kses( $act, Html::allowed() )
			);
		}

		echo '</tr></thead><tbody>';

		foreach ( $features as $feature => $included ) {
			printf( '<tr><th scope="row">%s</th>', esc_html( $feature ) );

			foreach ( array_keys( $plans ) as $name ) {
				$has = in_array( $name, $included, true );

				printf(
					'<td class="%1$s">%2$s<span class="screen-reader-text">%3$s</span></td>',
					esc_attr( self::plan_classes( $name, $current, $pick ) ),
					$has
						? '<span class="pr-tick dashicons dashicons-yes" aria-hidden="true"></span>'
						: '<span class="pr-cross" aria-hidden="true">&ndash;</span>',
					$has
						? esc_html__( 'Included', 'polite-reminder' )
						: esc_html__( 'Not included', 'polite-reminder' )
				);
			}

			echo '</tr>';
		}

		// The one number the paid plans differ by, as the store's own table says it.
		$sites = [
			$free     => __( 'Any', 'polite-reminder' ),
			$standard => '1',
			$pro      => '1',
			$agency   => '5',
		];

		printf( '<tr class="pr-plan-sites"><th scope="row">%s</th>', esc_html__( 'Sites per licence', 'polite-reminder' ) );

		foreach ( array_keys( $plans ) as $name ) {
			printf(
				'<td class="%1$s">%2$s</td>',
				esc_attr( self::plan_classes( $name, $current, $pick ) ),
				esc_html( $sites[ $name ] ?? '' )
			);
		}

		echo '</tr>';

		echo '</tbody></table></div>';

		/*
		 * And a way out to the full list. Twelve rows is what fits on a settings
		 * screen without becoming a brochure, not what there is to say — and a
		 * table that ends without admitting that is a table somebody takes for
		 * the whole answer.
		 */
		printf(
			'<p class="pr-plan-more"><a href="%1$s" target="_blank" rel="noopener">%2$s'
			. '<span class="screen-reader-text"> %3$s</span></a>'
			. '<span class="description">%4$s</span></p>',
			esc_url( self::store_url( 'pricing' ) ),
			esc_html__( 'Compare the plans in full', 'polite-reminder' ),
			esc_html__( '(opens in a new tab)', 'polite-reminder' ),
			esc_html__( 'Prices are shown on the Polite Reminder website.', 'polite-reminder' )
		);
	}

	/**
	 * What a column is: the one you are on, the one being put forward, neither.
	 *
	 * Never both, still, but for a better reason than before: a recommendation
	 * is only made to somebody on the free plan, so the two tints are always
	 * different columns. The one you are on is green, like the Active pill
	 * above it; the one being suggested is blue. Colour is never the only
	 * signal — the current column also says "Your plan" in words.
	 */
	private static function plan_classes( string $name, string $current, string $pick ): string {
		$classes = [];

		if ( $name === $current ) {
			$classes[] = 'pr-plan-current';
		}

		if ( $name === $pick ) {
			$classes[] = 'pr-plan-pick';
		}

		return implode( ' ', $classes );
	}

	private function localisation_page( callable $value, array $errors ): void {
		Ui::panel(
			__( 'Currency', 'polite-reminder' ),
			function () use ( $value, $errors ): void {
				echo '<table class="form-table pr-compact pr-stacked" role="presentation"><tbody>';

				$this->text_row(
					'currency',
					__( 'Code', 'polite-reminder' ),
					$value( 'currency', Store::currency() ),
					[
						'class' => 'small-text',
						'error' => $errors['currency'] ?? '',
						'help'  => __( 'Three letters.', 'polite-reminder' ),
					]
				);

				$this->row(
					'currency_symbol',
					__( 'Symbol', 'polite-reminder' ),
					static function () use ( $value ): void {
						printf(
							'<span class="pr-tax-pair">'
							. '<input type="text" name="currency_symbol" id="currency_symbol" value="%1$s" class="small-text" placeholder="%2$s" spellcheck="false" autocomplete="off">'
							. '<select name="currency_position" id="currency_position">'
							. '<option value="before"%3$s>%4$s</option>'
							. '<option value="after"%5$s>%6$s</option>'
							. '</select></span>',
							esc_attr( $value( 'currency_symbol', Store::currency_symbol() ) ),
							esc_attr( Money::symbol( Store::currency() ) ),
							Store::symbol_after() ? '' : ' selected',
							esc_html__( 'before the amount', 'polite-reminder' ),
							Store::symbol_after() ? ' selected' : '',
							esc_html__( 'after the amount', 'polite-reminder' )
						);
					},
					sprintf(
						/* translators: %s: the symbol the currency code carries, such as "£". */
						__( 'Left empty, the currency code brings its own: %s.', 'polite-reminder' ),
						Money::symbol( Store::currency() )
					)
				);

				$this->row(
					'decimal_separator',
					__( 'Separators', 'polite-reminder' ),
					static function () use ( $value ): void {
						printf(
							'<span class="pr-tax-pair">'
							. '<label for="decimal_separator">%1$s</label>'
							. '<input type="text" name="decimal_separator" id="decimal_separator" value="%2$s" class="small-text" maxlength="2" spellcheck="false" autocomplete="off">'
							. '<label for="thousand_separator">%3$s</label>'
							. '<input type="text" name="thousand_separator" id="thousand_separator" value="%4$s" class="small-text" maxlength="2" spellcheck="false" autocomplete="off">'
							. '<label for="currency_decimals">%5$s</label>'
							. '<input type="number" name="currency_decimals" id="currency_decimals" value="%6$s" class="small-text" min="0" max="4" placeholder="%7$d">'
							. '</span>',
							esc_html__( 'decimal', 'polite-reminder' ),
							esc_attr( $value( 'decimal_separator', Store::decimal_separator() ) ),
							esc_html__( 'thousands', 'polite-reminder' ),
							esc_attr( $value( 'thousand_separator', Store::thousand_separator() ) ),
							esc_html__( 'places', 'polite-reminder' ),
							esc_attr( $value( 'currency_decimals', (string) ( Store::currency_decimals() ?? '' ) ) ),
							(int) Money::exponent( Store::currency() )
						);

						/*
						 * The sample redraws as the fields change, so the
						 * sentence says what the amount will read as rather
						 * than what it read as when the page loaded. The data
						 * attributes are the answers each empty field falls
						 * back to — the same fallbacks Money::formatting()
						 * applies on the server.
						 */
						$locale = $GLOBALS['wp_locale']->number_format ?? [];

						$sample = sprintf(
							'<span class="pr-money-sample" data-symbol="%1$s" data-exponent="%2$d"'
							. ' data-decimal="%3$s" data-thousands="%4$s">%5$s</span>',
							esc_attr( Money::symbol( Store::currency() ) ),
							Money::exponent( Store::currency() ),
							esc_attr( (string) ( $locale['decimal_point'] ?? '.' ) ),
							esc_attr( (string) ( $locale['thousands_sep'] ?? ',' ) ),
							esc_html( ( new Money( 123456789, Store::currency() ) )->format() )
						);

						printf(
							'<p class="description">%s</p>',
							wp_kses(
								str_replace(
									'{sample}',
									$sample,
									esc_html(
										sprintf(
											/* translators: %s: an amount formatted as the settings currently give it. */
											__( 'Left empty, this site\'s language decides. An amount currently reads as %s.', 'polite-reminder' ),
											'{sample}'
										)
									)
								),
								Html::allowed()
							)
						);
					},
					'',
					$errors['decimal_separator'] ?? ''
				);

				echo '</tbody></table>';
			}
		);

		Ui::panel(
			__( 'Tax', 'polite-reminder' ),
			function () use ( $value, $errors ): void {
				/*
				 * As many taxes as the business charges, each a name and a
				 * rate. The first is the default a new line starts on; the
				 * rest are what the line's own dropdown offers. Stored in the
				 * tax_rates table, which waited in the schema for exactly
				 * this.
				 *
				 * On a bounced save the typed rows come back through the
				 * stash as JSON — the stash carries flat strings, and a
				 * variable-length list is not flat.
				 */
				$typed = $value( 'tax_rows', '' );
				$rows  = '' === $typed
					? ( new TaxRateRepository() )->all()
					: (array) json_decode( $typed, true );

				if ( [] === $rows ) {
					$rows[] = [ 'id' => 0, 'name' => '', 'rate' => '' ];
				}

				echo '<div class="pr-tax-rates">';

				foreach ( $rows as $row ) {
					$this->tax_rate_row(
						(int) ( $row['id'] ?? 0 ),
						(string) ( $row['name'] ?? '' ),
						(string) ( $row['rate'] ?? '' )
					);
				}

				echo '</div>';

				printf(
					'<p class="pr-tax-actions"><button type="button" class="button pr-tax-add">'
					. '<span class="dashicons dashicons-plus-alt2" aria-hidden="true"></span>%s</button></p>',
					esc_html__( 'Add a tax', 'polite-reminder' )
				);

				if ( isset( $errors['tax_rates'] ) ) {
					printf( '<p class="pr-field-error">%s</p>', esc_html( $errors['tax_rates'] ) );
				}

				printf(
					'<p class="description">%s</p>',
					esc_html__( 'Available to select per line item or on the document footer.', 'polite-reminder' )
				);
			}
		);

		Ui::panel(
			__( 'Dates and paper', 'polite-reminder' ),
			function () use ( $value ): void {
				echo '<table class="form-table pr-compact pr-stacked" role="presentation"><tbody>';

				$this->row(
					'date_format',
					__( 'Date format', 'polite-reminder' ),
					static function () use ( $value ): void {
						$chosen = $value( 'date_format', Store::date_format() );

						echo '<select name="date_format" id="date_format">';

						// Each written as today, so the choice is the date it will print.
						foreach ( Store::date_formats() as $format ) {
							printf(
								'<option value="%1$s"%2$s>%3$s</option>',
								esc_attr( $format ),
								selected( $chosen, $format, false ),
								esc_html( \PoliteReminder\Support\Dates::say( $format, (string) wp_date( 'Y-m-d' ) ) )
							);
						}

						echo '</select>';
					}
				);

				$this->row(
					'paper_size',
					__( 'Paper size', 'polite-reminder' ),
					static function () use ( $value ): void {
						$chosen = $value( 'paper_size', Store::paper() );

						printf(
							'<select name="paper_size" id="paper_size">'
							. '<option value="a4"%1$s>%2$s</option>'
							. '<option value="letter"%3$s>%4$s</option>'
							. '</select>',
							selected( $chosen, 'a4', false ),
							esc_html__( 'A4', 'polite-reminder' ),
							selected( $chosen, 'letter', false ),
							esc_html__( 'US Letter', 'polite-reminder' )
						);
					}
				);

				echo '</tbody></table>';
			}
		);
	}

	/**
	 * What one series is called, and how wide its numbers are.
	 *
	 * Here rather than on the document, because it is one answer for every
	 * document of that kind: a series with two prefixes in it is not a
	 * series. The edit screen shows the prefix beside the number and lets
	 * the rest be typed.
	 *
	 * One series at a time, because the two now live on different pages —
	 * an estimate's numbering is an estimate default and an invoice's is an
	 * invoice one, and they were only ever together because the fields were.
	 */
	private function numbering_row( string $type, callable $value ): void {
		$this->row(
			'number_prefix_' . $type,
			sprintf(
				/* translators: %s: what the business calls this kind of document. */
				__( '%s numbers', 'polite-reminder' ),
				DocumentType::label( $type )
			),
			static function () use ( $type, $value ): void {
				printf(
					'<span class="pr-tax-pair">'
					. '<input type="text" name="number_prefix[%1$s]" id="number_prefix_%1$s" value="%2$s" class="small-text" placeholder="%3$s" spellcheck="false" autocomplete="off">'
					. '<span class="pr-suffix">%4$s</span>'
					. '<input type="number" min="1" max="12" name="number_digits[%1$s]" id="number_digits_%1$s" value="%5$s" class="small-text">'
					. '<span class="pr-suffix">%6$s</span>'
					. '<input type="number" min="1" name="number_next[%1$s]" id="number_next_%1$s" value="%7$s" class="small-text">'
					. '</span>',
					esc_attr( $type ),
					esc_attr( $value( 'number_prefix_' . $type, Numbering::typed( $type )[0] ) ),
					esc_attr( Numbering::typed( $type )[0] ),
					esc_html__( 'then', 'polite-reminder' ),
					esc_attr( $value( 'number_digits_' . $type, (string) Numbering::padding( $type ) ) ),
					esc_html_x( 'digits, starting at', 'between the width of a number and where the series starts', 'polite-reminder' ),
					esc_attr( $value( 'number_next_' . $type, (string) Numbering::next( $type ) ) )
				);
			}
		);
	}

	/**
	 * What a new estimate starts out saying, and what acceptance does.
	 */
	private function estimate_defaults_page( callable $value, array $errors ): void {
		Ui::panel(
			__( 'Numbering and naming', 'polite-reminder' ),
			function () use ( $value ): void {
				echo '<table class="form-table pr-compact pr-stacked" role="presentation"><tbody>';

				$this->numbering_row( DocumentType::ESTIMATE, $value );

				$this->row(
					'estimate_noun',
					__( 'Call an estimate', 'polite-reminder' ),
					static function () use ( $value ): void {
						printf(
							'<span class="pr-noun-pair">'
							. '<input type="text" name="estimate_noun" id="estimate_noun" value="%1$s" class="regular-text" placeholder="%2$s">'
							. '</span>',
							esc_attr( $value( 'estimate_noun', (string) Store::get( 'estimate_noun', '' ) ) ),
							esc_attr__( 'Estimate', 'polite-reminder' )
						);
					}
				);

				/*
				 * The same document under two names in common use. Which one a firm
				 * says depends on what they use it for — confirming an order, or
				 * asking for money up front — and both are the document raised on
				 * acceptance. Neither is wrong, so it is a setting.
				 */
	
				echo '</tbody></table>';
			}
		);

		Ui::panel(
			__( 'Validity', 'polite-reminder' ),
			function () use ( $value ): void {
				$this->sentence_row(
					'estimate_validity',
					__( 'An estimate is valid for', 'polite-reminder' ),
					$value( 'estimate_validity', (string) Store::estimate_validity() ),
					__( 'days', 'polite-reminder' )
				);
			}
		);

		Ui::panel(
			sprintf(
				/* translators: %s: what the business calls an estimate. */
				__( '%s Acceptance Actions', 'polite-reminder' ),
				Words::singular()
			),
			function () use ( $value ): void {
				/*
				 * What happens when a client says yes.
				 *
				 * The first of these has been read by the estimate screen since it
				 * was written — "The site setting creates an invoice" — with nowhere
				 * to change it. A setting a screen quotes and no screen offers is a
				 * setting nobody can act on.
				 *
				 * The box is ticked to switch invoice creation off while the setting
				 * behind it is true for on. The stored value stays positive because
				 * that is how everything reading it asks the question.
				 */
				$creating = '' !== $value( 'invoice_on_accept', Store::invoice_on_accept() ? '1' : '' );

				/*
				 * The label column is left empty rather than removed. The panel's
				 * heading is the only title these two need — but every other field
				 * on the page starts at the same left edge, and a panel that puts
				 * its controls somewhere else reads as misaligned, which is worse
				 * than an empty column nobody looks at.
				 */
				echo '<table class="form-table pr-compact pr-stacked" role="presentation"><tbody>';

				$this->row(
					'invoice_on_accept',
					'',
					static function () use ( $creating ): void {
						printf(
							'<input type="hidden" name="accept_actions_offered" value="1" />'
							. '<label><input type="checkbox" name="no_invoice_on_accept" id="invoice_on_accept" value="1"%s> %s</label>',
							$creating ? '' : ' checked',
							esc_html__( 'Disable Invoice Creation', 'polite-reminder' )
						);
					},
					__( 'After an estimate is accepted an invoice is created. Checking this option will disable that action.', 'polite-reminder' )
				);

				$this->row(
					'accept_redirect',
					'',
					static function () use ( $value ): void {
						printf(
							'<label><input type="checkbox" name="accept_redirect" id="accept_redirect" value="1"%s> %s</label>',
							'' !== $value( 'accept_redirect', Store::redirect_on_accept() ? '1' : '' ) ? ' checked' : '',
							esc_html__( 'Redirect to Invoice', 'polite-reminder' )
						);
					},
					__( 'After an estimate is accepted an invoice is created. This will redirect the client to the new invoice.', 'polite-reminder' )
				);

				/**
				 * Fires at the foot of the acceptance settings: where an add-on
				 * adds rows of its own.
				 *
				 * @param callable $value  Reads a setting as it will be shown.
				 * @param Settings $screen The screen, for its rows.
				 */
				do_action( 'polite_reminder_estimate_acceptance_rows', $value, $this );

				echo '</tbody></table>';
			}
		);

		/*
		 * Two panels rather than one: notes are about this job and terms are
		 * about every job, and a single box would have people writing one when
		 * they meant the other. Each holds its one field, so the heading is the
		 * only name it needs.
		 */
		/**
		 * Fires after the acceptance panel on Estimate Defaults: where
		 * an add-on adds a panel of its own.
		 *
		 * @param callable $value  Reads a setting as it will be shown.
		 * @param Settings $screen The screen, for its rows.
		 */
		do_action( 'polite_reminder_estimate_defaults_panels', $value, $this );

		// Side by side: the two are a pair, the same size, and stacked
		// they were two wide empty boxes one after another.
		echo '<div class="pr-panel-pair">';

		$this->wording_panel(
			__( 'Notes', 'polite-reminder' ),
			'estimate_notes',
			$value( 'estimate_notes', Store::default_notes( DocumentType::ESTIMATE ) ),
			sprintf( /* translators: %s: what the business calls an estimate, lowercase. */ __( 'Notes shown on every new %s', 'polite-reminder' ), Words::lower() )
		);

		$this->wording_panel(
			__( 'Terms', 'polite-reminder' ),
			'estimate_terms',
			$value( 'estimate_terms', Store::default_terms( DocumentType::ESTIMATE ) ),
			sprintf( /* translators: %s: what the business calls an estimate, lowercase. */ __( 'Terms shown on every new %s', 'polite-reminder' ), Words::lower() )
		);

		echo '</div>';
	}

	/**
	 * What a new invoice starts out saying, and when it falls due.
	 */
	private function invoice_defaults_page( callable $value, array $errors ): void {
		Ui::panel(
			__( 'Numbering and naming', 'polite-reminder' ),
			function () use ( $value ): void {
				echo '<table class="form-table pr-compact pr-stacked" role="presentation"><tbody>';

				$this->numbering_row( DocumentType::INVOICE, $value );

				/**
				 * Fires under the invoice's numbering row, inside the
				 * same table: where an add-on puts a naming row of its own.
				 *
				 * @param callable $value  Reads a setting as the form should show it.
				 * @param Settings $screen The settings screen, for its row helpers.
				 */
				do_action( 'polite_reminder_invoice_naming_rows', $value, $this );

				echo '</tbody></table>';
			}
		);

		Ui::panel(
			__( 'Payment', 'polite-reminder' ),
			function () use ( $value ): void {
				$this->sentence_row(
					'payment_terms',
					__( 'An invoice is due in', 'polite-reminder' ),
					$value( 'payment_terms', (string) Store::payment_terms() ),
					__( 'days', 'polite-reminder' )
				);
			}
		);

		/**
		 * Fires after the payment panel on Invoice Defaults: where an
		 * add-on adds a panel of its own.
		 *
		 * @param callable $value  Reads a setting as it will be shown.
		 * @param Settings $screen The screen, for its rows.
		 */
		do_action( 'polite_reminder_invoice_defaults_panels', $value, $this );

		// Side by side: the two are a pair, the same size, and stacked
		// they were two wide empty boxes one after another.
		echo '<div class="pr-panel-pair">';

		$this->wording_panel(
			__( 'Notes', 'polite-reminder' ),
			'invoice_notes',
			$value( 'invoice_notes', Store::default_notes( DocumentType::INVOICE ) ),
			__( 'Notes shown on every new invoice', 'polite-reminder' )
		);

		$this->wording_panel(
			__( 'Terms', 'polite-reminder' ),
			'invoice_terms',
			$value( 'invoice_terms', Store::default_terms( DocumentType::INVOICE ) ),
			__( 'Terms shown on every new invoice', 'polite-reminder' )
		);

		echo '</div>';
	}

	/**
	 * What a new document starts out saying, in one box.
	 */
	private function wording_panel( string $title, string $name, string $text, string $placeholder = '' ): void {
		Ui::panel(
			$title,
			function () use ( $name, $text, $title, $placeholder ): void {
				$this->rich_field( $name, $text, $title, $placeholder );
			}
		);
	}

	/**
	 * The plugin's own editor, on a settings field.
	 *
	 * The same region the document's Notes and Terms panels use — the same
	 * toolbar, the same commands, the same markup shape — because these
	 * fields are the defaults for those, and a default edited in a different
	 * editor from the thing it is a default for reads as two features. This
	 * replaced wp_editor, whose Visual and Text tabs and grey furniture were
	 * most of what made these panels ugly, and a brief plain textarea, which
	 * threw the formatting out with them.
	 *
	 * Through flow() on the way in, so wording saved as plain text with blank
	 * lines shows as the paragraphs the document will print. The hidden field
	 * carries the value the save reads; the script keeps it level with the
	 * region, and without the script the unchanged value posts back as it
	 * was, which is a save that loses nothing rather than one that empties
	 * the setting.
	 */
	public function rich_field( string $name, string $text, string $label, string $placeholder = '' ): void {
		$html = RichText::flow( $text );

		echo '<div class="pr-editor pr-settings-editor">';

		echo '<div class="pr-editor-tools" role="toolbar" aria-label="' . esc_attr__( 'Formatting', 'polite-reminder' ) . '">';

		foreach (
			[
				[ 'bold', 'editor-bold', __( 'Bold', 'polite-reminder' ) ],
				[ 'italic', 'editor-italic', __( 'Italic', 'polite-reminder' ) ],
				[ 'underline', 'editor-underline', __( 'Underline', 'polite-reminder' ) ],
				[ 'bullets', 'editor-ul', __( 'Bulleted list', 'polite-reminder' ) ],
				[ 'numbers', 'editor-ol', __( 'Numbered list', 'polite-reminder' ) ],
				[ 'link', 'admin-links', __( 'Insert link', 'polite-reminder' ) ],
			] as [ $command, $icon, $button_label ]
		) {
			printf(
				'<button type="button" class="pr-editor-button" data-command="%s" aria-label="%s" title="%s">'
				. '<span class="dashicons dashicons-%s" aria-hidden="true"></span></button>',
				esc_attr( $command ),
				esc_attr( $button_label ),
				esc_attr( $button_label ),
				esc_attr( $icon )
			);
		}

		echo '</div>';

		printf(
			'<div class="pr-rich%1$s" contenteditable="true" role="textbox" aria-multiline="true"'
			. ' data-pr-rich="%2$s" aria-label="%3$s"%5$s>%4$s</div>',
			'' === trim( wp_strip_all_tags( $html ) ) ? ' pr-editor-empty' : '',
			esc_attr( $name ),
			esc_attr( $label ),
			wp_kses( $html, RichText::allowed() ),
			'' === $placeholder ? '' : sprintf( ' data-placeholder="%s"', esc_attr( $placeholder ) )
		);

		printf(
			'<input type="hidden" name="%1$s" class="pr-rich-value" data-pr-rich-value="%1$s" value="%2$s" />',
			esc_attr( $name ),
			esc_attr( $html )
		);

		echo '</div>';
	}

	/**
	 * @param callable(string, string): string $value
	 */
	private function logo_field( callable $value ): void {
		$id  = (int) $value( 'logo_id', (string) Store::logo_id() );
		$src = $id > 0 ? wp_get_attachment_image_url( $id, 'medium' ) : '';

		echo '<div class="pr-logo-picker">';
		printf( '<input type="hidden" name="logo_id" id="pr-logo-id" value="%d">', (int) $id );

		/*
		 * The box is the width a document gives a logo, not the width of the
		 * panel. Sized from the document's own constants so the two cannot
		 * drift: a logo chosen because it filled a wide preview came out
		 * smaller on the invoice, and the setting looked broken when it was
		 * the preview that was lying.
		 */
		printf(
			'<div class="pr-logo-preview" id="pr-logo-preview" style="--pr-logo-w:%dpx;--pr-logo-h:%dpx">',
			(int) DocumentPage::LOGO_WIDEST,
			(int) DocumentPage::LOGO_TALLEST
		);

		if ( '' !== (string) $src ) {
			printf( '<img src="%1$s" alt="">', esc_url( (string) $src ) );
		} else {
			printf(
				'<span class="pr-logo-empty">%s</span>',
				esc_html__( 'No logo yet', 'polite-reminder' )
			);
		}

		echo '</div>';

		printf(
			'<p class="pr-logo-actions"><button type="button" class="button" id="pr-logo-choose">%1$s</button> '
			. '<button type="button" class="button-link pr-logo-remove" id="pr-logo-remove"%3$s>%2$s</button></p>',
			esc_html__( 'Choose logo', 'polite-reminder' ),
			esc_html__( 'Remove', 'polite-reminder' ),
			$id > 0 ? '' : ' hidden'
		);

		printf(
			'<p class="description">%s</p>',
			esc_html__( 'Printed top right on every document. A landscape image reproduces better than a portrait one.', 'polite-reminder' )
		);

		$this->logo_quality( $id );

		echo '</div>';
	}

	/**
	 * Say when the file is what is holding the logo back.
	 *
	 * A logo cannot be drawn bigger than the file it came from without going
	 * soft, so "make it bigger" is often a question about the upload rather
	 * than about the plugin. Documents also get printed, where a screen-sized
	 * image is obviously coarse — 300px across is a third of an inch per 100
	 * dots. Saying the number beats leaving somebody to wonder why the setting
	 * they cannot find is missing.
	 */
	private function logo_quality( int $id ): void {
		if ( $id < 1 ) {
			return;
		}

		$meta   = wp_get_attachment_metadata( $id );
		$width  = (int) ( is_array( $meta ) ? ( $meta['width'] ?? 0 ) : 0 );
		$height = (int) ( is_array( $meta ) ? ( $meta['height'] ?? 0 ) : 0 );

		if ( $width < 1 ) {
			return;
		}

		/* translators: 1: image width in pixels, 2: image height in pixels. */
		$size = sprintf( __( 'This file is %1$d × %2$d pixels.', 'polite-reminder' ), $width, $height );

		// Below this it is already drawing at full size on the page, so it
		// cannot get larger, and it prints noticeably coarse.
		$roomy = $width >= 900;

		printf(
			'<p class="description pr-logo-quality%1$s">%2$s %3$s</p>',
			$roomy ? '' : ' pr-logo-quality-thin',
			esc_html( $size ),
			esc_html(
				$roomy
					? __( 'Sufficient resolution for print.', 'polite-reminder' )
					: __( 'A file of around 900 pixels wide or more will display larger and print sharply.', 'polite-reminder' )
			)
		);
	}

	/* ---------------------------------------------------------------------
	 * Rows
	 * ------------------------------------------------------------------ */

	/**
	 * @param array{type?: string, class?: string, placeholder?: string, help?: string, error?: string, suffix?: string} $args
	 */
	public function text_row( string $name, string $label, string $value, array $args = [] ): void {
		$this->row(
			$name,
			$label,
			static function () use ( $name, $value, $args ): void {
				printf(
					'<input type="%1$s" name="%2$s" id="%2$s" value="%3$s" class="%4$s" placeholder="%5$s"%6$s>',
					esc_attr( $args['type'] ?? 'text' ),
					esc_attr( $name ),
					esc_attr( $value ),
					esc_attr( $args['class'] ?? 'regular-text' ),
					esc_attr( $args['placeholder'] ?? '' ),
					isset( $args['error'] ) && '' !== $args['error'] ? ' aria-invalid="true"' : ''
				);

				if ( isset( $args['suffix'] ) ) {
					printf( ' <span class="pr-suffix">%s</span>', esc_html( $args['suffix'] ) );
				}
			},
			$args['help'] ?? '',
			$args['error'] ?? ''
		);
	}

	/**
	 * One tax on the list: a name, a rate, and a way to take it off.
	 *
	 * The id rides in a hidden field so a saved row keeps its identity —
	 * anything referring to a tax refers to it by id, and losing the number
	 * on every save would repoint every reference.
	 */
	private function tax_rate_row( int $id, string $name, string $rate ): void {
		printf(
			'<div class="pr-tax-rate">'
			. '<input type="hidden" name="tax_id[]" value="%1$d">'
			. '<input type="text" name="tax_name[]" value="%2$s" class="regular-text" placeholder="%3$s" aria-label="%4$s">'
			. '<span class="pr-suffix">%5$s</span>'
			. '<input type="text" name="tax_rate[]" value="%6$s" class="small-text" aria-label="%7$s">'
			. '<span class="pr-suffix">%%</span>'
			. '<button type="button" class="button-link pr-tax-remove" aria-label="%8$s" title="%8$s">'
			. '<span class="dashicons dashicons-no-alt" aria-hidden="true"></span></button>'
			. '</div>',
			(int) $id,
			esc_attr( $name ),
			esc_attr( \PoliteReminder\Support\Region::tax_word() ),
			esc_attr__( 'What the tax is called', 'polite-reminder' ),
			esc_html__( 'at', 'polite-reminder' ),
			esc_attr( $rate ),
			esc_attr__( 'Tax rate, as a percentage', 'polite-reminder' ),
			esc_attr__( 'Remove this tax', 'polite-reminder' )
		);
	}

	/**
	 * A panel whose whole content is one control, read as a sentence.
	 *
	 * "An estimate is valid for [30] days" under a heading that says Validity.
	 * A form table would put the words in a label column and leave the panel
	 * with one row, which is the heading said twice and a wide empty gutter
	 * beside it. The words before the field are still its `<label>`, so this
	 * loses nothing a screen reader was using.
	 */
	private function sentence_row( string $name, string $before, string $value, string $after ): void {
		echo '<table class="form-table pr-compact pr-stacked" role="presentation"><tbody>';

		$this->row(
			$name,
			'',
			static function () use ( $name, $before, $value, $after ): void {
				printf(
					'<span class="pr-tax-pair">'
					. '<label for="%1$s">%2$s</label>'
					. '<input type="number" name="%1$s" id="%1$s" value="%3$s" class="small-text">'
					. '<span class="pr-suffix">%4$s</span>'
					. '</span>',
					esc_attr( $name ),
					esc_html( $before ),
					esc_attr( $value ),
					esc_html( $after )
				);
			}
		);

		echo '</tbody></table>';
	}

	public function row( string $name, string $label, callable $field, string $help = '', string $error = '' ): void {
		echo '<tr>';

		/*
		 * No label, no cell. The rows are stacked — the label sits above its
		 * field rather than beside it — so a `<th>` with nothing in it is a
		 * blank line above the control rather than an empty column beside it.
		 */
		if ( '' !== $label ) {
			printf( '<th scope="row"><label for="%1$s">%2$s</label></th>', esc_attr( $name ), esc_html( $label ) );
		}

		echo '<td>';

		$field();

		if ( '' !== $error ) {
			printf( '<p class="pr-field-error">%s</p>', esc_html( $error ) );
		}

		if ( '' !== $help ) {
			printf( '<p class="description">%s</p>', esc_html( $help ) );
		}

		echo '</td></tr>';
	}

	/**
	 * @param array<string, string> $args
	 */
	private function page_url( array $args = [] ): string {
		return add_query_arg(
			array_merge( [ 'page' => Menu::SLUG . '-settings' ], $args ),
			admin_url( 'admin.php' )
		);
	}
}
