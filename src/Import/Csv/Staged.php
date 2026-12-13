<?php
/**
 * The CSV files waiting to be imported, and what is known about each.
 *
 * @package PoliteReminder
 */

declare( strict_types=1 );

namespace PoliteReminder\Import\Csv;

defined( 'ABSPATH' ) || exit;

/**
 * At most one file a kind. A file is kept from the moment it is uploaded
 * until it is replaced or removed, with what was worked out about it then
 * (what separates its cells, what it is written in, its headings, how many
 * rows it has) and what somebody has since said about it: which column is
 * which field, and which way round its dates are.
 *
 * The files hold a business's clients and invoices, so they are kept in a
 * folder of their own under a name nobody could guess, with the web server
 * told to serve nothing from it. A name is thirty-two random characters and
 * never the name the file was uploaded under.
 */
final class Staged {

	private const OPTION = 'polite_reminder_import_csv';

	/** @param string|null $folder Where the files are kept. Null: `polite-reminder/import` in uploads. */
	public function __construct( private ?string $folder = null, private readonly string $option = self::OPTION ) {
		$this->folder ??= trailingslashit( (string) wp_upload_dir( null, false )['basedir'] ) . 'polite-reminder/import';
	}

	/**
	 * Everything staged, by kind.
	 *
	 * @return array<string, array{file: string, name: string, delimiter: string, encoding: string, headers: list<string>, rows: int, map: array<string, int>, dates: string}>
	 */
	public function all(): array {
		$staged = get_option( $this->option, [] );
		$staged = is_array( $staged ) ? $staged : [];

		// A file that has gone from the disk is not staged, whatever the option remembers.
		return array_filter(
			array_intersect_key( $staged, array_flip( Fields::KINDS ) ),
			fn( $entry ): bool => is_array( $entry ) && isset( $entry['file'] ) && is_file( $this->path( (string) $entry['file'] ) )
		);
	}

	/** @return array{file: string, name: string, delimiter: string, encoding: string, headers: list<string>, rows: int, map: array<string, int>, dates: string}|null */
	public function get( string $kind ): ?array {
		return $this->all()[ $kind ] ?? null;
	}

	public function file( string $kind ): ?File {
		$entry = $this->get( $kind );

		return null === $entry ? null : new File( $this->path( $entry['file'] ), $entry['delimiter'], $entry['encoding'], (int) ( $entry['skip'] ?? 0 ) );
	}

	/**
	 * Take a file in as a kind's, replacing the one before it.
	 *
	 * @param string $from Where the file is now. It is moved.
	 * @param string $name What it was called by whoever uploaded it, for showing back to them.
	 * @return string '' when it was taken; otherwise why it was not.
	 */
	public function put( string $kind, string $from, string $name ): string {
		if ( ! in_array( $kind, Fields::KINDS, true ) || ! is_file( $from ) ) {
			return __( 'The file could not be read.', 'polite-reminder' );
		}

		$written = File::sniff( $from );

		if ( null === $written ) {
			return __( 'The file is not a CSV file. A spreadsheet has to be saved as CSV first.', 'polite-reminder' );
		}

		$this->protect();

		$stored = bin2hex( random_bytes( 16 ) ) . '.csv';

		// phpcs:ignore WordPress.WP.AlternativeFunctions, WordPress.PHP.NoSilencedErrors.Discouraged
		if ( ! @rename( $from, $this->path( $stored ) ) && ! @copy( $from, $this->path( $stored ) ) ) {
			return __( 'The file could not be saved.', 'polite-reminder' );
		}

		/*
		 * Its permissions from this folder, as WordPress gives an upload
		 * them from the one it lands in: it came by way of the temp folder,
		 * which anybody may write to, and kept that folder's on the move.
		 */
		$folder = stat( dirname( $this->path( $stored ) ) );

		if ( is_array( $folder ) ) {
			chmod( $this->path( $stored ), $folder['mode'] & 0000666 ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		}

		$file    = new File( $this->path( $stored ), $written['delimiter'], $written['encoding'], $written['skip'] );
		$headers = $file->headers();
		$rows    = $file->count();

		if ( count( $headers ) < 2 || 0 === $rows ) {
			unlink( $this->path( $stored ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions

			return __( 'The file has no rows under its headings.', 'polite-reminder' );
		}

		$map = Fields::guess( $kind, $headers );

		$this->remove( $kind );
		$this->save(
			$kind,
			[
				'file'      => $stored,
				'name'      => sanitize_file_name( $name ),
				'delimiter' => $written['delimiter'],
				'encoding'  => $written['encoding'],
				// Rows the program wrote above the headings, which every read passes over.
				'skip'      => $written['skip'],
				'headers'   => $headers,
				'rows'      => $rows,
				'map'       => $map,
				'dates'     => $this->dates( $file, $kind, $map ),
			]
		);

		return '';
	}

	/**
	 * Say which column is which, and which way round the dates are.
	 *
	 * @param array<string, int> $map Field => column. Fields and columns the file does not have are dropped.
	 */
	public function match( string $kind, array $map, string $dates ): void {
		$entry = $this->get( $kind );

		if ( null === $entry ) {
			return;
		}

		$fields = Fields::of( $kind );
		$clean  = [];

		foreach ( $map as $field => $column ) {
			if ( isset( $fields[ $field ] ) && is_numeric( $column ) && isset( $entry['headers'][ (int) $column ] ) ) {
				$clean[ (string) $field ] = (int) $column;
			}
		}

		$entry['map']   = $clean;
		$entry['dates'] = Values::MONTH_FIRST === $dates ? Values::MONTH_FIRST : Values::DAY_FIRST;

		$this->save( $kind, $entry );
	}

	public function remove( string $kind ): void {
		$entry = $this->get( $kind );

		if ( null !== $entry ) {
			unlink( $this->path( $entry['file'] ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		}

		$staged = get_option( $this->option, [] );

		if ( is_array( $staged ) && isset( $staged[ $kind ] ) ) {
			unset( $staged[ $kind ] );
			update_option( $this->option, $staged, false );
		}
	}

	public function clear(): void {
		foreach ( Fields::KINDS as $kind ) {
			$this->remove( $kind );
		}

		delete_option( $this->option );
	}

	/**
	 * Which way round a file's dates are: said by the dates where they
	 * settle it, and by how the site writes its own where they do not.
	 *
	 * @param array<string, int> $map
	 */
	private function dates( File $file, string $kind, array $map ): string {
		$columns = array_values( array_intersect_key( $map, array_flip( [ 'issue_date', 'due_date', 'valid_until', 'date' ] ) ) );
		$cells   = [];

		foreach ( $file->read() as $row ) {
			foreach ( $columns as $column ) {
				$cells[] = $row['cells'][ $column ] ?? '';
			}

			if ( $row['row'] >= 500 ) {
				break;
			}
		}

		$said = Values::date_order( $cells );

		if ( null !== $said ) {
			return $said;
		}

		// Month first where the site writes its dates month first (as the US does), else day first.
		if ( in_array( \PoliteReminder\Support\Settings::date_format(), [ 'F j, Y', 'm/d/Y' ], true ) ) {
			return Values::MONTH_FIRST;
		}

		// m/d/Y, n/j/Y and the like: the month comes before the day in the site's own format.
		$format = (string) get_option( 'date_format' );
		$month  = strcspn( $format, 'mnMF' );
		$day    = strcspn( $format, 'djS' );

		return $month < $day && str_contains( $format, '/' ) ? Values::MONTH_FIRST : Values::DAY_FIRST;
	}

	/** @param array<string, mixed> $entry */
	private function save( string $kind, array $entry ): void {
		$staged = get_option( $this->option, [] );
		$staged = is_array( $staged ) ? $staged : [];

		$staged[ $kind ] = $entry;

		update_option( $this->option, $staged, false );
	}

	private function path( string $file ): string {
		return trailingslashit( (string) $this->folder ) . basename( $file );
	}

	/** The folder, with the web server told to serve nothing from it and nothing to list. */
	private function protect(): void {
		wp_mkdir_p( (string) $this->folder );

		// Either Apache: the newer one fails a folder that uses the older one's word, and that would be logged on every request.
		$deny = "<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nDeny from all\n</IfModule>\n";

		foreach ( [ '.htaccess' => $deny, 'index.html' => '' ] as $name => $holds ) {
			if ( ! is_file( $this->path( $name ) ) ) {
				file_put_contents( $this->path( $name ), $holds ); // phpcs:ignore WordPress.WP.AlternativeFunctions
			}
		}
	}
}
