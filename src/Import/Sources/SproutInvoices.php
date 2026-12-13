<?php
/**
 * Sprout Invoices, read from this site's own database.
 *
 * Sprout keeps everything as posts — sa_client, sa_estimate, sa_invoice,
 * sa_payment — with the detail in post meta, so this reads those two tables
 * directly and needs neither Sprout's code nor Sprout to be active: a site
 * whose licence lapsed, or which has already switched it off, still has its
 * history. Which tables is a constructor argument so a copy of the data
 * (a rehearsal, a test) can be read the same way as the real thing.
 *
 * How Sprout adds a document up, and so how its fields are translated:
 *
 * - A line is rate × quantity, less a percentage Sprout calls the line's
 *   "tax" and shows as "%": a discount, whatever the name.
 * - `_doc_tax` and `_doc_tax2` are percentages of the whole subtotal. Here
 *   tax is a line's own, so every line carries the two added together.
 * - `_doc_discount` is a percentage off the subtotal and its tax. Taken off
 *   each line instead, which comes to the same money.
 * - `_doc_shipping` and `_fees` (a card surcharge, say) are added on top,
 *   untaxed: each becomes a line of its own.
 *
 * The total worked out here from those lines is checked by the Importer
 * against the one Sprout stored in `_total`.
 *
 * @package PoliteReminder
 */

declare( strict_types=1 );

namespace PoliteReminder\Import\Sources;

use PoliteReminder\Domain\DocumentStatus;
use PoliteReminder\Domain\DocumentType;
use PoliteReminder\Domain\Payment;
use PoliteReminder\Domain\Totals;
use PoliteReminder\Import\Figures;
use PoliteReminder\Import\ClientRecord;
use PoliteReminder\Import\DocumentRecord;
use PoliteReminder\Import\LineRecord;
use PoliteReminder\Import\Page;
use PoliteReminder\Import\PaymentRecord;
use PoliteReminder\Import\Reason;
use PoliteReminder\Import\Source;
use PoliteReminder\Support\Decimal;

defined( 'ABSPATH' ) || exit;

final class SproutInvoices implements Source {

	private const CLIENT   = 'sa_client';
	private const ESTIMATE = 'sa_estimate';
	private const INVOICE  = 'sa_invoice';
	private const PAYMENT  = 'sa_payment';

	/** Posts that are not records: binned, or WordPress's own scaffolding. */
	private const NOT_RECORDS = [ 'trash', 'auto-draft', 'inherit' ];

	private const CLIENT_META   = [ '_address', '_phone', '_website', '_associated_users' ];
	private const DOCUMENT_META = [
		'_client_id',
		'_doc_currency',
		'_doc_discount',
		'_doc_line_items',
		'_doc_po_number',
		'_doc_shipping',
		'_doc_tax',
		'_doc_tax2',
		'_doc_terms',
		'_due_date',
		'_estimate_id',
		'_estimate_notes',
		'_expiration_date',
		'_fees',
		'_invoice_id',
		'_invoice_notes',
		'_total',
	];
	private const PAYMENT_META  = [ '_amount', '_payment_data', '_payment_invoice', '_payment_method', '_trans_id' ];

	private readonly string $posts;
	private readonly string $postmeta;
	private readonly ?string $users;

	/**
	 * @param string|null $posts    The posts table; this site's when null.
	 * @param string|null $postmeta The post meta table; this site's when null.
	 * @param string|null $users    The users table; this site's when null, '' for a copy that has none.
	 */
	public function __construct( ?string $posts = null, ?string $postmeta = null, ?string $users = null ) {
		global $wpdb;

		$this->posts    = $posts ?? $wpdb->posts;
		$this->postmeta = $postmeta ?? $wpdb->postmeta;
		$this->users    = '' === $users ? null : ( $users ?? $wpdb->users );
	}

	public function key(): string {
		return 'sprout';
	}

	public function label(): string {
		return 'Sprout Invoices';
	}

	public function available(): bool {
		$counts = $this->counts();

		return $counts['clients'] + $counts['estimates'] + $counts['invoices'] > 0;
	}

	public function counts(): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results(
			$wpdb->prepare( // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- NOT_RECORDS spreads into the last three placeholders.
				'SELECT post_type, COUNT(*) AS n FROM %i WHERE post_type IN (%s, %s, %s, %s) AND post_status NOT IN (%s, %s, %s) GROUP BY post_type',
				$this->posts,
				self::CLIENT,
				self::ESTIMATE,
				self::INVOICE,
				self::PAYMENT,
				...self::NOT_RECORDS
			),
			ARRAY_A
		);

		$found = [];

		foreach ( (array) $rows as $row ) {
			$found[ (string) $row['post_type'] ] = (int) $row['n'];
		}

		return [
			'clients'   => $found[ self::CLIENT ] ?? 0,
			'estimates' => $found[ self::ESTIMATE ] ?? 0,
			'invoices'  => $found[ self::INVOICE ] ?? 0,
			'payments'  => $found[ self::PAYMENT ] ?? 0,
		];
	}

	/* -----------------------------------------------------------------------
	 * Clients
	 * -------------------------------------------------------------------- */

	public function clients( string $after, int $limit ): Page {
		[ $rows, $next, $done ] = $this->read( self::CLIENT, self::CLIENT_META, $after, $limit );

		$user_ids = [];

		foreach ( $rows as $row ) {
			foreach ( $row['meta']['_associated_users'] ?? [] as $id ) {
				$user_ids[] = (int) $id;
			}
		}

		$users   = $this->users_named( $user_ids );
		$records = [];
		$skipped = [];

		foreach ( $rows as $row ) {
			if ( in_array( $row['status'], self::NOT_RECORDS, true ) ) {
				continue;
			}

			$address = self::unpack( self::first( $row, '_address' ) );
			$people  = [];

			foreach ( $row['meta']['_associated_users'] ?? [] as $id ) {
				$id = (int) $id;

				if ( $id <= 0 ) {
					continue;
				}

				// A copy with no users table still links the account, in case it is the same site's.
				$people[] = [
					'wp_user_id' => null === $this->users || isset( $users[ $id ] ) ? $id : null,
					'email'      => $users[ $id ]['email'] ?? null,
					'name'       => $users[ $id ]['name'] ?? null,
				];
			}

			$people = array_values( array_filter( $people, static fn( array $person ): bool => null !== $person['wp_user_id'] || null !== $person['email'] ) );

			$record = new ClientRecord(
				source_id: (string) $row['id'],
				name: html_entity_decode( $row['title'], ENT_QUOTES, 'UTF-8' ),
				email: $people[0]['email'] ?? null,
				contact_name: $people[0]['name'] ?? null,
				phone: self::text( self::first( $row, '_phone' ) ),
				website: self::text( self::first( $row, '_website' ) ),
				address: [
					'line1'    => self::text( $address['street'] ?? null ),
					'line2'    => null,
					'city'     => self::text( $address['city'] ?? null ),
					'region'   => self::text( $address['zone'] ?? null ),
					'postcode' => self::text( $address['postal_code'] ?? null ),
					'country'  => self::text( $address['country'] ?? null ),
				],
				created_at: $row['date'],
				people: $people,
			);

			/**
			 * A client read from Sprout Invoices, before it is imported.
			 *
			 * For a site that kept more about a client than Sprout does — a
			 * tax number in a field of its own, say.
			 *
			 * @param ClientRecord                $record The client as read.
			 * @param array<string, list<string>> $meta   The post's meta, every value of every key read.
			 * @param int                         $id     The post id.
			 */
			$record = apply_filters( 'polite_reminder_import_sprout_client', $record, $row['meta'], $row['id'] );

			if ( $record instanceof ClientRecord ) {
				$records[] = $record;
			}
		}

		return new Page( $records, $next, $done, $skipped );
	}

	/**
	 * @param int[] $ids
	 * @return array<int, array{email: string, name: string}>
	 */
	private function users_named( array $ids ): array {
		global $wpdb;

		$ids = array_values( array_unique( array_filter( $ids, static fn( int $id ): bool => $id > 0 ) ) );

		if ( null === $this->users || [] === $ids ) {
			return [];
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT ID, user_email, display_name FROM %i WHERE ID IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')', ...[ $this->users, ...$ids ] ), ARRAY_A );
		$out  = [];

		foreach ( (array) $rows as $row ) {
			$out[ (int) $row['ID'] ] = [
				'email' => (string) $row['user_email'],
				'name'  => (string) $row['display_name'],
			];
		}

		return $out;
	}

	/* -----------------------------------------------------------------------
	 * Estimates and invoices
	 * -------------------------------------------------------------------- */

	public function documents( string $kind, string $after, int $limit ): Page {
		$estimates = Source::ESTIMATES === $kind;

		[ $rows, $next, $done ] = $this->read( $estimates ? self::ESTIMATE : self::INVOICE, self::DOCUMENT_META, $after, $limit );

		$records = [];
		$skipped = [];

		foreach ( $rows as $row ) {
			if ( in_array( $row['status'], self::NOT_RECORDS, true ) ) {
				if ( 'trash' === $row['status'] ) {
					$skipped[] = [
						'source_id' => (string) $row['id'],
						'reason'    => __( 'In the trash in Sprout Invoices, so it was left there.', 'polite-reminder' ),
						'code'      => Reason::TRASH,
					];
				}

				continue;
			}

			$record = $estimates ? $this->estimate( $row ) : $this->invoice( $row );

			/**
			 * An estimate or invoice read from Sprout Invoices, before it is
			 * imported.
			 *
			 * For a site that made Sprout do more than it does — one that
			 * marked some invoices as another type of document in a meta
			 * field of its own can say so here by returning the record with
			 * that type.
			 *
			 * @param DocumentRecord              $record The document as read.
			 * @param array<string, list<string>> $meta   The post's meta, every value of every key read.
			 * @param int                         $id     The post id.
			 */
			$record = apply_filters( 'polite_reminder_import_sprout_document', $record, $row['meta'], $row['id'] );

			if ( $record instanceof DocumentRecord ) {
				$records[] = $record;
			}
		}

		return new Page( $records, $next, $done, $skipped );
	}

	/**
	 * @param array{id: int, title: string, status: string, date: string, meta: array<string, list<string>>} $row
	 */
	private function invoice( array $row ): DocumentRecord {
		$remark = '';

		$status = match ( $row['status'] ) {
			'temp', 'draft', 'pending'       => DocumentStatus::DRAFT,
			'publish', 'partial', 'complete' => DocumentStatus::PENDING,
			'write-off', 'archived'          => DocumentStatus::ARCHIVED,
			'si_scheduled', 'future'         => DocumentStatus::DRAFT,
			default                          => DocumentStatus::ARCHIVED,
		};

		if ( 'write-off' === $row['status'] ) {
			$remark = __( 'It had been written off there.', 'polite-reminder' );
		} elseif ( in_array( $row['status'], [ 'si_scheduled', 'future' ], true ) ) {
			$remark = __( 'It was scheduled to be sent later there.', 'polite-reminder' );
		} elseif ( ! in_array( $row['status'], [ 'temp', 'draft', 'pending', 'publish', 'partial', 'complete', 'archived' ], true ) ) {
			/* translators: %s: a status as another system named it. */
			$remark = sprintf( __( 'Its status there was "%s".', 'polite-reminder' ), $row['status'] );
		}

		$number   = self::text( self::first( $row, '_invoice_id' ) ) ?? (string) $row['id'];
		$estimate = (int) self::first( $row, '_estimate_id' );

		return new DocumentRecord(
			source_id: (string) $row['id'],
			type: DocumentType::INVOICE,
			status: $status,
			client_source_id: self::id( self::first( $row, '_client_id' ) ),
			parent_source_id: $estimate > 0 ? (string) $estimate : '',
			number: $number,
			currency: (string) self::first( $row, '_doc_currency' ),
			issue_date: substr( $row['date'], 0, 10 ),
			due_date: self::day( self::first( $row, '_due_date' ) ),
			reference: self::text( self::first( $row, '_doc_po_number' ) ),
			subject: self::text( html_entity_decode( $row['title'], ENT_QUOTES, 'UTF-8' ) ),
			notes: self::text( self::first( $row, '_invoice_notes' ) ),
			terms: self::text( self::first( $row, '_doc_terms' ) ),
			lines: $this->lines( $row ),
			expected_total: self::decimal( self::first( $row, '_total' ) ),
			settled: 'complete' === $row['status'],
			created_at: $row['date'],
			remark: $remark,
			// Whatever lines() made of its shipping and fees: Sprout itself holds no line for it.
			no_items: [] === self::unpack( self::first( $row, '_doc_line_items' ) ),
		);
	}

	/**
	 * @param array{id: int, title: string, status: string, date: string, meta: array<string, list<string>>} $row
	 */
	private function estimate( array $row ): DocumentRecord {
		$remark = '';

		$status = match ( $row['status'] ) {
			'temp', 'draft', 'pending', 'request' => DocumentStatus::DRAFT,
			'publish', 'expired'                  => DocumentStatus::PENDING,
			'approved'                            => DocumentStatus::ACCEPTED,
			'declined'                            => DocumentStatus::DECLINED,
			'archived'                            => DocumentStatus::ARCHIVED,
			'si_scheduled', 'future'              => DocumentStatus::DRAFT,
			default                               => DocumentStatus::ARCHIVED,
		};

		if ( 'request' === $row['status'] ) {
			$remark = __( 'It was a request that had not been sent as an estimate there.', 'polite-reminder' );
		} elseif ( in_array( $row['status'], [ 'si_scheduled', 'future' ], true ) ) {
			$remark = __( 'It was scheduled to be sent later there.', 'polite-reminder' );
		} elseif ( ! in_array( $row['status'], [ 'temp', 'draft', 'pending', 'publish', 'expired', 'approved', 'declined', 'archived' ], true ) ) {
			/* translators: %s: a status as another system named it. */
			$remark = sprintf( __( 'Its status there was "%s".', 'polite-reminder' ), $row['status'] );
		}

		return new DocumentRecord(
			source_id: (string) $row['id'],
			type: DocumentType::ESTIMATE,
			status: $status,
			client_source_id: self::id( self::first( $row, '_client_id' ) ),
			// On an estimate this key is its own number; on an invoice, the estimate it came from.
			number: self::text( self::first( $row, '_estimate_id' ) ) ?? (string) $row['id'],
			currency: (string) self::first( $row, '_doc_currency' ),
			issue_date: substr( $row['date'], 0, 10 ),
			valid_until: self::day( self::first( $row, '_expiration_date' ) ),
			reference: self::text( self::first( $row, '_doc_po_number' ) ),
			subject: self::text( html_entity_decode( $row['title'], ENT_QUOTES, 'UTF-8' ) ),
			notes: self::text( self::first( $row, '_estimate_notes' ) ),
			terms: self::text( self::first( $row, '_doc_terms' ) ),
			lines: $this->lines( $row ),
			expected_total: self::decimal( self::first( $row, '_total' ) ),
			created_at: $row['date'],
			remark: $remark,
		);
	}

	/**
	 * A document's lines, with the document's tax and discount put on each
	 * and its fees as lines of their own.
	 *
	 * @param array{id: int, title: string, status: string, date: string, meta: array<string, list<string>>} $row
	 * @return LineRecord[]
	 */
	private function lines( array $row ): array {
		$items = self::unpack( self::first( $row, '_doc_line_items' ) );

		$tax = self::percent( self::first( $row, '_doc_tax' ) ) + self::percent( self::first( $row, '_doc_tax2' ) );
		$off = self::percent( self::first( $row, '_doc_discount' ) );

		$lines = [];

		foreach ( $items as $position => $item ) {
			if ( ! is_array( $item ) ) {
				continue;
			}

			// A line with lines beneath it is a heading: Sprout counts the lines beneath and not the heading's own rate.
			$heading = self::has_children( (string) $position, array_map( 'strval', array_keys( $items ) ) );
			$percent = self::percent( $item['tax'] ?? '' );
			$less    = max( 0, $percent );
			$rate    = $heading ? '0' : ( self::decimal( $item['rate'] ?? '' ) ?? '0' );

			/*
			 * The "%" column typed below nought is a percentage *on*: Sprout
			 * takes -5 off by adding 5, so 25,257.80 at -5 is 26,520.69. A
			 * discount here cannot be below nought, so it goes into the
			 * rate, which is where the money is. Read as no discount it left
			 * four lines of one invoice 4,987.55 short of what was paid.
			 */
			if ( $percent < 0 && '0' !== $rate ) {
				$rate = Decimal::multiply( $rate, Figures::places( 100 * 10 ** Totals::RATE_SCALE - $percent, Totals::RATE_SCALE + 2 ) );
			}

			$lines[] = new LineRecord(
				description: (string) ( $item['desc'] ?? '' ),
				quantity: self::decimal( $item['qty'] ?? '' ) ?? '1',
				unit_rate: $rate,
				discount_percent: self::from_scaled( self::both_discounts( $less, max( 0, $off ) ) ),
				tax_rate: self::from_scaled( max( 0, $tax ) ),
			);
		}

		/*
		 * Shipping is a figure of its own beside the document, and counts
		 * whether or not it is also listed among the fees: older documents
		 * have the figure and no fee, newer ones a fee that only points at
		 * the figure. Read once, from the figure.
		 */
		$fees     = self::unpack( self::first( $row, '_fees' ) );
		$shipping = self::decimal( self::first( $row, '_doc_shipping' ) );

		if ( null === $shipping || 0 === Decimal::to_minor( $shipping, 4 ) ) {
			$shipping = is_array( $fees['shipping'] ?? null ) ? self::decimal( $fees['shipping']['total'] ?? '' ) : null;
		}

		if ( null !== $shipping && 0 !== Decimal::to_minor( $shipping, 4 ) ) {
			$label = is_array( $fees['shipping'] ?? null ) ? trim( (string) ( $fees['shipping']['label'] ?? '' ) ) : '';

			$lines[] = new LineRecord(
				description: esc_html( '' !== $label ? $label : __( 'Shipping', 'polite-reminder' ) ),
				quantity: '1',
				unit_rate: $shipping,
			);
		}

		foreach ( $fees as $key => $fee ) {
			if ( 'shipping' === $key || ! is_array( $fee ) ) {
				continue;
			}

			$amount = self::decimal( $fee['total'] ?? '' );

			if ( null === $amount || 0 === Decimal::to_minor( $amount, 4 ) ) {
				continue;
			}

			$lines[] = new LineRecord(
				description: esc_html( trim( (string) ( $fee['label'] ?? '' ) ) ?: ucfirst( str_replace( '_', ' ', (string) $key ) ) ),
				quantity: '1',
				unit_rate: $amount,
			);
		}

		return $lines;
	}

	/**
	 * Whether other lines sit beneath this one: Sprout numbers a child of
	 * line 2 as 2.1, 2.2 and so on.
	 *
	 * @param string[] $positions
	 */
	private static function has_children( string $position, array $positions ): bool {
		if ( str_contains( $position, '.' ) ) {
			return false;
		}

		foreach ( $positions as $other ) {
			if ( $other !== $position && str_starts_with( $other, $position . '.' ) ) {
				return true;
			}
		}

		return false;
	}

	/* -----------------------------------------------------------------------
	 * Payments
	 * -------------------------------------------------------------------- */

	public function payments( string $after, int $limit ): Page {
		[ $rows, $next, $done ] = $this->read( self::PAYMENT, self::PAYMENT_META, $after, $limit );

		$records = [];
		$skipped = [];

		foreach ( $rows as $row ) {
			if ( in_array( $row['status'], self::NOT_RECORDS, true ) ) {
				continue;
			}

			// Money that arrived: Sprout's "complete" is the post status publish.
			if ( ! in_array( $row['status'], [ 'publish', 'payment-partial' ], true ) ) {
				// A void payment is one taken back off; saying so about each would bury what matters.
				if ( 'void' !== $row['status'] ) {
					$skipped[] = [
						'source_id' => (string) $row['id'],
						/* translators: %s: a payment's status as another system named it. */
						'reason'    => sprintf( __( 'A payment marked "%s" in Sprout Invoices was not counted as money received.', 'polite-reminder' ), $row['status'] ),
						'code'      => Reason::NOT_COUNTED,
					];
				}

				continue;
			}

			$data   = self::unpack( self::first( $row, '_payment_data' ) );
			$method = (string) self::first( $row, '_payment_method' );
			$notes  = is_string( $data['notes'] ?? null ) ? trim( wp_strip_all_tags( $data['notes'] ) ) : '';
			$cheque = is_scalar( $data['check_number'] ?? null ) ? trim( (string) $data['check_number'] ) : '';

			$records[] = new PaymentRecord(
				source_id: (string) $row['id'],
				document_source_id: self::id( self::first( $row, '_payment_invoice' ) ),
				amount: self::decimal( self::first( $row, '_amount' ) ) ?? '',
				// The day it was paid, where whoever typed it in said; else the day it was recorded.
				paid_on: self::day( is_scalar( $data['date'] ?? null ) ? (string) $data['date'] : null ) ?? substr( $row['date'], 0, 10 ),
				method: self::method( $method ),
				reference: (string) ( self::text( self::first( $row, '_trans_id' ) ) ?? $cheque ),
				note: trim( $method . ( '' !== $notes ? "\n" . $notes : '' ) ),
			);
		}

		return new Page( $records, $next, $done, $skipped );
	}

	/** Sprout names the processor; this plugin names the kind of money. */
	private static function method( string $named ): string {
		$named = strtolower( $named );

		return match ( true ) {
			str_contains( $named, 'paypal' )                                     => Payment::PAYPAL,
			(bool) preg_match( '/stripe|credit|card|authorize|square|woocommerce/', $named ) => Payment::CARD,
			(bool) preg_match( '/che(ck|que)/', $named )                         => Payment::CHEQUE,
			str_contains( $named, 'cash' )                                       => Payment::CASH,
			(bool) preg_match( '/bank|bacs|transfer|wire|\bach\b/', $named )     => Payment::TRANSFER,
			default                                                              => Payment::OTHER,
		};
	}

	/* -----------------------------------------------------------------------
	 * Reading
	 * -------------------------------------------------------------------- */

	/**
	 * A page of one post type with the meta asked for, oldest first.
	 *
	 * @param string[] $keys
	 * @return array{0: list<array{id: int, title: string, status: string, date: string, meta: array<string, list<string>>}>, 1: string, 2: bool}
	 */
	private function read( string $type, array $keys, string $after, int $limit ): array {
		global $wpdb;

		$limit = max( 1, $limit );

		/**
		 * The meta keys read for a kind of Sprout Invoices post.
		 *
		 * Only what is asked for is read — a post's meta can be most of a
		 * database. A site that kept something of its own beside Sprout's
		 * fields adds its key here, and finds it in the meta handed to
		 * polite_reminder_import_sprout_client and _document.
		 *
		 * @param string[] $keys The keys read.
		 * @param string   $type The post type: sa_client, sa_estimate, sa_invoice or sa_payment.
		 */
		$keys = array_values( array_unique( array_filter( array_map( 'strval', (array) apply_filters( 'polite_reminder_import_sprout_meta_keys', $keys, $type ) ) ) ) );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$posts = (array) $wpdb->get_results(
			$wpdb->prepare(
				'SELECT ID, post_title, post_status, post_date FROM %i WHERE post_type = %s AND ID > %d ORDER BY ID ASC LIMIT %d',
				$this->posts,
				$type,
				(int) $after,
				$limit
			),
			ARRAY_A
		);

		if ( [] === $posts ) {
			return [ [], $after, true ];
		}

		$ids  = array_map( static fn( array $post ): int => (int) $post['ID'], $posts );
		$meta = [];

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$found = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT post_id, meta_key, meta_value FROM %i WHERE post_id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ') AND meta_key IN (' . implode( ',', array_fill( 0, count( $keys ), '%s' ) ) . ') ORDER BY meta_id ASC', ...[ $this->postmeta, ...$ids, ...$keys ] ), ARRAY_A );

		foreach ( $found as $entry ) {
			$meta[ (int) $entry['post_id'] ][ (string) $entry['meta_key'] ][] = (string) $entry['meta_value'];
		}

		$rows = [];

		foreach ( $posts as $post ) {
			$id = (int) $post['ID'];

			$rows[] = [
				'id'     => $id,
				'title'  => (string) $post['post_title'],
				'status' => (string) $post['post_status'],
				'date'   => (string) $post['post_date'],
				'meta'   => $meta[ $id ] ?? [],
			];
		}

		return [ $rows, (string) end( $ids ), count( $posts ) < $limit ];
	}

	/**
	 * The value WordPress would give for a single meta key: the first stored.
	 *
	 * @param array{meta: array<string, list<string>>} $row
	 */
	private static function first( array $row, string $key ): ?string {
		return $row['meta'][ $key ][0] ?? null;
	}

	/**
	 * A serialised array out of post meta. Never an object: what is in the
	 * database is data, and is read as nothing else.
	 *
	 * @return array<int|string, mixed>
	 */
	private static function unpack( ?string $stored ): array {
		if ( null === $stored || '' === $stored || ! is_serialized( $stored ) ) {
			return [];
		}

		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize, WordPress.PHP.NoSilencedErrors.Discouraged
		$value = @unserialize( $stored, [ 'allowed_classes' => false ] );

		return is_array( $value ) ? $value : [];
	}

	private static function text( mixed $value ): ?string {
		$value = is_scalar( $value ) ? trim( (string) $value ) : '';

		return '' === $value ? null : $value;
	}

	/** A post id out of meta, as the map keys it; '' when it is not one. */
	private static function id( ?string $value ): string {
		$id = (int) $value;

		return $id > 0 ? (string) $id : '';
	}

	/**
	 * A number as an exact decimal string, or null when it is not a number.
	 *
	 * As PHP reads it, since that is what Sprout added up with: "10440." is
	 * 10440 and ".5" is a half. Refused, a rate typed with a full stop after
	 * it came across as nought — one line of 23,554.00, and five more like
	 * it, in the first rehearsal with real records.
	 */
	private static function decimal( mixed $value ): ?string {
		$value = is_scalar( $value ) ? str_replace( ',', '', trim( (string) $value ) ) : '';

		if ( 1 === preg_match( '/^(-?)(\d*)\.(\d*)$/', $value, $parts ) && '' !== $parts[2] . $parts[3] ) {
			$value = $parts[1] . ( '' === $parts[2] ? '0' : $parts[2] ) . ( '' === $parts[3] ? '' : '.' . $parts[3] );
		}

		return '' !== $value && Decimal::is_valid( $value ) ? $value : null;
	}

	/** A percentage as an integer of ten-thousandths, so two can be added and multiplied exactly. */
	private static function percent( mixed $value ): int {
		$decimal = self::decimal( $value );

		return null === $decimal ? 0 : Decimal::to_minor( $decimal, Totals::RATE_SCALE );
	}

	private static function from_scaled( int $scaled ): string {
		$sign   = $scaled < 0 ? '-' : '';
		$digits = str_pad( (string) abs( $scaled ), Totals::RATE_SCALE + 1, '0', STR_PAD_LEFT );

		return Decimal::tidy( $sign . substr( $digits, 0, -Totals::RATE_SCALE ) . '.' . substr( $digits, -Totals::RATE_SCALE ) );
	}

	/**
	 * Two percentage discounts as one: 10% off, then 5% off what is left, is
	 * 14.5% off. Both in ten-thousandths of a percent.
	 */
	private static function both_discounts( int $line, int $document ): int {
		if ( 0 === $document ) {
			return $line;
		}

		$whole = 100 * 10 ** Totals::RATE_SCALE;

		return $line + $document - intdiv( $line * $document + intdiv( $whole, 2 ), $whole );
	}

	/**
	 * A date Sprout kept as a Unix timestamp (or, in places, as text), as
	 * Y-m-d. Sprout's timestamps are local time written as if UTC, so UTC is
	 * what gives the day it meant.
	 */
	private static function day( ?string $value ): ?string {
		$value = trim( (string) $value );

		if ( '' === $value || '0' === $value ) {
			return null;
		}

		if ( ctype_digit( $value ) ) {
			return (int) $value > 86400 ? gmdate( 'Y-m-d', (int) $value ) : null;
		}

		$stamp = strtotime( $value );

		return false === $stamp ? null : gmdate( 'Y-m-d', $stamp );
	}
}
