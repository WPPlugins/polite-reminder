<?php
/**
 * Tools › Import › CSV files: the files, and matching a file's columns.
 *
 * @package PoliteReminder
 */

declare( strict_types=1 );

namespace PoliteReminder\Admin\View;

use PoliteReminder\Admin\Ui;
use PoliteReminder\Import\Csv\Fields;
use PoliteReminder\Import\Csv\Values;
use PoliteReminder\Support\Export;
use PoliteReminder\Support\Html;

defined( 'ABSPATH' ) || exit;

/**
 * Markup only, as the Import page's is (the owner saw both and approved
 * them on 17 Nov 2026).
 *
 * **The files** are Export's rows once more: a kind, what is known of its
 * file, and what can be done with it. Choosing a file uploads it at once
 * and opens its matching, because the guess at its columns is the one thing
 * that has to be looked at before anything else.
 *
 * **The matching** lists this plugin's fields, each with the file's columns
 * to choose from and what the chosen column holds on the file's first row.
 * Fields first, not columns first: a field that must have a column is in
 * front of whoever is matching whether the guess found it or not. It is a
 * long page, so its Save is in the heading bar, where Settings' is
 * (Tools::render() draws it; the button names this form).
 */
final class CsvImportPage {

	/** The id of the matching's form, which the Save in the heading bar submits. */
	public const FORM = 'pr-csv-match';

	/**
	 * The four files: which are chosen, and what is known of each.
	 *
	 * @param array<string, array{name: string, rows: int, matched: int, columns: int, missing: list<string>, match: string}|null> $files
	 *        By kind; null where no file is chosen. `match` is where its matching is.
	 * @param bool                                   $ready  Whether there is anything to check, with nothing required left unmatched.
	 * @param array{upload: string, remove: string} $fields The hidden fields of each form: its action and its nonce.
	 * @param string                                 $error  Why the last file was not taken, or ''.
	 */
	public static function files( array $files, bool $ready, array $fields, string $error = '' ): void {
		if ( '' !== $error ) {
			printf( '<div class="notice notice-error inline pr-import-notice" role="alert"><p>%s</p></div>', esc_html( $error ) );
		}

		Ui::panel(
			__( 'Files', 'polite-reminder' ),
			static function () use ( $files, $fields ): void {
				echo '<table class="pr-support-table pr-export-table pr-csv-files"><tbody>';

				foreach ( $files as $kind => $file ) {
					printf( '<tr><th scope="row">%s</th>', esc_html( Export::label( (string) $kind ) ) );

					$form = sprintf(
						'<form method="post" action="%1$s"%2$s>%3$s<input type="hidden" name="kind" value="%4$s" />',
						esc_url( admin_url( 'admin-post.php' ) ),
						null === $file ? ' enctype="multipart/form-data"' : '',
						null === $file ? $fields['upload'] : $fields['remove'],
						esc_attr( (string) $kind )
					);

					if ( null === $file ) {
						// The input is there and out of sight: its label is the button, and choosing a file sends the form.
						printf(
							'<td class="pr-csv-none">%1$s</td><td class="pr-export-act">%2$s'
							. '<input type="file" class="pr-csv-input" id="pr-csv-file-%3$s" name="file" accept=".csv,.txt,.tsv,text/csv,text/plain" data-pr-upload />'
							. '<label for="pr-csv-file-%3$s" class="button">%4$s</label></form></td></tr>',
							esc_html__( 'No file', 'polite-reminder' ),
							wp_kses( $form, Html::allowed() ),
							esc_attr( (string) $kind ),
							esc_html__( 'Choose file', 'polite-reminder' )
						);

						continue;
					}

					$said = [] === $file['missing']
						? sprintf(
							/* translators: 1: columns matched, 2: columns in the file. */
							__( '%1$s of %2$s columns matched', 'polite-reminder' ),
							number_format_i18n( $file['matched'] ),
							number_format_i18n( $file['columns'] )
						)
						: sprintf(
							/* translators: %s: the name of a field, or several. */
							__( 'Not matched: %s', 'polite-reminder' ),
							implode( ', ', $file['missing'] )
						);

					printf(
						'<td><span class="pr-csv-name">%1$s</span> · %2$s · <span class="%3$s">%4$s</span></td>'
						. '<td class="pr-export-act"><a class="button" href="%5$s">%6$s</a> %7$s<button type="submit" class="button">%8$s</button></form></td></tr>',
						esc_html( $file['name'] ),
						/* translators: %s: a number of rows. */
						esc_html( sprintf( _n( '%s row', '%s rows', $file['rows'], 'polite-reminder' ), number_format_i18n( $file['rows'] ) ) ),
						[] === $file['missing'] ? 'pr-csv-matched' : 'pr-csv-missing',
						esc_html( $said ),
						esc_url( $file['match'] ),
						esc_html__( 'Match columns', 'polite-reminder' ),
						wp_kses( $form, Html::allowed() ),
						esc_html__( 'Remove', 'polite-reminder' )
					);
				}

				echo '</tbody></table>';
			},
			'',
			'pr-csv-panel'
		);

		echo '<p class="pr-import-acts">';
		printf( '<button type="button" class="button button-primary" data-pr-import="check"%1$s>%2$s</button>', $ready ? '' : ' disabled', esc_html__( 'Check', 'polite-reminder' ) );
		echo '</p>';
	}

	/**
	 * One file's columns, matched to fields.
	 *
	 * @param string             $name    What the file was called when it was uploaded.
	 * @param list<string>       $headers The file's column headings.
	 * @param list<string>       $first   Its first row, for showing what a column holds.
	 * @param array<string, int> $map     Field => column.
	 * @param string             $dates   Values::DAY_FIRST or MONTH_FIRST.
	 * @param string             $fields  The form's hidden fields: its action and its nonce.
	 */
	public static function matching( string $kind, string $name, array $headers, array $first, array $map, string $dates, string $fields ): void {
		printf(
			'<form method="post" action="%1$s" id="%2$s" data-pr-first="%3$s">%4$s<input type="hidden" name="kind" value="%5$s" />',
			esc_url( admin_url( 'admin-post.php' ) ),
			esc_attr( self::FORM ),
			esc_attr( (string) wp_json_encode( $first ) ),
			wp_kses( $fields, Html::allowed() ),
			esc_attr( $kind )
		);

		Ui::panel(
			/* translators: 1: a kind of record, e.g. Invoices; 2: a file's name. */
			sprintf( __( '%1$s: %2$s', 'polite-reminder' ), Export::label( $kind ), $name ),
			static function () use ( $kind, $headers, $first, $map, $dates ): void {
				$group = '';

				foreach ( Fields::of( $kind ) as $field => $about ) {
					if ( $about['group'] !== $group ) {
						if ( '' !== $group ) {
							echo '</tbody></table></div>';
						}

						$group = $about['group'];

						printf( '<div class="pr-support-section"><h3>%s</h3><table class="pr-support-table pr-csv-match"><tbody>', esc_html( $group ) );
					}

					$column = $map[ $field ] ?? null;

					printf(
						'<tr><th scope="row"><label for="pr-csv-%1$s">%2$s</label>%3$s</th><td class="pr-csv-pick"><select id="pr-csv-%1$s" name="map[%1$s]">',
						esc_attr( $field ),
						esc_html( $about['label'] ),
						$about['required'] ? ' <span class="pr-csv-required">' . esc_html__( 'Required', 'polite-reminder' ) . '</span>' : ''
					);

					printf( '<option value="">%s</option>', esc_html__( 'Not in this file', 'polite-reminder' ) );

					foreach ( $headers as $index => $heading ) {
						printf( '<option value="%1$d"%2$s>%3$s</option>', (int) $index, selected( $column, $index, false ), esc_html( $heading ) );
					}

					printf( '</select></td><td class="pr-csv-sample">%s</td></tr>', esc_html( null === $column ? '' : ( $first[ $column ] ?? '' ) ) );
				}

				echo '</tbody></table></div>';

				printf(
					'<div class="pr-support-section"><h3>%1$s</h3><table class="pr-support-table pr-csv-match"><tbody><tr><th scope="row"><label for="pr-csv-dates">%2$s</label></th>'
					. '<td class="pr-csv-pick"><select id="pr-csv-dates" name="dates"><option value="%3$s"%4$s>%5$s</option><option value="%6$s"%7$s>%8$s</option></select></td><td class="pr-csv-sample"></td></tr></tbody></table></div>',
					esc_html__( 'Dates', 'polite-reminder' ),
					esc_html__( 'Written as', 'polite-reminder' ),
					esc_attr( Values::DAY_FIRST ),
					selected( $dates, Values::DAY_FIRST, false ),
					esc_html__( 'Day / Month / Year', 'polite-reminder' ),
					esc_attr( Values::MONTH_FIRST ),
					selected( $dates, Values::MONTH_FIRST, false ),
					esc_html__( 'Month / Day / Year', 'polite-reminder' )
				);
			},
			'',
			'pr-csv-panel'
		);

		echo '</form>';
	}
}
