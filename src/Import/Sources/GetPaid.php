<?php
/**
 * GetPaid (the "invoicing" plugin) as a source: its invoices and customers,
 * and the payment each paid invoice stands for.
 *
 * @package PoliteReminder
 */

declare( strict_types=1 );

namespace PoliteReminder\Import\Sources;

use PoliteReminder\Domain\DocumentStatus;
use PoliteReminder\Domain\DocumentType;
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
 * Read straight from the database, with none of GetPaid's code. Written
 * against the plugin itself (2.8.66): invoices made through its own
 * functions, and what it stored looked at. Where it keeps things:
 *
 * - **An invoice is a post** (`wpi_invoice`) **and a row** in
 *   `getpaid_invoices`: its number, who it bills (the name and address as
 *   they were on the day), its currency, and five figures — subtotal,
 *   discount, tax, fees and total. Its status is the post's status.
 * - **Its lines are rows** in `getpaid_invoice_items`: a name, a
 *   description, a price and a quantity.
 * - **A customer is a row** in `getpaid_customers` (since 2.8), tied to a
 *   WordPress user. An invoice carries its customer's details too, so it
 *   brings its client with it where there is no such table.
 * - **There are no payments.** An invoice is paid or it is not — its
 *   status is `publish` — with the gateway, a transaction id and the day
 *   it was completed. A paid invoice is one payment here, for its total.
 * - **Quotes** are a paid add-on's (`wpi_quote`, in the same tables). They
 *   are read the same way, and that has not been run against the add-on.
 *
 * **What it does not keep is which line was taxed, or at what rate.** The
 * lines carry no tax; the invoice has one figure for all of it. So the rate
 * is worked back: the tax over what the taxed lines come to, where a line
 * is taxed unless the item it was made from is exempt (`_wpinv_vat_class`).
 * A rate that comes out a hair off one GetPaid is set to charge is taken
 * to be that one. The five figures are GetPaid's own, so what the lines
 * make here is checked against its total like any other source's.
 *
 * - Where its prices include tax, the lines hold the price with tax and
 *   the invoice's subtotal is without: told apart by the lines adding up
 *   to the subtotal and the tax together. The tax comes out of each price.
 * - A discount is one figure on the invoice: a line of its own, below
 *   nought. It is taxed if that is the reading that gives a rate GetPaid
 *   is set to charge.
 * - Fees are lines of their own, untaxed.
 *
 * The table names are arguments, which is how a copy is read.
 */
final class GetPaid implements Source {

	private const INVOICE = 'wpi_invoice';
	private const QUOTE   = 'wpi_quote';

	/** Post statuses that are not records. */
	private const NOT_RECORDS = [ 'trash', 'auto-draft', 'inherit' ];

	/** Statuses that mean the money arrived. */
	private const PAID = [ 'publish', 'wpi-renewal' ];

	/** @var array{posts: string, postmeta: string, users: string, invoices: string, items: string, customers: string} */
	private readonly array $tables;

	/** @var array<string, bool> */
	private array $exists = [];

	/** @var array{clients: int, estimates: int, invoices: int, payments: int}|null */
	private ?array $counted = null;

	/** @var list<int>|null Rates GetPaid is set to charge, in ten-thousandths of one per cent. */
	private ?array $known = null;

	/**
	 * @param array<string, string> $tables Names of tables to read in place of the site's own: posts, postmeta,
	 *                                      users, invoices, items, customers.
	 * @param list<string>|null     $rates  The rates GetPaid charges, in place of its settings.
	 */
	public function __construct( array $tables = [], private readonly ?array $rates = null ) {
		global $wpdb;

		$this->tables = array_merge(
			[
				'posts'     => $wpdb->posts,
				'postmeta'  => $wpdb->postmeta,
				'users'     => $wpdb->users,
				'invoices'  => $wpdb->prefix . 'getpaid_invoices',
				'items'     => $wpdb->prefix . 'getpaid_invoice_items',
				'customers' => $wpdb->prefix . 'getpaid_customers',
			],
			array_map( 'strval', $tables )
		);
	}

	public function key(): string {
		return 'getpaid';
	}

	public function label(): string {
		return 'GetPaid';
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

		// A site that never had GetPaid has none of its tables, and nothing to ask them.
		if ( ! $this->has( 'invoices' ) ) {
			$this->counted = $counts;

			return $counts;
		}

		global $wpdb;

		[ 'posts' => $posts, 'invoices' => $invoices ] = $this->tables;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- NOT_RECORDS spreads into the last three placeholders.
		$found = (array) $wpdb->get_results(
			$wpdb->prepare( 'SELECT p.post_type, p.post_status, COUNT(*) AS n FROM %i p JOIN %i i ON i.post_id = p.ID WHERE p.post_type IN (%s, %s) AND p.post_status NOT IN (%s, %s, %s) GROUP BY p.post_type, p.post_status', $posts, $invoices, self::INVOICE, self::QUOTE, ...self::NOT_RECORDS ),
			ARRAY_A
		);
		// phpcs:enable

		foreach ( $found as $row ) {
			$counts[ self::QUOTE === $row['post_type'] ? 'estimates' : 'invoices' ] += (int) $row['n'];

			if ( self::INVOICE === $row['post_type'] && in_array( $row['post_status'], self::PAID, true ) ) {
				$counts['payments'] += (int) $row['n'];
			}
		}

		if ( $counts['estimates'] + $counts['invoices'] > 0 && $this->has( 'customers' ) ) {
			$counts['clients'] = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $this->tables['customers'] ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		}

		$this->counted = $counts;

		return $counts;
	}

	/* -----------------------------------------------------------------------
	 * Clients
	 * -------------------------------------------------------------------- */

	public function clients( string $after, int $limit ): Page {
		if ( ! $this->has( 'invoices' ) || ! $this->has( 'customers' ) ) {
			return new Page();
		}

		global $wpdb;

		$limit = max( 1, $limit );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$rows = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE id > %d ORDER BY id ASC LIMIT %d', $this->tables['customers'], (int) $after, $limit ), ARRAY_A );

		if ( [] === $rows ) {
			return new Page( [], $after, true );
		}

		$records = [];

		foreach ( $rows as $row ) {
			$record = self::client( (string) $row['id'], $row, (string) ( $row['email'] ?? '' ), (int) ( $row['user_id'] ?? 0 ), (string) ( $row['date_created'] ?? '' ) );

			/**
			 * A customer read from GetPaid, before it is imported.
			 *
			 * @param ClientRecord         $record The client as read.
			 * @param array<string, mixed> $row    The customer's row.
			 */
			$record = apply_filters( 'polite_reminder_import_getpaid_client', $record, $row );

			if ( $record instanceof ClientRecord ) {
				$records[] = $record;
			}
		}

		return new Page( $records, (string) end( $rows )['id'], count( $rows ) < $limit );
	}

	/**
	 * A client from a customer's row, or from what an invoice says of who
	 * it bills: the two have the same columns.
	 *
	 * @param array<string, mixed> $row
	 */
	private static function client( string $id, array $row, string $email, int $user_id, string $created = '' ): ClientRecord {
		$said    = static fn( string $key ): string => trim( (string) ( $row[ $key ] ?? '' ) );
		$person  = trim( $said( 'first_name' ) . ' ' . $said( 'last_name' ) );
		$company = $said( 'company' );
		$email   = trim( $email );
		$phone   = $said( 'phone' );
		$tax     = $said( 'vat_number' );

		return new ClientRecord(
			source_id: $id,
			name: '' !== $company ? $company : ( '' !== $person ? $person : $email ),
			email: '' === $email ? null : $email,
			contact_name: '' !== $company && '' !== $person ? $person : null,
			phone: '' === $phone ? null : $phone,
			address: [
				'line1'    => $said( 'address' ),
				'city'     => $said( 'city' ),
				'region'   => $said( 'state' ),
				'postcode' => $said( 'zip' ),
				'country'  => Values::country( $said( 'country' ) ),
			],
			tax_number: '' === $tax ? null : $tax,
			created_at: '' === $created ? null : $created,
			// GetPaid's customer is somebody who can sign in to this site: kept as the person written to.
			people: $user_id > 0 || '' !== $email
				? [
					[
						'wp_user_id' => $user_id > 0 ? $user_id : null,
						'email'      => '' === $email ? null : $email,
						'name'       => '' === $person ? null : $person,
					],
				]
				: [],
		);
	}

	/* -----------------------------------------------------------------------
	 * Documents
	 * -------------------------------------------------------------------- */

	public function documents( string $kind, string $after, int $limit ): Page {
		$quote = Source::ESTIMATES === $kind;
		$rows  = $this->read( $quote ? self::QUOTE : self::INVOICE, $after, $limit );

		if ( [] === $rows ) {
			return new Page( [], $after, true );
		}

		global $wpdb;

		$ids = array_map( static fn( array $row ): int => (int) $row['ID'], $rows );

		$items = [];
		$meta  = [];
		$class = [];

		// phpcs:disable WordPress.DB.DirectDatabaseQuery
		foreach ( (array) $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE post_id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ') ORDER BY ID ASC', ...[ $this->tables['items'], ...$ids ] ), ARRAY_A ) as $item ) {
			$items[ (int) $item['post_id'] ][] = $item;
			$class[ (int) $item['item_id'] ]   = '';
		}

		foreach ( (array) $wpdb->get_results( $wpdb->prepare( 'SELECT post_id, meta_key, meta_value FROM %i WHERE post_id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ") AND meta_key IN ('_wpinv_taxes', '_wpinv_fees') ORDER BY meta_id ASC", ...[ $this->tables['postmeta'], ...$ids ] ), ARRAY_A ) as $entry ) {
			$meta[ (int) $entry['post_id'] ][ (string) $entry['meta_key'] ] ??= (string) $entry['meta_value'];
		}

		// Whether the item a line was made from is exempt: the one thing that says a line was not taxed.
		if ( [] !== $class ) {
			$item_ids = array_keys( $class );

			foreach ( (array) $wpdb->get_results( $wpdb->prepare( 'SELECT post_id, meta_value FROM %i WHERE post_id IN (' . implode( ',', array_fill( 0, count( $item_ids ), '%d' ) ) . ") AND meta_key = '_wpinv_vat_class'", ...[ $this->tables['postmeta'], ...$item_ids ] ), ARRAY_A ) as $entry ) {
				$class[ (int) $entry['post_id'] ] = (string) $entry['meta_value'];
			}
		}
		// phpcs:enable

		$records = [];
		$skipped = [];

		foreach ( $rows as $row ) {
			$id = (int) $row['ID'];

			if ( in_array( $row['post_status'], self::NOT_RECORDS, true ) ) {
				if ( 'trash' === $row['post_status'] ) {
					$skipped[] = [
						'source_id' => (string) $id,
						'reason'    => __( 'In the trash in GetPaid, so it was left there.', 'polite-reminder' ),
						'code'      => Reason::TRASH,
					];
				}

				continue;
			}

			$record = $this->document( $row, $items[ $id ] ?? [], $meta[ $id ] ?? [], $class, $quote );

			/**
			 * An invoice or quote read from GetPaid, before it is imported.
			 *
			 * @param DocumentRecord       $record The document as read.
			 * @param array<string, mixed> $row    Its post and its row in GetPaid's table, together.
			 */
			$record = apply_filters( 'polite_reminder_import_getpaid_document', $record, $row );

			if ( $record instanceof DocumentRecord ) {
				$records[] = $record;
			}
		}

		return new Page( $records, (string) end( $ids ), count( $rows ) < max( 1, $limit ), $skipped );
	}

	/**
	 * @param array<string, mixed>        $row   The post and its invoice row.
	 * @param list<array<string, mixed>>  $items Its lines.
	 * @param array<string, string>       $meta  `_wpinv_taxes` and `_wpinv_fees`, as stored.
	 * @param array<int, string>          $class Item id => its tax class.
	 */
	private function document( array $row, array $items, array $meta, array $class, bool $quote ): DocumentRecord {
		$said     = static fn( string $key ): string => trim( (string) ( $row[ $key ] ?? '' ) );
		$status   = self::status( $said( 'post_status' ), $quote );
		$customer = (int) $said( 'customer_id' );
		$author   = (int) $said( 'post_author' );
		$client   = $customer > 0 ? (string) $customer : ( $author > 0 ? 'user:' . $author : '' );
		$currency = strtoupper( $said( 'currency' ) );

		return new DocumentRecord(
			source_id: $said( 'ID' ),
			type: $quote ? DocumentType::ESTIMATE : DocumentType::INVOICE,
			status: $status['status'],
			client_source_id: $client,
			parent_source_id: (int) $said( 'post_parent' ) > 0 ? $said( 'post_parent' ) : '',
			number: '' !== $said( 'number' ) ? $said( 'number' ) : $said( 'post_title' ),
			currency: 1 === preg_match( '/^[A-Z]{3}$/', $currency ) ? $currency : '',
			issue_date: substr( $said( 'post_date' ), 0, 10 ),
			due_date: $quote || '' === $said( 'due_date' ) || str_starts_with( $said( 'due_date' ), '0000' ) ? null : substr( $said( 'due_date' ), 0, 10 ),
			valid_until: $quote && '' !== $said( 'due_date' ) && ! str_starts_with( $said( 'due_date' ), '0000' ) ? substr( $said( 'due_date' ), 0, 10 ) : null,
			notes: $said( 'post_excerpt' ),
			lines: $this->lines( $row, $items, $meta, $class ),
			expected_total: Decimal::is_valid( $said( 'total' ) ) ? Decimal::tidy( $said( 'total' ) ) : null,
			// Paid is what the payment makes it; settled too, in case what the lines make here is a penny from its total.
			settled: $status['paid'],
			created_at: $said( 'post_date' ),
			remark: $status['remark'],
			client: '' === $client ? null : self::client( $client, $row, $said( 'user_email' ), $author ),
		);
	}

	/**
	 * A document's status here, from the post's.
	 *
	 * @return array{status: string, paid: bool, remark: string}
	 */
	private static function status( string $status, bool $quote ): array {
		$is = static fn( string $stored, bool $paid = false, string $remark = '' ): array => [
			'status' => $stored,
			'paid'   => $paid,
			'remark' => $remark,
		];

		if ( 'draft' === $status || 'pending' === $status ) {
			return $is( DocumentStatus::DRAFT );
		}

		if ( $quote ) {
			return match ( true ) {
				str_contains( $status, 'accepted' )  => $is( DocumentStatus::ACCEPTED ),
				str_contains( $status, 'declined' )  => $is( DocumentStatus::DECLINED ),
				str_contains( $status, 'cancelled' ) => $is( DocumentStatus::ARCHIVED, false, __( 'Cancelled in GetPaid.', 'polite-reminder' ) ),
				default                              => $is( DocumentStatus::PENDING ),
			};
		}

		return match ( $status ) {
			'publish', 'wpi-renewal' => $is( DocumentStatus::PENDING, true ),
			'wpi-cancelled'          => $is( DocumentStatus::ARCHIVED, false, __( 'Cancelled in GetPaid.', 'polite-reminder' ) ),
			'wpi-failed'             => $is( DocumentStatus::ARCHIVED, false, __( 'Its payment failed in GetPaid.', 'polite-reminder' ) ),
			'wpi-refunded'           => $is( DocumentStatus::ARCHIVED, false, __( 'Paid and then refunded in GetPaid.', 'polite-reminder' ) ),
			// Pending, processing, on hold: issued, and not yet money.
			default                  => $is( DocumentStatus::PENDING ),
		};
	}

	/**
	 * A document's lines, as lines here. See the note at the head of the
	 * file: the rate is worked back from the invoice's one figure for tax.
	 *
	 * @param array<string, mixed>       $row
	 * @param list<array<string, mixed>> $items
	 * @param array<string, string>      $meta
	 * @param array<int, string>         $class
	 * @return LineRecord[]
	 */
	private function lines( array $row, array $items, array $meta, array $class ): array {
		$four     = static fn( mixed $figure ): int => Decimal::is_valid( trim( (string) $figure ) ) ? Decimal::to_minor( trim( (string) $figure ), 4 ) : 0;
		$subtotal = $four( $row['subtotal'] ?? '' );
		$discount = max( 0, $four( $row['discount'] ?? '' ) );
		$fees     = $four( $row['fees_total'] ?? '' );
		$tax      = empty( $row['disable_taxes'] ) ? max( 0, $four( $row['tax'] ?? '' ) ) : 0;

		// GetPaid never lets a discount take a total below nought: no more of it is taken off than there is to take.
		$discount = min( $discount, max( 0, $subtotal + $tax + $fees ) );

		// The tax to more places than the invoice's own column keeps, where the meta has it.
		$finer = 0.0;

		foreach ( self::unpack( $meta['_wpinv_taxes'] ?? '' ) as $kept ) {
			$finer += is_array( $kept ) && is_numeric( $kept['initial_tax'] ?? null ) ? (float) $kept['initial_tax'] : 0.0;
		}

		$tax = $tax > 0 && abs( $finer * 10000 - $tax ) < 100 ? (int) round( $finer * 10000 ) : $tax;

		$came_to = 0;
		$taxable = 0;

		foreach ( $items as $item ) {
			$line     = $four( $item['subtotal'] ?? '' );
			$came_to += $line;
			$taxable += '_exempt' === ( $class[ (int) ( $item['item_id'] ?? 0 ) ] ?? '' ) ? 0 : $line;
		}

		// Prices with the tax in them: the lines add up to the invoice's subtotal and its tax together.
		$inclusive = $tax > 0 && $came_to !== $subtotal && abs( $came_to - $subtotal - $tax ) <= 100;
		$base      = $inclusive ? $taxable - $tax : $taxable;

		// Two readings of a discount: untaxed, or taken off what is taxed. The one that gives a rate GetPaid charges is the one.
		$rate           = $this->charged( Figures::rate( $tax, $base ) );
		$taxed_discount = false;

		if ( $tax > 0 && $discount > 0 && null === $rate ) {
			$with = $this->charged( Figures::rate( $tax, $base - $discount ) );

			if ( null !== $with ) {
				$rate           = $with;
				$taxed_discount = true;
			}
		}

		// No rate GetPaid charges fits: the rate the figures give, to two places.
		$rate ??= intdiv( Figures::rate( $tax, $base ) + 50, 100 ) * 100;
		$rate   = $tax > 0 && $base > 0 ? $rate : 0;
		$lines  = [];

		foreach ( $items as $item ) {
			$name   = trim( (string) ( $item['item_name'] ?? '' ) );
			$more   = trim( (string) ( $item['item_description'] ?? '' ) );
			$price  = Decimal::is_valid( trim( (string) ( $item['item_price'] ?? '' ) ) ) ? Decimal::tidy( trim( (string) $item['item_price'] ) ) : '0';
			$taxed  = $rate > 0 && '_exempt' !== ( $class[ (int) ( $item['item_id'] ?? 0 ) ] ?? '' );
			$many   = Decimal::is_valid( trim( (string) ( $item['quantity'] ?? '' ) ) ) ? Decimal::tidy( trim( (string) $item['quantity'] ) ) : '1';

			$lines[] = new LineRecord(
				description: '' === $more ? esc_html( $name ) : ( '' === $name ? esc_html( $more ) : '<strong>' . esc_html( $name ) . '</strong><br>' . esc_html( $more ) ),
				quantity: '0' === $many ? '1' : $many,
				unit_rate: $taxed && $inclusive ? Figures::divided( $price, 1000000 + $rate ) : $price,
				tax_rate: $taxed ? Figures::places( $rate, 4 ) : '0',
			);
		}

		if ( $discount > 0 && [] !== $lines ) {
			$code = trim( (string) ( $row['discount_code'] ?? '' ) );

			$lines[] = new LineRecord(
				/* translators: %s: a discount code. */
				description: esc_html( '' === $code ? __( 'Discount', 'polite-reminder' ) : sprintf( __( 'Discount (%s)', 'polite-reminder' ), $code ) ),
				unit_rate: '-' . Figures::places( $discount, 4 ),
				tax_rate: $taxed_discount ? Figures::places( $rate, 4 ) : '0',
			);
		}

		// Fees by name where they were kept by name; else the one figure.
		$named = 0;

		foreach ( self::unpack( $meta['_wpinv_fees'] ?? '' ) as $fee ) {
			if ( ! is_array( $fee ) || ! is_numeric( $fee['initial_fee'] ?? null ) || 0.0 === (float) $fee['initial_fee'] ) {
				continue;
			}

			$amount = (int) round( (float) $fee['initial_fee'] * 10000 );
			$named += $amount;

			$lines[] = new LineRecord( description: esc_html( trim( (string) ( $fee['name'] ?? '' ) ) ?: __( 'Fee', 'polite-reminder' ) ), unit_rate: Figures::places( $amount, 4 ) );
		}

		if ( $fees !== $named && 0 !== $fees - $named ) {
			$lines[] = new LineRecord( description: esc_html__( 'Fees', 'polite-reminder' ), unit_rate: Figures::places( $fees - $named, 4 ) );
		}

		return $lines;
	}

	/**
	 * A rate worked back from figures, as the rate GetPaid is set to charge
	 * that it is a hair from; or null when it is near none.
	 */
	private function charged( int $rate ): ?int {
		if ( $rate <= 0 ) {
			return null;
		}

		if ( null === $this->known ) {
			$rates = $this->rates;

			if ( null === $rates ) {
				$settings = get_option( 'wpinv_settings', [] );
				$rates    = [ is_array( $settings ) ? ( $settings['tax_rate'] ?? '' ) : '' ];

				foreach ( (array) get_option( 'wpinv_tax_rates', [] ) as $kept ) {
					if ( is_array( $kept ) ) {
						$rates[] = $kept['rate'] ?? '';
						$rates[] = $kept['reduced_rate'] ?? '';
					}
				}
			}

			$this->known = [];

			foreach ( $rates as $kept ) {
				if ( is_numeric( $kept ) && (float) $kept > 0 ) {
					$this->known[] = (int) round( (float) $kept * 10000 );
				}
			}

			$this->known = array_values( array_unique( $this->known ) );
		}

		foreach ( $this->known as $known ) {
			// Within fifteen hundredths of one per cent: what rounding a small invoice's tax to the penny can do.
			if ( abs( $known - $rate ) <= 1500 ) {
				return $known;
			}
		}

		return null;
	}

	/* -----------------------------------------------------------------------
	 * Payments
	 * -------------------------------------------------------------------- */

	/** A paid invoice is its own payment: GetPaid keeps no other record of one. */
	public function payments( string $after, int $limit ): Page {
		$rows = $this->read( self::INVOICE, $after, $limit );

		if ( [] === $rows ) {
			return new Page( [], $after, true );
		}

		$records = [];

		foreach ( $rows as $row ) {
			$total = trim( (string) ( $row['total'] ?? '' ) );

			if ( ! in_array( $row['post_status'], self::PAID, true ) || ! Decimal::is_valid( $total ) || Decimal::to_minor( $total, 4 ) <= 0 ) {
				continue;
			}

			$gateway = trim( (string) ( $row['gateway'] ?? '' ) );
			$when    = trim( (string) ( $row['completed_date'] ?? '' ) );

			$records[] = new PaymentRecord(
				source_id: 'paid:' . $row['ID'],
				document_source_id: (string) $row['ID'],
				amount: Decimal::tidy( $total ),
				paid_on: '' === $when || str_starts_with( $when, '0000' ) ? substr( (string) $row['post_date'], 0, 10 ) : substr( $when, 0, 10 ),
				method: Values::method( str_replace( '_', ' ', $gateway ) ),
				reference: trim( (string) ( $row['transaction_id'] ?? '' ) ),
				note: '' === $gateway || 'none' === $gateway ? null : $gateway,
			);
		}

		return new Page( $records, (string) end( $rows )['ID'], count( $rows ) < max( 1, $limit ) );
	}

	/* -----------------------------------------------------------------------
	 * Reading
	 * -------------------------------------------------------------------- */

	/**
	 * A page of posts of one type, each with its row in GetPaid's table and its owner's email.
	 *
	 * @return list<array<string, mixed>>
	 */
	private function read( string $type, string $after, int $limit ): array {
		if ( ! $this->has( 'invoices' ) ) {
			return [];
		}

		global $wpdb;

		[ 'posts' => $posts, 'invoices' => $invoices, 'users' => $users ] = $this->tables;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return (array) $wpdb->get_results(
			$wpdb->prepare(
				'SELECT i.*, p.ID, p.post_status, p.post_date, p.post_title, p.post_excerpt, p.post_author, p.post_parent, u.user_email FROM %i p JOIN %i i ON i.post_id = p.ID LEFT JOIN %i u ON u.ID = p.post_author WHERE p.post_type = %s AND p.ID > %d ORDER BY p.ID ASC LIMIT %d',
				$posts,
				$invoices,
				$users,
				$type,
				(int) $after,
				max( 1, $limit )
			),
			ARRAY_A
		);
	}

	/** Whether one of GetPaid's tables is there: on most sites none is. */
	private function has( string $table ): bool {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return $this->exists[ $table ] ??= $this->tables[ $table ] === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $this->tables[ $table ] ) ) );
	}

	/**
	 * A stored array, or nothing. Never an object.
	 *
	 * @return array<int|string, mixed>
	 */
	private static function unpack( string $stored ): array {
		if ( '' === $stored || ! is_serialized( $stored ) ) {
			return [];
		}

		$value = @unserialize( $stored, [ 'allowed_classes' => false ] ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize

		return is_array( $value ) ? $value : [];
	}
}
