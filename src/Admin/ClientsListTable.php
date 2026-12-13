<?php
/**
 * Clients list table.
 *
 * @package PoliteReminder
 */

declare( strict_types=1 );

namespace PoliteReminder\Admin;

use PoliteReminder\Support\Words;

use PoliteReminder\Domain\Client;
use PoliteReminder\Repository\ClientRepository;
use PoliteReminder\Repository\DocumentRepository;
use PoliteReminder\Repository\RecipientRepository;
use PoliteReminder\Support\Countries;
use WP_List_Table;

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( WP_List_Table::class ) ) {
	require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
}

/**
 * The clients list.
 *
 * Extends core's list table so the screen behaves like every other admin
 * list — same markup, same keyboard handling, same screen options — rather
 * than being a bespoke table users have to learn.
 */
final class ClientsListTable extends WP_List_Table {

	private ClientRepository $clients;

	/** @var array<string, int> */
	private array $counts = [];

	/** @var array<int, array{estimates: int, invoices: int, outstanding: int}> */
	private array $totals = [];

	/** @var array<int, \PoliteReminder\Domain\Recipient[]> */
	private array $people = [];

	public function __construct( ClientRepository $clients ) {
		$this->clients = $clients;

		parent::__construct(
			[
				'singular' => 'client',
				'plural'   => 'clients',
				'ajax'     => false,
			]
		);
	}

	/**
	 * @return array<string, string>
	 */
	public function get_columns(): array {
		return [
			'cb'          => '<input type="checkbox" />',
			'name'        => __( 'Client', 'polite-reminder' ),
			'contact'     => __( 'Contact', 'polite-reminder' ),
			'place'       => __( 'Location', 'polite-reminder' ),
			'estimates'   => Words::plural(),
			'invoices'    => __( 'Invoices', 'polite-reminder' ),
			'outstanding' => __( 'Outstanding', 'polite-reminder' ),
			'terms'       => __( 'Terms', 'polite-reminder' ),
			'updated'     => __( 'Updated', 'polite-reminder' ),
		];
	}

	/**
	 * @return array<string, array{0: string, 1: bool}>
	 */
	protected function get_sortable_columns(): array {
		return [
			'name'    => [ 'name', true ],
			'updated' => [ 'updated_at', false ],
		];
	}

	protected function get_default_primary_column_name(): string {
		return 'name';
	}

	/**
	 * Columns hidden until someone asks for them.
	 *
	 * Terms only: it reads "Site default" for most rows, which is a column of
	 * nothing, and it is a setting you check on a client rather than something
	 * you scan a list for. Location earns its place — it is what separates
	 * Marine Services in Plymouth from Marine Services in Falmouth, which is
	 * the judgement duplicate detection hands back to a person to make.
	 *
	 * @return string[]
	 */
	public static function default_hidden(): array {
		return [ 'terms' ];
	}

	/**
	 * @return array<string, string>
	 */
	protected function get_views(): array {
		$current = $this->current_status();
		$views   = [];

		$labels = [
			Client::STATUS_ACTIVE   => _x( 'Active', 'client status', 'polite-reminder' ),
			Client::STATUS_ARCHIVED => _x( 'Archived', 'client status', 'polite-reminder' ),
		];

		foreach ( $labels as $status => $label ) {
			$count = $this->counts[ $status ] ?? 0;

			// An archived filter nobody can use is just clutter.
			if ( Client::STATUS_ARCHIVED === $status && 0 === $count ) {
				continue;
			}

			$views[ $status ] = sprintf(
				'<a href="%s"%s>%s <span class="count">(%d)</span></a>',
				esc_url( add_query_arg( [ 'page' => Menu::SLUG . '-clients', 'status' => $status ], admin_url( 'admin.php' ) ) ),
				$current === $status ? ' class="current" aria-current="page"' : '',
				esc_html( $label ),
				$count
			);
		}

		return $views;
	}

	/**
	 * @return array<string, string>
	 */
	protected function get_bulk_actions(): array {
		/*
		 * Bulk delete is offered from the archived view only. Somebody
		 * clearing out old records has already made a decision about each one;
		 * somebody working the active list has not, and a mis-click there
		 * would take out clients they are still using.
		 */
		return Client::STATUS_ARCHIVED === $this->current_status()
			? [
				'restore' => __( 'Restore', 'polite-reminder' ),
				'delete'  => __( 'Delete permanently', 'polite-reminder' ),
			]
			: [ 'archive' => __( 'Archive', 'polite-reminder' ) ];
	}

	private function current_status(): string {
		$status = isset( $_GET['status'] ) ? sanitize_key( wp_unslash( $_GET['status'] ) ) : Client::STATUS_ACTIVE; // phpcs:ignore WordPress.Security.NonceVerification.Recommended

		return in_array( $status, [ Client::STATUS_ACTIVE, Client::STATUS_ARCHIVED ], true )
			? $status
			: Client::STATUS_ACTIVE;
	}

	public function prepare_items(): void {
		$this->counts = $this->clients->counts();

		$per_page = $this->get_items_per_page( 'polite_reminder_clients_per_page', 20 );

		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only list filters.
		$result = $this->clients->query(
			[
				'search'   => isset( $_GET['s'] ) ? sanitize_text_field( wp_unslash( $_GET['s'] ) ) : '',
				'status'   => $this->current_status(),
				'orderby'  => isset( $_GET['orderby'] ) ? sanitize_key( wp_unslash( $_GET['orderby'] ) ) : 'name',
				'order'    => isset( $_GET['order'] ) ? sanitize_key( wp_unslash( $_GET['order'] ) ) : 'asc',
				'per_page' => $per_page,
				'page'     => $this->get_pagenum(),
			]
		);
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		$this->items = $result['items'];

		$this->set_pagination_args(
			[
				'total_items' => $result['total'],
				'per_page'    => $per_page,
				'total_pages' => (int) ceil( $result['total'] / $per_page ),
			]
		);

		$ids = array_map( static fn( Client $client ): int => (int) $client->id, $this->items );

		$this->totals = ClientTotals::for_clients( $ids );
		$this->people = ( new RecipientRepository() )->for_clients( $ids );

		DocumentRepository::prime_deletion_blockers( $ids );

		$this->_column_headers = [
			$this->get_columns(),
			$this->hidden_columns(),
			$this->get_sortable_columns(),
			'name',
		];
	}

	/**
	 * @return string[]
	 */
	private function hidden_columns(): array {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;

		return $screen instanceof \WP_Screen ? get_hidden_columns( $screen ) : self::default_hidden();
	}

	public function no_items(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- a read-only search.
		$search = isset( $_GET['s'] ) ? trim( sanitize_text_field( wp_unslash( $_GET['s'] ) ) ) : '';

		// None at all, as against none in this view or for this search (D19).
		if ( '' === $search && 0 === array_sum( $this->counts ) ) {
			Ui::empty_state(
				__( 'No clients yet.', 'polite-reminder' ),
				'owl-asleep.svg',
				__( 'Add Client', 'polite-reminder' ),
				add_query_arg( [ 'page' => Menu::SLUG . '-clients', 'action' => 'new' ], admin_url( 'admin.php' ) )
			);

			return;
		}

		esc_html_e( 'No clients found.', 'polite-reminder' );
	}

	/** @param object $item */
	protected function column_cb( $item ): string {
		return sprintf(
			'<input type="checkbox" name="client[]" value="%d" />',
			(int) $item->id
		);
	}

	protected function column_name( Client $item ): string {
		$base = [ 'page' => Menu::SLUG . '-clients', 'client' => (int) $item->id ];

		$view = add_query_arg( $base, admin_url( 'admin.php' ) );

		// The name opens the client's page, where it is read and changed.
		$name = sprintf(
			'<strong><a class="row-title" href="%s">%s</a></strong>',
			esc_url( $view ),
			esc_html( $item->display_name() )
		);

		if ( $item->is_individual() ) {
			$name .= ' <span class="post-state">— ' . esc_html__( 'Individual', 'polite-reminder' ) . '</span>';
		}

		// Kept in the database when a client is switched to individual, but
		// meaningless for one, so it is not shown.
		if ( null !== $item->contact_name && ! $item->is_individual() ) {
			$name .= '<br /><span class="description">' . esc_html( $item->contact_name ) . '</span>';
		}

		/*
		 * The title already opens the client, but the hover row is where
		 * people look for actions, so it says so there too. One way in: the
		 * client's page is where it is read and where it is changed.
		 */
		$actions = [
			'view' => sprintf( '<a href="%s">%s</a>', esc_url( $view ), esc_html__( 'View', 'polite-reminder' ) ),
		];

		$actions[ $item->is_archived() ? 'restore' : 'archive' ] = sprintf(
			'<a href="%s">%s</a>',
			esc_url( $this->action_url( $item, $item->is_archived() ? 'restore' : 'archive' ) ),
			$item->is_archived()
				? esc_html__( 'Restore', 'polite-reminder' )
				: esc_html__( 'Archive', 'polite-reminder' )
		);

		/*
		 * Only offered when nothing is attached. A client with invoices
		 * against it is archived instead, and saying so on the row is kinder
		 * than an error after the click.
		 */
		$blockers = $this->clients->deletion_blockers( (int) $item->id );

		$actions['delete'] = [] === $blockers
			? sprintf(
				'<a href="%s" class="submitdelete" onclick="return confirm(%s)">%s</a>',
				esc_url( $this->action_url( $item, 'delete' ) ),
				esc_attr(
					wp_json_encode(
						sprintf(
							/* translators: %s: the client name. */
							__( 'Delete %s permanently? Its people and history go with it. This cannot be undone.', 'polite-reminder' ),
							$item->display_name()
						)
					)
				),
				esc_html__( 'Delete permanently', 'polite-reminder' )
			)
			: sprintf(
				'<span class="pr-blocked" title="%s">%s</span>',
				esc_attr(
					sprintf(
						/* translators: %s: a list of reasons, such as "3 invoices". */
						__( 'Has %s, so it can only be archived.', 'polite-reminder' ),
						implode( ', ', $blockers )
					)
				),
				esc_html__( 'Delete permanently', 'polite-reminder' )
			);

		return $name . $this->row_actions( $actions );
	}

	/**
	 * A nonced link to one of the actions the row offers.
	 */
	private function action_url( Client $item, string $action ): string {
		return wp_nonce_url(
			add_query_arg(
				[
					'page'   => Menu::SLUG . '-clients',
					'action' => $action,
					'client' => (int) $item->id,
					'status' => $this->current_status(),
				],
				admin_url( 'admin.php' )
			),
			\PoliteReminder\Admin\Screen\Clients::row_nonce( $action, (int) $item->id )
		);
	}

	protected function column_estimates( Client $item ): string {
		return $this->document_count( $item, 'estimates', Menu::SLUG . '-estimates' );
	}

	protected function column_invoices( Client $item ): string {
		return $this->document_count( $item, 'invoices', Menu::SLUG . '-invoices' );
	}

	/**
	 * A count that is also the way to the documents behind it.
	 *
	 * A link rather than a hover-out list of the last few: the record page
	 * already shows those, a popup is awkward on a phone and worse with a
	 * keyboard, and one click to the full filtered list answers more
	 * questions than five rows ever would.
	 */
	private function document_count( Client $item, string $key, string $page ): string {
		$count = $this->totals[ (int) $item->id ][ $key ] ?? 0;

		if ( 0 === $count ) {
			return '<span class="pr-zero" aria-hidden="true">—</span><span class="screen-reader-text">'
				. esc_html__( 'None', 'polite-reminder' ) . '</span>';
		}

		return sprintf(
			'<a href="%s">%s</a>',
			esc_url( add_query_arg( [ 'page' => $page, 'client' => (int) $item->id ], admin_url( 'admin.php' ) ) ),
			esc_html( number_format_i18n( $count ) )
		);
	}

	protected function column_outstanding( Client $item ): string {
		$owed = $this->totals[ (int) $item->id ]['outstanding'] ?? 0;

		if ( 0 === $owed ) {
			return '<span class="pr-zero">' . esc_html( ClientTotals::money( 0 ) ) . '</span>';
		}

		return '<strong class="pr-owed">' . esc_html( ClientTotals::money( $owed ) ) . '</strong>';
	}

	/**
	 * How this client is actually reached.
	 *
	 * The default address is only half the answer. Documents go to the people
	 * attached under People — linked accounts and typed addresses — and a
	 * client with three of those and no default address was reading as a dash,
	 * which says nobody can be contacted when the opposite is true.
	 */
	protected function column_contact( Client $item ): string {
		$people = $this->people[ (int) $item->id ] ?? [];
		$parts  = [];

		if ( null !== $item->email ) {
			$parts[] = sprintf( '<a class="pr-contact-email" href="%1$s" title="%2$s">%3$s</a>', esc_url( 'mailto:' . $item->email ), esc_attr( $item->email ), esc_html( $item->email ) );
		} elseif ( [] !== $people && null !== $people[0]->email ) {
			// No default address, so show the first person instead of a dash,
			// marked as standing in rather than being the client address.
			$parts[] = sprintf(
				'<a href="%1$s">%2$s</a> <span class="pr-zero">%3$s</span>',
				esc_url( 'mailto:' . (string) $people[0]->email ),
				esc_html( (string) $people[0]->email ),
				esc_html__( '(from People)', 'polite-reminder' )
			);
		}

		if ( null !== $item->phone ) {
			$parts[] = esc_html( $item->phone );
		}

		if ( [] !== $people ) {
			$linked = count( array_filter( $people, static fn( $person ): bool => null !== $person->wp_user_id ) );

			$label = sprintf(
				/* translators: %d: number of people. */
				_n( '%d person', '%d people', count( $people ), 'polite-reminder' ),
				count( $people )
			);

			if ( $linked > 0 ) {
				$label .= ', ' . sprintf(
					/* translators: %d: number of people with a WordPress account. */
					_n( '%d with an account', '%d with accounts', $linked, 'polite-reminder' ),
					$linked
				);
			}

			$parts[] = sprintf(
				'<a class="pr-people-link" href="%s">%s</a>',
				esc_url(
					add_query_arg(
						[ 'page' => Menu::SLUG . '-clients', 'client' => (int) $item->id ],
						admin_url( 'admin.php' )
					) . '#pr-box-people'
				),
				esc_html( $label )
			);
		}

		return $parts ? implode( '<br />', $parts ) : '<span aria-hidden="true">—</span>';
	}

	protected function column_place( Client $item ): string {
		$country = (string) ( $item->address['country'] ?? '' );

		/*
		 * The country only when it is not the business's own (D18): a list
		 * of local clients each ending ", United States" said nothing, and
		 * wrapped the comma on to a line of its own.
		 */
		if ( '' !== $country && strtoupper( $country ) === strtoupper( (string) \PoliteReminder\Support\Settings::get( 'business_country', '' ) ) ) {
			$country = '';
		}

		$bits = array_filter(
			[
				$item->address['city'] ?? null,
				'' === $country ? null : Countries::name( $country ),
			]
		);

		return $bits ? esc_html( implode( ', ', $bits ) ) : '<span aria-hidden="true">—</span>';
	}

	protected function column_terms( Client $item ): string {
		if ( null === $item->payment_terms ) {
			return '<span class="description">' . esc_html__( 'Site default', 'polite-reminder' ) . '</span>';
		}

		return esc_html(
			sprintf(
				/* translators: %d: number of days. */
				_n( '%d day', '%d days', $item->payment_terms, 'polite-reminder' ),
				$item->payment_terms
			)
		);
	}

	protected function column_updated( Client $item ): string {
		if ( null === $item->updated_at ) {
			return '<span aria-hidden="true">—</span>';
		}

		$timestamp = (int) mysql2date( 'U', $item->updated_at, false );

		return esc_html(
			sprintf(
				/* translators: %s: human readable time difference. */
				__( '%s ago', 'polite-reminder' ),
				human_time_diff( $timestamp, (int) current_time( 'timestamp' ) ) // phpcs:ignore WordPress.DateTime.CurrentTimeTimestamp
			)
		);
	}
}
