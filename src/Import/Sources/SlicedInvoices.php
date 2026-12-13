<?php
/**
 * Sliced Invoices as a source: its quotes, invoices and payments, and the
 * WordPress users it keeps its clients as.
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
 * Read straight from the database, with none of Sliced's code, so an
 * install that has been deactivated still imports. Written from its source
 * (3.10.1); where it keeps things:
 *
 * - **A client is a WordPress user.** A quote or invoice names one in
 *   `_sliced_client`; the business's name, its address (free text) and
 *   "extra info" are user meta. Whoever is named by a document, or has the
 *   business meta, is a client.
 * - **Quotes and invoices** are posts, `sliced_quote` and `sliced_invoice`,
 *   and their status is a taxonomy term (`quote_status`, `invoice_status`),
 *   not a post status.
 * - **Lines** are one meta value, `_sliced_items`: a list of quantity,
 *   title, description, amount, an "adjust" percentage and whether the line
 *   is taxed. The adjustment is called `tax` in the data, for historical
 *   reasons its source owns up to; it is a percentage *added to* the line
 *   and nothing to do with tax.
 * - **Tax** is one rate a document (`_sliced_tax`, or the site's setting),
 *   charged on the lines marked taxable — on top of the prices, or already
 *   inside them (`_sliced_tax_calc_method`: exclusive or inclusive).
 * - **A discount** is on the whole document: an amount or a percentage,
 *   taken off before the tax or after it.
 * - **Payments** are a list in the invoice's own meta (`_sliced_payment`).
 *   One counts when its status is `success`.
 * - **Dates** are Unix timestamps.
 * - **Figures are stored as they were typed**, in the site's own number
 *   format, so they are read with the separators Sliced was set to use.
 *
 * How its figures become this plugin's:
 *
 * - Prices here never include tax. A taxed line of an inclusive document
 *   has the tax taken out of its price.
 * - An adjustment above nought goes into the price; one below is the
 *   line's discount.
 * - A percentage discount comes off every line. An amount is a line of its
 *   own, less than nought, taxed if it was taken off before the tax.
 *
 * The table names are arguments, which is how a copy is read.
 */
final class SlicedInvoices implements Source {

	private const QUOTE   = 'sliced_quote';
	private const INVOICE = 'sliced_invoice';

	/** Post statuses that are not records. */
	private const NOT_RECORDS = [ 'trash', 'auto-draft', 'inherit' ];

	private const META = [
		'_sliced_client', '_sliced_number', '_sliced_items', '_sliced_tax', '_sliced_tax_calc_method', '_sliced_currency',
		'_sliced_discount', '_sliced_discount_type', '_sliced_discount_tax_treatment', 'sliced_invoice_discount',
		'_sliced_description', '_sliced_order_number', '_sliced_totals_for_ordering', '_sliced_log', '_sliced_payment',
		'_sliced_invoice_prefix', '_sliced_invoice_number', '_sliced_invoice_suffix', '_sliced_invoice_created', '_sliced_invoice_due', '_sliced_invoice_terms',
		'_sliced_quote_prefix', '_sliced_quote_number', '_sliced_quote_suffix', '_sliced_quote_created', '_sliced_quote_valid_until', '_sliced_quote_terms',
	];

	/** @var array{posts: string, postmeta: string, users: string, usermeta: string, term_relationships: string, term_taxonomy: string, terms: string} */
	private readonly array $tables;

	/** @var array{clients: int, estimates: int, invoices: int, payments: int}|null */
	private ?array $counted = null;

	/**
	 * @param array<string, string> $tables Names of tables to read in place of the site's own: posts, postmeta,
	 *                                      users, usermeta, term_relationships, term_taxonomy, terms.
	 * @param array<string, mixed>  $settings Sliced's own settings in place of the site's: `tax` (the default rate),
	 *                                      `tax_calc_method`, `thousand_sep`, `decimal_sep`.
	 */
	public function __construct( array $tables = [], private readonly array $settings = [] ) {
		global $wpdb;

		$this->tables = array_merge(
			[
				'posts'              => $wpdb->posts,
				'postmeta'           => $wpdb->postmeta,
				'users'              => $wpdb->users,
				'usermeta'           => $wpdb->usermeta,
				'term_relationships' => $wpdb->term_relationships,
				'term_taxonomy'      => $wpdb->term_taxonomy,
				'terms'              => $wpdb->terms,
			],
			array_map( 'strval', $tables )
		);
	}

	public function key(): string {
		return 'sliced';
	}

	public function label(): string {
		return 'Sliced Invoices';
	}

	public function available(): bool {
		return array_sum( $this->counts() ) > 0;
	}

	public function counts(): array {
		if ( null !== $this->counted ) {
			return $this->counted;
		}

		global $wpdb;

		$posts = $this->tables['posts'];

		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- NOT_RECORDS spreads into the last three placeholders.
		$rows = (array) $wpdb->get_results(
			$wpdb->prepare( 'SELECT post_type, COUNT(*) AS n FROM %i WHERE post_type IN (%s, %s) AND post_status NOT IN (%s, %s, %s) GROUP BY post_type', $posts, self::QUOTE, self::INVOICE, ...self::NOT_RECORDS ),
			ARRAY_A
		);
		// phpcs:enable

		$found = array_column( $rows, 'n', 'post_type' );

		$counts = [
			'clients'   => 0,
			'estimates' => (int) ( $found[ self::QUOTE ] ?? 0 ),
			'invoices'  => (int) ( $found[ self::INVOICE ] ?? 0 ),
			'payments'  => 0,
		];

		// Nothing of Sliced's here: no need to go looking for its clients among the site's users.
		if ( 0 === $counts['estimates'] + $counts['invoices'] ) {
			$this->counted = $counts;

			return $counts;
		}

		foreach ( [ 'clients', 'payments' ] as $what ) {
			$after = '';

			do {
				$page             = 'clients' === $what ? $this->clients( $after, 500 ) : $this->payments( $after, 500 );
				$after            = $page->after;
				$counts[ $what ] += count( $page->records );
			} while ( ! $page->done );
		}

		$this->counted = $counts;

		return $counts;
	}

	/* -----------------------------------------------------------------------
	 * Clients
	 * -------------------------------------------------------------------- */

	public function clients( string $after, int $limit ): Page {
		global $wpdb;

		$limit = max( 1, $limit );

		[ 'users' => $users, 'usermeta' => $usermeta, 'posts' => $posts, 'postmeta' => $postmeta ] = $this->tables;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery
		$found = (array) $wpdb->get_results(
			$wpdb->prepare(
				'SELECT u.ID, u.user_login, u.user_email, u.user_url, u.display_name, u.user_registered FROM %i u WHERE u.ID > %d AND ('
				. " EXISTS ( SELECT 1 FROM %i um WHERE um.user_id = u.ID AND um.meta_key = %s AND um.meta_value <> '' )"
				. ' OR EXISTS ( SELECT 1 FROM %i pm JOIN %i p ON p.ID = pm.post_id WHERE pm.meta_key = %s AND pm.meta_value = u.ID AND p.post_type IN (%s, %s) )'
				. ' ) ORDER BY u.ID ASC LIMIT %d',
				$users,
				(int) $after,
				$usermeta,
				'_sliced_client_business',
				$postmeta,
				$posts,
				'_sliced_client',
				self::QUOTE,
				self::INVOICE,
				$limit
			),
			ARRAY_A
		);

		if ( [] === $found ) {
			return new Page( [], $after, true );
		}

		$ids  = array_map( static fn( array $user ): int => (int) $user['ID'], $found );
		$meta = [];

		foreach ( (array) $wpdb->get_results( $wpdb->prepare( 'SELECT user_id, meta_key, meta_value FROM %i WHERE user_id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ") AND meta_key IN ('_sliced_client_business', '_sliced_client_address', '_sliced_client_extra_info', 'first_name', 'last_name') ORDER BY umeta_id ASC", ...[ $usermeta, ...$ids ] ), ARRAY_A ) as $entry ) {
			$meta[ (int) $entry['user_id'] ][ (string) $entry['meta_key'] ] ??= (string) $entry['meta_value'];
		}
		// phpcs:enable

		$records = [];

		foreach ( $found as $user ) {
			$id       = (int) $user['ID'];
			$person   = trim( ( $meta[ $id ]['first_name'] ?? '' ) . ' ' . ( $meta[ $id ]['last_name'] ?? '' ) );
			$business = trim( $meta[ $id ]['_sliced_client_business'] ?? '' );
			$email    = trim( (string) $user['user_email'] );
			// A free-text address: its first line, and the rest of it.
			$address = array_values( array_filter( array_map( 'trim', preg_split( '/\R/', wp_strip_all_tags( (string) preg_replace( '#<br\s*/?>|</p>#i', "\n", $meta[ $id ]['_sliced_client_address'] ?? '' ) ) ) ?: [] ) ) );

			$record = new ClientRecord(
				source_id: (string) $id,
				name: '' !== $business ? $business : ( '' !== $person ? $person : ( '' !== trim( (string) $user['display_name'] ) ? (string) $user['display_name'] : (string) $user['user_login'] ) ),
				email: '' === $email ? null : $email,
				contact_name: '' !== $business && '' !== $person ? $person : null,
				website: '' === trim( (string) $user['user_url'] ) ? null : (string) $user['user_url'],
				address: [
					'line1' => $address[0] ?? null,
					'line2' => count( $address ) > 1 ? implode( ', ', array_slice( $address, 1 ) ) : null,
				],
				created_at: (string) $user['user_registered'],
				// The client is already somebody who can sign in to this site: kept as the person written to.
				people: [
					[
						'wp_user_id' => $id,
						'email'      => '' === $email ? null : $email,
						'name'       => '' === $person ? null : $person,
					],
				],
			);

			/**
			 * A client read from Sliced Invoices, before it is imported.
			 *
			 * @param ClientRecord          $record The client as read.
			 * @param array<string, string> $meta   The user's meta that was read.
			 * @param int                   $id     The user's id.
			 */
			$record = apply_filters( 'polite_reminder_import_sliced_client', $record, $meta[ $id ] ?? [], $id );

			if ( $record instanceof ClientRecord ) {
				$records[] = $record;
			}
		}

		return new Page( $records, (string) end( $ids ), count( $found ) < $limit );
	}

	/* -----------------------------------------------------------------------
	 * Documents
	 * -------------------------------------------------------------------- */

	public function documents( string $kind, string $after, int $limit ): Page {
		$quote = Source::ESTIMATES === $kind;

		[ $rows, $next, $done ] = $this->read( $quote ? self::QUOTE : self::INVOICE, $after, $limit );

		$records = [];
		$skipped = [];

		foreach ( $rows as $row ) {
			if ( in_array( $row['status'], self::NOT_RECORDS, true ) ) {
				if ( 'trash' === $row['status'] ) {
					$skipped[] = [
						'source_id' => (string) $row['id'],
						'reason'    => __( 'In the trash in Sliced Invoices, so it was left there.', 'polite-reminder' ),
						'code'      => Reason::TRASH,
					];
				}

				continue;
			}

			$record = $this->document( $row, $quote );

			/**
			 * A quote or invoice read from Sliced Invoices, before it is imported.
			 *
			 * @param DocumentRecord              $record The document as read.
			 * @param array<string, list<string>> $meta   The post's meta, every value of every key read.
			 * @param int                         $id     The post id.
			 */
			$record = apply_filters( 'polite_reminder_import_sliced_document', $record, $row['meta'], $row['id'] );

			if ( $record instanceof DocumentRecord ) {
				$records[] = $record;
			}
		}

		return new Page( $records, $next, $done, $skipped );
	}

	/** @param array{id: int, title: string, status: string, date: string, term: string, meta: array<string, list<string>>} $row */
	private function document( array $row, bool $quote ): DocumentRecord {
		$said   = static fn( string $key ): string => trim( (string) ( $row['meta'][ $key ][0] ?? '' ) );
		$which  = $quote ? 'quote' : 'invoice';
		$number = '' !== $said( '_sliced_number' ) ? $said( '_sliced_number' ) : $said( "_sliced_{$which}_prefix" ) . $said( "_sliced_{$which}_number" ) . $said( "_sliced_{$which}_suffix" );
		$status = $this->status( $row['term'], $row['status'], $quote );
		/*
		 * The one figure Sliced stores, for sorting its lists: what was
		 * still owing when the document was last saved in its editor, as it
		 * prints it, currency sign and all. So the total is that and the
		 * payments — unless a payment arrived afterwards, from a gateway,
		 * without the editor being opened, when it is the total already.
		 * There is no telling which, so either is taken as right.
		 */
		$owing = $this->figure( $said( '_sliced_totals_for_ordering' ) );
		$paid  = 0;

		foreach ( $quote ? [] : self::unpack( $said( '_sliced_payment' ) ) as $payment ) {
			if ( is_array( $payment ) && 'success' === ( $payment['status'] ?? '' ) ) {
				$paid += Decimal::to_minor( '' === $this->figure( (string) ( $payment['amount'] ?? '' ) ) ? '0' : $this->figure( (string) ( $payment['amount'] ?? '' ) ), 4 );
			}
		}

		$total = '' === $owing ? '' : Figures::places( Decimal::to_minor( $owing, 4 ) + $paid, 4 );
		$parent = '';

		// An invoice made from a quote says so in its log.
		foreach ( self::unpack( $said( '_sliced_log' ) ) as $entry ) {
			if ( is_array( $entry ) && 'invoice_created_from_quote' === ( $entry['type'] ?? '' ) && ! empty( $entry['from_quote_id'] ) ) {
				$parent = (string) (int) $entry['from_quote_id'];
			}
		}

		$currency = strtoupper( $said( '_sliced_currency' ) );

		return new DocumentRecord(
			source_id: (string) $row['id'],
			type: $quote ? DocumentType::ESTIMATE : DocumentType::INVOICE,
			status: $status['status'],
			client_source_id: ctype_digit( $said( '_sliced_client' ) ) && (int) $said( '_sliced_client' ) > 0 ? $said( '_sliced_client' ) : '',
			parent_source_id: $parent,
			number: $number,
			currency: 1 === preg_match( '/^[A-Z]{3}$/', $currency ) ? $currency : '',
			issue_date: self::day( $said( "_sliced_{$which}_created" ) ) ?? substr( $row['date'], 0, 10 ),
			due_date: $quote ? null : self::day( $said( '_sliced_invoice_due' ) ),
			valid_until: $quote ? self::day( $said( '_sliced_quote_valid_until' ) ) : null,
			reference: $said( '_sliced_order_number' ),
			subject: html_entity_decode( $row['title'], ENT_QUOTES, 'UTF-8' ),
			notes: $said( '_sliced_description' ),
			terms: $said( "_sliced_{$which}_terms" ),
			lines: $this->lines( $row['meta'] ),
			expected_total: '' === $total ? null : $total,
			or_total: '' === $owing || 0 === $paid ? [] : [ $owing ],
			settled: $status['settled'],
			created_at: $row['date'],
			remark: $status['remark'],
		);
	}

	/**
	 * A document's status here, from its Sliced status term.
	 *
	 * @return array{status: string, settled: bool, remark: string}
	 */
	private function status( string $term, string $post_status, bool $quote ): array {
		$is = static fn( string $status, bool $settled = false, string $remark = '' ): array => [
			'status'  => $status,
			'settled' => $settled,
			'remark'  => $remark,
		];

		if ( '' === $term || 'draft' === $term || 'draft' === $post_status ) {
			return $is( DocumentStatus::DRAFT );
		}

		if ( 'cancelled' === $term ) {
			return $is( DocumentStatus::ARCHIVED, false, __( 'Cancelled in Sliced Invoices.', 'polite-reminder' ) );
		}

		if ( $quote ) {
			return match ( $term ) {
				'accepted' => $is( DocumentStatus::ACCEPTED ),
				'declined' => $is( DocumentStatus::DECLINED ),
				// Sent, and expired: whether it has run out is worked out here from its date.
				default    => $is( DocumentStatus::PENDING ),
			};
		}

		// Unpaid and overdue are one status here; paid is what the payments come to, or the import settles it.
		return $is( DocumentStatus::PENDING, 'paid' === $term );
	}

	/**
	 * A document's lines, as lines here.
	 *
	 * @param array<string, list<string>> $meta
	 * @return LineRecord[]
	 */
	private function lines( array $meta ): array {
		$said      = static fn( string $key ): string => trim( (string) ( $meta[ $key ][0] ?? '' ) );
		$rate      = isset( $meta['_sliced_tax'][0] ) ? $this->figure( $said( '_sliced_tax' ) ) : $this->figure( (string) ( $this->setting( 'tax' ) ?? '' ) );
		$rate      = '' === $rate || str_starts_with( $rate, '-' ) ? '0' : $rate;
		$inclusive = 'inclusive' === ( '' !== $said( '_sliced_tax_calc_method' ) ? $said( '_sliced_tax_calc_method' ) : (string) ( $this->setting( 'tax_calc_method' ) ?? 'exclusive' ) );
		$taxed     = Decimal::to_minor( $rate, 4 ) > 0;

		// The whole document's discount: since 3.9.0 a value, a type and when it comes off; before that an amount, after tax.
		$discount = $this->figure( $said( '_sliced_discount' ) );
		$percent  = 'percentage' === $said( '_sliced_discount_type' );
		$before   = 'before' === $said( '_sliced_discount_tax_treatment' );

		if ( '' === $discount || 0 === Decimal::to_minor( $discount, 4 ) ) {
			$discount = $this->figure( $said( 'sliced_invoice_discount' ) );
			$percent  = false;
			$before   = false;
		}

		$discount = '' === $discount || Decimal::to_minor( $discount, 4 ) <= 0 ? '' : $discount;
		$lines    = [];
		$any_tax  = false;
		// What the lines come to as Sliced adds them, and what the taxed ones do, in ten-thousandths: for a discount taken off before tax.
		$subtotal = 0;
		$taxable  = 0;

		foreach ( self::unpack( $said( '_sliced_items' ) ) as $item ) {
			if ( ! is_array( $item ) ) {
				continue;
			}

			$title  = trim( (string) ( $item['title'] ?? '' ) );
			$more   = trim( (string) ( $item['description'] ?? '' ) );
			$amount = $this->figure( (string) ( $item['amount'] ?? '' ) );
			$adjust = $this->figure( (string) ( $item['tax'] ?? '' ) );

			if ( '' === $title && '' === $more && '' === $amount ) {
				continue;
			}

			$amount  = '' === $amount ? '0' : $amount;
			$is_taxed = $taxed && 'on' === ( $item['taxable'] ?? '' );
			$off     = 0;

			// "Adjust": a percentage on the line. Up goes into the price; down is the line's discount.
			if ( '' !== $adjust && 0 !== Decimal::to_minor( $adjust, 4 ) ) {
				if ( str_starts_with( $adjust, '-' ) ) {
					$off = min( 1000000, Decimal::to_minor( ltrim( $adjust, '-' ), 4 ) );
				} else {
					$amount = Decimal::multiply( $amount, Figures::places( 1000000 + Decimal::to_minor( $adjust, 4 ), 6 ) );
				}
			}

			// A price with the tax already in it: the tax comes out, since a price here never includes it.
			if ( $is_taxed && $inclusive ) {
				$amount = Figures::divided( $amount, 1000000 + Decimal::to_minor( $rate, 4 ) );
			}

			$quantity  = '' === $this->figure( (string) ( $item['qty'] ?? '' ) ) ? '1' : $this->figure( (string) ( $item['qty'] ?? '' ) );
			$came_to = Decimal::to_minor( Decimal::multiply( Decimal::multiply( $quantity, '' === $this->figure( (string) ( $item['amount'] ?? '' ) ) ? '0' : $this->figure( (string) ( $item['amount'] ?? '' ) ) ), Figures::places( 1000000 + ( '' === $adjust ? 0 : Decimal::to_minor( $adjust, 4 ) ), 6 ) ), 4 );

			$subtotal += $came_to;
			$taxable  += $is_taxed ? $came_to : 0;

			// A percentage off after tax is that much off every line, tax and all.
			if ( '' !== $discount && $percent && ! $before ) {
				$off = Figures::both( $off, min( 1000000, Decimal::to_minor( $discount, 4 ) ) );
			}

			$any_tax = $any_tax || $is_taxed;
			$lines[] = new LineRecord(
				description: '' === $more ? esc_html( $title ) : ( '' === $title ? $more : '<strong>' . esc_html( $title ) . '</strong><br>' . $more ),
				quantity: $quantity,
				unit_rate: $amount,
				discount_percent: Figures::places( $off, 4 ),
				tax_rate: $is_taxed ? $rate : '0',
			);
		}

		/*
		 * Before tax, Sliced works a percentage out on everything and takes
		 * the whole of it off what is taxed, whichever lines it came from.
		 * So it is an amount like any other by the time it is taken off.
		 */
		if ( '' !== $discount && $percent && $before ) {
			$discount = Figures::places( intdiv( $subtotal * Decimal::to_minor( $discount, 4 ) + 50000000, 100000000 ), 2 );
			$percent  = false;
			$discount = Decimal::to_minor( $discount, 2 ) > 0 ? $discount : '';
		}

		/*
		 * An amount off the whole document is a line of its own, below
		 * nought. After tax it is untaxed. Before tax, Sliced takes it off
		 * what is taxed — and no further than that: what is left of it once
		 * the taxed lines are used up comes off untaxed, or the tax would go
		 * below nought.
		 */
		if ( '' !== $discount && ! $percent && [] !== $lines ) {
			$whole = Decimal::to_minor( $discount, 4 );
			$taxed_part = $before && $any_tax ? min( $whole, max( 0, $taxable ) ) : 0;

			foreach ( [ [ $taxed_part, true ], [ $whole - $taxed_part, false ] ] as [ $part, $with_tax ] ) {
				if ( $part <= 0 ) {
					continue;
				}

				$amount = Figures::places( $part, 4 );

				$lines[] = new LineRecord(
					description: esc_html__( 'Discount', 'polite-reminder' ),
					unit_rate: '-' . ( $with_tax && $inclusive ? Figures::divided( $amount, 1000000 + Decimal::to_minor( $rate, 4 ) ) : $amount ),
					tax_rate: $with_tax ? $rate : '0',
				);
			}
		}

		return $lines;
	}

	/* -----------------------------------------------------------------------
	 * Payments
	 * -------------------------------------------------------------------- */

	/** Payments are kept on their invoices: a read is of invoices, and gives every payment on them. */
	public function payments( string $after, int $limit ): Page {
		[ $rows, $next, $done ] = $this->read( self::INVOICE, $after, $limit, [ '_sliced_payment' ] );

		$records = [];
		$skipped = [];

		foreach ( $rows as $row ) {
			if ( in_array( $row['status'], self::NOT_RECORDS, true ) ) {
				continue;
			}

			foreach ( self::unpack( (string) ( $row['meta']['_sliced_payment'][0] ?? '' ) ) as $index => $payment ) {
				if ( ! is_array( $payment ) ) {
					continue;
				}

				$id     = $row['id'] . ':' . $index;
				$status = (string) ( $payment['status'] ?? '' );
				$amount = $this->figure( (string) ( $payment['amount'] ?? '' ) );

				if ( 'success' !== $status ) {
					// Failed, cancelled and refunded are money that is not here; one still pending is said, since it may yet arrive.
					if ( 'pending' === $status ) {
						$skipped[] = [
							'source_id' => $id,
							'reason'    => __( 'A payment marked "pending" in Sliced Invoices was not counted as money received.', 'polite-reminder' ),
							'code'      => Reason::NOT_COUNTED,
						];
					}

					continue;
				}

				$gateway = trim( (string) ( $payment['gateway'] ?? '' ) );
				$memo    = trim( (string) ( $payment['memo'] ?? '' ) );

				$records[] = new PaymentRecord(
					source_id: $id,
					document_source_id: (string) $row['id'],
					amount: $amount,
					paid_on: self::day( (string) ( $payment['date'] ?? '' ) ),
					method: Values::method( $gateway ),
					reference: trim( (string) ( $payment['payment_id'] ?? '' ) ),
					note: '' === trim( $gateway . $memo ) ? null : trim( $gateway . ( '' !== $memo ? "\n" . $memo : '' ) ),
				);
			}
		}

		return new Page( $records, $next, $done, $skipped );
	}

	/* -----------------------------------------------------------------------
	 * Reading
	 * -------------------------------------------------------------------- */

	/**
	 * A page of posts of one type, each with its meta and its status term.
	 *
	 * @param string[]|null $keys The meta keys wanted. Null: a document's.
	 * @return array{0: list<array{id: int, title: string, status: string, date: string, term: string, meta: array<string, list<string>>}>, 1: string, 2: bool}
	 */
	private function read( string $type, string $after, int $limit, ?array $keys = null ): array {
		global $wpdb;

		$limit = max( 1, $limit );

		/**
		 * The meta keys read for a Sliced Invoices quote or invoice.
		 *
		 * @param string[] $keys The keys read.
		 * @param string   $type The post type: sliced_quote or sliced_invoice.
		 */
		$keys = array_values( array_unique( array_filter( array_map( 'strval', (array) apply_filters( 'polite_reminder_import_sliced_meta_keys', $keys ?? self::META, $type ) ) ) ) );

		[ 'posts' => $posts, 'postmeta' => $postmeta, 'term_relationships' => $relationships, 'term_taxonomy' => $taxonomy, 'terms' => $terms ] = $this->tables;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery
		$found = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT ID, post_title, post_status, post_date FROM %i WHERE post_type = %s AND ID > %d ORDER BY ID ASC LIMIT %d', $posts, $type, (int) $after, $limit ), ARRAY_A );

		if ( [] === $found ) {
			return [ [], $after, true ];
		}

		$ids  = array_map( static fn( array $post ): int => (int) $post['ID'], $found );
		$meta = [];
		$term = [];

		foreach ( (array) $wpdb->get_results( $wpdb->prepare( 'SELECT post_id, meta_key, meta_value FROM %i WHERE post_id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ') AND meta_key IN (' . implode( ',', array_fill( 0, count( $keys ), '%s' ) ) . ') ORDER BY meta_id ASC', ...[ $postmeta, ...$ids, ...$keys ] ), ARRAY_A ) as $entry ) {
			$meta[ (int) $entry['post_id'] ][ (string) $entry['meta_key'] ][] = (string) $entry['meta_value'];
		}

		foreach ( (array) $wpdb->get_results( $wpdb->prepare( 'SELECT tr.object_id, t.slug FROM %i tr JOIN %i tt ON tt.term_taxonomy_id = tr.term_taxonomy_id JOIN %i t ON t.term_id = tt.term_id WHERE tr.object_id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ') AND tt.taxonomy = %s', ...[ $relationships, $taxonomy, $terms, ...$ids, self::QUOTE === $type ? 'quote_status' : 'invoice_status' ] ), ARRAY_A ) as $entry ) {
			$term[ (int) $entry['object_id'] ] ??= (string) $entry['slug'];
		}
		// phpcs:enable

		$rows = [];

		foreach ( $found as $post ) {
			$id = (int) $post['ID'];

			$rows[] = [
				'id'     => $id,
				'title'  => (string) $post['post_title'],
				'status' => (string) $post['post_status'],
				'date'   => (string) $post['post_date'],
				'term'   => $term[ $id ] ?? '',
				'meta'   => $meta[ $id ] ?? [],
			];
		}

		return [ $rows, (string) end( $ids ), count( $found ) < $limit ];
	}

	/** One of Sliced's own settings, where its options keep it. */
	private function setting( string $name ): mixed {
		if ( array_key_exists( $name, $this->settings ) ) {
			return $this->settings[ $name ];
		}

		$option = in_array( $name, [ 'tax', 'tax_calc_method' ], true ) ? 'sliced_tax' : 'sliced_payments';
		$stored = get_option( $option, [] );

		return is_array( $stored ) ? ( $stored[ $name ] ?? null ) : null;
	}

	/**
	 * A figure as Sliced stored it — as it was typed, in the site's number
	 * format — as a plain decimal, or '' when it is not one. Read the way
	 * Sliced reads it: split at its decimal separator, its thousands
	 * separator taken out.
	 */
	private function figure( string $stored ): string {
		$decimal   = (string) ( $this->setting( 'decimal_sep' ) ?? '.' );
		$decimal   = '' === $decimal ? '.' : $decimal;
		$thousands = (string) ( $this->setting( 'thousand_sep' ) ?? ',' );
		$text      = trim( $stored );
		$negative  = str_contains( $text, '-' );
		$pieces    = explode( $decimal, $text, 2 );
		$whole     = (string) preg_replace( '/\D/', '', '' === $thousands ? $pieces[0] : str_replace( $thousands, '', $pieces[0] ) );
		$part      = (string) preg_replace( '/\D/', '', $pieces[1] ?? '' );

		if ( '' === $whole && '' === $part ) {
			return '';
		}

		$figure = ( '' === $whole ? '0' : $whole ) . ( '' === $part ? '' : '.' . $part );

		return ( $negative && 1 === preg_match( '/[1-9]/', $figure ) ? '-' : '' ) . $figure;
	}

	/** A day from a Unix timestamp, as the site's clock has it; or from a date written out. */
	private static function day( string $stored ): ?string {
		$stored = trim( $stored );

		if ( '' === $stored ) {
			return null;
		}

		if ( ctype_digit( $stored ) && (int) $stored > 0 ) {
			return wp_date( 'Y-m-d', (int) $stored ) ?: null;
		}

		return Values::date( $stored );
	}

	/**
	 * A stored array, or nothing. Never an object: what is in the database
	 * is not trusted to be only what Sliced put there.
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
