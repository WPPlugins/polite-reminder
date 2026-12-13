<?php
/**
 * Reading and writing the trail.
 *
 * @package PoliteReminder
 */

declare( strict_types=1 );

namespace PoliteReminder\Repository;

use PoliteReminder\Domain\Event;
use PoliteReminder\Install\Schema;

defined( 'ABSPATH' ) || exit;

/**
 * Everything that has happened, to a client or to a document.
 *
 * Nothing here is ever revised. An entry can be removed, and that is the only
 * thing that can be done to one — what it says cannot be changed, so a line
 * that is still there is a line as it was written.
 *
 * Removal is a deliberate loosening of what this table was for, asked for
 * because a history fills up with a fortnight of somebody's own tinkering and
 * the entries that matter get lost in it. The cost is real and worth stating
 * where it will be read: a trail that can be pruned is a weaker answer to
 * "what happened" than one that cannot, and the entries somebody would most
 * want gone are the ones an argument would most want kept. Deleting is
 * therefore by hand, one at a time, by somebody who can edit the document,
 * and never by anything automatic.
 */
final class EventStore {

	/**
	 * Nobody on this side did it.
	 *
	 * For the client's own actions, which are the only entries in the trail
	 * that were not made by somebody signed in here.
	 */
	public const NOBODY = 0;

	private function table(): string {
		return Schema::table( 'events' );
	}

	public function add( Event $event ): Event {
		global $wpdb;

		$data               = $event->to_row();
		$data['created_at'] = current_time( 'mysql' );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table.
		$wpdb->insert( $this->table(), $data );

		return Event::from_row( $data + [ 'id' => (int) $wpdb->insert_id ] );
	}

	/**
	 * Record a note somebody wrote.
	 */
	public function note( string $subject_type, int $subject_id, string $body ): ?Event {
		$body = trim( $body );

		if ( '' === $body ) {
			return null;
		}

		return $this->record( $subject_type, $subject_id, Event::TYPE_NOTE, $body );
	}

	/**
	 * Record what changed.
	 *
	 * @param array<int, array{label: string, from: string, to: string}> $changes
	 */
	public function change( string $subject_type, int $subject_id, array $changes ): ?Event {
		if ( [] === $changes ) {
			return null;
		}

		return $this->add(
			new Event(
				subject_type: $subject_type,
				subject_id: $subject_id,
				user_id: get_current_user_id() ?: null,
				type: Event::TYPE_CHANGE,
				changes: array_values( $changes ),
			)
		);
	}

	/**
	 * Record anything else that happened.
	 *
	 * The body is a sentence rather than a template with an id in it, because
	 * this is read months later by somebody trying to work out what happened,
	 * and a sentence survives the field it was about being renamed.
	 */
	/**
	 * An entry of some kind, with a list of facts under it.
	 *
	 * change() is the same shape for edits alone. This is for the kinds that
	 * are not edits and still have more than a sentence to say — several lines
	 * taken off in one save being the case it was written for.
	 *
	 * @param array<int, array{label: string, from: string, to: string}> $facts
	 */
	public function record_facts( string $subject_type, int $subject_id, string $type, string $body, array $facts ): ?Event {
		if ( $subject_id <= 0 || [] === $facts ) {
			return null;
		}

		return $this->add(
			new Event(
				subject_type: $subject_type,
				subject_id: $subject_id,
				user_id: get_current_user_id() ?: null,
				type: $type,
				body: '' === $body ? null : $body,
				changes: array_values( $facts ),
			)
		);
	}

	public function record( string $subject_type, int $subject_id, string $type, string $body = '', ?int $user_id = null ): ?Event {
		if ( $subject_id <= 0 ) {
			return null;
		}

		return $this->add(
			new Event(
				subject_type: $subject_type,
				subject_id: $subject_id,
				/*
				 * Three cases, and the middle one matters. Null means "whoever
				 * is doing this", which is almost always right. NOBODY means
				 * "nobody here did this" — a client accepting from their own
				 * copy — and has to be said rather than inferred, because on
				 * that request get_current_user_id() is nobody anyway and the
				 * two would be indistinguishable until an administrator
				 * happened to be logged in on the same browser, at which point
				 * the trail would credit them with the client's decision.
				 */
				user_id: self::NOBODY === $user_id ? null : ( $user_id ?? ( get_current_user_id() ?: null ) ),
				type: $type,
				body: '' === trim( $body ) ? null : trim( $body ),
			)
		);
	}

	/**
	 * Record something, unless it has been recorded before.
	 *
	 * For the kinds where the first time is the whole of the news. Asking the
	 * table rather than keeping a flag on the document means there is one
	 * place the answer lives, and deleting the entry genuinely undoes it —
	 * which, now that entries can be deleted, is what somebody removing it
	 * would expect.
	 *
	 * @param array<int, array{label: string, from: string, to: string}> $facts
	 */
	public function record_first(
		string $subject_type,
		int $subject_id,
		string $type,
		string $body = '',
		array $facts = [],
		?int $user_id = null
	): ?Event {
		if ( $subject_id <= 0 || [] !== $this->for_subject( $subject_type, $subject_id, $type, 1 ) ) {
			return null;
		}

		return $this->add(
			new Event(
				subject_type: $subject_type,
				subject_id: $subject_id,
				user_id: self::NOBODY === $user_id ? null : ( $user_id ?? ( get_current_user_id() ?: null ) ),
				type: $type,
				body: '' === trim( $body ) ? null : trim( $body ),
				changes: [] === $facts ? null : array_values( $facts ),
			)
		);
	}

	/**
	 * Remove one entry.
	 *
	 * Scoped to its subject, and both are checked. The id alone would be
	 * enough to find the row and is not enough to be sure of it: ids come from
	 * one sequence across every document and every client, so a stale form or
	 * a mistyped parameter would otherwise delete an entry belonging to
	 * something else entirely, from a screen showing no sign of it.
	 */
	public function forget( int $id, string $subject_type, int $subject_id ): bool {
		global $wpdb;

		if ( $id <= 0 || $subject_id <= 0 ) {
			return false;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table.
		return (bool) $wpdb->delete(
			$this->table(),
			[
				'id'           => $id,
				'subject_type' => $subject_type,
				'subject_id'   => $subject_id,
			]
		);
	}

	/**
	 * Everything about one subject, when the subject itself is being deleted.
	 *
	 * Not the pruning the note at the head of this class is wary of: nobody is
	 * choosing which entries to lose. The thing they were about is gone, no
	 * screen can reach them again, and a row kept for an id that no longer
	 * exists is the next thing given that id's history — a database that
	 * forgets its counter on a restart hands the number out again.
	 *
	 * @return int How many entries went.
	 */
	public function forget_subject( string $subject_type, int $subject_id ): int {
		global $wpdb;

		if ( '' === $subject_type || $subject_id <= 0 ) {
			return 0;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table.
		return (int) $wpdb->delete(
			$this->table(),
			[
				'subject_type' => $subject_type,
				'subject_id'   => $subject_id,
			],
			[ '%s', '%d' ]
		);
	}

	/**
	 * One subject's history, newest first.
	 *
	 * @param string $type One of the Event types, or '' for everything.
	 * @return Event[]
	 */
	public function for_subject( string $subject_type, int $subject_id, string $type = '', int $limit = 100, int $offset = 0 ): array {
		global $wpdb;

		$sql    = 'SELECT * FROM %i WHERE subject_type = %s AND subject_id = %d';
		$params = [ $this->table(), $subject_type, $subject_id ];

		if ( '' !== $type ) {
			$sql     .= ' AND type = %s';
			$params[] = $type;
		}

		/*
		 * Newest first, and by id where two share a second — a save writes
		 * several entries in the same breath, and ordering by time alone lets
		 * MySQL return them in whatever order it likes, which on a paged list
		 * means an entry can appear on two pages or on none.
		 */
		$sql     .= ' ORDER BY created_at DESC, id DESC LIMIT %d OFFSET %d';
		$params[] = max( 1, $limit );
		$params[] = max( 0, $offset );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- the plugin's own table; $sql is fixed clauses with placeholders.
		$rows = $wpdb->get_results( $wpdb->prepare( $sql, ...$params ), ARRAY_A ) ?: [];

		return array_map( [ Event::class, 'from_row' ], $rows );
	}

	/**
	 * The latest of the given kinds across every document that still exists,
	 * newest first — the dashboard's record of what clients did.
	 *
	 * @param string[] $types Event types.
	 * @return Event[]
	 */
	public function recent_on_documents( array $types, int $limit = 8 ): array {
		global $wpdb;

		if ( [] === $types ) {
			return [];
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own tables.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT e.* FROM %i e JOIN %i d ON d.id = e.subject_id WHERE e.subject_type = %s AND e.type IN ( ' . implode( ', ', array_fill( 0, count( $types ), '%s' ) ) . ' ) ORDER BY e.created_at DESC, e.id DESC LIMIT %d',
				$this->table(),
				Schema::table( 'documents' ),
				Event::DOCUMENT,
				...array_merge( $types, [ max( 1, $limit ) ] )
			),
			ARRAY_A
		) ?: [];

		return array_map( [ Event::class, 'from_row' ], $rows );
	}

	/**
	 * How many entries of each kind, for the filter links.
	 *
	 * @return array<string, int>
	 */
	public function counts( string $subject_type, int $subject_id ): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT type, COUNT(*) AS total FROM %i WHERE subject_type = %s AND subject_id = %d GROUP BY type',
				$this->table(),
				$subject_type,
				$subject_id
			),
			ARRAY_A
		) ?: [];

		$counts = [ 'all' => 0 ];

		foreach ( $rows as $row ) {
			$counts[ $row['type'] ] = (int) $row['total'];
			$counts['all']         += (int) $row['total'];
		}

		return $counts;
	}
}
