<?php
/**
 * Tools › Delete Data.
 *
 * @package PoliteReminder
 */

declare( strict_types=1 );

namespace PoliteReminder\Admin\View;

use PoliteReminder\Admin\Ui;
use PoliteReminder\Support\Words;
use PoliteReminder\Support\Html;

defined( 'ABSPATH' ) || exit;

/**
 * Markup only, as the Import page's is. Three panels: the records, the
 * records and the settings, and what happens when the plugin is deleted.
 *
 * What a panel deletes is said as Export says what it holds — a row a kind
 * and its count — so nothing on the page has to explain itself in a
 * paragraph. Each ends with the button that asks, and Export at the far
 * end for a copy first.
 *
 * The asking is a dialog (the owner's call, 17 Nov 2026, over a box to type
 * in on the page): the browser's own <dialog>, so the keyboard is held in
 * it, Escape closes it and the page behind is dimmed without any of that
 * being written here. It opens on a warning, in red, of what is about to be
 * deleted. The word is typed inside it and its button stays shut
 * until the word is right (assets/js/delete-data.js); the server asks for
 * the word again. Without a script the button that opens it does nothing,
 * and nothing can be deleted.
 */
final class DeleteDataPage {

	/**
	 * @param array<int, array{label: string, count: string}>  $rows      What is deleted.
	 * @param string                                          $word      What is typed to confirm.
	 * @param array<int, array{label: string, holds: string}> $all       What "everything" is.
	 * @param bool                                            $on_delete Whether deleting the plugin deletes its data.
	 * @param string                                          $export    Where Export is.
	 * @param array{delete: string, setting: string}          $fields    The hidden fields of each form: its action and its nonce.
	 * @param array{tone: string, text: string}|null          $notice    What the last press did, or null.
	 */
	public static function draw( array $rows, string $word, array $all, bool $on_delete, string $export, array $fields, ?array $notice = null ): void {
		if ( null !== $notice ) {
			printf(
				'<div class="notice notice-%1$s inline pr-import-notice"%2$s><p>%3$s</p></div>',
				esc_attr( $notice['tone'] ),
				'error' === $notice['tone'] ? ' role="alert"' : '',
				esc_html( $notice['text'] )
			);
		}

		Ui::panel(
			__( 'Delete all records', 'polite-reminder' ),
			static function () use ( $rows, $export ): void {
				echo '<table class="pr-support-table pr-export-table pr-delete-table"><tbody>';

				foreach ( $rows as $row ) {
					printf( '<tr><th scope="row">%1$s</th><td>%2$s</td></tr>', esc_html( $row['label'] ), esc_html( $row['count'] ) );
				}

				echo '</tbody></table>';

				self::acts( 'records', __( 'Delete all records', 'polite-reminder' ), $export );
			},
			'pr-delete-records'
		);

		Ui::panel(
			__( 'Delete everything', 'polite-reminder' ),
			static function () use ( $all, $export ): void {
				echo '<table class="pr-support-table pr-export-table pr-delete-table"><tbody>';

				foreach ( $all as $row ) {
					printf( '<tr><th scope="row">%1$s</th><td>%2$s</td></tr>', esc_html( $row['label'] ), esc_html( $row['holds'] ) );
				}

				echo '</tbody></table>';

				self::acts( 'everything', __( 'Delete everything', 'polite-reminder' ), $export );
			},
			'pr-delete-everything'
		);

		Ui::panel(
			__( 'When the plugin is deleted', 'polite-reminder' ),
			static function () use ( $on_delete, $fields ): void {
				printf( '<form method="post" action="%s" class="pr-delete-row">', esc_url( admin_url( 'admin-post.php' ) ) );
				echo wp_kses( $fields['setting'], Html::allowed() );
				printf(
					'<label class="pr-check"><input type="checkbox" name="delete_on_uninstall" value="1"%1$s /> %2$s</label>',
					checked( $on_delete, true, false ),
					esc_html__( 'Delete all data', 'polite-reminder' )
				);
				printf( '<button type="submit" class="button">%s</button>', esc_html__( 'Save', 'polite-reminder' ) );
				echo '</form>';
			},
			'pr-delete-uninstall'
		);

		// After the panels, not in them: a panel's last child loses its bottom margin, and a dialog is centred by its margins.
		// What a business calls them, as everywhere else: a site that sends quotations is warned about its quotations.
		$estimate = Words::lower();
		$invoice  = Words::in_sentence( Words::invoice() );

		self::dialog(
			'records',
			__( 'Delete all records', 'polite-reminder' ),
			$word,
			$fields['delete'],
			sprintf(
				/* translators: 1: what an estimate is called, 2: what an invoice is called; both lower case. */
				__( 'Every client, %1$s, %2$s and payment on this site will be permanently deleted, with their history. Numbering will start again at 1.', 'polite-reminder' ),
				$estimate,
				$invoice
			)
		);
		self::dialog(
			'everything',
			__( 'Delete everything', 'polite-reminder' ),
			$word,
			$fields['delete'],
			sprintf(
				/* translators: 1: what an estimate is called, 2: what an invoice is called; both lower case. */
				__( 'Every client, %1$s, %2$s and payment on this site will be permanently deleted, with their history, along with every Polite Reminder setting.', 'polite-reminder' ),
				$estimate,
				$invoice
			)
		);
	}

	/** The button that opens the question, and at the far end the way to a copy first. */
	private static function acts( string $what, string $button, string $export ): void {
		printf(
			'<div class="pr-delete-acts"><button type="button" class="button pr-button-danger" data-pr-dialog="pr-dialog-%1$s">%2$s</button>'
			. '<a class="button pr-delete-export" href="%3$s">%4$s</a></div>',
			esc_attr( $what ),
			esc_html( $button ),
			esc_url( $export ),
			esc_html__( 'Export', 'polite-reminder' )
		);
	}

	/**
	 * The question, asked in a dialog of the browser's own: it holds the
	 * keyboard, closes on Escape and dims the page without any of that being
	 * written here. The word is typed inside it, and its button stays shut
	 * until the word is right.
	 */
	private static function dialog( string $what, string $title, string $word, string $fields, string $warning ): void {
		printf(
			'<dialog class="pr-dialog" id="pr-dialog-%1$s" aria-labelledby="pr-dialog-%1$s-title"><form method="post" action="%2$s">',
			esc_attr( $what ),
			esc_url( admin_url( 'admin-post.php' ) )
		);

		echo wp_kses( $fields, Html::allowed() );
		printf( '<input type="hidden" name="what" value="%s" />', esc_attr( $what ) );

		printf( '<h2 class="pr-dialog-title" id="pr-dialog-%1$s-title">%2$s</h2>', esc_attr( $what ), esc_html( $title ) );

		echo '<div class="pr-dialog-body">';

		// Said first and in red (the owner's call, 17 Nov 2026: a stern warning that data is removed, in place of a sentence about numbering).
		printf(
			'<p class="pr-dialog-warning"><strong>%1$s</strong> %2$s</p>',
			esc_html__( 'This cannot be undone.', 'polite-reminder' ),
			esc_html( $warning )
		);

		printf(
			'<label for="pr-confirm-%1$s">%2$s</label><input type="text" id="pr-confirm-%1$s" name="confirm" autocomplete="off" spellcheck="false" data-pr-word="%3$s" />',
			esc_attr( $what ),
			/* translators: %s: the word to type, in capitals. */
			esc_html( sprintf( __( 'Type %s to confirm', 'polite-reminder' ), $word ) ),
			esc_attr( $word )
		);

		echo '</div><div class="pr-dialog-acts">';
		printf( '<button type="submit" class="button" formmethod="dialog" formnovalidate>%s</button>', esc_html__( 'Cancel', 'polite-reminder' ) );
		printf( '<button type="submit" class="button pr-button-danger" disabled>%s</button>', esc_html( $title ) );
		echo '</div></form></dialog>';
	}
}
