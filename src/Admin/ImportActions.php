<?php
/**
 * What Tools › Import does: a step of a check, an import or an undo, and
 * the report as a file.
 *
 * @package PoliteReminder
 */

declare( strict_types=1 );

namespace PoliteReminder\Admin;

use PoliteReminder\Admin\Screen\Tools;
use PoliteReminder\Admin\View\ImportPage;
use PoliteReminder\Domain\DocumentType;
use PoliteReminder\Import\Importer;
use PoliteReminder\Import\Map;
use PoliteReminder\Import\Registry;
use PoliteReminder\Import\Run;
use PoliteReminder\Import\Source;
use PoliteReminder\Import\Sources\Csv;
use PoliteReminder\Support\Export;
use PoliteReminder\Support\Numbering;
use PoliteReminder\Support\Words;

defined( 'ABSPATH' ) || exit;

/**
 * The page is one box. Every request here answers with what the box should
 * now hold and whether to ask again, so the script that drives it knows
 * nothing about importing: it asks, puts the answer in the box, and asks
 * again while it is told there is more.
 *
 * A request does a couple of seconds' work (Run::step()). One that dies is
 * asked again and carries on where the last one that finished left off.
 */
final class ImportActions {

	/** The AJAX action: a step of whatever `does` names. */
	public const ACTION = 'polite_reminder_import';

	/** The admin-post action that sends the report. */
	public const REPORT = 'polite_reminder_import_report';

	public const NONCE = 'polite_reminder_import';

	private const CHECK  = 'check';
	private const IMPORT = 'import';
	private const UNDO   = 'undo';

	public static function register(): void {
		add_action( 'wp_ajax_' . self::ACTION, [ self::class, 'handle' ] );
		add_action( 'admin_post_' . self::REPORT, [ self::class, 'report' ] );
	}

	public static function handle(): void {
		if ( ! current_user_can( Menu::CAPABILITY ) ) {
			wp_send_json_error( [ 'message' => __( 'Not allowed.', 'polite-reminder' ) ], 403 );
		}

		check_ajax_referer( self::NONCE );

		$source = Registry::find( isset( $_POST['source'] ) ? sanitize_key( wp_unslash( $_POST['source'] ) ) : '' );
		$does   = isset( $_POST['does'] ) ? sanitize_key( wp_unslash( $_POST['does'] ) ) : '';
		$fresh  = ! empty( $_POST['fresh'] );

		if ( null === $source || ! in_array( $does, [ self::CHECK, self::IMPORT, self::UNDO ], true ) ) {
			wp_send_json_error( [ 'message' => __( 'There is no such import.', 'polite-reminder' ) ], 400 );
		}

		try {
			$answer = self::UNDO === $does ? self::undo( $source, $fresh ) : self::step( $source, $does, $fresh );
		} catch ( \Throwable $failed ) {
			// For the support report, which lists what the error log says about the plugin. The page says only that it stopped.
			error_log( 'Polite Reminder import (' . $does . '): ' . $failed->getMessage() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log

			wp_send_json_error( [ 'message' => '' ], 500 );
		}

		wp_send_json_success( $answer );
	}

	/**
	 * Some more of a check or an import.
	 *
	 * @return array{html: string, more: bool, redirect: string}
	 */
	private static function step( Source $source, string $mode, bool $fresh ): array {
		$run = new Run( $source, $mode );

		if ( $fresh ) {
			$run->start();
		}

		$state = $run->step();
		$more  = 0 === (int) $state['finished'];

		ob_start();

		if ( $more ) {
			self::running( $run, $mode );
		} elseif ( Run::IMPORT === $mode ) {
			self::done( $source );
		} elseif ( 0 === array_sum( $run->figures() ) && array_sum( ( new Importer( $source ) )->made() ) > 0 ) {
			// A check after an import that finds nothing new has nothing to offer: back to what was imported, saying so.
			self::done( $source, __( 'No new records were found.', 'polite-reminder' ) );
		} else {
			self::checked( $source, $run );
		}

		return [
			'html'     => (string) ob_get_clean(),
			'more'     => $more,
			'redirect' => '',
		];
	}

	/**
	 * Some more of an undo. When there is nothing left to take back the
	 * answer is where to go: the list, saying it is done.
	 *
	 * @return array{html: string, more: bool, redirect: string}
	 */
	private static function undo( Source $source, bool $fresh ): array {
		$name = 'polite_reminder_import_undo_' . sanitize_key( $source->key() );
		$kept = $fresh ? false : get_transient( $name );

		if ( ! is_array( $kept ) ) {
			$kept = [
				'total'        => array_sum( ( new Map( $source->key() ) )->counts() ),
				'gone'         => 0,
				'kept_clients' => 0,
			];
		}

		$step = ( new Importer( $source ) )->undo_step();

		$kept['kept_clients'] += $step['kept_clients'];
		$kept['gone']          = max( 0, (int) $kept['total'] - array_sum( ( new Map( $source->key() ) )->counts() ) );

		set_transient( $name, $kept, HOUR_IN_SECONDS );

		if ( $step['done'] ) {
			$import = new Run( $source, Run::IMPORT );

			$import->restore_numbering();

			// What the runs said was about records that are no longer here.
			$import->forget();
			( new Run( $source, Run::CHECK ) )->forget();

			return [
				'html'     => '',
				'more'     => false,
				'redirect' => add_query_arg( 'undone', $source->key(), Tools::url( 'import' ) ),
			];
		}

		ob_start();
		ImportPage::running( __( 'Undoing the import', 'polite-reminder' ), [], (int) $kept['gone'], (int) $kept['total'] );

		return [
			'html'     => (string) ob_get_clean(),
			'more'     => true,
			'redirect' => '',
		];
	}

	/**
	 * What the list says once an undo has finished, or '' when none has.
	 * Read once: the count of clients kept is said the one time.
	 */
	public static function undone( Source $source ): string {
		$name = 'polite_reminder_import_undo_' . sanitize_key( $source->key() );
		$kept = get_transient( $name );

		delete_transient( $name );

		/* translators: %s: a product's name. */
		$said = sprintf( __( 'The import from %s was undone.', 'polite-reminder' ), $source->label() );

		if ( is_array( $kept ) && (int) ( $kept['kept_clients'] ?? 0 ) > 0 ) {
			$said .= ' ' . sprintf(
				/* translators: %s: a number of clients. */
				_n( '%s client was kept: documents have been raised for them since.', '%s clients were kept: documents have been raised for them since.', (int) $kept['kept_clients'], 'polite-reminder' ),
				number_format_i18n( (int) $kept['kept_clients'] )
			);
		}

		return $said;
	}

	/* -----------------------------------------------------------------------
	 * The stages, drawn from what is stored
	 * -------------------------------------------------------------------- */

	/** A check about to begin: every kind still to do. The page draws this and the script starts the check. */
	public static function waiting( Source $source ): void {
		$progress = [];

		foreach ( $source->counts() as $kind => $count ) {
			$progress[ $kind ] = [
				'done'  => 0,
				'total' => (int) $count,
				'made'  => 0,
				'state' => [] === $progress ? 'now' : '',
			];
		}

		ImportPage::running( __( 'Checking', 'polite-reminder' ), ImportPage::steps( $progress, Run::CHECK ), 0, array_sum( $source->counts() ) );
	}

	private static function running( Run $run, string $mode ): void {
		$progress = $run->progress();

		ImportPage::running(
			Run::CHECK === $mode ? __( 'Checking', 'polite-reminder' ) : __( 'Importing', 'polite-reminder' ),
			ImportPage::steps( $progress, $mode ),
			array_sum( array_column( $progress, 'done' ) ),
			array_sum( array_column( $progress, 'total' ) ),
			Run::CHECK === $mode ? '' : __( 'Keep this page open until the import finishes.', 'polite-reminder' )
		);
	}

	private static function checked( Source $source, Run $run ): void {
		ImportPage::checked(
			$run->figures(),
			ImportPage::sections( $run->reasons(), $run->already(), $source->label() ),
			self::file( $source, $run, Run::CHECK ),
			$source instanceof Csv ? ImportCsv::url() : ''
		);
	}

	/** An import that stopped before it finished, as the page says it when a request fails: it carries on from where it got to. */
	public static function halted(): void {
		printf(
			'<div class="notice notice-error inline pr-import-notice" role="alert"><p>%1$s</p></div><p class="pr-import-acts"><button type="button" class="button button-primary" data-pr-import="%2$s" data-pr-resume="1">%3$s</button></p>',
			esc_html__( 'The import stopped before it finished.', 'polite-reminder' ),
			esc_attr( self::IMPORT ),
			esc_html__( 'Continue', 'polite-reminder' )
		);
	}

	/** What has been imported from a source, with what the last import said about it. */
	public static function done( Source $source, string $also = '' ): void {
		$run   = new Run( $source, Run::IMPORT );
		$state = $run->state();
		$when  = ( new Map( $source->key() ) )->latest();

		ImportPage::done(
			$source->label(),
			( new Importer( $source ) )->made(),
			null === $state ? [] : ImportPage::sections( $run->reasons(), $run->already(), $source->label() ),
			\PoliteReminder\Support\Dates::written( $when ?? (string) wp_date( 'Y-m-d' ) ),
			self::file( $source, $run, Run::IMPORT ),
			/* translators: %s: a product's name. */
			sprintf( __( 'Undo the import from %s? The clients, documents and payments it created are deleted.', 'polite-reminder' ), $source->label() ),
			$also,
			! $source instanceof Csv,
			self::numbering( $state )
		);

		// Files are imported a few at a time: the place to choose the next ones is under what the last ones made.
		if ( $source instanceof Csv ) {
			ImportCsv::files();
		}
	}

	/**
	 * The numbering series the last import moved, each with the next number
	 * it will give — as it stands now, which is further on if something has
	 * been issued since — and the Settings page that changes it.
	 *
	 * @param array<string, mixed>|null $state The import run's state.
	 * @return array<int, array{label: string, number: string, url: string}>
	 */
	private static function numbering( ?array $state ): array {
		$before = $state['numbering_before'] ?? null;
		$after  = $state['numbering_after'] ?? null;

		if ( ! is_array( $before ) || ! is_array( $after ) ) {
			return [];
		}

		$series = [
			DocumentType::ESTIMATE => [
				/* translators: %s: what an estimate is called, lower case. */
				'label'   => sprintf( __( 'Next %s number', 'polite-reminder' ), Words::lower() ),
				'section' => 'estimates',
			],
			DocumentType::INVOICE  => [
				/* translators: %s: what an invoice is called, lower case. */
				'label'   => sprintf( __( 'Next %s number', 'polite-reminder' ), Words::in_sentence( Words::invoice() ) ),
				'section' => 'invoices',
			],
		];

		$rows = [];

		foreach ( $series as $type => $about ) {
			if ( (int) ( $after[ $type ] ?? 0 ) > (int) ( $before[ $type ] ?? 0 ) ) {
				$rows[] = [
					'label'  => $about['label'],
					'number' => Numbering::peek( $type ),
					'url'    => add_query_arg(
						[
							'page'    => Menu::SLUG . '-settings',
							'section' => $about['section'],
						],
						admin_url( 'admin.php' )
					),
				];
			}
		}

		return $rows;
	}

	/** Where a run's report downloads from, or '' when it had nothing to say about any record. */
	private static function file( Source $source, Run $run, string $mode ): string {
		if ( (int) ( $run->state()['chunks'] ?? 0 ) < 1 ) {
			return '';
		}

		return wp_nonce_url(
			add_query_arg(
				[
					'action' => self::REPORT,
					'source' => $source->key(),
					'mode'   => $mode,
				],
				admin_url( 'admin-post.php' )
			),
			self::REPORT
		);
	}

	/* -----------------------------------------------------------------------
	 * The report, as a file
	 * -------------------------------------------------------------------- */

	/** Every record a run had something to say about: what it is, its id where it came from, and what was said. */
	public static function report(): void {
		if ( ! current_user_can( Menu::CAPABILITY ) ) {
			wp_die( esc_html__( 'Not allowed.', 'polite-reminder' ), '', [ 'response' => 403 ] );
		}

		check_admin_referer( self::REPORT );

		$source = Registry::find( isset( $_GET['source'] ) ? sanitize_key( wp_unslash( $_GET['source'] ) ) : '' );
		$mode   = isset( $_GET['mode'] ) && Run::IMPORT === sanitize_key( wp_unslash( $_GET['mode'] ) ) ? Run::IMPORT : Run::CHECK;

		if ( null === $source ) {
			wp_die( esc_html__( 'There is no such import.', 'polite-reminder' ), '', [ 'response' => 404 ] );
		}

		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="' . sanitize_file_name( 'polite-reminder-import-' . $source->key() . '-' . wp_date( 'Y-m-d' ) . '.csv' ) . '"' );
		header( 'X-Content-Type-Options: nosniff' );

		$out = fopen( 'php://output', 'wb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen

		if ( false !== $out ) {
			self::write( $source, new Run( $source, $mode ), $out );
			fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		}

		exit;
	}

	/**
	 * @param resource $out
	 */
	public static function write( Source $source, Run $run, $out ): void {
		// As an export begins, and for the same reason: Excel reads a file without it as the local code page.
		fwrite( $out, "\xEF\xBB\xBF" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite

		Export::row(
			$out,
			[
				__( 'Record', 'polite-reminder' ),
				/* translators: %s: a product's name. */
				sprintf( __( 'ID in %s', 'polite-reminder' ), $source->label() ),
				__( 'Note', 'polite-reminder' ),
			]
		);

		foreach ( $run->problems() as $problem ) {
			// The last pass reads the invoices again, so what it says is about an invoice.
			$kind = Importer::SETTLE === $problem['kind'] ? Importer::INVOICES : (string) $problem['kind'];

			Export::row( $out, [ Export::label( $kind ), (string) $problem['source_id'], (string) $problem['message'] ] );
		}
	}
}
