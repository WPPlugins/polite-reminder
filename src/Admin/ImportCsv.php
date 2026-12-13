<?php
/**
 * What Tools › Import › CSV files does before a check: take a file in, say
 * which column is which, take a file away.
 *
 * @package PoliteReminder
 */

declare( strict_types=1 );

namespace PoliteReminder\Admin;

use PoliteReminder\Admin\Screen\Tools;
use PoliteReminder\Admin\View\CsvImportPage;
use PoliteReminder\Import\Csv\Fields;
use PoliteReminder\Import\Csv\Staged;
use PoliteReminder\Import\Run;
use PoliteReminder\Import\Sources\Csv;

defined( 'ABSPATH' ) || exit;

/**
 * Three forms, each an ordinary post that comes back to the page. From the
 * check onwards a CSV import is any other import (ImportActions): the files
 * are only where its records are read from.
 *
 * Anything that changes what the files say — a file in, a file out, a
 * column matched — forgets the last check, which was of what they said
 * before.
 */
final class ImportCsv {

	public const UPLOAD = 'polite_reminder_import_csv_upload';
	public const REMOVE = 'polite_reminder_import_csv_remove';
	public const MATCH  = 'polite_reminder_import_csv_match';

	/** The source's key, for addresses. */
	public const SOURCE = 'csv';

	public static function register(): void {
		add_action( 'admin_post_' . self::UPLOAD, [ self::class, 'handle_upload' ] );
		add_action( 'admin_post_' . self::REMOVE, [ self::class, 'handle_remove' ] );
		add_action( 'admin_post_' . self::MATCH, [ self::class, 'handle_match' ] );
	}

	/** The files' page, or one file's matching. */
	public static function url( string $match = '' ): string {
		$args = [ 'source' => self::SOURCE ];

		if ( '' !== $match ) {
			$args['match'] = $match;
		}

		return add_query_arg( $args, Tools::url( 'import' ) );
	}

	/** The kind whose matching the request asks for, when its file is there. */
	public static function matching_kind(): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- which page to draw.
		$kind = isset( $_GET['match'] ) ? sanitize_key( wp_unslash( $_GET['match'] ) ) : '';

		return '' !== $kind && null !== ( new Staged() )->get( $kind ) ? $kind : '';
	}

	/* -----------------------------------------------------------------------
	 * Drawing
	 * -------------------------------------------------------------------- */

	/** The four files, and Check. */
	public static function files(): void {
		$staged = new Staged();
		$files  = [];
		$ready  = false;

		foreach ( Fields::KINDS as $kind ) {
			$entry = $staged->get( $kind );

			if ( null === $entry ) {
				$files[ $kind ] = null;

				continue;
			}

			$files[ $kind ] = [
				'name'    => $entry['name'],
				'rows'    => $entry['rows'],
				'matched' => count( $entry['map'] ),
				'columns' => count( $entry['headers'] ),
				'missing' => Fields::missing( $kind, $entry['map'] ),
				'match'   => self::url( $kind ),
			];

			$ready = true;
		}

		foreach ( $files as $file ) {
			$ready = $ready && ( null === $file || [] === $file['missing'] );
		}

		CsvImportPage::files(
			$files,
			$ready,
			[
				'upload' => self::hidden( self::UPLOAD ),
				'remove' => self::hidden( self::REMOVE ),
			],
			self::said()
		);
	}

	/** One file's matching. */
	public static function matching( string $kind ): void {
		$staged = new Staged();
		$entry  = $staged->get( $kind );
		$file   = $staged->file( $kind );

		if ( null === $entry || null === $file ) {
			self::files();

			return;
		}

		$first = [];

		foreach ( $file->read() as $row ) {
			$first = $row['cells'];

			break;
		}

		CsvImportPage::matching( $kind, $entry['name'], $entry['headers'], $first, $entry['map'], $entry['dates'], self::hidden( self::MATCH ) );
	}

	private static function hidden( string $action ): string {
		return sprintf( '<input type="hidden" name="action" value="%s" />', esc_attr( $action ) ) . wp_nonce_field( $action, '_wpnonce', true, false );
	}

	/* -----------------------------------------------------------------------
	 * The forms
	 * -------------------------------------------------------------------- */

	public static function handle_upload(): void {
		$kind = self::asked( self::UPLOAD );
		$file = $_FILES['file'] ?? null; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.NonceVerification.Missing -- checked in asked(), and read a field at a time below.
		$code = is_array( $file ) ? (int) ( $file['error'] ?? UPLOAD_ERR_NO_FILE ) : UPLOAD_ERR_NO_FILE;
		$name = is_array( $file ) ? sanitize_file_name( (string) ( $file['name'] ?? '' ) ) : '';
		$from = is_array( $file ) ? (string) ( $file['tmp_name'] ?? '' ) : '';

		if ( UPLOAD_ERR_INI_SIZE === $code || UPLOAD_ERR_FORM_SIZE === $code ) {
			self::back( __( 'The file is larger than this site accepts.', 'polite-reminder' ) );
		}

		if ( UPLOAD_ERR_OK !== $code || ! is_uploaded_file( $from ) ) {
			self::back( __( 'The file could not be uploaded.', 'polite-reminder' ) );
		}

		if ( ! function_exists( 'wp_handle_upload' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}

		/*
		 * Out of the server's own folder for uploads first: it is not always
		 * one a file can be moved from. Into the temp folder under a
		 * wp_tempnam() name, not the media library: it is read once and
		 * deleted. Size is left to the checks above; WordPress checks the
		 * type, against the spreadsheet text formats only.
		 */
		$to_temp = static function ( array $uploads ): array {
			$uploads['path']   = untrailingslashit( get_temp_dir() );
			$uploads['subdir'] = '';
			$uploads['error']  = false;

			return $uploads;
		};

		add_filter( 'upload_dir', $to_temp );

		$moved = wp_handle_upload(
			$file,
			[
				'test_form'                => false,
				'test_size'                => false,
				'mimes'                    => [
					'csv' => 'text/csv',
					'tsv' => 'text/tab-separated-values',
					'txt' => 'text/plain',
				],
				'unique_filename_callback' => static fn ( string $dir, string $base ): string => basename( wp_tempnam( $base, trailingslashit( $dir ) ) ),
			]
		);

		remove_filter( 'upload_dir', $to_temp );

		$held = is_array( $moved ) && empty( $moved['error'] ) ? (string) ( $moved['file'] ?? '' ) : '';

		if ( '' === $held || ! is_file( $held ) ) {
			self::back( __( 'The file could not be uploaded.', 'polite-reminder' ) );
		}

		$said = self::take( $kind, $held, $name );

		if ( is_file( $held ) ) {
			unlink( $held ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		}

		if ( '' !== $said ) {
			self::back( $said );
		}

		// Straight to its matching: the guess is the first thing to look at.
		wp_safe_redirect( self::url( $kind ) );
		exit;
	}

	/**
	 * Take a file in as a kind's.
	 *
	 * @return string '' when it was taken; otherwise why it was not.
	 */
	public static function take( string $kind, string $path, string $name, ?Staged $staged = null ): string {
		if ( ! in_array( strtolower( (string) pathinfo( $name, PATHINFO_EXTENSION ) ), [ 'csv', 'txt', 'tsv' ], true ) ) {
			return __( 'The file is not a CSV file. A spreadsheet has to be saved as CSV first.', 'polite-reminder' );
		}

		$said = ( $staged ?? new Staged() )->put( $kind, $path, $name );

		if ( '' === $said ) {
			self::changed();
		}

		return $said;
	}

	public static function handle_remove(): void {
		$kind = self::asked( self::REMOVE );

		( new Staged() )->remove( $kind );

		self::changed();
		self::back();
	}

	public static function handle_match(): void {
		$kind = self::asked( self::MATCH );
		$map  = [];

		// Read against the kind's own fields, never by walking what was posted.
		foreach ( array_keys( Fields::of( $kind ) ) as $field ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- checked in asked().
			$column = isset( $_POST['map'][ $field ] ) ? sanitize_text_field( wp_unslash( $_POST['map'][ $field ] ) ) : '';

			if ( '' !== $column && ctype_digit( $column ) ) {
				$map[ $field ] = (int) $column;
			}
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- checked in asked().
		( new Staged() )->match( $kind, $map, isset( $_POST['dates'] ) ? sanitize_key( wp_unslash( $_POST['dates'] ) ) : '' );

		self::changed();
		self::back();
	}

	/** Who is asking, that they may, and for which kind of file. Ends the request when any of it is wrong. */
	private static function asked( string $action ): string {
		if ( ! current_user_can( Menu::CAPABILITY ) ) {
			wp_die( esc_html__( 'Not allowed.', 'polite-reminder' ), '', [ 'response' => 403 ] );
		}

		check_admin_referer( $action );

		$kind = isset( $_POST['kind'] ) ? sanitize_key( wp_unslash( $_POST['kind'] ) ) : '';

		if ( ! in_array( $kind, Fields::KINDS, true ) ) {
			wp_die( esc_html__( 'There is no such file.', 'polite-reminder' ), '', [ 'response' => 400 ] );
		}

		return $kind;
	}

	/** The last check was of what the files said before. */
	private static function changed(): void {
		( new Run( new Csv(), Run::CHECK ) )->forget();
	}

	/**
	 * Back to the files, saying why a file was not taken if one was not.
	 *
	 * @return never
	 */
	private static function back( string $error = '' ): void {
		if ( '' !== $error ) {
			set_transient( 'polite_reminder_import_csv_said_' . get_current_user_id(), $error, MINUTE_IN_SECONDS );
		}

		wp_safe_redirect( self::url() );
		exit;
	}

	/** Why the last file was not taken, said once. */
	private static function said(): string {
		$name = 'polite_reminder_import_csv_said_' . get_current_user_id();
		$said = get_transient( $name );

		if ( false !== $said ) {
			delete_transient( $name );
		}

		return is_string( $said ) ? $said : '';
	}
}
