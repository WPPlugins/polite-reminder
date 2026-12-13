<?php
/**
 * Estimates list table.
 *
 * @package PoliteReminder
 */

declare( strict_types=1 );

namespace PoliteReminder\Admin;

use PoliteReminder\Support\Dates;
use PoliteReminder\Support\PublicLink;
use PoliteReminder\Domain\Document;
use PoliteReminder\Domain\DocumentStatus;
use PoliteReminder\Support\Notifications;
use PoliteReminder\Domain\DocumentType;
use PoliteReminder\Support\Settings;
use PoliteReminder\Domain\Money;
use PoliteReminder\Repository\ClientRepository;
use PoliteReminder\Repository\DocumentRepository;
use PoliteReminder\Support\Shown;
use PoliteReminder\Support\Words;
use WP_List_Table;
use PoliteReminder\Support\Html;

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( WP_List_Table::class ) ) {
	require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
}

/**
 * The estimates list.
 */
final class DocumentsListTable extends WP_List_Table {

	private DocumentRepository $documents;
	private ClientRepository $clients;

	/** @var array<string, int> */
	private array $counts = [];

	/** @var array<int, string> */
	private array $client_names = [];

	private Kind $kind;

	/**
	 * One client, when this table is standing on that client's record.
	 *
	 * The record used to draw its own table — five columns of its own choosing,
	 * its own widths, its own idea of what a row says. Two lists of the same
	 * thing that do not match is one of them being wrong, and the answer to
	 * which is not obvious. So the record borrows this one.
	 *
	 * Set, it fixes the client rather than reading one from the query string,
	 * drops the column naming a client you are already looking at, and leaves
	 * off the filters — a month picker over one client's five invoices is a
	 * way to get to an empty list.
	 */
	private ?int $only_client = null;

	/**
	 * How many rows, when this is a summary rather than the list screen.
	 *
	 * Separate from only_client, which used to imply it. Being scoped to one
	 * client and being cut to five rows are two different things, and the
	 * dashboard wants the second without the first — it shows the last five of
	 * everything, and the client is the column it most needs to keep.
	 */
	private ?int $limit = null;

	/**
	 * The earliest issue date to include, as Y-m-d, or empty for all of them.
	 *
	 * Set by the range slider on a client's record.
	 */
	private string $since = '';

	/**
	 * How many rows a client's record shows before it points at the full list.
	 *
	 * Public because the record says the number out loud underneath the table,
	 * and a screen that claims to show five while showing six is worse than
	 * one that says nothing.
	 */
	public const ON_A_RECORD = 5;

	public function __construct( DocumentRepository $documents, ClientRepository $clients, ?Kind $kind = null, ?int $only_client = null, string $since = '', ?int $limit = null, ?string $screen = null ) {
		$this->kind        = $kind ?? Kind::of( DocumentType::ESTIMATE );
		$this->only_client = $only_client;
		$this->limit       = $limit ?? ( null === $only_client ? null : self::ON_A_RECORD );
		$this->since       = $since;

		$this->documents = $documents;
		$this->clients   = $clients;

		parent::__construct(
			[
				'singular' => 'document',
				'plural'   => 'documents',
				'ajax'     => false,
				// Named when there is no admin page behind the request: an AJAX call has no hook suffix to take it from.
				'screen'   => $screen,
			]
		);
	}

	/**
	 * One row, drawn as the list draws it. The status endpoint sends it back
	 * so a row changed from the list shows everything the change moved —
	 * issuing a draft gives it a number, dates and different row actions,
	 * not only a different chip.
	 */
	public function row( Document $document ): string {
		$this->items           = [ $document ];
		$this->client_names    = $this->clients->names_for( [ $document->client_id ] );
		$this->_column_headers = [ $this->get_columns(), [], $this->get_sortable_columns(), 'title' ];

		ob_start();
		$this->single_row( $document );

		return (string) ob_get_clean();
	}

	/**
	 * @return array<string, string>
	 */
	public function get_columns(): array {
		$columns = [
			'cb'       => '<input type="checkbox" />',
			/*
			 * What it is called, not what it is numbered.
			 *
			 * The number led this list and it is the wrong thing to scan: a
			 * column of EST-0491, EST-0492, EST-0493 tells you nothing about
			 * which row you want. The title does, so the title is the row, and
			 * the number gets a column of its own for the times you are
			 * looking one up rather than looking for one.
			 */
			'title'    => $this->kind->singular(),
			'status'   => __( 'Status', 'polite-reminder' ),
			'number'   => sprintf(
				/* translators: %s: what the business calls an estimate. */
				__( '%s #', 'polite-reminder' ),
				$this->kind->singular()
			),
			// One column, because they are one question — how long this has
			// been out and how long is left — and reading it takes both.
			'dates'    => __( 'Dates', 'polite-reminder' ),
			/*
			 * What it comes to. Last of the figures and immediately before the
			 * client, so the eye runs number, dates, amount — the three things
			 * somebody scanning a list of invoices is actually after.
			 */
			'total'    => __( 'Total', 'polite-reminder' ),
			'client'   => __( 'Client', 'polite-reminder' ),
			/*
			 * What this one is tied to.
			 *
			 * A column rather than a line under something, because a link is
			 * one glyph wide and a line is not: under the title it was a
			 * third line of prose on a row already two lines tall, and under
			 * the number it was whatever the other document is called, which
			 * for a draft is "Invoice (draft)" and eight pixels wider than
			 * the cell. An icon is the same size whatever it points at.
			 *
			 * Last, and barely a column. It is not part of reading the row —
			 * it is somewhere else to go afterwards — so it sits at the end
			 * of the line where the eye arrives having already read
			 * everything the row is for.
			 *
			 * Headed with the other kind's name — "Invoice" on the estimates
			 * screen, whatever estimates are called on the invoices screen.
			 * Not "Linked", which says that there is a relationship without
			 * saying what is at the other end of it.
			 */
			'link'     => $this->kind->other()->singular(),
		];

		/*
		 * No tick box on a summary. It exists to drive the bulk actions, and a
		 * five-row extract has none — an empty column of checkboxes that do
		 * nothing is an invitation to select something and then look for the
		 * button.
		 */
		if ( null !== $this->limit ) {
			unset( $columns['cb'] );
		}

		// On one client's record, naming the client on every row says nothing.
		// Only that column: everything else is what the list screens show, and
		// a table that differs in more than the one redundant thing is a
		// different table.
		if ( null !== $this->only_client ) {
			unset( $columns['client'] );
		}

		/*
		 * A column an add-on adds.
		 * Its cells come through polite_reminder_list_cell like the others,
		 * by way of column_default().
		 */
		return (array) apply_filters( 'polite_reminder_list_columns', $columns, $this->kind );
	}

	/**
	 * A column added through polite_reminder_list_columns, drawn by whoever
	 * added it.
	 *
	 * @param Document $item
	 * @param string   $column_name
	 */
	protected function column_default( $item, $column_name ): string {
		return wp_kses( (string) apply_filters( 'polite_reminder_list_cell', '', (string) $column_name, $item ), Html::allowed() );
	}

	/**
	 * @return array<string, array{0: string, 1: bool}>
	 */
	protected function get_sortable_columns(): array {
		// A column added through polite_reminder_list_columns sorts by an
		// order its owner adds through polite_reminder_document_query_orders.
		return (array) apply_filters( 'polite_reminder_list_sortable', [
			'title'    => [ 'subject', false ],
			/*
			 * By the status that was set, not the one shown. Expired and
			 * overdue are worked out from a date rather than stored, so a
			 * lapsed row sorts with the pending ones it is still recorded as
			 * — which is the honest answer for a sort on a stored column, and
			 * the reason the filters above the list carry those states
			 * separately.
			 */
			'status'   => [ 'status', false ],
			'number'   => [ 'number', true ],
			/*
			 * The default, and the reason for the fifth element: it tells core
			 * the list arrives sorted this way, so the header shows the arrow
			 * and one click reverses it. Without it the first click on Date
			 * asked for the order the list was already in, and nothing moved.
			 *
			 * Newest first, both as the default and on the first click. A
			 * document list is read from the recent end — the estimate sent
			 * this week is the one being asked about — and oldest-first would
			 * open on work finished years ago.
			 */
			'dates'    => [ 'issue_date', true, '', '', 'desc' ],
			// The orderby this maps to was already wired in the repository,
			// waiting for a column to ask for it.
			'total'    => [ 'total', false ],
			'client'   => [ 'client', false ],
			// Not an order so much as a grouping: linked rows together, the
			// rest together.
			'link'     => [ 'linked', false ],
		], $this->kind );
	}

	protected function get_default_primary_column_name(): string {
		return 'title';
	}

	/**
	 * @return array<string, string>
	 */
	protected function get_views(): array {
		$current = $this->current_status();
		$views   = [];

		$labels = [ '' => __( 'All', 'polite-reminder' ) ];

		// The derived states are in here too. They are things you want to
		// filter a list by even though nobody ever set one.
		foreach ( DocumentStatus::filterable( $this->kind->type ) as $status ) {
			$labels[ $status ] = DocumentStatus::label( $status );
		}

		// Expiring soon is a window rather than a status, so it is the due_within filter under a view's name.
		$expiring = $this->expiring_view();

		foreach ( $labels as $status => $label ) {
			if ( DocumentStatus::EXPIRED === $status && ! $this->kind->is_invoice() && ( $this->counts['expiring'] ?? 0 ) > 0 ) {
				$views['expiring'] = sprintf(
					'<a href="%s"%s>%s <span class="count">(%d)</span></a>',
					esc_url( add_query_arg( [ 'page' => $this->kind->page, 'due_within' => Document::EXPIRING_DAYS ], admin_url( 'admin.php' ) ) ),
					$expiring ? ' class="current" aria-current="page"' : '',
					esc_html__( 'Expiring soon', 'polite-reminder' ),
					(int) $this->counts['expiring']
				);
			}

			$count = '' === $status ? ( $this->counts['all'] ?? 0 ) : ( $this->counts[ $status ] ?? 0 );

			if ( 0 === $count && '' !== $status ) {
				continue;
			}

			$views[ $status ?: 'all' ] = sprintf(
				'<a href="%s"%s>%s <span class="count">(%d)</span></a>',
				esc_url( add_query_arg( array_filter( [ 'page' => $this->kind->page, 'status' => $status ] ), admin_url( 'admin.php' ) ) ),
				$current === $status && ! $expiring ? ' class="current" aria-current="page"' : '',
				esc_html( $label ),
				$count
			);
		}

		/**
		 * Filters the views above the list — All, Draft, Pending and the rest.
		 * An add-on adds a view of its own beside them.
		 *
		 * @param array<string, string> $views Link markup keyed by view.
		 * @param Kind                  $kind  Which list.
		 */
		return (array) apply_filters( 'polite_reminder_list_views', $views, $this->kind );
	}

	/**
	 * @return array<string, string>
	 */
	protected function get_bulk_actions(): array {
		/*
		 * None on a summary. Bulk actions need the checkbox column and the
		 * bar that drives them, and a five-row extract of a list is somewhere
		 * to look rather than somewhere to act — the row's own links already
		 * lead to where acting happens.
		 */
		return null === $this->limit
			? [ 'delete' => __( 'Delete permanently', 'polite-reminder' ) ]
			: [];
	}

	/**
	 * The filters above the table.
	 *
	 * Only the ones that can narrow anything: a month with nothing in it and a
	 * client with no estimates are two options that return an empty list, and a
	 * row of them is a row of ways to get nowhere. Each list is built from what
	 * is actually there.
	 *
	 * @param string $which Which end of the table this is being drawn at.
	 */
	/**
	 * The bars above and below the table.
	 *
	 * Gone entirely on a summary. WP_List_Table draws the bulk-action select,
	 * its Apply button and the pager here, and a five-row extract of a list
	 * needs none of them — the panel already says it is the five most recent
	 * and links to the rest. Left in, a dashboard panel arrived with two
	 * dropdowns, two buttons and "1 of 27" attached to it.
	 *
	 * @param string $which Which end of the table this is being drawn at.
	 */
	protected function display_tablenav( $which ): void {
		if ( null !== $this->limit ) {
			return;
		}

		parent::display_tablenav( $which );
	}

	protected function extra_tablenav( $which ): void {
		if ( null !== $this->limit || 'top' !== $which ) {
			return;
		}

		$this->applied();

		// Every kind the list shows, so a month or a client with only an add-on's kind of bill is offered on the invoices list.
		$months     = $this->documents->months( $this->kind->list_types(), 'issue_date' );
		$due        = $this->documents->months( $this->kind->list_types(), $this->kind->deadline_field() );
		$clients    = $this->documents->clients_with_documents( $this->kind->list_types() );

		$fields = [];

		if ( [] !== $months ) {
			$fields[] = $this->dropdown(
				'issued_month',
				__( 'All dates', 'polite-reminder' ),
				array_column( $months, 'label', 'month' )
			);
		}

		if ( [] !== $due ) {
			$fields[] = $this->dropdown(
				'due_month',
				$this->kind->is_invoice()
					? __( 'All due dates', 'polite-reminder' )
					: __( 'All expiry dates', 'polite-reminder' ),
				array_column( $due, 'label', 'month' )
			);
		}

		if ( [] !== $clients ) {
			$fields[] = $this->dropdown( 'client', __( 'All clients', 'polite-reminder' ), $clients );
		}

		/**
		 * Filters the dropdowns above the list: an add-on's own, beside the
		 * dates and the clients.
		 *
		 * @param string[] $fields Each dropdown's markup.
		 * @param Kind     $kind   Which list.
		 */
		$fields = (array) apply_filters( 'polite_reminder_list_filters', $fields, $this->kind );

		if ( [] === $fields ) {
			return;
		}

		echo '<div class="alignleft actions pr-filters">';
		echo wp_kses( implode( '', $fields ), Html::allowed() );
		submit_button( __( 'Filter', 'polite-reminder' ), 'button', 'pr-filter', false );
		echo '</div>';
	}

	/**
	 * The filters the dashboard's figures open the list with, which have no
	 * dropdown: each said by name, with a link that takes it off.
	 */
	private function applied(): void {
		$tags   = [];
		$within = (int) $this->filter( 'due_within' );
		$paid   = $this->filter( 'paid_month' );

		if ( $this->expiring_view() ) {
			// Said by the view it is, above the table.
			printf( '<input type="hidden" name="due_within" value="%d" />', (int) Document::EXPIRING_DAYS );
		} elseif ( $within > 0 ) {
			$tags['due_within'] = sprintf(
				$this->kind->is_invoice()
					/* translators: %s: a number of days. */
					? _n( 'Due in the next %s day', 'Due in the next %s days', $within, 'polite-reminder' )
					/* translators: %s: a number of days. */
					: _n( 'Expiring in the next %s day', 'Expiring in the next %s days', $within, 'polite-reminder' ),
				number_format_i18n( $within )
			);
		}

		if ( 1 === preg_match( '/^([0-9]{4})([0-9]{2})$/', $paid, $m ) ) {
			$tags['paid_month'] = sprintf(
				/* translators: %s: a month and year. */
				__( 'Paid in %s', 'polite-reminder' ),
				Dates::say( 'F Y', $m[1] . '-' . $m[2] . '-01' )
			);
		}

		if ( '' !== $this->filter( 'unpaid' ) ) {
			$tags['unpaid'] = __( 'Outstanding', 'polite-reminder' );
		}

		$from = $this->filter( 'paid_from' );
		$to   = $this->filter( 'paid_to' );

		if ( 1 === preg_match( '/^[0-9]{4}-[0-9]{2}-[0-9]{2}$/', $from ) && 1 === preg_match( '/^[0-9]{4}-[0-9]{2}-[0-9]{2}$/', $to ) ) {
			$tags['paid_from,paid_to'] = sprintf(
				/* translators: 1: the first day; 2: the last day. */
				__( 'Paid %1$s – %2$s', 'polite-reminder' ),
				Dates::say( 'j M Y', $from ),
				Dates::say( 'j M Y', $to )
			);
		}

		/**
		 * Filters the applied filters said by name above the list: query
		 * argument names, comma-separated, to the label. An add-on names a
		 * filter of its own the list was opened with.
		 *
		 * @param array<string, string> $tags
		 * @param Kind                  $kind
		 */
		$tags = (array) apply_filters( 'polite_reminder_list_filter_tags', $tags, $this->kind );

		foreach ( $tags as $names => $label ) {
			$names = explode( ',', $names );

			printf( '<div class="alignleft actions pr-filter-tag pr-filter-tag-%s">', esc_attr( sanitize_html_class( $names[0] ) ) );

			foreach ( $names as $name ) {
				printf( '<input type="hidden" name="%1$s" value="%2$s" />', esc_attr( $name ), esc_attr( $this->filter( $name ) ) );
			}

			printf(
				'%1$s <a href="%2$s" aria-label="%3$s">&times;</a></div>',
				esc_html( $label ),
				esc_url( remove_query_arg( array_merge( $names, [ 'paged' ] ) ) ),
				esc_attr__( 'Remove filter', 'polite-reminder' )
			);
		}
	}

	/** The estimates list opened as its Expiring soon view. */
	private function expiring_view(): bool {
		return ! $this->kind->is_invoice()
			&& '' === $this->current_status()
			&& Document::EXPIRING_DAYS === (int) $this->filter( 'due_within' );
	}

	/**
	 * One filter, with what is currently chosen already chosen.
	 *
	 * @param array<int|string, string> $options
	 */
	private function dropdown( string $name, string $any, array $options ): string {
		$current = $this->filter( $name );

		$out = sprintf(
			'<label class="screen-reader-text" for="pr-filter-%1$s">%2$s</label>'
			. '<select name="%1$s" id="pr-filter-%1$s"><option value="">%2$s</option>',
			esc_attr( $name ),
			esc_html( $any )
		);

		foreach ( $options as $value => $label ) {
			$out .= sprintf(
				'<option value="%s"%s>%s</option>',
				esc_attr( (string) $value ),
				(string) $value === $current ? ' selected' : '',
				esc_html( $label )
			);
		}

		return $out . '</select>';
	}

	/**
	 * What one filter is set to.
	 *
	 * Read as text and compared as text. These go into the query as bound
	 * parameters and are checked there — a month that is not a month is
	 * dropped rather than corrected, because a filter nobody can have chosen
	 * is a filter arriving from somewhere it should not.
	 */
	private function filter( string $name ): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only list filter.
		return isset( $_GET[ $name ] ) ? sanitize_text_field( wp_unslash( $_GET[ $name ] ) ) : '';
	}

	private function current_status(): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only list filter.
		$status = isset( $_GET['status'] ) ? sanitize_key( wp_unslash( $_GET['status'] ) ) : '';

		return in_array( $status, DocumentStatus::filterable( $this->kind->type ), true ) ? $status : '';
	}

	public function prepare_items(): void {
		$this->counts = $this->documents->counts( $this->kind->type, $this->kind->list_types() );

		/*
		 * Five on a client's record. It is a summary of where they stand, not
		 * the list screen — and the pager underneath says how many there are
		 * altogether, with the full list a click away on the number.
		 */
		// The option Screen Options saves for this kind of list; the invoices list read the estimates' setting.
		$per_page = $this->limit ?? $this->get_items_per_page( $this->kind->is_invoice() ? 'polite_reminder_invoices_per_page' : 'polite_reminder_estimates_per_page', 20 );

		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only list filters.
		$result = $this->documents->query(
			/**
			 * Filters what the list asks for: an add-on's view narrows it
			 * here.
			 *
			 * @param array<string, mixed> $args
			 * @param Kind                 $kind
			 */
			(array) apply_filters( 'polite_reminder_list_query', [
				'type'      => $this->kind->type,
				// One kind of the list's several, where a link asks for it: the dashboard's invoice figures count invoices alone.
				'types'     => in_array( $this->filter( 'type' ), $this->kind->list_types(), true ) ? [ $this->filter( 'type' ) ] : $this->kind->list_types(),
				'search'    => isset( $_GET['s'] ) ? sanitize_text_field( wp_unslash( $_GET['s'] ) ) : '',
				'status'    => $this->current_status(),
				'client_id' => $this->only_client ?? (int) $this->filter( 'client' ),
				'since'     => $this->since,
				'issued_month' => $this->filter( 'issued_month' ),
				'due_month'    => $this->filter( 'due_month' ),
				'due_within'   => (int) $this->filter( 'due_within' ),
				'paid_month'   => $this->filter( 'paid_month' ),
				'paid_from'    => $this->filter( 'paid_from' ),
				'paid_to'      => $this->filter( 'paid_to' ),
				'unpaid'       => '' !== $this->filter( 'unpaid' ),
				/*
				 * By date, not by number. The number is a sequence and reads
				 * like a date most of the time — but only most of the time: a
				 * document raised late, or one imported, or one of a kind
				 * numbered separately, sits wherever its number puts it rather
				 * than where it belongs, and the list is being read for what
				 * is recent.
				 */
				'orderby'   => isset( $_GET['orderby'] ) ? sanitize_key( wp_unslash( $_GET['orderby'] ) ) : 'issue_date',
				'order'     => isset( $_GET['order'] ) ? sanitize_key( wp_unslash( $_GET['order'] ) ) : 'desc',
				'per_page'  => $per_page,
				'page'      => $this->get_pagenum(),
			], $this->kind )
		);
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		$this->items = $result['items'];

		// Client names for the whole page in one go, rather than a lookup per
		// row that nobody notices until the list is long.
		$this->client_names = $this->clients->names_for(
			array_map( static fn( Document $doc ): int => $doc->client_id, $this->items )
		);

		$this->set_pagination_args(
			[
				'total_items' => $result['total'],
				'per_page'    => $per_page,
				'total_pages' => (int) ceil( $result['total'] / $per_page ),
			]
		);

		$this->_column_headers = [ $this->get_columns(), [], $this->get_sortable_columns(), 'title' ];
	}

	public function no_items(): void {
		$search = $this->filter( 's' );

		/*
		 * A search or a filter that matched nothing is not an empty list
		 * (D14): "No invoices yet." under a search box was saying there were
		 * none at all. It says what was asked, and the way back.
		 */
		if ( '' !== $search ) {
			printf(
				'%1$s <a href="%2$s">%3$s</a>',
				esc_html(
					sprintf(
						/* translators: 1: what the business calls estimates or invoices, lower case and plural, 2: what was searched for. */
						__( 'No %1$s match “%2$s”.', 'polite-reminder' ),
						$this->kind->lower_plural(),
						$search
					)
				),
				esc_url( remove_query_arg( [ 's', 'paged' ] ) ),
				esc_html__( 'Clear the search', 'polite-reminder' )
			);

			return;
		}

		if ( null === $this->only_client && $this->narrowed() ) {
			printf(
				'%1$s <a href="%2$s">%3$s</a>',
				esc_html(
					sprintf(
						/* translators: %s: what the business calls estimates or invoices, lower case and plural. */
						__( 'No %s match these filters.', 'polite-reminder' ),
						$this->kind->lower_plural()
					)
				),
				esc_url( add_query_arg( 'page', $this->kind->page, admin_url( 'admin.php' ) ) ),
				esc_html(
					sprintf(
						/* translators: %s: what the business calls estimates or invoices, lower case and plural. */
						__( 'Show all %s', 'polite-reminder' ),
						$this->kind->lower_plural()
					)
				)
			);

			return;
		}

		$none = sprintf(
			/* translators: %s: what the business calls estimates or invoices, lower case and plural. */
			__( 'No %s yet.', 'polite-reminder' ),
			$this->kind->lower_plural()
		);

		// On a client's page the list is one panel of several, and the owl is one a screen (D19).
		if ( null !== $this->only_client ) {
			echo esc_html( $none );

			return;
		}

		Ui::empty_state(
			$none,
			'owl-asleep.svg',
			sprintf(
				/* translators: %s: what the business calls an estimate or an invoice. */
				__( 'Add %s', 'polite-reminder' ),
				$this->kind->singular()
			),
			add_query_arg( [ 'page' => $this->kind->page, 'action' => 'new' ], admin_url( 'admin.php' ) )
		);
	}

	/**
	 * Whether the list is showing less than all of them: a view or a filter
	 * from the address. Anything there but the page, the sort and the pager.
	 */
	private function narrowed(): bool {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only list filters.
		foreach ( array_keys( $_GET ) as $key ) {
			// Only the names are looked at here, and only as names: one that is not a plain key is not a filter of this list.
			$key = sanitize_key( (string) $key );

			if ( in_array( $key, [ 'page', 'orderby', 'order', 'paged', 'message', 'action', 'action2', '_wpnonce', '_wp_http_referer', 'filter_action' ], true ) ) {
				continue;
			}

			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only list filters.
			if ( ! isset( $_GET[ $key ] ) || ! is_scalar( $_GET[ $key ] ) ) {
				continue;
			}

			if ( '' !== $this->filter( $key ) && '0' !== $this->filter( $key ) ) {
				return true;
			}
		}

		return false;
	}

	/** @param object $item */
	protected function column_cb( $item ): string {
		return sprintf( '<input type="checkbox" name="document[]" value="%d" />', (int) $item->id );
	}

	protected function column_title( Document $item ): string {
		$edit = add_query_arg(
			[ 'page' => $this->kind->page, 'action' => 'edit', $this->kind->param => (int) $item->id ],
			admin_url( 'admin.php' )
		);

		/*
		 * Its title, or its number when it has no title — never nothing. A
		 * row whose only link is empty is a row you cannot open.
		 */
		$subject = Shown::document( $item )->subject;
		$name    = sprintf(
			'<strong><a class="row-title" href="%s">%s</a></strong>',
			esc_url( $edit ),
			esc_html(
				null !== $subject && '' !== trim( $subject )
					? $subject
					: $item->display_number()
			)
		);

		/*
		 * On a phone WordPress folds every column but this one behind a
		 * toggle, so two invoices called "Spring service" could not be told
		 * apart (D16). The number, the client and the status under the
		 * title, shown only there.
		 */
		$status = $item->display_status();
		$brief  = array_filter(
			[
				$item->display_number(),
				(string) ( $this->client_names[ $item->client_id ] ?? '' ),
			]
		);

		$name .= sprintf(
			'<span class="pr-row-brief">%1$s <span class="pr-status-chip pr-status-chip-%2$s">%3$s</span></span>',
			esc_html( implode( ' · ', $brief ) ),
			esc_attr( DocumentStatus::tone( $status ) ),
			esc_html( DocumentStatus::label( $status, $item->type ) )
		);

		/*
		 * Where it came from, or what came of it, is not here. It went under
		 * the title first and read as clutter: a third line of prose beneath
		 * something already two lines tall. It is a reference number, so it
		 * is with the other reference number — see column_number().
		 */

		/*
		 * The customer's reference is not on the row. It is one more line down
		 * every title in the list for something that matters on one document
		 * at a time — it is on the document, and the search box finds it.
		 */

		$actions = [];

		/*
		 * The client's copy, and the same thing as a file.
		 *
		 * From the token already on the row rather than through token_for(),
		 * which mints one when a document has none. Minting is a write, and
		 * drawing a list is not the place to do twenty of them — every
		 * document gets its address when it is saved instead.
		 *
		 * Offered for a draft as well as for something sent. A draft is not
		 * public — the front-end router turns one away unless whoever asked
		 * can edit documents — so this is how you look at your own draft the
		 * way it will arrive, which is the one time you most want to.
		 */
		$link = null !== $item->public_token && PublicLink::is_token( $item->public_token )
			? $item->public_token
			: '';

		if ( '' !== $link ) {
			$actions['view'] = sprintf(
				'<a href="%s">%s</a>',
				esc_url( PublicLink::url( $item->type, $link ) ),
				esc_html__( 'View', 'polite-reminder' )
			);
		}

		$actions['edit'] = sprintf( '<a href="%s">%s</a>', esc_url( $edit ), esc_html__( 'Edit', 'polite-reminder' ) );

		if ( '' !== $link ) {
			$actions['pdf'] = sprintf(
				'<a href="%s" target="_blank" rel="noopener">%s</a>',
				esc_url( PublicLink::pdf_url( $item->type, $link ) ),
				esc_html__( 'PDF', 'polite-reminder' )
			);
		}

		/*
		 * The two things done most from a list of invoices (D17): taking a
		 * payment, and chasing one that is late. Recording opens the editor
		 * at its Payments panel; the reminder is sent from here, to whoever
		 * on the client receives payment reminders, after a confirmation
		 * naming them.
		 */
		if ( $this->kind->takes_money() && $item->is_issued() && DocumentStatus::ARCHIVED !== $item->status && $item->balance() > 0 ) {
			$actions['record'] = sprintf(
				'<a href="%s">%s</a>',
				esc_url( $edit . '#pr-payments-panel' ),
				esc_html__( 'Record payment', 'polite-reminder' )
			);

			$to = DocumentStatus::OVERDUE === $item->display_status() && isset( Notifications::for_sending( $item->type )['invoice_reminder'] )
				? \PoliteReminder\Mail\Notifier::client_recipients( $item, 'invoice_reminder' )
				: [];

			if ( [] !== $to ) {
				$actions['remind'] = sprintf(
					'<a href="%s" onclick="return confirm(%s)">%s</a>',
					esc_url( $this->action_url( $item, 'remind' ) ),
					esc_attr(
						(string) wp_json_encode(
							sprintf(
								/* translators: 1: a document number, 2: a list of email addresses. */
								__( 'Send a payment reminder for %1$s to %2$s?', 'polite-reminder' ),
								$item->display_number(),
								implode( ', ', $to )
							)
						)
					),
					esc_html__( 'Send reminder', 'polite-reminder' )
				);
			}
		}

		/*
		 * An accepted one with nothing raised from it: "On acceptance" was
		 * None, or raising failed. The dashboard counts these as accepted and
		 * not yet invoiced, and this is the way out of that count.
		 */
		if ( $item->can_be_invoiced() && [] === $this->raised_from( $item ) ) {
			$actions['invoice'] = sprintf(
				'<a href="%s">%s</a>',
				esc_url( $this->action_url( $item, 'invoice' ) ),
				esc_html( Words::create_invoice() )
			);
		}

		$actions += [
			'duplicate' => sprintf(
				'<a href="%s">%s</a>',
				esc_url( $this->action_url( $item, 'duplicate' ) ),
				esc_html__( 'Duplicate', 'polite-reminder' )
			),
			'delete'    => sprintf(
				'<a href="%s" class="submitdelete" onclick="return confirm(%s)">%s</a>',
				esc_url( $this->action_url( $item, 'delete' ) ),
				esc_attr(
					wp_json_encode(
						sprintf(
							/* translators: %s: the estimate number. */
							__( 'Delete %s permanently? This cannot be undone.', 'polite-reminder' ),
							$item->display_number()
						)
					)
				),
				esc_html__( 'Delete', 'polite-reminder' )
			),
		];

		return (string) apply_filters( 'polite_reminder_list_cell', $name . $this->row_actions( $actions ), 'title', $item );
	}

	/**
	 * The document at the other end of the link, if there is one.
	 *
	 * An invoice knows its estimate outright; an estimate has to be asked what
	 * points at it, which is a query per row and the reason this is a line
	 * under a number rather than a column that would run it for every row
	 * whether or not anything came of that estimate.
	 *
	 * An icon, not a sentence. The sentence is the link's title, and its
	 * accessible name, so nothing is lost to anyone who wants it spelled out
	 * — but a list is scanned, and what is being scanned for here is whether
	 * a row has one of these at all.
	 */
	/** @var array<int, Document>|null The rows' parents, fetched once for the page. */
	private ?array $parents = null;

	/** @var array<int, Document[]>|null The rows' children, fetched once for the page. */
	private ?array $kids = null;

	/** @var int[] The rows the two caches were built for. */
	private array $preloaded = [];

	/** The rows' parents and children: once for the page, not twice a row — thirty rows were sixty queries. */
	private function preload(): void {
		if ( null !== $this->parents ) {
			return;
		}

		$rows            = array_filter( (array) $this->items, static fn( $d ): bool => $d instanceof Document );
		$this->preloaded = array_map( static fn( Document $d ): int => (int) $d->id, $rows );
		$this->parents   = $this->documents->find_many( array_map( static fn( Document $d ): int => (int) $d->parent_id, array_filter( $rows, static fn( Document $d ): bool => null !== $d->parent_id ) ) );
		$this->kids      = $this->documents->children_of( $this->preloaded );
	}

	/**
	 * What has been raised from a row.
	 *
	 * @return Document[]
	 */
	private function raised_from( Document $item ): array {
		$this->preload();

		// A cell drawn on its own, off the page's rows, asks for itself.
		return in_array( (int) $item->id, $this->preloaded, true )
			? ( $this->kids[ (int) $item->id ] ?? [] )
			: $this->documents->children( (int) $item->id );
	}

	private function linked( Document $item ): string {
		$this->preload();

		// A cell drawn on its own, off the page's rows, asks for itself.
		$cached = in_array( (int) $item->id, $this->preloaded, true );

		if ( null !== $item->parent_id ) {
			$parent = $cached ? ( $this->parents[ (int) $item->parent_id ] ?? null ) : $this->documents->find( (int) $item->parent_id );

			if ( ! $parent instanceof Document ) {
				return '';
			}

			return $this->link_to(
				$parent,
				sprintf(
					/* translators: %s: the number of the document this one was raised from, or "a draft invoice". */
					__( 'Raised from %s', 'polite-reminder' ),
					$this->reference( $parent )
				)
			);
		}

		/*
		 * Every kind of bill, because any of them is what an estimate turns
		 * into. raise_from() counts a child of any kind as already raised,
		 * and the sort on this column asks whether any child exists; a
		 * column that looked for invoices alone read an estimate billed
		 * under another heading as agreed and never billed.
		 */
		$children = array_values(
			array_filter(
				$this->raised_from( $item ),
				static fn( Document $child ): bool => DocumentType::is_bill( $child->type )
			)
		);

		if ( [] === $children ) {
			return '';
		}

		$links = array_map(
			fn( Document $child ): string => $this->link_to(
				$child,
				DocumentType::INVOICE !== $child->type
					? sprintf(
						/* translators: %s: the number of the document raised from this one. */
						__( 'Raised as %s', 'polite-reminder' ),
						$this->reference( $child )
					)
					: sprintf(
						/* translators: %s: the number of the invoice raised from this document, or "a draft invoice". */
						__( 'Invoiced as %s', 'polite-reminder' ),
						$this->reference( $child )
					)
			),
			$children
		);

		return implode( '', $links );
	}

	/**
	 * How to refer to another document in a sentence.
	 *
	 * Its number once it has one. Before that display_number() answers
	 * "Invoice (draft)", which reads as a name and makes "Invoiced as Invoice
	 * (draft)" — so an unissued one is described rather than named.
	 */
	private function reference( Document $document ): string {
		if ( $document->is_issued() ) {
			return $document->display_number();
		}

		return sprintf(
			/* translators: %s: what the business calls an estimate or invoice, lowercase. */
			__( 'a draft %s', 'polite-reminder' ),
			Kind::of( $document->type )->lower()
		);
	}

	/**
	 * The link itself.
	 *
	 * The title is on the anchor twice over: as a tooltip, and as the
	 * accessible name, because the icon is a background image and an anchor
	 * around nothing is an anchor that reads as nothing.
	 */
	private function link_to( Document $document, string $title ): string {
		$kind = Kind::of( $document->type );

		return sprintf(
			'<a class="pr-linked dashicons-before dashicons-media-text" href="%s" title="%s"><span class="screen-reader-text">%s</span></a>',
			esc_url( $kind->url( [ 'action' => 'edit', $kind->param => (int) $document->id ] ) ),
			esc_attr( $title ),
			esc_html( $title )
		);
	}

	private function action_url( Document $item, string $action ): string {
		return wp_nonce_url(
			add_query_arg(
				[ 'page' => $this->kind->page, 'action' => $action, $this->kind->param => (int) $item->id ],
				admin_url( 'admin.php' )
			),
			\PoliteReminder\Admin\Screen\Documents::row_nonce( $action, (int) $item->id )
		);
	}

	protected function column_number( Document $item ): string {
		/**
		 * Filters one cell of the list — the title, the number, the status or
		 * the dates: where an add-on adds a mark of its own.
		 *
		 * @param string   $html   The cell.
		 * @param string   $column Which.
		 * @param Document $item   The document on the row.
		 */
		return (string) apply_filters( 'polite_reminder_list_cell', $this->number_cell( $item ), 'number', $item );
	}

	private function number_cell( Document $item ): string {
		/*
		 * The type goes under the number in both cases. A draft has no number
		 * yet and is still one kind or the other, and that is the moment the
		 * answer is most likely to be wrong.
		 */
		$number = $item->is_issued()
			? sprintf(
				'<a href="%s">%s</a>',
				esc_url(
					add_query_arg(
						[ 'page' => $this->kind->page, 'action' => 'edit', $this->kind->param => (int) $item->id ],
						admin_url( 'admin.php' )
					)
				),
				esc_html( $item->display_number() )
			)
			: '<span class="pr-muted">' . esc_html__( 'Not issued', 'polite-reminder' ) . '</span>';

		return $number . $this->kind_note( $item );
	}

	/**
	 * Which kind of bill it is, under the number.
	 *
	 * The number cannot say it on its own: an add-on's kind of bill can share
	 * the invoices' series, and changing the type leaves the number alone.
	 * That is right, and it costs the row its one clue — so the row says it
	 * outright, on a second line the way the dates column carries two.
	 *
	 * Under the number rather than in a column of its own, which is what it
	 * had. A column only one of these two screens has is a column that makes
	 * every heading on that screen sit somewhere else, and two lists of the
	 * same documents should not be laid out differently.
	 *
	 * Only on the invoices' list. On estimates there is one kind, and a row
	 * saying so every time says nothing.
	 */
	private function kind_note( Document $item ): string {
		if ( ! $this->kind->takes_money() ) {
			return '';
		}

		return sprintf(
			'<span class="pr-kind pr-kind-%s">%s</span>',
			esc_attr( sanitize_html_class( $item->type ) ),
			esc_html( DocumentType::label( $item->type ) )
		);
	}

	protected function column_link( Document $item ): string {
		return $this->linked( $item );
	}

	/**
	 * When it went out and when it runs out, in one column.
	 *
	 * Labelled rather than left as two bare dates in a stack: which of them is
	 * which is not something to work out from the order they happen to be in.
	 */
	protected function column_dates( Document $item ): string {
		/**
		 * Filters one cell of the list — the title, the number, the status or
		 * the dates: where an add-on adds a mark of its own.
		 *
		 * @param string   $html   The cell.
		 * @param string   $column Which.
		 * @param Document $item   The document on the row.
		 */
		return (string) apply_filters( 'polite_reminder_list_cell', $this->dates_cell( $item ), 'dates', $item );
	}

	private function dates_cell( Document $item ): string {
		$rows = [
			// A draft's date is the one it carries, not one it was issued on: "Not issued" sat beside "Issued 9 November".
			[ $item->is_issued() ? __( 'Issued', 'polite-reminder' ) : __( 'Dated', 'polite-reminder' ), $this->date( $item->issue_date ), 'pr-when-value' ],
			[
				$this->kind->deadline_label(),
				$this->date( $item->{$this->kind->deadline_field()} ),
				$item->is_expired() || $item->is_overdue() ? 'pr-overdue' : ( $item->is_expiring() ? 'pr-expiring' : 'pr-when-value' ),
			],
		];

		$out = '';

		foreach ( $rows as [ $label, $value, $class ] ) {
			$out .= sprintf(
				'<div class="pr-when"><span class="pr-when-label">%s</span> <span class="%s">%s</span></div>',
				esc_html( $label ),
				$class,
				$value
			);
		}

		return $out;
	}

	/**
	 * What the document comes to, and what is left on it.
	 *
	 * The balance only appears when it differs from the total — on a paid
	 * invoice it is nothing, and on an unpaid one it is the total again. A
	 * second line that repeats the first is a second line nobody reads.
	 */
	protected function column_total( Document $item ): string {
		$total = ( new Money( $item->gross_total, $item->currency ) )->format();

		if ( ! $this->kind->takes_money() || $item->balance() === $item->gross_total || $item->balance() <= 0 ) {
			return sprintf( '<span class="pr-amount">%s</span>', esc_html( $total ) );
		}

		return sprintf(
			'<span class="pr-amount">%s</span><span class="pr-amount-left">%s</span>',
			esc_html( $total ),
			esc_html(
				sprintf(
					/* translators: %s: money still owed on the document. */
					__( '%s left', 'polite-reminder' ),
					( new Money( $item->balance(), $item->currency ) )->format()
				)
			)
		);
	}

	protected function column_client( Document $item ): string {
		$name = $this->client_names[ $item->client_id ] ?? '';

		if ( '' === $name ) {
			return '<span class="pr-muted">' . esc_html__( 'No client', 'polite-reminder' ) . '</span>';
		}

		$record = add_query_arg(
			[ 'page' => Menu::SLUG . '-clients', 'client' => $item->client_id ],
			admin_url( 'admin.php' )
		);

		// The name is the link; a View client action under it went to the same place.
		return sprintf( '<a href="%s">%s</a>', esc_url( $record ), esc_html( $name ) );
	}

	private function date( ?string $date ): string {
		if ( null === $date ) {
			return '<span aria-hidden="true">—</span>';
		}

		return esc_html( Dates::written( $date ) );
	}

	protected function column_status( Document $item ): string {
		/**
		 * Filters one cell of the list — the title, the number, the status or
		 * the dates: where an add-on adds a mark of its own.
		 *
		 * @param string   $html   The cell.
		 * @param string   $column Which.
		 * @param Document $item   The document on the row.
		 */
		return (string) apply_filters( 'polite_reminder_list_cell', $this->status_cell( $item ), 'status', $item );
	}

	private function status_cell( Document $item ): string {
		// The derived status wins. Saying "Pending" about something that ran
		// out a month ago is technically true and useless.
		$status = $item->display_status();

		$out = sprintf(
			'<span class="pr-status-pick pr-status-chip pr-status-chip-%s" title="%s">',
			esc_attr( DocumentStatus::tone( $status ) ),
			esc_attr( DocumentStatus::description( $status, $item->type ) )
		);

		/*
		 * What setting it off Draft would do, for the dialog the list asks
		 * before issuing to Pending: whether it is issued yet, and whether
		 * issuing it would email anyone — the notification on and somebody on
		 * the client ticked for it — and for whom (Admin\IssueDialog).
		 */
		$event    = \PoliteReminder\Mail\Notifier::issue_event( $item->type );
		$notifies = '' !== $event && ! $item->is_issued() && Settings::notify_on( $event ) && [] !== \PoliteReminder\Mail\Notifier::client_recipients( $item, $event );

		$out .= sprintf(
			'<select class="pr-status-select" data-document="%d" data-issued="%d" data-notifies="%d" data-client="%d" data-type="%s" aria-label="%s">',
			(int) $item->id,
			$item->is_issued() ? 1 : 0,
			$notifies ? 1 : 0,
			(int) $item->client_id,
			esc_attr( $item->type ),
			esc_attr(
				sprintf(
					/* translators: %s: the document's number or title. */
					__( 'Status of %s', 'polite-reminder' ),
					$item->display_number()
				)
			)
		);

		/*
		 * A status nobody set cannot be chosen, and has to be shown.
		 *
		 * Expired and scheduled are worked out from the dates rather than
		 * stored, so they are not on the list of things you can pick — but
		 * they are what the document currently is, and a control that said
		 * "Pending" about something that ran out a month ago would be
		 * hiding the answer behind the question. It goes in as the selected
		 * option and cannot be chosen again.
		 */
		if ( $status !== $item->status ) {
			$out .= sprintf(
				'<option value="" selected disabled>%s</option>',
				esc_html( self::shout( DocumentStatus::label( $status, $item->type ) ) )
			);
		}

		foreach ( DocumentStatus::choices( $item ) as $option ) {
			$out .= sprintf(
				'<option value="%s"%s>%s</option>',
				esc_attr( $option ),
				$status === $item->status && $option === $item->status ? ' selected' : '',
				esc_html( self::shout( DocumentStatus::label( $option, $item->type ) ) )
			);
		}

		return $out . '</select></span>';
	}

	/**
	 * A label in capitals, in the markup rather than in the stylesheet.
	 *
	 * The chip is drawn in capitals, and a browser sizes a select from its
	 * widest option measured as that option is written. text-transform was
	 * meant to make the two agree, and on macOS it does not: an option list is
	 * drawn by the operating system, which ignores the property — so the box
	 * was measured for "Accepted" and painted with "ACCEPTED", and lost the
	 * last letter.
	 *
	 * Uppercasing here is measured because it is really there. The CSS keeps
	 * its text-transform as well, for languages where this is a no-op.
	 */
	private static function shout( string $label ): string {
		return function_exists( 'mb_strtoupper' ) ? mb_strtoupper( $label ) : strtoupper( $label );
	}

}
