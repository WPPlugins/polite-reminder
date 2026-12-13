<?php
/**
 * Take the plugin's data off a site: the records, or everything.
 *
 * @package PoliteReminder
 */

declare( strict_types=1 );

namespace PoliteReminder\Install;

defined( 'ABSPATH' ) || exit;

/**
 * Tools › Delete Data, and deleting the plugin when its setting says to.
 *
 * It goes by names, not by a list: every table whose name starts with the
 * plugin's prefix, every option and piece of user meta whose name does. A
 * list has to be kept in step with every table and option added afterwards —
 * an add-on's among them, whose code is not loaded when the plugin is being
 * deleted — and the one it forgets is the one left behind holding a client's
 * address after the site's owner was told everything had gone.
 *
 * The names are arguments, so the tests run this against tables and
 * options of their own. Run against the real names, it cannot be tested:
 * the tests live in the site they would be emptying.
 *
 * Nothing here loads another class of the plugin's. uninstall.php requires
 * this file on its own, when the plugin is not running.
 */
final class Eraser {

	/** Tables that are settings rather than records: the tax rates a business charges. */
	private const SETTINGS_TABLES = [ 'tax_rates' ];

	/** Options that are about records, deleted with them. The rest are settings. */
	private const RECORD_OPTIONS = [ 'import_', 'mail_log', 'pdf_pruned' ];

	private readonly string $tables;

	private readonly string $files;

	/**
	 * @param string|null $tables  What the plugin's tables' names begin with. Null: the site's prefix and `polite_`.
	 * @param string      $options What its options', transients' and user meta's names begin with.
	 * @param string|null $files   The folder it writes to. Null: `polite-reminder` in uploads.
	 */
	public function __construct(
		?string $tables = null,
		private readonly string $options = 'polite_reminder_',
		?string $files = null,
	) {
		global $wpdb;

		$this->tables = $tables ?? $wpdb->prefix . 'polite_';
		$this->files  = $files ?? trailingslashit( (string) wp_upload_dir( null, false )['basedir'] ) . 'polite-reminder';
	}

	/**
	 * Every client, document, payment and whatever hangs off them — the
	 * history, the people, whatever an add-on keeps in a table of this
	 * prefix — and the numbering, which starts again. The settings stay.
	 *
	 * Files attached to documents are the media library's, and stay in it.
	 */
	public function records(): void {
		global $wpdb;

		foreach ( $this->tables() as $table ) {
			if ( in_array( substr( $table, strlen( $this->tables ) ), self::SETTINGS_TABLES, true ) ) {
				continue;
			}

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own tables, named by the database.
			if ( false === $wpdb->query( $wpdb->prepare( 'TRUNCATE TABLE %i', $table ) ) ) {
				// A host that does not grant it: slower, and the same end.
				$wpdb->query( $wpdb->prepare( 'DELETE FROM %i', $table ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			}
		}

		/**
		 * Filters the options that are about records, by the end of their
		 * names after `polite_reminder_`: deleted with the records, where
		 * the rest are settings and stay. An add-on names its own.
		 *
		 * @param string[] $names
		 */
		$names = function_exists( 'apply_filters' ) ? (array) apply_filters( 'polite_reminder_record_options', self::RECORD_OPTIONS ) : self::RECORD_OPTIONS;

		foreach ( $names as $name ) {
			$name = (string) $name;

			if ( '' === $name ) {
				continue;
			}

			$this->delete_options( $this->options . $name );
		}

		$this->delete_transients();
		$this->delete_files( $this->files . '/pdf' );
		// Files uploaded to be imported are a business's clients and invoices, whether or not they were imported.
		$this->delete_files( $this->files . '/import' );

		wp_cache_flush();

		/**
		 * Fires when every record has been deleted, for whatever keeps
		 * something about them somewhere this could not know of.
		 *
		 * @param Eraser $eraser What deleted them: is_the_sites() says
		 *                       whether it was the site's own records.
		 */
		do_action( 'polite_reminder_records_deleted', $this );
	}

	/** Whether this deletes the site's own records, rather than ones made under other names (the tests'). */
	public function is_the_sites(): bool {
		global $wpdb;

		return $wpdb->prefix . 'polite_' === $this->tables && 'polite_reminder_' === $this->options;
	}

	/**
	 * The records, and then the plugin as though it had never been set up:
	 * its tables dropped, and every option and piece of user meta gone.
	 *
	 * With the plugin still active the next request finds no version stored
	 * and installs it afresh (Installer::maybe_upgrade()), which is the one
	 * path to an empty, working install that every new site has already
	 * tested.
	 */
	public function everything(): void {
		global $wpdb;

		$this->records();

		foreach ( $this->tables() as $table ) {
			$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $table ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.DirectDatabaseQuery.SchemaChange
		}

		$this->delete_options( $this->options );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->usermeta} WHERE meta_key LIKE %s", $wpdb->esc_like( $this->options ) . '%' ) );

		$this->delete_files( $this->files );

		wp_cache_flush();
	}

	/**
	 * The plugin's tables, by what their names begin with.
	 *
	 * @return list<string>
	 */
	public function tables(): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$found = $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $this->tables ) . '%' ) );

		return array_values( array_filter( array_map( 'strval', (array) $found ), fn( string $table ): bool => str_starts_with( $table, $this->tables ) ) );
	}

	/** Every option whose name begins this way. */
	private function delete_options( string $begins ): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( $begins ) . '%' ) );
	}

	/** What is remembered for a while: who a document was just sent to, a search, an undo's count. */
	private function delete_transients(): void {
		// The site-wide kind too: an add-on may keep one.
		foreach ( [ '_transient_', '_transient_timeout_', '_site_transient_', '_site_transient_timeout_' ] as $kind ) {
			$this->delete_options( $kind . $this->options );
		}
	}

	/** A folder of the plugin's own, and what is in it. Never anything outside uploads. */
	private function delete_files( string $folder ): void {
		$uploads = realpath( (string) wp_upload_dir( null, false )['basedir'] );
		$folder  = realpath( $folder );

		if ( false === $uploads || false === $folder || ! str_starts_with( $folder, $uploads . DIRECTORY_SEPARATOR ) || ! is_dir( $folder ) ) {
			return;
		}

		$inside = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $folder, \FilesystemIterator::SKIP_DOTS ), \RecursiveIteratorIterator::CHILD_FIRST );

		foreach ( $inside as $entry ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions, WordPress.PHP.NoSilencedErrors.Discouraged -- a file that will not go is left; the rest still do.
			$entry->isDir() && ! $entry->isLink() ? @rmdir( $entry->getPathname() ) : @unlink( $entry->getPathname() );
		}

		@rmdir( $folder ); // phpcs:ignore WordPress.WP.AlternativeFunctions, WordPress.PHP.NoSilencedErrors.Discouraged
	}
}
