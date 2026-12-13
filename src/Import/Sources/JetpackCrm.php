<?php
/**
 * Jetpack CRM as a source: its invoices and quotes, who they are for, and
 * the transactions recorded against the invoices.
 *
 * @package PoliteReminder
 */

declare( strict_types=1 );

namespace PoliteReminder\Import\Sources;

use PoliteReminder\Domain\DocumentStatus;
use PoliteReminder\Domain\DocumentType;
use PoliteReminder\Domain\Totals;
use PoliteReminder\Import\ClientRecord;
use PoliteReminder\Import\Csv\Values;
use PoliteReminder\Import\DocumentRecord;
use PoliteReminder\Import\Figures;
use PoliteReminder\Import\LineRecord;
use PoliteReminder\Import\Page;
use PoliteReminder\Import\PaymentRecord;
use PoliteReminder\Import\Reason;
use PoliteReminder\Import\Source;
use PoliteReminder\Support\Decimal;

defined( 'ABSPATH' ) || exit;

/**
 * Read straight from the database, with none of Jetpack CRM's code. Written
 * against the plugin itself (6.8.7): contacts, a company, invoices, quotes
 * and transactions made through its own functions, and what it stored
 * looked at. Everything is in tables of its own (`zbs_…`), tied together by
 * one table of links (`zbs_object_links`): a line to its invoice, an
 * invoice to who it is for, a transaction to the invoice it pays, a contact
 * to their company. Where it keeps things, and what becomes of them here:
 *
 * - **It is a CRM, and most of what is in it is not a client.** A lead who
 *   was never quoted or invoiced stays there. A client here is a company
 *   or a contact that a quote or an invoice is for.
 * - **A contact who belongs to a company is that company's person**, and
 *   the company is the client: an invoice made out to the contact alone
 *   still goes to the company. A contact with no company is a client of
 *   their own.
 * - **An invoice** has a number of its own choosing (`zbsi_id_override`;
 *   without one it is known by its id), a status — Draft, Unpaid, Overdue,
 *   Paid, Deleted — and its dates as timestamps of midnight, UTC. Paid is
 *   pending here and settled; Deleted is its bin, and is left there.
 * - **Its lines** are rows in `zbs_lineitems`: a quantity, a price and the
 *   ids of the tax rates charged (`zbs_tax_table`), which are added
 *   together. A discount is typed once on the invoice, as a percentage or
 *   an amount, and **stored on each line as that line's share in money**:
 *   it is read from the line, as a percentage of it. Shipping is a figure
 *   on the invoice, with tax rates of its own: a line here.
 * - **A quote is not built from lines.** It is a title, a value and a
 *   page of text, so it is one line here for its value, with the text as
 *   its notes. Accepted when it has a day it was accepted; pending when it
 *   was built from a template, which is Jetpack CRM's "created, not yet
 *   accepted"; otherwise a draft.
 * - **A transaction** is a payment when it is linked to an invoice and its
 *   status says the money moved: a Sale that is Succeeded or Completed, or
 *   a Refund or Credit Note, which takes money off. Failed, pending and the
 *   rest are reported and not counted — Jetpack CRM's own balance counts
 *   every one of them, and says in its source that it probably should not.
 *   A transaction with no invoice (a shop's sales, synced in) is not an
 *   invoice's payment and is not read at all.
 *
 * Jetpack CRM rounds each tax on a line separately and each line's share of
 * a discount to the penny; a figure here is rounded where it is printed. So
 * a document can come out a penny or two from its total, which is reported
 * like any other source's.
 *
 * The table names are arguments, which is how a copy is read.
 */
final class JetpackCrm implements Source {

	/* Jetpack CRM's numbers for the kinds of thing a link joins. */
	private const CONTACT     = 1;
	private const COMPANY     = 2;
	private const QUOTE       = 3;
	private const INVOICE     = 4;
	private const TRANSACTION = 5;
	private const LINE        = 10;

	/** Transaction statuses that mean the money moved. */
	private const MOVED = [ 'succeeded', 'completed', 'refunded' ];

	/** Transaction types that take money off what was paid. */
	private const BACK = [ 'refund', 'credit note' ];

	/** @var array{contacts: string, companies: string, invoices: string, quotes: string, lines: string, transactions: string, links: string, tax: string, settings: string} */
	private readonly array $tables;

	/** @var array<string, bool> */
	private array $exists = [];

	/** @var array{clients: int, estimates: int, invoices: int, payments: int}|null */
	private ?array $counted = null;

	/** @var array<int, array{name: string, rate: int}>|null Its tax rates by id, each in ten-thousandths of one per cent. */
	private ?array $rates = null;

	/**
	 * @param array<string, string> $tables   Names of tables to read in place of the site's own: contacts, companies,
	 *                                        invoices, quotes, lines, transactions, links, tax, settings.
	 * @param string|null           $currency The currency Jetpack CRM is set to, in place of its setting.
	 */
	public function __construct( array $tables = [], private ?string $currency = null ) {
		global $wpdb;

		$own = $wpdb->prefix . 'zbs_';

		$this->tables = array_merge(
			[
				'contacts'     => $own . 'contacts',
				'companies'    => $own . 'companies',
				'invoices'     => $own . 'invoices',
				'quotes'       => $own . 'quotes',
				'lines'        => $own . 'lineitems',
				'transactions' => $own . 'transactions',
				'links'        => $own . 'object_links',
				'tax'          => $own . 'tax_table',
				'settings'     => $own . 'settings',
			],
			array_map( 'strval', $tables )
		);
	}

	public function key(): string {
		return 'jetpack-crm';
	}

	public function label(): string {
		return 'Jetpack CRM';
	}

	public function available(): bool {
		return array_sum( $this->counts() ) > 0;
	}

	public function counts(): array {
		if ( null !== $this->counted ) {
			return $this->counted;
		}

		$counts = [
			'clients'   => 0,
			'estimates' => 0,
			'invoices'  => 0,
			'payments'  => 0,
		];

		// A site that never had Jetpack CRM has none of its tables, and nothing to ask them.
		if ( ! $this->has( 'invoices' ) || ! $this->has( 'links' ) ) {
			$this->counted = $counts;

			return $counts;
		}

		global $wpdb;

		[ 'invoices' => $invoices, 'quotes' => $quotes, 'transactions' => $transactions, 'links' => $links, 'companies' => $companies, 'contacts' => $contacts ] = $this->tables;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter -- the WHERE comes from company_has_documents() or contact_is_a_client(): fixed SQL with %i for its table, whose values are passed with it.
		$counts['invoices'] = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE zbsi_status <> %s', $invoices, 'Deleted' ) );

		if ( $this->has( 'quotes' ) ) {
			$counts['estimates'] = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $quotes ) );
		}

		if ( $this->has( 'transactions' ) ) {
			$counts['payments'] = (int) $wpdb->get_var(
				$wpdb->prepare(
					'SELECT COUNT(DISTINCT t.ID) FROM %i t JOIN %i l ON l.zbsol_objid_from = t.ID AND l.zbsol_objtype_from = %d AND l.zbsol_objtype_to = %d',
					$transactions,
					$links,
					self::TRANSACTION,
					self::INVOICE
				)
			);
		}

		if ( $counts['invoices'] + $counts['estimates'] > 0 ) {
			if ( $this->has( 'companies' ) ) {
				[ $where, $args ] = $this->company_has_documents( 'co.ID' );

				$counts['clients'] += (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i co WHERE ' . $where, $companies, ...$args ) );
			}

			if ( $this->has( 'contacts' ) ) {
				[ $where, $args ] = $this->contact_is_a_client( 'c.ID' );

				$counts['clients'] += (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i c WHERE ' . $where, $contacts, ...$args ) );
			}
		}
		// phpcs:enable

		$this->counted = $counts;

		return $counts;
	}

	/* -----------------------------------------------------------------------
	 * Clients
	 * -------------------------------------------------------------------- */

	/**
	 * Companies first, then the contacts who are clients of their own. The
	 * place reached says which: "company:12" or "contact:40".
	 */
	public function clients( string $after, int $limit ): Page {
		if ( ! $this->has( 'invoices' ) || ! $this->has( 'links' ) ) {
			return new Page();
		}

		global $wpdb;

		$limit           = max( 1, $limit );
		[ $kind, $from ] = str_contains( $after, ':' ) ? explode( ':', $after, 2 ) : [ 'company', '0' ];
		$records         = [];

		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter -- the WHERE comes from company_has_documents() or contact_is_a_client(): fixed SQL with %i for its table, whose values are passed with it.
		if ( 'company' === $kind ) {
			[ $where, $args ] = $this->company_has_documents( 'co.ID' );

			$rows = $this->has( 'companies' )
				? (array) $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i co WHERE co.ID > %d AND ' . $where . ' ORDER BY co.ID ASC LIMIT %d', ...[ $this->tables['companies'], (int) $from, ...$args, $limit ] ), ARRAY_A )
				: [];

			$people = $this->people_of( array_map( static fn( array $row ): int => (int) $row['ID'], $rows ) );

			foreach ( $rows as $row ) {
				$this->offer( $records, $this->company( $row, $people[ (int) $row['ID'] ] ?? [] ), $row );
			}

			// A full page may not be the last: carry on with companies. Otherwise the contacts are next.
			return count( $rows ) >= $limit
				? new Page( $records, 'company:' . end( $rows )['ID'], false )
				: new Page( $records, 'contact:0', ! $this->has( 'contacts' ) );
		}

		[ $where, $args ] = $this->contact_is_a_client( 'c.ID' );

		$rows = $this->has( 'contacts' )
			? (array) $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i c WHERE c.ID > %d AND ' . $where . ' ORDER BY c.ID ASC LIMIT %d', ...[ $this->tables['contacts'], (int) $from, ...$args, $limit ] ), ARRAY_A )
			: [];
		// phpcs:enable

		foreach ( $rows as $row ) {
			$this->offer( $records, self::contact( $row ), $row );
		}

		return [] === $rows
			? new Page( [], $after, true )
			: new Page( $records, 'contact:' . end( $rows )['ID'], count( $rows ) < $limit );
	}

	/**
	 * @param ClientRecord[]       $records
	 * @param array<string, mixed> $row
	 */
	private function offer( array &$records, ClientRecord $record, array $row ): void {
		/**
		 * A company or contact read from Jetpack CRM, before it is imported.
		 *
		 * @param ClientRecord         $record The client as read.
		 * @param array<string, mixed> $row    Its row.
		 */
		$record = apply_filters( 'polite_reminder_import_jetpack_crm_client', $record, $row );

		if ( $record instanceof ClientRecord ) {
			$records[] = $record;
		}
	}

	/**
	 * @param array<string, mixed>                         $row
	 * @param list<array{name: string, email: string}>     $people Its contacts.
	 */
	private function company( array $row, array $people ): ClientRecord {
		$said  = static fn( string $key ): string => trim( (string) ( $row[ 'zbsco_' . $key ] ?? '' ) );
		$email = $said( 'email' );
		$phone = '' !== $said( 'maintel' ) ? $said( 'maintel' ) : $said( 'sectel' );
		$first = $people[0] ?? null;

		return new ClientRecord(
			source_id: 'company:' . (int) $row['ID'],
			name: '' !== $said( 'name' ) ? $said( 'name' ) : ( '' !== $email ? $email : 'Company ' . (int) $row['ID'] ),
			// The company's own address; failing that, its first person's, so there is somewhere to write to.
			email: '' !== $email ? $email : ( null !== $first && '' !== $first['email'] ? $first['email'] : null ),
			contact_name: null !== $first && '' !== $first['name'] ? $first['name'] : null,
			phone: '' === $phone ? null : $phone,
			address: self::address( $said ),
			created_at: self::stamp( $said( 'created' ) ),
			people: array_map(
				static fn( array $person ): array => [
					'wp_user_id' => null,
					'email'      => '' === $person['email'] ? null : $person['email'],
					'name'       => '' === $person['name'] ? null : $person['name'],
				],
				array_values( array_filter( $people, static fn( array $person ): bool => '' !== $person['email'] ) )
			),
		);
	}

	/** @param array<string, mixed> $row */
	private static function contact( array $row ): ClientRecord {
		$said  = static fn( string $key ): string => trim( (string) ( $row[ 'zbsc_' . $key ] ?? '' ) );
		$name  = trim( $said( 'fname' ) . ' ' . $said( 'lname' ) );
		$email = $said( 'email' );
		$phone = '' !== $said( 'worktel' ) ? $said( 'worktel' ) : ( '' !== $said( 'mobtel' ) ? $said( 'mobtel' ) : $said( 'hometel' ) );
		$user  = (int) $said( 'wpid' );

		return new ClientRecord(
			source_id: 'contact:' . (int) $row['ID'],
			name: '' !== $name ? $name : ( '' !== $email ? $email : 'Contact ' . (int) $row['ID'] ),
			email: '' === $email ? null : $email,
			phone: '' === $phone ? null : $phone,
			address: self::address( $said ),
			created_at: self::stamp( $said( 'created' ) ),
			people: '' === $email
				? []
				: [
					[
						'wp_user_id' => $user > 0 ? $user : null,
						'email'      => $email,
						'name'       => '' === $name ? null : $name,
					],
				],
		);
	}

	/**
	 * @param callable(string): string $said
	 * @return array<string, string>
	 */
	private static function address( callable $said ): array {
		return [
			'line1'    => $said( 'addr1' ),
			'line2'    => $said( 'addr2' ),
			'city'     => $said( 'city' ),
			'region'   => $said( 'county' ),
			'postcode' => $said( 'postcode' ),
			'country'  => Values::country( $said( 'country' ) ),
		];
	}

	/**
	 * Each company's contacts, lowest id first.
	 *
	 * @param int[] $company_ids
	 * @return array<int, list<array{name: string, email: string}>>
	 */
	private function people_of( array $company_ids ): array {
		if ( [] === $company_ids || ! $this->has( 'contacts' ) ) {
			return [];
		}

		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$rows = (array) $wpdb->get_results(
			$wpdb->prepare(
				'SELECT l.zbsol_objid_to AS company, c.zbsc_fname, c.zbsc_lname, c.zbsc_email FROM %i l JOIN %i c ON c.ID = l.zbsol_objid_from'
				. ' WHERE l.zbsol_objtype_from = %d AND l.zbsol_objtype_to = %d AND l.zbsol_objid_to IN (' . implode( ',', array_fill( 0, count( $company_ids ), '%d' ) ) . ') ORDER BY c.ID ASC',
				...[ $this->tables['links'], $this->tables['contacts'], self::CONTACT, self::COMPANY, ...$company_ids ]
			),
			ARRAY_A
		);

		$people = [];

		foreach ( $rows as $row ) {
			$people[ (int) $row['company'] ][] = [
				'name'  => trim( trim( (string) $row['zbsc_fname'] ) . ' ' . trim( (string) $row['zbsc_lname'] ) ),
				'email' => trim( (string) $row['zbsc_email'] ),
			];
		}

		return $people;
	}

	/**
	 * SQL: a company that a quote or an invoice is for, itself or through
	 * one of its contacts. The links table is a %i placeholder each time it
	 * appears, and the values for them come with it, for the caller's
	 * prepare(). `$id` is a column named in this class, never a value.
	 *
	 * @return array{0: string, 1: string[]}
	 */
	private function company_has_documents( string $id ): array {
		$links = $this->tables['links'];

		return [
			sprintf(
				'( EXISTS ( SELECT 1 FROM %%i d WHERE d.zbsol_objtype_to = %1$d AND d.zbsol_objid_to = %4$s AND d.zbsol_objtype_from IN ( %2$d, %3$d ) )'
				. ' OR EXISTS ( SELECT 1 FROM %%i m JOIN %%i d ON d.zbsol_objtype_to = %5$d AND d.zbsol_objid_to = m.zbsol_objid_from AND d.zbsol_objtype_from IN ( %2$d, %3$d )'
				. ' WHERE m.zbsol_objtype_from = %5$d AND m.zbsol_objtype_to = %1$d AND m.zbsol_objid_to = %4$s ) )',
				self::COMPANY,
				self::QUOTE,
				self::INVOICE,
				$id,
				self::CONTACT
			),
			[ $links, $links, $links ],
		];
	}

	/**
	 * SQL: a contact that a quote or an invoice is for, and who belongs to
	 * no company — one who does is the company's person. Returned as
	 * company_has_documents() returns its SQL.
	 *
	 * @return array{0: string, 1: string[]}
	 */
	private function contact_is_a_client( string $id ): array {
		$links = $this->tables['links'];

		return [
			sprintf(
				'( EXISTS ( SELECT 1 FROM %%i d WHERE d.zbsol_objtype_to = %1$d AND d.zbsol_objid_to = %4$s AND d.zbsol_objtype_from IN ( %2$d, %3$d ) )'
				. ' AND NOT EXISTS ( SELECT 1 FROM %%i m WHERE m.zbsol_objtype_from = %1$d AND m.zbsol_objid_from = %4$s AND m.zbsol_objtype_to = %5$d ) )',
				self::CONTACT,
				self::QUOTE,
				self::INVOICE,
				$id,
				self::COMPANY
			),
			[ $links, $links ],
		];
	}

	/* -----------------------------------------------------------------------
	 * Documents
	 * -------------------------------------------------------------------- */

	public function documents( string $kind, string $after, int $limit ): Page {
		$quote = Source::ESTIMATES === $kind;
		$table = $quote ? 'quotes' : 'invoices';

		if ( ! $this->has( $table ) || ! $this->has( 'links' ) ) {
			return new Page( [], $after, true );
		}

		global $wpdb;

		$limit = max( 1, $limit );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$rows = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE ID > %d ORDER BY ID ASC LIMIT %d', $this->tables[ $table ], (int) $after, $limit ), ARRAY_A );

		if ( [] === $rows ) {
			return new Page( [], $after, true );
		}

		$ids     = array_map( static fn( array $row ): int => (int) $row['ID'], $rows );
		$type    = $quote ? self::QUOTE : self::INVOICE;
		$lines   = $this->lines_of( $type, $ids );
		$clients = $this->clients_of( $type, $ids );
		$records = [];
		$skipped = [];

		foreach ( $rows as $row ) {
			$id = (int) $row['ID'];

			if ( ! $quote && 'deleted' === strtolower( trim( (string) $row['zbsi_status'] ) ) ) {
				$skipped[] = [
					'source_id' => 'invoice:' . $id,
					'reason'    => __( 'Deleted in Jetpack CRM, so it was left there.', 'polite-reminder' ),
					'code'      => Reason::TRASH,
				];

				continue;
			}

			$record = $quote
				? $this->quote( $row, $lines[ $id ] ?? [], $clients[ $id ] ?? '' )
				: $this->invoice( $row, $lines[ $id ] ?? [], $clients[ $id ] ?? '' );

			/**
			 * An invoice or quote read from Jetpack CRM, before it is imported.
			 *
			 * @param DocumentRecord       $record The document as read.
			 * @param array<string, mixed> $row    Its row.
			 */
			$record = apply_filters( 'polite_reminder_import_jetpack_crm_document', $record, $row );

			if ( $record instanceof DocumentRecord ) {
				$records[] = $record;
			}
		}

		return new Page( $records, (string) end( $ids ), count( $rows ) < $limit, $skipped );
	}

	/**
	 * @param array<string, mixed>       $row
	 * @param list<array<string, mixed>> $items
	 */
	private function invoice( array $row, array $items, string $client ): DocumentRecord {
		$said   = static fn( string $key ): string => trim( (string) ( $row[ 'zbsi_' . $key ] ?? '' ) );
		$status = strtolower( $said( 'status' ) );
		$total  = $said( 'total' );

		return new DocumentRecord(
			source_id: 'invoice:' . (int) $row['ID'],
			type: DocumentType::INVOICE,
			status: 'draft' === $status ? DocumentStatus::DRAFT : DocumentStatus::PENDING,
			client_source_id: $client,
			// Without a number of its own it is known by its id, which is what Jetpack CRM prints.
			number: '' !== $said( 'id_override' ) ? $said( 'id_override' ) : (string) (int) $row['ID'],
			currency: $this->currency_of( $said( 'currency' ) ),
			issue_date: self::day( $said( 'date' ) ),
			due_date: self::day( $said( 'due_date' ) ),
			lines: $this->lines( $items, $said( 'shipping' ), $said( 'shipping_taxes' ), $said( 'shipping_tax' ) ),
			expected_total: Decimal::is_valid( $total ) ? Decimal::tidy( $total ) : null,
			// Paid there is paid here, whatever the transactions against it add up to.
			settled: 'paid' === $status,
			created_at: self::stamp( $said( 'created' ) ),
			no_items: [] === $items,
		);
	}

	/**
	 * @param array<string, mixed>       $row
	 * @param list<array<string, mixed>> $items
	 */
	private function quote( array $row, array $items, string $client ): DocumentRecord {
		$said     = static fn( string $key ): string => trim( (string) ( $row[ 'zbsq_' . $key ] ?? '' ) );
		$value    = $said( 'value' );
		$accepted = (int) $said( 'accepted' ) > 0;
		$status   = match ( true ) {
			$accepted                                    => DocumentStatus::ACCEPTED,
			// Built from a template: Jetpack CRM's "created, not yet accepted".
			! in_array( $said( 'template' ), [ '', '0' ], true ) => DocumentStatus::PENDING,
			default                                      => DocumentStatus::DRAFT,
		};
		$valued   = Decimal::is_valid( $value ) && Decimal::to_minor( $value, 4 ) > 0;
		$title    = $said( 'title' );
		$notes    = trim( wp_strip_all_tags( $said( 'notes' ) ) );

		return new DocumentRecord(
			source_id: 'quote:' . (int) $row['ID'],
			type: DocumentType::ESTIMATE,
			status: $status,
			client_source_id: $client,
			number: '' !== $said( 'id_override' ) ? $said( 'id_override' ) : (string) (int) $row['ID'],
			currency: $this->currency_of( $said( 'currency' ) ),
			issue_date: self::day( $said( 'date' ) ),
			subject: '' === $title ? null : $title,
			// The quote itself is a page of text: what the client read.
			notes: '' === $said( 'content' ) ? null : $said( 'content' ),
			// A quote is a value and a page of text. One built with lines through its API has them; otherwise it is one line.
			lines: $valued
				? [ new LineRecord( description: esc_html( '' !== $title ? $title : __( 'Quote', 'polite-reminder' ) ), quantity: '1', unit_rate: Decimal::tidy( $value ) ) ]
				: $this->lines( $items, '', '', '' ),
			expected_total: $valued ? Decimal::tidy( $value ) : null,
			created_at: self::stamp( $said( 'created' ) ),
			/* translators: %s: a note somebody kept on a quote. */
			remark: '' === $notes ? '' : sprintf( __( 'Its note in Jetpack CRM: %s', 'polite-reminder' ), mb_substr( $notes, 0, 500 ) ),
		);
	}

	/**
	 * Lines as lines here, with shipping as one of its own.
	 *
	 * @param list<array<string, mixed>> $items
	 * @return LineRecord[]
	 */
	private function lines( array $items, string $shipping, string $shipping_taxes, string $shipping_tax ): array {
		$minor = static fn( mixed $figure ): int => Decimal::is_valid( trim( (string) $figure ) ) ? Decimal::to_minor( trim( (string) $figure ), 2 ) : 0;
		$lines = [];

		foreach ( $items as $item ) {
			$said     = static fn( string $key ): string => trim( (string) ( $item[ 'zbsli_' . $key ] ?? '' ) );
			$quantity = Decimal::is_valid( $said( 'quantity' ) ) ? Decimal::tidy( $said( 'quantity' ) ) : '1';
			$price    = Decimal::is_valid( $said( 'price' ) ) ? Decimal::tidy( $said( 'price' ) ) : '0';
			$net      = $minor( $said( 'net' ) );
			[ $rate, $name ] = $this->tax( $said( 'taxes' ) );

			// A line that is a figure and nothing to multiply — a fee — is one of it, at what it comes to before tax.
			if ( 0 === Decimal::to_minor( Decimal::multiply( $quantity, $price ), 4 ) && $minor( $said( 'total' ) ) - $minor( $said( 'tax' ) ) > 0 ) {
				$quantity = '1';
				$price    = Figures::places( $minor( $said( 'total' ) ) - $minor( $said( 'tax' ) ), 2 );
				$net      = $minor( $said( 'total' ) ) - $minor( $said( 'tax' ) );
			}

			$title = $said( 'title' );
			$more  = $said( 'desc' );

			$lines[] = new LineRecord(
				description: '' === $more ? esc_html( $title ) : ( '' === $title ? esc_html( $more ) : '<strong>' . esc_html( $title ) . '</strong><br>' . esc_html( $more ) ),
				quantity: $quantity,
				unit_rate: $price,
				// Its share of the invoice's discount, kept on the line in money: as a percentage of the line.
				discount_percent: self::scaled( Figures::rate( max( 0, $minor( $said( 'discount' ) ) ), $net ) ),
				tax_rate: self::scaled( $rate ),
				tax_name: '' === $name ? null : $name,
			);
		}

		$carriage = $minor( $shipping );

		if ( $carriage > 0 ) {
			[ $rate, $name ] = $this->tax( $shipping_taxes );

			// No rate named and tax charged all the same: the rate that makes it.
			if ( 0 === $rate && $minor( $shipping_tax ) > 0 ) {
				$rate = Figures::rate( $minor( $shipping_tax ), $carriage );
			}

			$lines[] = new LineRecord(
				description: esc_html__( 'Shipping', 'polite-reminder' ),
				quantity: '1',
				unit_rate: Figures::places( $carriage, 2 ),
				tax_rate: self::scaled( $rate ),
				tax_name: '' === $name ? null : $name,
			);
		}

		return $lines;
	}

	/**
	 * The rates a list of ids names, added together, and what they are
	 * called.
	 *
	 * @return array{0: int, 1: string} The rate in ten-thousandths of one per cent, and its name.
	 */
	private function tax( string $ids ): array {
		$rate  = 0;
		$names = [];

		foreach ( array_filter( array_map( 'intval', explode( ',', $ids ) ) ) as $id ) {
			$known = $this->rates()[ $id ] ?? null;

			if ( null !== $known ) {
				$rate   += $known['rate'];
				$names[] = $known['name'];
			}
		}

		return [ $rate, implode( ' + ', array_filter( $names ) ) ];
	}

	/** @return array<int, array{name: string, rate: int}> */
	private function rates(): array {
		if ( null !== $this->rates ) {
			return $this->rates;
		}

		$this->rates = [];

		if ( $this->has( 'tax' ) ) {
			global $wpdb;

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery
			foreach ( (array) $wpdb->get_results( $wpdb->prepare( 'SELECT ID, zbsc_tax_name, zbsc_rate FROM %i', $this->tables['tax'] ), ARRAY_A ) as $row ) {
				$rate = trim( (string) $row['zbsc_rate'] );

				$this->rates[ (int) $row['ID'] ] = [
					'name' => trim( (string) $row['zbsc_tax_name'] ),
					'rate' => Decimal::is_valid( $rate ) ? max( 0, Decimal::to_minor( $rate, Totals::RATE_SCALE ) ) : 0,
				];
			}
		}

		return $this->rates;
	}

	/**
	 * The lines of each document, in the order they were made.
	 *
	 * @param int[] $ids
	 * @return array<int, list<array<string, mixed>>>
	 */
	private function lines_of( int $type, array $ids ): array {
		if ( [] === $ids || ! $this->has( 'lines' ) ) {
			return [];
		}

		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$rows = (array) $wpdb->get_results(
			$wpdb->prepare(
				'SELECT l.zbsol_objid_to AS document, li.* FROM %i l JOIN %i li ON li.ID = l.zbsol_objid_from'
				. ' WHERE l.zbsol_objtype_from = %d AND l.zbsol_objtype_to = %d AND l.zbsol_objid_to IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ') ORDER BY li.zbsli_order ASC, li.ID ASC',
				...[ $this->tables['links'], $this->tables['lines'], self::LINE, $type, ...$ids ]
			),
			ARRAY_A
		);

		$lines = [];

		foreach ( $rows as $row ) {
			$lines[ (int) $row['document'] ][] = $row;
		}

		return $lines;
	}

	/**
	 * Who each document is for, as a client's id here: its company; failing
	 * that its contact's company; failing that the contact.
	 *
	 * @param int[] $ids
	 * @return array<int, string>
	 */
	private function clients_of( int $type, array $ids ): array {
		if ( [] === $ids ) {
			return [];
		}

		global $wpdb;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery
		$rows = (array) $wpdb->get_results(
			$wpdb->prepare(
				'SELECT zbsol_objid_from AS document, zbsol_objtype_to AS kind, zbsol_objid_to AS who FROM %i'
				. ' WHERE zbsol_objtype_from = %d AND zbsol_objtype_to IN ( %d, %d ) AND zbsol_objid_from IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ') ORDER BY zbsol_objid_to ASC',
				...[ $this->tables['links'], $type, self::CONTACT, self::COMPANY, ...$ids ]
			),
			ARRAY_A
		);

		$company = [];
		$contact = [];

		foreach ( $rows as $row ) {
			if ( self::COMPANY === (int) $row['kind'] ) {
				$company[ (int) $row['document'] ] ??= (int) $row['who'];
			} else {
				$contact[ (int) $row['document'] ] ??= (int) $row['who'];
			}
		}

		// The company each of those contacts belongs to, where they belong to one.
		$employer = [];
		$asked    = array_values( array_unique( $contact ) );

		if ( [] !== $asked ) {
			$found = (array) $wpdb->get_results(
				$wpdb->prepare(
					'SELECT zbsol_objid_from AS contact, zbsol_objid_to AS company FROM %i WHERE zbsol_objtype_from = %d AND zbsol_objtype_to = %d AND zbsol_objid_from IN (' . implode( ',', array_fill( 0, count( $asked ), '%d' ) ) . ') ORDER BY zbsol_objid_to ASC',
					...[ $this->tables['links'], self::CONTACT, self::COMPANY, ...$asked ]
				),
				ARRAY_A
			);

			foreach ( $found as $row ) {
				$employer[ (int) $row['contact'] ] ??= (int) $row['company'];
			}
		}
		// phpcs:enable

		$clients = [];

		foreach ( $ids as $id ) {
			$clients[ $id ] = match ( true ) {
				isset( $company[ $id ] )                           => 'company:' . $company[ $id ],
				isset( $contact[ $id ], $employer[ $contact[ $id ] ] ) => 'company:' . $employer[ $contact[ $id ] ],
				isset( $contact[ $id ] )                           => 'contact:' . $contact[ $id ],
				default                                            => '',
			};
		}

		return $clients;
	}

	/* -----------------------------------------------------------------------
	 * Payments
	 * -------------------------------------------------------------------- */

	public function payments( string $after, int $limit ): Page {
		if ( ! $this->has( 'transactions' ) || ! $this->has( 'links' ) ) {
			return new Page( [], $after, true );
		}

		global $wpdb;

		$limit = max( 1, $limit );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$rows = (array) $wpdb->get_results(
			$wpdb->prepare(
				'SELECT t.*, MIN( l.zbsol_objid_to ) AS invoice FROM %i t JOIN %i l ON l.zbsol_objid_from = t.ID AND l.zbsol_objtype_from = %d AND l.zbsol_objtype_to = %d'
				. ' WHERE t.ID > %d GROUP BY t.ID ORDER BY t.ID ASC LIMIT %d',
				$this->tables['transactions'],
				$this->tables['links'],
				self::TRANSACTION,
				self::INVOICE,
				(int) $after,
				$limit
			),
			ARRAY_A
		);

		if ( [] === $rows ) {
			return new Page( [], $after, true );
		}

		$records = [];
		$skipped = [];

		foreach ( $rows as $row ) {
			$said   = static fn( string $key ): string => trim( (string) ( $row[ 'zbst_' . $key ] ?? '' ) );
			$status = $said( 'status' );
			$total  = $said( 'total' );

			if ( ! in_array( strtolower( $status ), self::MOVED, true ) ) {
				$skipped[] = [
					'source_id' => 'transaction:' . (int) $row['ID'],
					/* translators: %s: a transaction's status in Jetpack CRM, e.g. "Failed". */
					'reason'    => sprintf( __( 'A transaction marked "%s" in Jetpack CRM was not counted as money received.', 'polite-reminder' ), $status ),
					'code'      => Reason::NOT_COUNTED,
				];

				continue;
			}

			if ( ! Decimal::is_valid( $total ) || 0 === Decimal::to_minor( $total, 4 ) ) {
				continue;
			}

			$back   = in_array( strtolower( $said( 'type' ) ), self::BACK, true );
			$amount = Decimal::tidy( ltrim( $total, '-' ) );
			$when   = self::day( $said( 'date_paid' ) ) ?? self::day( $said( 'date_completed' ) ) ?? self::day( $said( 'date' ) );
			$title  = $said( 'title' );

			$records[] = new PaymentRecord(
				source_id: 'transaction:' . (int) $row['ID'],
				document_source_id: 'invoice:' . (int) $row['invoice'],
				// A refund and a credit note are money going back.
				amount: $back ? '-' . $amount : $amount,
				paid_on: $when,
				method: Values::method( $said( 'origin' ) . ' ' . $title ),
				reference: $said( 'ref' ),
				note: '' === $title ? null : $title,
			);
		}

		return new Page( $records, (string) end( $rows )['ID'], count( $rows ) < $limit, $skipped );
	}

	/* -----------------------------------------------------------------------
	 * Reading
	 * -------------------------------------------------------------------- */

	/** A document's currency, or Jetpack CRM's own where the document does not say. */
	private function currency_of( string $stored ): string {
		$stored = strtoupper( $stored );

		if ( 1 === preg_match( '/^[A-Z]{3}$/', $stored ) ) {
			return $stored;
		}

		if ( null === $this->currency ) {
			$this->currency = '';

			if ( $this->has( 'settings' ) ) {
				global $wpdb;

				// phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$kept = json_decode( (string) $wpdb->get_var( $wpdb->prepare( 'SELECT zbsset_val FROM %i WHERE zbsset_key = %s LIMIT 1', $this->tables['settings'], 'currency' ) ), true );
				$code = is_array( $kept ) ? strtoupper( trim( (string) ( $kept['strval'] ?? '' ) ) ) : '';

				$this->currency = 1 === preg_match( '/^[A-Z]{3}$/', $code ) ? $code : '';
			}
		}

		return $this->currency;
	}

	/**
	 * A day Jetpack CRM kept as a timestamp of its midnight, UTC, as Y-m-d.
	 * Nothing, 0 and -1 are all its ways of saying there is none.
	 */
	private static function day( string $stamp ): ?string {
		return ctype_digit( $stamp ) && (int) $stamp > 86400 ? gmdate( 'Y-m-d', (int) $stamp ) : null;
	}

	/** The moment a record was made, as the site's clock has it. */
	private static function stamp( string $stamp ): ?string {
		return ctype_digit( $stamp ) && (int) $stamp > 86400 ? (string) wp_date( 'Y-m-d H:i:s', (int) $stamp ) : null;
	}

	/** A percentage in ten-thousandths, as a decimal. */
	private static function scaled( int $scaled ): string {
		return Figures::places( $scaled, Totals::RATE_SCALE );
	}

	/** Whether one of its tables is there. */
	private function has( string $table ): bool {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return $this->exists[ $table ] ??= $this->tables[ $table ] === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $this->tables[ $table ] ) ) );
	}
}
