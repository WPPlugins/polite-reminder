<?php
/**
 * Recipient storage.
 *
 * @package PoliteReminder
 */

declare( strict_types=1 );

namespace PoliteReminder\Repository;

use PoliteReminder\Domain\Recipient;
use PoliteReminder\Install\Schema;

defined( 'ABSPATH' ) || exit;

/**
 * Every query against the client_recipients table lives here.
 */
final class RecipientRepository {

	private function table(): string {
		return Schema::table( 'client_recipients' );
	}

	public function find( int $id ): ?Recipient {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table.
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', $this->table(), $id ), ARRAY_A );

		return is_array( $row ) ? Recipient::from_row( $row ) : null;
	}

	/**
	 * @return Recipient[]
	 */
	public function for_client( int $client_id ): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table.
		$rows = $wpdb->get_results(
			$wpdb->prepare( 'SELECT * FROM %i WHERE client_id = %d ORDER BY id ASC', $this->table(), $client_id ),
			ARRAY_A
		) ?: [];

		return array_map( [ Recipient::class, 'from_row' ], $rows );
	}

	/**
	 * The people on several clients at once.
	 *
	 * For the list table, which draws twenty rows and would otherwise ask
	 * twenty times. Clients with nobody attached come back as empty arrays
	 * rather than missing keys, so callers do not have to guard every lookup.
	 *
	 * @param int[] $client_ids
	 * @return array<int, Recipient[]> Keyed by client id.
	 */
	public function for_clients( array $client_ids ): array {
		global $wpdb;

		$ids = array_values( array_unique( array_filter( array_map( 'intval', $client_ids ) ) ) );

		if ( [] === $ids ) {
			return [];
		}

		$out = array_fill_keys( $ids, [] );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT * FROM %i WHERE client_id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ') ORDER BY client_id ASC, id ASC',
				...[ $this->table(), ...$ids ]
			),
			ARRAY_A
		) ?: [];

		foreach ( $rows as $row ) {
			$out[ (int) $row['client_id'] ][] = Recipient::from_row( $row );
		}

		return $out;
	}

	/**
	 * Who should be told about an event for this client.
	 *
	 * Deduplicated by address, because the same person reachable both as a
	 * linked account and as a typed address should not be emailed twice.
	 *
	 * @return Recipient[]
	 */
	public function for_event( int $client_id, string $event ): array {
		$seen = [];
		$out  = [];

		foreach ( $this->for_client( $client_id ) as $recipient ) {
			if ( ! $recipient->wants( $event ) || $recipient->is_orphaned() ) {
				continue;
			}

			$address = strtolower( (string) $recipient->email_address() );

			if ( '' === $address || isset( $seen[ $address ] ) ) {
				continue;
			}

			$seen[ $address ] = true;
			$out[]            = $recipient;
		}

		return $out;
	}

	/**
	 * Whether this client already has this person.
	 */
	public function exists( int $client_id, ?int $wp_user_id, ?string $email ): bool {
		global $wpdb;

		if ( null !== $wp_user_id ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table.
			$by_user = (bool) $wpdb->get_var(
				$wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE client_id = %d AND wp_user_id = %d', $this->table(), $client_id, $wp_user_id )
			);

			// And by the user's own address: a site user with the client's email is the main contact again, not somebody new.
			$user = get_userdata( $wp_user_id );

			return $by_user || ( $user instanceof \WP_User && '' !== (string) $user->user_email && $this->exists( $client_id, null, (string) $user->user_email ) );
		}

		if ( null !== $email ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table.
			return (bool) $wpdb->get_var(
				$wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE client_id = %d AND LOWER(email) = %s', $this->table(), $client_id, strtolower( $email ) )
			);
		}

		return false;
	}

	public function save( Recipient $recipient ): Recipient {
		global $wpdb;

		$now  = current_time( 'mysql' );
		$data = $recipient->to_row();

		if ( null === $recipient->id ) {
			$data['created_at'] = $now;
			$data['updated_at'] = $now;

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table.
			$wpdb->insert( $this->table(), $data );

			$id = (int) $wpdb->insert_id;
		} else {
			$data['updated_at'] = $now;

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table.
			$wpdb->update( $this->table(), $data, [ 'id' => $recipient->id ] );

			$id = $recipient->id;
		}

		return $this->find( $id ) ?? $recipient;
	}

	/**
	 * Recipients really are deleted.
	 *
	 * Unlike a client, a recipient is a routing rule rather than a record of
	 * something that happened, so removing one destroys no history.
	 */
	public function delete( int $id ): bool {
		global $wpdb;

		$recipient = $this->find( $id );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table.
		$deleted = (bool) $wpdb->delete( $this->table(), [ 'id' => $id ], [ '%d' ] );

		if ( $deleted && null !== $recipient ) {
			/**
			 * Fires when a person is taken off a client: where an add-on
			 * lets go of what it kept about them.
			 *
			 * @param Recipient $recipient The person, as they were.
			 */
			do_action( 'polite_reminder_recipient_deleted', $recipient );
		}

		return $deleted;
	}

	/**
	 * Detach a WordPress user everywhere, keeping the row if an address remains.
	 *
	 * Called when a user is deleted, so nothing is left pointing at an account
	 * that no longer exists.
	 */
	public function forget_user( int $wp_user_id ): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table.
		$wpdb->query(
			$wpdb->prepare( 'DELETE FROM %i WHERE wp_user_id = %d AND email IS NULL', $this->table(), $wp_user_id )
		);

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table.
		$wpdb->query(
			$wpdb->prepare( 'UPDATE %i SET wp_user_id = NULL WHERE wp_user_id = %d', $this->table(), $wp_user_id )
		);
	}
}
