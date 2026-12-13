<?php
/**
 * The figures, on WordPress's own dashboard.
 *
 * @package PoliteReminder
 */

declare( strict_types=1 );

namespace PoliteReminder\Admin;

use PoliteReminder\Admin\Screen\Dashboard;

defined( 'ABSPATH' ) || exit;

/**
 * One widget on the site's dashboard: the four figures and the three most
 * overdue invoices, with a way through to the plugin's own dashboard.
 *
 * Not the charts or the lists. The dashboard's columns are a third of the
 * screen and shared with everything else on the site; what is worth seeing
 * there without going looking is whether anything is late and what is
 * coming in. Everyone who can see invoices gets it; WordPress's Screen
 * Options hides or moves it like any other widget.
 */
final class DashboardWidget {

	public const ID = 'polite_reminder_dashboard';

	public function register(): void {
		add_action( 'wp_dashboard_setup', [ $this, 'add' ] );
	}

	public function add(): void {
		if ( ! current_user_can( Menu::CAPABILITY ) ) {
			return;
		}

		wp_add_dashboard_widget( self::ID, __( 'Polite Reminder', 'polite-reminder' ), [ $this, 'render' ] );

		/*
		 * First in the column rather than under Activity, where a new widget
		 * lands. Only the default order: somebody who has dragged the boxes
		 * about has an order saved, and WordPress applies that over this.
		 */
		global $wp_meta_boxes;

		$column = $wp_meta_boxes['dashboard']['normal']['core'] ?? [];

		if ( isset( $column[ self::ID ] ) ) {
			$wp_meta_boxes['dashboard']['normal']['core'] = [ self::ID => $column[ self::ID ] ] + $column; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		}

		wp_add_inline_style( 'dashboard', self::css() );
	}

	public function render(): void {
		( new Dashboard() )->widget();
	}

	/**
	 * The rules the widget draws with, and nothing else.
	 *
	 * Taken from the plugin's own stylesheet and scoped to the widget. That
	 * sheet also styles core's .postbox and list tables for the plugin's
	 * screens, which on the site dashboard would restyle every other widget.
	 */
	public static function css(): string {
		$sheet = Styles::sheet();
		$scope = '#' . self::ID;
		$out   = '';

		// The palette, on the widget rather than on :root.
		if ( 1 === preg_match( '/:root\s*\{(.*?)\n\s*\}/s', $sheet, $root ) ) {
			$out .= $scope . ' {' . $root[1] . "\n}\n";
		}

		preg_match_all( '/(?<=\n)\s*(\.pr-(?:stat|chase|overdue)[^{]*)\{([^}]*)\}/', $sheet, $rules, PREG_SET_ORDER );

		foreach ( $rules as [ , $selectors, $body ] ) {
			$scoped = array_map(
				static fn( string $one ): string => $scope . ' ' . trim( $one ),
				explode( ',', $selectors )
			);

			$out .= implode( ', ', $scoped ) . ' {' . $body . "}\n";
		}

		return $out . $scope . ' .pr-stats { grid-template-columns: repeat( 2, minmax( 0, 1fr ) ); gap: 10px; }'
			. $scope . ' .pr-stats-box { margin: 0 0 14px; }'
			. $scope . ' .pr-stat-value { font-size: 19px; }'
			. $scope . ' .pr-widget-heading { margin: 0 0 2px; font-size: 13px; font-weight: 600; }'
			. $scope . ' .pr-widget-foot { margin: 12px -12px -12px; padding: 10px 12px; border-top: 1px solid #f0f0f1; }';
	}
}
