<?php
/**
 * Tools: moving records in and out.
 *
 * @package PoliteReminder
 */

declare( strict_types=1 );

namespace PoliteReminder\Admin\Screen;

use PoliteReminder\Admin\Menu;
use PoliteReminder\Admin\Ui;
use PoliteReminder\Admin\ImportActions;
use PoliteReminder\Admin\ImportCsv;
use PoliteReminder\Admin\View\CsvImportPage;
use PoliteReminder\Admin\View\DeleteDataPage;
use PoliteReminder\Admin\View\ImportPage;
use PoliteReminder\Import\Importer;
use PoliteReminder\Import\Map;
use PoliteReminder\Import\Registry;
use PoliteReminder\Import\Run;
use PoliteReminder\Import\Csv\Staged;
use PoliteReminder\Import\Source;
use PoliteReminder\Import\Sources\Csv;
use PoliteReminder\Install\Eraser;
use PoliteReminder\Support\Export;
use PoliteReminder\Support\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Drawn as Settings is — the heading with the page's name after the crumb,
 * the pages down the left, a panel each — so it reads as part of the same
 * plugin. Export is the first page and Import the second; more tools take
 * their place in the list beside them.
 *
 * It is also listed on WordPress's own Tools › Import, which is where
 * somebody moving from other software looks first. That entry opens the
 * Import page. Tools › Export is not used: it writes WordPress's XML of
 * posts, and none of these records are posts.
 *
 * Import's own work — the steps of a check, an import and an undo, and the
 * report's file — is Admin\ImportActions; what it draws is View\ImportPage.
 */
final class Tools {

	public const SLUG     = Menu::SLUG . '-tools';
	public const EXPORT   = 'polite_reminder_export';
	public const IMPORTER = 'polite-reminder';

	/** The admin-post action that deletes: the records, or everything. */
	public const DELETE = 'polite_reminder_delete_data';

	/** The admin-post action that saves what deleting the plugin does. */
	public const DELETE_SETTING = 'polite_reminder_delete_setting';

	/**
	 * Who may delete. Said here rather than borrowed from the menu: if the
	 * plugin is ever opened to somebody who is not an administrator, this
	 * page is not opened with it.
	 */
	public const DELETE_CAPABILITY = 'manage_options';

	public static function register(): void {
		add_action( 'admin_post_' . self::EXPORT, [ self::class, 'download' ] );
		add_action( 'admin_init', [ self::class, 'importer' ] );
		// Before the importer screen draws its header, so it can send the visitor here instead.
		add_action( 'load-importer-' . self::IMPORTER, [ self::class, 'to_import' ] );
		add_action( 'admin_enqueue_scripts', [ self::class, 'scripts' ] );
		add_action( 'admin_post_' . self::DELETE, [ self::class, 'handle_delete' ] );
		add_action( 'admin_post_' . self::DELETE_SETTING, [ self::class, 'handle_delete_setting' ] );
		// Delete everything ends on Getting started, which is Settings' page: this is where it says so.
		add_action( 'polite_reminder_settings_notice', [ self::class, 'deleted_notice' ] );

		ImportActions::register();
		ImportCsv::register();
	}

	/** The script that asks for an import a step at a time, on this screen only. */
	public static function scripts( string $hook = '' ): void {
		// Nothing is printed for somebody who may not use the page.
		if ( ! current_user_can( Menu::CAPABILITY ) ) {
			return;
		}

		// The page WordPress is drawing, from its own hook, not from the address.
		if ( ! str_ends_with( $hook, '_page_' . self::SLUG ) ) {
			return;
		}

		$base = plugin_dir_path( \PoliteReminder\PLUGIN_FILE );

		wp_enqueue_script( 'polite-reminder-delete-data', plugins_url( 'assets/js/delete-data.js', \PoliteReminder\PLUGIN_FILE ), [], (string) filemtime( $base . 'assets/js/delete-data.js' ), true );
		wp_enqueue_script( 'polite-reminder-import', plugins_url( 'assets/js/import.js', \PoliteReminder\PLUGIN_FILE ), [], (string) filemtime( $base . 'assets/js/import.js' ), true );

		wp_add_inline_script(
			'polite-reminder-import',
			'window.PoliteReminderImport = ' . wp_json_encode(
				[
					'ajaxUrl' => admin_url( 'admin-ajax.php' ),
					'action'  => ImportActions::ACTION,
					'nonce'   => wp_create_nonce( ImportActions::NONCE ),
					'stopped' => [
						'check'  => __( 'The check stopped before it finished.', 'polite-reminder' ),
						'import' => __( 'The import stopped before it finished.', 'polite-reminder' ),
						'undo'   => __( 'The undo stopped before it finished.', 'polite-reminder' ),
					],
					'resume'  => __( 'Continue', 'polite-reminder' ),
				]
			) . ';',
			'before'
		);
	}

	/**
	 * The pages, in the order the nav lists them.
	 *
	 * @return array<string, string>
	 */
	public static function pages(): array {
		$pages = [
			'export' => __( 'Export', 'polite-reminder' ),
			'import' => __( 'Import', 'polite-reminder' ),
		];

		// Not listed for somebody who may not use it; asking for it by address draws the first page.
		if ( current_user_can( self::DELETE_CAPABILITY ) ) {
			$pages['delete'] = __( 'Delete Data', 'polite-reminder' );
		}

		return $pages;
	}

	public static function url( string $page = 'export' ): string {
		return add_query_arg( [ 'page' => self::SLUG, 'section' => $page ], admin_url( 'admin.php' ) );
	}

	/** The line on Tools › Import. */
	public static function importer(): void {
		if ( ! function_exists( 'register_importer' ) || ! current_user_can( Menu::CAPABILITY ) ) {
			return;
		}

		register_importer(
			self::IMPORTER,
			__( 'Polite Reminder', 'polite-reminder' ),
			__( 'Import and export estimates, invoices, clients and payments.', 'polite-reminder' ),
			'__return_null'
		);
	}

	public static function to_import(): void {
		wp_safe_redirect( self::url( 'import' ) );
		exit;
	}

	private static function page(): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- which page to draw.
		$asked = isset( $_GET['section'] ) ? sanitize_key( wp_unslash( $_GET['section'] ) ) : '';

		return isset( self::pages()[ $asked ] ) ? $asked : (string) array_key_first( self::pages() );
	}

	public function render(): void {
		if ( ! current_user_can( Menu::CAPABILITY ) ) {
			return;
		}

		$page = self::page();

		echo '<div class="wrap pr-settings pr-tools">';

		echo '<div class="pr-nav"><div class="pr-nav-plain pr-nav-head"><div class="pr-nav-title">';

		$source = 'import' === $page ? self::source() : null;

		if ( null !== $source ) {
			// One import's own page: Tools / Import / where from, Import leading back to the list.
			printf(
				'<h1 class="wp-heading-inline"><span class="pr-crumb">%1$s</span><span class="pr-crumb"><a href="%2$s">%3$s</a></span>%4$s</h1>',
				esc_html__( 'Tools', 'polite-reminder' ),
				esc_url( self::url( 'import' ) ),
				esc_html( self::pages()[ $page ] ),
				esc_html( $source->label() )
			);

			// A file's matching is a long page: its Save is here, where Settings' is, and submits the form below by name.
			if ( $source instanceof Csv && '' !== ImportCsv::matching_kind() ) {
				echo '</div><div class="pr-nav-save">';
				printf( '<a class="pr-csv-cancel" href="%1$s">%2$s</a>', esc_url( ImportCsv::url() ), esc_html__( 'Cancel', 'polite-reminder' ) );
				printf( '<input type="submit" class="button button-primary" form="%1$s" value="%2$s" />', esc_attr( CsvImportPage::FORM ), esc_attr__( 'Save', 'polite-reminder' ) );
			}
		} else {
			printf(
				'<h1 class="wp-heading-inline"><span class="pr-crumb">%1$s</span>%2$s</h1>',
				esc_html__( 'Tools', 'polite-reminder' ),
				esc_html( self::pages()[ $page ] )
			);
		}

		echo '</div></div></div>';

		echo '<hr class="wp-header-end" />';

		echo '<div class="pr-settings-layout">';

		printf( '<nav class="pr-settings-nav" aria-label="%s"><ul>', esc_attr__( 'Tools', 'polite-reminder' ) );

		foreach ( self::pages() as $slug => $label ) {
			printf(
				'<li><a href="%1$s" class="pr-settings-link%2$s"%3$s>%4$s</a></li>',
				esc_url( self::url( $slug ) ),
				$slug === $page ? ' is-current' : '',
				$slug === $page ? ' aria-current="page"' : '',
				esc_html( $label )
			);
		}

		echo '</ul></nav><div class="pr-settings-body">';

		match ( $page ) {
			'import' => $this->import(),
			'delete' => $this->delete(),
			default  => $this->export(),
		};

		echo '</div></div></div>';
	}

	/** The source the request names, when it is one there is. */
	private static function source(): ?Source {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- which page to draw.
		return Registry::find( isset( $_GET['source'] ) ? sanitize_key( wp_unslash( $_GET['source'] ) ) : '' );
	}

	/**
	 * The list of sources, or one source's page.
	 *
	 * A source's page is one box, and what is in it is a stage: what has
	 * been imported, when something has; otherwise a check about to begin,
	 * which the script starts (`data-auto`). Every later stage is drawn into
	 * the box in answer to a request (ImportActions).
	 */
	private function import(): void {
		$source = self::source();

		if ( null === $source ) {
			$this->import_list();

			return;
		}

		$imported = array_sum( ( new Importer( $source ) )->made() ) > 0;
		$files    = $source instanceof Csv;
		$run      = new Run( $source, Run::IMPORT );
		$halted   = null !== $run->state() && ! $run->finished();

		// Files are chosen and matched before anything is checked; records found on the site are checked as the page opens.
		printf(
			'<div id="pr-import" data-source="%1$s"%2$s>',
			esc_attr( $source->key() ),
			$imported || $files || $halted ? '' : ' data-auto="check"'
		);

		if ( $halted ) {
			ImportActions::halted();
		} elseif ( $files && '' !== ImportCsv::matching_kind() ) {
			ImportCsv::matching( ImportCsv::matching_kind() );
		} elseif ( $imported ) {
			ImportActions::done( $source );
		} elseif ( $files ) {
			ImportCsv::files();
		} else {
			ImportActions::waiting( $source );
		}

		echo '</div>';
	}

	private function import_list(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- which notice to show.
		$undone = Registry::find( isset( $_GET['undone'] ) ? sanitize_key( wp_unslash( $_GET['undone'] ) ) : '' );

		if ( null !== $undone ) {
			printf( '<div class="notice notice-success inline pr-import-notice"><p>%s</p></div>', esc_html( ImportActions::undone( $undone ) ) );
		}

		$rows = [];

		foreach ( Registry::all() as $key => $source ) {
			$when = ( new Map( $key ) )->latest();

			$row = [
				'label'    => $source->label(),
				'url'      => add_query_arg( 'source', $key, self::url( 'import' ) ),
				'counts'   => $source->counts(),
				'imported' => null === $when ? '' : \PoliteReminder\Support\Dates::written( $when ),
			];

			// Files are not found on the site: the row says how many are chosen, and leads to choosing them.
			if ( $source instanceof Csv ) {
				$chosen = ( new Staged() )->all();
				$held   = array_sum( array_column( $chosen, 'rows' ) );

				$row['said'] = [] === $chosen
					? __( 'No files', 'polite-reminder' )
					: sprintf(
						/* translators: 1: a number of files, e.g. "2 files"; 2: a number of rows, e.g. "4,076 rows". */
						__( '%1$s · %2$s', 'polite-reminder' ),
						/* translators: %s: a number of files. */
						sprintf( _n( '%s file', '%s files', count( $chosen ), 'polite-reminder' ), number_format_i18n( count( $chosen ) ) ),
						/* translators: %s: a number of rows. */
						sprintf( _n( '%s row', '%s rows', $held, 'polite-reminder' ), number_format_i18n( $held ) )
					);
				$row['does'] = [] === $chosen ? __( 'Choose files', 'polite-reminder' ) : __( 'Open', 'polite-reminder' );
			}

			$rows[] = $row;
		}

		echo '<div id="pr-import">';
		ImportPage::start( $rows );
		echo '</div>';
	}

	/** What is typed to confirm a deletion. */
	private static function delete_word(): string {
		return __( 'DELETE', 'polite-reminder' );
	}

	private function delete(): void {
		$rows = [];

		foreach ( Export::KINDS as $kind ) {
			$count = Export::count( $kind );

			$rows[] = [
				'label' => Export::label( $kind ),
				/* translators: %s: a number of records. */
				'count' => sprintf( _n( '%s record', '%s records', $count, 'polite-reminder' ), number_format_i18n( $count ) ),
			];
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- which notice to show.
		$did = isset( $_GET['deleted'] ) ? sanitize_key( wp_unslash( $_GET['deleted'] ) ) : '';

		$notice = match ( $did ) {
			'records' => [
				'tone' => 'success',
				'text' => __( 'All records were deleted.', 'polite-reminder' ),
			],
			'refused' => [
				'tone' => 'error',
				'text' => __( 'Nothing was deleted.', 'polite-reminder' ),
			],
			'saved'   => [
				'tone' => 'success',
				'text' => __( 'Settings saved.', 'polite-reminder' ),
			],
			default   => null,
		};

		DeleteDataPage::draw(
			/**
			 * What "Delete all records" lists, for an add-on to name what
			 * it keeps: a label and a count as it should read.
			 *
			 * @param array<int, array{label: string, count: string}> $rows
			 */
			(array) apply_filters( 'polite_reminder_delete_data_rows', $rows ),
			self::delete_word(),
			[
				[
					'label' => __( 'Records', 'polite-reminder' ),
					'holds' => __( 'Clients, estimates, invoices, payments and their history', 'polite-reminder' ),
				],
				[
					'label' => __( 'Settings', 'polite-reminder' ),
					'holds' => __( 'Company info, defaults, notifications, and appearance', 'polite-reminder' ),
				],
			],
			(bool) Settings::get( 'delete_on_uninstall', false ),
			self::url( 'export' ),
			[
				'delete'  => sprintf( '<input type="hidden" name="action" value="%s" />', esc_attr( self::DELETE ) ) . wp_nonce_field( self::DELETE, '_wpnonce', true, false ),
				'setting' => sprintf( '<input type="hidden" name="action" value="%s" />', esc_attr( self::DELETE_SETTING ) ) . wp_nonce_field( self::DELETE_SETTING, '_wpnonce', true, false ),
			],
			$notice
		);
	}

	/**
	 * Delete the records, or everything.
	 *
	 * Asked for three times before anything goes: the capability, the
	 * nonce, and the word — which the dialog will not send without, and
	 * which is checked again here because a dialog is only a page.
	 */
	public static function handle_delete(): void {
		if ( ! current_user_can( self::DELETE_CAPABILITY ) ) {
			wp_die( esc_html__( 'Not allowed.', 'polite-reminder' ), '', [ 'response' => 403 ] );
		}

		check_admin_referer( self::DELETE );

		$what = isset( $_POST['what'] ) ? sanitize_key( wp_unslash( $_POST['what'] ) ) : '';
		$word = isset( $_POST['confirm'] ) ? trim( sanitize_text_field( wp_unslash( $_POST['confirm'] ) ) ) : '';

		if ( ! in_array( $what, [ 'records', 'everything' ], true ) || self::delete_word() !== $word ) {
			wp_safe_redirect( add_query_arg( 'deleted', 'refused', self::url( 'delete' ) ) );
			exit;
		}

		/**
		 * What does the deleting. The tests hand over one that works on
		 * tables and options of their own; nothing else should.
		 *
		 * @param Eraser $eraser
		 */
		$eraser = apply_filters( 'polite_reminder_eraser', new Eraser() );

		if ( ! $eraser instanceof Eraser ) {
			wp_safe_redirect( add_query_arg( 'deleted', 'refused', self::url( 'delete' ) ) );
			exit;
		}

		if ( 'records' === $what ) {
			$eraser->records();

			wp_safe_redirect( add_query_arg( 'deleted', 'records', self::url( 'delete' ) ) );
			exit;
		}

		// Worked out first: once everything has gone there is nothing left to ask.
		$then = add_query_arg( 'deleted', 'everything', \PoliteReminder\Admin\Screen\Settings::start_url() );

		/** Fires just before every record and setting is deleted. */
		do_action( 'polite_reminder_deleting_everything' );

		$eraser->everything();

		wp_safe_redirect( $then );
		exit;
	}

	/** Whether deleting the plugin deletes its data. */
	public static function handle_delete_setting(): void {
		if ( ! current_user_can( self::DELETE_CAPABILITY ) ) {
			wp_die( esc_html__( 'Not allowed.', 'polite-reminder' ), '', [ 'response' => 403 ] );
		}

		check_admin_referer( self::DELETE_SETTING );

		Settings::set( 'delete_on_uninstall', ! empty( $_POST['delete_on_uninstall'] ) );

		wp_safe_redirect( add_query_arg( 'deleted', 'saved', self::url( 'delete' ) ) );
		exit;
	}

	/** On Getting started, after everything was deleted. */
	public static function deleted_notice(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- which notice to show.
		if ( isset( $_GET['deleted'] ) && 'everything' === sanitize_key( wp_unslash( $_GET['deleted'] ) ) ) {
			printf( '<div class="notice notice-success is-dismissible"><p>%s</p></div>', esc_html__( 'All data was deleted.', 'polite-reminder' ) );
		}
	}

	private function export(): void {
		Ui::panel(
			__( 'Export', 'polite-reminder' ),
			static function (): void {
				echo '<table class="pr-support-table pr-export-table"><tbody>';

				foreach ( Export::KINDS as $kind ) {
					$rows = Export::count( $kind );

					printf(
						'<tr><th scope="row">%1$s</th><td>%2$s</td><td class="pr-export-act"><a class="button" href="%3$s">%4$s</a></td></tr>',
						esc_html( Export::label( $kind ) ),
						esc_html( sprintf( /* translators: %s: a number of records. */ _n( '%s record', '%s records', $rows, 'polite-reminder' ), number_format_i18n( $rows ) ) ),
						esc_url( wp_nonce_url( add_query_arg( [ 'action' => self::EXPORT, 'kind' => $kind ], admin_url( 'admin-post.php' ) ), self::EXPORT ) ),
						esc_html__( 'Download CSV', 'polite-reminder' )
					);
				}

				echo '</tbody></table>';
			},
			'pr-export'
		);

		/**
		 * Fires on Tools › Export, after the Export panel: where an add-on
		 * puts a panel of its own.
		 */
		do_action( 'polite_reminder_export_panels' );
	}

	/** One file, straight to the browser. */
	public static function download(): void {
		if ( ! current_user_can( Menu::CAPABILITY ) ) {
			wp_die( esc_html__( 'Not allowed.', 'polite-reminder' ), '', [ 'response' => 403 ] );
		}

		check_admin_referer( self::EXPORT );

		$kind = isset( $_GET['kind'] ) ? sanitize_key( wp_unslash( $_GET['kind'] ) ) : '';

		if ( ! in_array( $kind, Export::KINDS, true ) ) {
			wp_die( esc_html__( 'There is no such export.', 'polite-reminder' ), '', [ 'response' => 404 ] );
		}

		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="' . Export::filename( $kind ) . '"' );
		header( 'X-Content-Type-Options: nosniff' );

		$out = fopen( 'php://output', 'wb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen

		if ( false !== $out ) {
			Export::write( $kind, $out );
			fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		}

		exit;
	}
}
