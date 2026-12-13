<?php
/**
 * Client storage.
 *
 * @package PoliteReminder
 */

declare( strict_types=1 );

namespace PoliteReminder\Repository;

use PoliteReminder\Domain\Client;
use PoliteReminder\Domain\ClientMatch;
use PoliteReminder\Domain\MatchKey;
use PoliteReminder\Domain\Recipient;
use PoliteReminder\Domain\Event;
use PoliteReminder\Install\Schema;

defined( 'ABSPATH' ) || exit;

/**
 * Every query against the clients table lives here.
 *
 * Nowhere else in the plugin writes SQL for clients. That boundary is what
 * stops query-building leaking into templates, and what will let the totals
 * work be optimised in one place later.
 */
final class ClientRepository {

	/** The clients table's text columns and how long each may be. */
	public const LENGTHS = [
		'type'             => 20,
		'name'             => 255,
		'contact_name'     => 255,
		'email'            => 255,
		'phone'            => 64,
		'website'          => 255,
		'address_line1'    => 255,
		'address_line2'    => 255,
		'address_city'     => 128,
		'address_region'   => 128,
		'address_postcode' => 32,
		'tax_number'       => 64,
		'name_key'         => 191,
		'tax_key'          => 64,
	];

	private function table(): string {
		return Schema::table( 'clients' );
	}

	public function find( int $id ): ?Client {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table.
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', $this->table(), $id ), ARRAY_A );

		return is_array( $row ) ? Client::from_row( $row ) : null;
	}

	/**
	 * Insert or update, returning the stored client.
	 */
	public function save( Client $client ): Client {
		global $wpdb;

		$now  = current_time( 'mysql' );
		$data = $client->to_row();

		/*
		 * Derived here rather than in the entity so that every path into the
		 * table maintains them — an importer or a filter that builds a Client
		 * of its own gets working duplicate detection without knowing these
		 * columns exist.
		 */
		$data['name_key'] = MatchKey::for_name( $client->name );
		$data['tax_key']  = MatchKey::for_tax_number( $client->tax_number );

		/*
		 * Each value held to its column. WordPress refuses the whole insert
		 * or update when one value is too long, and that refusal was not
		 * looked at: a long phone number lost every change on the page
		 * while the screen said Saved (review A12, 26 Nov 2026). The forms
		 * stop typing at the same lengths (`ClientFields`).
		 */
		foreach ( self::LENGTHS as $column => $length ) {
			if ( isset( $data[ $column ] ) && is_string( $data[ $column ] ) && mb_strlen( $data[ $column ] ) > $length ) {
				$data[ $column ] = mb_substr( $data[ $column ], 0, $length );
			}
		}

		$before = null === $client->id ? null : $this->find( $client->id );

		if ( null === $client->id ) {
			$data['created_at'] = $now;
			$data['updated_at'] = $now;

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table.
			$wpdb->insert( $this->table(), $data );

			$id = (int) $wpdb->insert_id;
		} else {
			$data['updated_at'] = $now;

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table.
			$wpdb->update( $this->table(), $data, [ 'id' => $client->id ] );

			$id = $client->id;
		}

		self::keep_main_contact( $id, $before?->email, $client->email );

		/**
		 * Fires after a client is created or updated.
		 *
		 * @param int  $id       The client's ID.
		 * @param bool $is_new   Whether this was an insert.
		 */
		do_action( 'polite_reminder_client_saved', $id, null === $client->id );

		return $this->find( $id ) ?? $client;
	}

	/**
	 * The client's own address is always on People, as the main contact, so
	 * it is sent emails and chooses which like anybody else there. A new
	 * address moves that person, choices and all, rather than leaving the
	 * old one being emailed; an address cleared leaves them as they are, for
	 * somebody to take off by hand.
	 */
	public static function keep_main_contact( int $client_id, ?string $was, ?string $now ): void {
		$typed = trim( (string) $now );
		$now   = strtolower( $typed );
		$was   = strtolower( trim( (string) $was ) );

		if ( $client_id <= 0 || '' === $now ) {
			return;
		}

		$people = new RecipientRepository();
		// By the address a person is written to — a site user's own, where they are one — not only the typed one.
		$find   = static function ( string $email ) use ( $people, $client_id ): ?Recipient {
			foreach ( $people->for_client( $client_id ) as $person ) {
				if ( strtolower( (string) $person->email_address() ) === $email ) {
					return $person;
				}
			}

			return null;
		};

		if ( null !== $find( $now ) ) {
			return;
		}

		$old = '' === $was || $was === $now ? null : $find( $was );

		$people->save( null !== $old ? $old->with( [ 'email' => $typed ] ) : new Recipient( client_id: $client_id, email: $typed ) );

		if ( null !== $old ) {
			/**
			 * Fires when the main contact's row has moved to the client's new
			 * address: where an add-on moves what it keeps by that address.
			 *
			 * @param Recipient $moved The row as it was, with the old address.
			 * @param string    $now   The address it is on now.
			 */
			do_action( 'polite_reminder_main_contact_moved', $old, $typed );
		}
	}

	/**
	 * Existing clients that look like this one.
	 *
	 * Deliberately not a hard block. A billing tool that refuses a save is how
	 * people end up with "Smith Ltd 2" typed around it, so the answer is to
	 * show what was found, say why, and let someone who knows the customer
	 * decide. Archived clients are included: finding out a client already
	 * exists but was archived is worth more than a clean list.
	 *
	 * @param int|null $exclude_id A client being edited does not match itself.
	 * @return ClientMatch[] Strongest first.
	 */
	public function find_matches( Client $candidate, ?int $exclude_id = null, int $limit = 10 ): array {
		global $wpdb;

		$email    = MatchKey::for_email( $candidate->email );
		$tax_key  = MatchKey::for_tax_number( $candidate->tax_number );
		$name_key = MatchKey::for_name( $candidate->name );

		$clauses = [];
		$params  = [];

		// Each key is only compared when it holds something. Without this an
		// unset field would match every other client that also left it unset.
		if ( '' !== $email ) {
			$clauses[] = 'LOWER(email) = %s';
			$params[]  = $email;
		}

		if ( '' !== $tax_key ) {
			$clauses[] = 'tax_key = %s';
			$params[]  = $tax_key;
		}

		if ( '' !== $name_key ) {
			$clauses[] = 'name_key = %s';
			$params[]  = $name_key;
		}

		if ( [] === $clauses ) {
			return [];
		}

		$where = '( ' . implode( ' OR ', $clauses ) . ' )';

		if ( null !== $exclude_id ) {
			$where  = 'id <> %d AND ' . $where;
			$params = array_merge( [ $exclude_id ], $params );
		}

		$params[] = $limit;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- the plugin's own table; $where is fixed clauses with placeholders.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT * FROM %i WHERE ' . $where . ' LIMIT %d', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $where is fixed clauses with placeholders, their values in $params.
				$this->table(),
				...$params
			),
			ARRAY_A
		) ?: [];

		$matches = [];

		foreach ( $rows as $row ) {
			$reasons = [];

			if ( '' !== $email && strtolower( (string) ( $row['email'] ?? '' ) ) === $email ) {
				$reasons[] = __( 'the same email address', 'polite-reminder' );
			}

			if ( '' !== $tax_key && (string) ( $row['tax_key'] ?? '' ) === $tax_key ) {
				$reasons[] = __( 'the same tax number', 'polite-reminder' );
			}

			if ( '' !== $name_key && (string) ( $row['name_key'] ?? '' ) === $name_key ) {
				$reasons[] = __( 'effectively the same name', 'polite-reminder' );
			}

			if ( [] === $reasons ) {
				continue;
			}

			// A name can be shared honestly — two Smiths, a yard and the
			// holding company above it. An email address or a tax number
			// cannot, so those decide the confidence on their own.
			$certain = count( $reasons ) > 1
				|| '' !== $email && strtolower( (string) ( $row['email'] ?? '' ) ) === $email
				|| '' !== $tax_key && (string) ( $row['tax_key'] ?? '' ) === $tax_key;

			$matches[] = new ClientMatch(
				client: Client::from_row( $row ),
				confidence: $certain ? ClientMatch::CERTAIN : ClientMatch::LIKELY,
				reasons: $reasons,
			);
		}

		usort( $matches, [ ClientMatch::class, 'strongest_first' ] );

		return $matches;
	}

	/**
	 * Names for a set of clients, in one query.
	 *
	 * A list of documents needs the client name on every row, and fetching
	 * each one separately is the sort of thing that is invisible on a page of
	 * twenty and painful on a report of a thousand.
	 *
	 * @param int[] $ids
	 * @return array<int, string>
	 */
	public function names_for( array $ids ): array {
		global $wpdb;

		$ids = array_values( array_unique( array_filter( array_map( 'intval', $ids ) ) ) );

		if ( [] === $ids ) {
			return [];
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT id, type, name, contact_name FROM %i WHERE id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')',
				...[ $this->table(), ...$ids ]
			),
			ARRAY_A
		) ?: [];

		$names = [];

		foreach ( $rows as $row ) {
			$names[ (int) $row['id'] ] = Client::from_row( $row )->display_name();
		}

		return $names;
	}

	/**
	 * Why this client cannot be deleted, if it cannot.
	 *
	 * Deleting a client with invoices against it would orphan records that
	 * have to be kept for tax purposes, so that case is archived instead. But
	 * a client with nothing attached — one created by mistake a minute ago, a
	 * duplicate, or a person exercising a right to erasure — is a different
	 * thing entirely, and refusing to remove it just leaves rubbish in the
	 * list that everyone learns to ignore.
	 *
	 * Empty here because documents do not exist yet. The filter is the seam
	 * they attach to, so the guard is already in place the day they land.
	 *
	 * @return string[] Human-readable reasons; none means it can be deleted.
	 */
	public function deletion_blockers( int $id ): array {
		/**
		 * Filters the reasons a client cannot be deleted.
		 *
		 * Add a reason to prevent deletion — for example "3 invoices".
		 *
		 * @param string[] $blockers Reasons, empty to allow deletion.
		 * @param int      $id       The client being deleted.
		 */
		$blockers = apply_filters( 'polite_reminder_client_deletion_blockers', [], $id );

		return array_values( array_filter( array_map( 'strval', (array) $blockers ) ) );
	}

	/**
	 * Remove a client and everything that belongs only to it.
	 *
	 * Returns false rather than throwing when something blocks it, because
	 * the caller has to re-check anyway: the list was rendered before the
	 * click, and an invoice can be raised in between.
	 */
	public function delete( int $id ): bool {
		global $wpdb;

		$client = $this->find( $id );

		if ( ! $client instanceof Client || [] !== $this->deletion_blockers( $id ) ) {
			return false;
		}

		// The people and the history belong to this client and nothing else,
		// so they go with it. Linked WordPress users are accounts in their own
		// right and are only unlinked.
		$wpdb->delete( Schema::table( 'client_recipients' ), [ 'client_id' => $id ] ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table.

		// Both tables: the trail this client's history lives in now, and the
		// one it lived in before, which is kept rather than dropped.
		$wpdb->delete( Schema::table( 'events' ), [ 'subject_type' => Event::CLIENT, 'subject_id' => $id ] ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table.
		$wpdb->delete( Schema::table( 'client_events' ), [ 'client_id' => $id ] ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table.
		// And the addresses written to on its behalf: a client deleted for a right to erasure keeps nothing of them here.
		\PoliteReminder\Mail\SentLog::forget_client( $id );

		$deleted = false !== $wpdb->delete( $this->table(), [ 'id' => $id ] ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table.

		if ( $deleted ) {
			/**
			 * Fires after a client has been permanently deleted.
			 *
			 * The record is already gone, so it is passed whole — this is the
			 * last chance anything has to know what was removed.
			 *
			 * @param Client $client The client as it was.
			 */
			do_action( 'polite_reminder_client_deleted', $client );
		}

		return $deleted;
	}

	/**
	 * Archive, which is what happens to a client that cannot be deleted.
	 */
	public function archive( int $id ): bool {
		return $this->set_status( $id, Client::STATUS_ARCHIVED );
	}

	public function restore( int $id ): bool {
		return $this->set_status( $id, Client::STATUS_ACTIVE );
	}

	private function set_status( int $id, string $status ): bool {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table.
		return false !== $wpdb->update(
			$this->table(),
			[
				'status'     => $status,
				'updated_at' => current_time( 'mysql' ),
			],
			[ 'id' => $id ]
		);
	}

	/**
	 * Search and page through clients.
	 *
	 * @param array{search?: string, status?: string, orderby?: string, order?: string, per_page?: int, page?: int} $args
	 * @return array{items: Client[], total: int}
	 */
	public function query( array $args = [] ): array {
		global $wpdb;

		$search   = trim( (string) ( $args['search'] ?? '' ) );
		$status   = (string) ( $args['status'] ?? Client::STATUS_ACTIVE );
		$per_page = max( 1, (int) ( $args['per_page'] ?? 20 ) );
		$page     = max( 1, (int) ( $args['page'] ?? 1 ) );

		$where  = [ '1=1' ];
		$params = [];

		if ( in_array( $status, [ Client::STATUS_ACTIVE, Client::STATUS_ARCHIVED ], true ) ) {
			$where[]  = 'status = %s';
			$params[] = $status;
		}

		if ( '' !== $search ) {
			$like     = '%' . $wpdb->esc_like( $search ) . '%';
			$where[]  = '( name LIKE %s OR contact_name LIKE %s OR email LIKE %s OR tax_number LIKE %s )';
			$params[] = $like;
			$params[] = $like;
			$params[] = $like;
			$params[] = $like;
		}

		$where_sql = implode( ' AND ', $where );

		/*
		 * Ordering is interpolated, never bound — placeholders cannot be used
		 * for identifiers. Both parts are therefore checked against fixed
		 * lists rather than escaped, so nothing from the request reaches the
		 * query as SQL.
		 */
		$orderby = in_array( $args['orderby'] ?? '', [ 'name', 'email', 'created_at', 'updated_at' ], true )
			? $args['orderby']
			: 'name';

		$order = strtoupper( (string) ( $args['order'] ?? 'ASC' ) ) === 'DESC' ? 'DESC' : 'ASC';

		$sql = "SELECT * FROM %i WHERE {$where_sql} ORDER BY {$orderby} {$order} LIMIT %d OFFSET %d";

		$paged = array_merge( [ $this->table() ], $params, [ $per_page, ( $page - 1 ) * $per_page ] );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- the plugin's own table; $sql is fixed clauses with placeholders and an allow-listed ORDER BY.
		$rows = $wpdb->get_results( $wpdb->prepare( $sql, ...$paged ), ARRAY_A ) ?: [];

		$count_sql = "SELECT COUNT(*) FROM %i WHERE {$where_sql}";

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- the plugin's own table; $count_sql is fixed clauses with placeholders.
		$total = (int) $wpdb->get_var( $wpdb->prepare( $count_sql, $this->table(), ...$params ) );

		return [
			'items' => array_map( [ Client::class, 'from_row' ], $rows ),
			'total' => $total,
		];
	}

	/**
	 * How many clients exist, by status. Used for the list screen's filter links.
	 *
	 * @return array<string, int>
	 */
	public function counts(): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table.
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT status, COUNT(*) AS total FROM %i GROUP BY status', $this->table() ), ARRAY_A ) ?: [];

		$counts = [
			Client::STATUS_ACTIVE   => 0,
			Client::STATUS_ARCHIVED => 0,
		];

		foreach ( $rows as $row ) {
			$counts[ $row['status'] ] = (int) $row['total'];
		}

		return $counts;
	}
}
