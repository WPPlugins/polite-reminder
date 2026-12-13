<?php
/**
 * Shared admin markup.
 *
 * @package PoliteReminder
 */

declare( strict_types=1 );

namespace PoliteReminder\Admin;

use PoliteReminder\Support\Html;

defined( 'ABSPATH' ) || exit;

/**
 * Small pieces of chrome used by more than one screen.
 */
final class Ui {

	/**
	 * A panel, using core's own markup so it inherits admin styling.
	 *
	 * Given an id it becomes collapsible through core's postbox script, which
	 * also remembers the closed state per user. That needs the id: WordPress
	 * stores which boxes are shut by id in user meta.
	 */
	/**
	 * What core needs on the page for the dragging to work and to be kept.
	 *
	 * The two nonces are what admin-ajax checks when the order and the closed
	 * states are posted; without them the drag works and nothing is remembered,
	 * which is worse than not being able to drag at all.
	 */
	public static function sortable_support( string $screen ): void {
		/*
		 * Once per screen, however many times it is asked for.
		 *
		 * Two Screen\Documents exist — one for estimates, one for invoices —
		 * and both hook current_screen, so both prepare the editing screen and
		 * both asked for this. add_postbox_toggles binds the click handler, and
		 * bound twice it toggled a box shut and straight back open: the boxes
		 * looked like they had simply stopped collapsing.
		 */
		static $done = [];

		if ( isset( $done[ $screen ] ) ) {
			return;
		}

		$done[ $screen ] = true;

		wp_enqueue_script( 'postbox' );

		/*
		 * Ignore a stored order for a context this screen does not have.
		 *
		 * do_meta_boxes() takes the saved order and moves every box it names
		 * into the context it was saved under — so an order left behind by a
		 * container that has since been renamed moves all of them somewhere
		 * nothing renders, and the screen comes up empty. That is what a
		 * leftover `pr` key did here after the container became
		 * `normal-sortables`.
		 *
		 * Filtered on read rather than deleted, because the stale value is in
		 * every affected person's user meta and this fixes all of them without
		 * a migration that would have to guess who.
		 */
		add_filter(
			'get_user_option_meta-box-order_' . $screen,
			static function ( $order ) {
				if ( ! is_array( $order ) ) {
					return $order;
				}

				return array_intersect_key(
					$order,
					[
						'normal'   => true,
						'side'     => true,
						'advanced' => true,
					]
				);
			}
		);

		/*
		 * Printed in the footer rather than here.
		 *
		 * This is called while the boxes are being registered, which on a
		 * document is current_screen — and that runs before the admin header,
		 * so printing anything at all meant WordPress could no longer send its
		 * headers and every editing screen opened with a warning above the
		 * title. The nonces are read by postbox.js out of the document when it
		 * posts, so anywhere on the page will do.
		 */
		add_action(
			'admin_footer',
			static function (): void {
				wp_nonce_field( 'meta-box-order', 'meta-box-order-nonce', false );
				wp_nonce_field( 'closedpostboxes', 'closedpostboxesnonce', false );
			}
		);

		wp_add_inline_script(
			'postbox',
			sprintf(
				'jQuery(function(){ if (window.postboxes) { postboxes.add_postbox_toggles(%s); } });',
				wp_json_encode( $screen )
			)
		);
	}

	/**
	 * Whether panel() is being drawn inside something that is already a panel.
	 *
	 * @var bool
	 */
	private static bool $inside = false;

	/**
	 * Draw panels without their wrapper, because a box is already around them.
	 *
	 * A meta box supplies its own postbox and header, so a panel drawn inside
	 * one would be a box in a box — the arrangement the line editor was taken
	 * away from. This lets the existing panel methods be reused as meta box
	 * callbacks untouched, rather than every one of them being split into a
	 * body and a wrapper by hand.
	 *
	 * The flag is restored however the callback ends, so a panel that throws
	 * cannot leave every later one on the page missing its frame.
	 */
	public static function inside( callable $render ): void {
		$was          = self::$inside;
		self::$inside = true;

		try {
			$render();
		} finally {
			self::$inside = $was;
		}
	}

	public static function panel( string $title, callable $body, string $id = '', string $class = '' ): void {
		if ( self::$inside ) {
			$body();

			return;
		}

		printf(
			'<div class="postbox%s"%s>',
			'' === $class ? '' : ' ' . esc_attr( $class ),
			'' === $id ? '' : ' id="' . esc_attr( $id ) . '"'
		);

		if ( '' !== $title ) {
			echo '<div class="postbox-header">';
			printf( '<h2 class="hndle">%s</h2>', esc_html( $title ) );

			if ( '' !== $id ) {
				echo '<div class="handle-actions hide-if-no-js">';
				printf(
					'<button type="button" class="handlediv" aria-expanded="true">'
					. '<span class="screen-reader-text">%s</span>'
					. '<span class="toggle-indicator" aria-hidden="true"></span></button>',
					esc_html(
						sprintf(
							/* translators: %s: section title. */
							__( 'Toggle panel: %s', 'polite-reminder' ),
							$title
						)
					)
				);
				echo '</div>';
			}

			echo '</div>';
		}

		echo '<div class="inside">';
		$body();
		echo '</div></div>';
	}

	/**
	 * A row of headline figures.
	 *
	 * @param array<int, array{label: string, value: string, note?: string, tone?: string}> $stats
	 */
	public static function stats( array $stats ): void {
		// Counted, so a row that does not fit splits evenly rather than leaving one underneath (D24).
		printf( '<div class="pr-stats-box"><div class="pr-stats pr-stats-n%d">', count( $stats ) );

		foreach ( $stats as $stat ) {
			/*
			 * A card is a link when there is somewhere to go. Anybody reading
			 * "£48,312 overdue" wants to know which invoices, and the answer is
			 * a list this plugin already has — making them click through a menu
			 * to reach it is asking them to know where it lives.
			 */
			$classes = 'pr-stat' . ( isset( $stat['tone'] ) ? ' pr-stat-' . $stat['tone'] : '' );

			if ( isset( $stat['href'] ) ) {
				printf(
					'<a class="%1$s pr-stat-link" href="%2$s"%3$s>',
					esc_attr( $classes ),
					esc_url( (string) $stat['href'] ),
					// Somewhere outside the admin, such as a client's area, opens beside it.
					empty( $stat['new_tab'] ) ? '' : ' target="_blank" rel="noopener"'
				);
			} else {
				printf( '<div class="%s">', esc_attr( $classes ) );
			}

			printf(
				'<span class="pr-stat-value">%1$s</span><span class="pr-stat-label">%2$s</span>%3$s%4$s',
				esc_html( $stat['value'] ),
				esc_html( $stat['label'] ),
				isset( $stat['note'] )
					? '<span class="pr-stat-note">' . esc_html( $stat['note'] ) . '</span>'
					: '',
				/*
				 * The comparison, where there is one to make. A number on its
				 * own says very little: eighty thousand invoiced is good news
				 * or bad depending entirely on what the year before came to.
				 */
				isset( $stat['trend'] )
					? sprintf(
						'<span class="pr-stat-trend pr-trend-%1$s">%2$s</span>',
						esc_attr( $stat['trend']['tone'] ?? 'flat' ),
						esc_html( $stat['trend']['text'] )
					)
					: ''
			);

			echo isset( $stat['href'] ) ? '</a>' : '</div>';
		}

		echo '</div></div>';
	}

	/**
	 * A read-only label and value pair.
	 */
	public static function detail( string $label, ?string $value, bool $allow_html = false ): void {
		$value = null === $value ? '' : trim( $value );

		printf(
			'<div class="pr-detail"><span class="pr-detail-label">%s</span><span class="pr-detail-value">%s</span></div>',
			esc_html( $label ),
			'' === $value
				? '<span class="pr-muted">' . esc_html__( 'Not set', 'polite-reminder' ) . '</span>'
				: ( $allow_html ? wp_kses_post( $value ) : esc_html( $value ) )
		);
	}

	/**
	 * A label above a control, as one cell of a grid that wraps.
	 *
	 * Stacked label-left rows down a panel spend the whole width of a wide
	 * screen on four fields and a lot of nothing. These flow across it instead
	 * and wrap when they run out, which is what a screenful of small facts
	 * wants to be.
	 */
	public static function field( string $label, string $control, string $for = '', string $class = '' ): void {
		printf(
			'<div class="pr-detail-field%1$s"><span class="pr-field-label">%2$s</span>%3$s</div>',
			'' === $class ? '' : ' ' . esc_attr( $class ),
			'' === $for
				? esc_html( $label )
				: sprintf( '<label for="%s">%s</label>', esc_attr( $for ), esc_html( $label ) ),
			wp_kses( $control, Html::allowed() )
		);
	}

	/**
	 * A read-only fact, in the same column shape as a field.
	 */

	public static function fact( string $label, string $value ): void {
		printf(
			'<div class="pr-detail-field"><span class="pr-field-label">%s</span>'
			. '<span class="pr-fact-value">%s</span></div>',
			esc_html( $label ),
			esc_html( $value )
		);
	}

	/**
	 * An empty state for a table that will fill in later.
	 *
	 * The owl is optional and used sparingly — one per screen at most. Every
	 * quiet panel wearing the mascot is a screen full of owls, and a mascot
	 * repeated stops being a character and becomes wallpaper.
	 *
	 * @param string $owl    A file in assets/, such as owl-happy.svg, or nothing.
	 * @param string $button What the way to start is called, or nothing.
	 * @param string $url    Where it goes.
	 */
	public static function empty_state( string $message, string $owl = '', string $button = '', string $url = '' ): void {
		if ( '' !== $owl ) {
			printf(
				'<div class="pr-empty-owl"><img src="%s" alt="" width="96" height="96" loading="lazy" />',
				esc_url( plugins_url( 'assets/' . $owl, \PoliteReminder\PLUGIN_FILE ) )
			);
		}

		printf( '<p class="pr-empty">%s</p>', esc_html( $message ) );

		if ( '' !== $button && '' !== $url ) {
			printf( '<p class="pr-empty-start"><a class="button button-primary" href="%1$s">%2$s</a></p>', esc_url( $url ), esc_html( $button ) );
		}

		if ( '' !== $owl ) {
			echo '</div>';
		}
	}
}
