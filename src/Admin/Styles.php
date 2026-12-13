<?php
/**
 * Admin styling for every Polite Reminder screen.
 *
 * @package PoliteReminder
 */

declare( strict_types=1 );

namespace PoliteReminder\Admin;

use PoliteReminder\Domain\DocumentType;

defined( 'ABSPATH' ) || exit;

/**
 * One stylesheet for the whole plugin.
 *
 * It used to hang off the clients screen, which was fine while that was the
 * only screen. The moment there was a second one, the panels on it fell back
 * to core defaults and looked like a different product — so the chrome lives
 * here and loads wherever the plugin does.
 *
 * Inline rather than a file: it is small, it changes with the markup it styles,
 * and a separate request to fetch a few kilobytes on an admin page nobody
 * caches is a poor trade.
 */
final class Styles {

	public function register(): void {
		add_action( 'admin_enqueue_scripts', [ $this, 'enqueue' ] );
		add_filter( 'admin_body_class', [ $this, 'body_class' ] );
	}

	/**
	 * Whether the screen being drawn is one of ours.
	 */
	private function is_our_screen(): bool {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- deciding whether to load an asset.
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';

		return '' !== $page && str_starts_with( $page, Menu::SLUG );
	}

	/**
	 * Whether this is a screen that renders a document as a document.
	 *
	 * Both kinds, because both draw the same sheet with the same stylesheet.
	 * This matched the estimates page alone, so invoices came up as unstyled
	 * markup — the editor is the document, and without document.css it is a
	 * heading and a list of fields down the left of the screen.
	 */
	private function is_document_form(): bool {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- deciding what to load, not acting.
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- deciding what to load, not acting.
		$action = isset( $_GET['action'] ) ? sanitize_key( wp_unslash( $_GET['action'] ) ) : '';

		/*
		 * The form and the list share a page slug, so the slug alone does not
		 * answer this — and answering it wrong loads the document's
		 * stylesheet over the list, where its box-sizing rule changes how the
		 * list's own headings are measured. That is how the two list screens
		 * came to lay their headings out differently.
		 */
		if ( 'edit' !== $action && 'new' !== $action ) {
			return false;
		}

		foreach ( [ DocumentType::ESTIMATE, DocumentType::INVOICE ] as $type ) {
			if ( Kind::of( $type )->page === $page ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * The chosen template's class on the body, on the screen that draws a
	 * document. The template rules in the document's stylesheet are keyed
	 * to it, so the editor takes the template's layout the same way the
	 * client's page does.
	 */
	public function body_class( string $classes ): string {
		// Only for somebody who may use the plugin's screens.
		if ( ! current_user_can( Menu::CAPABILITY ) ) {
			return $classes;
		}

		if ( ! $this->is_our_screen() ) {
			return $classes;
		}

		// What every rule in the sheet that names WordPress's own furniture is scoped to.
		$classes .= ' polite-reminder-admin';

		if ( $this->is_document_form() ) {
			$classes .= ' pr-t-' . \PoliteReminder\Support\Settings::document_template();
		}

		return $classes;
	}

	public function enqueue(): void {
		// Only for somebody who may use the plugin's screens.
		if ( ! current_user_can( Menu::CAPABILITY ) ) {
			return;
		}

		if ( ! $this->is_our_screen() ) {
			return;
		}

		/*
		 * Core's postbox script gives the panels their collapse toggles and
		 * remembers which are shut, per user, in closedpostboxes user meta —
		 * so a section you close stays closed next visit.
		 */
		wp_enqueue_script( 'postbox' );

		wp_enqueue_script(
			'polite-reminder-chart-tips',
			plugins_url( 'assets/js/chart-tips.js', \PoliteReminder\PLUGIN_FILE ),
			[],
			(string) filemtime( plugin_dir_path( \PoliteReminder\PLUGIN_FILE ) . 'assets/js/chart-tips.js' ),
			true
		);

		/*
		 * The document's own stylesheet, on the screen that now draws a
		 * document. Its tokens are namespaced --doc-*, so it sits alongside
		 * the admin palette rather than arguing with it.
		 */
		if ( $this->is_document_form() ) {
			/*
			 * On the client's page that sheet is the whole document's, and its
			 * one rule for every element is the page's own. Here it is kept to
			 * this screen's content, so the admin menu and the toolbar are not
			 * measured by it (:where() leaves the rule as weak as it was).
			 */
			wp_add_inline_style(
				'common',
				str_replace(
					'* { box-sizing: border-box; }',
					':where(.polite-reminder-admin #wpbody-content) * { box-sizing: border-box; }',
					( new \PoliteReminder\Front\View\DocumentPage() )->stylesheet()
				)
			);
		}

		wp_add_inline_style( 'common', self::sheet() );
	}

	/**
	 * The admin stylesheet.
	 *
	 * .form-table.pr-compact, not .pr-compact — forms.css sets
	 * .form-table th { padding: 20px 10px 20px 0 } and loads after
	 * common.css, so at equal specificity it wins on source order.
	 * Two classes beat one whatever the load order.
	 */
	public static function sheet(): string {
		static $compact = null;

		return $compact ??= \PoliteReminder\Support\Css::compact( self::written() );
	}

	/** The admin stylesheet as written, comments and all. */
	private static function written(): string {
		return <<<'CSS'
			:root {
				--pr-blue-bg: #f2f7fc; --pr-blue-edge: #2271b1; --pr-blue-chip: #dce9f6; --pr-blue-ink: #135e96;
				--pr-amber-bg: #fdf7f0; --pr-amber-edge: #b26200; --pr-amber-chip: #f7e7d3; --pr-amber-ink: #8a4b00;
				--pr-green-bg: #f2f9f3; --pr-green-edge: #007017; --pr-green-chip: #d7ead9; --pr-green-ink: #005c12;
				--pr-red-bg: #fcf0f0; --pr-red-edge: #b32d2e; --pr-red-ink: #8a1f20;
				--pr-grey-bg: #f6f7f7; --pr-grey-edge: #c3c4c7;
				--pr-purple-bg: #f7f4fb; --pr-purple-edge: #6d4aa8; --pr-purple-chip: #e8dff5; --pr-purple-ink: #55348a;
				--pr-teal-bg: #f0f8f8; --pr-teal-edge: #0e7c86; --pr-teal-chip: #d3ebed; --pr-teal-ink: #0a5c64;
			
				/*
				 * A palette of its own for the charts.
				 *
				 * The UI colours are made to carry meaning at a glance on a
				 * status pill or a field border, and used as a fill they are
				 * far too loud: a chart of twelve bars in #2271b1 next to
				 * #007017 is a page shouting at somebody reading figures. These
				 * are the same hues taken down to something a chart can be
				 * covered in, and they still separate from each other when the
				 * chart is small.
				 *
				 * The ink variants are for the few places a chart colour has to
				 * carry text — a value beside a bar — where the fill would fail
				 * against white.
				 *
				 * Amber, clay and rose are a scale rather than three colours,
				 * and they are spaced far enough apart to be told apart: the
				 * first pass had clay and rose within 1.17 of each other in
				 * relative luminance, which is two slices of a ring nobody can
				 * separate at the size a ring is drawn.
				 */
				--pr-chart-blue: #8badd4; --pr-chart-blue-ink: #4a739e;
				--pr-chart-green: #8cc0a3; --pr-chart-green-ink: #4f8368;
				--pr-chart-amber: #e8c68a; --pr-chart-amber-ink: #97701f;
				--pr-chart-clay: #d9926a; --pr-chart-clay-ink: #a1613f;
				--pr-chart-rose: #c07474; --pr-chart-rose-ink: #a05656;
				--pr-chart-slate: #b9c0c7; --pr-chart-slate-ink: #6b737b;

				--pr-blue-edge-soft: #c5dcf0;
				--pr-green-edge-soft: #bfd9c3;
				--pr-red-chip: #f7dddd;
				--pr-red-edge-soft: #eec6c6;
				--pr-purple-edge-soft: #d9cbee;
				/* Structure. Light values are the ones already in use. */
				--pr-surface: #fff; /* panels, cards, fields */
				--pr-surface-sunken: #f6f7f7; /* table heads, totals footer */
				--pr-surface-quiet: #fbfbfc; /* the quietest fill */
				--pr-surface-subtle: #f0f0f1; /* the page behind the panels */
				--pr-text: #1d2327; /* headings and figures */
				--pr-text-body: #50575e; /* body copy */
				--pr-chrome-text: #3c434a; /* what WordPress inherits into a screen */
				--pr-text-muted: #646970; /* captions and help */
				--pr-text-label: #787c82; /* field labels */
				--pr-text-faint: #8c8f94; /* de-emphasised */
				--pr-text-fainter: #a7aaad; /* placeholders, resting icons */
				--pr-line: #dcdcde; /* field borders */
				--pr-line-strong: #c3c4c7; /* rules that separate regions */
				--pr-line-soft: #e6e7e8; /* panel headers */
				--pr-line-card: #e0e0e2; /* the edge of a line section */
				--pr-line-faint: #f0f0f1; /* hairlines inside a panel */
				--pr-accent: #2271b1; /* focus, links */
				--pr-accent-ink: #135e96; /* text on an accent tint */
				--pr-accent-tint: #f0f6fc; /* hover on something interactive */
				--pr-danger: #b32d2e; /* destructive */
			}

			/* Panels span the screen; the fields inside them do not. */
			.pr-layout { display: grid; grid-template-columns: minmax(0, 1fr) 300px; gap: 16px;
				align-items: start; margin-top: 16px; }
			.pr-layout .postbox { margin-bottom: 14px; }
			.pr-main { min-width: 0; }
			@media screen and (max-width: 960px) { .pr-layout { grid-template-columns: 1fr; } }

			/*
			 * The client form is one column, full width.
			 *
			 * It had a sidebar of things you cannot edit, which made the form
			 * itself a narrow strip and put what a client owes at the top of a
			 * screen opened to change their address. The sections take the
			 * width they are given: these are labelled rows, and a row that
			 * runs the width of the screen is still a row.
			 */
			.pr-client-form .pr-layout { grid-template-columns: minmax(0, 1fr); }

			/*
			 * Save sits at the right, as it does on a document.
			 *
			 * There it is pushed across by the status control's margin. Neither
			 * of these screens has a status, so with nothing to push it the
			 * only button on the bar sat at the left, reading as the start of a
			 * row of things that were not coming.
			 */
			.pr-client-form .pr-nav-save input.button-primary,
			.pr-settings-form .pr-nav-save input.button-primary { margin-left: auto; }

			/*
			 * Written against a bare .postbox rather than a wrapper of ours.
			 * Every panel on these screens is core's box now, and there is no
			 * wrapper left to scope to. This stylesheet only loads on the
			 * clients pages, so a bare .postbox cannot reach anything else.
			 *
			 * The margin reset matters more than it looks. .hndle is an h2 and
			 * carries the browser default of 18.2px top and bottom, which
			 * turned a 49px title into an 87px header.
			 */
			/*
			 * The same two tones the client-facing document uses: the darker
			 * one on the headings, the lighter on what they head. It is the
			 * same document either side of the screen, so it should not be two
			 * pieces of design.
			 */
			:where(.polite-reminder-admin) .postbox-header { padding: 0 14px; background: var(--pr-surface-subtle);
				border-bottom: 1px solid var(--pr-line-soft); border-radius: 3px 3px 0 0; }
			:where(.polite-reminder-admin) .postbox .hndle { margin: 0; padding: 8px 0; border: 0; line-height: 1.4; }
			:where(.polite-reminder-admin) .postbox .inside { margin: 0; padding: 16px; }

			/*
			 * The panel's padding is the whole of the space at the bottom, so
			 * whatever ends the panel cannot add its own margin on top of it —
			 * a trailing paragraph put the Logo panel 5px out from every other
			 * one on the page.
			 */
			:where(.polite-reminder-admin) .postbox .inside > :last-child,
			:where(.polite-reminder-admin) .postbox .inside .description:last-child { margin-bottom: 0; }
			/* And the top, for the same reason: core gives a paragraph a 2px
			 * top margin, which put an opening line 18px down instead of 16. */
			:where(.polite-reminder-admin) .postbox .inside > :first-child,
			:where(.polite-reminder-admin) .postbox .inside > input[type="hidden"]:first-child + * { margin-top: 0; }
			/* A list of code chips opening a panel: the chip's own padding
			 * reaches 2px above its line, so the list starts 2px lower. */
			:where(.polite-reminder-admin) .postbox .inside > .pr-tokens:first-child { padding-top: 2px; }

			/*
			 * A textarea is inline by default, so the line box it sits on
			 * leaves room under it for descenders that a textarea does not
			 * have — 5px of it, which is enough to make a panel look like it
			 * is sitting high in its own box.
			 */
			.pr-settings .inside > textarea { display: block; margin: 0; }
			:where(.polite-reminder-admin) .postbox .handlediv .toggle-indicator:before { content: "\f142"; display: inline-block;
				font: normal 20px/1 dashicons; -webkit-font-smoothing: antialiased; text-decoration: none; }
			:where(.polite-reminder-admin) .postbox.closed .handlediv .toggle-indicator:before { content: "\f140"; }
			:where(.polite-reminder-admin) .postbox.closed .inside { display: none; }

			/*
			 * Not the move buttons. Core prints them with no filter to turn
			 * them off, so they come off here: two arrows on every header, on
			 * screens where the order of the panels is a preference somebody
			 * sets once and then never touches.
			 *
			 * They are the keyboard way to reorder, and dragging is now the
			 * only one. Screen Options still hides and shows every panel from
			 * the keyboard, which is the part that changes what you can see.
			 *
			 * Three classes deep, because the buttons are wrapped in a tooltip
			 * now and wp-tooltip.css loads after this does — at equal weight
			 * its .wp-tooltip .wp-tooltip__toggle simply came last and won.
			 */
			:where(.polite-reminder-admin) .postbox .handle-actions .handle-order-higher,
			:where(.polite-reminder-admin) .postbox .handle-actions .handle-order-lower { display: none; }

			.form-table.pr-compact { margin-top: 0; }
			.form-table.pr-compact th { padding: 9px 14px 9px 0; width: 140px; font-weight: 600;
				vertical-align: middle; font-size: 13px; }
			.form-table.pr-compact td { padding: 9px 0; }
			/*
			 * Capped, not stretched. An input the width of a monitor is hard to
			 * scan and gives no clue how much to type — a postcode field a foot
			 * wide reads as a mistake.
			 */
			.form-table.pr-compact input[type=text], .form-table.pr-compact input[type=email],
			.form-table.pr-compact input[type=url], .form-table.pr-compact input[type=tel],
			.form-table.pr-compact input[type=number], .form-table.pr-compact input[type=password],
			.form-table.pr-compact select { width: 100%; max-width: 26em; }
			/*
			 * A measure, not a width. The settings column is fluid and on a
			 * wide screen a line of this ran past eleven hundred pixels —
			 * about a hundred and eighty characters, where the eye loses the
			 * start of the next line somewhere in the middle of the last one.
			 * Stated in ch so it is the count that is fixed and not a pixel
			 * guess that only holds at one font size.
			 */
			.form-table.pr-compact .description { margin: 4px 0 0; font-size: 12px; }
			.form-table.pr-compact .pr-inline { display: flex; gap: 10px; flex-wrap: wrap; max-width: 34em; }
			.form-table.pr-compact .pr-inline span { flex: 1 1 8em; min-width: 0; }
			/*
			 * The label above its field rather than beside it.
			 *
			 * A label column only works while every row has a label. Four
			 * panels here have rows that do not — their heading is the label
			 * — and beside a column those rows either sat flush left, out of
			 * line with everything above them, or kept an empty gutter. Above
			 * the field there is nothing to leave empty: a row with no label
			 * is a field, and everything on the page starts at one left edge.
			 */
			/*
			 * margin: 0 as well as padding. Core gives a form-table cell a
			 * 9px bottom margin, meant for a row laid out sideways; stacked,
			 * it was a third of the gap between one field and the next label.
			 */
			.form-table.pr-stacked th, .form-table.pr-stacked td { display: block; width: auto; padding: 0; margin: 0; }
			.form-table.pr-stacked th { font-size: 13px; line-height: 1.4; }
			.form-table.pr-stacked td { padding-top: 4px; }
			.form-table.pr-stacked input { max-width: 100%; }

			/*
			 * The gap goes between rows and nowhere else.
			 *
			 * Every row used to carry its own top padding, with the first one
			 * overridden back to nearly nothing — so the space above a panel's
			 * content came from one rule and the space below it from another,
			 * and they did not agree: Validity had 8px above and 23px below.
			 * Now the panel's own padding is the whole of the margin, equal on
			 * every side, and a row only ever spaces itself from the row before
			 * it.
			 */
			.form-table.pr-stacked tr + tr > :first-child { padding-top: 18px; }
			.form-table.pr-stacked tr:last-child > td > :last-child { margin-bottom: 0; }
			#pr-history textarea { max-width: none; }

			.pr-people { max-width: none; margin-top: 4px; }
			.pr-people .widefat td, .pr-people .widefat th { vertical-align: top; }
			.pr-events-default { margin-bottom: 4px; }
			.pr-events-list { display: flex; flex-wrap: wrap; gap: 4px 14px; }
			.pr-events-list label { white-space: nowrap; }
			.pr-events label { display: inline-flex; align-items: center; gap: 4px; }

			/* Summary screen */
			.pr-subtitle { margin: 4px 0 14px; color: var(--pr-text-muted); font-size: 13px; }
			/*
			 * The figures belong on one line: the row is a sentence about the
			 * account, and one wrapped onto its own line below the others
			 * reads as a footnote to them. It was capped at 900px, which fits
			 * five — so the sixth sat alone underneath. No cap now; the wider
			 * the screen, the more certain they stay on one row.
			 */
			.pr-stats { display: grid; grid-template-columns: repeat(auto-fit, minmax(148px, 1fr));
				gap: 12px; margin: 0; }
			/*
			 * When they do not all fit, they split evenly (D24): seven as
			 * four and three, six as three and three, five as three and two,
			 * four as two and two — never one alone underneath. Each width is
			 * where that many 148px figures and their gaps stop fitting.
			 * Kept to one line each: the dashboard widget lifts any line
			 * starting with .pr-stat out of this sheet, and these belong
			 * inside their queries.
			 */
			.pr-stats-box { container-type: inline-size; margin: 0 0 16px; }
			@container ( max-width: 1107px ) { .pr-stats-n7 { grid-template-columns: repeat( 4, minmax( 0, 1fr ) ); } }
			@container ( max-width: 947px ) { .pr-stats-n6 { grid-template-columns: repeat( 3, minmax( 0, 1fr ) ); } }
			@container ( max-width: 787px ) { .pr-stats-n5 { grid-template-columns: repeat( 3, minmax( 0, 1fr ) ); } }
			@container ( max-width: 627px ) { .pr-stats-n4 { grid-template-columns: repeat( 2, minmax( 0, 1fr ) ); } }
			@container ( max-width: 627px ) { .pr-stats-n5, .pr-stats-n6, .pr-stats-n7 { grid-template-columns: repeat( auto-fit, minmax( 148px, 1fr ) ); } }
			/*
			 * The record is one column and takes the page. These are lists of
			 * documents and rows of people, and both use whatever width they
			 * are given — unlike a form, where a label at one edge and its
			 * field at the other is why the client form is capped.
			 */
			.pr-record .postbox { margin-bottom: 16px; }

			/*
			 * The dashboard: the figures, then the jobs and the activity side by
			 * side, then the year.
			 */
			.pr-dashboard .pr-stats-box { margin-top: 16px; margin-bottom: 20px; }
			.pr-dash-grid { display: grid; grid-template-columns: minmax( 0, 1.15fr ) minmax( 0, 1fr ); gap: 20px; align-items: start; }
			.pr-dash-grid .postbox { margin-bottom: 20px; }
			.pr-dash-attention .pr-chase + .pr-todo { margin-top: 14px; padding-top: 14px; border-top: 1px solid var(--pr-line); }
			.pr-dash-more { margin: 14px 0 0; }
			.pr-dash-charts { display: grid; grid-template-columns: repeat( 3, minmax( 0, 1fr ) ); gap: 20px; margin-bottom: 20px; }
			.pr-dash-charts .postbox { margin-bottom: 0; }
			.pr-dash-pie .pr-ring-wrap { flex-direction: column; gap: 18px; }
			/*
			 * 80% of the panel, but no more than 180px (D20): two to a row
			 * on a laptop, each ring grew to 400px and Needs attention sat
			 * a screen and a half down.
			 */
			.pr-dash-pie .pr-ring { flex: 0 0 auto; width: 80%; max-width: 180px; height: auto; }
			.pr-dash-pie .pr-ring-keys { flex: 0 0 auto; width: 100%; display: grid; grid-template-columns: repeat( auto-fill, minmax( 105px, 1fr ) ); gap: 6px 20px; }
			.pr-chart-tip { position: fixed; z-index: 100000; display: none; pointer-events: none; padding: 6px 10px; border-radius: 4px;
				background: #1d2327; color: #fff; font-size: 12px; line-height: 1.4; white-space: nowrap; box-shadow: 0 2px 8px rgba( 0, 0, 0, .2 ); }
			.pr-ring circle[data-tip] { transition: opacity .1s ease, stroke-width .1s ease; cursor: default; }
			.pr-ring:hover circle[data-tip] { opacity: .45; }
			.pr-ring:hover circle[data-tip]:hover { opacity: 1; stroke-width: 30px; }
			.pr-line-dot { transition: r .1s ease; }
			.pr-line-dot:hover { r: 7px; }
			.pr-line-gap { fill: var(--pr-chart-amber); opacity: .3; }
			.pr-key.pr-key-gap:before { background: var(--pr-chart-amber); opacity: .55; }
			.pr-line { fill: none; stroke-width: 2.5; stroke-linejoin: round; stroke-linecap: round; }
			.pr-line-a { stroke: var(--pr-chart-blue); }
			.pr-line-b { stroke: var(--pr-chart-green); }
			.pr-line-dot { stroke: var(--pr-surface); stroke-width: 1.5; }
			.pr-line-dot.pr-line-a { fill: var(--pr-chart-blue-ink); }
			.pr-line-dot.pr-line-b { fill: var(--pr-chart-green-ink); }
			.pr-chart-lines .pr-chart-tick, .pr-chart-lines .pr-chart-value { font-size: 12px; }
			.pr-dash-line { margin-bottom: 20px; }
			.pr-totals { width: 100%; border-collapse: collapse; }
			.pr-totals th, .pr-totals td { padding: 8px 0; border-top: 1px solid var(--pr-line); font-weight: 400; text-align: left; }
			.pr-totals tr:first-child th, .pr-totals tr:first-child td { border-top: 0; padding-top: 0; font-weight: 600; }
			.pr-totals td { text-align: right; font-variant-numeric: tabular-nums; font-weight: 600; }
			/* Totals stays beside the rings down to where the admin menu folds (D21); full width it was a label at one edge of the page and a figure at the other. */
			@media ( max-width: 959px ) { .pr-dash-charts { grid-template-columns: repeat( 2, minmax( 0, 1fr ) ); } .pr-dash-totals { grid-column: 1 / -1; } }
			@media ( max-width: 782px ) { .pr-dash-charts { grid-template-columns: minmax( 0, 1fr ); } }
			/*
			 * The dropdowns' shape, since it sits in their row and does their
			 * job: their 32px, their corners, their 8px gap after it.
			 * .tablenav .actions, because core's padding rule for that pair
			 * outweighs one class and took the tag's left padding away.
			 */
			.tablenav .actions.pr-filter-tag { display: inline-flex; align-items: center; gap: 6px; box-sizing: border-box; height: 32px; margin: 0 8px 0 0; padding: 0 4px 0 10px; font-size: 14px; line-height: 1; color: var(--pr-text);
				border: 1px solid var(--pr-line-strong); border-radius: 4px; background: var(--pr-surface); }
			.pr-filter-tag a { display: inline-flex; align-items: center; justify-content: center; width: 22px; height: 22px;
				border-radius: 3px; text-decoration: none; font-size: 16px; color: var(--pr-text-muted); }
			.pr-filter-tag a:hover { background: var(--pr-surface-subtle); color: var(--pr-text); }
			.pr-activity { margin: 0; padding: 0; list-style: none; }
			.pr-activity-row { display: flex; gap: 12px; align-items: flex-start; margin: 0; padding: 11px 0; border-bottom: 1px solid var(--pr-line); }
			.pr-activity-row:first-child { padding-top: 2px; }
			.pr-activity-row:last-child { border-bottom: 0; padding-bottom: 0; }
			.pr-activity-dot { flex: 0 0 auto; width: 9px; height: 9px; margin-top: 6px; border-radius: 50%; background: #9099a3; }
			.pr-activity-paid .pr-activity-dot, .pr-activity-yes .pr-activity-dot { background: #4f8368; }
			.pr-activity-no .pr-activity-dot { background: #b3324a; }
			.pr-activity-seen .pr-activity-dot { background: #8badd4; }
			.pr-activity-text { display: flex; flex-direction: column; gap: 2px; min-width: 0; color: var(--pr-text); }
			.pr-activity-about { font-size: 12px; color: var(--pr-text-muted); }
			@media ( max-width: 1100px ) {
				.pr-dash-grid { grid-template-columns: minmax( 0, 1fr ); gap: 0; }
			}

			/*
			 * The list table, standing inside a panel on the record.
			 *
			 * It is the same table the estimates and invoices screens draw, so
			 * the columns and their widths come for free. What it does not need
			 * here is the bulk-action bar: the checkboxes are gone with the
			 * client column, and WordPress still prints the empty div they
			 * would have sat in.
			 */

			/*
			 * The client column is gone here, and its 17% went straight to the
			 * title — which took it from 28% of the table to 47%, so the row
			 * read as a name with a field of nothing after it while the same
			 * row on the list screen reads as five things side by side.
			 *
			 * The width is shared out instead, in the proportions the list
			 * screen already uses. The link column keeps its 96px: it holds one
			 * icon and does not want a share of anything.
			 *
			 * Two classes and the element, because `.wp-list-table .column-status`
			 * sets these widths further down this same stylesheet — equal
			 * specificity, and later wins. The first attempt was silently
			 * ignored and the title stayed at 47%.
			 */
			.pr-record-list table.wp-list-table .column-status { width: 13%; }
			.pr-record-list table.wp-list-table .column-number { width: 13%; }
			.pr-record-list table.wp-list-table .column-dates { width: 16%; }
			.pr-record-list table.wp-list-table .column-total { width: 11%; }
			.pr-record-list .tablenav { height: auto; margin: 0; }
			.pr-record-list .tablenav.top { margin-bottom: 6px; }
			/*
			 * The table keeps its own border inside the panel. Stripped, it ran
			 * to the panel's edges and the rows read as part of the panel
			 * rather than as a table in it — and the last row had nothing
			 * closing it off underneath.
			 */
			.pr-record-list table.wp-list-table { border: 1px solid var(--pr-line-strong); }

			/*
			 * The scope marker on a panel's note. Small, quiet, and in the same
			 * place on every panel, saying whether a figure is a running
			 * balance or covers a span.
			 */
			.pr-scope { display: inline-block; margin-right: 8px; padding: 1px 7px;
				border-radius: 9px; font-size: 11px; font-weight: 600;
				background: var(--pr-surface-subtle); color: var(--pr-text-muted); }

			/* What the table is showing, and where the rest of it is. */
			.pr-showing { margin: 10px 0 0; color: var(--pr-text-muted); font-size: 13px; }

			.pr-stat { background: var(--pr-surface); border: 1px solid var(--pr-line-strong); border-radius: 4px;
				padding: 12px 14px 12px 13px; border-left: 3px solid var(--pr-grey-edge);
				display: flex; flex-direction: column; gap: 2px; }
			.pr-stat-waiting { background: var(--pr-blue-bg); border-left-color: var(--pr-blue-edge); }
			.pr-stat-waiting .pr-stat-value { color: var(--pr-blue-ink); }
			.pr-stat-owed { background: var(--pr-amber-bg); border-left-color: var(--pr-amber-edge); }
			.pr-stat-owed .pr-stat-value { color: var(--pr-amber-ink); }
			.pr-stat-good { background: var(--pr-green-bg); border-left-color: var(--pr-green-edge); }
			.pr-stat-good .pr-stat-value { color: var(--pr-green-ink); }
			.pr-stat-overdue { background: var(--pr-red-bg); border-left-color: var(--pr-red-edge); }
			.pr-stat-overdue .pr-stat-value { color: var(--pr-red-ink); }
			.pr-stat-value { font-size: 22px; font-weight: 600; line-height: 1.2; }
			.pr-stat-label { font-size: 12px; font-weight: 600; color: var(--pr-text); }
			.pr-stat-note { font-size: 11px; color: var(--pr-text-muted); }
			.pr-stat-quiet .pr-stat-value { color: var(--pr-text-muted); }

			/* --- The dashboard ---------------------------------------- */

			/*
			 * Two panels a row where there is room. A chart is a shape rather
			 * than a paragraph — it does not get better for being nine hundred
			 * pixels wide, and side by side two of them can be compared without
			 * scrolling between them.
			 *
			 * The two wide ones take the whole row, named rather than counted.
			 * It was the first child, which is the same thing until somebody
			 * drags a ring to the top and it stretches to fill a width it has
			 * nothing to do with. A panel's shape belongs to the panel.
			 */
			.pr-dashboard .pr-record { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr));
				gap: 0 16px; align-items: start; }
			.pr-dashboard #normal-sortables { display: contents; }
			/*
			 * The wide ones, named rather than counted, so a panel keeps its
			 * shape wherever it is dragged. The two document tables are here
			 * because they are the list screens' own tables — seven columns do
			 * not fit in half a row.
			 */
			.pr-dashboard #pr-box-receivables,
			.pr-dashboard #pr-box-invoices,
			.pr-dashboard #pr-box-estimates,
			.pr-dashboard #pr-box-flow,
			.pr-dashboard #pr-box-speed { grid-column: 1 / -1; }

			/*
			 * Even heights within a row. Two panels side by side with different
			 * amounts in them left one of them floating above a strip of page,
			 * and a row of boxes that do not line up along the bottom reads as a
			 * layout that has come apart rather than as a deliberate one.
			 */
			.pr-dashboard .postbox { display: flex; flex-direction: column; }
			.pr-dashboard .postbox > .inside { flex: 1 1 auto; }

			@media screen and (max-width: 1100px) {
				.pr-dashboard .pr-record { grid-template-columns: minmax(0, 1fr); }
			}

			/* Bars and rings ------------------------------------------- */

			.pr-chart-wrap { display: block; }
			.pr-chart { display: block; width: 100%; height: auto; }
			.pr-chart-grid { stroke: var(--pr-line-soft); stroke-width: 1; }
			.pr-chart-tick { fill: var(--pr-text-faint); font-size: 11px; }
			.pr-chart-value { fill: var(--pr-text-faint); font-size: 10px; }
			.pr-chart-a, .pr-bar-fill.pr-chart-a { fill: var(--pr-chart-blue); background: var(--pr-chart-blue); }
			.pr-chart-b, .pr-bar-fill.pr-chart-b { fill: var(--pr-chart-green); background: var(--pr-chart-green); }
			.pr-chart-owed, .pr-bar-fill.pr-chart-owed { fill: var(--pr-chart-amber); background: var(--pr-chart-amber); }
			.pr-chart-late, .pr-bar-fill.pr-chart-late { fill: var(--pr-chart-rose); background: var(--pr-chart-rose); }
			.pr-chart-empty { margin: 0; padding: 20px 0; color: var(--pr-text-faint); text-align: center; }

			.pr-chart-legend { display: flex; align-items: center; gap: 16px; flex-wrap: wrap;
				margin: 8px 0 0; font-size: 12px; }
			.pr-chart-peak { margin-left: auto; color: var(--pr-text-faint); }

			/*
			 * The key is a swatch and a word, and the swatch is drawn on the
			 * word rather than beside it as an element of its own — one thing
			 * to keep aligned instead of two.
			 */
			.pr-key { position: relative; padding-left: 18px; color: var(--pr-text-muted); }
			.pr-key:before { content: ""; position: absolute; left: 0; top: 50%;
				width: 11px; height: 11px; margin-top: -5.5px; border-radius: 2px;
				background: var(--pr-grey-edge); }
			.pr-key-a:before, .pr-key-fine:before { background: var(--pr-chart-blue); }
			.pr-key-b:before, .pr-key-paid:before { background: var(--pr-chart-green); }
			.pr-key-owed:before { background: var(--pr-chart-amber); }
			.pr-key-late:before { background: var(--pr-chart-clay); }
			.pr-key-worst:before { background: var(--pr-chart-rose); }
			.pr-key-quiet:before { background: var(--pr-chart-slate); }

			.pr-ring-wrap { display: flex; align-items: center; gap: 26px; flex-wrap: wrap;
				justify-content: center; padding: 4px 0; }
			.pr-ring { flex: 0 0 170px; width: 170px; height: 170px; }
			.pr-ring-paid { stroke: var(--pr-chart-green); }
			.pr-ring-fine { stroke: var(--pr-chart-blue); }
			.pr-ring-owed { stroke: var(--pr-chart-amber); }
			.pr-ring-late { stroke: var(--pr-chart-clay); }
			.pr-ring-worst { stroke: var(--pr-chart-rose); }
			.pr-ring-quiet { stroke: var(--pr-chart-slate); }
			.pr-ring-total { fill: var(--pr-text); font-size: 19px; font-weight: 600; }
			.pr-ring-caption { fill: var(--pr-text-faint); font-size: 11px; }
			.pr-ring-keys { flex: 1 1 190px; min-width: 0; margin: 0; padding: 0; list-style: none;
				display: flex; flex-direction: column; gap: 7px; font-size: 13px; }
			.pr-ring-keys li { display: flex; align-items: center; gap: 10px; }
			.pr-key-value { margin-left: auto; font-variant-numeric: tabular-nums; color: var(--pr-text); }

			/*
			 * A row of bars, laid out as a grid rather than three floated
			 * spans, so every bar starts at the same x however long the name to
			 * its left is. Comparing lengths that do not start together is
			 * comparing nothing.
			 */
			.pr-bars { margin: 0; padding: 0; list-style: none; display: grid;
				grid-template-columns: minmax(90px, 34%) minmax(0, 1fr) auto;
				align-items: center; gap: 8px 12px; font-size: 13px; }
			.pr-bar { display: contents; }
			.pr-bar-label { min-width: 0; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
			.pr-bar-track { height: 16px; border-radius: 3px; background: var(--pr-surface-subtle); }
			.pr-bar-fill { display: block; height: 100%; border-radius: 3px; }
			.pr-bar-value { display: flex; flex-direction: column; align-items: flex-end; line-height: 1.3;
				font-variant-numeric: tabular-nums; color: var(--pr-text-muted); white-space: nowrap; }
			.pr-bar-sub { font-size: 11px; color: var(--pr-chart-clay-ink); }

			/*
			 * A card that goes somewhere looks like it does — on hover, and
			 * without borrowing the link colour, which would make five headline
			 * figures read as five links in a row.
			 */
			.pr-stat-link { text-decoration: none; color: inherit; transition: box-shadow .12s ease; }
			.pr-stat-link:hover, .pr-stat-link:focus {
				box-shadow: 0 1px 6px rgba(0, 0, 0, .10);
				color: inherit;
			}
			.pr-stat-link:focus { outline: 2px solid var(--pr-accent); outline-offset: 1px; }

			.pr-stat-trend { font-size: 11px; }
			.pr-trend-up { color: var(--pr-green-ink); }
			.pr-trend-down { color: var(--pr-red-ink); }
			.pr-trend-flat { color: var(--pr-text-faint); }

			/*
			 * Everything owed as one strip. A total, the bar, and a key with a
			 * figure and a share on every band — including the bands at zero,
			 * because a row of four that becomes a row of three when a band
			 * clears is a row somebody has to re-read.
			 */
			.pr-stack-total { margin: 0 0 10px; font-size: 13px; color: var(--pr-text-muted); }
			.pr-stack-total strong { font-size: 24px; font-weight: 600; color: var(--pr-text);
				margin-right: 6px; }
			.pr-stack-bar { display: flex; height: 26px; border-radius: 4px; overflow: hidden;
				background: var(--pr-surface-subtle); }
			.pr-stack-part { display: block; height: 100%; }
			.pr-stack-fine { background: var(--pr-chart-blue); }
			.pr-stack-owed { background: var(--pr-chart-amber); }
			.pr-stack-late { background: var(--pr-chart-clay); }
			.pr-stack-worst { background: var(--pr-chart-rose); }
			.pr-stack-keys { display: grid; grid-template-columns: repeat(auto-fit, minmax(150px, 1fr));
				gap: 4px 24px; margin: 12px 0 0; padding: 0; list-style: none; font-size: 13px; }
			.pr-stack-key { display: flex; flex-direction: column; gap: 1px; }
			.pr-stack-key.is-empty { opacity: .55; }
			.pr-stack-figure { font-weight: 600; font-variant-numeric: tabular-nums; }
			.pr-stack-share { font-size: 11px; color: var(--pr-text-faint); }

			/*
			 * The receipts list. Four columns because a payment is four facts —
			 * who, how, when, how much — and the amount is the one being
			 * scanned down, so it is last and right-aligned.
			 */
			.pr-receipts { margin: 0; padding: 0; list-style: none; }
			.pr-receipt { display: grid; grid-template-columns: minmax(0, 1fr) auto auto auto;
				align-items: baseline; gap: 4px 14px; padding: 8px 0;
				border-bottom: 1px solid var(--pr-line-soft); font-size: 13px; }
			.pr-receipt:last-child { border-bottom: 0; }
			.pr-receipt-who { min-width: 0; display: flex; flex-direction: column; gap: 1px; }
			.pr-receipt-who a { text-decoration: none; overflow: hidden; text-overflow: ellipsis;
				white-space: nowrap; }
			.pr-receipt-ref { font-size: 11px; color: var(--pr-text-faint);
				font-variant-numeric: tabular-nums; }
			.pr-receipt-how { font-size: 12px; color: var(--pr-text-muted); white-space: nowrap; }
			.pr-receipt-when { font-size: 12px; color: var(--pr-text-faint); white-space: nowrap; }
			.pr-receipt-sum { font-weight: 600; font-variant-numeric: tabular-nums; white-space: nowrap; }

			/*
			 * The embedded list tables. They are the list screens' own tables,
			 * so they arrive with a screen's worth of chrome; inside a panel
			 * the outer border and the row background are the panel's job.
			 */
			.pr-dashboard .pr-record-list table.wp-list-table { border: 0; }
			.pr-dashboard .pr-record-list { margin: 0 -14px; }

			/*
			 * And no repeated header at the foot. Core prints the column names
			 * again below the rows, which earns its place on a screen of twenty
			 * and is half the panel on a summary of five.
			 */
			.pr-dashboard .pr-record-list table.wp-list-table tfoot { display: none; }

			/*
			 * The work queue. Three columns: what it is, what it is worth, and
			 * a rule down the left in the colour of how much it matters — a
			 * marker rather than a tinted row, because five tinted rows is a
			 * list where nothing stands out.
			 */
			.pr-todo { margin: 0; padding: 0; list-style: none; }
			.pr-todo-row { display: flex; align-items: baseline; gap: 14px;
				padding: 9px 0 9px 13px; border-left: 3px solid var(--pr-chart-slate);
				border-bottom: 1px solid var(--pr-line-soft); font-size: 13px; }
			.pr-todo-row:last-child { border-bottom: 0; }
			.pr-todo-late { border-left-color: var(--pr-chart-rose); }
			.pr-todo-owed { border-left-color: var(--pr-chart-amber); }
			.pr-todo-quiet { border-left-color: var(--pr-chart-slate); }
			.pr-todo-what { flex: 1 1 auto; min-width: 0; text-decoration: none; }
			.pr-todo-what:hover { text-decoration: underline; }
			.pr-todo-worth { font-weight: 600; font-variant-numeric: tabular-nums; white-space: nowrap;
				color: var(--pr-text); }

			/* The chase list ------------------------------------------- */

			.pr-chase { margin: 0; padding: 0; list-style: none; }
			.pr-chase-row { display: grid; grid-template-columns: minmax(0, 1fr) auto auto;
				align-items: baseline; gap: 6px 14px; padding: 8px 0;
				border-bottom: 1px solid var(--pr-line-soft); font-size: 13px; }
			.pr-chase-row:last-child { border-bottom: 0; }
			.pr-chase-what { min-width: 0; display: flex; flex-direction: column; gap: 1px; }
			.pr-chase-what a { text-decoration: none; font-variant-numeric: tabular-nums; }
			.pr-chase-who { font-size: 12px; color: var(--pr-text-muted); text-decoration: none;
				overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
			.pr-chase-who:hover { color: var(--pr-accent); text-decoration: underline; }
			.pr-chase-when { font-size: 12px; white-space: nowrap; }
			.pr-chase-money { font-weight: 600; font-variant-numeric: tabular-nums; white-space: nowrap; }
			/* Under how late it is, so the amounts keep the panel's one right edge (D23). */
			.pr-chase-acts .pr-chase-when { display: flex; flex-direction: column; align-items: flex-end; }
			/* The number's line height, so Send reminder sits level with the client under it. */
			.pr-chase-acts .pr-chase-when .pr-overdue { line-height: calc( 13px * 1.4 ); }
			.pr-chase-act { text-decoration: none; }
			/* Dismiss on the line for many failed emails: as small as the rows' own links, not the figure's weight. */
			.pr-todo-worth .pr-chase-act { font-size: 12px; font-weight: 400; }

			.pr-detail { display: flex; gap: 10px; padding: 6px 0; border-bottom: 1px solid var(--pr-surface-subtle); font-size: 13px; }
			.pr-detail:last-child { border-bottom: 0; }
			.pr-detail-label { flex: 0 0 100px; color: var(--pr-text-muted); }
			.pr-detail-value { flex: 1 1 auto; min-width: 0; word-break: break-word; }

			/* A fact that cannot be typed into, level with ones that can. */
			.pr-fact-value { font-size: 13px; color: var(--pr-text); padding: 6px 0; }

			/*
			 * A cell is a column, and a column stretches what is in it — which
			 * is right for a field and wrong for a chip: the status came out as
			 * a pale bar the width of the cell with a word at one end of it.
			 */
			.pr-detail-field > .pr-badge { align-self: flex-start; margin-top: 6px; }
			.pr-detail-field > a.pr-fact-value { align-self: flex-start; }

			/*
			 * Wider cells than the client record's, and more of them per row.
			 * These hold a date, a document number and a title rather than a
			 * postcode, and the panel now has the whole screen to lay them out
			 * across instead of a 300px column.
			 */
			/*
			 * Columns that fill the panel rather than stopping short of it.
			 *
			 * They were capped at 240px, which in a 658px panel left 154px of
			 * every row empty down the right — a quarter of the width, on
			 * every row, reading as a panel that had failed to finish. The cap
			 * was doing the job the minimum should do: 240px is the narrowest
			 * a field may be before it wraps to one column, not the widest it
			 * may grow.
			 *
			 * auto-fill rather than auto-fit, because auto-fit collapses a
			 * track with nothing in it and hands the space to its neighbour.
			 * A panel whose second field is hidden until it is needed lost
			 * that empty track with auto-fit, and a three-option selector
			 * stretched across 656px of panel. auto-fill keeps the column, so
			 * one field in a two-column row stays the width of one field.
			 */
			.pr-estimate-form .pr-details { grid-template-columns: repeat(auto-fill, minmax(240px, 1fr)); }

			/*
			 * The document's address, on the bar with everything else you do to
			 * the record — the button that opens it is three along, so the two
			 * belong together rather than in a box of their own underneath.
			 *
			 * It takes the space between the status and the actions, which is
			 * what pushes those to the right; on a narrow screen the bar wraps
			 * and it goes to a line of its own.
			 */
			.pr-permalink {
				position: relative;
				display: flex;
				align-items: center;
				gap: 7px;
				/*
				 * The part that gives way (D12): from nothing, growing into
				 * what the buttons leave, so the address is cut short before
				 * Save is pushed on to a row of its own.
				 */
				flex: 1 1 0;
				min-width: 140px;
			}

			/* The gap: everything after it is something you do. */
			.pr-nav-save .pr-pick { margin-left: auto; }

			.pr-permalink-label { font-weight: 600; color: var(--pr-text); white-space: nowrap; }

			/*
			 * The address as one line of text. It is read here and changed in
			 * the panel, so there is nothing on the bar to type into.
			 */
			body.polite-reminder-admin a.pr-permalink-url {
				display: inline-flex;
				min-width: 0;
				color: var(--pr-text-muted);
				font-size: 13px;
				text-decoration: none;
			}
			.pr-permalink-text { min-width: 0; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
			body.polite-reminder-admin a.pr-permalink-url:hover,
			body.polite-reminder-admin a.pr-permalink-url:focus { color: var(--pr-accent); text-decoration: underline; }

			/* The clipboard to the right of the address, and "Copied" once it has. */
			.pr-permalink-copy {
				display: inline-flex;
				flex: 0 0 auto;
				align-items: center;
				gap: 4px;
				margin: 0 0 0 -3px;
				padding: 3px;
				border: 0;
				border-radius: 3px;
				background: none;
				color: var(--pr-text-muted);
				font: inherit;
				font-size: 13px;
				cursor: pointer;
			}
			.pr-permalink-copy[hidden] { display: none; }
			.pr-permalink-copy .dashicons { font-size: 16px; width: 16px; height: 16px; line-height: 1; }
			.pr-permalink-copy:hover,
			.pr-permalink-copy:focus-visible { color: var(--pr-accent); background-color: var(--pr-accent-tint); }
			.pr-permalink-copy:focus-visible { outline: 2px solid var(--pr-accent); outline-offset: 1px; }
			.pr-permalink-copied { font-weight: 600; color: var(--pr-green-ink); white-space: nowrap; }
			.pr-permalink-copied:empty { display: none; }
			.pr-permalink-copy.pr-is-copied,
			.pr-permalink-copy.pr-is-copied:hover { color: var(--pr-green-ink); background: none; }



			/* The link's cell needs the row, not a column's worth of it. */
			.pr-estimate-form .pr-detail-wide { max-width: none; }


			.pr-muted { color: var(--pr-text-faint); }
			.pr-warn { color: var(--pr-danger); font-size: 12px; }
			.pr-empty { color: var(--pr-text-muted); margin: 4px 0; }

			/*
			 * A quiet panel with the mascot in it. Centred, and the message
			 * with it, because the owl turns "no rows" from an absence into a
			 * moment — asleep when there is nothing yet, pleased when nothing
			 * is the good answer.
			 */
			.pr-empty-owl { display: flex; flex-direction: column; align-items: center;
				gap: 6px; padding: 14px 0 10px; text-align: center; }
			.pr-empty-owl img { filter: drop-shadow(0 6px 12px rgba(47, 74, 125, 0.14)); }
			.pr-empty-start { margin: 6px 0 0; }
			.no-items .pr-empty-owl { padding-top: 20px; }
			.pr-first-owl { margin: 4px 0 10px; }
			.pr-person { padding: 6px 0; border-bottom: 1px solid var(--pr-surface-subtle); font-size: 13px; }
			.pr-person:last-of-type { border-bottom: 0; }
			.pr-panel-action { margin: 10px 0 0; }
			.pr-subhead { margin: 6px 0 2px; font-size: 13px; }
			.pr-error { color: var(--pr-danger); margin: 4px 0 0; font-size: 12px; font-weight: 600; }
			.pr-has-error th, .pr-has-error td { background: var(--pr-red-bg); }
			.pr-has-error th { box-shadow: inset 3px 0 0 var(--pr-red-edge); padding-left: 11px; }
			.pr-has-error input, .pr-has-error select { border-color: var(--pr-danger); box-shadow: 0 0 0 1px var(--pr-danger); }
			.pr-error { color: var(--pr-red-ink); }
			.pr-field-error input { border-color: var(--pr-danger); box-shadow: 0 0 0 1px var(--pr-danger); }
			.pr-field-error .pr-error { display: block; margin: 4px 0 0; font-size: 12px; font-weight: 600; }
			.pr-user-search { position: relative; max-width: 26em; }
			.pr-user-search input[type=search] { width: 100%; }
			.pr-user-results { position: absolute; z-index: 20; left: 0; right: 0; margin: 2px 0 0; padding: 0;
				list-style: none; background: var(--pr-surface); border: 1px solid var(--pr-line-strong); border-radius: 3px;
				box-shadow: 0 2px 6px rgba(0,0,0,.1); max-height: 260px; overflow-y: auto; }
			.pr-user-results li { margin: 0; padding: 7px 10px; cursor: pointer; line-height: 1.3; }
			.pr-user-results li:hover, .pr-user-results li:focus { background: var(--pr-accent-tint); outline: none; }
			.pr-user-results li span { display: block; font-size: 12px; color: var(--pr-text-muted); }
			.pr-user-results .pr-user-none { color: var(--pr-text-muted); cursor: default; }
			.pr-user-results .pr-user-none:hover { background: transparent; }
			.pr-user-chosen { margin: 6px 0 0; }
			.pr-history-filters { margin: 14px 0 6px; float: none; }
			.pr-history { margin: 0; padding: 0; list-style: none;
				display: flex; flex-direction: column; gap: 4px; }
			.pr-history-entry { margin: 0; padding: 9px 12px; border-radius: 0 3px 3px 0;
				background: var(--pr-grey-bg); border-left: 3px solid var(--pr-grey-edge); }
			.pr-history-meta { font-size: 12px; color: var(--pr-text-muted); margin-bottom: 2px; }
			.pr-history-meta strong { color: var(--pr-text); }
			.pr-history-type { display: inline-block; margin-right: 6px; padding: 1px 7px; border-radius: 9px;
				font-size: 11px; font-weight: 600; text-transform: uppercase; letter-spacing: .3px;
				background: var(--pr-surface-subtle); color: var(--pr-text-body); }
			.pr-history-body { margin: 0; }
			.pr-history-body p { margin: 0 0 6px; }

			/*
			 * The label above the note box. It has been on the client screen
			 * unstyled since that screen was written — nothing noticed until
			 * the estimate screen rendered the same markup and the check that
			 * every class has a rule finally saw it.
			 */
			.pr-block-label { display: block; margin: 0 0 4px; font-weight: 600; color: var(--pr-text); }

			/*
			 * A kind of entry is worth a colour where it changes what you do
			 * about it. What the client did is the one you scan for, so it
			 * gets the strongest; a note is somebody's own words; the rest are
			 * the record keeping itself and stay grey.
			 */
			.pr-history-client-action { background: var(--pr-blue-bg); border-left-color: var(--pr-blue-edge); }
			.pr-history-client-action .pr-history-type { background: var(--pr-blue-chip); color: var(--pr-blue-ink); }

			.pr-history-note { background: var(--pr-amber-bg); border-left-color: var(--pr-amber-edge); }
			.pr-history-note .pr-history-type { background: var(--pr-amber-chip); color: var(--pr-amber-ink); }

			/*
			 * Money, in the colours it already wears in the payments panel
			 * below: green for what came in, red for what went back or was
			 * taken off. One fact, one colour, wherever it is shown.
			 */
			.pr-history-payment { background: var(--pr-green-bg); border-left-color: var(--pr-green-edge); }
			.pr-history-payment .pr-history-type { background: var(--pr-green-chip); color: var(--pr-green-ink); }

			.pr-history-credit { background: var(--pr-red-bg); border-left-color: var(--pr-red-edge); }
			.pr-history-credit .pr-history-type { background: var(--pr-red-chip); color: var(--pr-red-ink); }

			/*
			 * What is not here any more — a line or a payment, say. Red,
			 * which is what removing something wears everywhere else on these
			 * screens; the chip beside it is what tells it from a credit.
			 */
			.pr-history-deleted { background: var(--pr-red-bg); border-left-color: var(--pr-red-edge); }
			.pr-history-deleted .pr-history-type { background: var(--pr-red-chip); color: var(--pr-red-ink); }


			/*
			 * The client opening it — the same blue as everything else they
			 * did, because it belongs with those and not with the record
			 * keeping.
			 */
			.pr-history-view { background: var(--pr-blue-bg); border-left-color: var(--pr-blue-edge); }
			.pr-history-view .pr-history-type { background: var(--pr-blue-chip); color: var(--pr-blue-ink); }

			/*
			 * Where you are in the trail, and the way through it. The count on
			 * the left and the steps on the right, so the pair sits like the
			 * bar at the foot of a list table — which is what it is.
			 */
			.pr-history-pages {
				display: flex; align-items: center; justify-content: space-between; gap: 12px;
				margin: 12px 0 0; padding-top: 10px; border-top: 1px solid var(--pr-line); }
			.pr-history-count { font-size: 12px; color: var(--pr-text-muted); }
			.pr-history-steps { display: flex; gap: 6px; }
			.pr-history-steps .disabled { opacity: 0.45; pointer-events: none; }

			/*
			 * The details under a sentence, as opposed to the changes under an
			 * edit. Quieter, and the agent string breaks anywhere — it is one
			 * unbroken token of a hundred characters and would otherwise push
			 * the panel wider than the screen.
			 */
			.pr-history-facts { margin-top: 4px; font-size: 12px; }
			.pr-history-facts .pr-history-to { color: var(--pr-text-muted); overflow-wrap: anywhere; }

			/*
			 * Removing an entry.
			 *
			 * A cross in the corner that appears with the pointer, and the whole
			 * entry turning red under it so what is about to go is the thing you
			 * are looking at rather than something you have to work out from
			 * where the cursor is.
			 */
			.pr-history-entry { position: relative; }

			.pr-history-drop {
				position: absolute;
				top: 4px;
				right: 4px;
				display: flex;
				align-items: center;
				justify-content: center;
				width: 22px;
				height: 22px;
				padding: 0;
				border: 0;
				border-radius: 3px;
				background: none;
				color: var(--pr-text-fainter);
				font-size: 15px;
				line-height: 1;
				cursor: pointer;
				opacity: 0;
				transition: opacity .12s ease, background-color .12s, color .12s;
			}

			.pr-history-entry:hover .pr-history-drop,
			.pr-history-drop:focus-visible { opacity: 1; }
			.pr-history-drop:hover { background: var(--pr-red-chip); color: var(--pr-danger); }

			/*
			 * Everything in the entry, not just its ground: the type chip and
			 * the field names carry their own colours, and an entry going red
			 * around a blue chip reads as a rendering fault rather than as a
			 * warning.
			 */
			.pr-history-entry:has( .pr-history-drop:hover ),
			.pr-history-entry:has( .pr-history-drop:focus-visible ) {
				background: var(--pr-red-bg);
				border-left-color: var(--pr-red-edge);
			}

			.pr-history-entry:has( .pr-history-drop:hover ) .pr-history-type,
			.pr-history-entry:has( .pr-history-drop:focus-visible ) .pr-history-type {
				background: var(--pr-red-chip);
				color: var(--pr-red-ink);
			}

			.pr-history-entry:has( .pr-history-drop:hover ) .pr-history-meta strong,
			.pr-history-entry:has( .pr-history-drop:hover ) .pr-history-field,
			.pr-history-entry:has( .pr-history-drop:focus-visible ) .pr-history-meta strong,
			.pr-history-entry:has( .pr-history-drop:focus-visible ) .pr-history-field { color: var(--pr-red-ink); }

			/* Room for the cross, so it never lands on the first line's words. */
			.pr-history-entry .pr-history-meta { padding-right: 24px; }
			/*
			 * Status badges, using the shared palette.
			 *
			 * Shaped like the button that opens the menu they sit in, one size
			 * down: squared corners rather than a pill, an edge, the same
			 * capitals at the same spacing. They name the same five things the
			 * button names, so a person choosing one should recognise what
			 * they are about to be looking at.
			 *
			 * currentColor for the edge, because every tone below writes its
			 * ink into color — which is exactly how the button does it, where
			 * border-color and color are the same variable.
			 */
			.pr-badge {
				display: inline-block;
				padding: 2px 7px;
				border: 1px solid currentColor;
				/* 2px, which is what core's .button gives the one above. */
				border-radius: 2px;
				font-size: 10px;
				font-weight: 700;
				text-transform: uppercase;
				letter-spacing: .06em;
				white-space: nowrap;
			}

			/*
			 * Grey is the one tone whose edge is not its ink. Text the colour
			 * of body copy, edged in the line colour — an edge that dark round
			 * something this small reads as a box rather than a badge, and the
			 * button makes the same exception for the same reason.
			 */
			.pr-badge-grey { background: var(--pr-surface-subtle); color: var(--pr-text-body); border-color: var(--pr-line-strong); }
			.pr-badge-blue { background: var(--pr-blue-chip); color: var(--pr-blue-ink); }
			.pr-badge-green { background: var(--pr-green-chip); color: var(--pr-green-ink); }
			.pr-badge-amber { background: var(--pr-amber-chip); color: var(--pr-amber-ink); }
			.pr-badge-red { background: var(--pr-red-chip); color: var(--pr-red-ink); }
			.pr-badge-purple { background: var(--pr-purple-chip); color: var(--pr-purple-ink); }
			.pr-badge-teal { background: var(--pr-teal-chip); color: var(--pr-teal-ink); }

			/*
			 * The same shape as the status button on the editing screen: a
			 * bordered chip in the status's own ink, rather than the small
			 * pill a badge is.
			 *
			 * A span rather than a button, and no caret. The one on the editor
			 * opens a list; this one is a label, and a caret on something with
			 * no menu behind it is an affordance that lies. Its own class
			 * because the button's colours are written for `button.button`,
			 * which a span can never match.
			 *
			 * Not .pr-chip, which is the client page's status pill in
			 * document.css — a sheet the admin loads too. Naming it that gave
			 * this the pill's shape and the button's colours, a blend of two
			 * rules that happened to look deliberate.
			 */
			.pr-status-chip {
				display: inline-block;
				padding: 4px 12px;
				border: 1px solid;
				border-radius: 3px;
				font-size: 11px;
				font-weight: 700;
				letter-spacing: .06em;
				text-transform: uppercase;
				line-height: 1.6;
				white-space: nowrap;
			}

			.pr-status-chip-grey { background: var(--pr-surface-subtle); border-color: var(--pr-line-strong); color: var(--pr-text-body); }
			.pr-status-chip-blue { background: var(--pr-blue-chip); border-color: var(--pr-blue-ink); color: var(--pr-blue-ink); }
			.pr-status-chip-green { background: var(--pr-green-chip); border-color: var(--pr-green-ink); color: var(--pr-green-ink); }
			.pr-status-chip-amber { background: var(--pr-amber-chip); border-color: var(--pr-amber-ink); color: var(--pr-amber-ink); }
			.pr-status-chip-red { background: var(--pr-red-chip); border-color: var(--pr-red-ink); color: var(--pr-red-ink); }
			.pr-status-chip-purple { background: var(--pr-purple-chip); border-color: var(--pr-purple-ink); color: var(--pr-purple-ink); }
			.pr-status-chip-teal { background: var(--pr-teal-chip); border-color: var(--pr-teal-ink); color: var(--pr-teal-ink); }

			/*
			 * The same chip, with a status you can change inside it.
			 *
			 * The select is stripped of its own dressing and wears the chip's,
			 * so the thing you press is the thing you were looking at rather
			 * than a control that appears beside it. The caret is drawn on the
			 * chip because a select with appearance:none has none of its own.
			 */
			.pr-status-pick { position: relative; display: inline-block; padding: 0; }

			.pr-status-pick::after {
				content: "";
				position: absolute;
				top: 50%;
				right: 9px;
				width: 0;
				height: 0;
				margin-top: -1px;
				border-left: 4px solid transparent;
				border-right: 4px solid transparent;
				border-top: 4px solid currentColor;
				pointer-events: none;
			}

			/*
			 * body.polite-reminder-admin and the element name, because core dresses every
			 * select on the screen with a white background and a border
			 * through a selector a lone class cannot beat — so the chip's own
			 * colour was underneath, covered by the control sitting on it.
			 */
			body.polite-reminder-admin select.pr-status-select {
				appearance: none;
				-webkit-appearance: none;
				min-height: 0;
				height: auto;
				margin: 0;
				/*
				 * Room on the right for the arrow, and then some. The
				 * browser measures an option without the face's
				 * letter-spacing — about five pixels across a word this long
				 * — so the slack is what keeps the last letter inside the box.
				 */
				padding: 4px 32px 4px 10px;
				/*
				 * Wide enough for the longest status that can be chosen, so
				 * every chip in the column is the same width and the arrows
				 * line up. It is a minimum rather than a width because the
				 * derived states — "Overdue", "Part paid" — are not on the
				 * list and are longer than the ones that are.
				 *
				 * There is no other way to get room to spare here. A browser
				 * sizes a select as its widest option plus its padding, so
				 * the space left for the text is exactly the text: padding
				 * widens the box by however much it takes away.
				 */
				min-width: 112px;
				border: 0;
				border-radius: 3px;
				background: none;
				box-shadow: none;
				font-size: inherit;
				font-weight: inherit;
				letter-spacing: inherit;
				text-transform: inherit;
				line-height: 1.6;
				color: inherit;
				cursor: pointer;
			}

			body.polite-reminder-admin select.pr-status-select { background: transparent; }
			body.polite-reminder-admin select.pr-status-select:focus { box-shadow: none; outline: 2px solid var(--pr-accent); outline-offset: 1px; }
			body.polite-reminder-admin select.pr-status-select:disabled { opacity: .6; cursor: progress; }

			/*
			 * The options are a menu drawn by the browser, so they get none of
			 * the chip's colours — and on most systems they cannot. Left as
			 * ordinary text rather than half-styled.
			 */
			/*
			 * The options wear the same capitals as the face, and this is
			 * about width rather than looks.
			 *
			 * A browser sizes a select from its widest option, measured as the
			 * option is written — so with the face uppercased and spaced out
			 * and the options left alone, the box came out narrower than the
			 * word painted on it and "ACCEPTED" was cut off mid-D.
			 *
			 * This alone did not fix it. An option list is drawn by the
			 * operating system, and macOS ignores the property outright, so
			 * the measurement stayed lowercase. The capitals are in the markup
			 * now — see DocumentsListTable::shout() — and this is kept for
			 * languages where uppercasing a string changes nothing.
			 */
			.pr-status-select option {
				font: inherit;
				font-size: 11px;
				font-weight: 700;
				letter-spacing: .06em;
				text-transform: uppercase;
				color: var(--pr-text);
			}

			/*
			 * What went wrong, beside the thing that did it.
			 *
			 * Only failures reach this. A save is shown by the chip changing
			 * colour, which happens in front of the pointer that caused it —
			 * so there was a second class here for the failing case, and now
			 * there is only the one, because there is only the one case.
			 */
			.pr-status-said {
				display: block;
				margin-top: 3px;
				font-size: 11px;
				font-weight: 600;
				letter-spacing: normal;
				text-transform: none;
				color: var(--pr-danger);
				/* Within the column: a sentence on one line ran over the number beside it. */
				white-space: normal;
			}
			/*
			 * The status control. Coloured to match what it says, because the
			 * colour is the part that carries at a glance and a dropdown that
			 * stays grey while reading Accepted is one people stop reading.
			 */
			/*
			 * An ordinary field, the same shape as every other one on the
			 * screen. It was tried as a pill and looked worse: a control that
			 * changes something should look like the controls that change
			 * things, and the tint is enough to carry which state it is in.
			 */
			/*
			 * 40px, which is what every other control in the toolbar actually
			 * renders at — core overrides the height on inputs and buttons and
			 * only this selector was specific enough to win, so it was the one
			 * control that obeyed and the one that looked wrong. They are all
			 * bottom-aligned, so a shorter box simply sits low.
			 */
			/* --- Where the document has got to ----------------------
			 *
			 * A state, not a form control. It was a native select, full width
			 * and filled with the status colour: a box the width of the column
			 * is a thing to fill in, and one flooded with a colour is a warning
			 * about something, which is what every pending estimate was doing.
			 *
			 * So it is the same chip the lists show a status in — the same
			 * class, so the two cannot drift — sized to its own word, with
			 * something to press.
			 *
			 * pr-pick and not pr-state: that one already means the banner
			 * across the top of the client's copy, and the editing screen
			 * inlines the client's stylesheet. Reusing the name put the
			 * document's banner padding and border around this.
			 */
			.pr-pick { position: relative; }

			/*
			 * On the bar, it stands to the left of the things you do, with the
			 * space between saying they are different kinds of thing: this one
			 * says where the document is, the rest do something to it.
			 *
			 * The menu hangs from the button's right edge, because the button
			 * is at the right edge of the screen. Hung from the left it put
			 * three hundred and twenty pixels of menu past the window, which
			 * a page does not clip — it grows, and the whole admin gets a
			 * horizontal scrollbar for as long as the menu is open.
			 */
			.pr-nav-save .pr-pick .pr-pick-list { top: 44px; right: 0; left: auto; }

			/*
			 * Sized and shaped by core's .button, like everything else on the
			 * bar; only the height is restated, because core sets that on
			 * inputs and buttons with a selector this has to beat — the same
			 * fight the Save button has.
			 */
			body.polite-reminder-admin button.button.pr-pick-now {
				display: inline-flex;
				align-items: center;
				gap: 8px;
				height: 40px;
				padding: 0 12px;
				/*
				 * The same capitals the status wears in the list. A status is
				 * a label rather than a word in a sentence, and setting it as
				 * one in both places is what makes the two read as the same
				 * thing said twice.
				 */
				font-size: 11px;
				font-weight: 700;
				letter-spacing: .06em;
				text-transform: uppercase;
			}

			/*
			 * The colour is the button's own, in the ink the status is written
			 * in everywhere else.
			 *
			 * body.polite-reminder-admin and the element name, because this stylesheet
			 * already dresses every admin button through
			 * `body.polite-reminder-admin .button:not(.button-primary)` — three classes and
			 * an element — and a rule of two classes loses to it. That one was
			 * winning the background and the border while this one won nothing,
			 * so the button came out core's grey with blue writing on it.
			 */
			body.polite-reminder-admin button.button.pr-pick-grey { background: var(--pr-surface-subtle); border-color: var(--pr-line-strong); color: var(--pr-text-body); }
			body.polite-reminder-admin button.button.pr-pick-blue { background: var(--pr-blue-chip); border-color: var(--pr-blue-ink); color: var(--pr-blue-ink); }
			body.polite-reminder-admin button.button.pr-pick-green { background: var(--pr-green-chip); border-color: var(--pr-green-ink); color: var(--pr-green-ink); }
			body.polite-reminder-admin button.button.pr-pick-amber { background: var(--pr-amber-chip); border-color: var(--pr-amber-ink); color: var(--pr-amber-ink); }
			body.polite-reminder-admin button.button.pr-pick-red { background: var(--pr-red-chip); border-color: var(--pr-red-ink); color: var(--pr-red-ink); }
			body.polite-reminder-admin button.button.pr-pick-purple { background: var(--pr-purple-chip); border-color: var(--pr-purple-ink); color: var(--pr-purple-ink); }
			body.polite-reminder-admin button.button.pr-pick-teal { background: var(--pr-teal-chip); border-color: var(--pr-teal-ink); color: var(--pr-teal-ink); }

			/* "Part paid" is two words and should not become two lines. */
			.pr-pick-name { white-space: nowrap; }

			/*
			 * Drawn rather than a glyph, so it is a triangle whatever fonts the
			 * machine has, and in the button's own ink so it belongs to it.
			 */
			.pr-pick-caret {
				flex: 0 0 auto;
				width: 0;
				height: 0;
				border-left: 4px solid transparent;
				border-right: 4px solid transparent;
				border-top: 5px solid currentColor;
				opacity: 0.55;
			}

			.pr-pick-list {
				position: absolute;
				z-index: 30;
				top: 30px;
				left: 0;
				width: 320px;
				max-width: 88vw;
				padding: 4px;
				background: var(--pr-surface);
				border: 1px solid var(--pr-line-strong);
				border-radius: 5px;
				box-shadow: 0 6px 18px rgba( 0, 0, 0, .14 );
			}

			/*
			 * What the document currently is, above the list of what it can be
			 * set to. Not a choice — nobody sets a document to part paid or to
			 * expired, a payment or a date does — so it is a paragraph rather
			 * than a button, and it is fenced off from the things that are.
			 */
			.pr-pick-state {
				display: flex;
				align-items: baseline;
				gap: 9px;
				margin: 0 0 4px;
				padding: 7px 9px 11px;
				border-bottom: 1px solid var(--pr-line);
			}

			.pr-pick-state .pr-badge { flex: 0 0 auto; }

			.pr-pick-choice {
				display: flex;
				align-items: baseline;
				gap: 9px;
				width: 100%;
				margin: 0;
				padding: 7px 9px;
				background: none;
				border: 0;
				border-radius: 4px;
				text-align: left;
				cursor: pointer;
			}

			.pr-pick-choice .pr-badge { flex: 0 0 auto; }
			.pr-pick-choice.pr-is-active { background: var(--pr-accent-tint); }
			.pr-pick-why { font-size: 12px; line-height: 1.4; color: var(--pr-text-muted); }

			/* The one already set says so. The highlight is where the keyboard
			   is, which is somewhere else the moment an arrow key is pressed. */
			.pr-pick-choice[aria-selected="true"] .pr-badge::after {
				content: "\2713";
				margin-left: 5px;
				font-weight: 400;
			}

			/*
			 * Filing something away is not a fifth thing that can happen to an
			 * estimate, so it does not sit in the row of things that can.
			 */
			.pr-pick-apart { margin-top: 4px; padding-top: 11px; border-top: 1px solid var(--pr-line); }

			.pr-status-set { margin: 0 0 8px; }
			.pr-nav-save { align-items: center !important; flex-wrap: wrap; }
			/* Save is the thing you came here to press, so it looks like it. */
			.pr-nav-save input.button-primary { min-width: 100px; height: 40px; line-height: 38px; }
			.pr-overdue { color: var(--pr-red-ink); font-weight: 600; }
			.pr-expiring { color: var(--pr-amber-ink); font-weight: 600; }

			/* --- The list of documents ------------------------------------
			 *
			 * Two dates in one column, each said rather than implied: which of
			 * them is which is not something to work out from the order they
			 * happen to be in.
			 */
			/* Where a row came from, or what came of it. */
			/*
			 * What happens when a client says yes.
			 *
			 * A stack of choices rather than a dropdown, because each of them
			 * needs a sentence to be understood — "send them to it" is not a
			 * thing anybody can weigh from three words — and a dropdown that
			 * hides its explanations until you open it is a dropdown you have
			 * to open four times to choose from once.
			 */
			.pr-accept { display: grid; gap: 2px; margin: 0 0 14px; }

			.pr-accept-choice {
				display: grid;
				grid-template-columns: auto 1fr;
				align-items: baseline;
				gap: 2px 9px;
				padding: 8px 10px;
				border-radius: 4px;
				cursor: pointer;
			}

			.pr-accept-choice:hover { background: var(--pr-surface-subtle); }

			/* The one that is set, marked in the way a chosen thing is marked
			   everywhere else on this screen. */
			.pr-accept-choice:has( input:checked ) { background: var(--pr-accent-tint); }

			.pr-accept-choice input { margin: 0; grid-row: span 2; align-self: center; }
			.pr-accept-choice:not( :has( .pr-accept-why ) ) input { grid-row: auto; margin: 0; }
			.pr-accept-what { font-weight: 600; color: var(--pr-text); }

			/*
			 * The sentence sits under the label rather than beside it, in the
			 * second column so it lines up with the label and not with the
			 * radio button.
			 */
			.pr-accept-why { grid-column: 2; font-size: 12px; line-height: 1.4; color: var(--pr-text-muted); }

			/*
			 * The one that is not a choice between things. It sits alone under
			 * its heading and wears the same shape as the choices above so the
			 * panel reads as one set of controls, not two kinds.
			 */
			.pr-accept-also { display: grid; }

			.pr-subhead {
				margin: 18px 0 8px;
				padding-top: 14px;
				border-top: 1px solid var(--pr-line);
				/* The rule separates one group from the last, so the first
				   has nothing to be separated from. */
			}

			.pr-subhead:first-child {
				margin-top: 0;
				padding-top: 0;
				border-top: 0;
			}

			.pr-subhead {
				font-size: 12px;
				font-weight: 700;
				letter-spacing: .06em;
				text-transform: uppercase;
				color: var(--pr-text-muted);
			}

			/*
			 * A number field wearing its series' prefix. The prefix is text
			 * rather than a disabled input: a box you cannot type in still
			 * looks like a box you should be able to.
			 */
			.pr-numbered { display: flex; align-items: center; gap: 6px; min-width: 0; }
			.pr-numbered-prefix {
				flex: 0 0 auto; font-size: 13px; font-weight: 600;
				color: var(--pr-text-muted); font-variant-numeric: tabular-nums; }
			.pr-numbered .pr-f,
			.pr-numbered .pr-input { min-width: 0; }

			/* A tick and its words, level with each other. */
			.pr-check { display: flex; align-items: center; gap: 7px; font-size: 13px; color: var(--pr-text); }
			/*
			 * .wp-admin and the type as well: core's .wp-admin p label
			 * input[type="checkbox"] { margin-top: -4px } outweighs a plain
			 * .pr-check input, and in a centred row that lifts the box 2px
			 * above its line whenever the label sits in a paragraph.
			 */
			.wp-admin .pr-check input[type=checkbox], .wp-admin .pr-check input[type=radio], .pr-check input { margin: 0; }


			/*
			 * What has been paid and what is left. Three figures on one line,
			 * with air under them: they are the answer, and the two blocks
			 * below are the working.
			 */
			.pr-money { margin: 0 0 4px; }
			.pr-balance-value { font-weight: 700; font-size: 15px; color: var(--pr-text); }

			.pr-empty { margin: 0 0 4px; font-size: 13px; color: var(--pr-text-muted); }

			/*
			 * Payments are drawn as history entries are drawn, because they
			 * are the same kind of thing: something that happened on a date,
			 * by somebody, which cannot be edited afterwards — only recorded
			 * or removed. One idiom to learn rather than two.
			 */
			.pr-payments {
				margin: 0 0 4px;
				padding: 0;
				list-style: none;
				display: flex;
				flex-direction: column;
				gap: 4px;
			}

			.pr-payment {
				position: relative;
				margin: 0;
				padding: 9px 12px;
				border-radius: 0 3px 3px 0;
				background: var(--pr-grey-bg);
				border-left: 3px solid var(--pr-grey-edge);
			}

			.pr-payment-meta { font-size: 12px; color: var(--pr-text-muted); margin: 0 24px 2px 0; }
			.pr-payment-meta strong { color: var(--pr-text); }

			.pr-payment-type {
				display: inline-block;
				margin-right: 6px;
				padding: 1px 7px;
				border-radius: 9px;
				font-size: 11px;
				font-weight: 600;
				text-transform: uppercase;
				letter-spacing: .3px;
				background: var(--pr-surface-subtle);
				color: var(--pr-text-body);
			}

			.pr-payment-body { margin: 0; }
			.pr-payment-much { font-weight: 700; font-variant-numeric: tabular-nums; }
			.pr-payment-what { margin-left: 8px; color: var(--pr-text-body); }

			.pr-payment-kept { margin: 2px 0 0; font-size: 11px; line-height: 1.4; color: var(--pr-text-muted); }
			.pr-payment-kept:empty { display: none; }

			/*
			 * Money in is green and money back out is red, which is the one
			 * fact worth carrying at a glance down a column of them.
			 */
			.pr-payment-in { background: var(--pr-green-bg); border-left-color: var(--pr-green-edge); }
			.pr-payment-in .pr-payment-type { background: var(--pr-green-chip); color: var(--pr-green-ink); }

			.pr-payment-back { background: var(--pr-red-bg); border-left-color: var(--pr-red-edge); }
			.pr-payment-back .pr-payment-type { background: var(--pr-red-chip); color: var(--pr-red-ink); }
			.pr-payment-back .pr-payment-much { color: var(--pr-red-ink); }
			.pr-payment .pr-payment-flag { background: var(--pr-amber-chip); color: var(--pr-amber-ink); }

			/*
			 * The cross, in the same corner and on the same terms as the one
			 * on a history entry: absent until the row is pointed at, and the
			 * whole row goes red while it is.
			 */
			.pr-payment-off {
				position: absolute;
				top: 6px;
				right: 6px;
				display: flex;
				align-items: center;
				justify-content: center;
				width: 22px;
				height: 22px;
				padding: 0;
				background: none;
				border: 0;
				border-radius: 3px;
				color: var(--pr-text-fainter);
				cursor: pointer;
				opacity: 0;
				transition: opacity .12s, color .12s;
			}

			.pr-payment:hover .pr-payment-off,
			.pr-payment-off:focus-visible { opacity: 1; }
			.pr-payment-off:hover { color: var(--pr-red-ink); }
			.pr-payment-off .dashicons { font-size: 15px; width: 15px; height: 15px; }

			.pr-payment:has( .pr-payment-off:hover ),
			.pr-payment:has( .pr-payment-off:focus-visible ) {
				background: var(--pr-red-bg);
				border-left-color: var(--pr-red-edge);
			}

			.pr-payment:has( .pr-payment-off:hover ) .pr-payment-type,
			.pr-payment:has( .pr-payment-off:focus-visible ) .pr-payment-type {
				background: var(--pr-red-chip);
				color: var(--pr-red-ink);
			}

			.pr-payment:has( .pr-payment-off:hover ) .pr-payment-much,
			.pr-payment:has( .pr-payment-off:hover ) .pr-payment-meta strong,
			.pr-payment:has( .pr-payment-off:focus-visible ) .pr-payment-much,
			.pr-payment:has( .pr-payment-off:focus-visible ) .pr-payment-meta strong { color: var(--pr-red-ink); }

			.pr-payment-new { margin: 0; }

			/*
			 * Four fields, two and two (D9). The editor's rows are as many
			 * 240px columns as fit, which on a wide screen put three on a
			 * row and the reference alone underneath.
			 */
			.pr-estimate-form .pr-details.pr-payment-new { grid-template-columns: repeat(2, minmax(0, 1fr)); }

			@media (max-width: 600px) {
				.pr-estimate-form .pr-details.pr-payment-new { grid-template-columns: minmax(0, 1fr); }
			}

			/* A figure that is not typed, among fields that are: on their line, at their size. */
			.pr-payment-new output.pr-fact-value { display: flex; align-items: center; min-height: 40px; padding: 0; font-size: 14px; }

			/*
			 * The link to whatever a row is tied to. A dashicon at its own
			 * size and in the colour every other link in the list is — it is
			 * a link, and the thing that keeps it out of the way is the
			 * column being thirty pixels wide, not the icon being faint.
			 */
			.pr-linked {
				display: inline-block;
				text-decoration: none;
			}

			.pr-linked::before { display: block; }
			.pr-linked-docs { display: block; padding: 6px 0; line-height: 1.6; }
			.pr-linked-what { color: var(--pr-text-muted); font-size: 12px; }

			.pr-when { white-space: nowrap; line-height: 1.7; }
			.pr-when-label { color: var(--pr-text-muted); }
			.pr-when-value { color: var(--pr-text); font-weight: 600; }

			/*
			 * The symbol before the code. The code is what you filter on and
			 * the symbol is what you recognise, and at a glance down a column
			 * the symbol is doing the work.
			 */

			/* The row of filters above the table. */
			.pr-filters select { max-width: 200px; }
			.pr-filters .button { margin-left: 4px; }

			/*
			 * Shares, not pixels, and the title takes what is left.
			 *
			 * WordPress lays these tables out with table-layout:fixed, which
			 * changes what a width means: it is obeyed exactly rather than
			 * treated as a hint the content can push back on. Both of the
			 * obvious answers fail against that. Pixel widths add up to more
			 * than a narrow screen has, and the title — the thing you read —
			 * is what gets squeezed. width:1%, the usual shrink-to-fit trick,
			 * is honoured literally: seven columns of ten pixels with their
			 * contents lying on top of each other.
			 *
			 * Percentages leave the remainder for the title at any width, and
			 * they do not need to agree with anything else to work.
			 */
			/*
			 * Measured against what each column actually holds, not guessed:
			 * the status chip was three pixels wider than its column and a
			 * client's name was wrapping to two lines, while the number, which
			 * is eight characters, had as much room as the dates.
			 */
			/*
			 * The same widths on both document screens, which is only possible
			 * because both now have the same columns — the type used to have
			 * one of its own on invoices, and a column on one screen and not
			 * the other moves every heading to its right.
			 */
			/*
			 * The title takes what the others do not need.
			 *
			 * Every column but the title was sized to its heading rather than
			 * to what goes in it: dates had 297px for two lines that want 180,
			 * and total 172px for a figure that wants 70 — so the money sat a
			 * long way right of the dates with nothing in between, and the
			 * subject, which is the thing you actually read down the list, had
			 * less room than either.
			 */
			:where(.polite-reminder-admin) .wp-list-table .column-status { width: 11%; }
			:where(.polite-reminder-admin) .wp-list-table .column-number { width: 11%; }
			:where(.polite-reminder-admin) .wp-list-table .column-dates { width: 13%; }
			/* Room for "£12,345.67 left" on one line (D15): at 9% it wrapped the word under the figure. */
			:where(.polite-reminder-admin) .wp-list-table .column-total { width: 11%; }
			:where(.polite-reminder-admin) .wp-list-table .column-client { width: 15%; }
			/* One line in a row of two-line cells: centred in it, not stuck to the top. */
			:where(.polite-reminder-admin) .wp-list-table td.column-client { vertical-align: middle; }

			/*
			 * Money right, and lining up down the column: tabular figures so a
			 * £90.00 and a £1,213.67 have their decimal points under each
			 * other, which is the only way a column of amounts can be compared
			 * by looking rather than by reading.
			 */
			:where(.polite-reminder-admin) .wp-list-table .column-total { text-align: right; font-variant-numeric: tabular-nums; }
			/* The number, client and status under a list row's title, for a phone only (D16). */
			.pr-row-brief { display: none; }
			@media screen and (max-width: 782px) {
				.pr-row-brief { display: flex; flex-wrap: wrap; align-items: center; gap: 4px 8px; margin: 4px 0 2px; color: var(--pr-text-muted); font-size: 13px; }
				.pr-row-brief .pr-status-chip { font-size: 11px; }
			}
			.pr-amount { display: block; white-space: nowrap; }
			.pr-amount-left { display: block; margin-top: 2px; font-size: 12px; color: var(--pr-amber-ink); white-space: nowrap; }

			/*
			 * Wide enough for its heading and no wider — the heading is a
			 * word, the cell below it is one icon. Fixed pixels because
			 * everything else here is a percentage, so this column takes what
			 * it needs off the title rather than off all of them.
			 */
			:where(.polite-reminder-admin) .wp-list-table .column-link { width: 96px; padding-left: 0; }

			/*
			 * The heading and its sort arrow on one line. They are an inline
			 * anchor, so in a column sized for the word alone the arrow wrapped
			 * underneath and sat outside the row.
			 */
			:where(.polite-reminder-admin) .wp-list-table th.column-link { white-space: nowrap; }

			/*
			 * A narrow screen: columns as wide as what goes in them.
			 *
			 * As percentages the status dropdown and the dates, which do not
			 * wrap, were wider than their columns on a 1024px screen and
			 * spilled over the number and the total beside them. Fixed
			 * widths here, and the parent-document column goes — it is one
			 * icon, and the row already says what it was raised from. Below
			 * 783px WordPress stacks the table and none of this applies.
			 */
			@media screen and (min-width: 783px) and (max-width: 1280px) {
				:where(.polite-reminder-admin) .wp-list-table .column-status { width: 128px; }
				:where(.polite-reminder-admin) .wp-list-table .column-number { width: 92px; }
				:where(.polite-reminder-admin) .wp-list-table .column-dates { width: 196px; }
				:where(.polite-reminder-admin) .wp-list-table .column-total { width: 116px; }
				:where(.polite-reminder-admin) .wp-list-table th.column-link,
				:where(.polite-reminder-admin) .wp-list-table td.column-link { display: none; }
			}

			/*
			 * The status sits beside two lines of dates, so its cell is two
			 * lines tall and a chip at the top of it reads as belonging to the
			 * first line rather than to the row.
			 */
			/*
			 * The dates make their cell two lines tall, so everything beside
			 * them that is one line reads as belonging to the first line
			 * rather than to the row. The two columns that carry hover
			 * actions are left alone: their cells are two lines tall as well,
			 * because the actions hold their space while hidden.
			 */
			/*
			 * Which of the two a row is, set like every other cell in the row.
			 *
			 * It was a size smaller and a shade greyer, on the reasoning that
			 * it is not what anybody scans for. Beside the other incidental
			 * cells, which are set normally, that read as a mistake rather
			 * than as restraint — and the two types were different shades
			 * from each other, which said one of them mattered more.
			 *
			 * Inherited rather than named, because naming it got the size
			 * right and the colour one step out — --pr-text-body against the
			 * cell's --pr-text. Whatever the row is, this is that.
			 */
			/*
			 * The type, on its own line under the number. Quiet, because it is
			 * the same word on most rows and only earns attention on the ones
			 * where it is not.
			 */
			.pr-kind { display: block; margin-top: 2px; font-size: 12px; color: var(--pr-text-muted); }

			/*
			 * The status heading over the status control.
			 *
			 * The cell was centred and the heading was not, so on every list —
			 * estimates, invoices and the client record alike — the word
			 * "Status" sat to the left of the pills it was labelling. A heading
			 * that does not line up with its column reads as belonging to the
			 * one beside it.
			 */
			/*
			 * A sortable heading floats its parts.
			 *
			 * WordPress puts the label and the sort arrows in an anchor and
			 * floats both left, and a float ignores text-align — so the cells
			 * were centred all along while their headings sat at the left edge
			 * whatever the column was told. Centring the th did nothing;
			 * centring the anchor did nothing either, and both looked like they
			 * should have worked.
			 *
			 * Making the anchor a flex row settles it: a float has no effect on
			 * a flex item, so the parts line up where the container says.
			 */
			:where(.polite-reminder-admin) .wp-list-table th.column-status a,
			:where(.polite-reminder-admin) .wp-list-table th.column-total a {
				display: flex;
				align-items: center;
				gap: 4px;
			}

			:where(.polite-reminder-admin) .wp-list-table th.column-status a { justify-content: center; }

			/*
			 * On the money column the arrows go to the left of the word, so it
			 * is "Total" that ends where the figures end. With them on the
			 * right the heading stopped short of its own column by the width of
			 * a sort arrow, which is exactly the sort of near-miss that reads
			 * as sloppy without being nameable.
			 *
			 * flex-start, not flex-end: row-reverse turns the main axis round,
			 * so start is the right-hand side here. Asking for flex-end sent
			 * the heading to the far left of its column.
			 */
			:where(.polite-reminder-admin) .wp-list-table th.column-total a { flex-direction: row-reverse; justify-content: flex-start; }

			/*
			 * And every cell sits in the middle of its row. A row is as tall as
			 * the dates in it, which are two lines, so a status pill or an
			 * amount pinned to the top of that row floats above the line it
			 * belongs to.
			 */
			:where(.polite-reminder-admin) .wp-list-table tbody th,
			:where(.polite-reminder-admin) .wp-list-table tbody td { vertical-align: middle; }

			:where(.polite-reminder-admin) .wp-list-table th.column-status,
			:where(.polite-reminder-admin) .wp-list-table td.column-status,
			:where(.polite-reminder-admin) .wp-list-table th.column-link,
			:where(.polite-reminder-admin) .wp-list-table td.column-link,

			/*
			 * Centred, and the heading is invisible, so the icon is the only
			 * thing in the column and lands under nothing.
			 */
			:where(.polite-reminder-admin) .wp-list-table .column-link { text-align: center; }

			/*
			 * Tighter rows. A list is read down, so the height of a row is how
			 * many of them you can see at once — and every one of these is two
			 * lines whether or not it needs to be, because the row actions
			 * hold their space while hidden.
			 */
			:where(.polite-reminder-admin) .wp-list-table tbody td,
			:where(.polite-reminder-admin) .wp-list-table tbody th { padding-top: 6px; padding-bottom: 6px; }
			:where(.polite-reminder-admin) .wp-list-table .row-actions { padding-top: 0; line-height: 1.5; }
			:where(.polite-reminder-admin) .wp-list-table .row-title { line-height: 1.5; }

			/*
			 * The bar above the document. What is on it is what is not part of
			 * the document: the status, and the things you do to the record.
			 * The subject, the dates, the number and the client are printed on
			 * the document itself, so that is where they are typed.
			 */
			.pr-nav-plain { display: flex; align-items: flex-end; gap: 12px;
				padding: 0 0 12px; border-bottom: 1px solid var(--pr-line-strong); }
			.pr-status-field { flex: 0 0 150px; display: flex; flex-direction: column; gap: 4px; }
			/*
			 * The bar takes the whole row rather than sitting at the right of
			 * it. It reads left to right as what this is, where it lives and a
			 * way to look at it — then the gap, then the things you do to it —
			 * so it needs the left of the row to start from.
			 */
			.pr-nav-plain .pr-nav-save {
				flex: 1 1 auto;
				min-width: 0;
				padding-bottom: 0;
				display: flex;
				align-items: center;
				gap: 6px;
			}
			/*
			 * The heading sits on the bar, and the bar is the header.
			 *
			 * It used to be a second row under the real one: the page title
			 * with its rule, then a strip holding a single Save button, then
			 * that strip's own rule, then the first panel. Two rules 75px
			 * apart with one button between them read as a gap somebody forgot
			 * to fill, which is what it was.
			 */
			.pr-nav-head { align-items: center; }

			/*
			 * And above it, not merely clear of it. The bar is sticky with a
			 * background of its own, so being out of its way vertically was
			 * not enough — the tab sits inside the bar's box and was painted
			 * over by it. Both need a position before a z-index means
			 * anything; core gives #screen-meta one and not #screen-meta-links.
			 */
			:where(.polite-reminder-admin) #screen-meta, :where(.polite-reminder-admin) #screen-meta-links { position: relative; z-index: 10; }
			.pr-nav-head .pr-nav-title { flex: 1 1 auto; min-width: 0; display: flex;
				align-items: center; gap: 10px; flex-wrap: wrap; }
			.pr-nav-head .pr-nav-title h1.wp-heading-inline { margin: 0; padding: 0; float: none; }
			.pr-nav-head .pr-nav-save { flex: 0 0 auto; }

			/*
			 * And close above the first panel. The bar was built to hold a
			 * document off its own toolbar, which wants room; a heading does
			 * not, and the padding it inherited was most of what made this
			 * screen open on an empty band.
			 */
			.pr-client-form .pr-nav,
			.pr-settings-form .pr-nav { padding-bottom: 6px; margin-bottom: 0; }

			/*
			 * The same height with or without a Save button. Pages with one
			 * had a 49px header and pages without one 39px, so moving between
			 * them shifted the menu and every panel by 10px.
			 */
			.pr-settings-form .pr-nav-head { min-height: 41px; }
			.pr-nav-head { padding-bottom: 8px; }
			.pr-client-form .pr-layout { margin-top: 12px; }
			.pr-settings-layout { margin-top: 12px; }

			/*
			 * And the anchor core moves notices to keeps its job without
			 * drawing a second line under the one the bar already has.
			 */
			.pr-nav + hr.wp-header-end { display: none; }

			.pr-nav-meta { flex: 0 0 auto; display: flex; align-items: center; gap: 10px; }
			.pr-nav-number { font-size: 12px; color: var(--pr-text-faint); font-variant-numeric: tabular-nums;
				white-space: nowrap; }
			/* Says what happened to the status, then gets out of the way. */
			.pr-icon-button { color: var(--pr-text-muted); }

			/*
			 * Duplicate and delete. A dashicon inside a WordPress button is not
			 * centred by anything: the button carries a line height meant for
			 * text and a padding meant for words, and the glyph sits high and
			 * left of where it looks like it should be. Both are overridden,
			 * with the specificity to actually win.
			 */
			.pr-nav-save a.button.pr-icon-button {
				box-sizing: border-box; display: inline-flex; align-items: center; justify-content: center;
				width: 40px; height: 40px; padding: 0; line-height: 1; color: var(--pr-text-muted); }
			.pr-nav-save a.button.pr-icon-button .dashicons {
				display: block; font-size: 17px; width: 17px; height: 17px; line-height: 17px; }
			.pr-nav-save a.button.pr-icon-danger:hover { color: var(--pr-red-ink); border-color: var(--pr-red-edge-soft); }

			/*
			 * Line editor.
			 *
			 * Two zones: a description that takes whatever width is left, and
			 * a tight group of numbers on the right. The numbers were the
			 * problem before — five controls of four different shapes, spread
			 * across the width with gaps between them, so they read as five
			 * unrelated things rather than one calculation.
			 */
			/*
			 * Details: a compact grid, not a page of full-width rows.
			 *
			 * Four fields stacked with their labels off to the left made the
			 * top of the screen mostly empty and pushed the lines — the actual
			 * work — below the fold.
			 */
			/*
			 * pr-field-label, not pr-detail-label: that one already means
			 * something on the client record, where it is flex: 0 0 100px in
			 * a row. Reused in a column it sets the height instead of the
			 * width, and every label came out a hundred pixels tall.
			 */
			.pr-details { display: grid; grid-template-columns: repeat(auto-fit, minmax(170px, 210px));
				justify-content: start; gap: 14px 18px; align-items: start; }

			/*
			 * The estimate's own panel is read rather than filled in: half a
			 * dozen facts about one document, not a settings screen. So the
			 * rows are further apart than the client record's, the labels stand
			 * off their fields, and the panel has room around the lot.
			 */
			/*
			 * Every panel on the document screen, not a list of them by id.
			 *
			 * It was four ids, and a panel added afterwards silently kept the
			 * cramped default — which is what happened to Payments and to the
			 * acceptance panel: their headings sat six pixels off the top
			 * where every neighbour sat eighteen. A rule that has to be
			 * remembered is a rule that gets forgotten.
			 */
			.pr-estimate-form .postbox .inside { padding: 18px 20px 20px; }
			.pr-estimate-form .pr-details { gap: 10px 24px; }
			.pr-estimate-form .pr-details:not(:empty) + .pr-details { margin-top: 18px; }
			/* A row an add-on hooked and then had nothing for: no space, and no rule under it. */
			.pr-details:empty { display: none; }

			/*
			 * A line between one question and the next, on a panel that says
			 * it wants them. Half the space above the rule and half below, so
			 * the line belongs to the gap rather than to the row under it.
			 *
			 * The rows themselves hold fields that answer one question
			 * together — who it is for and their reference for it, what it is
			 * called and in what money, the two dates, the way in and what it
			 * asks for. Without the lines those groups were held apart by
			 * whitespace alone, and the panel read as one loose heap of fields.
			 */
			.pr-panel-rows .pr-details:not(:empty) + .pr-details {
				padding-top: 18px;
				border-top: 1px solid var(--pr-line); }
			.pr-estimate-form .pr-detail-field { gap: 7px; }
			.pr-estimate-form .pr-field-label { font-size: 12.5px; }
			.pr-estimate-form .pr-details .pr-input,
			.pr-estimate-form .pr-details .pr-client-search { height: 36px; min-height: 36px; }
			.pr-estimate-form .pr-fact-value { padding: 8px 0; }

			/* --- Attachments ----------------------------------------------
			 *
			 * The same room as Information above it, so the two boxes in the
			 * column read as a pair rather than as one panel and one list.
			 */

			/* See .pr-doc-files[hidden] in document.css — same trap, same fix. */
			.pr-file-list[hidden] { display: none; }

			.pr-file-list {
				margin: 0 0 12px;
				padding: 0;
				list-style: none;
				display: grid;
				gap: 8px;
			}

			.pr-file {
				display: flex;
				align-items: center;
				gap: 10px;
				padding: 8px 8px 8px 10px;
				border: 1px solid var(--pr-line);
				border-radius: 7px;
				background: var(--pr-surface-sunken);
			}

			/*
			 * A fixed-width chip, so the names start at the same place down the
			 * list whatever the extensions are.
			 */
			.pr-file-kind {
				flex: 0 0 auto;
				min-width: 42px;
				padding: 3px 6px;
				border: 1px solid var(--pr-line);
				border-radius: 5px;
				background: var(--pr-surface);
				font-size: 10px;
				font-weight: 700;
				letter-spacing: 0.05em;
				text-align: center;
				color: var(--pr-text-muted);
			}

			.pr-file-what {
				flex: 1 1 auto;
				min-width: 0;
				display: flex;
				flex-direction: column;
				gap: 1px;
			}

			.pr-file-name {
				font-weight: 600;
				text-decoration: none;
				color: var(--pr-text);
				overflow-wrap: anywhere;
			}

			.pr-file-name:hover { color: var(--pr-accent-ink); }
			.pr-file-size { font-size: 11.5px; color: var(--pr-text-muted); }

			/*
			 * The same cross, in the same place, as the one that takes a
			 * message off a line's thread — removing a thing from a list is one gesture
			 * and it should look like one gesture wherever the list is.
			 */
			.pr-file-drop {
				flex: 0 0 auto;
				display: flex;
				align-items: center;
				justify-content: center;
				width: 26px;
				height: 26px;
				margin: 0;
				padding: 0;
				border: 0;
				border-radius: 5px;
				background: none;
				color: var(--pr-text-muted);
				cursor: pointer;
			}

			.pr-file-drop:hover { background: var(--pr-red-chip); color: var(--pr-danger); }
			.pr-file-drop .dashicons { font-size: 16px; width: 16px; height: 16px; }


			.pr-files-add { margin: 0; }

			.pr-files-add .button { display: inline-flex; align-items: center; gap: 6px; }
			/*
			 * line-height with the size, always. A dashicon is a glyph in a
			 * line box, and the line box it inherits from a button is twice
			 * its own height — so the icon's box sits centred while the glyph
			 * inside it is painted half a line lower. The box measures
			 * perfectly and the icon still looks wrong, which is what makes
			 * this one hard to see and easy to "fix" with a vertical-align
			 * guess that only holds at one font size.
			 *
			 * body.polite-reminder-admin for the usual reason: core's own
			 * `.wp-core-ui .button .dashicons` is three classes and sets
			 * line-height 1.9, so a two-class rule here loses outright. The
			 * View and PDF buttons and Add a line carry the same prefix for
			 * the same collision.
			 */
			body.polite-reminder-admin .pr-files-add .dashicons { font-size: 16px; width: 16px; height: 16px;
				line-height: 1; }

			/* --- Notes and terms, beside the document ---------------------
			 *
			 * The same room as the boxes above them, so the column reads as
			 * one column.
			 */

			/*
			 * Which of the two wordings is in force, said before the box
			 * rather than after it — it is the thing you want to know before
			 * you start reading what is in there.
			 */
			.pr-wording-state { margin: 0 0 10px; font-size: 12.5px; color: var(--pr-text-muted); }

			/*
			 * On the default is the quiet state and the common one, so it is
			 * said in the same grey as the line it sits in. Having its own
			 * words is the exception, and the one worth noticing.
			 */
			.pr-wording-is-default { color: inherit; }
			.pr-wording-is-own { color: var(--pr-accent-ink); font-weight: 600; }

			.pr-wording-act { margin: 8px 0 0; }
			.pr-wording-reset { font-size: 12.5px; }
			.pr-wording-none { font-style: italic; }

			/*
			 * A sentence beside a field, for the one field whose consequence is
			 * not obvious from its label. Beside rather than under: three lines
			 * of grey wrapped in a 240px column made the row twice the height of
			 * the one above it for a sentence nobody needs to read twice.
			 *
			 * Which means the cell takes two columns and the field stops
			 * filling it — .pr-input is width:100%, which in a row beside
			 * something else is the whole row.
			 */
			/*
			 * Wraps rather than squeezing. The note beside a field is short
			 * enough to sit next to it in a full-width row and not in half of
			 * one — so in the narrower column it drops beneath the input
			 * instead of crushing it to nothing.
			 */
			.pr-field-inline { display: flex; align-items: center; gap: 12px; flex-wrap: wrap; }
			.pr-estimate-form .pr-field-inline .pr-input { width: 150px; flex: 0 0 150px; }
			.pr-field-note { margin: 0; font-size: 12px; line-height: 1.4; color: var(--pr-text-muted); }
			.pr-detail-wide { grid-column: 1 / -1; max-width: 440px; }
			.pr-detail-field { display: flex; flex-direction: column; gap: 4px; min-width: 0; }
			.pr-field-label { font-size: 12px; font-weight: 600; color: var(--pr-text); }
			/* Two classes, to beat the height core gives an admin input. */
			.pr-details .pr-input {
				box-sizing: border-box; width: 100%; max-width: 100%; height: 34px; min-height: 34px;
				margin: 0; padding: 0 8px;
				border: 1px solid var(--pr-line); border-radius: 4px; font-size: 13px; }
			.pr-details .pr-input:focus { border-color: var(--pr-accent); box-shadow: 0 0 0 1px var(--pr-accent); }
			.pr-details .description { margin: 2px 0 0; font-size: 12px; }

			/* The client picker: the choice lives in the box. */
			.pr-client-field { position: relative; }
			/*
			 * Two cells, not the whole row. A company name wants more than one
			 * of these columns and nothing like all of them — and the cross that
			 * clears the field is positioned against the field's own box, so a
			 * box the width of the panel put it somewhere out to the right with
			 * nothing near it.
			 */
			.pr-detail-double { grid-column: span 2; }

			/*
			 * And the field fills its cell. It carries the document's classes,
			 * which are styled inside .pr-sheet-edit and mean nothing here, so
			 * left alone it took the browser's default width and the cross went
			 * to the end of the cell without it.
			 */
			.pr-details .pr-client-search {
				box-sizing: border-box;
				width: 100%;
				max-width: 100%;
				height: 34px;
				min-height: 34px;
				margin: 0;
				/* Room on the right for the cross and the plus, in that order. */
				padding: 0 58px 0 8px;
				border: 1px solid var(--pr-line);
				border-radius: 4px;
				font-size: 13px;
			}

			.pr-details .pr-client-search:focus { border-color: var(--pr-accent); box-shadow: 0 0 0 1px var(--pr-accent); }
			.pr-details .pr-client-clear { height: 34px; }
			.pr-detail-field.pr-has-error .pr-input { border-color: var(--pr-danger); box-shadow: 0 0 0 1px var(--pr-danger); }
			/*
			 * The plus is at the edge and the cross beside it, rather than the
			 * other way round: the plus is always there and the cross comes
			 * and goes with whether anybody is chosen, and a control that
			 * moves when its neighbour appears is a control you have to look
			 * for twice.
			 */
			.pr-client-clear { position: absolute; top: 0; right: 28px; width: 30px; height: 34px;
				display: flex; align-items: center; justify-content: center;
				background: none; border: 0; cursor: pointer; color: var(--pr-text-fainter); }
			.pr-client-clear:hover { color: var(--pr-red-ink); }
			.pr-client-clear .dashicons { font-size: 16px; width: 16px; height: 16px; }

			/*
			 * The way through to the client's own record, under the field on
			 * the panel. Small and quiet: it is somewhere else to go, not part
			 * of what the document says.
			 */
			.pr-client-links {
				display: flex;
				align-items: center;
				gap: 6px;
				margin: 5px 0 0;
				font-size: 12px;
				line-height: 1.4;
			}

			.pr-client-links[hidden] { display: none; }
			.pr-client-link-split { color: var(--pr-text-fainter); }

			/*
			 * Somebody new. In the accent, because it is the one thing in this
			 * field that writes rather than reads — everything else here finds
			 * a client who already exists.
			 */
			.pr-client-add {
				position: absolute;
				top: 0;
				right: 0;
				width: 28px;
				height: 34px;
				display: flex;
				align-items: center;
				justify-content: center;
				padding: 0;
				background: none;
				border: 0;
				border-radius: 4px;
				cursor: pointer;
				color: var(--pr-accent);
			}

			.pr-client-add:hover { background: var(--pr-accent-tint); color: var(--pr-accent-ink); }
			.pr-client-add .dashicons { font-size: 18px; width: 18px; height: 18px; }

			/*
			 * The form behind it, hung under the field like the results list
			 * and sharing its shape — it is the same question answered a
			 * different way, so it should not look like a different object.
			 */
			.pr-client-new {
				position: absolute;
				z-index: 31;
				left: 0;
				right: 0;
				top: 36px;
				padding: 10px;
				background: var(--pr-surface);
				border: 1px solid var(--pr-line-strong);
				border-radius: 4px;
				box-shadow: 0 4px 12px rgba(0,0,0,.12);
				text-align: left;
			}

			.pr-client-new[hidden] { display: none; }
			.pr-client-new.pr-is-working { opacity: .6; pointer-events: none; }

			.pr-client-new-head {
				margin: 0 0 8px;
				font-size: 11px;
				font-weight: 700;
				letter-spacing: .06em;
				text-transform: uppercase;
				color: var(--pr-text-muted);
			}

			body.polite-reminder-admin .pr-client-new input {
				box-sizing: border-box;
				width: 100%;
				height: 32px;
				min-height: 32px;
				margin: 0 0 6px;
				padding: 0 8px;
				border: 1px solid var(--pr-line);
				border-radius: 4px;
				font-size: 13px;
				font-weight: 400;
				color: var(--pr-text);
			}

			body.polite-reminder-admin .pr-client-new input:focus { border-color: var(--pr-accent); box-shadow: 0 0 0 1px var(--pr-accent); }

			.pr-client-new-acts { display: flex; gap: 6px; margin-top: 4px; }

			.pr-client-new-said {
				margin: 0 0 6px;
				font-size: 12px;
				font-weight: 600;
				color: var(--pr-danger);
			}

			.pr-client-new-said[hidden] { display: none; }

			/*
			 * Who is already on the list, when a name matches one.
			 *
			 * Advice rather than a refusal, so it is set in the muted tone the
			 * hints use and not the danger one the errors do — nothing has
			 * gone wrong, and nothing has been written either.
			 */
			.pr-client-new-held { margin-top: 8px; padding-top: 8px; border-top: 1px solid var(--pr-line); }
			.pr-client-new-held[hidden] { display: none; }

			.pr-client-new-lead {
				margin: 0 0 6px;
				font-size: 12px;
				line-height: 1.4;
				color: var(--pr-amber-ink);
			}

			.pr-client-new-match {
				display: block;
				width: 100%;
				margin: 0 0 3px;
				padding: 6px 8px;
				background: none;
				border: 1px solid var(--pr-line);
				border-radius: 4px;
				text-align: left;
				cursor: pointer;
				line-height: 1.35;
			}

			.pr-client-new-match:hover { background: var(--pr-accent-tint); border-color: var(--pr-accent); }
			.pr-client-new-match-name { display: block; font-size: 13px; font-weight: 600; color: var(--pr-text); }
			.pr-client-new-match-note { display: block; font-size: 11px; color: var(--pr-text-muted); }

			/* The way past, and deliberately the plainer of the two. */
			.pr-client-new-anyway { margin-top: 6px; }

			.pr-client-new-note {
				margin: 8px 0 0;
				font-size: 11px;
				line-height: 1.4;
				color: var(--pr-text-muted);
			}
			.pr-client-results { position: absolute; z-index: 30; left: 0; right: 0; top: 36px;
				margin: 0; padding: 4px; list-style: none; max-height: 260px; overflow-y: auto;
				background: var(--pr-surface); border: 1px solid var(--pr-line-strong); border-radius: 4px;
				box-shadow: 0 4px 12px rgba(0,0,0,.12); }
			.pr-client-results li { margin: 0; padding: 7px 9px; cursor: pointer; border-radius: 3px;
				line-height: 1.35; }
			/*
			 * One highlight, moved by both the arrow keys and the pointer, so
			 * hovering one row while another is keyboard-selected cannot show
			 * two. :hover is not doing the work here — the mousemove handler
			 * sets the same class the arrow keys do.
			 */
			.pr-client-results li.pr-is-active { background: var(--pr-accent-tint); outline: none; }
			.pr-client-results li span { display: block; font-size: 12px; color: var(--pr-text-muted); }
			.pr-client-results li[aria-selected="true"] strong::after {
				content: "\2713"; margin-left: 6px; color: var(--pr-accent); font-weight: 400; }
			.pr-client-results .pr-client-none,
			.pr-client-results .pr-client-more { color: var(--pr-text-muted); cursor: default; font-size: 12px; }
			.pr-client-results .pr-client-more {
				margin-top: 2px; padding-top: 7px; border-top: 1px solid var(--pr-line); }
			.pr-client-results .pr-client-none:hover,
			.pr-client-results .pr-client-more:hover { background: transparent; }

			/* -----------------------------------------------------------
			 * Editing the document
			 *
			 * The screen that writes an estimate draws the estimate — the
			 * same code, the same stylesheet, the same table — and puts
			 * fields in it. So there is no layout here, only the fields: the
			 * document has already decided where everything goes.
			 *
			 * A field says it is a field: white ground, a border, at rest and
			 * not only when the pointer finds it. Drawn to disappear into the
			 * document it was prettier and you had to hunt the page with the
			 * mouse to find out what could be changed, which is a worse thing
			 * for an editing screen to be.
			 *
			 * Every selector is inside .pr-sheet-edit. The document's own
			 * stylesheet is the client's too, and nothing here belongs on it.
			 * -------------------------------------------------------- */

			/*
			 * The client's 880px, inherited from .pr-sheet rather than set
			 * again — so the two are the same document at the same size, and
			 * the table under each comes out at 768px.
			 *
			 * The room the fields want is found inside that, not by taking
			 * more of the screen. It is a document; it should look like the
			 * one it makes.
			 */
			.pr-sheet-edit { position: relative; }

			/*
			 * The shared behaviour of every field on the sheet. Not `input` —
			 * a class, because the client search, the discount and the
			 * message boxes are each shaped differently and only share this.
			 */
			/*
			 * body.polite-reminder-admin, which is not decoration. This stylesheet gives
			 * every input on every admin screen a border and a white ground
			 * through `body.polite-reminder-admin input[type=text]` — two elements and two
			 * attributes — and a rule of one class less than that loses to it.
			 * The document's fields are not admin form controls and must not
			 * be dressed as them, so they are named at least as specifically.
			 */
			body.polite-reminder-admin .pr-sheet-edit .pr-f {
				box-sizing: border-box;
				margin: 0;
				padding: 5px 8px;
				font: inherit;
				color: inherit;
				background: var(--doc-sheet);
				border: 1px solid var(--doc-rule);
				border-radius: 4px;
				box-shadow: none;
				min-height: 0;
				line-height: inherit;
			}
			body.polite-reminder-admin .pr-sheet-edit .pr-f:hover { border-color: var(--doc-accent-edge); }
			body.polite-reminder-admin .pr-sheet-edit .pr-f:focus {
				border-color: var(--doc-accent);
				background: var(--doc-sheet);
				box-shadow: 0 0 0 1px var(--doc-accent);
				outline: none;
			}
			body.polite-reminder-admin .pr-sheet-edit .pr-f::placeholder { color: var(--doc-faint); }
			body.polite-reminder-admin .pr-sheet-edit .pr-f.pr-has-error { border-color: var(--pr-danger); }

			/* The subject, in the heading's own type. */
			/*
			 * The document's own heading, said again because WordPress says it
			 * louder. `.wrap h1` is a class and an element, `.pr-title` is one
			 * class, so core won and the word at the top of the document came
			 * out at 23px and regular where the client reads it at 30 and
			 * bold. Named with the sheet in front of it, it outranks core.
			 */
			body.polite-reminder-admin .pr-sheet-edit .pr-title {
				margin: 0;
				padding: 0;
				font-size: 30px;
				font-weight: 700;
				line-height: 1.1;
				color: var(--doc-ink);
				letter-spacing: -0.02em;
			}

			.pr-sheet-edit .pr-head-text { flex: 1 1 auto; }
			.pr-sheet-edit .pr-subject-edit { margin: 6px 0 0; }
			body.polite-reminder-admin .pr-sheet-edit .pr-f-subject {
				display: block;
				width: 100%;
				margin-left: -7px;
				font-size: 16px;
				color: var(--doc-muted);
			}

			/* Who it is for, where their name is printed. */
			/*
			 * Pulled left by exactly what the box adds, so the client's name
			 * starts on the same vertical as the business's name above it and
			 * the address lines below it. The field's border is 1px and its
			 * padding 8, so the number is 9 — it was 7, and the one name in
			 * the block that sits in a box was two pixels out from everything
			 * else in it.
			 */
			.pr-sheet-edit .pr-party-edit .pr-client-field { position: relative; margin: -3px 0 2px -9px; }
			body.polite-reminder-admin .pr-sheet-edit .pr-f-client {
				display: block;
				width: 100%;
				font-size: 16px;
				font-weight: 700;
				color: var(--doc-ink);
				-webkit-appearance: none;
				appearance: none;
			}
			.pr-sheet-edit .pr-f-client::-webkit-search-cancel-button { display: none; }
			/*
			 * A long name ends in an ellipsis at rest, and gives way to the
			 * cross and the plus while they are showing. With 8px on the right
			 * a name like "Harbour Walkthrough Marine Ltd" ran on underneath
			 * both. Only the right edge moves, so the name does not shift.
			 */
			body.polite-reminder-admin .pr-sheet-edit .pr-f-client { text-overflow: ellipsis; }
			body.polite-reminder-admin .pr-sheet-edit .pr-party-edit:hover .pr-f-client,
			body.polite-reminder-admin .pr-sheet-edit .pr-party-edit:focus-within .pr-f-client { padding-right: 66px; }
			/*
			 * The clear button waits to be wanted. A client's name very nearly
			 * fills the field it sits in, so at rest the cross read as a
			 * character on the end of their name rather than a control.
			 */
			/*
			 * Centred on the field rather than pinned to its top. The button is
			 * 34px tall and the field here is 30, so anchoring it to the top
			 * left it hanging four pixels below the box it belongs to.
			 */
			.pr-sheet-edit .pr-party-edit .pr-client-clear {
				top: 50%;
				right: 34px;
				height: 22px;
				transform: translateY(-50%);
				opacity: 0;
			}

			/*
			 * The plus keeps the same company on the document as it does in
			 * the panel: at the edge, with the cross to its left. It waits to
			 * be wanted for the same reason the cross does — a client's name
			 * very nearly fills this field, and at rest an icon on the end of
			 * it reads as part of the name.
			 */
			.pr-sheet-edit .pr-party-edit .pr-client-add {
				top: 50%;
				right: 4px;
				height: 22px;
				transform: translateY(-50%);
				opacity: 0;
			}

			.pr-sheet-edit .pr-party-edit:hover .pr-client-clear,
			.pr-sheet-edit .pr-party-edit:focus-within .pr-client-clear,
			.pr-sheet-edit .pr-party-edit:hover .pr-client-add,
			.pr-sheet-edit .pr-party-edit:focus-within .pr-client-add { opacity: 1; }

			/* Open, it stays put whatever the pointer is doing. */
			.pr-sheet-edit .pr-party-edit .pr-client-add[aria-expanded="true"] { opacity: 1; }
			.pr-sheet-edit .pr-party-edit .pr-client-new { top: 32px; }
			.pr-sheet-edit .pr-party-edit .pr-client-results { top: 32px; text-align: left; }

			/*
			 * The facts, in the card. Right-aligned like the values they
			 * replace, and pulled right by their own padding so the text
			 * still lines up with the reference underneath it.
			 *
			 * The card also gets more of the row. A date field is wider than
			 * the date it holds, and at the width that suits a document being
			 * read the label column was squeezed until "Estimate number"
			 * wrapped onto two lines.
			 */
			/*
			 * The card takes its measurements from the document now. These were
			 * the editor's own, and they were the better ones, so they went
			 * into document.css where both copies read them.
			 */
			.pr-sheet-edit .pr-facts dt { white-space: nowrap; }
			.pr-sheet-edit .pr-fact-edit { margin: 0; padding-left: 14px; }
			/*
			 * Left, so the value starts where the client's copy starts it. The
			 * box would line up either way; the value inside it would not.
			 */
			body.polite-reminder-admin .pr-sheet-edit .pr-fact-edit .pr-f {
				width: 100%;
				margin-right: -6px;
				text-align: left;
				font-weight: 500;
				color: var(--doc-ink);
			}
			/*
			 * The picker, on a date field, is a browser control that cannot be
			 * restyled — so it is dimmed until the field is worth looking at,
			 * rather than sat there in colour on every row.
			 */
			.pr-sheet-edit .pr-f-date::-webkit-calendar-picker-indicator { opacity: .35; cursor: pointer; }
			.pr-sheet-edit .pr-f-date:hover::-webkit-calendar-picker-indicator,
			.pr-sheet-edit .pr-f-date:focus::-webkit-calendar-picker-indicator { opacity: .8; }
			.pr-sheet-edit .pr-f-number { font-variant-numeric: tabular-nums; }

			/* --- The lines ------------------------------------------- */

			/*
			/*
			 * The gutter reads down the line: what you can say about it, which
			 * line it is, and the handle that moves it — the three together at
			 * the top, not spread down the height of the row. Spread, they
			 * read as three unrelated things adrift in a column; a line's own
			 * controls belong beside its first line.
			 *
			 * 20px at the top brings the bubble level with that first line.
			 * The description here is a bordered field, so its first line sits
			 * lower than the bare text on the client's copy does.
			 */
			/*
			 * The whole gutter lifted out of the flow, and the column it was in
			 * closed up behind it.
			 *
			 * Three glyphs stacked in a column come to 59px, and they were
			 * setting the height of every short line on the screen: a one-line
			 * description is a 32px field, and it sat in a 97px row. Two thirds
			 * of that row was space held open for icons. Nothing is in the
			 * cell's flow now, so it measures nothing, and the description
			 * takes the table's own left edge — level with the heading bar
			 * above it, the same as on the client's copy.
			 *
			 * The cell stays as the containing block the three hang off. They
			 * sit in the sheet's left margin, in the strip document.css keeps
			 * clear for them.
			 */
			.pr-sheet-edit .pr-items td.pr-c-note {
				position: relative;
				width: 0;
				padding: 0;
			}
			.pr-sheet-edit .pr-gutter { display: block; }


			/*
			 * The handle, kept for the keyboard and hidden from everything
			 * else.
			 *
			 * Clipped rather than display:none, because a thing that is not
			 * displayed cannot be tabbed to — and the whole reason it is still
			 * here is that arrow-key reordering has nowhere else to live.
			 * Focus it and it appears, in the strip beside the line, where the
			 * bubble is.
			 */
			.pr-sheet-edit .pr-line-move {
				position: absolute;
				width: 1px;
				height: 1px;
				overflow: hidden;
				clip-path: inset( 50% );
			}

			.pr-sheet-edit .pr-line-move:focus-within {
				top: calc( 50% + 14px );
				right: calc( ( var(--doc-note-gutter) - var(--doc-note-size) ) / 2 );
				left: auto;
				width: var(--doc-note-size);
				height: auto;
				overflow: visible;
				clip-path: none;
				display: flex;
				align-items: center;
				justify-content: center;
			}

			/*
			 * The handle itself, for the one case that still shows it.
			 *
			 * The number that used to sit above it is gone: a line's position
			 * is where it is on the page, and a figure repeating that was
			 * furniture answering a question nobody asks.
			 */
			.pr-sheet-edit .pr-drag {
				display: flex;
				align-items: center;
				justify-content: center;
				width: var(--doc-note-size);
				height: 22px;
				margin: 0;
				padding: 0;
				border: 0;
				border-radius: 4px;
				background: var(--doc-accent-soft);
				color: var(--doc-accent-ink);
				line-height: 1;
				cursor: grab;
			}
			.pr-sheet-edit .pr-drag .dashicons { font-size: 16px; width: 16px; height: 16px; }

			/*
			 * And the line itself is what you take hold of. Only where there
			 * is nothing else to take hold of: over a field, the pointer says
			 * what that field does.
			 */
			.pr-sheet-edit .pr-line > tr.pr-has-gutter > td { cursor: grab; }
			.pr-sheet-edit .pr-line input,
			.pr-sheet-edit .pr-line textarea,
			.pr-sheet-edit .pr-line select,
			.pr-sheet-edit .pr-line [contenteditable] { cursor: auto; }
			.pr-sheet-edit .pr-line button,
			.pr-sheet-edit .pr-line a { cursor: pointer; }

			/*
			 * The heading sits over the value, not over the box around it.
			 *
			 * A field's text stops short of its own right edge by whatever the
			 * field wraps it in, so the figures sat nine pixels inside their
			 * headings while the amount — which is plain text and has no box —
			 * lined up exactly. The heading takes the same inset the field
			 * gives its value: 9 for a text field, 8 of padding and a pixel of
			 * border, and 21 for the tax select, which wants another 12 for
			 * its arrow.
			 */
			.pr-sheet-edit .pr-items .pr-section-head th.pr-c-num:not( :last-child ):not( .pr-c-qty ):not( .pr-c-unit ) { padding-right: 9px; }
			.pr-sheet-edit .pr-items .pr-section-head th.pr-c-tax:not( :last-child ) { padding-right: 21px; }
			/* An expense is one figure: its quantity is always one, and the box that says so is put away. */
			.pr-sheet-edit .pr-items > tbody.pr-kind-expense td.pr-c-qty > * { visibility: hidden; }
			.pr-editor { position: relative; }
			.pr-sheet-edit .pr-line-description {
				min-height: 1.5em;
				padding: 5px 8px;
				background: var(--doc-sheet);
				border: 1px solid var(--doc-rule);
				border-radius: 4px;
				outline: none;
				overflow-wrap: anywhere;
			}
			.pr-sheet-edit .pr-line-description:hover { border-color: var(--doc-accent-edge); }
			.pr-sheet-edit .pr-editor:focus-within .pr-line-description {
				border-color: var(--doc-accent);
				background: var(--doc-sheet);
				box-shadow: 0 0 0 1px var(--doc-accent);
			}
			/* Over the box, as the notes' is, so an emptied description keeps its caret on the first line. */
			.pr-sheet-edit .pr-line-description { position: relative; }
			.pr-sheet-edit .pr-line-description:empty::before,
			.pr-sheet-edit .pr-line-description.pr-editor-empty::before {
				content: attr(data-placeholder);
				position: absolute;
				pointer-events: none;
				color: var(--doc-faint);
			}
			/*
			 * Space between the paragraphs of a description without spacing
			 * out a list. Line height cannot do this — it applies to every
			 * line box, so loosening the prose loosens the bullets by the same
			 * amount. The gap belongs to the block, which list items do not
			 * use between themselves.
			 */
			.pr-sheet-edit .pr-line-description p,
			.pr-sheet-edit .pr-line-description div { margin: 0 0 10px; }
			.pr-sheet-edit .pr-line-description > :last-child { margin-bottom: 0; }

			/*
			 * The discount, under the description — where the client reads its
			 * result, "Less 15% discount" beneath the line it came off.
			 *
			 * With none set it costs no height at all: the box is collapsed and
			 * the offer to add one is laid into the line's own bottom padding,
			 * inked in only while the pointer or the keyboard is on the line,
			 * so nothing below it moves.
			 */

			/*
			 * The Unit column: there on every line, since a line can become a
			 * product at any moment, and shown once one is.
			 */
			.pr-sheet-edit .pr-items .pr-c-unit { display: none; }
			.pr-sheet-edit .pr-items:has( > tbody.pr-kind-product ) .pr-c-unit { display: table-cell; }
			.pr-sheet-edit .pr-items .pr-section-head th.pr-c-unit { text-align: center; }
			body.polite-reminder-admin .pr-sheet-edit .pr-items td.pr-c-unit .pr-f { width: 72px; text-align: left; }
			.pr-sheet-edit .pr-unit-label {
				position: absolute;
				width: 1px;
				height: 1px;
				overflow: hidden;
				clip-path: inset( 50% );
			}

			/*
			 * A section is taken hold of by its header, as a line is by the
			 * line. Its handle is for the keyboard, unseen until focused, in
			 * the strip the bubbles are in.
			 */
			.pr-sheet-edit .pr-section-head tr.pr-section-row { cursor: grab; }
			.pr-sheet-edit .pr-section-head th.pr-c-desc { position: relative; }
			.pr-sheet-edit .pr-section-move {
				position: absolute;
				width: 1px;
				height: 1px;
				overflow: hidden;
				clip-path: inset( 50% );
			}
			.pr-sheet-edit .pr-section-move:focus-within {
				top: 50%;
				/* Where a line's handle is: centred in the bubbles' strip, past the header's 1px edge. */
				left: calc( -1 * ( var(--doc-note-gutter) + var(--doc-note-size) ) / 2 - 1px );
				width: var(--doc-note-size);
				height: auto;
				overflow: visible;
				clip-path: none;
				transform: translateY( -50% );
			}

			/*
			 * A line's discount, on a row of its own inside the line's box
			 * (the owner, 24 Nov 2026): the figure under the description, what
			 * it takes off under the amount. The two rows share one box, so
			 * the line's bottom edge and the discount's top edge go.
			 */
			.pr-sheet-edit .pr-line > tr:has( + tr.pr-discount-row:not( [hidden] ) ) > td:not( .pr-c-note ) { border-bottom: 0; padding-bottom: 8px; }
			.pr-sheet-edit .pr-line > tr:has( + tr.pr-discount-row:not( [hidden] ) ) > td.pr-c-desc { border-bottom-left-radius: 0; }
			.pr-sheet-edit .pr-line > tr:has( + tr.pr-discount-row:not( [hidden] ) ) > td:last-child { border-bottom-right-radius: 0; }
			.pr-sheet-edit .pr-line > tr.pr-discount-row > td:not( .pr-c-note ) { border-top: 0; padding-top: 0; vertical-align: middle; }
			/* Hidden means hidden, whatever display a phone's layout gives a row. */
			.pr-sheet-edit .pr-line > tr.pr-discount-row[hidden] { display: none !important; }
			.pr-sheet-edit .pr-line > tr.pr-discount-row > td.pr-c-desc { border-top-left-radius: 0; }
			.pr-sheet-edit .pr-line > tr.pr-discount-row > td:last-child { border-top-right-radius: 0; }
			.pr-sheet-edit .pr-line-discount-total { font-weight: 400; color: var(--doc-muted); font-variant-numeric: tabular-nums; }
			/*
			 * Each row's padding is lopsided now — the line's 8 under, the
			 * discount's none over — so the buttons, centred on their cells,
			 * are moved back level with the figures beside them.
			 */
			.pr-sheet-edit .pr-line > tr:has( + tr.pr-discount-row:not( [hidden] ) ) .pr-line-menu-button { top: calc( 50% - 11px ); }
			.pr-sheet-edit .pr-line > tr:has( + tr.pr-discount-row:not( [hidden] ) ) .pr-line-bin { top: calc( 50% + 19px ); }
			.pr-sheet-edit .pr-discount-row .pr-remove-discount { top: calc( 50% - 8px ); }

			.pr-sheet-edit .pr-line-discount { display: inline-flex; align-items: center; gap: 8px; margin: 0; font-size: 13px; color: var(--doc-muted); }
			.pr-sheet-edit .pr-discount-box { display: inline-flex; align-items: stretch; }
			body.polite-reminder-admin .pr-sheet-edit .pr-line-discount-value {
				width: 64px;
				height: 30px;
				min-height: 30px;
				text-align: right;
				font-variant-numeric: tabular-nums;
				border-radius: 4px 0 0 4px;
				color: var(--doc-ink);
			}
			/* Percent or amount, both in view, the one in use filled. */
			.pr-sheet-edit .pr-discount-units { display: inline-flex; }
			body.polite-reminder-admin .pr-sheet-edit .pr-discount-unit {
				width: 28px;
				min-height: 30px;
				padding: 0;
				border: 1px solid var(--doc-rule);
				border-left: 0;
				border-radius: 0;
				background-color: var(--doc-band);
				color: var(--doc-muted);
				font-size: 12px;
				line-height: 1;
				cursor: pointer;
			}
			body.polite-reminder-admin .pr-sheet-edit .pr-discount-unit:last-child { border-radius: 0 4px 4px 0; }
			body.polite-reminder-admin .pr-sheet-edit .pr-discount-unit[aria-pressed="true"] { background-color: var(--doc-accent); border-color: var(--doc-accent); color: #fff; cursor: default; }
			.pr-sheet-edit .pr-discount-unit[aria-pressed="false"]:hover { background-color: var(--doc-accent-soft); color: var(--doc-accent-ink); }
			.pr-sheet-edit .pr-discount-unit:focus-visible { position: relative; outline: 2px solid var(--doc-accent); outline-offset: 1px; }
			.pr-sheet-edit .pr-line-description ul,
			.pr-sheet-edit .pr-line-description ol { margin: 0 0 10px; padding-left: 22px; }
			.pr-sheet-edit .pr-line-description ul { list-style: disc; }
			.pr-sheet-edit .pr-line-description ol { list-style: decimal; }
			.pr-sheet-edit .pr-line-description li { margin: 0; }
			.pr-sheet-edit .pr-line-description img { max-width: 100%; height: auto; border-radius: 4px; }
			.pr-sheet-edit .pr-line-description a { color: var(--doc-accent-ink); }

			.pr-editor-tools {
				position: absolute;
				top: -15px;
				right: 0;
				z-index: 5;
				display: none;
				padding: 2px 3px;
				background: var(--doc-sheet);
				border: 1px solid var(--doc-line);
				border-radius: 4px;
				box-shadow: 0 2px 6px rgba(0,0,0,.12);
			}
			.pr-editor:focus-within .pr-editor-tools { display: flex; }
			.pr-editor-button {
				padding: 3px 5px;
				border: 0;
				border-radius: 3px;
				background: none;
				color: var(--doc-muted);
				line-height: 1;
				cursor: pointer;
			}
			.pr-editor-button:hover { background: var(--doc-accent-soft); color: var(--doc-accent-ink); }
			.pr-editor-button:focus { outline: 1px solid var(--doc-accent); outline-offset: -1px; }
			.pr-editor-button .dashicons { font-size: 16px; width: 16px; height: 16px; }

			/* --- Notes and terms, written the way descriptions are ---------
			 *
			 * The same contenteditable region, so a list of conditions can be
			 * a list. The two places it appears differ in size and ground: on
			 * the document it is a block of the document, in the panel beside
			 * it a field in a panel.
			 */
			.pr-rich {
				min-height: 1.5em;
				outline: none;
				overflow-wrap: anywhere;
			}

			/*
			 * Laid over the box, not in it. Emptied, the box still holds an
			 * empty paragraph for the caret, and a placeholder in the flow sat
			 * on the first line and pushed that paragraph — and the caret — to
			 * the second.
			 */
			.pr-rich { position: relative; }
			.pr-rich:empty::before,
			.pr-rich.pr-editor-empty::before {
				content: attr(data-placeholder);
				position: absolute;
				pointer-events: none;
				color: var(--doc-faint);
			}

			/*
			 * Space between paragraphs without spacing out a list — the same
			 * reasoning as the descriptions above: line height applies to
			 * every line box, so loosening the prose loosens the bullets by
			 * the same amount.
			 */
			.pr-rich p, .pr-rich div { margin: 0 0 10px; }
			.pr-rich > :last-child { margin-bottom: 0; }
			.pr-rich ul, .pr-rich ol { margin: 0 0 10px; padding-left: 22px; }
			.pr-rich ul { list-style: disc; }
			.pr-rich ol { list-style: decimal; }
			.pr-rich li { margin: 0; }
			.pr-rich a { color: var(--doc-accent-ink); }

			/* On the document. */
			body.polite-reminder-admin .pr-sheet-edit .pr-prose-rich .pr-rich {
				min-height: 4.6em;
				padding: 8px 10px;
				background: var(--doc-sheet);
				border: 1px solid var(--doc-rule);
				border-radius: 4px;
				color: var(--doc-body);
			}

			body.polite-reminder-admin .pr-sheet-edit .pr-prose-rich .pr-rich:hover { border-color: var(--doc-accent-edge); }
			body.polite-reminder-admin .pr-sheet-edit .pr-prose-rich:focus-within .pr-rich {
				border-color: var(--doc-accent);
				box-shadow: 0 0 0 1px var(--doc-accent);
			}

			/* And in the panel. */
			.pr-wording-rich .pr-rich {
				min-height: 5.5em;
				padding: 8px 10px;
				border: 1px solid var(--pr-line);
				border-radius: 4px;
				background: var(--pr-surface);
				font-size: 13px;
				line-height: 1.5;
				color: var(--pr-text-body);
			}

			.pr-wording-rich .pr-rich.pr-editor-empty::before { color: var(--pr-text-faint); }
			.pr-wording-rich:focus-within .pr-rich {
				border-color: var(--pr-accent);
				box-shadow: 0 0 0 1px var(--pr-accent);
			}

			/*
			 * The toolbar hangs over the top edge of the box it belongs to.
			 * Above the panel's box is the line saying which wording is in
			 * force, which is shorter than a line of the document — so it sits
			 * a little lower here.
			 */
			.pr-wording-rich .pr-editor-tools { top: -13px; }

			/* Carried, not shown: it is what the save reads. */
			.pr-rich-value { display: none; }

			/*
			 * The default, behind the box that would replace it.
			 *
			 * One grid cell holding both, so the box is as tall as whichever
			 * is taller — the default it is showing through, or what is being
			 * typed over it. Two absolutely positioned layers cannot do that:
			 * one of them has to be out of flow, and then nothing measures.
			 */
			.pr-rich-stack { display: grid; }
			.pr-rich-stack > * { grid-area: 1 / 1; }

			.pr-rich-ghost {
				pointer-events: none;
				color: var(--pr-text-fainter);
			}

			/*
			 * Gone the moment there is anything of this document's own to
			 * read. Visibility rather than display, so it keeps holding the
			 * box open at the height it had — a box that jumped shorter on the
			 * first keystroke and back on the last would be a box that flinches.
			 */
			.pr-rich-stack:has( .pr-rich:not( .pr-editor-empty ) ) .pr-rich-ghost { visibility: hidden; }

			/*
			 * The ghost is laid out where the words would be, so it takes the
			 * region's own padding and spacing rather than its container's.
			 */
			body.polite-reminder-admin .pr-sheet-edit .pr-prose-rich .pr-rich-ghost { padding: 8px 10px; }
			.pr-wording-rich .pr-rich-ghost { padding: 8px 10px; font-size: 13px; line-height: 1.5; }

			.pr-rich-ghost p { margin: 0 0 10px; }
			.pr-rich-ghost > :last-child { margin-bottom: 0; }
			.pr-rich-ghost ul, .pr-rich-ghost ol { margin: 0 0 10px; padding-left: 22px; }
			.pr-rich-ghost ul { list-style: disc; }
			.pr-rich-ghost ol { list-style: decimal; }

			/*
			 * The region sits over the ghost, so it cannot have a ground of
			 * its own to hide it behind. The edge moves to the pair.
			 */
			body.polite-reminder-admin .pr-sheet-edit .pr-prose-rich .pr-rich-stack:has( .pr-rich-ghost ) .pr-rich,
			.pr-wording-rich .pr-rich-stack:has( .pr-rich-ghost ) .pr-rich { background: none; border-color: transparent; }

			body.polite-reminder-admin .pr-sheet-edit .pr-prose-rich .pr-rich-stack:has( .pr-rich-ghost ) {
				background: var(--doc-sheet);
				border: 1px solid var(--doc-rule);
				border-radius: 4px;
			}

			.pr-wording-rich .pr-rich-stack:has( .pr-rich-ghost ) {
				border: 1px solid var(--pr-line);
				border-radius: 4px;
				background: var(--pr-surface);
			}

			body.polite-reminder-admin .pr-sheet-edit .pr-prose-rich .pr-rich-stack:has( .pr-rich-ghost ):focus-within {
				border-color: var(--doc-accent);
				box-shadow: 0 0 0 1px var(--doc-accent);
			}

			.pr-wording-rich .pr-rich-stack:has( .pr-rich-ghost ):focus-within {
				border-color: var(--pr-accent);
				box-shadow: 0 0 0 1px var(--pr-accent);
			}

			/*
			 * The discount is off this screen for now. Its values still ride
			 * along in hidden fields — see DocumentEditor::discount() — so the
			 * totals and the client's copy are unchanged; there is simply
			 * nothing here to style.
			 */

			/*
			 * And the tax column, on the same rule. Almost every estimate is
			 * at one rate throughout, and this was the widest column on the
			 * table repeating "VAT 20%" down every line — 100px of the 768 the
			 * document has, to say once what it said four times.
			 */
			.pr-sheet-edit .pr-items:not(.pr-shows-taxes) .pr-c-tax { display: none; }
			.pr-sheet-edit .pr-field { display: inline-flex; align-items: stretch; }

			/*
			 * The figures. The gap between columns is generous on a document
			 * being read, where the numbers are short; here they are boxes,
			 * and the same gap pushed the table past the sheet.
			 */
			.pr-sheet-edit td.pr-c-num, .pr-sheet-edit th.pr-c-num { vertical-align: top; }
			.pr-sheet-edit .pr-items td.pr-c-num { padding-left: 10px; }

			/*
			 * And the heading takes the same inset as the cells under it. The
			 * client's copy insets both by 22px; here the cells were narrowed to
			 * 10 and the heading was not, so a centred quantity sat six pixels —
			 * half the difference — to the left of the word above it.
			 */
			.pr-sheet-edit .pr-items .pr-section-head th.pr-c-num { padding-left: 10px; }
			/*
			 * A width, not 100%. The description column is `width: 100%`, so
			 * every other column shrinks to its contents — and a field asking
			 * for 100% of a column that is sizing itself from the field is
			 * circular. It resolved to 28px, which fits neither a quantity nor
			 * a rate.
			 */
			/*
			 * A box wide enough to type a rate into is much wider than the
			 * rate, and five of them across a line is how the figures came to
			 * take more of the document than the description. So the column is
			 * sized by a copy of the value — the same string the client's page
			 * prints there — and the field is laid over the top of it.
			 *
			 * The copy is hidden rather than removed: a table column takes its
			 * width from what is in the flow, and the field is not. Absolutely
			 * positioned, it measures nothing and so costs nothing.
			 */
			/*
			 * Widths measured against what they hold.
			 *
			 * There was a cleverer arrangement here: the column sized by a
			 * hidden copy of the value, with the field laid over the top, so a
			 * column cost only as much as its number. It worked, and it was
			 * the most fragile thing on the screen — two elements to keep in
			 * step, a measuring stick that had to carry the field's own
			 * padding and border, and columns that walked as you typed until
			 * three more rules stopped them. All of it existed to fit a form
			 * inside a reading layout. The sheet is allowed to be wider than
			 * the page it makes now, so none of it has to.
			 *
			 * "1250.00" is 53px of tabular figures and the box adds 18, so 72.
			 * Quantities are shorter and get less.
			 */
			/* Centred, like the column it sits in. */
			body.polite-reminder-admin .pr-sheet-edit .pr-line-quantity { width: 60px; text-align: center; }
			body.polite-reminder-admin .pr-sheet-edit .pr-line-rate { width: 72px; }
			/* The rate is money and goes right; the quantity is centred above. */
			body.polite-reminder-admin .pr-sheet-edit .pr-line-rate { text-align: right; }
			body.polite-reminder-admin .pr-sheet-edit .pr-line-quantity,
			body.polite-reminder-admin .pr-sheet-edit .pr-line-rate { font-variant-numeric: tabular-nums; }


			/*
			 * 90, not 104. "VAT 20%" is 56px of text, and the arrow and the
			 * padding want 32 more; at 78 it rendered as "VAT 20" and a
			 * select does not report that as overflow, so nothing but
			 * measuring the label would have caught it.
			 */
			/*
			 * Right-aligned, like every other figure on the line.
			 *
			 * A select's text starts at its left edge by default, so this one
			 * value sat hard left with 26px of nothing between it and the
			 * arrow while the rate, the quantity and the amount beside it all
			 * sat against their right. "VAT 20%" is 56px of text, the arrow
			 * wants 20 and the padding 8, so 86 is the box that holds it.
			 */
			body.polite-reminder-admin .pr-sheet-edit .pr-line-tax {
				width: 86px;
				min-height: 0;
				padding: 5px 20px 5px 8px;
				text-align: right;
				font: inherit;
				color: inherit;
				border: 1px solid var(--doc-rule);
				border-radius: 4px;
				box-shadow: none;
				/*
				 * background-color, not the shorthand: WordPress paints the
				 * dropdown arrow on a select as a background image, and the
				 * shorthand takes it off.
				 */
				background-color: var(--doc-sheet);
			}
			body.polite-reminder-admin .pr-sheet-edit .pr-line-tax:hover { border-color: var(--doc-accent-edge); }
			body.polite-reminder-admin .pr-sheet-edit .pr-line-tax:focus {
				border-color: var(--doc-accent);
				background-color: var(--doc-sheet);
				box-shadow: 0 0 0 1px var(--doc-accent);
			}

			/*
			 * The amount, and the button that takes the line off. The button
			 * is only there when the pointer is on the line it would remove —
			 * a column of crosses down the side of a document is the loudest
			 * thing on the page and the one least often wanted.
			 */
			/*
			 * The table's height rounds up a fraction of a pixel past its own
			 * box, and a box that scrolls sideways is not allowed to be
			 * `visible` vertically — CSS turns that into `auto` — so one
			 * rounded pixel put a full-height scrollbar down the side of the
			 * lines. Nothing here needs to escape upwards: the description's
			 * formatting toolbar is the only thing that tries, and it stays
			 * inside the table on the first line as well as the last.
			 */
			.pr-sheet-edit .pr-items-wrap { overflow-y: hidden; }

			/*
			 * On a phone, a line is two rows (D13): what it is across the top,
			 * then the rate, the quantity and the amount under it. As a table
			 * the amount ran off the right of the screen. The line's box moves
			 * from its cells to the row, since the cells are no longer a row.
			 */
			@media screen and (max-width: 600px) {
				.pr-sheet-edit .pr-items-wrap { overflow: visible; padding-right: 0; margin-right: 0; }
				.pr-sheet-edit .pr-items,
				.pr-sheet-edit .pr-items > tbody { display: block; width: 100%; }

				.pr-sheet-edit .pr-items > .pr-section-head > tr.pr-section-row,
				.pr-sheet-edit .pr-items > tbody > tr:has( > td.pr-c-desc ) {
					display: grid;
					/* The amount wider than the two it is worked out from: it is the longest figure, and has the cross beside it. */
					grid-template-columns: 24px minmax( 0, 1fr ) minmax( 0, .75fr ) minmax( 0, 1.4fr );
					column-gap: 8px;
					padding: 0 10px;
				}

				/* The section's name over its column heads, in the one band. */
				.pr-sheet-edit .pr-items > .pr-section-head > tr.pr-section-row { row-gap: 6px; padding-block: 8px; border-radius: 7px; background: var(--doc-band); }
				.pr-sheet-edit .pr-items > .pr-section-head th { padding: 0 !important; border: 0 !important; border-radius: 0 !important; background: none !important; }
				.pr-sheet-edit .pr-items > .pr-section-head th.pr-c-desc { grid-column: 1 / -1; grid-row: 1; }
				.pr-sheet-edit .pr-items > .pr-section-head th.pr-c-unit,
				.pr-sheet-edit .pr-items > .pr-section-head th.pr-c-tax { display: none; }
				.pr-sheet-edit .pr-items > .pr-section-head th:nth-child( 2 ) { grid-column: 2; grid-row: 2; }
				.pr-sheet-edit .pr-items > .pr-section-head th.pr-c-qty { grid-column: 3; grid-row: 2; text-align: center; }
				.pr-sheet-edit .pr-items > .pr-section-head th:last-child { grid-column: 4; grid-row: 2; }

				.pr-sheet-edit .pr-items > tbody > tr:has( > td.pr-c-desc ) {
					row-gap: 8px;
					padding-block: 10px;
					border: 1px solid var(--doc-line);
					border-radius: 7px;
					background: var(--doc-tint);
				}
				.pr-sheet-edit .pr-items > tbody > tr:has( > td.pr-c-desc ) > td {
					display: block;
					padding: 0 !important;
					border: 0 !important;
					border-radius: 0 !important;
					background: none !important;
					min-width: 0;
				}
				.pr-sheet-edit .pr-items td.pr-c-note { grid-column: 1; grid-row: 1 / span 3; }
				.pr-sheet-edit .pr-items td.pr-c-desc { grid-column: 2 / -1; grid-row: 1; }
				.pr-sheet-edit .pr-items td.pr-c-desc + td { grid-column: 2; grid-row: 2; }
				.pr-sheet-edit .pr-items td.pr-c-qty { grid-column: 3; grid-row: 2; }
				/* A product's unit under its figures, with its name beside it. */
				.pr-sheet-edit .pr-items:has( > tbody.pr-kind-product ) td.pr-c-unit { display: flex; align-items: center; gap: 8px; grid-column: 2 / -1; grid-row: 3; }
				.pr-sheet-edit .pr-items td.pr-c-unit:empty { display: none !important; }
				.pr-sheet-edit .pr-unit-label { position: static; width: auto; height: auto; overflow: visible; clip-path: none; font-size: 13px; color: var(--doc-muted); }
				body.polite-reminder-admin .pr-sheet-edit .pr-items td.pr-c-unit .pr-f { width: 130px; flex: none; }
				.pr-sheet-edit .pr-items td.pr-c-tax { grid-column: 2 / -1; grid-row: 4; }
				.pr-sheet-edit .pr-items > tbody > tr > td:last-child:not( :first-child ) { grid-column: 4; grid-row: 2; align-self: center; position: relative; padding-right: 30px !important; }
				/* The ⋯ and the discount's cross, inside the line's box rather than hanging off the screen. */
				.pr-sheet-edit .pr-items td .pr-line-menu-button,
				.pr-sheet-edit .pr-items td .pr-line-bin,
				.pr-sheet-edit .pr-items td .pr-remove-discount { left: auto; right: 0; margin-left: 0; }

				/* The discount under the line, in its box: the figure, then what it takes off. */
				.pr-sheet-edit .pr-items > tbody > tr:has( + tr.pr-discount-row:not( [hidden] ) ) { border-bottom: 0; border-bottom-left-radius: 0; border-bottom-right-radius: 0; padding-bottom: 4px; }
				.pr-sheet-edit .pr-items > tbody > tr.pr-discount-row:has( > td.pr-c-desc ) { border-top: 0; border-top-left-radius: 0; border-top-right-radius: 0; padding-top: 4px; }
				.pr-sheet-edit .pr-items > tbody > tr.pr-discount-row > td.pr-c-note,
				.pr-sheet-edit .pr-items > tbody > tr.pr-discount-row > td:empty { display: none !important; }
				.pr-sheet-edit .pr-items tr.pr-discount-row td.pr-c-desc { grid-column: 2 / 4; align-self: center; }
				.pr-sheet-edit .pr-items > tbody > tr.pr-discount-row > td:last-child:not( :first-child ) { grid-row: 1; }
				body.polite-reminder-admin .pr-sheet-edit .pr-line-discount-value { width: 52px; }

				.pr-sheet-edit .pr-items > tbody > tr:not( :has( > td.pr-c-desc ) ):not( .pr-section-row ):not( [hidden] ),
				.pr-sheet-edit .pr-items > tbody > tr:not( :has( > td.pr-c-desc ) ):not( .pr-section-row ):not( [hidden] ) > td { display: block; }

				/* Each figure fills its column, so the heads above line up with them. */
				.pr-sheet-edit .pr-items td.pr-c-num .pr-f { width: 100%; }

				.pr-sheet-edit .pr-items > .pr-section-head th.pr-c-num:not( .pr-c-qty ) { text-align: right; }
				.pr-sheet-edit .pr-items > .pr-section-head th:last-child { padding-right: 30px !important; }
			}

			/*
			 * Room for the cross inside the cell. It hung 22px off the right
			 * of the table before, which is 22px of overflow — and a wrapper
			 * that scrolls sideways rather than a button that sits outside a
			 * document. Nothing is allowed out there.
			 */
			.pr-sheet-edit .pr-items td.pr-c-num:last-child { position: relative; padding-right: 30px; }
			.pr-sheet-edit .pr-items th.pr-c-num:last-child { padding-right: 30px; }
			/*
			 * Level with the fields beside it, though it is not one — and wide
			 * enough not to move.
			 *
			 * The amount is worked out as you type, so it is the one figure on
			 * the line that changes width without being touched: £180.00 to
			 * £22,500.00 pushed the description in by twelve pixels mid-word.
			 * 68px holds anything up to £9,999.99, which is where these stop
			 * being estimates and start being contracts; past that it settles
			 * once and stays.
			 */
			.pr-sheet-edit .pr-line-total {
				display: block;
				min-width: 68px;
				padding: 6px 0;
				font-weight: 600;
			}
			.pr-sheet-edit .pr-line-unreadable { color: var(--pr-red-ink); font-weight: 400; }
			/*
			 * Outside the line, on the right — the mirror of the note
			 * bubble on the left, and the same arrangement the attachments
			 * use. It was in the line's top right corner, inside the tint,
			 * which put a destructive control in among the figures and made
			 * the box's own corner mean two things.
			 *
			 * Hung off the last cell, which the strip on that side is kept
			 * clear for. Level with the middle of the line, like the bubble.
			 */
			.pr-sheet-edit .pr-items td:last-child { position: relative; }

			/*
			 * Shown when the pointer is on the line, not always.
			 *
			 * Fifteen crosses standing in the margin of a fifteen-line
			 * quotation is a column of delete buttons — permanently in view,
			 * at the far right of the page, which is where the pointer travels
			 * on its way to the scrollbar. The cross beside an attached file
			 * does the same, for the same reason and so that two controls in
			 * one column behave alike.
			 *
			 * It also stopped the cross and the note bubble reading as a
			 * matched pair. They were the same size at the same inset, mirrored
			 * across the sheet, which says they are the same kind of thing:
			 * one opens a thread, the other destroys a line and every
			 * message on it.
			 *
			 * Opacity, not display, so it stays in the tab order — and it
			 * appears on focus, because a control you can reach and cannot see
			 * is worse than one you cannot reach.
			 */
			.pr-sheet-edit .pr-line-menu-button,
			.pr-sheet-edit .pr-line-bin,
			.pr-sheet-edit .pr-remove-discount {
				opacity: 0;
				transition: opacity .12s ease, background-color .12s, border-color .12s, color .12s;
				position: absolute;
				left: 100%;
				top: 50%;
				transform: translateY( -50% );
				/*
				 * Ten of air, and one for the cell's own right border.
				 *
				 * left:100% is the padding box, not the border box, so the
				 * border is a pixel this does not count — which put this cross
				 * one pixel left of the one beside an attached file, where the
				 * row it hangs off has no border to lose.
				 */
				margin-left: 11px;
				display: flex;
				align-items: center;
				justify-content: center;
				width: 26px;
				height: 26px;
				padding: 0;
				border: 1px solid transparent;
				border-radius: 5px;
				background: none;
				color: var(--doc-faint);
				line-height: 1;
				cursor: pointer;
			}

			/* The ⋯ and the bin, one over the other, about the middle of the line. */
			.pr-sheet-edit .pr-line-menu-button { top: calc( 50% - 15px ); }
			.pr-sheet-edit .pr-line-bin { top: calc( 50% + 15px ); }

			.pr-sheet-edit .pr-line:hover .pr-line-menu-button,
			.pr-sheet-edit .pr-line:focus-within .pr-line-menu-button,
			.pr-sheet-edit .pr-line:hover .pr-line-bin,
			.pr-sheet-edit .pr-line:focus-within .pr-line-bin,
			.pr-sheet-edit .pr-line-menu-button[aria-expanded="true"],
			.pr-sheet-edit .pr-line:hover .pr-remove-discount,
			.pr-sheet-edit .pr-line:focus-within .pr-remove-discount { opacity: 1; }

			/* The ⋯ only opens a menu, so it is not red; the menu's Remove is. */
			.pr-sheet-edit .pr-line-menu-button:hover,
			.pr-sheet-edit .pr-line-menu-button[aria-expanded="true"] {
				background: var(--doc-band);
				border-color: var(--doc-rule);
				color: var(--doc-ink);
			}
			.pr-sheet-edit .pr-line-bin:hover,
			.pr-sheet-edit .pr-remove-discount:hover {
				background: var(--pr-red-chip);
				border-color: var(--pr-red-edge-soft);
				color: var(--pr-danger);
			}

			/* The same, for the cross beside an attached file. */
			.pr-sheet-edit .pr-doc-file-drop:hover {
				background: var(--pr-red-chip);
				border-color: var(--pr-red-edge-soft);
				color: var(--pr-danger);
			}

			.pr-sheet-edit .pr-line-menu-button:focus-visible,
			.pr-sheet-edit .pr-line-bin:focus-visible,
			.pr-sheet-edit .pr-remove-discount:focus-visible { opacity: 1; outline: 2px solid var(--doc-accent); outline-offset: 1px; }

			/*
			 * The whole line goes red under the cross, so what is about to go
			 * is the thing you are looking at rather than something you work
			 * out from where the pointer is. The thread goes with it,
			 * because deleting the line deletes that too.
			 *
			 * :has(), which is what lets a row react to a button inside it.
			 * The alternative was a pair of listeners adding a class, for a
			 * thing that is purely a hover state and belongs in the
			 * stylesheet.
			 */
			.pr-sheet-edit .pr-line.pr-line-doomed > tr:not( .pr-line-gap ):not( .pr-note-row ) > td:not( .pr-c-note ) {
				background: var(--pr-red-bg);
				border-color: var(--pr-red-edge-soft);
			}

			/*
			 * The fields keep their own ground. A row of white boxes on red
			 * reads as the line being marked; tinting them too reads as the
			 * page having gone wrong.
			 */
			.pr-sheet-edit .pr-line.pr-line-doomed .pr-line-total { color: var(--pr-red-ink); }
			.pr-sheet-edit .pr-line-menu-button .dashicons,
			.pr-sheet-edit .pr-line-bin .dashicons,
			.pr-sheet-edit .pr-remove-discount .dashicons { font-size: 16px; width: 16px; height: 16px; }

			/* --- Moving a line --------------------------------------- */

			.pr-sheet-edit .pr-line-dragging { opacity: .4; }
			.pr-sheet-edit .pr-line-dragging .pr-drag { cursor: grabbing; }
			.pr-line-placeholder td {
				padding: 0;
				border: 1px dashed var(--doc-rule);
				border-radius: var(--doc-radius-sm);
				background: var(--doc-accent-soft);
			}
			/* The dragged copy, lifted off the page. */
			.pr-sheet-edit .pr-line-helper {
				z-index: 100;
				background: var(--doc-sheet);
				box-shadow: 0 6px 20px rgba(0,0,0,.18);
				cursor: grabbing;
			}
			/* Nothing to reveal on a copy nobody can type into. */
			.pr-sheet-edit .pr-line-helper .pr-editor-tools,
			.pr-sheet-edit .pr-line-helper .pr-line-menu-button,
			.pr-sheet-edit .pr-line-helper .pr-line-bin,
			.pr-sheet-edit .pr-line-helper .pr-remove-discount { display: none; }

			/* --- Adding one ------------------------------------------ */

			.pr-sheet-edit .pr-lines-actions {
				display: flex;
				align-items: center;
				justify-content: space-between;
				gap: 12px;
				margin: 12px 0 0;
			}
			/* Over WordPress's own .button, which would make it a block of text. */
			body.polite-reminder-admin .pr-sheet-edit .pr-add-line { display: inline-flex; align-items: center; gap: 4px; }
			body.polite-reminder-admin .pr-sheet-edit .pr-add-line .dashicons { font-size: 15px; width: 15px; height: 15px;
				line-height: 1; }
			body.polite-reminder-admin .pr-sheet-edit .pr-add-line .pr-add-line-caret { margin-left: 2px; font-size: 13px; width: 13px; height: 13px; }

			/* What can be added: the kinds of line, then anything else offered. */
			.pr-add-menu {
				position: fixed;
				z-index: 100000;
				min-width: 220px;
				margin: 0;
				padding: 6px 0;
				list-style: none;
				background: #fff;
				border: 1px solid #c3c4c7;
				border-radius: 4px;
				box-shadow: 0 6px 18px rgba(0,0,0,.12);
			}
			.pr-add-menu[hidden] { display: none; }
			.pr-add-menu li { margin: 0; }
			.pr-add-menu [role^="menuitem"] {
				display: block;
				width: 100%;
				padding: 8px 14px;
				border: 0;
				background: none;
				font-size: 13px;
				line-height: 18px;
				text-align: left;
				color: #1d2327;
				cursor: pointer;
			}
			.pr-add-menu [role^="menuitem"]:hover,
			.pr-add-menu [role^="menuitem"]:focus { background: #f0f6fc; outline: 0; }
			.pr-add-menu [role^="menuitem"]:focus-visible { box-shadow: inset 0 0 0 2px var(--wp-admin-theme-color, #2271b1); }
			.pr-add-menu .pr-add-menu-rule { margin: 6px 0; border-top: 1px solid #dcdcde; }
			.pr-add-menu [hidden] { display: none; }

			/* A line's own menu, from its ⋯: an icon to each, Remove in red. */
			.pr-line-menu { min-width: 180px; }
			.pr-line-menu [role^="menuitem"] { display: flex; align-items: center; gap: 8px; }
			.pr-line-menu [role^="menuitem"] .dashicons { font-size: 16px; width: 16px; height: 16px; color: #646970; }
			.pr-line-menu .pr-line-menu-remove,
			.pr-line-menu .pr-line-menu-remove .dashicons { color: var(--pr-danger, #b32d2e); }
			.pr-line-menu .pr-line-menu-remove:hover,
			.pr-line-menu .pr-line-menu-remove:focus { background: var(--pr-red-bg, #fcf0f1); }

			.pr-sheet-edit .pr-lines-options { display: flex; align-items: center; gap: 10px; }

			/* The document's rate, where the column it replaces would have been. */
			.pr-sheet-edit .pr-doc-tax-field { display: flex; align-items: center; gap: 6px; }
			.pr-sheet-edit .pr-doc-tax-field label { font-size: 12px; color: var(--doc-muted); }
			body.polite-reminder-admin .pr-sheet-edit .pr-doc-tax {
				min-height: 0;
				padding: 3px 24px 3px 8px;
				font-size: 12px;
				color: var(--doc-ink);
				border: 1px solid var(--doc-rule);
				border-radius: 4px;
				box-shadow: none;
				background-color: var(--doc-sheet);
			}
			body.polite-reminder-admin .pr-sheet-edit .pr-doc-tax:hover { border-color: var(--doc-accent-edge); }
			body.polite-reminder-admin .pr-sheet-edit .pr-doc-tax:focus {
				border-color: var(--doc-accent);
				box-shadow: 0 0 0 1px var(--doc-accent);
			}

			/* --- The thread on a line -------------------------------- */


			/* --- How the two columns share the width ----------------- */

			/*
			 * The document column stops at the document's width, and the
			 * sidebar takes what is left.
			 *
			 * The shared layout gives the first column every spare pixel and
			 * the sidebar a flat 300. The sheet is 880 and centres itself in
			 * whatever it is given, so on a wide screen the spare width was
			 * being spent twice over on nothing: a margin down the left of the
			 * document and a channel between it and the sidebar, some 400px
			 * each on a large monitor, while the panels stayed narrow.
			 *
			 * Capping the first track at the sheet's own width puts the two
			 * side by side, and the second takes everything after it — so the
			 * width that was being wasted between them is the sidebar's, and
			 * there is room for the things that belong there and are not there
			 * yet: what has been sent, what has been changed.
			 */
			/*
			 * One column, the document's width, everything under everything.
			 *
			 * The sidebar was a column of panels beside the sheet. This puts
			 * them below it instead, each on its own line and the same width as
			 * the document — so the screen reads top to bottom in one measure
			 * rather than as two things going on at once, and a panel has the
			 * whole width to lay a row of label and field across.
			 */
			.pr-estimate-form .pr-layout {
				grid-template-columns: minmax(0, 1fr);
				gap: 20px;
			}

			/*
			 * The document keeps its own width — 880, because that is what the
			 * client reads — and sits in the middle of the screen. The panels
			 * under it take the full width, so the page is a document with its
			 * details spread out beneath it.
			 */
			.pr-estimate-form .pr-sheet-edit { margin-left: auto; margin-right: auto; }

			/*
			 * And its top rule carries the status, in the ink the status is
			 * written in. The client's copy puts the brand accent here; there
			 * is one document there and no status to report, while here it is
			 * the one piece of the screen big enough to say where this one
			 * stands without spending a word on it.
			 *
			 * The ink and not the pastel. Five pixels of a badge's background
			 * colour against a white sheet is a line you have to be told is
			 * there — it was the pastel first, and it read as nothing at all.
			 */
			/*
			 * Each line is the colour of the button, not the colour the button
			 * is written in. The status control is a pale chip with dark ink on
			 * it; the line is a band of the same pale colour, so the two are the
			 * same green rather than two greens with no reason for there being
			 * two.
			 *
			 * It was the ink for a while because of a measurement taken against
			 * the wrong thing: the pale one is 1.3:1 against the white sheet,
			 * which sounds like nothing, but the line does not sit on the sheet.
			 * It sits at the top of it with the grey page behind, and it is a
			 * five-pixel band rather than a letterform — a contrast figure for
			 * text is the wrong tool for a stripe, and reading it as though it
			 * were the right one is what kept making this too dark.
			 */
			/*
			 * Draft takes the grey button's border rather than its fill. That
			 * fill is the page's own colour, so a draft's line would be the
			 * page showing through a gap — the one status whose line is not
			 * there at all, on the documents you look at most.
			 */
			.pr-sheet-edit.pr-tone-grey::before { background: var(--pr-line-strong); }
			.pr-sheet-edit.pr-tone-blue::before { background: var(--pr-blue-chip); }
			.pr-sheet-edit.pr-tone-green::before { background: var(--pr-green-chip); }
			.pr-sheet-edit.pr-tone-amber::before { background: var(--pr-amber-chip); }
			.pr-sheet-edit.pr-tone-red::before { background: var(--pr-red-chip); }
			.pr-sheet-edit.pr-tone-purple::before { background: var(--pr-purple-chip); }
			.pr-sheet-edit.pr-tone-teal::before { background: var(--pr-teal-chip); }

			/* --- When the screen is not wide enough ------------------ */

			/*
			 * The document's own breakpoints are no use here. They are keyed
			 * to the window, and on this screen the document is not in the
			 * window — it is in a column with an admin menu one side of it and
			 * a sidebar the other, which between them take some 516px. So the
			 * widths that matter are named again, in terms of the window, with
			 * that chrome added on.
			 *
			 * 1400 is where the two stop fitting side by side: 880 for the
			 * document, 24 between, the 280 the sidebar will not go below, and
			 * around 200 for the admin menu and the page's own margins. Below
			 * it the sidebar goes underneath rather than the document being
			 * squeezed narrower than the one the client reads — the document
			 * is the work.
			 */
			@media screen and (max-width: 1400px) {
				.pr-estimate-form .pr-layout { grid-template-columns: minmax(0, 1fr); }
			}

			/*
			 * The client's page changes shape at 760px. This is that same
			 * moment, 200px earlier, because that is what the menu and the
			 * page's own margins cost — so the two documents narrow at the
			 * same width rather than at the same window.
			 */
			@media screen and (max-width: 960px) {
				.pr-sheet-edit { padding: 32px 22px 26px; }
				.pr-sheet-edit .pr-summary { grid-template-columns: minmax(0, 1fr); gap: 28px 0; }
				.pr-sheet-edit .pr-head { flex-direction: column; align-items: flex-start; gap: 20px; }
				.pr-sheet-edit .pr-items { font-size: 13.5px; }
				.pr-sheet-edit .pr-items td { padding: 12px 0; }
				.pr-sheet-edit .pr-items td.pr-c-num,
				.pr-sheet-edit .pr-items .pr-section-head th.pr-c-num { padding-left: 9px; }
			}

			/* Clients list */
			.pr-zero { color: var(--pr-text-fainter); }
			.pr-people-link { font-size: 12px; }
			.pr-owed { color: var(--pr-amber-ink); }
			/*
			 * Sized to what goes in them (D18): two single figures had 104px
			 * each while the email broke mid-word and "2 months ago" wrapped.
			 */
			:where(.polite-reminder-admin) .column-estimates, :where(.polite-reminder-admin) .column-invoices { width: 64px; }
			:where(.polite-reminder-admin) .column-outstanding { width: 104px; }
			:where(.polite-reminder-admin) .wp-list-table .column-updated { width: 112px; white-space: nowrap; }
			/* Enough room that "Delete permanently" does not wrap under itself. */
			:where(.polite-reminder-admin) .column-name { width: 22%; min-width: 220px; }
			:where(.polite-reminder-admin) .column-contact { width: 24%; }
			:where(.polite-reminder-admin) .column-place { width: 104px; }
			/* An address too long for the column is cut short rather than broken mid-word; the whole of it is its title. */
			.pr-contact-email { display: inline-block; max-width: 100%; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; vertical-align: bottom; }
			.row-actions .pr-blocked { color: var(--pr-text-fainter); cursor: help;
				text-decoration: underline dotted; text-underline-offset: 2px; }

			/* Possible duplicates, above the form. */
			.pr-duplicates { padding: 10px 14px 12px; margin: 16px 0 0; }
			.pr-duplicates-title { margin: 0 0 8px; font-size: 14px; }
			.pr-duplicates-list { margin: 0; padding: 0; list-style: none;
				display: flex; flex-direction: column; gap: 4px; }
			.pr-duplicates-list .pr-history-body { font-size: 12px; }
			.pr-duplicates-action { margin: 10px 0 0; font-weight: 600; }
			/*
			 * Same two tints as the history, different meaning here: amber is
			 * the one to act on, blue the one to glance at. Named for what
			 * they mean on this panel rather than borrowing the class names
			 * from the history, which mean something else there.
			 */
			.pr-match-certain { background: var(--pr-amber-bg); border-left-color: var(--pr-amber-edge); }
			.pr-match-certain .pr-history-type { background: var(--pr-amber-chip); color: var(--pr-amber-ink); }
			.pr-match-possible { background: var(--pr-blue-bg); border-left-color: var(--pr-blue-edge); }
			.pr-match-possible .pr-history-type { background: var(--pr-blue-chip); color: var(--pr-blue-ink); }

			/* The sidebar version: same colours, one line each. */
			.pr-history-brief { gap: 3px; margin-bottom: 4px; }
			.pr-history-brief .pr-history-entry { padding: 6px 9px; }
			.pr-history-brief .pr-history-body { font-size: 12px; color: var(--pr-text-body);
				overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
			.pr-history-changes { margin: 2px 0 0; padding: 0; list-style: none; font-size: 13px; }
			.pr-history-changes li { margin: 0 0 2px; color: var(--pr-text-body); }
			.pr-history-field { font-weight: 600; color: var(--pr-text); }
			.pr-history-field::after { content: ":"; }
			.pr-history-from { color: var(--pr-text-muted); }
			.pr-history-arrow { color: var(--pr-text-faint); }
			.pr-history-to { color: var(--pr-text); font-weight: 600; }
			/* Type is carried by the label first; colour only reinforces it. */
			.pr-history-note { background: var(--pr-blue-bg); border-left-color: var(--pr-blue-edge); }
			.pr-history-note .pr-history-type { background: var(--pr-blue-chip); color: var(--pr-blue-ink); }
			.pr-history-change { background: var(--pr-amber-bg); border-left-color: var(--pr-amber-edge); }
			.pr-history-change .pr-history-type { background: var(--pr-amber-chip); color: var(--pr-amber-ink); }
			/*
			 * The record keeping itself: a document coming into existence, and
			 * being given a number. Both were green, which is the colour money
			 * arriving wears — and neither is money, or news. Grey is what
			 * they are: the system writing down what it did.
			 */
			.pr-history-created,
			.pr-history-issued { background: var(--pr-grey-bg); border-left-color: var(--pr-grey-edge); }
			.pr-history-created .pr-history-type,
			.pr-history-issued .pr-history-type { background: #e6e7e8; color: var(--pr-text-muted); }

			/* Section menu, with Save in it and pinned under the admin bar. */
			/*
			 * The rule sits on the row inside, not on the sticky bar itself,
			 * so the bar can carry padding below the line. That padding is
			 * part of what sticks, which is what stops the page arriving flush
			 * against the underside of the bar as it scrolls beneath.
			 */
			.pr-nav { position: sticky; top: 32px; z-index: 9; background: var(--pr-surface-subtle);
				display: block; padding: 8px 0 14px; margin: 0 0 4px; border-bottom: 0; }
			/* The client screen still uses the tabbed version of this bar. */
			.pr-nav-tabbed { display: flex; align-items: flex-end; gap: 12px;
				padding: 0 0 0; border-bottom: 1px solid var(--pr-line-strong); }
			.pr-nav-tabs { flex: 1 1 auto; border-bottom: 0; margin: 0; padding-top: 0; min-width: 0; }
			.pr-nav-save { flex: 0 0 auto; padding-bottom: 8px; }
			/*
			 * Centred by the box, not nudged against the baseline. A dashicon
			 * beside a label lines up on the text baseline, which put it 11px
			 * above the middle of its own button; a vertical-align tweak is a
			 * guess that only holds at one font size.
			 *
			 * body.polite-reminder-admin because `.wp-core-ui .button { display: inline-block }`
			 * is two classes and a bare `.pr-nav-view` ties and loses — the
			 * flex never applied and the measurement did not move at all.
			 */
			body.polite-reminder-admin .pr-nav-view,
			body.polite-reminder-admin .pr-nav-pdf { display: inline-flex; align-items: center; gap: 5px;
				vertical-align: middle; }
			body.polite-reminder-admin .pr-nav-view .dashicons,
			body.polite-reminder-admin .pr-nav-pdf .dashicons { font-size: 15px; width: 15px; height: 15px;
				line-height: 1; margin: 0; }

			/*
			 * View, beside Save and outlined in Save's colour (the
			 * owner, 24 Nov 2026): the second thing on the bar, after Save.
			 * Save's colour is the admin colour scheme's, so this is too.
			 */
			body.polite-reminder-admin a.button.pr-nav-view { box-sizing: border-box; height: 40px; padding: 0 16px; gap: 6px;
				font-weight: 600; color: var(--wp-admin-theme-color, #2271b1);
				border-color: var(--wp-admin-theme-color, #2271b1); background-color: #fff; }
			body.polite-reminder-admin a.button.pr-nav-view:hover,
			body.polite-reminder-admin a.button.pr-nav-view:focus { color: var(--wp-admin-theme-color-darker-10, #135e96);
				border-color: var(--wp-admin-theme-color-darker-10, #135e96); background-color: var(--pr-accent-tint); }
			body.polite-reminder-admin a.button.pr-nav-view .dashicons { font-size: 17px; width: 17px; height: 17px; }

			/*
			 * The way across to the estimate or the invoice at the other end.
			 *
			 * Same flex and the same body.polite-reminder-admin as the View button beside
			 * it, and for the same reason: `.wp-core-ui .button` is two
			 * classes, so a bare class here ties and loses and the flex never
			 * applies.
			 *
			 * In the accent, because it is the one control on this half of the
			 * bar that leaves the document you are looking at. The permalink
			 * and View are both about this document; this is about another
			 * one.
			 *
			 * a.button.pr-nav-switch and not the bare class, because this
			 * stylesheet already dresses every admin button through
			 * `body.polite-reminder-admin .button:not(.button-primary)` — three classes and
			 * an element. Two classes ties and loses, and the border came out
			 * core's grey while the text went accent, which is the same fight
			 * the status button lost when it was written.
			 */
			body.polite-reminder-admin a.button.pr-nav-switch {
				display: inline-flex;
				align-items: center;
				gap: 5px;
				vertical-align: middle;
				border-color: var(--pr-accent);
				color: var(--pr-accent);
			}

			body.polite-reminder-admin a.button.pr-nav-switch:hover,
			body.polite-reminder-admin a.button.pr-nav-switch:focus {
				background: var(--pr-accent-tint);
				border-color: var(--pr-accent);
				color: var(--pr-accent-ink);
			}

			body.polite-reminder-admin a.button.pr-nav-switch .dashicons { font-size: 15px; width: 15px; height: 15px;
				line-height: 1; margin: 0; }

			/*
			 * The number is the quieter half. "Invoice" is what you are looking
			 * for; the number is how you know it is the right one, which only
			 * matters when an estimate has been invoiced more than once.
			 */
			.pr-nav-switch-number { font-weight: 400; opacity: .75; }
			/*
			 * Not stuck on a phone (D12): wrapped to three rows it covered a
			 * quarter of the screen all the way down the page.
			 */
			@media screen and (max-width: 782px) { .pr-nav { position: static; } }

			/* --- Settings ------------------------------------------------ */

			/*
			 * Settings is a list of sub-pages down the left and one of them on
			 * the right.
			 *
			 * Down the left rather than across the top because there are seven
			 * and there will be more: a row of tabs runs out of width and wraps
			 * onto a second line, which reads as two groups of settings rather
			 * than one list.
			 */
			.pr-settings-layout {
				display: grid;
				grid-template-columns: 200px minmax(0, 1fr);
				gap: 24px;
				align-items: start;
			}

			/*
			 * The three packages side by side.
			 *
			 * A table, not a grid of cards. What somebody is doing here is
			 * reading across one row — "does Standard include this?" — and
			 * three columns of cards make that a scan of three separate lists
			 * for the same words.
			 *
			 * In a scroller of its own so the page never grows a horizontal
			 * scrollbar of its own: three columns and a label do not fit a
			 * phone, and the row is the thing that has to stay intact.
			 */
			/*
			 * What gets emailed.
			 *
			 * The description sits under its label rather than beside it, and
			 * indented to the label's text rather than the checkbox — so the
			 * four read as four things with an explanation each, instead of
			 * one paragraph that happens to contain some bold.
			 */
			/*
			 * The Send panel. The addresses are a list of choices, so they read
			 * as one per line with the odd-one-out field among them rather than
			 * after them — typing an address is the same kind of act as ticking
			 * one.
			 */
			/*
			 * The notification list: name, state, nothing else. The tick and
			 * cross match Sprout's, which is the system this replaces and the
			 * shape its user already reads at a glance.
			 */
			.pr-notify-nav { margin: 0; padding: 0; list-style: none; max-width: 520px; }
			.pr-notify-nav li { display: flex; align-items: center; gap: 10px;
				padding: 9px 4px; border-bottom: 1px solid var(--pr-line-soft); }
			.pr-notify-nav li:last-child { border-bottom: 0; }
			.pr-notify-nav a { font-weight: 600; text-decoration: none; }

			/*
			 * The chips sit together at the right edge, so the two columns —
			 * what a notification is, and where it stands — read down the
			 * list as columns rather than as marks trailing each name at a
			 * different distance.
			 */
			.pr-notify-marks { margin-left: auto; display: flex; align-items: center; gap: 6px; }
			/* The support report: one list, a heading a section, rows divided by hairlines as the Support panel's are. */
			.pr-support-copy { display: flex; align-items: center; gap: 10px; margin: 0 0 16px; }
			.pr-support-copy:has( > [hidden] ) { display: none; }
			.pr-support-copied { color: var(--pr-text-muted); }
			/* Tools › Export: the report's rows, with a count and a button each. */
			/* Both classes: the report's table rules come later in this sheet and would win a tie. */
			.pr-support-table.pr-export-table td { color: var(--pr-text-muted); }
			/* As tall as a button whether or not the row has one: a source with nothing to import was a row half the height of its neighbours. */
			.pr-support-table.pr-export-table td.pr-export-act { width: 1%; height: 40px; white-space: nowrap; text-align: right; padding-right: 0; }
			.pr-support-table.pr-export-table th, .pr-support-table.pr-export-table td { vertical-align: middle; }
			/* The names take the room they need and the counts never break. */
			.pr-support-table.pr-export-table th { width: auto; white-space: nowrap; }
			.pr-support-table.pr-export-table td { white-space: nowrap; }
			/* No rule over the first row: the panel's heading already sits above it. */
			.pr-support-table.pr-export-table tr:first-child > * { border-top: 0; }

			/* Tools › Import: the support report's sections and rows, with a count at the right of each. */
			.pr-support-table.pr-import-table th, .pr-support-table.pr-import-table td { padding: 8px 0; vertical-align: middle; }
			.pr-support-table.pr-import-table th { width: auto; padding-right: 16px; color: var(--pr-text); }
			.pr-support-table.pr-import-table td { width: 1%; text-align: right; white-space: nowrap; font-variant-numeric: tabular-nums; }
			/* The last row ends at the panel's own padding. */
			.pr-support-section:last-child .pr-support-table.pr-import-table tr:last-child > * { padding-bottom: 0; }
			/* Numbering on the finished page: what the next number is, and the way to change it at the far end. */
			.pr-support-table.pr-import-numbering tr:first-child > * { padding-top: 0; border-top: 0; }
			.pr-support-table.pr-import-numbering tr:last-child > * { padding-bottom: 0; }
			.pr-support-table.pr-import-numbering td { text-align: left; width: auto; color: var(--pr-text); }
			.pr-support-table.pr-import-numbering th { width: 220px; }
			.pr-support-table.pr-import-numbering td.pr-import-change { width: 1%; text-align: right; }
			.pr-import-acts { display: flex; align-items: center; gap: 8px; margin: 0; }
			/* body.polite-reminder-admin, because the rule that colours every .button-link here carries it. */
			body.polite-reminder-admin .pr-import-acts .pr-import-undo { margin-left: auto; color: var(--pr-danger); text-decoration: none; }
			body.polite-reminder-admin .pr-import-acts .pr-import-undo:hover, body.polite-reminder-admin .pr-import-acts .pr-import-undo:focus { color: var(--pr-red-ink); text-decoration: underline; }
			/* What is said beside a button or the bar: in the row, centred on it, quiet. */
			.pr-import-note { color: var(--pr-text-muted); }
			.pr-import-acts .pr-import-note { margin-left: 8px; }
			.pr-progress .pr-import-note { margin-left: auto; }
			/* Getting started's steps, with no link in them: done steps step back, the one under way is bold. */
			.pr-import-steps .pr-step-head strong { font-weight: 400; color: var(--pr-text); }
			.pr-import-steps .pr-step.is-done .pr-step-head strong { color: var(--pr-text-muted); }
			.pr-import-steps .pr-step.is-now .pr-step-head strong { font-weight: 600; }
			.pr-import-steps .pr-step.is-now .pr-step-mark { border-color: var(--pr-accent); }
			/* Everything on the page is the same 20px apart that core puts under a panel. */
			.notice.pr-import-notice, #pr-import .pr-stats-box { margin: 0 0 20px; }

			/* Tools › Import › CSV files. */
			.pr-support-table.pr-csv-files th { width: 110px; }
			.pr-support-table.pr-csv-files td { white-space: normal; }
			.pr-csv-name { color: var(--pr-text); }
			.pr-csv-missing { color: var(--pr-red-ink); }
			.pr-support-table.pr-csv-files .pr-export-act .button + form .button { margin-left: 4px; }
			/* Matching: a field, the column it is, and what that column holds on the file's first row. */
			.pr-support-table.pr-csv-match th, .pr-support-table.pr-csv-match td { padding: 6px 0; vertical-align: middle; }
			.pr-support-table.pr-csv-match th { width: 220px; color: var(--pr-text); }
			.pr-support-table.pr-csv-match th label { color: inherit; }
			.pr-support-table.pr-csv-match td.pr-csv-pick { width: 280px; padding-right: 16px; }
			.wp-admin .pr-support-table.pr-csv-match select { width: 100%; max-width: none; margin: 0; }
			.pr-support-table.pr-csv-match td.pr-csv-sample { color: var(--pr-text-muted); word-break: break-word; }
			.pr-csv-required { margin-left: 6px; padding: 1px 8px; border-radius: 999px; background: var(--pr-grey-bg); color: var(--pr-text-muted);
				font-size: 11px; font-weight: 600; line-height: 15px; text-transform: uppercase; letter-spacing: 0.03em; }
			.pr-support-section:last-child .pr-support-table.pr-csv-match tr:last-child > * { padding-bottom: 0; }
			/* The file input is there for the keyboard and out of sight: its label is the button. */
			.pr-csv-input { position: absolute; width: 1px; height: 1px; opacity: 0; overflow: hidden; }
			.pr-csv-input:focus + label.button { outline: 2px solid var(--pr-accent); outline-offset: 1px; }
			.pr-csv-files .pr-export-act form { display: inline; }
			/* Cancel beside the heading bar's Save, level with it. */
			.pr-nav-save .pr-csv-cancel { margin-right: 12px; }

			/* Tools › Delete Data: Export's rows with no button in them, so every row is the height of its words. */
			.pr-support-table.pr-delete-table th { width: 220px; }
			.pr-support-table.pr-delete-table td { white-space: normal; }
			.pr-support-table.pr-delete-table tr:last-child > * { padding-bottom: 0; }
			.pr-delete-acts, .pr-delete-row { display: flex; align-items: center; gap: 8px; }
			.pr-delete-acts { margin: 16px 0 0; padding: 16px 0 0; border-top: 1px solid var(--pr-line-faint); }
			.pr-delete-acts .pr-delete-export, .pr-delete-row .button { margin-left: auto; }
			/*
			 * A dialog, drawn as a panel is: the same edge, the same heading
			 * bar, the same 16px inside. The buttons are at the right with
			 * the one that acts last, where a dialog puts it.
			 */
			.wrap .pr-dialog { width: 440px; max-width: calc( 100vw - 32px ); margin: auto; padding: 0; border: 1px solid var(--pr-line-strong); border-radius: 4px;
				background: var(--pr-surface); color: var(--pr-text); box-shadow: 0 8px 28px rgba( 0, 0, 0, 0.18 ); }
			.pr-dialog::backdrop { background: rgba( 0, 0, 0, 0.5 ); }
			/* Under .wrap, where core sizes and pads every h2 as a page title. */
			.wrap .pr-dialog .pr-dialog-title { margin: 0; padding: 8px 14px; border-bottom: 1px solid var(--pr-line-soft); background: var(--pr-surface-subtle);
				font-size: 14px; font-weight: 600; line-height: 1.4; color: var(--pr-text); }
			.pr-dialog-body { padding: 16px; }
			/* The warning: red means refused or dangerous here, and it carries an edge as well as a tint. */
			.wrap .pr-dialog .pr-dialog-warning { margin: 0 0 16px; padding: 10px 12px; border-left: 3px solid var(--pr-red-edge);
				background: var(--pr-red-bg); color: var(--pr-red-ink); }
			.pr-dialog-warning strong { display: block; margin: 0 0 4px; font-weight: 600; }
			.pr-dialog-body label { display: block; margin: 0 0 6px; color: var(--pr-text); }
			.wp-admin .pr-dialog-body input[type=text] { width: 100%; margin: 0; }
			.pr-dialog-acts { display: flex; justify-content: flex-end; gap: 8px; padding: 0 16px 16px; }
			/* Before issuing: who the notification goes to, a row each between rules, and Edit contacts at the left of the buttons. */
			.wrap .pr-dialog.pr-issue { width: 500px; }
			.pr-issue .pr-dialog-body { padding-bottom: 8px; }
			.wrap .pr-issue .pr-issue-lead { margin: 0 0 10px; }
			.pr-issue-list { margin: 0; padding: 0; list-style: none; border-bottom: 1px solid var(--pr-line-soft); }
			.pr-issue-list li { margin: 0; padding: 9px 0; border-top: 1px solid var(--pr-line-soft); }
			.pr-dialog-body .pr-issue-list label { display: flex; gap: 10px; align-items: center; margin: 0; }
			.wp-admin .pr-issue-list input[type=checkbox] { margin: 0; }
			.pr-issue-name { margin-right: 6px; font-weight: 600; }
			.pr-issue-address { color: var(--pr-text-muted); }
			.pr-issue .pr-dialog-acts { align-items: center; padding-top: 8px; }
			.pr-issue .pr-issue-edit { margin-right: auto; }
			/* Destructive: the edge and the word in red, filled only under the pointer. */
			body.polite-reminder-admin button.button.pr-button-danger { border-color: var(--pr-danger); color: var(--pr-danger); background: var(--pr-surface); }
			body.polite-reminder-admin button.button.pr-button-danger:hover, body.polite-reminder-admin button.button.pr-button-danger:focus { border-color: var(--pr-red-ink); color: #fff; background: var(--pr-danger); }
			body.polite-reminder-admin button.button.pr-button-danger:disabled { border-color: var(--pr-line); color: var(--pr-text-fainter); background: var(--pr-surface-sunken); }

			/* The text Copy takes. Core's textarea rules outrank the hidden attribute. */
			.pr-support-text { display: none !important; }
			.pr-support-section { margin: 0 0 22px; }
			.pr-support-section:last-child { margin-bottom: 0; }
			.pr-support-section h3 { margin: 0; padding: 0 0 6px; font-size: 13px; font-weight: 600; color: var(--pr-text); }
			.pr-support-table { width: 100%; border-collapse: collapse; font-size: 13px; }
			.pr-support-table th, .pr-support-table td { padding: 6px 0; text-align: left; vertical-align: top; border-top: 1px solid var(--pr-line-faint); }
			.pr-support-table tr:first-child > * { border-top-color: var(--pr-line-card); }
			.pr-support-table th { width: 220px; padding-right: 16px; font-weight: 400; color: var(--pr-text-muted); }
			.pr-support-table td { color: var(--pr-text); word-break: break-word; }
			.pr-notify-state { padding: 1px 8px; border-radius: 999px;
				font-size: 11px; font-weight: 600; line-height: 15px; text-transform: uppercase; letter-spacing: 0.03em; }
			.pr-notify-yes { background: var(--pr-green-bg); color: var(--pr-green-ink); }
			.pr-notify-no { background: var(--pr-grey-bg); color: var(--pr-text-faint); }
			.pr-notify-edited { padding: 1px 7px; border-radius: 999px;
				background: var(--pr-grey-bg); color: var(--pr-text-faint); font-size: 11px;
				font-weight: 600; text-transform: uppercase; letter-spacing: 0.03em; }

			/*
			 * Beside the thing it is about, not under it. A note on its own
			 * line reads as a second statement; on the same line as the
			 * control it reads as that control's condition, which is what it
			 * is. The adjacent selector keeps this to the cases that follow a
			 * label — the field rows already space it themselves.
			 */

			/*
			 * The message's label is outside the table above it, so it takes
			 * the gap the rows keep between them (18px, .pr-stacked). At 4px it
			 * sat on whatever the last row was: an input's border hid that, the
			 * Attach the PDF line under Subject did not.
			 */
			.pr-notify-body-label { margin: 18px 0 4px; font-weight: 600; }
			.pr-notify-acts { display: flex; align-items: center; gap: 10px; flex-wrap: wrap; margin: 14px 0 4px; }
			.pr-notify-reset { margin-left: auto; }

			.pr-tokens { margin: 8px 0 0; padding: 0; list-style: none;
				columns: 2 280px; column-gap: 34px; }
			.pr-tokens li { break-inside: avoid; margin-bottom: 5px; }

			.pr-back { margin: 0 0 12px; }
			.pr-back a { display: inline-flex; align-items: center; gap: 2px; text-decoration: none; }
			.pr-back .dashicons { font-size: 16px; width: 16px; height: 16px; line-height: 1; }
			.pr-tokens code { font-size: 12px; }
			.pr-tokens .description { display: block; }

			.pr-send-what { margin: 0 0 12px; }
			.pr-send-what label { font-weight: 600; margin-right: 6px; }
			.pr-send-from { margin: 0 0 2px; }
			.pr-send-from span { color: var(--pr-text-faint); margin-right: 6px; }
			/* min-width: a fieldset is as wide as its widest field by default, which put the page 58px past a phone's edge (D13). */
			.pr-send-to { margin: 16px 0 6px; padding: 0; border: 0; min-width: 0; }
			.pr-send-to .regular-text { max-width: 100%; }
			.pr-send-to legend { padding: 0 0 6px; font-size: 13px; text-transform: uppercase;
				letter-spacing: 0.04em; color: var(--pr-text-faint); }
			.pr-send-one { display: block; margin-bottom: 7px; }
			.pr-send-other input { max-width: 100%; }
			.pr-send-nobody { margin: 0 0 8px; }
			.pr-send-note-label { display: block; margin-bottom: 4px; font-weight: 600; }
			.pr-send-act { display: flex; align-items: center; gap: 10px; flex-wrap: wrap; margin-bottom: 0; }

			.pr-notify-group { margin: 18px 0 8px; font-size: 13px; text-transform: uppercase;
				letter-spacing: 0.04em; color: var(--pr-text-faint); }
			.pr-notify-group:first-child { margin-top: 4px; }

			/*
			 * The two audiences side by side. Each list keeps its own width;
			 * stacked, they left most of the panel empty beside a 520px column.
			 */
			.pr-notify-groups { display: grid; grid-template-columns: repeat(auto-fit, minmax(22em, 1fr));
				gap: 0 40px; max-width: 70em; align-items: start; }
			.pr-notify-groups .pr-notify-nav { max-width: none; }
			.pr-notify-side > .pr-notify-group { margin-top: 4px; }
			.pr-test-acts { margin: 18px 0 0; }

			/*
			 * The payment providers, one row each: what it is on the left,
			 * where it stands on the right — the same rows and chips as the
			 * notification list, so the two lists read alike.
			 */
			/*
			 * The template picker: a small drawing of each layout to choose
			 * by, the chosen one ringed. Drawn in CSS, so it needs no images
			 * and follows the accent each template uses.
			 */
			.pr-templates { display: flex; flex-wrap: wrap; align-items: flex-end; gap: 22px; margin: 0; padding: 0; border: 0; }
			.pr-template { position: relative; display: flex; flex-direction: column; align-items: center; gap: 10px; cursor: pointer; }
			.pr-template input { position: absolute; opacity: 0; pointer-events: none; }
			.pr-template-name { font-weight: 600; }
			.pr-template-look {
				display: block; box-sizing: border-box; width: 150px; height: 194px;
				border: 1px solid #dcdcde; border-radius: 6px; background-color: #fff;
				background-repeat: no-repeat;
				box-shadow: 0 1px 2px rgba( 0, 0, 0, 0.06 );
				transition: box-shadow 0.15s ease, border-color 0.15s ease;
			}
			.pr-template:hover .pr-template-look { border-color: #a7aaad; }
			.pr-template input:checked + .pr-template-look {
				border-color: var(--wp-admin-theme-color, #2271b1);
				box-shadow: 0 0 0 2px var(--wp-admin-theme-color, #2271b1);
			}
			.pr-template input:focus-visible + .pr-template-look { outline: 2px solid var(--wp-admin-theme-color, #2271b1); outline-offset: 3px; }
			.pr-template-original .pr-template-look {
				background-image:
					linear-gradient( #2f4a7d, #2f4a7d ), linear-gradient( #131822, #131822 ), linear-gradient( #c9d0da, #c9d0da ),
					linear-gradient( #f5f7fa, #f5f7fa ), linear-gradient( #e8ecf1, #e8ecf1 ), linear-gradient( #fff, #fff ),
					linear-gradient( #dfe3ea, #dfe3ea ), linear-gradient( #dfe3ea, #dfe3ea ), linear-gradient( #e8ecf1, #e8ecf1 );
				background-size: 100% 4px, 44px 8px, 36px 12px, 58px 38px, 128px 9px, 128px 12px, 128px 1px, 128px 1px, 58px 16px;
				background-position: 0 0, 11px 18px, 103px 16px, 81px 44px, 11px 96px, 11px 110px, 11px 110px, 11px 121px, 81px 140px;
			}
			.pr-providers { margin: 0; padding: 0; list-style: none; max-width: 60em; }
			.pr-provider { display: flex; align-items: center; gap: 16px; margin: 0;
				padding: 12px 4px; border-bottom: 1px solid var(--pr-line-soft); }
			.pr-provider:first-child { padding-top: 0; }
			.pr-provider:last-child { border-bottom: 0; padding-bottom: 0; }
			.pr-provider-what { display: flex; flex-direction: column; gap: 2px; }
			.pr-provider-what a, .pr-provider-what strong { font-size: 14px; font-weight: 600; text-decoration: none; }
			.pr-notify-list { margin: 0; padding: 0; list-style: none; }
			.pr-notify-list li { margin-bottom: 12px; }
			.pr-notify-list label { display: block; }
			.pr-notify-list .description { display: block; margin: 2px 0 0 24px; }

			.pr-plans-scroll { overflow-x: auto; }
			.pr-plans { width: 100%; border-collapse: collapse; }
			.pr-plans th, .pr-plans td { padding: 9px 12px; text-align: left;
				border-bottom: 1px solid var(--pr-line-soft); }
			/*
			 * Top, not bottom. Aligned to the bottom, a column carrying a badge
			 * and a two-line sentence pushed the two beside it down with it, so
			 * the three names — the one thing being compared — sat at three
			 * different heights.
			 */
			.pr-plans thead td, .pr-plans thead th { border-bottom: 1px solid var(--pr-line-strong);
				vertical-align: top; padding: 12px 12px 14px; }
			.pr-plans tbody th { font-weight: 400; }
			/*
			 * 17% a plan leaves a third of the table for the feature names.
			 * At 22% each they had 12%, and "A shareable link for every
			 * document" wrapped onto three lines, tripling its row.
			 */
			.pr-plans thead th, .pr-plans tbody td { width: 17%; min-width: 120px; text-align: center; }
			.pr-plans .pr-plan-sites td { font-weight: 600; color: var(--pr-text); }
			.pr-plans thead th { text-align: center; }
			.pr-plan-name { display: block; font-size: 15px; font-weight: 600; }

			/*
			 * A fixed two lines, so the button under a one-line sentence starts
			 * level with the button under a two-line one.
			 */
			.pr-plan-what { display: block; margin-top: 4px; min-height: 2.8em;
				font-size: 12px; font-weight: 400; line-height: 1.4; color: var(--pr-text-faint); }
			/*
			 * One line for the answer, whichever answer it is: a button on a
			 * package you could buy, and the words on the one you are on. The
			 * height is reserved so the row holds its shape when a key is saved
			 * and all three go quiet at once.
			 */
			.pr-plan-act { display: flex; align-items: center; justify-content: center;
				margin-top: 10px; min-height: 30px; }
			.pr-plan-yours { font-size: 12px; font-weight: 600; color: var(--pr-green-ink); }

			/*
			 * The package being put forward, tinted the whole way down and
			 * capped with a rule in the accent, so the column reads as one
			 * thing rather than as a heading with a table under it.
			 */
			.pr-plans .pr-plan-pick { background: var(--pr-blue-bg); }
			.pr-plans thead th.pr-plan-pick { box-shadow: inset 0 3px 0 var(--pr-blue-edge); }

			/*
			 * The plan you are on, in the same green the Active pill above the
			 * table uses — one colour for "this is your live state", rather than
			 * a third meaning for the blue that already means "we suggest this".
			 *
			 * The tint is never the only signal: the column also carries the
			 * words "Your plan" under its name, so the table reads the same with
			 * any colour vision and on a printout.
			 */
			.pr-plans .pr-plan-current { background: var(--pr-green-bg); }
			.pr-plans thead th.pr-plan-current { box-shadow: inset 0 3px 0 var(--pr-green-edge); }

			/*
			 * The package you are on says so in words and is not tinted. It was
			 * the loudest column on the page, which put the emphasis on the one
			 * nobody is deciding about.
			 */
			.pr-plan-chip { display: block; margin: 0 auto 6px; width: fit-content;
				padding: 1px 8px; border-radius: 9px; font-size: 11px; font-weight: 600;
				letter-spacing: .02em; text-transform: uppercase;
				background: var(--pr-blue-edge); color: #fff; }

			/*
			 * Hidden rather than dropped, so a chip on one column does not
			 * start that column's name a line below the other two.
			 */
			.pr-plan-chip.pr-is-blank { visibility: hidden; }

			/*
			 * The way out to the full list, and the note about prices on the
			 * same line — the link is what somebody is looking for and the note
			 * is what stops them looking for a price here.
			 */
			.pr-plan-more { display: flex; align-items: baseline; gap: 10px; flex-wrap: wrap;
				margin: 12px 0 0; }
			.pr-plan-more a { font-weight: 600; text-decoration: none; }
			.pr-plan-more a:hover { text-decoration: underline; }
			.pr-plan-more .description { margin: 0; }
			.pr-plans .pr-tick { color: var(--pr-green-edge); }
			.pr-plans .pr-cross { color: var(--pr-text-faint); }

			/* One tax per row: name, rate, and a way to take it off. */
			.pr-tax-rate { display: flex; align-items: center; gap: 8px; margin: 0 0 8px; }
			.pr-tax-rate input.regular-text { flex: 0 1 16em; }
			/*
			 * The remove control sits level with the fields, quiet until it
			 * is pointed at. It was a bare × set as a link — blue, underlined,
			 * and sitting on the text baseline below the middle of the row.
			 * body.polite-reminder-admin because core's `body.polite-reminder-admin .button-link` is
			 * two classes and an element, and paints it blue at that weight.
			 */
			body.polite-reminder-admin .pr-settings .pr-tax-remove { display: inline-flex; align-items: center; justify-content: center;
				width: 30px; height: 30px; padding: 0; border-radius: 4px;
				color: var(--pr-text-faint); text-decoration: none; }
			body.polite-reminder-admin .pr-settings .pr-tax-remove:hover, body.polite-reminder-admin .pr-settings .pr-tax-remove:focus {
				color: var(--pr-red-ink); background: var(--pr-red-bg); }
			/* line-height: 1 or the glyph sits below centre — dashicons ship a
			 * line box taller than the icon. */
			.pr-settings .pr-tax-remove .dashicons { font-size: 18px; width: 18px; height: 18px; line-height: 1; }
			.pr-tax-actions { margin: 4px 0 10px; }
			body.polite-reminder-admin .pr-settings .pr-tax-add { display: inline-flex; align-items: center; gap: 4px; }
			body.polite-reminder-admin .pr-settings .pr-tax-add .dashicons { font-size: 16px; width: 16px; height: 16px; line-height: 1; }

			/*
			 * One character each: the separator boxes were as wide as the
			 * symbol's, for a comma. IDs, because the compact table's own
			 * width rule reaches these at two classes and an element.
			 */
			.pr-settings #decimal_separator, .pr-settings #thousand_separator { width: 3.5em; text-align: center; }
			.pr-settings #currency_decimals { width: 4.5em; }
			/* Room between the words and core's arrow, which it draws in the
			 * last 24px — at auto width the text ran into it. */
			.pr-settings #currency_position { width: auto; padding-right: 32px; }
			.pr-money-sample { color: var(--pr-text); font-weight: 600; }

			/*
			 * Two columns of fields in one panel. Each column keeps the 26em
			 * field width the rest of the settings use; the gap is what
			 * separates them, not a rule. Under the width two columns need,
			 * the grid collapses to one, in the same order.
			 */
			.pr-columns { display: grid; grid-template-columns: repeat(auto-fit, minmax(22em, 1fr));
				gap: 0 40px; max-width: 60em;
				/* A grid item stretches to its row's height, and a stretched
				 * table hands the extra to its rows — the shorter column came
				 * out with its fields spread apart to match the longer one. */
				align-items: start; }
			.pr-columns > .form-table { margin: 0; }
			.pr-columns > .form-table + .form-table tr:first-child > :first-child { padding-top: 0; }

			/*
			 * Two panels side by side, folding to one when there is not room
			 * for both at a comfortable writing width.
			 */
			.pr-panel-pair { display: grid; grid-template-columns: repeat(auto-fit, minmax(26em, 1fr));
				gap: 0 20px; align-items: start; }

			/*
			 * Each numbering box sized to what goes in it: a prefix, a digit
			 * count of one or two figures, a next number of five or six. All
			 * three were the same 77px. The long selector outranks the compact
			 * table's own width rule, which reaches these at three classes.
			 */
			body.polite-reminder-admin .pr-settings .form-table input[id^="number_prefix_"] { width: 7.5em; }
			body.polite-reminder-admin .pr-settings .form-table input[id^="number_digits_"] { width: 4.5em; }
			body.polite-reminder-admin .pr-settings .form-table input[id^="number_next_"] { width: 7.5em; }



			/* "Settings /" set back, so the page's own name carries the line. */
			.pr-settings .pr-crumb { font-weight: 400; color: var(--pr-text-muted); }
			.pr-settings .pr-crumb::after { content: " / "; }
			/* A crumb that leads back, as a client's page has it. */
			.pr-settings .pr-crumb a { color: inherit; text-decoration: none; }
			.pr-settings .pr-crumb a:hover, .pr-settings .pr-crumb a:focus { color: var(--pr-accent); text-decoration: underline; }

			.pr-settings-nav ul { margin: 0; padding: 0; list-style: none; }

			.pr-settings-link {
				display: block;
				padding: 7px 12px;
				border-radius: 3px;
				text-decoration: none;
				color: var(--pr-text);
				border-left: 3px solid transparent;
			}

			.pr-settings-link:hover { background: var(--pr-surface-subtle); color: var(--pr-text); }

			/*
			 * The current one is marked by weight and an edge, not by colour
			 * alone — the same rule the tinted rows follow, so it still reads
			 * in print and with colour vision differences.
			 */
			.pr-settings-link.is-current {
				background: var(--pr-blue-bg);
				border-left-color: var(--pr-blue-edge);
				font-weight: 600;
			}

			/*
			 * An open branch: the heading above its children.
			 *
			 * Marked by weight alone rather than by the edge and tint the
			 * current page carries — it is not where you are, it is what you
			 * are inside, and giving it the same marking made two rows look
			 * equally current.
			 */
			.pr-settings-link.is-open { font-weight: 600; }

			/*
			 * The children, set in from their parent so they read as being
			 * under it rather than beside it. The rule down the left starts
			 * where the parent's own text starts, and the children start in
			 * from the rule again.
			 *
			 * `ul.` is not decoration. `.pr-settings-nav ul` above is a class
			 * and an element, which outranks a class on its own — so the plain
			 * `.pr-settings-sub` this was written as had both its margin and
			 * its padding zeroed, and the children sat flush with the parents
			 * for as long as the sub-menu has existed.
			 */
			.pr-settings-nav ul.pr-settings-sub { margin: 0 0 4px 15px; padding: 0 0 0 3px;
				list-style: none; border-left: 1px solid var(--pr-line-soft); }
			.pr-settings-sub .pr-settings-link { padding: 5px 10px; font-size: 13px;
				color: var(--pr-text-muted); }
			.pr-settings-sub .pr-settings-link:hover { color: var(--pr-text); }
			.pr-settings-sub .pr-settings-link.is-current { color: var(--pr-text); }

			@media screen and (max-width: 782px) {
				.pr-settings-layout { grid-template-columns: minmax(0, 1fr); }
			}

			/*
			 * The masthead on Getting started.
			 *
			 * Sits on the page rather than in a panel: it is a title, and a
			 * title inside a box reads as the first item of a list.
			 */
			/*
			 * The welcome, drawn the way the shop site draws it: a white card
			 * washed in the chart pastels, the words beside a drawing of a
			 * document being accepted and paid, and the three steps under it.
			 */
			.pr-hero {
				margin: 0 0 20px; padding: 44px 48px 40px;
				border: 1px solid #dcdcde; border-radius: 10px;
				background: #fff;
				color: #4b5563;
			}
			.pr-hero-in { display: grid; grid-template-columns: minmax( 0, 1.05fr ) minmax( 0, 0.95fr ); gap: 56px; align-items: center; }
			.pr-hero-say > p:first-child { margin: 0 0 16px; }
			a.pr-hero-eyebrow {
				display: inline-block; padding: 4px 12px; border-radius: 20px;
				background: #edf3fa; color: #4a739e; text-decoration: none;
				font-size: 12px; font-weight: 700; letter-spacing: 0.03em; text-transform: uppercase;
				transition: background-color 0.15s ease, color 0.15s ease;
			}
			a.pr-hero-eyebrow:hover, a.pr-hero-eyebrow:focus { background: #dce9f6; color: #2f4a7d; }
			.pr-hero-title { margin: 0; font-size: 38px; line-height: 1.12; font-weight: 800; letter-spacing: -0.03em; color: #1d2327; text-wrap: balance; }
			.pr-hero-lede { margin: 16px 0 0; font-size: 16px; line-height: 1.6; max-width: 34em; }
			.pr-hero-acts { display: flex; gap: 10px; flex-wrap: wrap; margin: 24px 0 0; }

			/*
			 * One faint glow in the brand's wash, behind the illustration and
			 * anchored to it, as on the website. Glows placed from the panel's
			 * corners drifted off the content on a wide screen and read as a
			 * yellow stain.
			 */
			.pr-hero-show { position: relative; isolation: isolate; margin: 18px 18px 22px 70px; }
			.pr-hero-show::before {
				content: ''; position: absolute; inset: -80px -100px; z-index: -1; pointer-events: none;
				background: radial-gradient( closest-side, #edf3fa, rgba( 255, 255, 255, 0 ) );
			}
			.pr-hero-owl {
				position: absolute; left: -70px; bottom: -28px; width: 150px; height: auto; z-index: 2;
				filter: drop-shadow( 0 12px 20px rgba( 47, 74, 125, 0.18 ) ); pointer-events: none;
			}
			.pr-hero-sheet {
				padding: 22px 22px 18px; background: #fff;
				border: 1px solid #e4e6ea; border-radius: 10px;
				box-shadow: 0 22px 50px rgba( 29, 35, 39, 0.12 );
			}
			.pr-hero-sheet-head { display: flex; align-items: center; justify-content: space-between; margin-bottom: 18px; }
			.pr-hero-sheet-title { font-size: 19px; font-weight: 800; color: #1d2327; }
			.pr-hero-sheet-logo { width: 64px; height: 18px; border-radius: 4px; background: #f2f5fa; }
			.pr-hero-sheet-meta { display: flex; gap: 10px; margin-bottom: 16px; }
			.pr-hero-sheet-meta span, .pr-hero-sheet-rows span { height: 8px; border-radius: 4px; background: #eef0f3; }
			.pr-hero-sheet-meta span:first-child { width: 42%; }
			.pr-hero-sheet-meta span:last-child { width: 26%; }
			.pr-hero-sheet-rows { display: flex; flex-direction: column; gap: 9px; padding-bottom: 14px; border-bottom: 1px solid #eef0f3; }
			.pr-hero-sheet-rows span:nth-child( 2 ) { width: 84%; }
			.pr-hero-sheet-rows span:nth-child( 3 ) { width: 62%; }
			.pr-hero-sheet-sum { display: flex; justify-content: flex-end; padding: 14px 0 16px; font-size: 19px; font-weight: 800; color: #1d2327; font-variant-numeric: tabular-nums; }
			.pr-hero-sheet-pay { padding: 10px 0; border-radius: 7px; text-align: center; background: #2f4a7d; color: #fff; font-weight: 600; font-size: 14px; }
			.pr-hero-toast {
				position: absolute; display: flex; align-items: center; gap: 8px; padding: 8px 14px;
				border: 1px solid #e4e6ea; border-radius: 999px; background: #fff;
				box-shadow: 0 10px 24px rgba( 29, 35, 39, 0.12 );
				font-size: 13px; font-weight: 600; color: #1d2327; white-space: nowrap;
			}
			.pr-hero-toast strong { font-variant-numeric: tabular-nums; }
			.pr-hero-toast-accept { top: -18px; right: -12px; }
			.pr-hero-toast-paid { bottom: -20px; right: -16px; }
			.pr-hero-mark { display: inline-flex; align-items: center; justify-content: center; width: 20px; height: 20px; border-radius: 50%; font-size: 11px; font-weight: 800; color: #fff; }
			.pr-hero-mark-blue { background: #8badd4; }
			.pr-hero-mark-green { background: #8cc0a3; }
			.pr-hero-band { margin: 48px 0 22px; font-size: 22px; font-weight: 700; color: #1d2327; }
			.pr-hero-steps { display: grid; grid-template-columns: repeat( 3, minmax( 0, 1fr ) ); gap: 32px; margin: 0; padding: 0; list-style: none; }
			.pr-hero-steps li { margin: 0; }
			.pr-hero-steps h4 { margin: 14px 0 6px; font-size: 16px; color: #1d2327; }
			.pr-hero-steps p { margin: 0; font-size: 14px; line-height: 1.6; }
			.pr-hero-step { display: inline-flex; align-items: center; justify-content: center; width: 40px; height: 40px; border-radius: 11px; font-size: 18px; font-weight: 800; }
			.pr-hero-step-blue { background: #edf3fa; color: #4a739e; }
			.pr-hero-step-amber { background: #fbf4e4; color: #97701f; }
			.pr-hero-step-green { background: #eef7f1; color: #4f8368; }
			@media ( max-width: 1100px ) {
				.pr-hero { padding: 32px 28px; }
				.pr-hero-in { grid-template-columns: minmax( 0, 1fr ); gap: 40px; }
				.pr-hero-show { max-width: 460px; }
			}
			@media ( max-width: 782px ) {
				.pr-hero-title { font-size: 30px; }
				.pr-hero-steps { grid-template-columns: minmax( 0, 1fr ); gap: 24px; }
				.pr-hero-show { margin-left: 50px; }
				.pr-hero-owl { width: 110px; left: -52px; }
			}
			.pr-masthead { display: flex; align-items: center; gap: 16px; margin: 0 0 20px; }
			.pr-masthead-logo { flex: 0 0 auto; width: 96px; height: 96px; }
			.pr-masthead-name { margin: 0; font-size: 20px; line-height: 1.25; font-weight: 600; }
			.pr-masthead-what { margin: 2px 0 0; color: var(--pr-text-muted); font-size: 13px; }

			@media screen and (max-width: 600px) {
				.pr-masthead { gap: 12px; }
				.pr-masthead-logo { width: 72px; height: 72px; }
			}

			/* Getting started: what is set up, and what is not. */
			.pr-steps { margin: 0; padding: 0; list-style: none; }

			/*
			 * margin: 0 because core gives every list item a 6px bottom
			 * margin, which sat under each step on top of its padding and
			 * leaked out of the last one into the panel's bottom edge.
			 */
			.pr-step { display: flex; gap: 10px; margin: 0; padding: 8px 0; border-bottom: 1px solid var(--pr-surface-subtle); }
			.pr-step:last-child { border-bottom: 0; }
			/* The panel's padding is the space at the ends; a step's own
			 * padding only separates it from its neighbours. */
			.pr-step:first-child { padding-top: 0; }
			.pr-step:last-child { padding-bottom: 0; }

			/*
			 * A ring per step, filled when it is done. The mark was a tick or
			 * a middle dot in the text colour, so a finished step and an
			 * unfinished one differed by one small glyph.
			 */
			.pr-step-mark { flex: 0 0 20px; width: 20px; height: 20px; margin-top: 1px; border-radius: 50%;
				box-sizing: border-box; border: 2px solid var(--pr-line); display: inline-flex;
				align-items: center; justify-content: center; }
			.pr-step.is-done .pr-step-mark { border-color: var(--pr-green-edge); background: var(--pr-green-edge); color: #fff; }
			.pr-step-mark .dashicons { font-size: 16px; width: 16px; height: 16px; line-height: 1; }

			.pr-step-text { display: flex; flex-direction: column; gap: 2px; }
			.pr-step-head { display: flex; align-items: center; gap: 8px; flex-wrap: wrap; }
			.pr-step-head a { font-weight: 600; text-decoration: none; }
			.pr-step-note { font-size: 12px; color: var(--pr-text-muted); }

			/* Done steps step back, so what is left reads first. */
			.pr-step.is-done .pr-step-head a { font-weight: 400; color: var(--pr-text-muted); }
			/* Still a way back to the step (D31): grey at rest stayed grey under the pointer and read as plain text. */
			.pr-step.is-done .pr-step-head a:hover, .pr-step.is-done .pr-step-head a:focus { color: var(--pr-accent); text-decoration: underline; }

			/* Progress, above the list. */
			.pr-progress { display: flex; align-items: center; gap: 12px; margin: 0 0 14px; }
			.pr-progress-text { font-size: 13px; font-weight: 600; color: var(--pr-text); white-space: nowrap; }
			.pr-progress-bar { flex: 0 1 240px; height: 6px; border-radius: 3px; background: var(--pr-surface-subtle); overflow: hidden; }
			.pr-progress-bar > span { display: block; height: 100%; background: var(--pr-green-edge); border-radius: 3px; }

			.pr-welcome-text { margin: 0; font-size: 14px; line-height: 1.6; color: var(--pr-text); }

			.pr-settings-form .pr-panel-note { margin: 0 0 14px; color: var(--pr-text-muted); }

			/*
			 * .pr-compact sets every input to width:100%, which is right for
			 * an address and wrong for a three-letter currency or a number of
			 * days. Those keep the width core gives them.
			 */
			.pr-settings .form-table.pr-compact input.small-text { width: 5.5em; }
			/*
			 * The document's editor, wearing the admin palette.
			 *
			 * The base .pr-editor rules are written in --doc-* tokens, which
			 * only the document form defines — unoverridden here, the toolbar
			 * would paint on a background that does not resolve. Same
			 * behaviour, this screen's colours.
			 */
			.pr-settings .pr-rich {
				min-height: 7.5em;
				padding: 8px 12px;
				background: var(--pr-surface);
				border: 1px solid var(--pr-line);
				border-radius: 4px;
			}
			.pr-settings .pr-editor:focus-within .pr-rich {
				border-color: var(--pr-accent);
				box-shadow: 0 0 0 1px var(--pr-accent);
			}
			.pr-settings .pr-editor-tools {
				background: var(--pr-surface);
				border-color: var(--pr-line);
			}
			.pr-settings .pr-editor-button { color: var(--pr-text-muted); }
			.pr-settings .pr-editor-button:hover { background: var(--pr-accent-tint); color: var(--pr-accent-ink); }
			.pr-settings .pr-editor-button:focus { outline-color: var(--pr-accent); }
			.pr-settings .pr-rich a { color: var(--pr-accent-ink); }
			/* The base placeholder colour is a --doc-* token, which only the
			 * document form defines. */
			.pr-settings .pr-rich.pr-editor-empty::before { color: var(--pr-text-faint); }

			.pr-settings .form-table.pr-compact input.regular-text { max-width: 26em; }
			.pr-suffix { color: var(--pr-text-muted); font-size: 13px; }
			.pr-tax-pair, .pr-noun-pair { display: flex; align-items: center; gap: 8px; flex-wrap: wrap; }
			.pr-settings .pr-noun-pair input.regular-text { flex: 0 1 11em; }
			.pr-settings .pr-tax-pair input.regular-text { flex: 0 1 14em; }
			.pr-field-error { margin: 5px 0 0; color: var(--pr-danger); font-size: 12px; }
			body.polite-reminder-admin .pr-settings [aria-invalid="true"] { border-color: var(--pr-danger); }

			/* The logo, shown against the ground it will actually sit on. */
			/*
			 * The box is the size a document draws a logo at, and the numbers
			 * come in from DocumentPage's constants rather than being written
			 * here as well. The fallbacks are only for a box printed without
			 * them.
			 */
			.pr-logo-preview { display: flex; align-items: center; justify-content: center;
				width: var(--pr-logo-w, 340px); max-width: 100%;
				min-height: var(--pr-logo-h, 110px); padding: 12px; margin-bottom: 10px;
				background: #fff; border: 1px solid var(--pr-line);
				border-radius: 4px; }
			.pr-logo-preview img { max-width: 100%; max-height: var(--pr-logo-h, 110px); height: auto; }
			.pr-logo-empty { color: var(--pr-text-fainter); font-size: 13px; }
			.pr-logo-actions { display: flex; align-items: center; gap: 12px; margin: 0 0 8px; }
			.pr-logo-remove { color: var(--pr-danger); }
			.pr-logo-quality { margin-top: 8px; }
			.pr-logo-quality-thin { color: var(--pr-amber-ink); }

			/*
			 * WordPress's own chrome, restated in the same tokens.
			 *
			 * The values here are exactly what core already paints, so nothing
			 * moves — the point is that one palette drives the whole screen,
			 * so adjusting a line or a surface carries the chrome with it
			 * instead of leaving it behind. This stylesheet only loads on our
			 * pages, so nothing else is touched.
			 *
			 * body.polite-reminder-admin, not body: core sets these too, and this sheet
			 * rides on the `common` handle which loads first — a plain element
			 * selector ties and loses on order.
			 */
			body.polite-reminder-admin { background-color: var(--pr-surface-subtle); color: var(--pr-chrome-text); }
			body.polite-reminder-admin .wrap h1, body.polite-reminder-admin .wrap h2, body.polite-reminder-admin .wrap h3 { color: var(--pr-text); }
			body.polite-reminder-admin .postbox { background: var(--pr-surface); border-color: var(--pr-line-strong);
				color: var(--pr-chrome-text); }
			body.polite-reminder-admin .postbox .hndle { color: var(--pr-text); }
			body.polite-reminder-admin .description, body.polite-reminder-admin p.description { color: var(--pr-text-muted); }
			body.polite-reminder-admin .notice, body.polite-reminder-admin div.notice { background: var(--pr-surface);
				color: var(--pr-chrome-text); }
			body.polite-reminder-admin .widefat { background: var(--pr-surface); border-color: var(--pr-line-strong);
				color: var(--pr-chrome-text); }
			body.polite-reminder-admin .widefat thead th, body.polite-reminder-admin .widefat tfoot th { color: var(--pr-text); }
			body.polite-reminder-admin .widefat td, body.polite-reminder-admin .widefat th { color: var(--pr-chrome-text); }
			/*
			 * Text core paints in colours chosen for a white page: the active
			 * filter is #000, its count and the row actions are mid greys, and
			 * the delete action is a red that needs lifting off a dark ground.
			 * Light values match core's, apart from the active filter, which
			 * moves from pure black to the near-black everything else uses.
			 */
			body.polite-reminder-admin .row-actions { color: var(--pr-text-muted); }
			body.polite-reminder-admin .row-actions a { color: var(--pr-accent); }
			body.polite-reminder-admin .row-actions .submitdelete, body.polite-reminder-admin .row-actions a.submitdelete {
				color: var(--pr-danger); }
			body.polite-reminder-admin ul.subsubsub li a { color: var(--pr-accent); }
			body.polite-reminder-admin ul.subsubsub li a.current { color: var(--pr-text); }
			body.polite-reminder-admin ul.subsubsub li .count, body.polite-reminder-admin ul.subsubsub li a .count {
				color: var(--pr-text-body); }

			/*
			 * A form-table th is where core puts a field's label, and core
			 * paints it #1d2327 outright rather than inheriting — so it is
			 * named here, or it is the one label the palette cannot reach.
			 */
			body.polite-reminder-admin .form-table th, body.polite-reminder-admin .form-wrap label {
				color: var(--pr-text); }
			body.polite-reminder-admin .form-table td p, body.polite-reminder-admin p.description,
			body.polite-reminder-admin span.description, body.polite-reminder-admin .form-table th label {
				color: var(--pr-text-muted); }
			/* What a refused save says is red, not the muted grey above it. */
			body.polite-reminder-admin .form-table td p.pr-field-error { color: var(--pr-danger); }
			body.polite-reminder-admin .form-table th label { font-weight: inherit; }

			/* The tab strip: core's own greys are a light-page choice. */
			body.polite-reminder-admin .nav-tab { background-color: var(--pr-surface-sunken);
				border-color: var(--pr-line-strong); color: var(--pr-text-body); }
			body.polite-reminder-admin .nav-tab:hover, body.polite-reminder-admin .nav-tab:focus {
				background-color: var(--pr-surface); color: var(--pr-text); }
			body.polite-reminder-admin .nav-tab-active, body.polite-reminder-admin .nav-tab-active:hover,
			body.polite-reminder-admin .nav-tab-active:focus {
				background-color: var(--pr-surface); color: var(--pr-text);
				border-bottom-color: var(--pr-surface); }
			body.polite-reminder-admin .nav-tab-wrapper, body.polite-reminder-admin h2.nav-tab-wrapper,
			body.polite-reminder-admin nav.nav-tab-wrapper { border-bottom-color: var(--pr-line-strong); }

			body.polite-reminder-admin .button-link { color: var(--pr-accent); }
			body.polite-reminder-admin .subsubsub, body.polite-reminder-admin .tablenav, body.polite-reminder-admin .displaying-num { color: var(--pr-text-muted); }
			body.polite-reminder-admin input[type=text], body.polite-reminder-admin input[type=search],
			body.polite-reminder-admin input[type=email], body.polite-reminder-admin input[type=url],
			body.polite-reminder-admin input[type=tel], body.polite-reminder-admin input[type=number],
			body.polite-reminder-admin input[type=date], body.polite-reminder-admin select, body.polite-reminder-admin textarea {
				background-color: var(--pr-surface); color: var(--pr-text); border-color: var(--pr-line); }
			/*
			 * `body.polite-reminder-admin .button`, not `body.polite-reminder-admin .wp-core-ui .button`.
			 * Core puts both classes on the same element, so asking for
			 * .wp-core-ui as a descendant of body.polite-reminder-admin matches nothing at
			 * all — which is why these rules reached every button but the
			 * secondary ones the first time round.
			 *
			 * page-title-action is not a .button at all, and needs saying
			 * separately or "Add Client" is the one thing still glowing.
			 */
			/*
			 * :not(.button-primary), because the primary button is the one
			 * thing on the screen that is meant to be a solid colour, and a
			 * blanket .button rule takes its fill away.
			 *
			 * .wrap .page-title-action: core scopes it that way, so an
			 * unscoped selector ties and loses on load order.
			 */
			body.polite-reminder-admin .button:not(.button-primary), body.polite-reminder-admin .button-secondary,
			body.polite-reminder-admin .wrap .page-title-action {
				background: var(--pr-surface-sunken); border-color: var(--pr-line-strong);
				color: var(--pr-accent-ink); }
			body.polite-reminder-admin .button:not(.button-primary):hover,
			body.polite-reminder-admin .wrap .page-title-action:hover {
				background: var(--pr-surface-quiet); border-color: var(--pr-accent);
				color: var(--pr-accent); }
			body.polite-reminder-admin .button:not(.button-primary):disabled,
			body.polite-reminder-admin .button:not(.button-primary)[disabled] {
				background: var(--pr-surface-sunken); border-color: var(--pr-line);
				color: var(--pr-text-fainter); }
			body.polite-reminder-admin select, body.polite-reminder-admin .tablenav select {
				background-color: var(--pr-surface); color: var(--pr-text); border-color: var(--pr-line); }
			body.polite-reminder-admin a { color: var(--pr-accent); }

			/*
			 * List tables and the Screen Options drawer.
			 *
			 * Core paints the alternating row #f6f7f7 and the drawer white, and
			 * both are large — a striped row is the widest single thing on a
			 * list screen. The light values below are core's own, so nothing
			 * moves; they only need to be tokens so they move together.
			 *
			 * The drawer matters more than it looks: the appearance control
			 * itself lives in it, so it is the one panel somebody is certain
			 * to be looking at while they change this.
			 */
			body.polite-reminder-admin .wp-list-table, body.polite-reminder-admin .wp-list-table tbody tr {
				background-color: var(--pr-surface); }
			body.polite-reminder-admin .striped > tbody > :nth-child(odd),
			body.polite-reminder-admin ul.striped > :nth-child(odd),
			body.polite-reminder-admin .alternate { background-color: var(--pr-surface-sunken); }
			body.polite-reminder-admin .wp-list-table thead th, body.polite-reminder-admin .wp-list-table tfoot th {
				background-color: var(--pr-surface); color: var(--pr-text); }
			body.polite-reminder-admin .wp-list-table td, body.polite-reminder-admin .wp-list-table th { border-color: var(--pr-line-faint); }
			body.polite-reminder-admin .wp-list-table tbody tr:hover { background-color: var(--pr-surface-quiet); }
			body.polite-reminder-admin .tablenav, body.polite-reminder-admin .tablenav .tablenav-pages { color: var(--pr-text-muted); }
			body.polite-reminder-admin .search-box input[type=search] { background-color: var(--pr-surface); color: var(--pr-text); }


			CSS;
	}

}
