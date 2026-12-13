<?php
/**
 * The records as CSV, for a spreadsheet or an accountant.
 *
 * @package PoliteReminder
 */

declare( strict_types=1 );

namespace PoliteReminder\Support;

use PoliteReminder\Domain\Document;
use PoliteReminder\Domain\DocumentStatus;
use PoliteReminder\Domain\DocumentType;
use PoliteReminder\Domain\LineInput;
use PoliteReminder\Domain\Money;
use PoliteReminder\Domain\Payment;
use PoliteReminder\Install\Schema;

defined( 'ABSPATH' ) || exit;

/**
 * One file a kind of record: clients, estimates, invoices and payments.
 *
 * Estimates and invoices carry their line items: one row a line, the
 * document's details repeated on each, the layout Xero and QuickBooks take
 * in. The document's own money — its total, and for an invoice what is paid
 * and what is left — is on its first row only, so each document's figures
 * are there to read and adding up any column counts a document once. A line
 * total is a line total, and a document's lines add up to its total exactly,
 * because the total is the sum of its printed line totals. A document with
 * no lines still has its one row.
 *
 * The lines were a file of their own at first, joined to their documents by
 * number, then a second download beside each; the owner wanted them in the
 * one file (7 Oct 2026).
 *
 * Amounts are written as decimals in the document's currency, not the minor
 * units they are stored in — a column of 12000 meaning £120.00 is how an
 * accountant's first question starts. Dates are as stored, YYYY-MM-DD, which
 * every spreadsheet reads.
 *
 * Read a page of rows at a time and written straight out, so a site with
 * years of invoices is not held in memory to be exported.
 */
final class Export {

	/** The rows of the Export panel, in order, and every file that can be asked for. */
	public const KINDS = [ 'clients', 'estimates', 'invoices', 'payments' ];

	private const PAGE = 500;

	/** The line's own columns, the same in both document files. */
	private const LINE_HEADINGS = [ 'Line', 'Description', 'Line type', 'Quantity', 'Unit', 'Unit rate', 'Discount %', 'Discount', 'Tax', 'Tax rate', 'Net', 'Tax amount', 'Total' ];

	/** What each file is called on the page. */
	public static function label( string $kind ): string {
		return match ( $kind ) {
			'clients'   => __( 'Clients', 'polite-reminder' ),
			'estimates' => Words::plural(),
			'invoices'  => __( 'Invoices', 'polite-reminder' ),
			'payments'  => __( 'Payments', 'polite-reminder' ),
			default     => $kind,
		};
	}

	/** How many records the file holds: documents, not their lines. */
	public static function count( string $kind ): int {
		global $wpdb;

		[ $table, $where, $args ] = self::source( $kind );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $where is a fixed fragment from source(), its values placeholders.
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i {$where}", ...[ $table, ...$args ] ) );
	}

	public static function filename( string $kind ): string {
		return sanitize_file_name( 'polite-reminder-' . $kind . '-' . wp_date( 'Y-m-d' ) . '.csv' );
	}

	/**
	 * Write the file to a stream.
	 *
	 * @param resource $out
	 */
	public static function write( string $kind, $out ): void {
		global $wpdb;

		if ( ! in_array( $kind, self::KINDS, true ) ) {
			return;
		}

		// Excel reads a file without this as the local code page, and every accented name comes out garbled.
		fwrite( $out, "\xEF\xBB\xBF" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite

		$documents = in_array( $kind, [ 'estimates', 'invoices' ], true );

		self::row( $out, $documents ? array_merge( self::document_headings( $kind ), self::LINE_HEADINGS, self::total_headings( $kind ) ) : self::headings( $kind ) );

		[ $table, $where, $args ] = self::source( $kind );

		for ( $offset = 0; ; $offset += self::PAGE ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- $where is a fixed fragment from source(), its values placeholders the count cannot see.
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i {$where} ORDER BY id LIMIT %d OFFSET %d", ...[ $table, ...$args, self::PAGE, $offset ] ), ARRAY_A );

			if ( ! is_array( $rows ) || [] === $rows ) {
				break;
			}

			$context = self::context( $kind, $rows );

			if ( $documents ) {
				self::documents( $kind, $rows, $context, $out );
			} else {
				foreach ( $rows as $row ) {
					self::row( $out, self::line( $kind, $row, $context ) );
				}
			}

			if ( count( $rows ) < self::PAGE ) {
				break;
			}
		}
	}

	/**
	 * A page of documents, a row a line. All their lines come in one query,
	 * so the file costs two queries a page however many lines there are.
	 *
	 * @param array<int, array<string, mixed>> $rows
	 * @param array{clients: array<int, string>, documents: array<int, array<string, mixed>>} $context
	 * @param resource $out
	 */
	private static function documents( string $kind, array $rows, array $context, $out ): void {
		global $wpdb;

		$ids   = array_map( static fn( array $r ): int => (int) $r['id'], $rows );
		$lines = [];

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
		$found = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE document_id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ') ORDER BY document_id, sort_order, id', ...[ Schema::table( 'document_lines' ), ...$ids ] ), ARRAY_A );

		foreach ( (array) $found as $line ) {
			$lines[ (int) $line['document_id'] ][] = $line;
		}

		/*
		 * The day each was paid in full, for invoices settled by recorded
		 * payments: paid_at is stamped only when the status is set to Paid,
		 * so it was blank for nearly every invoice. The day of the last
		 * payment in is the day the balance reached nought.
		 */
		$last_paid = 'estimates' === $kind ? [] : (array) $wpdb->get_results( $wpdb->prepare( 'SELECT document_id, MAX(paid_on) AS paid_on FROM %i WHERE amount > 0 AND document_id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ') GROUP BY document_id', ...[ Schema::table( 'payments' ), ...$ids ] ), OBJECT_K ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare

		$blank_line   = array_fill( 0, count( self::LINE_HEADINGS ), '' );
		$blank_totals = array_fill( 0, count( self::total_headings( $kind ) ), '' );

		foreach ( $rows as $row ) {
			$document = Document::from_row( $row );
			$paid_on  = null !== $document->paid_at ? (string) $document->paid_at : ( $document->gross_total > 0 && $document->balance() <= 0 ? (string) ( $last_paid[ (int) $document->id ]->paid_on ?? '' ) : '' );
			$details  = self::document_cells( $kind, $document, $context['clients'][ $document->client_id ] ?? '', $paid_on );
			$totals   = self::total_cells( $kind, $document );

			// A document with no lines still has its row, so nothing in the file goes missing.
			if ( [] === ( $lines[ (int) $document->id ] ?? [] ) ) {
				self::row( $out, array_merge( $details, $blank_line, $totals ) );

				continue;
			}

			foreach ( $lines[ (int) $document->id ] as $i => $line ) {
				self::row( $out, array_merge( $details, [ (string) ( $i + 1 ) ], self::line_cells( $line, $document->currency ), 0 === $i ? $totals : $blank_totals ) );
			}
		}
	}

	/**
	 * What a document is, repeated on each of its lines.
	 *
	 * @return string[]
	 */
	private static function document_headings( string $kind ): array {
		return 'estimates' === $kind
			? [ 'ID', 'Number', 'Status', 'Client ID', 'Client', 'Subject', 'Reference', 'Currency', 'Date', 'Valid until', 'Sent', 'Accepted', 'Declined', 'Created' ]
			: [ 'ID', 'Type', 'Number', 'Status', 'Client ID', 'Client', 'Subject', 'Reference', 'Currency', 'Date', 'Due', 'Raised from', 'Sent', 'Paid in full', 'Created' ];
	}

	/** @return string[] */
	private static function document_cells( string $kind, Document $document, string $client, string $paid_on = '' ): array {
		$status = DocumentStatus::label( $document->display_status(), $document->type );

		if ( 'estimates' === $kind ) {
			return [
				(string) $document->id, $document->number, $status, (string) $document->client_id, $client,
				(string) $document->subject, (string) $document->reference, $document->currency, (string) $document->issue_date, (string) $document->valid_until,
				(string) $document->sent_at, (string) $document->accepted_at, (string) $document->declined_at, (string) $document->created_at,
			];
		}

		return [
			(string) $document->id, DocumentType::label( $document->type ), $document->number, $status, (string) $document->client_id, $client,
			(string) $document->subject, (string) $document->reference, $document->currency, (string) $document->issue_date, (string) $document->due_date,
			null === $document->parent_id ? '' : (string) $document->parent_id, (string) $document->sent_at, $paid_on, (string) $document->created_at,
		];
	}

	/**
	 * The document's own money, on its first row only.
	 *
	 * @return string[]
	 */
	private static function total_headings( string $kind ): array {
		return 'estimates' === $kind ? [ 'Estimate total' ] : [ 'Invoice total', 'Paid', 'Balance' ];
	}

	/** @return string[] */
	private static function total_cells( string $kind, Document $document ): array {
		$money = static fn( int $minor ): string => self::amount( $minor, $document->currency );

		return 'estimates' === $kind
			? [ $money( $document->gross_total ) ]
			: [ $money( $document->gross_total ), $money( $document->paid_total ), $money( $document->balance() ) ];
	}

	/**
	 * A line's own columns, after its number: description, what kind of line
	 * it is, quantity, unit,
	 * rate, the discount — the percentage asked for, when it was one, and
	 * the money it took off — tax name and rate, then net, tax and total.
	 *
	 * The money is the line's discount_total, what was actually taken off: a
	 * fixed discount is capped so a line cannot go below zero, so what was
	 * typed is not always what came off. A column of "12.5%" beside "5.00"
	 * added up to nothing; the percentage has its own column now, and the
	 * Discount column is money, so quantity × rate − discount is the net on
	 * every row and the column adds up to the documents' discounts.
	 *
	 * @param array<string, mixed> $line
	 * @return string[]
	 */
	private static function line_cells( array $line, string $currency ): array {
		$text  = static fn( string $key ): string => (string) ( $line[ $key ] ?? '' );
		$money = static fn( $minor ): string => self::amount( (int) $minor, $currency );

		return [
			RichText::plain( $text( 'description' ) ), ucfirst( LineInput::kind_of( $text( 'kind' ) ) ), self::trimmed( $text( 'quantity' ) ), $text( 'unit' ), self::trimmed( $text( 'unit_rate' ), Money::exponent( $currency ) ),
			'percent' === $text( 'discount_type' ) ? self::trimmed( $text( 'discount_percent' ) ) : '', $money( $line['discount_total'] ?? 0 ),
			$text( 'tax_name' ), self::trimmed( $text( 'tax_rate' ) ), $money( $line['net_total'] ?? 0 ), $money( $line['tax_total'] ?? 0 ), $money( $line['gross_total'] ?? 0 ),
		];
	}

	/**
	 * The table a kind is read from, and which of its rows: a fixed WHERE
	 * with placeholders, and the values for them, for the caller's prepare().
	 *
	 * @return array{0: string, 1: string, 2: array<int, string>}
	 */
	private static function source( string $kind ): array {
		return match ( $kind ) {
			'clients'   => [ Schema::table( 'clients' ), '', [] ],
			'estimates' => [ Schema::table( 'documents' ), 'WHERE type = %s', [ DocumentType::ESTIMATE ] ],
			'invoices'  => [ Schema::table( 'documents' ), 'WHERE type <> %s', [ DocumentType::ESTIMATE ] ],
			'payments'  => [ Schema::table( 'payments' ), '', [] ],
			default     => [ Schema::table( 'clients' ), 'WHERE 1 = 0', [] ],
		};
	}

	/**
	 * The columns of the files that are not documents.
	 *
	 * @return string[]
	 */
	private static function headings( string $kind ): array {
		return match ( $kind ) {
			'clients'  => [ 'ID', 'Name', 'Type', 'Contact', 'Email', 'Phone', 'Website', 'Address line 1', 'Address line 2', 'City', 'Region', 'Postcode', 'Country', 'Tax number', 'Payment terms (days)', 'Status', 'Created' ],
			'payments' => [ 'ID', 'Document ID', 'Document number', 'Client', 'Date', 'Amount', 'Currency', 'Method', 'Reference', 'Note', 'Recorded' ],
			default    => [],
		};
	}

	/**
	 * What a page of rows needs looked up once rather than a row at a time:
	 * client names, and for payments their document.
	 *
	 * @param array<int, array<string, mixed>> $rows
	 * @return array{clients: array<int, string>, documents: array<int, array<string, mixed>>}
	 */
	private static function context( string $kind, array $rows ): array {
		global $wpdb;

		$documents = [];

		if ( 'payments' === $kind ) {
			$ids = array_values( array_unique( array_map( static fn( array $r ): int => (int) $r['document_id'], $rows ) ) );

			if ( [] !== $ids ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
				$found = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')', ...[ Schema::table( 'documents' ), ...$ids ] ), ARRAY_A );

				foreach ( (array) $found as $document ) {
					$documents[ (int) $document['id'] ] = $document;
				}
			}
		}

		$client_ids = array_map(
			static fn( array $r ): int => (int) $r['client_id'],
			'payments' === $kind ? array_values( $documents ) : ( in_array( $kind, [ 'estimates', 'invoices' ], true ) ? $rows : [] )
		);

		return [
			'clients'   => [] === $client_ids ? [] : ( new \PoliteReminder\Repository\ClientRepository() )->names_for( array_values( array_unique( $client_ids ) ) ),
			'documents' => $documents,
		];
	}

	/**
	 * One client or payment as the file's columns.
	 *
	 * @param array<string, mixed> $row
	 * @param array{clients: array<int, string>, documents: array<int, array<string, mixed>>} $context
	 * @return array<int, string>
	 */
	private static function line( string $kind, array $row, array $context ): array {
		$text = static fn( string $key ): string => (string) ( $row[ $key ] ?? '' );

		if ( 'clients' === $kind ) {
			return [
				$text( 'id' ), $text( 'name' ), $text( 'type' ), $text( 'contact_name' ), $text( 'email' ), $text( 'phone' ), $text( 'website' ),
				$text( 'address_line1' ), $text( 'address_line2' ), $text( 'address_city' ), $text( 'address_region' ), $text( 'address_postcode' ), $text( 'address_country' ),
				$text( 'tax_number' ), $text( 'payment_terms' ), $text( 'status' ), $text( 'created_at' ),
			];
		}

		$document = $context['documents'][ (int) $row['document_id'] ] ?? [];
		$currency = (string) ( $document['currency'] ?? Settings::currency() );

		return [
			$text( 'id' ), $text( 'document_id' ), (string) ( $document['number'] ?? '' ), $context['clients'][ (int) ( $document['client_id'] ?? 0 ) ] ?? '',
			$text( 'paid_on' ), self::amount( (int) ( $row['amount'] ?? 0 ), $currency ), $currency, Payment::method_label( $text( 'method' ) ), $text( 'reference' ), $text( 'note' ), $text( 'created_at' ),
		];
	}

	/** An amount to the currency's own places, zero included: 0.00, not 0. */
	private static function amount( int $minor, string $currency ): string {
		$places = Money::exponent( $currency );
		$amount = ( new Money( $minor, $currency ) )->amount();

		if ( $places <= 0 ) {
			return $amount;
		}

		[ $whole, $part ] = array_pad( explode( '.', $amount, 2 ), 2, '' );

		return $whole . '.' . str_pad( $part, $places, '0' );
	}

	/**
	 * A stored decimal without the padding the column adds — 1.0000 is 1,
	 * 395.000000 is 395.00 — keeping at least as many places as asked.
	 */
	private static function trimmed( string $number, int $keep = 0 ): string {
		if ( ! str_contains( $number, '.' ) ) {
			return $keep > 0 ? $number . '.' . str_repeat( '0', $keep ) : $number;
		}

		[ $whole, $part ] = explode( '.', $number, 2 );
		$part             = rtrim( $part, '0' );

		if ( strlen( $part ) < $keep ) {
			$part = str_pad( $part, $keep, '0' );
		}

		return '' === $part ? $whole : $whole . '.' . $part;
	}

	/**
	 * One row out, every cell that would start a spreadsheet formula
	 * defused: a client called "=HYPERLINK(…)" is a name here and a link
	 * somebody clicks in Excel.
	 *
	 * @param resource $out
	 * @param string[] $cells
	 */
	public static function row( $out, array $cells ): void {
		fputcsv(
			$out,
			array_map(
				static fn( string $cell ): string => '' !== $cell && ! is_numeric( $cell ) && in_array( $cell[0], [ '=', '+', '-', '@', "\t", "\r" ], true ) ? "'" . $cell : $cell,
				$cells
			),
			',',
			'"',
			''
		);
	}
}
