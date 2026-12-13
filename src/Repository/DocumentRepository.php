<?php
/**
 * Document storage.
 *
 * @package PoliteReminder
 */

declare( strict_types=1 );

namespace PoliteReminder\Repository;

use PoliteReminder\Domain\AcceptAction;
use PoliteReminder\Domain\Client;
use PoliteReminder\Domain\Document;
use PoliteReminder\Domain\DocumentLine;
use PoliteReminder\Domain\DocumentStatus;
use PoliteReminder\Domain\DocumentType;
use PoliteReminder\Domain\LineInput;
use PoliteReminder\Domain\Totals;
use PoliteReminder\Domain\Event;
use PoliteReminder\Install\Schema;
use PoliteReminder\Support\Decimal;
use PoliteReminder\Support\Numbering;
use PoliteReminder\Support\PublicLink;
use PoliteReminder\Support\Settings;
use PoliteReminder\Support\Transaction;
use PoliteReminder\Support\Visitor;
use PoliteReminder\Support\Dates;
use PoliteReminder\Support\Words;
use RuntimeException;

defined( 'ABSPATH' ) || exit;

/**
 * Every query against documents and their lines.
 *
 * Saving lines recalculates them. Totals arriving from a form are a claim
 * about arithmetic somebody else did, and there is no reason to take it: the
 * inputs are stored, the figures are worked out here, and the two cannot
 * disagree because only one of them was ever believed.
 */
final class DocumentRepository {

	private function table(): string {
		return Schema::table( 'documents' );
	}

	/**
	 * A row marked paid by hand with nothing recorded against it, as SQL.
	 *
	 * Document::declared_paid() takes one at its word — the chip says Paid —
	 * so a figure of what is owed or overdue must leave it out too, or the
	 * dashboard counts as late an invoice its own page calls paid. Only
	 * older data carries the status; nothing can set it now.
	 */
	private static function declared_paid_sql( string $alias = '' ): string {
		$a = '' === $alias ? '' : $alias . '.';

		return "( {$a}status = '" . DocumentStatus::PAID . "' AND {$a}paid_total = 0 )";
	}

	private function lines_table(): string {
		return Schema::table( 'document_lines' );
	}

	public function find( int $id ): ?Document {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', $this->table(), $id ), ARRAY_A );

		return is_array( $row ) ? Document::from_row( $row ) : null;
	}

	/**
	 * @return DocumentLine[]
	 */
	public function lines( int $document_id ): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT * FROM %i WHERE document_id = %d ORDER BY sort_order ASC, id ASC',
				$this->lines_table(),
				$document_id
			),
			ARRAY_A
		) ?: [];

		return array_map( [ DocumentLine::class, 'from_row' ], $rows );
	}

	/**
	 * A document already carrying this number, if there is one.
	 *
	 * Numbers can be set by hand, and two documents sharing one is the single
	 * mistake in this screen that is genuinely hard to unpick afterwards.
	 */
	public function find_by_number( string $number, ?int $ignore_id = null ): ?Document {
		global $wpdb;

		$number = trim( $number );

		if ( '' === $number ) {
			return null;
		}

		// Ids start at 1, so ignoring id 0 ignores nothing.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table
		$row = $wpdb->get_row(
			$wpdb->prepare( 'SELECT * FROM %i WHERE number = %s AND id <> %d LIMIT 1', $this->table(), $number, $ignore_id ?? 0 ),
			ARRAY_A
		);

		return is_array( $row ) ? Document::from_row( $row ) : null;
	}

	public function save( Document $document ): Document {
		global $wpdb;

		$now  = current_time( 'mysql' );
		$data = $document->to_row();

		/*
		 * A document with nothing said about its currency takes the site's.
		 *
		 * Only when nothing was said: a value already on the document is what
		 * it was quoted in, and an invoice raised from an estimate has to keep
		 * the estimate's or the figures on it change meaning. Filled here
		 * rather than defaulted on the value object, because a constructor
		 * default has to be a constant and the only constant available was
		 * GBP — which quietly made every path that forgot to pass one a
		 * sterling document, on a site that might not bill in sterling.
		 */
		if ( '' === (string) ( $data['currency'] ?? '' ) ) {
			$data['currency'] = Settings::currency();
		}

		if ( null === $document->id ) {
			$data['created_at'] = $now;
			$data['updated_at'] = $now;

			$wpdb->insert( $this->table(), $data ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery

			$id = (int) $wpdb->insert_id;
		} else {
			$data['updated_at'] = $now;

			$wpdb->update( $this->table(), $data, [ 'id' => $document->id ] ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table

			$id = $document->id;
		}

		// From the first document on, the currency, date format and paper it was made with stay put until Localisation changes them.
		if ( null === $document->id ) {
			Settings::hold_regional();
		}

		/**
		 * Fires after a document is created or updated.
		 *
		 * @param int  $id     The document id.
		 * @param bool $is_new Whether this was an insert.
		 */
		do_action( 'polite_reminder_document_saved', $id, null === $document->id );

		$saved = $this->find( $id ) ?? $document;

		/*
		 * An address from birth.
		 *
		 * Not because a draft is public — it is not; the front-end router
		 * turns one away unless whoever asked can edit documents — but because
		 * the address is how anybody looks at it, including the person writing
		 * it. Without one there is no way to see a draft as it will arrive,
		 * and no PDF of it either.
		 *
		 * Minted only when there is none. An address already sitting in a
		 * client's inbox must not depend on nobody having pressed Save since,
		 * which is why token_for() writes the column directly rather than
		 * to_row() carrying it.
		 */
		if ( null === $saved->public_token || ! PublicLink::is_token( $saved->public_token ) ) {
			$this->token_for( $saved );

			$saved = $this->find( $id ) ?? $saved;
		}

		return $saved;
	}

	/**
	 * Replace a document's lines, recalculating every figure.
	 *
	 * @param LineInput[] $inputs
	 */
	public function save_lines( Document $document, array $inputs ): Document {
		global $wpdb;

		$id = (int) $document->id;

		// Blank rows are what a form full of empty line boxes produces. They
		// are dropped rather than stored, or every document collects a tail of
		// nothing that has to be filtered out everywhere it is read.
		$inputs = array_values( array_filter( $inputs, static fn( LineInput $line ): bool => ! $line->is_empty() ) );

		$rows  = [];
		$order = 0;

		foreach ( $inputs as $input ) {
			/*
			 * Position, and an identity if it has not got one.
			 *
			 * The lines are replaced wholesale below, so a row id does not
			 * survive. The uid does, which is what keeps anything an add-on
			 * hangs off a line attached to it.
			 */
			$ordered = $input->with(
				[
					'sort_order' => $order++,
					'uid'        => '' !== $input->uid ? $input->uid : bin2hex( random_bytes( 16 ) ),
				]
			);

			$rows[] = [
				'input'  => $ordered,
				'totals' => Totals::for_line( $ordered, $document->currency ),
			];
		}

		/*
		 * Replaced wholesale rather than diffed: a delete-and-insert cannot
		 * leave an orphan behind the way a partial update can.
		 *
		 * This used to say lines had no identity worth preserving because
		 * nothing referred to one. An add-on may refer to one now, by the uid
		 * above rather than the row id, which this throws away every time
		 * anybody saves.
		 */
		$totals = Totals::for_document( $rows, $document->currency );

		/*
		 * In one transaction. The lines were deleted and then inserted one
		 * at a time, so a timeout part way left an issued invoice with some
		 * of its lines and the total of all of them.
		 */
		return Transaction::run(
			function () use ( $wpdb, $id, $rows, $totals, $document ): Document {
				/*
				 * What the table holds for a line that this plugin has no
				 * field for stays with the line, by its uid. A column an
				 * add-on made is not written here while the add-on is
				 * switched off, and replacing the rows would empty it.
				 */
				$held = [];

				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table, read to be written back
				foreach ( (array) $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE document_id = %d', $this->lines_table(), $id ), ARRAY_A ) as $old ) {
					if ( '' !== (string) ( $old['uid'] ?? '' ) ) {
						$held[ (string) $old['uid'] ] = $old;
					}
				}

				Transaction::wrote( $wpdb->delete( $this->lines_table(), [ 'document_id' => $id ] ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table

				foreach ( $rows as $row ) {
					$line = new DocumentLine( id: null, document_id: $id, input: $row['input'], totals: $row['totals'] );
					$data = $line->to_row();

					// Only the columns this save does not write itself, and never the old row's id.
					$kept = array_diff_key( $held[ $row['input']->uid ] ?? [], $data, [ 'id' => true ] );

					Transaction::wrote( $wpdb->insert( $this->lines_table(), $data + $kept ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
				}

				return $this->save(
					$document->with(
						[
							'net_total'      => $totals['net'],
							'discount_total' => $totals['discount'],
							'tax_total'      => $totals['tax'],
							'gross_total'    => $totals['gross'],
						]
					)
				);
			}
		);
	}

	/**
	 * Give a document its number and mark it issued.
	 *
	 * The number is taken here rather than when the draft was started, so an
	 * abandoned draft does not leave a hole in the sequence.
	 */
	public function issue( Document $document, ?Client $client = null ): Document {
		if ( $document->is_issued() ) {
			return $document;
		}

		global $wpdb;

		/*
		 * One at a time per document. Two requests for the same draft — a
		 * double-click on Save, two people — each took a number before
		 * either had written one, and the loser's number was a gap in the
		 * sequence. Under the lock the second finds the first's number and
		 * takes none.
		 */
		$lock = 'pr_issue_' . (int) $document->id;
		$held = null !== $document->id && 1 === (int) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK( %s, 5 )', $lock ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a lock, nothing to cache

		try {
			$fresh = $held ? $this->find( (int) $document->id ) : null;

			if ( $fresh instanceof Document && $fresh->is_issued() ) {
				return $fresh;
			}

			return $this->issue_now( $document, $client );
		} finally {
			if ( $held ) {
				$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK( %s )', $lock ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a lock, nothing to cache
			}
		}
	}

	private function issue_now( Document $document, ?Client $client ): Document {
		// The series of the document's own date: an invoice dated 31 December and issued on 2 January is last year's.
		$allocated = $this->take_unused_number( $document->type, $document->issue_date );

		$changes = [
			'number'          => $allocated['number'],
			'number_series'   => $allocated['series'],
			'number_sequence' => $allocated['sequence'],
			'status'          => DocumentStatus::PENDING,
			'sent_at'         => current_time( 'mysql' ),
			'issue_date'      => $document->issue_date ?? (string) wp_date( 'Y-m-d' ),
		];

		/*
		 * And so is the wording, for the same reason the address is.
		 *
		 * A document that says nothing of its own says whatever the settings
		 * say, which is right while it is a draft and wrong the moment it has
		 * been sent: editing your default terms would quietly rewrite the
		 * terms of every estimate still waiting on an answer, including ones
		 * somebody is about to accept. What was sent is what it keeps saying.
		 */
		$wording = [
			'notes' => Settings::default_notes( $document->type ),
			'terms' => Settings::default_terms( $document->type ),
		];

		foreach ( $wording as $field => $default ) {
			if ( null === $document->{$field} && '' !== $default ) {
				$changes[ $field ] = $default;
			}
		}

		/*
		 * The address is not copied onto the document.
		 *
		 * It was — frozen at issue, so a client changing theirs did not
		 * rewrite what had already been sent. That is a defensible rule and it
		 * is not the one wanted here: a document shows where the client is,
		 * and correcting a client's address should correct every document that
		 * names them. What is already stored on older documents stays, and is
		 * used when there is no client left to ask.
		 */

		$issued = $this->save( $document->with( $changes ) );

		/*
		 * And an address, if it has none.
		 *
		 * Issuing is the moment a document becomes something that can be sent,
		 * which is the moment it needs somewhere to be sent to. This was left
		 * until the editing screen was next opened, because that is where the
		 * View button asks for it — so an issued document that nobody had
		 * opened since had no link, and the list beside it could offer no way
		 * to look at it. A write belongs in a write, not in the drawing of a
		 * list.
		 */
		$this->token_for( $issued );

		$issued = $this->find( (int) $issued->id ) ?? $issued;

		( new EventStore() )->record(
			Event::DOCUMENT,
			(int) $issued->id,
			Event::TYPE_ISSUED,
			sprintf(
				/* translators: %s: the number the document was given. */
				__( 'Issued as %s.', 'polite-reminder' ),
				$issued->display_number()
			)
		);

		/**
		 * Fires when a document is issued — the moment it becomes something a
		 * client can be given.
		 *
		 * Its own action rather than a check inside document_saved, because
		 * "saved" happens on every keystroke that reaches the database and
		 * this happens once. Anything that should occur when a client first
		 * gets to see a document belongs here.
		 *
		 * @param Document $issued The document, with its number and address.
		 */
		do_action( 'polite_reminder_document_issued', $issued );

		return $issued;
	}

	/**
	 * Move a document to a status, recording when it got there.
	 *
	 * The timestamps are not decoration: restoring an archived document reads
	 * them to work out where it had got to, so they have to be written
	 * wherever a status is set — a form, a link, or a dropdown that saves as
	 * soon as it is changed.
	 */
	/**
	 * The document behind a public link.
	 *
	 * A draft has no business being reachable — it is a document still being
	 * written — so it is refused here rather than at the template, where a
	 * later caller could forget. Everything else an issued document can be,
	 * including declined and expired, stays readable: a client who was sent a
	 * link should be able to open it again and see what they turned down.
	 */
	public function find_by_token( string $token, bool $allow_hidden = false ): ?Document {
		global $wpdb;

		if ( ! PublicLink::is_token( $token ) ) {
			return null;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table
		$row = $wpdb->get_row(
			$wpdb->prepare( 'SELECT * FROM %i WHERE public_token = %s', $this->table(), $token ),
			ARRAY_A
		);

		if ( ! is_array( $row ) ) {
			return null;
		}

		$document = Document::from_row( $row );

		/*
		 * A draft has never been sent and an archived document has been taken
		 * out of circulation; neither is something a client should be able to
		 * open, whatever link they were given or guessed.
		 *
		 * The exception is somebody who works here, who is allowed to look at
		 * what the client would see — which is most of the point of the View
		 * button on a draft. The caller says whether this is that person: the
		 * repository has no business asking who is logged in, and the check
		 * stays here rather than at the template, where a later caller could
		 * forget it and quietly publish both.
		 */
		if ( $allow_hidden ) {
			return $document;
		}

		return $document->is_draft() || DocumentStatus::ARCHIVED === $document->status ? null : $document;
	}

	/**
	 * The document's token, minting one the first time it is asked for.
	 *
	 * Not written by save(): to_row() is the editable document, and a link
	 * already sitting in a client's inbox must not depend on nobody having
	 * pressed Save since. The unique index is what makes the retry loop
	 * honest — a collision at 128 bits will not happen, and if the random
	 * source is broken enough that it does, this refuses rather than handing
	 * two clients the same address.
	 */
	public function token_for( Document $document ): string {
		global $wpdb;

		if ( null !== $document->public_token && PublicLink::is_token( $document->public_token ) ) {
			return $document->public_token;
		}

		if ( null === $document->id ) {
			return '';
		}

		for ( $attempt = 0; $attempt < 5; $attempt++ ) {
			$token = PublicLink::mint();

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table
			$written = $wpdb->update(
				$this->table(),
				[ 'public_token' => $token ],
				[ 'id' => $document->id ],
				[ '%s' ],
				[ '%d' ]
			);

			if ( false !== $written ) {
				return $token;
			}
		}

		throw new RuntimeException( 'Could not allocate a public token for document ' . (int) $document->id );
	}

	/**
	 * Give a document a link ending somebody chose.
	 *
	 * Its own method, and not part of save(), on purpose. The token is left out
	 * of to_row() so that pressing Save can never break a link already sitting
	 * in somebody's inbox — changing it has to be something you did rather than
	 * something that happened while you were doing something else.
	 *
	 * The old link stops working the moment this succeeds. There is no
	 * forwarding: the ending is the whole of the document's address and the
	 * only thing authorising it, so keeping the previous one alive would mean
	 * keeping a credential alive after it was replaced.
	 *
	 * @return bool False when the ending is malformed or already belongs to
	 *              another document.
	 */
	public function set_token( Document $document, string $token ): bool {
		global $wpdb;

		if ( null === $document->id || ! PublicLink::is_token( $token ) ) {
			return false;
		}

		if ( $token === $document->public_token ) {
			return true;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table
		$taken = $wpdb->get_var(
			$wpdb->prepare(
				'SELECT id FROM %i WHERE public_token = %s AND id <> %d LIMIT 1',
				$this->table(),
				$token,
				$document->id
			)
		);

		if ( null !== $taken ) {
			return false;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table
		$written = $wpdb->update(
			$this->table(),
			[ 'public_token' => $token ],
			[ 'id' => $document->id ],
			[ '%s' ],
			[ '%d' ]
		);

		return false !== $written;
	}

	/**
	 * What the client did, and the little that can be known about who did it.
	 *
	 * Written in one statement with the status, so a decision cannot be
	 * recorded without the evidence for it or the other way round. The name is
	 * what the client typed and nothing more — it is not identity, and it is
	 * stored as a claim, not a fact.
	 */
	public function record_decision(
		Document $document,
		string $status,
		string $name = '',
		string $reason = ''
	): Document {
		global $wpdb;

		if ( null === $document->id ) {
			return $document;
		}

		$now = current_time( 'mysql' );

		$fields = [
			'status'       => $status,
			'decided_name' => '' === $name ? null : $name,
			'decided_ip'   => self::client_ip(),
			'updated_at'   => $now,
		];

		/*
		 * Stamp now unless the document is already in this status, in which
		 * case the first answer is the one that counts. Keeping whatever was
		 * in the column regardless looked equivalent and was not: a document
		 * accepted, put back to pending and accepted again reported the first
		 * date, so the page said it had been accepted five days before the
		 * person actually pressed the button.
		 */
		$repeat = $document->status === $status;

		if ( DocumentStatus::ACCEPTED === $status ) {
			$fields['accepted_at'] = $repeat ? ( $document->accepted_at ?? $now ) : $now;
		}

		if ( DocumentStatus::DECLINED === $status ) {
			$fields['declined_at']    = $repeat ? ( $document->declined_at ?? $now ) : $now;
			$fields['decline_reason'] = '' === $reason ? null : $reason;
		}

		/*
		 * Only from the status it was read in. Two presses of Accept at once
		 * both found the estimate open; both wrote, both recorded it, and
		 * both raised an invoice. Now the second finds the status already
		 * moved, changes nothing, and is answered with how it stands.
		 */
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table
		$written = $wpdb->update( $this->table(), $fields, [ 'id' => $document->id, 'status' => $document->status ], null, [ '%d', '%s' ] );

		if ( ! $repeat && 1 !== (int) $written ) {
			return $this->find( $document->id ) ?? $document;
		}

		/*
		 * The one thing in the trail that nobody here did.
		 *
		 * Recorded with no user against it, so it reads as the client rather
		 * than as whoever last had the editing screen open — get_current_user_id()
		 * on this request is nobody, and taking the default would be worse
		 * than nothing: an entry attributed to a person who was not involved.
		 */
		( new EventStore() )->record(
			Event::DOCUMENT,
			(int) $document->id,
			Event::TYPE_CLIENT,
			DocumentStatus::ACCEPTED === $status
				? ( '' === $name
					/* translators: %s: the name the client gave. */
					? __( 'The client accepted it.', 'polite-reminder' )
					/* translators: %s: the name the client gave. */
					: sprintf( __( 'Accepted by %s.', 'polite-reminder' ), $name ) )
				: ( '' === $name
					? __( 'The client declined it.', 'polite-reminder' )
					/* translators: %s: the name the client gave. */
					: sprintf( __( 'Declined by %s.', 'polite-reminder' ), $name ) )
				// What they wrote when declining was kept and shown nowhere; it is the reason somebody needs.
				. ( DocumentStatus::DECLINED === $status && '' !== trim( $reason )
					/* translators: %s: what the client wrote when declining. */
					? ' ' . sprintf( __( 'Their reason: %s', 'polite-reminder' ), trim( $reason ) )
					: '' ),
			EventStore::NOBODY
		);

		$saved = $this->find( $document->id ) ?? $document;

		if ( DocumentStatus::ACCEPTED === $status ) {
			$this->after_accepting( $saved, true );
		}

		/**
		 * Fires when the client answers a document.
		 *
		 * After after_accepting(), so anything raised by the acceptance — an
		 * invoice, say — already exists by the time this runs and can
		 * be mentioned by whatever is listening.
		 *
		 * @param Document $saved  The document as it now stands.
		 * @param string   $status What the client said.
		 * @param string   $name   What they gave as their name, possibly empty.
		 */
		do_action( 'polite_reminder_document_answered', $saved, $status, $name );

		return $saved;
	}

	/**
	 * The address the decision came from.
	 *
	 * Visitor::ip does the work and carries the reasoning — this was a second
	 * copy of it, with its own copy of the filter, and two places that both
	 * decide what an address is are two places to disagree about it.
	 */
	private static function client_ip(): ?string {
		return Visitor::ip();
	}

	/**
	 * The documents raised from another one.
	 *
	 * @return Document[]
	 */
	/**
	 * Several at once, keyed by id: a list of thirty rows asked for its
	 * thirty parents one at a time.
	 *
	 * @param int[] $ids
	 * @return array<int, Document>
	 */
	public function find_many( array $ids ): array {
		global $wpdb;

		$ids = array_values( array_unique( array_filter( array_map( 'intval', $ids ) ) ) );

		if ( [] === $ids ) {
			return [];
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE id IN ( ' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ' )', ...[ $this->table(), ...$ids ] ), ARRAY_A ) ?: [];
		$found = [];

		foreach ( $rows as $row ) {
			$found[ (int) $row['id'] ] = Document::from_row( $row );
		}

		return $found;
	}

	/**
	 * The children of several documents, keyed by parent: one query for a
	 * list rather than two a row.
	 *
	 * @param int[] $parent_ids
	 * @return array<int, Document[]>
	 */
	public function children_of( array $parent_ids ): array {
		global $wpdb;

		$parent_ids = array_values( array_unique( array_filter( array_map( 'intval', $parent_ids ) ) ) );

		if ( [] === $parent_ids ) {
			return [];
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table
		$rows  = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE parent_id IN ( ' . implode( ',', array_fill( 0, count( $parent_ids ), '%d' ) ) . ' ) ORDER BY id ASC', ...[ $this->table(), ...$parent_ids ] ), ARRAY_A ) ?: [];
		$found = [];

		foreach ( $rows as $row ) {
			$found[ (int) $row['parent_id'] ][] = Document::from_row( $row );
		}

		return $found;
	}

	public function children( int $parent_id, string $type = '' ): array {
		global $wpdb;

		if ( $parent_id <= 0 ) {
			return [];
		}

		if ( '' === $type ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table
			$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE parent_id = %d ORDER BY id ASC', $this->table(), $parent_id ), ARRAY_A ) ?: [];
		} else {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table
			$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE parent_id = %d AND type = %s ORDER BY id ASC', $this->table(), $parent_id, $type ), ARRAY_A ) ?: [];
		}

		return array_map( [ Document::class, 'from_row' ], $rows );
	}

	/**
	 * Raise a draft invoice from an accepted estimate.
	 *
	 * A new row pointing back, not a copy — which is what the parent_id column
	 * was put there for, so that asking where a figure came from has an
	 * answer.
	 *
	 * Once only, and the guard is the link rather than a flag: an estimate can
	 * go accepted, back to pending, and accepted again, by either side, and
	 * two invoices for one job is worse than none because both look
	 * authoritative. Asking what already points at this estimate cannot drift
	 * out of step with what exists.
	 *
	 * A draft, so it takes no invoice number until somebody issues it. Numbers
	 * are the one thing that cannot be given back.
	 */
	/**
	 * What follows an estimate being accepted, whoever accepted it.
	 *
	 * One path with two triggers: the client pressing Accept on their own copy,
	 * and somebody here setting the status by hand because the client rang up.
	 * Two paths would mean the outcome depended on who pressed the button,
	 * which is the kind of difference that surfaces a month later as "why did
	 * I not get an invoice for that one".
	 *
	 * The acceptance is the important half and has already happened by the
	 * time this runs. So a failure here is recorded and swallowed rather than
	 * thrown: a client who has just agreed to spend money should not be shown
	 * an error page, and an invoice that did not get raised is a thing you can
	 * do by hand once you know.
	 */
	/**
	 * @param bool $by_client The client accepted, on the document's page —
	 *                        rather than somebody here recording that they
	 *                        did. Only then is the raised document issued.
	 */
	public function after_accepting( Document $estimate, bool $by_client = false ): ?Document {
		if ( DocumentType::ESTIMATE !== $estimate->type ) {
			return null;
		}

		/*
		 * What this estimate says, or what the settings say if it says
		 * nothing. Resolved once here so everything below is about what
		 * happens rather than about where the answer came from.
		 */
		$action = AcceptAction::resolve( $estimate->accept_action );

		/**
		 * Filters what accepting this estimate creates, once the estimate's
		 * own choice and the site's setting are folded together.
		 *
		 * @param string   $action   One of AcceptAction's.
		 * @param Document $estimate The estimate being accepted.
		 */
		$action = (string) apply_filters( 'polite_reminder_accept_action', $action, $estimate );

		if ( AcceptAction::NONE === $action ) {
			return null;
		}

		$raising = AcceptAction::raises( $action );

		if ( null === $raising ) {
			return null;
		}

		try {
			$invoice = $this->raise_from( $estimate, $raising );
		} catch ( \Throwable $e ) {
			( new EventStore() )->record(
				Event::DOCUMENT,
				(int) $estimate->id,
				Event::TYPE_STATUS,
				__( 'Accepted, but the invoice could not be raised automatically. Create one manually.', 'polite-reminder' ),
				EventStore::NOBODY
			);

			return null;
		}

		if ( null === $invoice ) {
			return null;
		}

		/*
		 * It goes out if the client is about to be shown it.
		 *
		 * A draft has no number and a link that does not open, so redirecting
		 * somebody to one lands them on a page telling them they may not see
		 * the thing they just agreed to pay for.
		 *
		 * And only when the client accepted, on the page. Recorded here — the
		 * client rang, or said yes in an email — nobody is being redirected,
		 * and the redirect setting was issuing and emailing the invoice all
		 * the same. It is raised as a draft to be checked and sent.
		 */
		$issued = $by_client && $estimate->accept_redirect;

		/**
		 * Filters whether the document an acceptance raised is issued there
		 * and then, rather than left a draft to be checked.
		 *
		 * @param bool     $issued    Whether it is.
		 * @param Document $raised    What was raised.
		 * @param Document $estimate  The estimate accepted.
		 * @param bool     $by_client Whether the client accepted it, on its page.
		 */
		$issued = (bool) apply_filters( 'polite_reminder_raised_is_issued', $issued, $invoice, $estimate, $by_client );

		if ( $issued ) {
			$invoice = $this->issue_if_sent( $invoice, DocumentStatus::PENDING );
		}

		$events = new EventStore();

		$events->record(
			Event::DOCUMENT,
			(int) $estimate->id,
			Event::TYPE_STATUS,
			sprintf(
				/**
				 * Filters the History sentence that says what an accepted
				 * estimate raised. %s is the raised document's number.
				 *
				 * @param string   $sentence The sentence, with %s for the number.
				 * @param Document $raised   What was raised.
				 * @param bool     $issued   Whether it was issued there and then.
				 */
				(string) apply_filters(
					'polite_reminder_raised_sentence',
					// Issued, not "sent": whether an email went is the issued document's own History entry, written when it goes.
					$issued
						/* translators: %s: a document number. */
						? __( 'Invoice raised and issued: %s.', 'polite-reminder' )
						/* translators: %s: a document number, or "Invoice (draft)". */
						: __( 'Draft invoice raised: %s.', 'polite-reminder' ),
					$invoice,
					$issued
				),
				$invoice->display_number()
			),
			EventStore::NOBODY
		);

		$events->record(
			Event::DOCUMENT,
			(int) $invoice->id,
			Event::TYPE_CREATED,
			sprintf(
				/* translators: %s: the estimate this came from. */
				__( 'Raised from %s when it was accepted.', 'polite-reminder' ),
				$estimate->display_number()
			),
			EventStore::NOBODY
		);

		return $invoice;
	}

	public function invoice_from( Document $estimate ): ?Document {
		return $this->raise_from( $estimate, DocumentType::INVOICE );
	}

	/**
	 * Raise a document of some kind from an accepted estimate: an invoice,
	 * or a type an add-on names. Raising one is the same act whatever the
	 * word on it.
	 */
	public function raise_from( Document $estimate, string $type ): ?Document {
		global $wpdb;

		if ( null === $estimate->id || DocumentType::ESTIMATE !== $estimate->type ) {
			return null;
		}

		/*
		 * One at a time per estimate, as issuing is. Two acceptances in the
		 * same moment each looked for an invoice, found none, and raised one:
		 * two numbered invoices for one job, both emailed, neither deletable.
		 * Under the lock the second finds the first's.
		 */
		$lock = 'pr_raise_' . (int) $estimate->id;
		$held = 1 === (int) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK( %s, 5 )', $lock ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a lock, nothing to cache

		try {
			return $this->raise_now( $estimate, $type );
		} finally {
			if ( $held ) {
				$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK( %s )', $lock ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a lock, nothing to cache
			}
		}
	}

	private function raise_now( Document $estimate, string $type ): ?Document {

		/*
		 * Anything already raised counts, whichever kind of bill. An estimate
		 * that has one against it must not also grow an invoice the next time
		 * somebody presses accept — and a bill that has since changed its
		 * heading is that same document, still the one thing this estimate
		 * turned into.
		 */
		$already = [];

		foreach ( DocumentType::bills() as $bill ) {
			$already = array_merge( $already, $this->children( (int) $estimate->id, $bill ) );
		}

		if ( [] !== $already ) {
			return $already[0];
		}

		$terms = Settings::payment_terms_for( (int) $estimate->client_id );

		/*
		 * What carries over is what the client agreed to: the lines, the
		 * money, and the address as it was frozen onto the estimate.
		 *
		 * The wording does not. An estimate's terms say the offer stands for
		 * thirty days, which is nonsense on a bill — the invoice takes the
		 * invoice defaults by saying nothing of its own, the same as any other
		 * new document.
		 */
		$raised = new Document(
			type: $type,
			status: DocumentStatus::DRAFT,
			parent_id: (int) $estimate->id,
			client_id: $estimate->client_id,
			currency: $estimate->currency,
			issue_date: (string) wp_date( 'Y-m-d' ),
			due_date: (string) wp_date( 'Y-m-d', strtotime( '+' . $terms . ' days' ) ),
			subject: $estimate->subject,
			reference: $estimate->reference,
			bill_to: $estimate->bill_to,
		);

		/**
		 * Filters the document an accepted estimate raises, before it is
		 * saved: where an add-on carries its own fields across from the
		 * estimate.
		 *
		 * @param Document $raised   The document about to be saved.
		 * @param Document $estimate The estimate it is raised from.
		 */
		$filtered = apply_filters( 'polite_reminder_raised_document', $raised, $estimate );

		$invoice = $this->save( $filtered instanceof Document ? $filtered : $raised );

		/**
		 * Filters the lines an accepted estimate carries onto what it
		 * raises: every line that counts, as it stands. An add-on that
		 * keeps fields of its own on a line says what becomes of them.
		 *
		 * @param LineInput[] $lines    The lines, in order.
		 * @param Document    $estimate The estimate they come from.
		 */
		$lines = (array) apply_filters(
			'polite_reminder_raised_lines',
			array_values(
				array_map(
					static fn( DocumentLine $line ): LineInput => $line->input,
					array_filter( $this->lines( (int) $estimate->id ), static fn( DocumentLine $line ): bool => $line->input->counts() )
				)
			),
			$estimate
		);

		$lines = array_filter( $lines, static fn( $line ): bool => $line instanceof LineInput );

		return $this->save_lines( $invoice, array_values( $lines ) );
	}

	public function set_status( Document $document, string $status ): Document {
		$document = $this->issue_if_sent( $document, $status );

		$now = current_time( 'mysql' );

		$stamp = match ( $status ) {
			DocumentStatus::PENDING  => null === $document->sent_at ? [ 'sent_at' => $now ] : [],
			DocumentStatus::ACCEPTED => null === $document->accepted_at ? [ 'accepted_at' => $now ] : [],
			DocumentStatus::DECLINED => null === $document->declined_at ? [ 'declined_at' => $now ] : [],
			DocumentStatus::PAID     => null === $document->paid_at ? [ 'paid_at' => $now ] : [],
			default                  => [],
		};

		$saved = $this->save( $document->with( array_merge( [ 'status' => $status ], $stamp ) ) );

		if ( DocumentStatus::ACCEPTED === $status ) {
			$this->after_accepting( $saved );
		}

		return $saved;
	}

	/**
	 * Issue a document if the status it is being given says it has gone out.
	 *
	 * Issuing is what a status says rather than a button somebody presses.
	 * There was a "Save and issue" beside Save, which made issuing a second
	 * thing to remember and left the two able to disagree — a document could
	 * read Pending and have no number.
	 *
	 * Pending is the status that means it has gone to the client. Accepted,
	 * declined and paid are answers to a document that went, so they mean it
	 * too: reaching one of them without a number would leave an answer to
	 * something that was never sent.
	 *
	 * Draft and archived are left alone. Archiving an unsent draft is binning
	 * it, and binning it should not burn a number.
	 *
	 * Issuing is not undone by setting the status back afterwards, which is
	 * honest rather than a shortcoming: an allocated number cannot be handed
	 * to anything else, because somewhere there may be a copy of the document
	 * wearing it.
	 */
	public function issue_if_sent( Document $document, string $status ): Document {
		if ( $document->is_issued() || null === $document->id ) {
			return $document;
		}

		if ( ! in_array( $status, [ DocumentStatus::PENDING, DocumentStatus::ACCEPTED, DocumentStatus::DECLINED, DocumentStatus::PAID ], true ) ) {
			return $document;
		}

		/*
		 * The client is looked up here rather than passed in, because the
		 * places that set a status have different amounts of the world to
		 * hand. It is for the billing address, which issuing copies onto the
		 * document so that a client who later moves premises does not rewrite
		 * what was already sent.
		 */
		$client = null !== $document->client_id
			? ( new ClientRepository() )->find( (int) $document->client_id )
			: null;

		/*
		 * Held until the status is put back: issuing leaves a document pending
		 * for a moment, and a draft set straight to Accepted was announced to
		 * the client as waiting for their answer in that moment.
		 */
		do_action( 'polite_reminder_hold_notifications' );

		try {
			$issued = $this->issue( $document, $client );

			/*
			 * issue() leaves a document pending, which is right for the status
			 * that caused it and wrong for the other three. The caller asked for
			 * one of them, so the document is put back to it rather than being
			 * quietly rewound to the moment before the answer.
			 */
			return $status === $issued->status ? $issued : $this->save( $issued->with( [ 'status' => $status ] ) );
		} finally {
			do_action( 'polite_reminder_release_notifications' );
		}
	}

	/**
	 * The conditions that stop a stored status being what the row shows.
	 *
	 * Document::display_status() answers in an order — settled, part paid,
	 * expired, overdue, dated ahead, then whatever is stored — and every one
	 * of those is worked out from a column rather than written to one. This is
	 * the same order said as SQL, so a filter for a stored status returns
	 * exactly the documents whose chip shows it.
	 *
	 * Draft and archived are never overridden, so they get nothing.
	 *
	 * @return array<int, array{0: string, 1: array<int, string>}>
	 */
	private function not_overridden( string $type, string $status ): array {
		if ( in_array( $status, [ DocumentStatus::DRAFT, DocumentStatus::ARCHIVED ], true ) ) {
			return [];
		}

		$today = (string) wp_date( 'Y-m-d' );
		$out   = [];

		// Settled, and partly settled, outrank anything stored.
		if ( DocumentType::ESTIMATE !== $type ) {
			$out[] = [ 'NOT ( d.gross_total > 0 AND d.paid_total >= d.gross_total )', [] ];

			if ( DocumentStatus::PAID !== $status ) {
				$out[] = [ 'd.paid_total <= 0', [] ];
			}
		}

		/*
		 * Expiry and lateness only apply to a document still open, which is
		 * what is_expired() and is_overdue() check before reading the date.
		 * A declined estimate is declined, not expired.
		 */
		if ( DocumentStatus::is_open( $status ) ) {
			if ( DocumentType::ESTIMATE === $type ) {
				$out[] = [ 'NOT ( d.valid_until IS NOT NULL AND d.valid_until < %s )', [ $today ] ];
			} else {
				$out[] = [ 'NOT ( d.due_date IS NOT NULL AND d.due_date < %s )', [ $today ] ];
			}
		}

		return $out;
	}

	/**
	 * Copy a document and its lines into a fresh draft.
	 *
	 * The copy is a draft with no number: it has not been issued, and giving
	 * it one here would burn a number on something nobody has sent. Dates move
	 * to today, because a duplicate of last month's estimate is this month's
	 * offer, and its validity would otherwise start already expired.
	 */
	public function duplicate( Document $document ): Document {
		$today = (string) wp_date( 'Y-m-d' );

		$days = null !== $document->issue_date && null !== $document->valid_until
			? max( 0, (int) round( ( strtotime( $document->valid_until ) - strtotime( $document->issue_date ) ) / DAY_IN_SECONDS ) )
			: Settings::estimate_validity();

		$due_days = null !== $document->issue_date && null !== $document->due_date
			? max( 0, (int) round( ( strtotime( $document->due_date ) - strtotime( $document->issue_date ) ) / DAY_IN_SECONDS ) )
			: Settings::payment_terms();

		$copy = $this->save(
			$document->with(
				[
					'id'              => null,
					'status'          => DocumentStatus::DRAFT,
					'number'          => '',
					'number_series'   => '',
					'number_sequence' => 0,
					'issue_date'      => $today,
					'valid_until'     => (string) wp_date( 'Y-m-d', strtotime( '+' . $days . ' days' ) ),
					// Due the same span after today as the original was after its date; a copy of last month's invoice is not overdue on arrival.
					'due_date'        => (string) wp_date( 'Y-m-d', strtotime( '+' . $due_days . ' days' ) ),
					// Its own document: not raised from the original's estimate, and the client's PO number was for that job.
					'parent_id'       => null,
					'reference'       => null,
					'bill_to'         => [],
					'sent_at'         => null,
					'accepted_at'     => null,
					'declined_at'     => null,
					// Nothing is paid on a copy. It carried the original's figure, so a paid invoice duplicated as paid.
					'paid_total'      => 0,
					'paid_at'         => null,
				]
			)
		);

		$copy = $this->save_lines(
			$copy,
			array_map( static fn( DocumentLine $line ): LineInput => $line->input, $this->lines( (int) $document->id ) )
		);

		/**
		 * Fires when a document has been copied: where an add-on copies
		 * what it keeps about the original.
		 *
		 * @param Document $copy     The new draft.
		 * @param Document $original What it was copied from.
		 */
		do_action( 'polite_reminder_document_duplicated', $copy, $document );

		return $copy;
	}

	/**
	 * The next number in the series that nothing is already using.
	 *
	 * The counter is not the only thing that decides a number. Somebody can
	 * set the series to carry on from an old sequence, and somebody can type a
	 * number onto a document by hand — both of which can put the counter
	 * behind a number already in use. Handing that number out again is the one
	 * mistake here that is genuinely hard to unpick afterwards, so the counter
	 * is advanced past anything taken rather than trusted blindly.
	 *
	 * @return array{number: string, series: string, sequence: int}
	 */
	private function take_unused_number( string $type, ?string $on = null ): array {
		// Bounded: a series where the next thousand numbers are all taken is a
		// broken configuration, and looping forever would hide it rather than
		// report it.
		for ( $attempt = 0; $attempt < 1000; $attempt++ ) {
			$allocated = Numbering::take( $type, $on );

			if ( null === $this->find_by_number( $allocated['number'] ) ) {
				return $allocated;
			}
		}

		throw new RuntimeException(
			esc_html__( 'Could not find an unused number for this document. Check the numbering settings.', 'polite-reminder' )
		);
	}

	/**
	 * Search and page through documents of one type.
	 *
	 * @param array{type?: string, search?: string, status?: string, client_id?: int, orderby?: string, order?: string, per_page?: int, page?: int} $args
	 * @return array{items: Document[], total: int}
	 */
	/**
	 * The months documents of a type fall in, newest first.
	 *
	 * For the date filters, the way WordPress builds the one on the posts
	 * list: only months that have something in them, so the list is as long as
	 * the data and no longer.
	 *
	 * @return array<int, array{month: string, label: string}>
	 */
	/**
	 * @param string|string[] $type One kind, or every kind a list shows — an invoices list shows every kind of bill.
	 */
	public function months( string|array $type, string $column = 'issue_date' ): array {
		global $wpdb;

		// Whitelisted as well as quoted: the caller never supplies the column.
		$column = in_array( $column, [ 'valid_until', 'due_date' ], true ) ? $column : 'issue_date';
		$types  = array_values( array_filter( (array) $type, 'is_string' ) ) ?: [ '' ];

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table
		$rows = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT DISTINCT DATE_FORMAT(%i, '%%Y%%m') FROM %i WHERE type IN ( " . implode( ',', array_fill( 0, count( $types ), '%s' ) ) . ' ) AND %i IS NOT NULL ORDER BY 1 DESC',
				array_merge( [ $column, $this->table() ], $types, [ $column ] )
			)
		) ?: [];

		$months = [];

		foreach ( $rows as $month ) {
			$month = (string) $month;

			if ( 6 !== strlen( $month ) ) {
				continue;
			}

			$months[] = [
				'month' => $month,
				'label' => Dates::say( 'F Y', substr( $month, 0, 4 ) . '-' . substr( $month, 4, 2 ) . '-01' ),
			];
		}

		return $months;
	}

	/**
	 * The clients who have documents of a type, by id.
	 *
	 * Only those that do. A list of every client on the site would be a
	 * filter mostly made of options that return nothing.
	 *
	 * @return array<int, string>
	 */
	/**
	 * @param string|string[] $type One kind, or every kind a list shows.
	 */
	public function clients_with_documents( string|array $type ): array {
		global $wpdb;

		$types = array_values( array_filter( (array) $type, 'is_string' ) ) ?: [ '' ];

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own tables
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT DISTINCT d.client_id, c.name FROM %i d INNER JOIN %i c ON c.id = d.client_id WHERE d.type IN ( ' . implode( ',', array_fill( 0, count( $types ), '%s' ) ) . ' ) ORDER BY c.name ASC',
				...[ $this->table(), Schema::table( 'clients' ), ...$types ]
			),
			ARRAY_A
		) ?: [];

		$clients = [];

		foreach ( $rows as $row ) {
			$clients[ (int) $row['client_id'] ] = (string) $row['name'];
		}

		return $clients;
	}

	public function query( array $args = [] ): array {
		global $wpdb;

		$type     = DocumentType::is_stored( (string) ( $args['type'] ?? '' ) ) ? (string) $args['type'] : DocumentType::ESTIMATE;

		/*
		 * A list can be about more than one kind. An invoice and another kind
		 * of bill an add-on names are one document under two headings, so the
		 * invoices screen shows both — and 'type' stays the one everything
		 * else here reasons about, because the derived statuses and the
		 * deadline still differ between estimates and the rest, not between
		 * kinds of bill.
		 */
		$types = array_values(
			array_filter(
				(array) ( $args['types'] ?? [ $type ] ),
				static fn( $one ): bool => is_string( $one ) && DocumentType::is_stored( $one )
			)
		);

		if ( [] === $types ) {
			$types = [ $type ];
		}
		$search   = trim( (string) ( $args['search'] ?? '' ) );
		$status   = (string) ( $args['status'] ?? '' );
		$per_page = max( 1, (int) ( $args['per_page'] ?? 20 ) );
		$page     = max( 1, (int) ( $args['page'] ?? 1 ) );

		$where  = [ 'd.type IN ( ' . implode( ', ', array_fill( 0, count( $types ), '%s' ) ) . ' )' ];
		$params = $types;

		if ( DocumentStatus::PAID === $status && DocumentType::ESTIMATE !== $type ) {
			/*
			 * Settled is settled, whether somebody set the status or the money
			 * simply arrived. Without this a document paid in full wore a PAID
			 * chip on its row and was missing from the list of paid ones,
			 * which is the list contradicting itself.
			 *
			 * Pending and part paid are allowed to overlap — a document can be
			 * unanswered and late, or unanswered and partly settled — but paid
			 * is an outcome, and an outcome that two views disagree about is a
			 * figure nobody can rely on.
			 */
			$where[]  = '( d.status = %s OR ( d.gross_total > 0 AND d.paid_total >= d.gross_total AND d.status NOT IN ( %s, %s ) ) )';
			$params[] = DocumentStatus::PAID;
			$params[] = DocumentStatus::DRAFT;
			$params[] = DocumentStatus::ARCHIVED;
		} elseif ( DocumentStatus::is_settable( $status, $type ) ) {
			$where[]  = 'd.status = %s';
			$params[] = $status;

			/*
			 * And nothing is overriding it on the row.
			 *
			 * A view means "the chip says this". Without that, a pending
			 * invoice with a payment against it appeared under Pending and
			 * under Part paid, wearing a PART PAID chip in both — the list
			 * counting one document twice and contradicting itself once. The
			 * same was true of overdue and expired and had been all along.
			 */
			foreach ( $this->not_overridden( $type, $status ) as [ $clause, $extra ] ) {
				$where[] = $clause;
				$params  = array_merge( $params, $extra );
			}
		} elseif ( DocumentStatus::EXPIRED === $status ) {
			// Expired is a view over waiting documents whose date has gone by,
			// not a stored state, so it is a condition rather than a match.
			$where[]  = 'd.status = %s AND d.valid_until IS NOT NULL AND d.valid_until < %s';
			$params[] = DocumentStatus::PENDING;
			$params[] = (string) wp_date( 'Y-m-d' );
		} elseif ( DocumentStatus::OVERDUE === $status ) {
			// The same shape as expired, read from the date an invoice was due
			// rather than the date an estimate was good until.
			$where[]  = 'd.status = %s AND d.due_date IS NOT NULL AND d.due_date < %s'
				// Something left to pay, as on the chip: a paid invoice past its date is paid, and one for nothing owes nothing.
				. ' AND d.gross_total > d.paid_total';
			$params[] = DocumentStatus::PENDING;
			$params[] = (string) wp_date( 'Y-m-d' );
		} elseif ( DocumentStatus::PART_PAID === $status ) {
			/*
			 * Money has come and it is not all of it. Read from the two
			 * totals, the same way Document::is_part_paid() reads them, so the
			 * filter and the chip on the row can never disagree about which
			 * documents are in this state.
			 *
			 * A draft is excluded because a draft is not owed yet, and
			 * archived because it is out of the list by definition. So is one
			 * past its due date: it wears an OVERDUE chip, and a view has to
			 * mean "the chip says this" or the list contradicts itself.
			 */
			$where[]  = 'd.paid_total > 0 AND d.paid_total < d.gross_total AND d.status NOT IN ( %s, %s )'
				. ' AND NOT ( d.due_date IS NOT NULL AND d.due_date < %s )';
			$params[] = DocumentStatus::DRAFT;
			$params[] = DocumentStatus::ARCHIVED;
			$params[] = (string) wp_date( 'Y-m-d' );
		}

		if ( isset( $args['client_id'] ) && (int) $args['client_id'] > 0 ) {
			$where[]  = 'd.client_id = %d';
			$params[] = (int) $args['client_id'];
		}

		/*
		 * Everything issued on or after a date, for the range control on a
		 * client's record. Compared against the plain column so the index on it
		 * still applies, and only accepted as a full ISO date — these come from
		 * a fixed set of offsets, so anything else was not chosen and is
		 * ignored rather than guessed at, the same as the month filters below.
		 */
		$since = (string) ( $args['since'] ?? '' );

		if ( 1 === preg_match( '/^[0-9]{4}-[0-9]{2}-[0-9]{2}$/', $since ) ) {
			$where[]  = 'd.issue_date >= %s';
			$params[] = $since;
		}

		/*
		 * A month, as YYYYMM. Compared on the text of the date rather than
		 * with YEAR() and MONTH(), so the index on the column can still be
		 * used — wrapping a column in a function is how a filter on a date
		 * turns into a full scan.
		 *
		 * Six digits or nothing. This began by stripping out everything that
		 * was not a digit, which quietly turned "2026-01" into January and
		 * would have turned most of a query string into some month or other.
		 * These values come from a list of six-digit options: anything else
		 * was not chosen from it, and the right answer to a filter nobody
		 * could have picked is to ignore it rather than to guess.
		 */
		foreach ( [ 'issued_month' => 'd.issue_date', 'due_month' => DocumentType::ESTIMATE === $type ? 'd.valid_until' : 'd.due_date' ] as $arg => $column ) {
			$month = (string) ( $args[ $arg ] ?? '' );

			if ( 1 !== preg_match( '/^[0-9]{6}$/', $month ) ) {
				continue;
			}

			$where[]  = $column . ' LIKE %s';
			$params[] = substr( $month, 0, 4 ) . '-' . substr( $month, 4, 2 ) . '-%';
		}

		/*
		 * Unpaid and falling due within so many days from today: the same
		 * documents due_within() adds up, so the dashboard card and the list
		 * it opens agree.
		 */
		$within = (int) ( $args['due_within'] ?? 0 );

		if ( $within > 0 && DocumentType::ESTIMATE === $type ) {
			// For an estimate, running out: pending, with its valid-until date in the window.
			$where[]  = 'd.status = %s AND d.valid_until IS NOT NULL AND d.valid_until >= %s AND d.valid_until <= %s';
			$params[] = DocumentStatus::PENDING;
			$params[] = (string) wp_date( 'Y-m-d' );
			$params[] = (string) wp_date( 'Y-m-d', strtotime( '+' . $within . ' days' ) );
		} elseif ( $within > 0 ) {
			$where[]  = 'd.gross_total > d.paid_total AND d.status NOT IN ( %s, %s )'
				. ' AND d.due_date IS NOT NULL AND d.due_date >= %s AND d.due_date <= %s';
			$params[] = DocumentStatus::DRAFT;
			$params[] = DocumentStatus::ARCHIVED;
			$params[] = (string) wp_date( 'Y-m-d' );
			$params[] = (string) wp_date( 'Y-m-d', strtotime( '+' . $within . ' days' ) );
		}

		// Owed: sent, and not settled.
		if ( ! empty( $args['unpaid'] ) ) {
			$where[]  = 'd.gross_total > d.paid_total AND d.status NOT IN ( %s, %s ) AND NOT ' . self::declared_paid_sql( 'd' );
			$params[] = DocumentStatus::DRAFT;
			$params[] = DocumentStatus::ARCHIVED;
		}

		/*
		 * A payment landed between two days, both included, as Y-m-d. Money,
		 * here and below: these are the documents behind a figure for what
		 * was received, and a payment that is not money is not in it.
		 */
		$paid_from = (string) ( $args['paid_from'] ?? '' );
		$paid_to   = (string) ( $args['paid_to'] ?? '' );

		if ( 1 === preg_match( '/^[0-9]{4}-[0-9]{2}-[0-9]{2}$/', $paid_from ) && 1 === preg_match( '/^[0-9]{4}-[0-9]{2}-[0-9]{2}$/', $paid_to ) ) {
			$where[]  = 'EXISTS ( SELECT 1 FROM %i p WHERE p.document_id = d.id AND p.paid_on >= %s AND p.paid_on <= %s AND p.method NOT IN ( ' . implode( ', ', array_fill( 0, count( PaymentRepository::not_received() ), '%s' ) ) . ' )' . ' )';
			$params[] = Schema::table( 'payments' );
			$params[] = $paid_from;
			$params[] = $paid_to;
			array_push( $params, ...PaymentRepository::not_received() );
		}

		/*
		 * A payment landed in the month, as YYYYMM: the documents behind the
		 * "received this month" figure, which is counted by the day the money
		 * arrived.
		 */
		$paid = (string) ( $args['paid_month'] ?? '' );

		if ( 1 === preg_match( '/^[0-9]{6}$/', $paid ) ) {
			$where[]  = 'EXISTS ( SELECT 1 FROM %i p WHERE p.document_id = d.id AND p.paid_on LIKE %s AND p.method NOT IN ( ' . implode( ', ', array_fill( 0, count( PaymentRepository::not_received() ), '%s' ) ) . ' )' . ' )';
			$params[] = Schema::table( 'payments' );
			$params[] = substr( $paid, 0, 4 ) . '-' . substr( $paid, 4, 2 ) . '-%';
			array_push( $params, ...PaymentRepository::not_received() );
		}

		/**
		 * Filters the conditions a list query applies, for an add-on's own
		 * narrowing.
		 *
		 * @param array{0: string[], 1: array<int, mixed>} $conditions The WHERE clauses and their values.
		 * @param array<string, mixed>                      $args       What was asked for.
		 */
		[ $where, $params ] = (array) apply_filters( 'polite_reminder_document_query_where', [ $where, $params ], $args );

		if ( '' !== $search ) {
			$like     = '%' . $wpdb->esc_like( $search ) . '%';
			$where[]  = '( d.number LIKE %s OR d.reference LIKE %s OR d.subject LIKE %s OR c.name LIKE %s )';
			$params[] = $like;
			$params[] = $like;
			$params[] = $like;
			$params[] = $like;
		}

		$allowed = [
			'number'      => 'd.number_sequence',
			'client'      => 'c.name',
			/*
			 * Falling back to when it was made. A document without an issue
			 * date is one nobody has dated yet, which is a new one — and plain
			 * d.issue_date sorts NULL last descending, so the newest thing on
			 * the site went to the last page of a list ordered by date.
			 */
			'issue_date'  => 'COALESCE( d.issue_date, DATE( d.created_at ) )',
			'valid_until' => 'd.valid_until',
			'total'       => 'd.gross_total',
			'status'      => 'd.status',
			'subject'     => 'd.subject',
			/*
			 * Whether this one is tied to another, which is not a column.
			 *
			 * Both directions in one expression: an invoice points at its
			 * estimate, and an estimate is pointed at by its invoices. A list
			 * only ever shows the one direction, so only one half of this can
			 * be true on any given screen — but writing both means the sort works on
			 * either without the query needing to know which it is on.
			 *
			 * It sorts into two groups rather than into an order. That is
			 * what the column holds: not a value, but whether there is one.
			 */
			'linked'      => '( d.parent_id IS NOT NULL OR EXISTS ( SELECT 1 FROM ' . $this->table() . ' x WHERE x.parent_id = d.id ) )',
			// Which of the two a row is, on the screen that shows both.
			'type'        => 'd.type',
		];

		/*
		 * Whitelisted rather than escaped: an order clause cannot be prepared,
		 * so the only safe version is one the caller never supplies. An
		 * extension adds its own expressions here, written in its code; the
		 * request only ever picks a key.
		 */
		$allowed = (array) apply_filters( 'polite_reminder_document_query_orders', $allowed, $args );
		$orderby = $allowed[ (string) ( $args['orderby'] ?? '' ) ] ?? 'd.id';
		$order   = 'asc' === strtolower( (string) ( $args['order'] ?? 'desc' ) ) ? 'ASC' : 'DESC';

		/*
		 * The conditions are fragments with placeholders, each with its values
		 * in $params, so the query is put together here and prepared once.
		 */
		$from   = ' FROM %i d LEFT JOIN %i c ON c.id = d.client_id WHERE ' . implode( ' AND ', $where );
		$params = array_merge( [ $this->table(), Schema::table( 'clients' ) ], $params );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- $from is fixed text and placeholder fragments, prepared with their values
		$total = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*)' . $from, $params ) );

		// A view's count asks only how many: fetching a row to throw away was a query a view.
		if ( ! empty( $args['count_only'] ) ) {
			return [
				'items' => [],
				'total' => $total,
			];
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- as above; the order comes from the allow-list in $allowed
		$rows = $wpdb->get_results(
			$wpdb->prepare( // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- the fragments in $from carry their own placeholders
				'SELECT d.*' . $from . " ORDER BY {$orderby} {$order}, d.id DESC LIMIT %d OFFSET %d", // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- fragments prepared with $params; the order is from the allow-list
				array_merge( $params, [ $per_page, ( $page - 1 ) * $per_page ] )
			),
			ARRAY_A
		) ?: [];

		return [
			'items' => array_map( [ Document::class, 'from_row' ], $rows ),
			'total' => $total,
		];
	}

	/**
	 * How many documents of a type sit in each status.
	 *
	 * @return array<string, int>
	 */
	public function counts( string $type, array $types = [] ): array {
		global $wpdb;

		/*
		 * The same widening as query(): the invoices screen counts every kind
		 * of bill together, because it lists them together. A view
		 * whose number does not match the rows under it is worse than no
		 * number.
		 */
		$types = array_values(
			array_filter( [] === $types ? [ $type ] : $types, static fn( $one ): bool => is_string( $one ) && DocumentType::is_valid( $one ) )
		);

		if ( [] === $types ) {
			$types = [ $type ];
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table
		$rows = $wpdb->get_results(
			$wpdb->prepare( 'SELECT status, COUNT(*) AS total FROM %i WHERE type IN ( ' . implode( ',', array_fill( 0, count( $types ), '%s' ) ) . ' ) GROUP BY status', ...[ $this->table(), ...$types ] ),
			ARRAY_A
		) ?: [];

		$counts = [ 'all' => 0 ];

		foreach ( $rows as $row ) {
			$counts[ (string) $row['status'] ] = (int) $row['total'];
			$counts['all']                    += (int) $row['total'];
		}

		/*
		 * Every view counted by the query that view runs, so the number
		 * beside a view is the number of rows it opens. These were separate
		 * SQL written alongside the filters, and they drifted: the overdue
		 * count, and the list under it, took in invoices already paid.
		 */
		$statuses = [];

		foreach ( $types as $one ) {
			$statuses = array_merge( $statuses, DocumentStatus::filterable( $one ) );
		}

		$views = array_fill_keys( array_unique( $statuses ), [] );

		if ( in_array( DocumentType::ESTIMATE, $types, true ) ) {
			$views['expiring'] = [ 'due_within' => Document::EXPIRING_DAYS ];
		}

		foreach ( $views as $status => $extra ) {
			$counts[ $status ] = (int) $this->query(
				array_merge(
					[
						'type'     => $type,
						'types'    => $types,
						'status'     => 'expiring' === $status ? '' : $status,
						'per_page'   => 1,
						'count_only' => true,
					],
					$extra
				)
			)['total'];
		}

		return $counts;
	}

	/**
	 * Totals per client, for the clients list.
	 *
	 * One query for a whole page, which is the seam ClientTotals leaves open.
	 *
	 * @param int[] $client_ids
	 * @return array<int, array{estimates: int, invoices: int, outstanding: int}>
	 */
	/**
	 * One client's account, as figures.
	 *
	 * Archived documents are left out throughout, the way the list totals leave
	 * them out: filing something away is saying it no longer counts, and a
	 * client whose old work is archived should not still be shown owing on it.
	 *
	 * Drafts are counted but never owed. A document nobody has been sent is not
	 * money outstanding, however complete it looks on the screen.
	 *
	 * Overdue is the part of outstanding whose due date has gone by. It is a
	 * subset, not a separate sum: a client owing 500 of which 200 is late is
	 * owed 500, and the two figures are meant to be read together.
	 *
	 * Two kinds of figure, and only one of them takes the date range.
	 *
	 * Invoiced, received and the counts are flows: sums over a period, and
	 * "invoiced in the last three months" is a sentence. Outstanding and
	 * overdue are balances — what is owed as of today — and narrowing those to
	 * a window would answer a different question while looking like the same
	 * one. A client owing five thousand from last year would read as owing
	 * nothing under "last 3 months", which is the kind of wrong that gets
	 * somebody not chased.
	 *
	 * @return array{estimates: int, invoices: int, invoiced: int, received: int, outstanding: int, overdue: int}
	 */
	public function account( int $client_id, string $since = '' ): array {
		return $this->ledger( $since, $client_id );
	}

	/**
	 * The same figures for the whole business.
	 *
	 * account() asked for a client and refused to answer without one, which
	 * left the dashboard either duplicating the arithmetic or summing a page of
	 * clients — and a sum of a page is a sum of a page. The counting rules are
	 * one set, in one place, however wide the question.
	 *
	 * @return array{estimates: int, invoices: int, invoiced: int, received: int, outstanding: int, overdue: int}
	 */
	public function ledger( string $since = '', ?int $client_id = null ): array {
		global $wpdb;

		$account = [
			'estimates'   => 0,
			'invoices'    => 0,
			'invoiced'    => 0,
			'received'    => 0,
			'outstanding' => 0,
			'overdue'     => 0,
		];

		if ( null !== $client_id && $client_id < 1 ) {
			return $account;
		}

		// No range means every document, expressed as a date they all follow.
		$from = 1 === preg_match( '/^[0-9]{4}-[0-9]{2}-[0-9]{2}$/', $since ) ? $since : '0001-01-01';

		// Bound as a value rather than CURDATE(), so the day is the site's and
		// not the database server's — the same reason the overdue test below
		// takes one.
		$today = (string) wp_date( 'Y-m-d' );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table
		$rows = $wpdb->get_results(
			$wpdb->prepare( // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- the client condition below carries one %d
				'SELECT type, status,'
				/*
				 * The flows, counted only inside the window. An empty range
				 * becomes a date nothing precedes, so one query serves both
				 * cases rather than two that could come to disagree.
				 *
				 * The window ends today as well as starting somewhere, which
				 * it did not used to. A document issued with a date in the
				 * future — work billed on the first of next month, say —
				 * was counted here the moment it was raised,
				 * while the chart under this figure stops at today and did not
				 * count it. One such invoice was enough to stop the bars
				 * adding up to the headline they sit beneath.
				 *
				 * Today is the honest boundary for both: what has been
				 * invoiced is what has been invoiced so far, and an invoice
				 * dated next month joins the total when next month arrives.
				 * The balances below are deliberately not windowed at all —
				 * money owed is owed whatever period it was billed in.
				 */
				. ' SUM(CASE WHEN issue_date IS NULL OR ( issue_date >= %s AND issue_date <= %s ) THEN 1 ELSE 0 END) AS documents,'
				. ' SUM(CASE WHEN issue_date IS NULL OR ( issue_date >= %s AND issue_date <= %s ) THEN gross_total ELSE 0 END) AS gross,'
				/*
				 * And the balances, over everything. Today as a bound value
				 * rather than CURDATE(), so "late" is decided in the site's
				 * timezone and not the database server's — a day either side
				 * matters on the only figure anybody chases.
				 */
				// Each invoice's own balance: one overpaid must not cancel another unpaid.
				. ' SUM(CASE WHEN ' . self::declared_paid_sql() . ' THEN 0 ELSE GREATEST(gross_total - paid_total, 0) END) AS owed_all,' // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- fixed SQL from declared_paid_sql()
				. ' SUM(CASE WHEN due_date IS NOT NULL AND due_date < %s AND gross_total > paid_total AND NOT ' . self::declared_paid_sql() // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- fixed SQL from declared_paid_sql()
				. ' THEN gross_total - paid_total ELSE 0 END) AS overdue'
				. ' FROM %i'
				. ' WHERE ' . ( null === $client_id ? '1 = %d' : 'client_id = %d' ) // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- one of two fixed conditions
				. ' AND status <> %s GROUP BY type, status',
				$from,
				$today,
				$from,
				$today,
				$today,
				$this->table(),
				null === $client_id ? 1 : $client_id,
				DocumentStatus::ARCHIVED
			),
			ARRAY_A
		) ?: [];

		foreach ( $rows as $row ) {
			$count = (int) $row['documents'];
			$gross = (int) $row['gross'];

			if ( DocumentType::ESTIMATE === $row['type'] ) {
				$account['estimates'] += $count;

				continue;
			}

			if ( DocumentType::INVOICE !== $row['type'] ) {
				continue;
			}

			$account['invoices'] += $count;

			// A draft is not money owed, and not money billed either.
			if ( DocumentStatus::DRAFT === $row['status'] ) {
				continue;
			}

			$account['invoiced']    += $gross;
			$account['outstanding'] += (int) $row['owed_all'];
			$account['overdue']     += (int) $row['overdue'];
		}

		/*
		 * Received: the money that came in during the window, by the day it
		 * came. It was what had been paid on the invoices issued in the
		 * window, so "Paid, last 3 months" left out a payment last week for
		 * an invoice from the spring, and counted one from last year against
		 * an invoice issued this month. Money recorded against a draft is
		 * still counted: it was received. A payment an add-on says is not
		 * money received is not (PaymentRepository::not_received()).
		 */
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own tables
		$account['received'] = (int) $wpdb->get_var(
			$wpdb->prepare( // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- the client condition below carries one %d
				'SELECT COALESCE( SUM(p.amount), 0 ) FROM %i p'
				. ' JOIN %i d ON d.id = p.document_id'
				. ' WHERE d.type = %s AND d.status <> %s AND ' . ( null === $client_id ? '1 = %d' : 'd.client_id = %d' ) // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- one of two fixed conditions
				. ' AND ( p.paid_on IS NULL OR ( p.paid_on >= %s AND p.paid_on <= %s ) ) AND p.method NOT IN ( ' . implode( ', ', array_fill( 0, count( PaymentRepository::not_received() ), '%s' ) ) . ' )', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- placeholders only; the values follow
				Schema::table( 'payments' ),
				$this->table(),
				DocumentType::INVOICE,
				DocumentStatus::ARCHIVED,
				null === $client_id ? 1 : $client_id,
				$from,
				$today,
				...PaymentRepository::not_received()
			)
		);

		return $account;
	}

	/**
	 * The same figures as account(), for a page of clients at once.
	 *
	 * One query for the page rather than one per row, because a list draws
	 * twenty and a per-row lookup becomes a hundred the day somebody raises the
	 * page size.
	 *
	 * The counting rules are account()'s, and deliberately: the record showed
	 * a client owing £623.56 while the list showed them owing nothing, because
	 * this one selected a total it never added up — `outstanding` was set to
	 * zero here and returned untouched. Two screens disagreeing about what a
	 * client owes is worse than neither of them saying.
	 *
	 * @param int[] $client_ids
	 * @return array<int, array{estimates: int, invoices: int, outstanding: int}>
	 */
	public function totals_for_clients( array $client_ids ): array {
		global $wpdb;

		$ids = array_values( array_unique( array_filter( array_map( 'intval', $client_ids ) ) ) );

		if ( [] === $ids ) {
			return [];
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT client_id, type, status, COUNT(*) AS documents,'
				. ' SUM(gross_total) AS gross, SUM(paid_total) AS paid, SUM(GREATEST(gross_total - paid_total, 0)) AS owed'
				. ' FROM %i'
				. ' WHERE client_id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ') AND status <> %s GROUP BY client_id, type, status',
				array_merge( [ $this->table() ], $ids, [ DocumentStatus::ARCHIVED ] )
			),
			ARRAY_A
		) ?: [];

		$totals = [];

		foreach ( $rows as $row ) {
			$client = (int) $row['client_id'];

			$totals[ $client ] ??= [
				'estimates'   => 0,
				'invoices'    => 0,
				'outstanding' => 0,
			];

			if ( DocumentType::ESTIMATE === $row['type'] ) {
				$totals[ $client ]['estimates'] += (int) $row['documents'];

				continue;
			}

			if ( DocumentType::INVOICE !== $row['type'] ) {
				continue;
			}

			$totals[ $client ]['invoices'] += (int) $row['documents'];

			// A draft is not money owed.
			if ( DocumentStatus::DRAFT === $row['status'] ) {
				continue;
			}

			$totals[ $client ]['outstanding'] += (int) $row['owed'];
		}

		return $totals;
	}

	/**
	 * Document counts read ahead for a page of clients, by client id, each
	 * used once and then forgotten.
	 *
	 * @var array<int, array<int, array{type: string, total: string}>>
	 */
	private static array $blocker_counts = [];

	/**
	 * Count the documents of a whole page of clients in one query.
	 *
	 * The clients list asks every row whether it can be deleted, which was a
	 * query a row. Each count is taken once and dropped, so nothing read
	 * here can answer a later question with a stale figure — the delete
	 * itself always counts again.
	 *
	 * @param int[] $client_ids
	 */
	public static function prime_deletion_blockers( array $client_ids ): void {
		global $wpdb;

		$ids = array_values( array_unique( array_filter( array_map( 'intval', $client_ids ), static fn( int $id ): bool => $id > 0 ) ) );

		if ( [] === $ids ) {
			return;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT client_id, type, COUNT(*) AS total FROM %i'
				. ' WHERE client_id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ') GROUP BY client_id, type ORDER BY type',
				...[ Schema::table( 'documents' ), ...$ids ]
			),
			ARRAY_A
		) ?: [];

		foreach ( $ids as $id ) {
			self::$blocker_counts[ $id ] = [];
		}

		foreach ( $rows as $row ) {
			self::$blocker_counts[ (int) $row['client_id'] ][] = $row;
		}
	}

	/**
	 * Documents that would stop a client being deleted.
	 *
	 * @return string[]
	 */
	public function deletion_blockers( int $client_id ): array {
		global $wpdb;

		if ( array_key_exists( $client_id, self::$blocker_counts ) ) {
			$rows = self::$blocker_counts[ $client_id ];
			unset( self::$blocker_counts[ $client_id ] );
		} else {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table
			$rows = $wpdb->get_results(
				$wpdb->prepare( 'SELECT type, COUNT(*) AS total FROM %i WHERE client_id = %d GROUP BY type ORDER BY type', $this->table(), $client_id ),
				ARRAY_A
			) ?: [];
		}

		$blockers = [];

		foreach ( $rows as $row ) {
			$count = (int) $row['total'];

			$blockers[] = sprintf(
				/* translators: 1: a number. 2: a document type, already pluralised. */
				_x( '%1$d %2$s', 'document count', 'polite-reminder' ),
				$count,
				1 === $count
					? Words::in_sentence( DocumentType::label( (string) $row['type'] ) )
					: Words::in_sentence( DocumentType::plural( (string) $row['type'] ) )
			);
		}

		return $blockers;
	}

	public function delete( int $id ): bool {
		global $wpdb;

		$wpdb->delete( $this->lines_table(), [ 'document_id' => $id ] ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table

		/*
		 * And the money recorded against it. Payments were added after this
		 * method was written and nothing came back to it, so every deleted
		 * document left its payments behind — rows pointing at nothing, which
		 * no screen can reach and no total will ever include again. Harmless
		 * until an id is reused, and then somebody else's money.
		 */
		( new PaymentRepository() )->forget( $id );

		/*
		 * And its history, the third thing this method left behind. A client
		 * deleted takes its history with it and so does an import undone, but
		 * a document deleted any other way kept every entry — the editor's
		 * Delete, the list's — under an id
		 * no screen asks for again.
		 */
		( new EventStore() )->forget_subject( Event::DOCUMENT, $id );

		$gone = false !== $wpdb->delete( $this->table(), [ 'id' => $id ] ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table

		if ( $gone ) {
			/**
			 * Fires when a document has been deleted: where an add-on lets go
			 * of what it kept about it.
			 *
			 * @param int $id The document's id.
			 */
			do_action( 'polite_reminder_document_deleted', $id );
		}

		return $gone;
	}

	/* ---------------------------------------------------------------------
	 * What the dashboard draws
	 *
	 * Aggregates rather than rows. A screen that charts a year of work by
	 * fetching a year of work and adding it up in PHP is a screen that gets
	 * slower every month it is used; these ask the database the question the
	 * chart is asking.
	 *
	 * All of them count invoices and no other kind of bill, because ledger() does and
	 * the headline figures come from ledger(). Counting them here as well put
	 * £55,318 in the middle of a chart sitting under a card reading £50,052 —
	 * two figures for one thing on one screen, which is worse than either of
	 * them being the wrong one. Whether another kind of bill is money owed is a
	 * fair question; what it cannot be is owed in the chart and not in the card.
	 * ------------------------------------------------------------------ */

	/**
	 * How many documents of a kind are in each status, as their chips say
	 * it: each counted once, the derived statuses (paid, overdue, part paid,
	 * expired) taking the place of the stored one in the same order
	 * Document::display_status() applies them. Archived is left out. $types
	 * widens the kinds counted, as the list does: every kind of bill.
	 *
	 * @param string[] $types
	 * @return array<string, int>
	 */
	public function status_shares( string $type, array $types = [] ): array {
		global $wpdb;

		$today = (string) wp_date( 'Y-m-d' );

		$case = DocumentType::ESTIMATE === $type
			? $wpdb->prepare(
				'CASE WHEN status = %s AND valid_until IS NOT NULL AND valid_until < %s THEN %s ELSE status END',
				DocumentStatus::PENDING,
				$today,
				DocumentStatus::EXPIRED
			)
			: $wpdb->prepare(
				'CASE WHEN status = %s THEN %s'
				. ' WHEN status = %s OR ( gross_total > 0 AND paid_total >= gross_total ) THEN %s'
				. ' WHEN status = %s AND due_date IS NOT NULL AND due_date < %s THEN %s'
				. ' WHEN paid_total > 0 THEN %s'
				. ' ELSE status END',
				DocumentStatus::DRAFT,
				DocumentStatus::DRAFT,
				DocumentStatus::PAID,
				DocumentStatus::PAID,
				DocumentStatus::PENDING,
				$today,
				DocumentStatus::OVERDUE,
				DocumentStatus::PART_PAID
			);

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- the plugin's own table; $case is prepared above
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT ' . $case . ' AS shown, COUNT(*) AS documents FROM %i' // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $case is prepared above
				. ' WHERE type IN ( ' . implode( ',', array_fill( 0, count( $types ?: [ $type ] ), '%s' ) ) . ' ) AND status <> %s GROUP BY shown',
				...array_merge( [ $this->table() ], $types ?: [ $type ], [ DocumentStatus::ARCHIVED ] )
			),
			ARRAY_A
		) ?: [];

		$out = [];

		foreach ( $rows as $row ) {
			$out[ (string) $row['shown'] ] = (int) $row['documents'];
		}

		return $out;
	}

	/**
	 * Invoiced and received over time, at a grain that suits the span.
	 *
	 * Two different questions about time, and they are deliberately answered
	 * against two different dates. What was billed is asked of the issue date,
	 * because that is the period the work was invoiced in; what was received is
	 * asked of the day the money landed, because a payment in March against a
	 * January invoice is March's money. Charting both off the invoice would
	 * draw a business that always gets paid the moment it bills.
	 *
	 * The grain is chosen rather than fixed. A month is the obvious bucket and
	 * it is only right for part of the range this is asked for: a month-long
	 * window drew two bars, which is not a chart, and three years drew
	 * thirty-six, which is a comb. Weeks for a short window, months for a year,
	 * quarters beyond that — so the picture has somewhere between five and
	 * fifteen bars in it whatever is asked.
	 *
	 * @return array<int, array{key: string, label: string, invoiced: int, received: int}>
	 */
	public function money_over_time( string $since = '' ): array {
		global $wpdb;

		$from  = $this->from_date( $since );
		$today = (string) wp_date( 'Y-m-d' );

		/*
		 * All time is asked of the data rather than of the calendar. Counting
		 * from year one would put every business on a quarterly chart with two
		 * thousand empty quarters in front of it.
		 */
		if ( '' === $since ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table
			$first = (string) $wpdb->get_var(
				$wpdb->prepare( 'SELECT MIN(issue_date) FROM %i WHERE issue_date IS NOT NULL', $this->table() )
			);

			$from = '' !== $first ? $first : $today;
		}

		$days  = max( 1, (int) round( ( strtotime( $today ) - strtotime( $from ) ) / DAY_IN_SECONDS ) );
		$grain = match ( true ) {
			$days <= 100 => 'week',
			$days <= 800 => 'month',
			default      => 'quarter',
		};

		$format = match ( $grain ) {
			'week'  => '%x-W%v',
			'month' => '%Y-%m',
			default => '%Y-%m',
		};

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table
		$billed = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT DATE_FORMAT(issue_date, %s) AS bucket, MIN(issue_date) AS starts, SUM(gross_total) AS total'
				. ' FROM %i'
				. ' WHERE type = %s AND status NOT IN ( %s, %s )'
				. ' AND issue_date IS NOT NULL AND issue_date >= %s AND issue_date <= %s'
				. ' GROUP BY bucket',
				$format,
				$this->table(),
				DocumentType::INVOICE,
				DocumentStatus::DRAFT,
				DocumentStatus::ARCHIVED,
				$from,
				$today
			),
			ARRAY_A
		) ?: [];

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own tables
		$paid = $wpdb->get_results(
			$wpdb->prepare( // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- one %s for each of PaymentRepository::not_received(), which follow
				'SELECT DATE_FORMAT(p.paid_on, %s) AS bucket, MIN(p.paid_on) AS starts, SUM(p.amount) AS total'
				. ' FROM %i p'
				. ' JOIN %i d ON d.id = p.document_id'
				/*
				 * Invoices, like everything else here. Without the type the
				 * join counted money paid against another kind of bill, and the periods
				 * then added up to more than the Received card above them.
				 */
				. ' WHERE d.type = %s AND d.status <> %s AND p.paid_on >= %s AND p.paid_on <= %s AND p.method NOT IN ( ' . implode( ', ', array_fill( 0, count( PaymentRepository::not_received() ), '%s' ) ) . ' )' // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- placeholders only; the values follow
				. ' GROUP BY bucket',
				$format,
				Schema::table( 'payments' ),
				$this->table(),
				DocumentType::INVOICE,
				DocumentStatus::ARCHIVED,
				$from,
				$today,
				...PaymentRepository::not_received()
			),
			ARRAY_A
		) ?: [];

		$found = [];

		foreach ( [ 'invoiced' => $billed, 'received' => $paid ] as $key => $rows ) {
			foreach ( $rows as $row ) {
				$bucket = (string) $row['bucket'];

				$found[ $bucket ][ $key ]  = (int) $row['total'];
				$found[ $bucket ]['starts'] = min(
					(string) ( $found[ $bucket ]['starts'] ?? '9999-12-31' ),
					(string) $row['starts']
				);
			}
		}

		if ( [] === $found ) {
			return [];
		}

		/*
		 * Every period between the first and the last, including the quiet
		 * ones. A chart that simply omits an empty month draws the months
		 * either side of it as neighbours, which is a graph that lies about the
		 * shape of a year.
		 */
		$starts = array_column( $found, 'starts' );
		sort( $starts );

		$step   = 'week' === $grain ? '+1 week' : '+1 month';
		$cursor = (int) strtotime( 'week' === $grain ? 'monday this week ' . $starts[0] : gmdate( 'Y-m-01', (int) strtotime( (string) $starts[0] ) ) );
		$last   = (int) strtotime( (string) end( $starts ) );
		$out    = [];

		while ( $cursor <= $last && count( $out ) < 200 ) {
			$bucket = (string) gmdate( 'week' === $grain ? 'o-\WW' : 'Y-m', $cursor );
			$at     = $found[ $bucket ] ?? [];

			$out[] = [
				'key'      => $bucket,
				'label'    => Dates::say( 'week' === $grain ? 'j M' : 'M', gmdate( 'Y-m-d', $cursor ) ),
				'invoiced' => (int) ( $at['invoiced'] ?? 0 ),
				'received' => (int) ( $at['received'] ?? 0 ),
			];

			$cursor = (int) strtotime( $step, $cursor );
		}

		/*
		 * Quarters are months added up afterwards rather than asked for in SQL.
		 * MySQL's quarter format and PHP's do not agree about which quarter a
		 * date is in at the edges of a year, and three lines here are cheaper
		 * than finding that out from a chart.
		 */
		if ( 'quarter' === $grain ) {
			$out = self::in_threes( $out );
		}

		return $out;
	}

	/**
	 * Months folded into quarters, keeping the first one's label.
	 *
	 * @param array<int, array{key: string, label: string, invoiced: int, received: int}> $months
	 * @return array<int, array{key: string, label: string, invoiced: int, received: int}>
	 */
	private static function in_threes( array $months ): array {
		$out = [];

		foreach ( array_values( $months ) as $at => $month ) {
			$slot = (int) floor( $at / 3 );

			if ( ! isset( $out[ $slot ] ) ) {
				$out[ $slot ] = [
					'key'      => $month['key'],
					'label'    => $month['label'],
					'invoiced' => 0,
					'received' => 0,
				];
			}

			$out[ $slot ]['invoiced'] += $month['invoiced'];
			$out[ $slot ]['received'] += $month['received'];
		}

		return array_values( $out );
	}

	/**
	 * What came in over several windows, in one query.
	 *
	 * The dashboard asks for six periods in its Totals and two in its
	 * figures, and asked flows() each time — two queries apiece, half of
	 * whose answer it threw away. Each window is [from, to), as flows() has
	 * it; the answers come back in the order asked.
	 *
	 * @param array<int, array{0: string, 1: string}> $windows
	 * @return int[]
	 */
	public function received_between( array $windows ): array {
		global $wpdb;

		$windows = array_values( $windows );

		if ( [] === $windows ) {
			return [];
		}

		$sums   = [];
		$params = [];

		foreach ( $windows as $i => [ $from, $to ] ) {
			$sums[]   = 'COALESCE( SUM( CASE WHEN p.paid_on >= %s AND p.paid_on < %s THEN p.amount ELSE 0 END ), 0 ) AS w' . (int) $i;
			$params[] = (string) $from;
			$params[] = (string) $to;
		}

		$params[] = Schema::table( 'payments' );
		$params[] = $this->table();
		$params[] = DocumentType::INVOICE;
		$params[] = DocumentStatus::ARCHIVED;
		$params[] = min( array_map( static fn( array $w ): string => (string) $w[0], $windows ) );
		$params[] = max( array_map( static fn( array $w ): string => (string) $w[1], $windows ) );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- the plugin's own tables; $sums is fixed fragments with placeholders
		$row = $wpdb->get_row(
			$wpdb->prepare( // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- each of $sums carries two %s
				'SELECT ' . implode( ', ', $sums ) . ' FROM %i p' // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $sums are fixed fragments with placeholders, values in $params
				. ' JOIN %i d ON d.id = p.document_id'
				. ' WHERE d.type = %s AND d.status <> %s AND p.paid_on >= %s AND p.paid_on < %s AND p.method NOT IN ( ' . implode( ', ', array_fill( 0, count( PaymentRepository::not_received() ), '%s' ) ) . ' )', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- placeholders only; the values follow
				...$params,
				...PaymentRepository::not_received()
			),
			ARRAY_A
		) ?: [];

		return array_map( static fn( int $i ): int => (int) ( $row[ 'w' . $i ] ?? 0 ), array_keys( $windows ) );
	}

	/**
	 * What was billed and what came in between two dates.
	 *
	 * Flows only, and bounded at both ends, which is what separates this from
	 * ledger(). A figure on its own says very little — knowing a business
	 * invoiced eighty thousand tells you nothing until you know it was sixty
	 * the year before — and answering "and the period before this one?" needs a
	 * window with a far edge as well as a near one.
	 *
	 * @return array{invoiced: int, received: int}
	 */
	public function flows( string $from, string $to ): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table
		$invoiced = (int) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT COALESCE( SUM(gross_total), 0 ) FROM %i'
				. ' WHERE type = %s AND status NOT IN ( %s, %s )'
				. ' AND issue_date IS NOT NULL AND issue_date >= %s AND issue_date < %s',
				$this->table(),
				DocumentType::INVOICE,
				DocumentStatus::DRAFT,
				DocumentStatus::ARCHIVED,
				$from,
				$to
			)
		);

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own tables
		$received = (int) $wpdb->get_var(
			$wpdb->prepare( // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- one %s for each of PaymentRepository::not_received(), which follow
				'SELECT COALESCE( SUM(p.amount), 0 ) FROM %i p'
				. ' JOIN %i d ON d.id = p.document_id'
				. ' WHERE d.type = %s AND d.status <> %s AND p.paid_on >= %s AND p.paid_on < %s AND p.method NOT IN ( ' . implode( ', ', array_fill( 0, count( PaymentRepository::not_received() ), '%s' ) ) . ' )', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- placeholders only; the values follow
				Schema::table( 'payments' ),
				$this->table(),
				DocumentType::INVOICE,
				DocumentStatus::ARCHIVED,
				$from,
				$to,
				...PaymentRepository::not_received()
			)
		);

		return [
			'invoiced' => $invoiced,
			'received' => $received,
		];
	}

	/**
	 * What is owed, split by how late it is.
	 *
	 * An ageing breakdown, which is the shape this question has had since long
	 * before anybody put it on a screen. The bands add up to the outstanding
	 * balance exactly, because every unpaid penny falls in one of them — which
	 * is what makes it honest as a ring, where a chart mixing a windowed figure
	 * with a running balance is not: its slices do not add to its total, and a
	 * ring whose parts are not the whole is drawing every share wrong.
	 *
	 * Not windowed, and deliberately. What somebody is owed is what they are
	 * owed; an invoice falling outside the slider is still money missing.
	 *
	 * @return array<int, array{label: string, value: int, tone: string}>
	 */
	public function owed_by_age(): array {
		global $wpdb;

		$today = (string) wp_date( 'Y-m-d' );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT CASE'
				. ' WHEN due_date IS NULL OR due_date >= %s THEN 0'
				. ' WHEN DATEDIFF( %s, due_date ) <= 30 THEN 1'
				. ' WHEN DATEDIFF( %s, due_date ) <= 60 THEN 2'
				. ' ELSE 3 END AS band,'
				. ' SUM( gross_total - paid_total ) AS owed'
				. ' FROM %i'
				. ' WHERE type = %s AND status NOT IN ( %s, %s )'
				. ' AND gross_total > paid_total'
				. ' GROUP BY band',
				$today,
				$today,
				$today,
				$this->table(),
				DocumentType::INVOICE,
				DocumentStatus::DRAFT,
				DocumentStatus::ARCHIVED
			),
			ARRAY_A
		) ?: [];

		/*
		 * Read as a heat scale: the first band is not a problem and is coloured
		 * like one thing, and the three after it get worse. Anything owed but
		 * not yet due is the business working normally, and colouring it with
		 * the late ones makes an ordinary week look like a crisis.
		 */
		$bands = [
			[ 'label' => __( 'Not yet due', 'polite-reminder' ), 'value' => 0, 'tone' => 'fine' ],
			[ 'label' => __( '1 to 30 days overdue', 'polite-reminder' ), 'value' => 0, 'tone' => 'owed' ],
			[ 'label' => __( '31 to 60 days overdue', 'polite-reminder' ), 'value' => 0, 'tone' => 'late' ],
			[ 'label' => __( 'Over 60 days overdue', 'polite-reminder' ), 'value' => 0, 'tone' => 'worst' ],
		];

		foreach ( $rows as $row ) {
			$at = (int) $row['band'];

			if ( isset( $bands[ $at ] ) ) {
				$bands[ $at ]['value'] = max( 0, (int) $row['owed'] );
			}
		}

		return $bands;
	}

	/**
	 * Work that has stalled, and what it is worth.
	 *
	 * Everything else on the dashboard reports what has happened. This is the
	 * part somebody can do something about before lunch, and it was the part
	 * missing: an invoice written and never sent is money nobody has even asked
	 * for, an accepted estimate with nothing raised against it is work done and
	 * unbilled, and an estimate that ran out unanswered is a job quietly lost
	 * to nobody following it up.
	 *
	 * Not windowed. A draft from March is more worth finishing than one from
	 * last week, not less.
	 *
	 * @return array<string, array{count: int, value: int}>
	 */
	public function attention(): array {
		global $wpdb;

		$today = (string) wp_date( 'Y-m-d' );
		$soon  = (string) wp_date( 'Y-m-d', strtotime( '+7 days' ) );
		$table = $this->table();

		$asks = [
			// Written, never sent. Nobody has been asked for this money.
			'unsent_invoices' => $wpdb->prepare(
				'SELECT COUNT(*) c, COALESCE(SUM(gross_total),0) v FROM %i WHERE type = %s AND status = %s',
				$table,
				DocumentType::INVOICE,
				DocumentStatus::DRAFT
			),

			/*
			 * Agreed and never billed. Accepting an estimate normally raises
			 * the invoice by itself, so one without a child means somebody
			 * turned that off, or it failed — either way the work is done and
			 * nothing has gone out for it.
			 */
			'unbilled'        => $wpdb->prepare(
				'SELECT COUNT(*) c, COALESCE(SUM(e.gross_total),0) v FROM %i e'
				. ' WHERE e.type = %s AND e.status = %s'
				. ' AND NOT EXISTS ( SELECT 1 FROM %i c WHERE c.parent_id = e.id )',
				$table,
				DocumentType::ESTIMATE,
				DocumentStatus::ACCEPTED,
				$table
			),

			// Out with a client and about to run out. A week is long enough to
			// ring somebody and short enough to still matter.
			'expiring'        => $wpdb->prepare(
				'SELECT COUNT(*) c, COALESCE(SUM(gross_total),0) v FROM %i'
				. ' WHERE type = %s AND status = %s AND valid_until BETWEEN %s AND %s',
				$table,
				DocumentType::ESTIMATE,
				DocumentStatus::PENDING,
				$today,
				$soon
			),

			// Ran out with no answer either way.
			'lapsed'          => $wpdb->prepare(
				'SELECT COUNT(*) c, COALESCE(SUM(gross_total),0) v FROM %i'
				. ' WHERE type = %s AND status = %s AND valid_until < %s',
				$table,
				DocumentType::ESTIMATE,
				DocumentStatus::PENDING,
				$today
			),

			// Quoted for and never sent.
			'unsent_estimates' => $wpdb->prepare(
				'SELECT COUNT(*) c, COALESCE(SUM(gross_total),0) v FROM %i WHERE type = %s AND status = %s',
				$table,
				DocumentType::ESTIMATE,
				DocumentStatus::DRAFT
			),
		];

		$out = [];

		foreach ( $asks as $key => $sql ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- each $sql is prepared in $asks above
			$row = $wpdb->get_row( $sql, ARRAY_A ) ?: [];

			$out[ $key ] = [
				'count' => (int) ( $row['c'] ?? 0 ),
				'value' => (int) ( $row['v'] ?? 0 ),
			];
		}

		return $out;
	}

	/**
	 * Clients ranked by what they owe rather than by what they have spent.
	 *
	 * The biggest client and the one holding the most of your money are
	 * different questions, and only the second one has anything to do today.
	 * Ranking by turnover produced a chart of who the business is for, which is
	 * worth knowing once a year and not on a Tuesday.
	 *
	 * @return array<int, array{client_id: int, name: string, outstanding: int, overdue: int}>
	 */
	public function clients_owing( int $limit = 8 ): array {
		global $wpdb;

		$today = (string) wp_date( 'Y-m-d' );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- fixed SQL from declared_paid_sql(); the plugin's own tables
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT d.client_id, c.name,'
				. ' SUM( d.gross_total - d.paid_total ) AS outstanding,'
				. ' SUM( CASE WHEN d.due_date IS NOT NULL AND d.due_date < %s'
				. ' THEN d.gross_total - d.paid_total ELSE 0 END ) AS overdue'
				. ' FROM %i d'
				. ' LEFT JOIN %i c ON c.id = d.client_id'
				. ' WHERE d.type = %s AND d.status NOT IN ( %s, %s )'
				. ' AND d.client_id > 0 AND d.gross_total > d.paid_total AND NOT ' . self::declared_paid_sql( 'd' ) // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- fixed SQL from declared_paid_sql()
				. ' GROUP BY d.client_id, c.name'
				. ' ORDER BY outstanding DESC LIMIT %d',
				$today,
				$this->table(),
				Schema::table( 'clients' ),
				DocumentType::INVOICE,
				DocumentStatus::DRAFT,
				DocumentStatus::ARCHIVED,
				max( 1, $limit )
			),
			ARRAY_A
		) ?: [];

		return array_map(
			static fn( array $row ): array => [
				'client_id'   => (int) $row['client_id'],
				'name'        => (string) ( $row['name'] ?? '' ),
				'outstanding' => (int) $row['outstanding'],
				'overdue'     => (int) $row['overdue'],
			],
			$rows
		);
	}

	/**
	 * What falls due in the next few days.
	 *
	 * The figure between "owed" and "overdue" that neither of them shows: money
	 * that is not a problem yet and will be one on Friday. Every receivables
	 * screen worth using leads with the three together, because the first is a
	 * total, the second is a job, and this is the warning.
	 */
	public function due_within( int $days = 7 ): int {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own tables
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT COALESCE( SUM( gross_total - paid_total ), 0 ) FROM %i'
				. ' WHERE type = %s AND status NOT IN ( %s, %s ) AND gross_total > paid_total'
				. ' AND due_date IS NOT NULL AND due_date >= %s AND due_date <= %s',
				$this->table(),
				DocumentType::INVOICE,
				DocumentStatus::DRAFT,
				DocumentStatus::ARCHIVED,
				(string) wp_date( 'Y-m-d' ),
				(string) wp_date( 'Y-m-d', strtotime( '+' . max( 1, $days ) . ' days' ) )
			)
		);
	}

	/**
	 * Estimates sent and not yet answered, and what they are worth: the ones
	 * the Pending view lists, still inside their valid-until date.
	 *
	 * @return array{count: int, value: int}
	 */
	public function awaiting_reply(): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own tables
		$row = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT COUNT(*) AS documents, COALESCE( SUM(gross_total), 0 ) AS total FROM %i'
				. ' WHERE type = %s AND status = %s AND ( valid_until IS NULL OR valid_until >= %s )',
				$this->table(),
				DocumentType::ESTIMATE,
				DocumentStatus::PENDING,
				(string) wp_date( 'Y-m-d' )
			),
			ARRAY_A
		) ?: [];

		return [
			'count' => (int) ( $row['documents'] ?? 0 ),
			'value' => (int) ( $row['total'] ?? 0 ),
		];
	}

	/**
	 * Debtor days: how long a settled invoice waited, on average.
	 *
	 * The standard measure of how well a business gets paid, and the one figure
	 * on a receivables screen that says whether anything needs to change rather
	 * than what needs chasing. Measured to the last payment, because an invoice
	 * is not paid until it is paid.
	 *
	 * Null where nothing has been settled: an average of no invoices is zero,
	 * and zero days to pay reads as a business being paid on the spot.
	 */
	public function debtor_days( string $since = '' ): ?int {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own tables
		$average = $wpdb->get_var(
			$wpdb->prepare(
				'SELECT AVG( waited ) FROM ( SELECT DATEDIFF( MAX(p.paid_on), d.issue_date ) AS waited'
				. ' FROM %i d'
				. ' JOIN %i p ON p.document_id = d.id'
				. ' WHERE d.type = %s AND d.status NOT IN ( %s, %s )'
				. ' AND d.gross_total > 0 AND d.paid_total >= d.gross_total'
				. ' AND d.issue_date IS NOT NULL AND d.issue_date >= %s'
				. ' GROUP BY d.id, d.issue_date ) AS settled',
				$this->table(),
				Schema::table( 'payments' ),
				DocumentType::INVOICE,
				DocumentStatus::DRAFT,
				DocumentStatus::ARCHIVED,
				$this->from_date( $since )
			)
		);

		return null === $average ? null : max( 0, (int) round( (float) $average ) );
	}

	/**
	 * The most recent documents of a kind, whatever their state.
	 *
	 * @return Document[]
	 */
	public function latest( string $type, int $limit = 5 ): array {
		global $wpdb;

		// Estimates, or every kind of bill: the two lists the screens have.
		$types = DocumentType::ESTIMATE === $type ? [ DocumentType::ESTIMATE ] : DocumentType::bills();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own tables
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT * FROM %i'
				// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- a placeholder for each type.
				. ' WHERE type IN ( ' . implode( ', ', array_fill( 0, count( $types ), '%s' ) ) . ' ) AND status <> %s'
				/*
				 * By the date on the document and then by id, not by id alone.
				 * A list called "latest" that is really "most recently created"
				 * puts an invoice back-dated to March above one raised today,
				 * and the id only decides between two on the same day.
				 */
				. ' ORDER BY COALESCE( issue_date, DATE(created_at) ) DESC, id DESC LIMIT %d',
				array_merge( [ $this->table() ], $types, [ DocumentStatus::ARCHIVED, max( 1, $limit ) ] )
			),
			ARRAY_A
		) ?: [];

		return array_map( static fn( array $row ): Document => Document::from_row( $row ), $rows );
	}

	/**
	 * Whether there is anything here at all.
	 *
	 * Asked so a new site can be told what to do next rather than shown six
	 * empty charts, which is a screen that looks broken on the one day it is
	 * guaranteed to be somebody's first.
	 */
	public function any(): bool {
		global $wpdb;

		/*
		 * Asked up to three times a page — the menu, the admin bar, the
		 * dashboard. Only a yes is kept, as setup_done() keeps it: a first
		 * document made part way through the request is still seen.
		 */
		static $some = false;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table
		return $some = $some || (int) $wpdb->get_var( $wpdb->prepare( 'SELECT EXISTS ( SELECT 1 FROM %i )', $this->table() ) ) > 0;
	}

	/**
	 * What became of the estimates sent in the window.
	 *
	 * Expired is worked out here rather than stored, the same as everywhere
	 * else: an estimate nobody answered and whose day has passed is expired,
	 * and it is still recorded as pending. Counting the stored status alone
	 * would report a business whose quotes are all still live.
	 *
	 * @return array<string, array{count: int, value: int}>
	 */
	public function estimate_outcomes( string $since = '' ): array {
		global $wpdb;

		$today = (string) wp_date( 'Y-m-d' );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own tables
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT CASE'
				. ' WHEN status = %s THEN %s'
				. ' WHEN status = %s THEN %s'
				. ' WHEN valid_until IS NOT NULL AND valid_until < %s THEN %s'
				. ' ELSE %s END AS outcome,'
				. ' COUNT(*) AS documents, SUM(gross_total) AS total'
				. ' FROM %i'
				. ' WHERE type = %s AND status NOT IN ( %s, %s )'
				. ' AND issue_date IS NOT NULL AND issue_date >= %s'
				. ' GROUP BY outcome',
				DocumentStatus::ACCEPTED,
				'accepted',
				DocumentStatus::DECLINED,
				'declined',
				$today,
				'expired',
				'pending',
				$this->table(),
				DocumentType::ESTIMATE,
				DocumentStatus::DRAFT,
				DocumentStatus::ARCHIVED,
				$this->from_date( $since )
			),
			ARRAY_A
		) ?: [];

		$out = [];

		foreach ( [ 'accepted', 'pending', 'declined', 'expired' ] as $outcome ) {
			$out[ $outcome ] = [ 'count' => 0, 'value' => 0 ];
		}

		foreach ( $rows as $row ) {
			$out[ (string) $row['outcome'] ] = [
				'count' => (int) $row['documents'],
				'value' => (int) $row['total'],
			];
		}

		return $out;
	}

	/**
	 * Who the money came from, biggest first.
	 *
	 * By what has been invoiced rather than by what has been paid, because the
	 * question this answers is who the business is for — and a client who pays
	 * slowly is still the client it works for.
	 *
	 * @return array<int, array{client_id: int, name: string, invoiced: int, outstanding: int}>
	 */
	public function top_clients( string $since = '', int $limit = 8 ): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own tables
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT d.client_id, c.name,'
				. ' SUM(d.gross_total) AS invoiced,'
				. ' SUM(GREATEST(d.gross_total - d.paid_total, 0)) AS outstanding'
				. ' FROM %i d'
				. ' LEFT JOIN %i c ON c.id = d.client_id'
				. ' WHERE d.type = %s AND d.status NOT IN ( %s, %s )'
				. ' AND d.client_id > 0 AND d.issue_date IS NOT NULL AND d.issue_date >= %s'
				. ' GROUP BY d.client_id, c.name'
				. ' ORDER BY invoiced DESC LIMIT %d',
				$this->table(),
				Schema::table( 'clients' ),
				DocumentType::INVOICE,
				DocumentStatus::DRAFT,
				DocumentStatus::ARCHIVED,
				$this->from_date( $since ),
				max( 1, $limit )
			),
			ARRAY_A
		) ?: [];

		return array_map(
			static fn( array $row ): array => [
				'client_id'   => (int) $row['client_id'],
				'name'        => (string) ( $row['name'] ?? '' ),
				'invoiced'    => (int) $row['invoiced'],
				'outstanding' => (int) $row['outstanding'],
			],
			$rows
		);
	}

	/**
	 * How long invoices take to be paid, in bands.
	 *
	 * Measured to the last payment against a document rather than the first,
	 * because an invoice is not paid until it is paid — a first payment in week one
	 * and the balance in week nine is a nine week wait, and calling it one
	 * would flatter the business into thinking it has no problem.
	 *
	 * Only documents settled in full are counted. A part-paid invoice has no
	 * answer yet, and guessing one would move the average every time somebody
	 * pays something on account.
	 *
	 * @return array<int, array{label: string, days: int, count: int}>
	 */
	public function payment_speed( string $since = '' ): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own tables
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT DATEDIFF( MAX(p.paid_on), d.issue_date ) AS waited'
				. ' FROM %i d'
				. ' JOIN %i p ON p.document_id = d.id'
				. ' WHERE d.type = %s AND d.status NOT IN ( %s, %s )'
				. ' AND d.gross_total > 0 AND d.paid_total >= d.gross_total'
				. ' AND d.issue_date IS NOT NULL AND d.issue_date >= %s'
				. ' GROUP BY d.id, d.issue_date',
				$this->table(),
				Schema::table( 'payments' ),
				DocumentType::INVOICE,
				DocumentStatus::DRAFT,
				DocumentStatus::ARCHIVED,
				$this->from_date( $since )
			),
			ARRAY_A
		) ?: [];

		$bands = [
			[ 'label' => __( 'Within 7 days', 'polite-reminder' ), 'days' => 7, 'count' => 0 ],
			[ 'label' => __( 'Within 14 days', 'polite-reminder' ), 'days' => 14, 'count' => 0 ],
			[ 'label' => __( 'Within 30 days', 'polite-reminder' ), 'days' => 30, 'count' => 0 ],
			[ 'label' => __( 'Within 60 days', 'polite-reminder' ), 'days' => 60, 'count' => 0 ],
			[ 'label' => __( 'More than 60 days', 'polite-reminder' ), 'days' => PHP_INT_MAX, 'count' => 0 ],
		];

		foreach ( $rows as $row ) {
			$waited = max( 0, (int) $row['waited'] );

			foreach ( $bands as $at => $band ) {
				if ( $waited <= $band['days'] ) {
					++$bands[ $at ]['count'];

					break;
				}
			}
		}

		return $bands;
	}

	/**
	 * The invoices somebody would chase this morning, latest first.
	 *
	 * @return array<int, array{document: Document, days: int}>
	 */
	public function most_overdue( int $limit = 6 ): array {
		global $wpdb;

		$today = (string) wp_date( 'Y-m-d' );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- fixed SQL from declared_paid_sql(); the plugin's own tables
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT *, DATEDIFF( %s, due_date ) AS late FROM %i'
				. ' WHERE type = %s AND status NOT IN ( %s, %s )'
				. ' AND due_date IS NOT NULL AND due_date < %s AND gross_total > paid_total AND NOT ' . self::declared_paid_sql() // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- fixed SQL from declared_paid_sql()
				. ' ORDER BY late DESC LIMIT %d',
				$today,
				$this->table(),
				DocumentType::INVOICE,
				DocumentStatus::DRAFT,
				DocumentStatus::ARCHIVED,
				$today,
				max( 1, $limit )
			),
			ARRAY_A
		) ?: [];

		return array_map(
			static fn( array $row ): array => [
				'document' => Document::from_row( $row ),
				'days'     => (int) $row['late'],
			],
			$rows
		);
	}

	/**
	 * A range as a date the query can use, or one that nothing precedes.
	 *
	 * An empty window is the absence of a filter rather than a very old date,
	 * so it becomes a date every document follows — one query serving both
	 * cases rather than two that could come to disagree.
	 */
	private function from_date( string $since ): string {
		return 1 === preg_match( '/^[0-9]{4}-[0-9]{2}-[0-9]{2}$/', $since ) ? $since : '0001-01-01';
	}
}
