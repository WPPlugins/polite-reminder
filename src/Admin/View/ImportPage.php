<?php
/**
 * Tools › Import, a stage at a time.
 *
 * @package PoliteReminder
 */

declare( strict_types=1 );

namespace PoliteReminder\Admin\View;

use PoliteReminder\Admin\Ui;
use PoliteReminder\Import\Importer;
use PoliteReminder\Import\Reason;
use PoliteReminder\Import\Run;
use PoliteReminder\Support\Export;

defined( 'ABSPATH' ) || exit;

/**
 * Markup only: each stage is drawn from what it is handed, so the page, the
 * answer to a request and the preview all draw the same thing.
 *
 * Nothing here is new to look at. Choosing a source is Export's table (a
 * name, a count, a button); the figures are the dashboard's; the report is
 * the support report's rows; and an import under way is Getting started's
 * progress bar over its list of steps.
 *
 * A button that does something says what in `data-pr-import`; the script
 * (assets/js/import.js) asks for it and puts the answer in the page's box.
 */
final class ImportPage {

	/**
	 * Where records can come from.
	 *
	 * @param array<int, array{label: string, url: string, counts: array<string, int>, imported: string, said?: string, does?: string}> $sources
	 *        `imported` is the day the source was last imported from, or '' when it has not been. `said` and
	 *        `does` are what the row says and what its button is called, for a source that is not records
	 *        found on the site: files, which have to be chosen first.
	 */
	public static function start( array $sources ): void {
		Ui::panel(
			__( 'Import', 'polite-reminder' ),
			static function () use ( $sources ): void {
				echo '<table class="pr-support-table pr-export-table"><tbody>';

				foreach ( $sources as $source ) {
					$found = array_sum( $source['counts'] ) > 0;
					$said  = $found ? self::counted( $source['counts'] ) : __( 'No records on this site', 'polite-reminder' );
					$does  = $found ? __( 'Check', 'polite-reminder' ) : '';
					$said  = $source['said'] ?? $said;
					$does  = $source['does'] ?? $does;

					if ( '' !== $source['imported'] ) {
						/* translators: %s: a date. */
						$said = sprintf( __( 'Imported on %s', 'polite-reminder' ), $source['imported'] );
						$does = __( 'View', 'polite-reminder' );
					}

					printf(
						'<tr><th scope="row">%1$s</th><td>%2$s</td><td class="pr-export-act">%3$s</td></tr>',
						esc_html( $source['label'] ),
						esc_html( $said ),
						'' === $does ? '' : sprintf( '<a class="button" href="%1$s">%2$s</a>', esc_url( $source['url'] ), esc_html( $does ) )
					);
				}

				echo '</tbody></table>';
			},
			'pr-import-sources'
		);
	}

	/**
	 * What a check found, before anything is written.
	 *
	 * @param array<string, int>                                                                       $figures By kind: how many will be imported.
	 * @param array<int, array{title: string, rows: array<int, array{label: string, count: int}>}> $report
	 * @param string                                                                                   $file    Where the report downloads from, or '' when it says nothing.
	 * @param string                                                                                   $back    Where the files are, for a source that is files: the way back to change them. Or ''.
	 */
	public static function checked( array $figures, array $report, string $file, string $back = '' ): void {
		self::figures( $figures );
		self::report( $report );

		echo '<p class="pr-import-acts">';

		if ( array_sum( $figures ) > 0 ) {
			printf( '<button type="button" class="button button-primary" data-pr-import="import">%s</button>', esc_html__( 'Import', 'polite-reminder' ) );
		}

		self::download( $file );

		if ( '' !== $back ) {
			printf( '<a class="button" href="%1$s">%2$s</a>', esc_url( $back ), esc_html__( 'Back to files', 'polite-reminder' ) );
		}

		if ( array_sum( $figures ) > 0 ) {
			printf( '<span class="pr-import-note">%s</span>', esc_html__( 'No email is sent to clients.', 'polite-reminder' ) );
		}

		echo '</p>';
	}

	/**
	 * A check, an import or an undo under way.
	 *
	 * @param string                                                        $title Checking, Importing, or Undoing the import.
	 * @param array<int, array{label: string, note: string, state: string}> $steps state: done, now or ''.
	 * @param string                                                        $note  Said beside the bar, or ''.
	 */
	public static function running( string $title, array $steps, int $done, int $total, string $note = '' ): void {
		Ui::panel(
			$title,
			static function () use ( $steps, $done, $total, $note ): void {
				printf(
					'<div class="pr-progress"><span class="pr-progress-text">%1$s</span>'
					. '<span class="pr-progress-bar" role="progressbar" aria-valuemin="0" aria-valuemax="%2$d" aria-valuenow="%3$d"><span style="width:%4$s%%"></span></span>%5$s</div>',
					esc_html(
						sprintf(
							/* translators: 1: records done so far, 2: records in all. */
							__( '%1$s of %2$s records', 'polite-reminder' ),
							number_format_i18n( $done ),
							number_format_i18n( $total )
						)
					),
					(int) $total,
					(int) $done,
					esc_attr( (string) ( $total > 0 ? min( 100, round( $done / $total * 100, 1 ) ) : 0 ) ),
					'' === $note ? '' : '<span class="pr-import-note">' . esc_html( $note ) . '</span>'
				);

				if ( [] === $steps ) {
					return;
				}

				echo '<ol class="pr-steps pr-import-steps">';

				foreach ( $steps as $step ) {
					printf(
						'<li class="pr-step%1$s"><span class="pr-step-mark" aria-hidden="true">%2$s</span>'
						. '<span class="pr-step-text"><span class="pr-step-head"><strong>%3$s</strong></span>'
						. '<span class="pr-step-note">%4$s</span></span></li>',
						'' === $step['state'] ? '' : ' is-' . esc_attr( $step['state'] ),
						'done' === $step['state'] ? '<span class="dashicons dashicons-yes"></span>' : '',
						esc_html( $step['label'] ),
						esc_html( $step['note'] )
					);
				}

				echo '</ol>';
			},
			'',
			'pr-import-running'
		);
	}

	/**
	 * What an import made.
	 *
	 * @param array<string, int>                                                                       $figures By kind: how many have been imported.
	 * @param array<int, array{title: string, rows: array<int, array{label: string, count: int}>}> $report
	 * @param string                                                                                   $file    Where the report downloads from, or ''.
	 * @param string                                                                                   $asks    What Undo asks before it does anything.
	 * @param string                                                                                   $also    Said after the notice's own sentence, or ''.
	 * @param bool                                                                                     $recheck Whether to offer a check for new records. Not for files: their own Check is under this.
	 * @param array<int, array{label: string, number: string, url: string}>                            $numbering The series the import carried on, each with the next number it will give and where that is changed.
	 */
	public static function done( string $label, array $figures, array $report, string $when, string $file, string $asks, string $also = '', bool $recheck = true, array $numbering = [] ): void {
		printf(
			'<div class="notice notice-success inline pr-import-notice"><p>%s</p></div>',
			esc_html(
				trim(
					sprintf(
						/* translators: 1: a product's name, 2: a date. */
						__( 'Imported from %1$s on %2$s.', 'polite-reminder' ),
						$label,
						$when
					) . ' ' . $also
				)
			)
		);

		self::figures( $figures );

		/*
		 * An import carries each numbering series on from where the other
		 * system had got to, which nobody asked for by name. So it is said,
		 * with the way to change it, before the first document is issued
		 * (the owner's call, 18 Nov 2026).
		 */
		if ( [] !== $numbering ) {
			Ui::panel(
				__( 'Numbering', 'polite-reminder' ),
				static function () use ( $numbering ): void {
					echo '<table class="pr-support-table pr-import-table pr-import-numbering"><tbody>';

					foreach ( $numbering as $series ) {
						printf(
							'<tr><th scope="row">%1$s</th><td>%2$s</td><td class="pr-import-change"><a href="%3$s">%4$s</a></td></tr>',
							esc_html( $series['label'] ),
							esc_html( $series['number'] ),
							esc_url( $series['url'] ),
							esc_html__( 'Change', 'polite-reminder' )
						);
					}

					echo '</tbody></table>';
				},
				'',
				'pr-import-numbering-panel'
			);
		}

		self::report( $report );

		echo '<p class="pr-import-acts">';
		self::download( $file );
		if ( $recheck ) {
			printf( '<button type="button" class="button" data-pr-import="check">%s</button>', esc_html__( 'Check for new records', 'polite-reminder' ) );
		}

		printf(
			'<button type="button" class="button-link pr-import-undo" data-pr-import="undo" data-pr-confirm="%1$s">%2$s</button>',
			esc_attr( $asks ),
			esc_html__( 'Undo import', 'polite-reminder' )
		);
		echo '</p>';
	}

	/**
	 * The steps of a run as the list under the bar says them.
	 *
	 * @param array<string, array{done: int, total: int, made: int, state: string}> $progress Run::progress().
	 * @return array<int, array{label: string, note: string, state: string}>
	 */
	public static function steps( array $progress, string $mode ): array {
		$steps = [];
		$check = Run::CHECK === $mode;

		foreach ( $progress as $kind => $at ) {
			if ( 'done' === $at['state'] ) {
				$note = $check
					/* translators: %s: a number of records. */
					? sprintf( __( '%s checked', 'polite-reminder' ), number_format_i18n( $at['done'] ) )
					/* translators: %s: a number of records. */
					: sprintf( __( '%s imported', 'polite-reminder' ), number_format_i18n( $at['made'] ) );
			} elseif ( 'now' === $at['state'] ) {
				/* translators: 1: records done so far, 2: records in all. */
				$note = sprintf( __( '%1$s of %2$s', 'polite-reminder' ), number_format_i18n( $at['done'] ), number_format_i18n( $at['total'] ) );
			} else {
				$note = $check
					/* translators: %s: a number of records. */
					? sprintf( __( '%s to check', 'polite-reminder' ), number_format_i18n( $at['total'] ) )
					/* translators: %s: a number of records. */
					: sprintf( __( '%s to import', 'polite-reminder' ), number_format_i18n( $at['total'] ) );
			}

			$steps[] = [
				'label' => Export::label( (string) $kind ),
				'note'  => $note,
				'state' => $at['state'],
			];
		}

		return $steps;
	}

	/**
	 * A run's reasons as the report's two sections.
	 *
	 * @param array<string, array<string, int>> $reasons Run::reasons(): reason => phase => count.
	 * @param int                               $already How many records were found already here.
	 * @param string                            $label   The source's name.
	 * @return array<int, array{title: string, rows: array<int, array{label: string, count: int}>}>
	 */
	public static function sections( array $reasons, int $already, string $label ): array {
		$left = [];

		// The trash is said a kind at a time: an estimate in it and an invoice in it are different things to have left.
		foreach ( (array) ( $reasons[ Reason::TRASH ] ?? [] ) as $phase => $count ) {
			$left[] = [
				/* translators: %s: a kind of record, plural, e.g. "Invoices". */
				'label' => sprintf( __( '%s in the trash', 'polite-reminder' ), Export::label( Importer::SETTLE === $phase ? Importer::INVOICES : (string) $phase ) ),
				'count' => (int) $count,
			];
		}

		$says = [
			Reason::NOT_COUNTED => __( 'Payments that were not completed', 'polite-reminder' ),
			Reason::NO_DOCUMENT => __( 'Payments for an invoice that is not imported', 'polite-reminder' ),
			Reason::UNREADABLE  => __( 'Payments with an amount that could not be read', 'polite-reminder' ),
			Reason::FAILED      => __( 'Records that could not be saved', 'polite-reminder' ),
			Reason::LEFT_OUT    => __( 'Other records', 'polite-reminder' ),
			Reason::NO_CLIENT   => __( 'Documents with no client, imported under "Client not known"', 'polite-reminder' ),
			/* translators: %s: a product's name. */
			Reason::TOTAL       => sprintf( __( 'Documents whose total differs from the total in %s', 'polite-reminder' ), $label ),
			Reason::SETTLED     => __( 'Invoices marked as paid with a balance, settled with a payment for the balance', 'polite-reminder' ),
			Reason::NO_LINES    => __( 'Invoices marked as paid with no line items, given one line for the amount paid', 'polite-reminder' ),
			Reason::OVERPAID    => __( 'Documents with more paid than their total, imported as they were', 'polite-reminder' ),
		];

		$rows = static function ( array $codes ) use ( $reasons, $says ): array {
			$rows = [];

			foreach ( $codes as $code ) {
				$count = array_sum( (array) ( $reasons[ $code ] ?? [] ) );

				if ( $count > 0 && isset( $says[ $code ] ) ) {
					$rows[] = [
						'label' => $says[ $code ],
						'count' => (int) $count,
					];
				}
			}

			return $rows;
		};

		$left = array_merge( $left, $rows( array_diff( Reason::NOT_IMPORTED, [ Reason::TRASH ] ) ) );

		if ( $already > 0 ) {
			$left[] = [
				'label' => __( 'Already imported', 'polite-reminder' ),
				'count' => $already,
			];
		}

		return [
			[
				'title' => __( 'Not imported', 'polite-reminder' ),
				'rows'  => $left,
			],
			[
				'title' => __( 'Imported with a change', 'polite-reminder' ),
				'rows'  => $rows( Reason::CHANGED ),
			],
		];
	}

	private static function download( string $file ): void {
		if ( '' !== $file ) {
			printf( '<a class="button" href="%1$s">%2$s</a>', esc_url( $file ), esc_html__( 'Download report', 'polite-reminder' ) );
		}
	}

	/**
	 * A figure a kind of record, as the dashboard and a client's page draw theirs.
	 *
	 * @param array<string, int> $rows
	 */
	private static function figures( array $rows ): void {
		$stats = [];

		foreach ( $rows as $kind => $count ) {
			$stats[] = [
				'label' => Export::label( (string) $kind ),
				'value' => number_format_i18n( $count ),
			];
		}

		Ui::stats( $stats );
	}

	/**
	 * What was left out, and what was changed on the way, counted. Every
	 * record behind a count is in the report's file.
	 *
	 * Sections under a heading each, as the support report is.
	 *
	 * @param array<int, array{title: string, rows: array<int, array{label: string, count: int}>}> $report
	 */
	private static function report( array $report ): void {
		$report = array_filter( $report, static fn( array $section ): bool => [] !== $section['rows'] );

		if ( [] === $report ) {
			return;
		}

		Ui::panel(
			__( 'Report', 'polite-reminder' ),
			static function () use ( $report ): void {
				foreach ( $report as $section ) {
					printf( '<div class="pr-support-section"><h3>%s</h3>', esc_html( $section['title'] ) );
					echo '<table class="pr-support-table pr-import-table"><tbody>';

					foreach ( $section['rows'] as $row ) {
						printf(
							'<tr><th scope="row">%1$s</th><td>%2$s</td></tr>',
							esc_html( $row['label'] ),
							esc_html( number_format_i18n( $row['count'] ) )
						);
					}

					echo '</tbody></table></div>';
				}
			},
			'',
			'pr-import-report'
		);
	}

	/**
	 * "520 clients · 6,218 estimates · …", leaving out what there is none of.
	 *
	 * @param array<string, int> $counts
	 */
	private static function counted( array $counts ): string {
		$parts = [];

		foreach ( $counts as $kind => $count ) {
			if ( $count <= 0 ) {
				continue;
			}

			// One of a thing is not "1 clients".
			$said = match ( (string) $kind ) {
				/* translators: %s: a number of clients. */
				'clients'   => _n( '%s client', '%s clients', $count, 'polite-reminder' ),
				'estimates' => '%s ' . ( 1 === $count ? \PoliteReminder\Support\Words::lower() : \PoliteReminder\Support\Words::lower_plural() ),
				/* translators: %s: a number of invoices. */
				'invoices'  => _n( '%s invoice', '%s invoices', $count, 'polite-reminder' ),
				/* translators: %s: a number of payments. */
				'payments'  => _n( '%s payment', '%s payments', $count, 'polite-reminder' ),
				default     => '%s ' . mb_strtolower( Export::label( (string) $kind ) ),
			};

			$parts[] = sprintf( $said, number_format_i18n( $count ) );
		}

		return implode( ' · ', $parts );
	}
}
