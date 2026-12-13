<?php
/**
 * Everything support asks for first, as text to paste into a ticket.
 *
 * @package PoliteReminder
 */

declare( strict_types=1 );

namespace PoliteReminder\Support;

use PoliteReminder\Install\Schema;
use PoliteReminder\Mail\MailLog;
use PoliteReminder\Mail\Postman;
use PoliteReminder\Pdf\DocumentFile;

defined( 'ABSPATH' ) || exit;

/**
 * The plugin, WordPress, the theme, the other plugins and the server, in
 * plain text: it goes into a ticket or an email, and has to read the same in
 * both.
 *
 * Nothing secret goes in. Keys, secrets, passwords and
 * anything about clients stay out; where a secret matters, the report says
 * whether it is set. Addresses are the site's own, which the ticket names
 * anyway.
 *
 * An add-on adds its sections through `polite_reminder_support_report`, so
 * what it reports lives with the code it reports on.
 */
final class SupportReport {

	private const VERSION_SEEN = 'polite_reminder_version_seen';

	/** How far back the error log is read, whatever the version. */
	private const ERRORS_FOR = 30 * DAY_IN_SECONDS;

	/**
	 * Note when the running version was first seen. One option read a
	 * request, written only when the version changes.
	 */
	public static function note_version(): void {
		$seen = get_option( self::VERSION_SEEN, [] );

		if ( is_array( $seen ) && ( $seen['version'] ?? '' ) === \PoliteReminder\VERSION ) {
			return;
		}

		update_option( self::VERSION_SEEN, [ 'version' => \PoliteReminder\VERSION, 'since' => time() ], true );
	}

	/** Errors older than this were logged by a version that is no longer running, or are too old to matter. */
	private static function errors_since(): int {
		$seen = get_option( self::VERSION_SEEN, [] );

		return max( time() - self::ERRORS_FOR, is_array( $seen ) ? (int) ( $seen['since'] ?? 0 ) : 0 );
	}

	/**
	 * The report's sections, heading => [ label => value ].
	 *
	 * @return array<string, array<string, string>>
	 */
	public static function sections(): array {
		global $wpdb;

		$sections = [];

		$sections['Polite Reminder'] = [
			'Version'          => \PoliteReminder\VERSION,
			'Database version' => sprintf( '%d (expected %d)', (int) get_option( 'polite_reminder_db_version', 0 ), Schema::VERSION ),
			'Missing tables'   => self::missing_tables(),
			'Currency'         => Settings::currency(),
			'Names'            => Words::singular() . ' / ' . Words::invoice(),
			'Template'         => Settings::document_template(),
			'PDF engine'       => ( new DocumentFile() )->available() ? 'available' : 'not available',
			'Documents'        => self::counts(),
		];

		$sections['Email'] = self::email();

		$sections['Client links'] = self::links();

		$sections['WordPress'] = [
			'Version'        => (string) get_bloginfo( 'version' ),
			'Site address'   => home_url( '/' ),
			'WordPress address' => site_url( '/' ),
			'Multisite'      => is_multisite() ? 'yes' : 'no',
			'Language'       => get_locale(),
			'Timezone'       => wp_timezone_string(),
			'Permalinks'     => '' === (string) get_option( 'permalink_structure' ) ? 'plain' : (string) get_option( 'permalink_structure' ),
			'HTTPS'          => is_ssl() || str_starts_with( home_url(), 'https://' ) ? 'yes' : 'no',
			'WP_DEBUG'       => self::flag( 'WP_DEBUG' ),
			'WP_DEBUG_LOG'   => self::flag( 'WP_DEBUG_LOG' ),
			'SCRIPT_DEBUG'   => self::flag( 'SCRIPT_DEBUG' ),
			'WP-Cron'        => defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON ? 'disabled (a server cron runs it)' : 'on page visits',
			'Memory limit'   => defined( 'WP_MEMORY_LIMIT' ) ? (string) WP_MEMORY_LIMIT : '',
			'Object cache'   => wp_using_ext_object_cache() ? 'external' : 'none',
		];

		$theme  = wp_get_theme();
		$parent = $theme->parent();

		$sections['Theme'] = array_filter(
			[
				'Active'      => $theme->get( 'Name' ) . ' ' . $theme->get( 'Version' ),
				'Parent'      => $parent instanceof \WP_Theme ? $parent->get( 'Name' ) . ' ' . $parent->get( 'Version' ) : '',
				'Block theme' => function_exists( 'wp_is_block_theme' ) && wp_is_block_theme() ? 'yes' : 'no',
			]
		);

		$sections['Active plugins'] = self::plugins();

		$must = function_exists( 'get_mu_plugins' ) ? get_mu_plugins() : [];

		if ( [] !== $must ) {
			$sections['Must-use plugins'] = array_combine(
				array_map( static fn( array $p, string $file ): string => '' !== (string) $p['Name'] ? (string) $p['Name'] : $file, $must, array_keys( $must ) ),
				// Loaded whether or not it says a version: a row with no value would be dropped from the report.
				array_map( static fn( array $p ): string => '' !== (string) $p['Version'] ? (string) $p['Version'] : 'loaded', $must )
			);
		}

		$drop = function_exists( 'get_dropins' ) ? get_dropins() : [];

		if ( [] !== $drop ) {
			$sections['Drop-ins'] = array_combine( array_keys( $drop ), array_fill( 0, count( $drop ), 'present' ) );
		}

		$sections['Server'] = [
			'PHP'                 => PHP_VERSION . ' (' . PHP_SAPI . ')',
			'Web server'          => isset( $_SERVER['SERVER_SOFTWARE'] ) ? sanitize_text_field( wp_unslash( (string) $_SERVER['SERVER_SOFTWARE'] ) ) : '',
			'Operating system'    => PHP_OS_FAMILY,
			'Database'            => (string) $wpdb->db_server_info(),
			'Database charset'    => $wpdb->charset . ( '' !== (string) $wpdb->collate ? ' / ' . $wpdb->collate : '' ),
			'memory_limit'        => (string) ini_get( 'memory_limit' ),
			'max_execution_time'  => (string) ini_get( 'max_execution_time' ),
			'upload_max_filesize' => (string) ini_get( 'upload_max_filesize' ),
			'post_max_size'       => (string) ini_get( 'post_max_size' ),
			'max_input_vars'      => (string) ini_get( 'max_input_vars' ),
			'Extensions'          => self::extensions(),
		];

		$uploads = wp_upload_dir( null, false );

		$sections['Files and time'] = [
			'Uploads folder' => wp_is_writable( (string) $uploads['basedir'] ) ? 'writable' : 'not writable',
			'Temp folder'    => wp_is_writable( get_temp_dir() ) ? 'writable' : 'not writable',
			'Clocks'         => self::clocks(),
		];

		$sections['Recent errors'] = self::errors();

		/**
		 * Filters the support report's sections, for an add-on to add its
		 * own.
		 *
		 * @param array<string, array<string, string>> $sections Heading => [ label => value ].
		 */
		$sections = (array) apply_filters( 'polite_reminder_support_report', $sections );

		/*
		 * Never an address. Mail failures and error-log lines are copied in
		 * as they came, and PHPMailer's messages name the mailbox that
		 * refused — a client's, as often as not. The domain is kept, which
		 * is what the rest of the report says about mail.
		 */
		foreach ( $sections as $heading => $rows ) {
			foreach ( (array) $rows as $label => $value ) {
				$sections[ $heading ][ $label ] = self::without_addresses( (string) $value );
			}
		}

		return $sections;
	}

	/** Every email address in some text, with the part before the @ taken off. */
	public static function without_addresses( string $text ): string {
		return (string) preg_replace( '/[A-Z0-9._%+\-]+@((?:[A-Z0-9\-]+\.)+[A-Z]{2,})/i', '…@$1', $text );
	}

	/** The report as text, one section after another. */
	public static function text(): string {
		$lines = [ 'Polite Reminder support report', 'Generated ' . gmdate( 'Y-m-d H:i' ) . ' UTC', '' ];

		foreach ( self::sections() as $heading => $rows ) {
			$rows = array_filter( (array) $rows, static fn( $value ): bool => '' !== (string) $value );

			if ( [] === $rows ) {
				continue;
			}

			$lines[] = '== ' . $heading . ' ==';

			foreach ( $rows as $label => $value ) {
				$lines[] = $label . ': ' . $value;
			}

			$lines[] = '';
		}

		return rtrim( implode( "\n", $lines ) ) . "\n";
	}

	/**
	 * @return array<string, string> Name => version, network-active ones marked.
	 */
	private static function plugins(): array {
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}

		$all    = get_plugins();
		$active = (array) get_option( 'active_plugins', [] );
		$wide   = is_multisite() ? array_keys( (array) get_site_option( 'active_sitewide_plugins', [] ) ) : [];
		$out    = [];

		foreach ( array_unique( array_merge( $active, $wide ) ) as $file ) {
			if ( ! isset( $all[ $file ] ) ) {
				continue;
			}

			$version = (string) $all[ $file ]['Version'];

			$out[ (string) $all[ $file ]['Name'] ] = ( '' !== $version ? $version : 'no version' ) . ( in_array( $file, $wide, true ) ? ' (network)' : '' );
		}

		ksort( $out, SORT_NATURAL | SORT_FLAG_CASE );

		return $out;
	}

	/** The tables the schema expects that the database does not have. */
	private static function missing_tables(): string {
		global $wpdb;

		$missing = [];

		foreach ( [ 'documents', 'document_lines', 'clients', 'payments', 'events' ] as $name ) {
			$table = Schema::table( $name );

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			if ( $table !== $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) ) {
				$missing[] = $name;
			}
		}

		return [] === $missing ? 'none' : implode( ', ', $missing );
	}

	/** How much there is, which is often why something is slow. */
	private static function counts(): string {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT type, COUNT(*) AS n FROM %i GROUP BY type', Schema::table( 'documents' ) ), ARRAY_A );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$clients = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', Schema::table( 'clients' ) ) );

		$parts   = array_map( static fn( array $r ): string => self::counted( (int) $r['n'], (string) $r['type'] ), is_array( $rows ) ? $rows : [] );
		$parts[] = self::counted( $clients, 'client' );

		return implode( ', ', $parts );
	}

	/** How many of a thing, in the report's English: "1 invoice", "2 invoices". */
	public static function counted( int $n, string $thing ): string {
		$named = [
			'estimate' => [ 'estimate', 'estimates' ],
			'invoice'  => [ 'invoice', 'invoices' ],
			'client'   => [ 'client', 'clients' ],
		];

		/**
		 * Filters the report's English words for one and for several of a
		 * thing it counts, such as an add-on's type of document.
		 *
		 * @param array{0: string, 1: string} $words One, and several.
		 * @param string                      $thing What is being counted.
		 */
		$words = (array) apply_filters( 'polite_reminder_support_report_words', $named[ $thing ] ?? [ $thing, $thing ], $thing );
		$words = [ (string) ( $words[0] ?? $thing ), (string) ( $words[1] ?? $words[0] ?? $thing ) ];

		return $n . ' ' . ( 1 === $n ? $words[0] : $words[1] );
	}

	/**
	 * How mail leaves, and whether it has been.
	 *
	 * @return array<string, string>
	 */
	private static function email(): array {
		$log  = MailLog::read();
		$rows = [
			'Sent from'        => self::domain_of( Postman::from_address() ),
			'Transport'        => Postman::transport_configured() ? 'configured (SMTP plugin or similar)' : "PHP's mail() — the server's default",
			'wp_mail replaced' => self::wp_mail_replaced(),
			'Last sent'        => self::when( $log['last_sent'] ),
			'Recent failures'  => (string) count( $log['failures'] ),
		];

		foreach ( $log['failures'] as $i => $failure ) {
			$rows[ 'Failure ' . ( $i + 1 ) ] = self::when( (int) $failure['at'] ) . ' — ' . $failure['reason'] . ( '' !== $failure['domains'] ? ' (to ' . $failure['domains'] . ')' : '' );
		}

		return $rows;
	}

	/**
	 * Whether the addresses sent to clients are known to WordPress. The rules
	 * go missing when something flushes them without this plugin loaded, and
	 * every link in every sent email then opens "page not found".
	 *
	 * @return array<string, string>
	 */
	private static function links(): array {
		$stored = (array) get_option( 'rewrite_rules', [] );
		$wanted = PublicLink::rules();
		$absent = array_diff_key( $wanted, $stored );

		return [
			'Addresses' => '/' . PublicLink::base( 'estimate' ) . '/…, /' . PublicLink::base( 'invoice' ) . '/…',
			'Rules'     => '' === (string) get_option( 'permalink_structure' )
				? 'plain permalinks: rules are not used'
				: ( [] === $absent ? 'in place' : sprintf( '%d of %d missing', count( $absent ), count( $wanted ) ) ),
		];
	}

	/** The database's clock against PHP's: SQL comparing dates the two disagree on picks the wrong day near midnight. */
	private static function clocks(): string {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$db   = strtotime( (string) $wpdb->get_var( 'SELECT UTC_TIMESTAMP()' ) . ' UTC' );
		$diff = false === $db ? null : $db - time();

		if ( null === $diff ) {
			return 'database time unreadable';
		}

		return abs( $diff ) <= 5 ? 'database and PHP agree' : sprintf( 'database is %d seconds %s PHP', abs( $diff ), $diff > 0 ? 'ahead of' : 'behind' );
	}

	/**
	 * The last lines in the PHP error log that mention this plugin, with the
	 * site's own path taken off the front so they read the same anywhere.
	 *
	 * @return array<string, string>
	 */
	private static function errors(): array {
		$file = self::log_file();

		if ( '' === $file ) {
			return [ 'Error log' => 'not enabled' ];
		}

		if ( ! is_readable( $file ) ) {
			return [ 'Error log' => 'not readable' ];
		}

		$size   = (int) filesize( $file );
		$handle = fopen( $file, 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen

		if ( false === $handle ) {
			return [ 'Error log' => 'not readable' ];
		}

		// The end of the log is what is recent; a log can run to gigabytes.
		fseek( $handle, max( 0, $size - 512 * 1024 ) );
		$tail = (string) stream_get_contents( $handle );
		fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose

		$ours = array_values(
			array_filter(
				explode( "\n", $tail ),
				static fn( string $line ): bool => str_contains( $line, 'polite-reminder' ) && ( str_contains( $line, 'PHP ' ) || str_contains( $line, 'Error' ) || str_contains( $line, 'Warning' ) )
			)
		);

		/*
		 * One row a message, not a line: a warning on a page fires on every
		 * view of it, and twenty rows of the same two lines read as twenty
		 * problems. Newest first, with how often and when it was last seen.
		 */
		$seen  = [];
		$since = self::errors_since();
		$older = 0;

		foreach ( array_reverse( $ours ) as $line ) {
			$line = trim( wp_strip_all_tags( $line ) );
			$when = 1 === preg_match( '/^\[([^\]]+)\]\s*/', $line, $m ) ? $m[1] : '';

			// Logged before this version was installed, or over a month ago: fixed, or not this site's problem now.
			if ( '' !== $when && false !== strtotime( $when ) && strtotime( $when ) < $since ) {
				++$older;

				continue;
			}

			// WordPress's own notices carry markup; the site's path comes off so a line reads the same on any server.
			$text = str_replace( wp_normalize_path( ABSPATH ), '', wp_normalize_path( '' === $when ? $line : substr( $line, strlen( $m[0] ) ) ) );
			$text = (string) preg_replace( '/\s+/', ' ', $text );

			$seen[ $text ] ??= [ 'last' => $when, 'times' => 0 ];
			++$seen[ $text ]['times'];
		}

		$rows = [
			'Error log' => ( [] === $seen
				? 'nothing from the plugin since ' . gmdate( 'Y-m-d H:i', $since ) . ' UTC'
				: sprintf( '%d different %s from the plugin since %s UTC', count( $seen ), 1 === count( $seen ) ? 'message' : 'messages', gmdate( 'Y-m-d H:i', $since ) ) )
				. ( $older > 0 ? sprintf( '; %d older %s left out', $older, 1 === $older ? 'line' : 'lines' ) : '' ),
		];

		$i = 0;

		foreach ( array_slice( $seen, 0, 20, true ) as $text => $found ) {
			$rows[ 'Error ' . ( ++$i ) ] = mb_substr( $text, 0, 300 ) . ' — ' . ( $found['times'] > 1 ? $found['times'] . ' times, last ' : '' ) . $found['last'];
		}

		return $rows;
	}

	/** Where PHP's errors are written, if anywhere. */
	private static function log_file(): string {
		if ( defined( 'WP_DEBUG_LOG' ) && is_string( WP_DEBUG_LOG ) && '' !== WP_DEBUG_LOG ) {
			return WP_DEBUG_LOG;
		}

		if ( defined( 'WP_DEBUG_LOG' ) && WP_DEBUG_LOG ) {
			return WP_CONTENT_DIR . '/debug.log';
		}

		return (string) ini_get( 'error_log' );
	}

	public static function when( int $at ): string {
		return $at > 0 ? gmdate( 'Y-m-d H:i', $at ) . ' UTC' : 'never';
	}

	/** Only the domain: it is what deliverability turns on, and the mailbox is nobody's business. */
	private static function domain_of( string $address ): string {
		$at = strrpos( $address, '@' );

		return false === $at ? '' : substr( $address, $at + 1 );
	}

	/** Whether an SMTP plugin, or anything else, has replaced WordPress's mail function. */
	private static function wp_mail_replaced(): string {
		try {
			$file = (string) ( new \ReflectionFunction( 'wp_mail' ) )->getFileName();
		} catch ( \ReflectionException ) {
			return '';
		}

		return str_contains( wp_normalize_path( $file ), '/wp-includes/' ) ? 'no' : 'yes, by ' . basename( dirname( $file ) ) . '/' . basename( $file );
	}

	private static function flag( string $constant ): string {
		return defined( $constant ) && constant( $constant ) ? 'on' : 'off';
	}

	/** The extensions the plugin, its PDFs and its payments lean on. */
	private static function extensions(): string {
		$wanted = [ 'curl', 'openssl', 'mbstring', 'intl', 'dom', 'xml', 'gd', 'imagick', 'zip', 'fileinfo', 'bcmath' ];

		return implode(
			', ',
			array_map( static fn( string $ext ): string => $ext . ( extension_loaded( $ext ) ? '' : ' (missing)' ), $wanted )
		);
	}
}
