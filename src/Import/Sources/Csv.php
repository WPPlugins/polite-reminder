<?php
/**
 * CSV files as a source: clients, estimates, invoices and payments exported
 * from anything that can export them.
 *
 * @package PoliteReminder
 */

declare( strict_types=1 );

namespace PoliteReminder\Import\Sources;

use PoliteReminder\Domain\DocumentType;
use PoliteReminder\Import\ClientRecord;
use PoliteReminder\Import\Csv\Fields;
use PoliteReminder\Import\Csv\Staged;
use PoliteReminder\Import\Csv\Values;
use PoliteReminder\Import\DocumentRecord;
use PoliteReminder\Import\Figures;
use PoliteReminder\Import\LineRecord;
use PoliteReminder\Import\Page;
use PoliteReminder\Import\PaymentRecord;
use PoliteReminder\Import\Reason;
use PoliteReminder\Import\Source;
use PoliteReminder\Support\Decimal;
use PoliteReminder\Support\Words;

defined( 'ABSPATH' ) || exit;

/**
 * For every program there is no reader for. Up to four files (Csv\Staged),
 * each with its columns matched to fields (Csv\Fields); this turns their
 * rows into the importer's records.
 *
 * What ties the files together is what is written in them, since nothing
 * else is shared between one program's exports:
 *
 * - **A client is known by its name**, lower-cased and closed up. A file of
 *   invoices names its client on every row, and that name is all that says
 *   which row of the clients file it means. Two clients with one name
 *   become one.
 * - **A document is known by its number**, with its kind in front: an
 *   estimate and an invoice can share a number.
 * - **A document carries its client with it** (DocumentRecord::$client),
 *   from the columns about the client on its own rows, so a file of
 *   invoices imports without a file of clients beside it.
 *
 * **A document is the rows that follow one another with the same number**,
 * a row a line — the layout Xero and QuickBooks export, and this plugin's
 * own Export. A row with no number belongs to the document above it. A
 * file with a row a document and no line columns gives each one line, for
 * its total.
 *
 * Payments come from a file of payments. Where there is none, an invoice's
 * "Amount paid" column is one payment for that invoice; with a file of
 * payments the column is ignored, or everything would be counted twice.
 */
final class Csv implements Source {

	private readonly Staged $staged;

	/** @var array{clients: int, estimates: int, invoices: int, payments: int}|null */
	private ?array $counted = null;

	public function __construct( ?Staged $staged = null ) {
		$this->staged = $staged ?? new Staged();
	}

	public function key(): string {
		return 'csv';
	}

	public function label(): string {
		return __( 'CSV files', 'polite-reminder' );
	}

	public function available(): bool {
		return [] !== $this->staged->all();
	}

	public function counts(): array {
		if ( null !== $this->counted ) {
			return $this->counted;
		}

		$counts = [
			'clients'   => (int) ( $this->staged->get( Fields::CLIENTS )['rows'] ?? 0 ),
			'estimates' => 0,
			'invoices'  => 0,
			'payments'  => (int) ( $this->staged->get( Fields::PAYMENTS )['rows'] ?? 0 ),
		];

		foreach ( [ Fields::ESTIMATES, Fields::INVOICES ] as $kind ) {
			$after = '';

			do {
				$page             = $this->documents( $kind, $after, 500 );
				$after            = $page->after;
				$counts[ $kind ] += count( $page->records );
			} while ( ! $page->done );
		}

		if ( null === $this->staged->get( Fields::PAYMENTS ) ) {
			$after = '';

			do {
				$page                = $this->payments( $after, 500 );
				$after               = $page->after;
				$counts['payments'] += count( $page->records );
			} while ( ! $page->done );
		}

		$this->counted = $counts;

		return $counts;
	}

	/* -----------------------------------------------------------------------
	 * Clients
	 * -------------------------------------------------------------------- */

	public function clients( string $after, int $limit ): Page {
		$entry = $this->staged->get( Fields::CLIENTS );
		$file  = $this->staged->file( Fields::CLIENTS );

		if ( null === $entry || null === $file ) {
			return new Page();
		}

		$records = [];
		$skipped = [];
		$next    = $after;
		$done    = true;

		foreach ( $file->read( $after ) as $row ) {
			if ( count( $records ) + count( $skipped ) >= $limit ) {
				$done = false;

				break;
			}

			$next   = $row['next'];
			$client = self::client( $row['cells'], $entry['map'], '' );

			if ( null === $client ) {
				$skipped[] = [
					/* translators: %d: a row's number in a file. */
					'source_id' => sprintf( __( 'Row %d', 'polite-reminder' ), $row['row'] ),
					'reason'    => __( 'It has no name.', 'polite-reminder' ),
					'code'      => Reason::LEFT_OUT,
				];

				continue;
			}

			$records[] = $client;
		}

		return new Page( $records, $next, $done, $skipped );
	}

	/**
	 * A client from a row's cells: the clients file's own (no prefix), or
	 * the columns about the client on a document's row.
	 *
	 * @param list<string>       $cells
	 * @param array<string, int> $map
	 */
	private static function client( array $cells, array $map, string $prefix ): ?ClientRecord {
		$cell   = static fn( string $field ): string => trim( $cells[ $map[ $prefix . $field ] ?? -1 ] ?? '' );
		$name   = $cell( 'name' );
		// A person in two columns is one name. It is the contact's, and the client's where the row names nobody else: somebody with no business.
		$person = trim( $cell( 'first_name' ) . ' ' . $cell( 'last_name' ) );

		if ( '' === $name ) {
			$name = $person;
		}

		if ( '' === $name ) {
			return null;
		}

		$email   = $cell( 'email' );
		$contact = '' !== $cell( 'contact_name' ) ? $cell( 'contact_name' ) : ( $person === $name ? '' : $person );

		return new ClientRecord(
			source_id: self::known_as( $name ),
			name: $name,
			email: '' === $email ? null : $email,
			contact_name: $contact,
			phone: $cell( 'phone' ),
			website: $cell( 'website' ),
			address: [
				'line1'    => $cell( 'line1' ),
				'line2'    => $cell( 'line2' ),
				'city'     => $cell( 'city' ),
				'region'   => $cell( 'region' ),
				'postcode' => $cell( 'postcode' ),
				'country'  => Values::country( $cell( 'country' ) ),
			],
			tax_number: $cell( 'tax_number' ),
		);
	}

	/** What a client is known by across the files: its name, lower case, with the space closed up. */
	private static function known_as( string $name ): string {
		return mb_substr( (string) preg_replace( '/\s+/u', ' ', mb_strtolower( trim( $name ) ) ), 0, 100 );
	}

	/* -----------------------------------------------------------------------
	 * Documents
	 * -------------------------------------------------------------------- */

	public function documents( string $kind, string $after, int $limit ): Page {
		$entry = $this->staged->get( $kind );
		$file  = $this->staged->file( $kind );

		if ( null === $entry || null === $file || ! isset( $entry['map']['number'] ) ) {
			return new Page();
		}

		$column  = $entry['map']['number'];
		$records = [];
		$skipped = [];
		$rows    = [];
		$number  = '';
		$next    = $after;
		$done    = true;

		foreach ( $file->read( $after ) as $row ) {
			$here = trim( $row['cells'][ $column ] ?? '' );

			// A new number ends the document above it.
			if ( '' !== $here && $here !== $number && [] !== $rows ) {
				$records[] = $this->document( $kind, $number, $rows, $entry );
				$rows      = [];

				if ( count( $records ) >= $limit ) {
					// The next read starts at this row, which begins a document.
					$next = $row['at'];
					$done = false;

					break;
				}
			}

			$next = $row['next'];

			if ( '' === $here && [] === $rows ) {
				$skipped[] = [
					/* translators: %d: a row's number in a file. */
					'source_id' => sprintf( __( 'Row %d', 'polite-reminder' ), $row['row'] ),
					'reason'    => __( 'It has no number, and no document above it to belong to.', 'polite-reminder' ),
					'code'      => Reason::LEFT_OUT,
				];

				continue;
			}

			$number = '' === $here ? $number : $here;
			$rows[] = $row['cells'];
		}

		if ( $done && [] !== $rows ) {
			$records[] = $this->document( $kind, $number, $rows, $entry );
		}

		return new Page( $records, $next, $done, $skipped );
	}

	/**
	 * One document from its rows.
	 *
	 * @param list<list<string>>                               $rows
	 * @param array{map: array<string, int>, dates: string} $entry
	 */
	private function document( string $kind, string $number, array $rows, array $entry ): DocumentRecord {
		$map  = $entry['map'];
		$type = Fields::ESTIMATES === $kind ? DocumentType::ESTIMATE : DocumentType::INVOICE;

		// What is said once a document is on its first row, and on a later one where the first is empty.
		$said = static function ( string $field ) use ( $rows, $map ): string {
			foreach ( $rows as $cells ) {
				$cell = trim( $cells[ $map[ $field ] ?? -1 ] ?? '' );

				if ( '' !== $cell ) {
					return $cell;
				}
			}

			return '';
		};

		$status   = Values::status( $said( 'status' ), $type );
		$client   = self::client( $rows[0], $map, 'client_' );
		$total    = Values::amount( $said( 'total' ) );
		$currency = strtoupper( $said( 'currency' ) );
		$lines    = [];

		foreach ( $rows as $cells ) {
			$line = self::line( $cells, $map );

			if ( null !== $line ) {
				$lines[] = $line;
			}
		}

		/*
		 * What it cost to send, where the file keeps that as a figure on
		 * the document: a line of its own, after the others. Untaxed — the
		 * file does not say — so a document whose shipping was taxed comes
		 * out short of its total by that tax, and is reported. Not where
		 * there are no lines: the one line made below is the total, and the
		 * total already has it.
		 */
		$shipping = Values::amount( $said( 'shipping' ) );

		if ( [] !== $lines && '' !== $shipping && Decimal::to_minor( $shipping, 4 ) > 0 ) {
			$lines[] = new LineRecord( description: __( 'Shipping', 'polite-reminder' ), unit_rate: $shipping );
		}

		// A row a document, with a total and no lines: one line, for the total.
		if ( [] === $lines && '' !== $total ) {
			$lines[] = new LineRecord(
				description: '' !== $said( 'subject' )
					? $said( 'subject' )
					: trim( ( Fields::ESTIMATES === $kind ? Words::singular() : Words::invoice() ) . ' ' . $number ),
				unit_rate: $total,
			);
		}

		return new DocumentRecord(
			source_id: self::numbered( $kind, $number ),
			type: $type,
			status: $status['status'],
			client_source_id: null === $client ? '' : $client->source_id,
			number: $number,
			currency: 1 === preg_match( '/^[A-Z]{3}$/', $currency ) ? $currency : '',
			issue_date: Values::date( $said( 'issue_date' ), $entry['dates'] ),
			due_date: Values::date( $said( 'due_date' ), $entry['dates'] ),
			valid_until: Values::date( $said( 'valid_until' ), $entry['dates'] ),
			reference: $said( 'reference' ),
			subject: $said( 'subject' ),
			notes: $said( 'notes' ),
			terms: $said( 'terms' ),
			lines: $lines,
			expected_total: '' === $total ? null : $total,
			settled: $status['settled'],
			remark: $status['remark'],
			client: $client,
		);
	}

	/** A document's id among everything imported from files: an estimate and an invoice can share a number. */
	private static function numbered( string $kind, string $number ): string {
		return ( Fields::ESTIMATES === $kind ? 'estimate' : 'invoice' ) . ':' . mb_substr( $number, 0, 80 );
	}

	/**
	 * A row's line, or null when the row has none: a file may put a
	 * document's details on a row of their own.
	 *
	 * @param list<string>       $cells
	 * @param array<string, int> $map
	 */
	private static function line( array $cells, array $map ): ?LineRecord {
		$cell        = static fn( string $field ): string => trim( $cells[ $map[ $field ] ?? -1 ] ?? '' );
		$item        = $cell( 'item_name' );
		$description = $cell( 'description' );
		$rate        = Values::amount( $cell( 'unit_rate' ) );
		$amount      = Values::amount( $cell( 'line_amount' ) );

		// What is sold and what is said of it, as one line: the name in bold over the rest. Either alone is the line.
		if ( '' !== $item ) {
			$description = '' === $description || $description === $item ? $item : '<strong>' . esc_html( $item ) . '</strong><br>' . esc_html( $description );
		}

		if ( '' === $description && '' === $rate && '' === $amount ) {
			return null;
		}

		$quantity = Values::amount( $cell( 'quantity' ) );
		$quantity = '' === $quantity ? '1' : $quantity;

		// No price a unit, only what the line came to: the price is that divided by how many.
		if ( '' === $rate && '' !== $amount ) {
			$rate = self::each( $amount, $quantity );
		}

		$discount = Values::amount( $cell( 'discount_percent' ) );
		$discount = '' === $discount || str_starts_with( $discount, '-' ) ? '0' : $discount;
		$tax      = Values::amount( $cell( 'tax_rate' ) );
		$name     = $cell( 'tax_name' );

		/*
		 * No rate in the file. It may be in the tax's name ("20% (VAT on
		 * Income)", as Xero names its rates), or the file may give the tax
		 * on the line in money, and the rate is what makes that of the line.
		 */
		if ( '' === $tax && 1 === preg_match( '/(\d+(?:\.\d+)?)\s*%/', $name, $said ) ) {
			$tax = $said[1];
		}

		if ( '' === $tax ) {
			$tax = self::rate_from( Values::amount( $cell( 'tax_amount' ) ), $quantity, '' === $rate ? '0' : $rate, $discount );
		}

		return new LineRecord(
			description: $description,
			quantity: $quantity,
			unit_rate: '' === $rate ? '0' : $rate,
			discount_percent: $discount,
			tax_rate: '' === $tax || str_starts_with( $tax, '-' ) ? '0' : $tax,
			tax_name: '' === $name ? null : $name,
		);
	}

	/**
	 * The rate that makes a tax of a line: the tax over what the line comes
	 * to after its discount. Money is kept to the penny, so the rate comes
	 * out a hair off the one that was charged; one within two hundredths of
	 * an eighth of a per cent is taken to be that eighth, which every rate
	 * anybody charges is.
	 */
	private static function rate_from( string $tax, string $quantity, string $rate, string $discount ): string {
		if ( '' === $tax || str_starts_with( $tax, '-' ) ) {
			return '';
		}

		$net = Decimal::to_minor( Decimal::multiply( $quantity, $rate ), 4 );
		$net = $net - intdiv( $net * Decimal::to_minor( $discount, 4 ), 1000000 );

		if ( $net <= 0 ) {
			return '';
		}

		$scaled  = Figures::rate( Decimal::to_minor( $tax, 4 ), $net );
		$eighth  = 1250;
		$nearest = intdiv( $scaled + intdiv( $eighth, 2 ), $eighth ) * $eighth;

		return Figures::places( abs( $scaled - $nearest ) <= 200 ? $nearest : $scaled, 4 );
	}

	/**
	 * An amount divided by a quantity, to six places, in whole numbers:
	 * there is no division in Decimal, and a float is how a penny is lost.
	 */
	private static function each( string $amount, string $quantity ): string {
		$many = Decimal::to_minor( $quantity, 4 );

		if ( $many <= 0 || 10000 === $many ) {
			return $amount;
		}

		$each = intdiv( Decimal::to_minor( $amount, 6 ) * 10000, $many );
		$sign = $each < 0 ? '-' : '';
		$each = (string) abs( $each );
		$each = str_pad( $each, 7, '0', STR_PAD_LEFT );

		return $sign . Decimal::tidy( substr( $each, 0, -6 ) . '.' . substr( $each, -6 ) );
	}

	/* -----------------------------------------------------------------------
	 * Payments
	 * -------------------------------------------------------------------- */

	public function payments( string $after, int $limit ): Page {
		return null === $this->staged->get( Fields::PAYMENTS ) ? $this->paid( $after, $limit ) : $this->paid_from_file( $after, $limit );
	}

	/** The file of payments: a row a payment. */
	private function paid_from_file( string $after, int $limit ): Page {
		$entry = $this->staged->get( Fields::PAYMENTS );
		$file  = $this->staged->file( Fields::PAYMENTS );

		if ( null === $entry || null === $file ) {
			return new Page();
		}

		$map     = $entry['map'];
		$records = [];
		$skipped = [];
		$next    = $after;
		$done    = true;

		/*
		 * A payment is known by what it is — invoice, amount, day,
		 * reference — and by how many alike came before it in the file, so
		 * two payments of one amount on one day are still two. It was known
		 * by its row number, and a newer export (newest first, or sorted
		 * another way) put every old payment on another row: importing it
		 * again paid every invoice twice (review A13, 26 Nov 2026). Those
		 * before this page are counted again from the top.
		 */
		$seen = [];
		$key  = static function ( array $row ) use ( $map, $entry ): string {
			$cell = static fn( string $field ): string => trim( $row['cells'][ $map[ $field ] ?? -1 ] ?? '' );

			return implode( '|', [ $cell( 'invoice' ), Values::amount( $cell( 'amount' ) ), (string) Values::date( $cell( 'date' ), $entry['dates'] ), $cell( 'reference' ) ] );
		};

		if ( '' !== $after ) {
			foreach ( $file->read( '' ) as $row ) {
				$alike          = $key( $row );
				$seen[ $alike ] = ( $seen[ $alike ] ?? 0 ) + 1;

				if ( $row['next'] === $after ) {
					break;
				}
			}
		}

		foreach ( $file->read( $after ) as $row ) {
			if ( count( $records ) + count( $skipped ) >= $limit ) {
				$done = false;

				break;
			}

			$next    = $row['next'];
			$cell    = static fn( string $field ): string => trim( $row['cells'][ $map[ $field ] ?? -1 ] ?? '' );
			$invoice = $cell( 'invoice' );
			$amount  = Values::amount( $cell( 'amount' ) );
			$alike   = $key( $row );

			$seen[ $alike ] = ( $seen[ $alike ] ?? 0 ) + 1;
			/* translators: %d: a row's number in a file. */
			$where = sprintf( __( 'Row %d', 'polite-reminder' ), $row['row'] );

			if ( '' === $invoice || '' === $amount ) {
				$skipped[] = [
					'source_id' => $where,
					'reason'    => '' === $invoice ? __( 'It does not say which invoice it paid.', 'polite-reminder' ) : __( 'Its amount could not be read.', 'polite-reminder' ),
					'code'      => '' === $invoice ? Reason::LEFT_OUT : Reason::UNREADABLE,
				];

				continue;
			}

			$records[] = new PaymentRecord(
				source_id: mb_substr( md5( $alike ) . '#' . $seen[ $alike ], 0, 100 ),
				document_source_id: self::numbered( Fields::INVOICES, $invoice ),
				amount: $amount,
				paid_on: Values::date( $cell( 'date' ), $entry['dates'] ),
				method: Values::method( $cell( 'method' ) ),
				reference: $cell( 'reference' ),
				note: '' === $cell( 'note' ) ? null : $cell( 'note' ),
			);
		}

		return new Page( $records, $next, $done, $skipped );
	}

	/**
	 * No file of payments: what each invoice says was paid, as one payment.
	 *
	 * Read from the first row of each invoice. The place carries the number
	 * of the invoice the last read ended in, so one whose rows run over two
	 * reads is not counted in both.
	 */
	private function paid( string $after, int $limit ): Page {
		$entry = $this->staged->get( Fields::INVOICES );
		$file  = $this->staged->file( Fields::INVOICES );

		if ( null === $entry || null === $file || ! isset( $entry['map']['number'], $entry['map']['amount_paid'] ) ) {
			return new Page();
		}

		[ $place, $last ] = array_pad( explode( '#', $after, 2 ), 2, '' );

		$last    = (string) base64_decode( $last, true );
		$records = [];
		$read    = 0;
		$next    = $place;
		$done    = true;

		foreach ( $file->read( $place ) as $row ) {
			if ( $read >= $limit ) {
				$done = false;

				break;
			}

			++$read;

			$next   = $row['next'];
			$number = trim( $row['cells'][ $entry['map']['number'] ] ?? '' );

			if ( '' === $number || $number === $last ) {
				continue;
			}

			$last   = $number;
			$amount = Values::amount( $row['cells'][ $entry['map']['amount_paid'] ] ?? '' );

			if ( '' === $amount || 1 !== preg_match( '/[1-9]/', $amount ) || str_starts_with( $amount, '-' ) ) {
				continue;
			}

			$records[] = new PaymentRecord(
				source_id: 'paid:' . mb_substr( $number, 0, 80 ),
				document_source_id: self::numbered( Fields::INVOICES, $number ),
				amount: $amount,
				note: __( 'The amount the imported file gave as paid.', 'polite-reminder' ),
			);
		}

		return new Page( $records, $next . '#' . base64_encode( $last ), $done ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- a number that may hold any character, carried in a cursor.
	}
}
