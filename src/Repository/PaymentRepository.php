<?php
/**
 * Money received, and what it leaves owing.
 *
 * @package PoliteReminder
 */

declare( strict_types=1 );

namespace PoliteReminder\Repository;

use PoliteReminder\Domain\DocumentStatus;
use PoliteReminder\Domain\DocumentType;
use PoliteReminder\Domain\Payment;
use PoliteReminder\Install\Schema;

defined( 'ABSPATH' ) || exit;

/**
 * Payments against a document.
 *
 * Every write here ends by putting the document's paid_total back in step.
 * That column is a copy of a sum, which is a thing worth being uneasy about —
 * it is kept because a list of two hundred invoices showing what is still owed
 * would otherwise be two hundred sums, and because it is written in exactly
 * one place: here.
 *
 * An add-on may record a payment that is not money received (a method of
 * its own, polite_reminder_not_received_methods): it pays the document as
 * any payment does, and the lists of what came in leave it out.
 */
final class PaymentRepository {

	private function table(): string {
		return Schema::table( 'payments' );
	}

	/**
	 * Everything received against a document, oldest first.
	 *
	 * Oldest first because it is a history: the first payment came before the
	 * balance, and reading it the other way round tells the story backwards.
	 *
	 * @return Payment[]
	 */
	public function for_document( int $document_id ): array {
		global $wpdb;

		if ( $document_id <= 0 ) {
			return [];
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT * FROM %i WHERE document_id = %d ORDER BY paid_on ASC, id ASC',
				$this->table(),
				$document_id
			),
			ARRAY_A
		) ?: [];

		return array_map( static fn( array $row ): Payment => Payment::from_row( $row ), $rows );
	}

	/**
	 * The most recent one, by the day the money came.
	 *
	 * For the sentence a client reads. "Paid on" used to take its date from
	 * the paid_at stamp, which is set by whatever first marked a document paid
	 * and then never moves — so a document part paid in March and settled in
	 * June said March. This is the date somebody would give if you asked them
	 * when they last paid you.
	 *
	 * Ordered by the day it was received rather than the day it was entered:
	 * two payments reconciled in one sitting were still received on different
	 * days, and it is the client's question being answered.
	 */
	public function latest_for( int $document_id ): ?Payment {
		global $wpdb;

		if ( $document_id <= 0 ) {
			return null;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table.
		$row = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT * FROM %i WHERE document_id = %d AND amount > 0 ORDER BY paid_on DESC, id DESC LIMIT 1',
				$this->table(),
				$document_id
			),
			ARRAY_A
		);

		return null === $row ? null : Payment::from_row( $row );
	}

	public function find( int $id ): ?Payment {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table.
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', $this->table(), $id ), ARRAY_A );

		return null === $row ? null : Payment::from_row( $row );
	}

	/**
	 * The payment on a document carrying a provider's reference, so the
	 * same payment reported twice by an add-on is found the second time
	 * rather than added.
	 */
	public function find_by_reference( int $document_id, string $reference ): ?Payment {
		global $wpdb;

		if ( '' === $reference ) {
			return null;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table.
		$row = $wpdb->get_row(
			$wpdb->prepare( 'SELECT * FROM %i WHERE document_id = %d AND reference = %s LIMIT 1', $this->table(), $document_id, $reference ),
			ARRAY_A
		);

		return null === $row ? null : Payment::from_row( $row );
	}

	/**
	 * What has been received, in minor units.
	 *
	 * Summed from the rows rather than read from the document, because this is
	 * what the document's copy is put in step with — a total that read itself
	 * back off the thing it is supposed to correct would never notice a drift.
	 *
	 * The rows against the document, and whatever an add-on counts with
	 * them.
	 */
	public function total_for( int $document_id ): int {
		global $wpdb;

		if ( $document_id <= 0 ) {
			return 0;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table.
		$total = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COALESCE(SUM(amount), 0) FROM %i WHERE document_id = %d', $this->table(), $document_id ) );

		/**
		 * Filters what a document's payments come to, for an add-on that
		 * counts other rows against it.
		 *
		 * @param int $total       In minor units.
		 * @param int $document_id The document.
		 */
		return (int) apply_filters( 'polite_reminder_payments_total', $total, $document_id );
	}

	/**
	 * The methods that pay a document without money arriving: none, unless
	 * an add-on records such payments. Never empty, so it can be written
	 * into a query as a list: the first is a method nothing is.
	 *
	 * @return string[]
	 */
	public static function not_received(): array {
		/**
		 * Filters the payment methods that are not money received, which
		 * the figures for what came in leave out.
		 *
		 * @param string[] $methods
		 */
		$methods = array_map( 'sanitize_key', (array) apply_filters( 'polite_reminder_not_received_methods', [] ) );

		return array_values( array_unique( array_merge( [ '-' ], array_filter( $methods ) ) ) );
	}

	/**
	 * @param array{online?: bool, receipt?: bool} $how How it came in, for whatever
	 *        listens to polite_reminder_payment_recorded: 'online' where an
	 *        add-on took it, 'receipt' where the client is to be told. Anything
	 *        that does not say — an import, the seed — is neither, so a
	 *        historic payment emails nobody.
	 */
	public function add( Payment $payment, array $how = [], bool $announce = true ): ?Payment {
		global $wpdb;

		if ( $payment->document_id <= 0 ) {
			return null;
		}

		$row = $payment->to_row();

		$row['created_at'] = current_time( 'mysql' );
		$row['paid_on']  ??= (string) wp_date( 'Y-m-d' );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table.
		$wpdb->insert( $this->table(), $row );

		$id = (int) $wpdb->insert_id;

		if ( 0 === $id ) {
			return null;
		}

		$this->settle( $payment->document_id );

		$saved = $this->find( $id );

		/**
		 * Fires when a payment row is written, before it is announced: for
		 * an add-on that keeps another document in step with it.
		 *
		 * @param Payment|null $saved The payment as stored.
		 */
		do_action( 'polite_reminder_payment_written', $saved );

		if ( $announce ) {
			self::announce( $saved, $how );
		}

		return $saved;
	}

	/**
	 * Say a payment was recorded: the emails it sends, and whatever else
	 * listens. Apart from add() for a caller holding a lock, which says it
	 * once the lock is let go — mail can take seconds, and everything else
	 * waiting on the lock waits for it.
	 *
	 * @param array{online?: bool, receipt?: bool} $how
	 */
	public static function announce( ?Payment $saved, array $how = [] ): void {
		/**
		 * Fires when money is recorded against a document.
		 *
		 * After settle(), so the document's paid status and outstanding
		 * balance are already correct and anything listening can report them
		 * rather than working them out again.
		 *
		 * @param Payment|null $saved The payment as stored.
		 * @param array{online?: bool, receipt?: bool} $how How it came in.
		 */
		do_action( 'polite_reminder_payment_recorded', $saved, $how );
	}

	/**
	 * Take one back off.
	 *
	 * Recording a payment against the wrong document is the mistake this is
	 * for, and it is one somebody notices immediately — a balance that will
	 * not come right. Correcting it must not need a second, negative, payment
	 * to cancel the first, which would leave two wrong rows in the history of
	 * a document that never saw either.
	 */
	public function delete( int $id, int $document_id ): bool {
		global $wpdb;

		// Before it goes, for whatever keeps another document in step with it.
		$payment = $this->find( $id );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table.
		$gone = (int) $wpdb->delete( $this->table(), [ 'id' => $id, 'document_id' => $document_id ], [ '%d', '%d' ] );

		if ( $gone > 0 ) {
			$this->settle( $document_id );

			/**
			 * Fires when a payment row is deleted: for an add-on that keeps
			 * another document in step with it.
			 *
			 * @param Payment|null $payment The payment as it was.
			 */
			do_action( 'polite_reminder_payment_removed', $payment );
		}

		return $gone > 0;
	}

	/**
	 * Everything against a document, when the document is being deleted.
	 */
	public function forget( int $document_id ): void {
		global $wpdb;

		if ( $document_id <= 0 ) {
			return;
		}

		/**
		 * Fires before a deleted document's payments go: for an add-on
		 * whose own rows name it.
		 *
		 * @param int $document_id The document.
		 */
		do_action( 'polite_reminder_forgetting_payments', $document_id );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table.
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE document_id = %d', $this->table(), $document_id ) );

		/**
		 * Fires once a deleted document's payments are gone.
		 *
		 * @param int $document_id The document.
		 */
		do_action( 'polite_reminder_payments_forgotten', $document_id );
	}

	/**
	 * Put the document's copy of the total back in step.
	 *
	 * Written straight to the column rather than through the document
	 * repository's save(), which writes every field from whatever object it
	 * was handed — and the object to hand here is however stale the caller's
	 * copy happens to be. One column, one row, no chance of carrying an old
	 * status or an old set of totals back over the top of newer ones.
	 */
	public function settle( int $document_id ): void {
		global $wpdb;

		if ( $document_id <= 0 ) {
			return;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table.
		$wpdb->update(
			Schema::table( 'documents' ),
			[ 'paid_total' => $this->total_for( $document_id ) ],
			[ 'id' => $document_id ],
			[ '%d' ],
			[ '%d' ]
		);
	}

	/**
	 * The payments that came in most recently, with what they were against.
	 *
	 * A receipts list, which every invoicing package has and this one did not.
	 * It answers a different question from the invoice list: not "who has not
	 * paid" but "did that transfer arrive", which is what somebody checks after
	 * a client says they have sent it.
	 *
	 * @return array<int, array{payment: Payment, number: string, subject: string, client: string, document_id: int}>
	 */
	public function recent( int $limit = 6 ): array {
		global $wpdb;

		$documents = Schema::table( 'documents' );
		$clients   = Schema::table( 'clients' );
		$bills     = DocumentType::bills();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own tables.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT p.*, d.number, d.subject, d.id AS doc_id, c.name AS client_name'
				. ' FROM %i p'
				. ' JOIN %i d ON d.id = p.document_id'
				. ' LEFT JOIN %i c ON c.id = d.client_id'
				// Money that came in, against a bill.
				// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- a placeholder for each type.
				. ' WHERE d.status <> %s AND d.type IN ( ' . implode( ', ', array_fill( 0, count( $bills ), '%s' ) ) . ' ) AND p.method NOT IN ( ' . implode( ', ', array_fill( 0, count( self::not_received() ), '%s' ) ) . ' )' // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- placeholders only; the values follow
				// By the day it was paid, not the day it was keyed in: a
				// payment recorded on Monday for a transfer that landed on
				// Friday belongs on Friday.
				. ' ORDER BY p.paid_on DESC, p.id DESC LIMIT %d',
				array_merge( [ $this->table(), $documents, $clients, DocumentStatus::ARCHIVED ], $bills, self::not_received(), [ max( 1, $limit ) ] )
			),
			ARRAY_A
		) ?: [];

		return array_map(
			static fn( array $row ): array => [
				'payment'     => Payment::from_row( $row ),
				'number'      => (string) ( $row['number'] ?? '' ),
				'subject'     => (string) ( $row['subject'] ?? '' ),
				'client'      => (string) ( $row['client_name'] ?? '' ),
				'document_id' => (int) $row['doc_id'],
			],
			$rows
		);
	}

	/**
	 * What came in, by how it was paid.
	 *
	 * Worth its own panel because it is the one figure that says whether a card
	 * processor is earning its fee. A business paying two per cent on a tenth
	 * of its takings has a different decision to make from one paying it on
	 * nine tenths.
	 *
	 * @return array<int, array{method: string, label: string, total: int, count: int}>
	 */
	public function by_method( string $since = '' ): array {
		global $wpdb;

		$documents = Schema::table( 'documents' );
		$bills     = DocumentType::bills();
		$from      = 1 === preg_match( '/^[0-9]{4}-[0-9]{2}-[0-9]{2}$/', $since ) ? $since : '0001-01-01';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own tables.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT p.method, SUM(p.amount) AS total, COUNT(*) AS payments'
				. ' FROM %i p'
				. ' JOIN %i d ON d.id = p.document_id'
				// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- a placeholder for each type.
				. ' WHERE d.status <> %s AND d.type IN ( ' . implode( ', ', array_fill( 0, count( $bills ), '%s' ) ) . ' ) AND p.paid_on >= %s AND p.amount > 0 AND p.method NOT IN ( ' . implode( ', ', array_fill( 0, count( self::not_received() ), '%s' ) ) . ' )' // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- placeholders only; the values follow
				. ' GROUP BY p.method ORDER BY total DESC',
				array_merge( [ $this->table(), $documents, DocumentStatus::ARCHIVED ], $bills, [ $from ], self::not_received() )
			),
			ARRAY_A
		) ?: [];

		return array_map(
			static fn( array $row ): array => [
				'method' => (string) $row['method'],
				'label'  => Payment::method_label( (string) $row['method'] ),
				'total'  => (int) $row['total'],
				'count'  => (int) $row['payments'],
			],
			$rows
		);
	}
}
