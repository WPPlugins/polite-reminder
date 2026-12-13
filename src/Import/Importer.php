<?php
/**
 * Bring another system's clients, documents and payments across.
 *
 * One engine for every source. A Source reads and translates; this writes,
 * and holds to the things that have to be true whatever is being imported:
 *
 * - **Nobody is emailed.** A document is saved with the number it already had
 *   rather than issued, so the hook that announces an issued document never
 *   fires, and a payment is recorded without being announced. An import of
 *   eleven years of invoices must not send eleven years of invoices.
 * - **Safe to run twice.** Everything made is written to the Map, and a record
 *   already there is passed over, so a second run brings only what is new.
 * - **History is kept as it was.** Numbers, dates, statuses and payments are
 *   the other system's. Totals are worked out by this plugin's own engine
 *   from the lines — so a document here always adds up the way every other
 *   document here does — and checked against the total the other system
 *   showed; a difference is reported, never hidden.
 * - **It can be taken back.** undo() removes what the Map says an import
 *   made and nothing else.
 *
 * Work is done a batch at a time, in the order the records depend on each
 * other: clients, then estimates, then invoices (which may be raised from an
 * estimate), then payments, then a last pass that settles what the other
 * system counted as paid.
 *
 * @package PoliteReminder
 */

declare( strict_types=1 );

namespace PoliteReminder\Import;

defined( 'ABSPATH' ) || exit;

use PoliteReminder\Domain\Client;
use PoliteReminder\Domain\Document;
use PoliteReminder\Domain\DocumentStatus;
use PoliteReminder\Domain\DocumentType;
use PoliteReminder\Domain\Event;
use PoliteReminder\Domain\LineInput;
use PoliteReminder\Domain\Money;
use PoliteReminder\Domain\Payment;
use PoliteReminder\Domain\Recipient;
use PoliteReminder\Domain\Totals;
use PoliteReminder\Install\Schema;
use PoliteReminder\Repository\ClientRepository;
use PoliteReminder\Repository\DocumentRepository;
use PoliteReminder\Repository\EventStore;
use PoliteReminder\Repository\PaymentRepository;
use PoliteReminder\Repository\RecipientRepository;
use PoliteReminder\Repository\TaxRateRepository;
use PoliteReminder\Support\Countries;
use PoliteReminder\Support\Decimal;
use PoliteReminder\Support\Numbering;
use PoliteReminder\Support\RichText;
use PoliteReminder\Support\Settings;
use PoliteReminder\Support\Transaction;

final class Importer {

	public const CLIENTS   = 'clients';
	public const ESTIMATES = 'estimates';
	public const INVOICES  = 'invoices';
	public const PAYMENTS  = 'payments';
	public const SETTLE    = 'settle';

	/* What a dry run notes of a document besides what is owing on it: what it comes to, what was paid, and that it has no lines. */
	private const NOTED_GROSS = 'gross';
	private const NOTED_PAID  = 'paid';
	private const NOTED_BARE  = 'bare';

	/** The order the work is done in: each phase needs the ones before it. */
	public const PHASES = [ self::CLIENTS, self::ESTIMATES, self::INVOICES, self::PAYMENTS, self::SETTLE ];

	/** How many of the latest documents decide where a numbering series carries on from. */
	private const RECENT = 25;

	/** The map's id for the client that stands in when a document names none. */
	private const NO_CLIENT = '__none__';

	private readonly Map $map;
	private readonly ClientRepository $clients;
	private readonly DocumentRepository $documents;
	private readonly PaymentRepository $payments;
	private readonly RecipientRepository $people;
	private readonly EventStore $events;

	/** @var list<array{id: int, name: string, rate: string, is_default: bool}>|null */
	private ?array $tax_rates = null;

	/** @var list<array{kind: string, source_id: string, code: string, message: string}> */
	private array $problems = [];

	/**
	 * What a dry run would have made, so a later phase of the same run can
	 * tell a client that is missing from one that was simply not written.
	 *
	 * Kept in the map's table under a name of its own rather than in memory:
	 * a screen checks a batch a request, and the request that reads the
	 * invoices is not the one that read the clients. A client is noted with
	 * nothing against it; a document with what would be owing on it, taken
	 * down by each payment, so the last pass can say which ones the other
	 * system counted paid with a balance left.
	 */
	private readonly Map $shadow;

	/** How many clients this batch made on the way to a document that named one not yet known. */
	private int $clients_on_the_way = 0;

	/**
	 * @param bool $dry_run Read and check everything, write nothing.
	 */
	public function __construct( private readonly Source $source, private readonly bool $dry_run = false ) {
		$this->map       = new Map( $source->key() );
		$this->shadow    = new Map( $source->key() . Map::CHECK );
		$this->clients   = new ClientRepository();
		$this->documents = new DocumentRepository();
		$this->payments  = new PaymentRepository();
		$this->people    = new RecipientRepository();
		$this->events    = new EventStore();
	}

	/**
	 * Do one batch of one phase.
	 *
	 * @return array{after: string, done: bool, made: int, already: int, skipped: int, problems: list<array{kind: string, source_id: string, code: string, message: string}>, clients: int}
	 *         `clients` is how many clients were made on the way to documents that named one not yet known.
	 */
	public function batch( string $phase, string $after = '', int $limit = 100 ): array {
		$this->problems           = [];
		$this->clients_on_the_way = 0;

		$page = match ( $phase ) {
			self::CLIENTS   => $this->source->clients( $after, $limit ),
			self::ESTIMATES => $this->source->documents( Source::ESTIMATES, $after, $limit ),
			self::INVOICES,
			self::SETTLE    => $this->source->documents( Source::INVOICES, $after, $limit ),
			self::PAYMENTS  => $this->source->payments( $after, $limit ),
			default         => new Page(),
		};

		$made    = 0;
		$already = 0;
		$skipped = self::SETTLE === $phase ? 0 : count( $page->skipped );

		if ( self::SETTLE !== $phase ) {
			foreach ( $page->skipped as $skip ) {
				$this->problem( $phase, $skip['source_id'], $skip['reason'], $skip['code'] ?? Reason::LEFT_OUT );
			}
		}

		/*
		 * A batch is one transaction: quicker by an order of magnitude than
		 * a commit a row, and a request that dies part way leaves nothing
		 * half written — the batch is simply done again.
		 */
		Transaction::run(
			function () use ( $page, $phase, &$made, &$already, &$skipped ): void {
				foreach ( $page->records as $record ) {
					try {
						$outcome = match ( true ) {
							$record instanceof ClientRecord   => $this->client( $record ),
							$record instanceof DocumentRecord => self::SETTLE === $phase ? $this->settle( $record ) : $this->document( $record ),
							$record instanceof PaymentRecord  => $this->payment( $record ),
							default                           => 'skipped',
						};
					} catch ( \Throwable $failed ) {
						// One record that cannot be written is said, and the rest carry on.
						$this->problem( $phase, $record->source_id, __( 'Could not be saved.', 'polite-reminder' ) . ' ' . $failed->getMessage(), Reason::FAILED );

						$outcome = 'skipped';
					}

					match ( $outcome ) {
						'made'    => ++$made,
						'already' => ++$already,
						default   => ++$skipped,
					};
				}
			}
		);

		return [
			'after'    => $page->after,
			'done'     => $page->done,
			'made'     => $made,
			'already'  => $already,
			'skipped'  => $skipped,
			'problems' => $this->problems,
			'clients'  => $this->clients_on_the_way,
		];
	}

	/**
	 * Run every phase to the end. For the command line and the tests; a
	 * screen runs batch() a request at a time.
	 *
	 * @param callable|null $tick Called after each batch with the phase and its result.
	 * @return array<string, array{made: int, already: int, skipped: int, problems: list<array{kind: string, source_id: string, message: string}>}>
	 */
	public function run( int $limit = 100, ?callable $tick = null ): array {
		$report = [];

		$this->begin();

		foreach ( self::PHASES as $phase ) {
			$report[ $phase ] = [
				'made'     => 0,
				'already'  => 0,
				'skipped'  => 0,
				'problems' => [],
			];

			$after = '';

			do {
				$result = $this->batch( $phase, $after, $limit );
				$after  = $result['after'];

				$report[ self::CLIENTS ]['made'] += $result['clients'];
				$report[ $phase ]['made']        += $result['made'];
				$report[ $phase ]['already'] += $result['already'];
				$report[ $phase ]['skipped'] += $result['skipped'];
				$report[ $phase ]['problems'] = array_merge( $report[ $phase ]['problems'], $result['problems'] );

				if ( null !== $tick ) {
					$tick( $phase, $result );
				}
			} while ( ! $result['done'] );
		}

		$this->finish();
		$this->begin();

		return $report;
	}

	/**
	 * Forget what an earlier dry run noted. Called before a dry run's first
	 * batch, or its findings are counted on top of the last one's.
	 */
	public function begin(): void {
		$this->shadow->clear();
	}

	/**
	 * How many of each kind this source's imports have made, as the screen
	 * counts them: the stand-in client is not one of the business's, and a
	 * payment added to settle an invoice is not one the other system held.
	 *
	 * @return array{clients: int, estimates: int, invoices: int, payments: int}
	 */
	public function made(): array {
		global $wpdb;

		$map = Schema::table( 'import_map' );
		$key = $this->source->key();

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own tables
		$clients   = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE source = %s AND kind = %s AND source_id <> %s', $map, $key, Map::CLIENT, self::NO_CLIENT ) );
		$payments  = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE source = %s AND kind = %s AND source_id NOT LIKE %s', $map, $key, Map::PAYMENT, $wpdb->esc_like( 'settle:' ) . '%' ) );
		$estimates = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i m JOIN %i d ON d.id = m.local_id WHERE m.source = %s AND m.kind = %s AND d.type = %s', $map, Schema::table( 'documents' ), $key, Map::DOCUMENT, DocumentType::ESTIMATE ) );
		$documents = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE source = %s AND kind = %s', $map, $key, Map::DOCUMENT ) );
		// phpcs:enable

		return [
			'clients'   => $clients,
			'estimates' => $estimates,
			'invoices'  => max( 0, $documents - $estimates ),
			'payments'  => $payments,
		];
	}

	/**
	 * Once everything is across: carry each numbering series on from where
	 * the other system had got to, so the next invoice follows the last.
	 *
	 * From the most recent documents rather than the largest number ever
	 * used: a business that once numbered invoices some other way — by a
	 * record id six digits long, before settling on a sequence — is carrying
	 * on from last week's invoice, not from the biggest number in its
	 * history. Issuing steps past any number already taken, so an old one in
	 * the way is not reused.
	 *
	 * Only ever forwards. A series already past that is left where it is.
	 *
	 * @param int $recent How many of the latest documents of a type to go by.
	 */
	public function finish( int $recent = self::RECENT ): void {
		if ( $this->dry_run ) {
			return;
		}

		global $wpdb;

		$documents = Schema::table( 'documents' );
		$map       = Schema::table( 'import_map' );
		$latest    = [];

		foreach ( DocumentType::all() as $type ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own tables
			$sequences = $wpdb->get_col(
				$wpdb->prepare(
					"SELECT d.number_sequence FROM %i d JOIN %i m ON m.local_id = d.id AND m.kind = %s WHERE m.source = %s AND d.type = %s AND d.number <> '' ORDER BY d.issue_date DESC, d.id DESC LIMIT %d",
					$documents,
					$map,
					Map::DOCUMENT,
					$this->source->key(),
					$type,
					max( 1, $recent )
				)
			);

			if ( [] === $sequences ) {
				continue;
			}

			$series            = Numbering::series_type( $type );
			$latest[ $series ] = max( $latest[ $series ] ?? 0, ...array_map( 'intval', $sequences ) );
		}

		foreach ( $latest as $type => $number ) {
			if ( $number >= Numbering::next( $type ) ) {
				Numbering::set_next( $type, $number + 1 );
			}
		}
	}

	/**
	 * Take an import back: everything the map says this source made.
	 *
	 * Payments, then documents, then clients — and a client only if nothing
	 * else has been raised for them since, because a client somebody has
	 * started using is no longer the import's to delete.
	 *
	 * @return array{payments: int, documents: int, clients: int, kept_clients: int}
	 */
	public function undo(): array {
		$gone = [
			'payments'     => 0,
			'documents'    => 0,
			'clients'      => 0,
			'kept_clients' => 0,
		];

		do {
			$step = $this->undo_step();

			foreach ( $gone as $what => $count ) {
				$gone[ $what ] = $count + $step[ $what ];
			}
		} while ( ! $step['done'] );

		return $gone;
	}

	/**
	 * Take back some of an import: a few hundred records, in one transaction
	 * for the same reason a batch is. A screen calls this a request at a
	 * time until it says it is done.
	 *
	 * @return array{payments: int, documents: int, clients: int, kept_clients: int, done: bool}
	 */
	public function undo_step( int $limit = 500 ): array {
		global $wpdb;

		$gone = [
			'payments'     => 0,
			'documents'    => 0,
			'clients'      => 0,
			'kept_clients' => 0,
			'done'         => false,
		];

		if ( [] !== ( $rows = $this->map->made( Map::PAYMENT, $limit ) ) ) {
			Transaction::run(
				function () use ( $rows, &$gone ): void {
					foreach ( $rows as $row ) {
						$payment = $this->payments->find( $row['local_id'] );

						if ( $payment instanceof Payment && $this->payments->delete( (int) $payment->id, $payment->document_id ) ) {
							++$gone['payments'];
						}

						$this->map->forget( Map::PAYMENT, $row['source_id'] );
					}
				}
			);

			return $gone;
		}

		if ( [] !== ( $rows = $this->map->made( Map::DOCUMENT, $limit ) ) ) {
			Transaction::run(
				function () use ( $rows, &$gone ): void {
					foreach ( $rows as $row ) {
						// Its history goes with it: the repository's delete takes the events too.
						if ( $this->documents->find( $row['local_id'] ) instanceof Document && $this->documents->delete( $row['local_id'] ) ) {
							++$gone['documents'];
						}

						$this->map->forget( Map::DOCUMENT, $row['source_id'] );
					}
				}
			);

			return $gone;
		}

		if ( [] !== ( $rows = $this->map->made( Map::CLIENT, $limit ) ) ) {
			Transaction::run(
				function () use ( $rows, &$gone, $wpdb ): void {
					foreach ( $rows as $row ) {
						// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table
						$in_use = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE client_id = %d', Schema::table( 'documents' ), $row['local_id'] ) );

						if ( 0 === $in_use && $this->clients->delete( $row['local_id'] ) ) {
							++$gone['clients'];
						} elseif ( $this->clients->find( $row['local_id'] ) instanceof Client ) {
							++$gone['kept_clients'];
						}

						$this->map->forget( Map::CLIENT, $row['source_id'] );
					}
				}
			);

			return $gone;
		}

		$gone['done'] = true;

		return $gone;
	}

	/* -----------------------------------------------------------------------
	 * Clients
	 * -------------------------------------------------------------------- */

	private function client( ClientRecord $record ): string {
		$local = $this->map->find( Map::CLIENT, $record->source_id );

		if ( null !== $local && $this->clients->find( $local ) instanceof Client ) {
			return 'already';
		}

		if ( $this->dry_run ) {
			$this->shadow->put( Map::CLIENT, $record->source_id, 0 );

			return 'made';
		}

		$name = self::fit( $record->name, 255 );

		if ( '' === $name ) {
			/* translators: %s: the record's id in the system it was imported from. */
			$name = sprintf( __( 'Client %s', 'polite-reminder' ), $record->source_id );
		}

		$email   = self::email( $record->email );
		$country = strtoupper( trim( (string) ( $record->address['country'] ?? '' ) ) );

		$saved = $this->clients->save(
			new Client(
				name: $name,
				contact_name: self::nullable( self::fit( (string) $record->contact_name, 255 ) ),
				email: $email,
				phone: self::nullable( self::fit( (string) $record->phone, 64 ) ),
				website: self::nullable( self::fit( (string) $record->website, 255 ) ),
				address: [
					'line1'    => self::nullable( self::fit( (string) ( $record->address['line1'] ?? '' ), 255 ) ),
					'line2'    => self::nullable( self::fit( (string) ( $record->address['line2'] ?? '' ), 255 ) ),
					'city'     => self::nullable( self::fit( (string) ( $record->address['city'] ?? '' ), 128 ) ),
					'region'   => self::nullable( self::fit( (string) ( $record->address['region'] ?? '' ), 128 ) ),
					'postcode' => self::nullable( self::fit( (string) ( $record->address['postcode'] ?? '' ), 32 ) ),
					'country'  => Countries::is_valid( $country ) ? $country : null,
				],
				tax_number: self::nullable( self::fit( (string) $record->tax_number, 64 ) ),
			)
		);

		if ( null === $saved->id || $saved->id <= 0 ) {
			$this->problem( self::CLIENTS, $record->source_id, __( 'Could not be saved.', 'polite-reminder' ), Reason::FAILED );

			return 'skipped';
		}

		$this->stamp( 'clients', $saved->id, $record->created_at );

		foreach ( $record->people as $person ) {
			$address = self::email( $person['email'] ?? null );
			$user_id = isset( $person['wp_user_id'] ) && $person['wp_user_id'] > 0 ? (int) $person['wp_user_id'] : null;

			if ( null === $address && null === $user_id ) {
				continue;
			}

			if ( $this->people->exists( $saved->id, $user_id, $address ) ) {
				continue;
			}

			$this->people->save(
				new Recipient(
					client_id: $saved->id,
					wp_user_id: $user_id,
					email: $address,
					name: self::nullable( self::fit( (string) ( $person['name'] ?? '' ), 255 ) ),
				)
			);
		}

		$this->map->put( Map::CLIENT, $record->source_id, $saved->id );

		return 'made';
	}

	/**
	 * The client a document is for, here.
	 *
	 * A document naming a client that was never brought across — deleted in
	 * the other system, or never set — goes to one stand-in client, made the
	 * first time it is needed, rather than being dropped: the invoice is real
	 * even when who it was for has been lost.
	 */
	private function client_for( DocumentRecord $record ): int {
		$local = $this->map->find( Map::CLIENT, $record->client_source_id );

		if ( null !== $local && $this->clients->find( $local ) instanceof Client ) {
			return $local;
		}

		if ( $this->dry_run && null !== $this->shadow->find( Map::CLIENT, $record->client_source_id ) ) {
			return 0;
		}

		// The document says who it is for itself: made now, and found by every later document of theirs.
		if ( null !== $record->client && '' !== $record->client->source_id && 'made' === $this->client( $record->client ) ) {
			++$this->clients_on_the_way;

			$made = $this->map->find( Map::CLIENT, $record->client->source_id );

			if ( $this->dry_run || null !== $made ) {
				return (int) $made;
			}
		}

		$this->problem(
			DocumentType::ESTIMATE === $record->type ? self::ESTIMATES : self::INVOICES,
			$record->source_id,
			__( 'Its client was not found, so it was filed under "Client not known".', 'polite-reminder' ),
			Reason::NO_CLIENT
		);

		$stand_in = $this->map->find( Map::CLIENT, self::NO_CLIENT );

		if ( null !== $stand_in && $this->clients->find( $stand_in ) instanceof Client ) {
			return $stand_in;
		}

		if ( $this->dry_run ) {
			return 0;
		}

		/* translators: %s: the system records were imported from, e.g. "Sprout Invoices". */
		$saved = $this->clients->save( new Client( name: sprintf( __( 'Client not known (imported from %s)', 'polite-reminder' ), $this->source->label() ) ) );

		$this->map->put( Map::CLIENT, self::NO_CLIENT, (int) $saved->id );

		return (int) $saved->id;
	}

	/* -----------------------------------------------------------------------
	 * Documents
	 * -------------------------------------------------------------------- */

	private function document( DocumentRecord $record ): string {
		$phase = DocumentType::ESTIMATE === $record->type ? self::ESTIMATES : self::INVOICES;
		$local = $this->map->find( Map::DOCUMENT, $record->source_id );

		if ( null !== $local && $this->documents->find( $local ) instanceof Document ) {
			return 'already';
		}

		$currency = strtoupper( trim( $record->currency ) );
		$currency = 3 === strlen( $currency ) ? $currency : Settings::currency();
		$inputs   = $this->lines( $record );
		$status   = DocumentStatus::is_settable( $record->status, $record->type ) ? $record->status : DocumentStatus::DRAFT;
		$number   = DocumentStatus::DRAFT === $status ? '' : self::fit( $record->number, 64 );

		// Something that went out has a number. A source that lost it still names the record somehow.
		if ( '' === $number && DocumentStatus::DRAFT !== $status ) {
			$number = $record->source_id;
		}

		$gross = $this->gross( $inputs, $currency );

		$this->check_total( $phase, $record, $gross, $currency );

		$client_id = $this->client_for( $record );

		if ( $this->dry_run ) {
			// With what would be owing on it, for the payments to take down.
			$this->shadow->put( Map::DOCUMENT, $record->source_id, max( 0, $gross ) );

			// And what it comes to, and whether it has a line at all: the last pass asks both.
			$this->shadow->put( self::NOTED_GROSS, $record->source_id, max( 0, $gross ) );

			if ( [] === $inputs || $record->no_items ) {
				$this->shadow->put( self::NOTED_BARE, $record->source_id, 1 );
			}

			return 'made';
		}

		$parent = $this->map->find( Map::DOCUMENT, $record->parent_source_id );
		$issued = '' !== $number;
		$date   = self::day( $record->issue_date );
		$when   = null === $date ? null : $date . ' 00:00:00';

		$saved = $this->documents->save(
			new Document(
				type: DocumentType::is_valid( $record->type ) ? $record->type : DocumentType::INVOICE,
				status: $status,
				parent_id: null !== $parent && $this->documents->find( $parent ) instanceof Document ? $parent : null,
				client_id: $client_id,
				number: $number,
				number_series: $issued ? Numbering::series( $record->type, $date ) : '',
				number_sequence: $issued ? self::sequence( $number ) : 0,
				currency: $currency,
				issue_date: $date,
				valid_until: DocumentType::ESTIMATE === $record->type ? self::day( $record->valid_until ) : null,
				due_date: DocumentType::ESTIMATE === $record->type ? null : self::day( $record->due_date ),
				reference: self::nullable( self::fit( (string) $record->reference, 191 ) ),
				subject: self::nullable( self::fit( (string) $record->subject, 255 ) ),
				// '' rather than null where the source had none: null means "whatever the settings say", and an imported document says what it said.
				notes: $issued ? self::prose( $record->notes ) : self::nullable( self::prose( $record->notes ) ),
				terms: $issued ? self::prose( $record->terms ) : self::nullable( self::prose( $record->terms ) ),
				sent_at: $issued ? $when : null,
				accepted_at: DocumentStatus::ACCEPTED === $status ? $when : null,
				declined_at: DocumentStatus::DECLINED === $status ? $when : null,
			)
		);

		if ( null === $saved->id || $saved->id <= 0 ) {
			$this->problem( $phase, $record->source_id, __( 'Could not be saved.', 'polite-reminder' ), Reason::FAILED );

			return 'skipped';
		}

		if ( [] !== $inputs ) {
			try {
				$saved = $this->documents->save_lines( $saved, $inputs );
			} catch ( \Throwable $failed ) {
				// Not left behind with no lines: a document that says nothing is worse than one that is missing.
				$this->documents->delete( (int) $saved->id );

				throw $failed;
			}
		}

		$this->stamp( 'documents', (int) $saved->id, $record->created_at ?? $when );

		$said = sprintf(
			/* translators: %s: the system it was imported from, e.g. "Sprout Invoices". */
			__( 'Imported from %s.', 'polite-reminder' ),
			$this->source->label()
		);

		$this->events->record( Event::DOCUMENT, (int) $saved->id, Event::TYPE_NOTE, trim( $said . ' ' . $record->remark ), EventStore::NOBODY );
		$this->map->put( Map::DOCUMENT, $record->source_id, (int) $saved->id );

		return 'made';
	}

	/**
	 * A record's lines as this plugin's own.
	 *
	 * @return LineInput[]
	 */
	private function lines( DocumentRecord $record ): array {
		$inputs = [];

		foreach ( $record->lines as $line ) {
			$rate = Decimal::is_valid( $line->tax_rate ) ? $line->tax_rate : '0';
			$name = $line->tax_name;
			$id   = null;

			if ( Decimal::to_minor( $rate, Totals::RATE_SCALE ) > 0 ) {
				$known = $this->tax_rate( $rate );
				$id    = $known['id'] ?? null;
				/* translators: %s: a tax percentage, e.g. 20. */
				$name ??= $known['name'] ?? sprintf( __( 'Tax %s%%', 'polite-reminder' ), Decimal::tidy( $rate ) );
			}

			$discount = Decimal::is_valid( $line->discount_percent ) ? $line->discount_percent : '0';

			$inputs[] = new LineInput(
				description: RichText::clean( $line->description ),
				quantity: Decimal::is_valid( $line->quantity ) ? $line->quantity : '1',
				unit_rate: Decimal::is_valid( $line->unit_rate ) ? $line->unit_rate : '0',
				unit: self::nullable( self::fit( (string) $line->unit, 32 ) ),
				discount_type: Decimal::to_minor( $discount, Totals::RATE_SCALE ) > 0 ? LineInput::DISCOUNT_PERCENT : LineInput::DISCOUNT_NONE,
				discount_percent: $discount,
				tax_rate_id: $id,
				tax_rate: $rate,
				tax_name: null === $name ? null : self::fit( $name, 100 ),
			);
		}

		return $inputs;
	}

	/**
	 * A tax rate already set up here at this percentage, so imported lines
	 * are taxed under the name the business uses.
	 *
	 * @return array{id: int, name: string}|null
	 */
	private function tax_rate( string $rate ): ?array {
		$this->tax_rates ??= ( new TaxRateRepository() )->all();

		$wanted = Decimal::to_minor( $rate, Totals::RATE_SCALE );

		foreach ( $this->tax_rates as $known ) {
			if ( Decimal::is_valid( $known['rate'] ) && Decimal::to_minor( $known['rate'], Totals::RATE_SCALE ) === $wanted ) {
				return [
					'id'   => $known['id'],
					'name' => $known['name'],
				];
			}
		}

		return null;
	}

	/**
	 * What the lines add up to, in minor units, worked out as every document
	 * here is.
	 *
	 * @param LineInput[] $inputs
	 */
	private function gross( array $inputs, string $currency ): int {
		$rows = array_map(
			static fn( LineInput $input ): array => [
				'input'  => $input,
				'totals' => Totals::for_line( $input, $currency ),
			],
			array_values( array_filter( $inputs, static fn( LineInput $input ): bool => ! $input->is_empty() ) )
		);

		return (int) Totals::for_document( $rows, $currency )['gross'];
	}

	/**
	 * Say so when our total and the other system's disagree.
	 *
	 * Worked out before anything is saved, so a dry run reports it too.
	 */
	private function check_total( string $phase, DocumentRecord $record, int $ours, string $currency ): void {
		if ( null === $record->expected_total || ! Decimal::is_valid( $record->expected_total ) ) {
			return;
		}

		$theirs = Decimal::to_minor( $record->expected_total, Money::exponent( $currency ) );

		if ( $ours === $theirs ) {
			return;
		}

		// A source that cannot say which of two figures it kept: either is a match, and the nearer is the one to quote.
		foreach ( $record->or_total as $other ) {
			if ( ! Decimal::is_valid( (string) $other ) ) {
				continue;
			}

			$other = Decimal::to_minor( (string) $other, Money::exponent( $currency ) );

			if ( $other === $ours ) {
				return;
			}

			$theirs = abs( $other - $ours ) < abs( $theirs - $ours ) ? $other : $theirs;
		}

		$this->problem(
			$phase,
			$record->source_id,
			sprintf(
				/* translators: 1: a document number, 2: the total worked out here, 3: the total the other system showed. */
				__( '%1$s adds up to %2$s here; it was %3$s there.', 'polite-reminder' ),
				'' !== $record->number ? $record->number : $record->source_id,
				( new Money( $ours, $currency ) )->format(),
				( new Money( $theirs, $currency ) )->format()
			),
			Reason::TOTAL
		);
	}

	/* -----------------------------------------------------------------------
	 * Payments
	 * -------------------------------------------------------------------- */

	private function payment( PaymentRecord $record ): string {
		$local = $this->map->find( Map::PAYMENT, $record->source_id );

		if ( null !== $local && $this->payments->find( $local ) instanceof Payment ) {
			return 'already';
		}

		$document_id = $this->map->find( Map::DOCUMENT, $record->document_source_id );
		$document    = null === $document_id ? null : $this->documents->find( $document_id );

		if ( ! $document instanceof Document ) {
			// In a dry run nothing was made, so there is nothing to find: go by what would have been.
			$owing = $this->dry_run ? $this->shadow->find( Map::DOCUMENT, $record->document_source_id ) : null;

			if ( null !== $owing ) {
				if ( ! Decimal::is_valid( $record->amount ) ) {
					$this->problem( self::PAYMENTS, $record->source_id, __( 'Its amount could not be read.', 'polite-reminder' ), Reason::UNREADABLE );

					return 'skipped';
				}

				$paying = Decimal::to_minor( $record->amount, Money::exponent( Settings::currency() ) );

				$this->shadow->put( Map::DOCUMENT, $record->document_source_id, max( 0, $owing - $paying ) );
				// And all that was paid, past what was owing: the last pass asks whether it is more than the document comes to.
				$this->shadow->put( self::NOTED_PAID, $record->document_source_id, max( 0, (int) $this->shadow->find( self::NOTED_PAID, $record->document_source_id ) + $paying ) );

				return 'made';
			}

			$this->problem( self::PAYMENTS, $record->source_id, __( 'The invoice it paid was not imported, so neither was it.', 'polite-reminder' ), Reason::NO_DOCUMENT );

			return 'skipped';
		}

		if ( ! Decimal::is_valid( $record->amount ) ) {
			$this->problem( self::PAYMENTS, $record->source_id, __( 'Its amount could not be read.', 'polite-reminder' ), Reason::UNREADABLE );

			return 'skipped';
		}

		$amount = Decimal::to_minor( $record->amount, Money::exponent( $document->currency ) );

		if ( 0 === $amount ) {
			return 'skipped';
		}

		if ( $this->dry_run ) {
			return 'made';
		}

		// Not announced: an import emails nobody.
		$saved = $this->payments->add(
			new Payment(
				document_id: (int) $document->id,
				amount: $amount,
				paid_on: self::day( $record->paid_on ) ?? $document->issue_date,
				method: Payment::is_valid_method( $record->method ) ? $record->method : Payment::OTHER,
				reference: self::fit( $record->reference, 191 ),
				note: self::nullable( sanitize_textarea_field( (string) $record->note ) ),
			),
			[],
			false
		);

		if ( ! $saved instanceof Payment ) {
			$this->problem( self::PAYMENTS, $record->source_id, __( 'Could not be saved.', 'polite-reminder' ), Reason::FAILED );

			return 'skipped';
		}

		$this->map->put( Map::PAYMENT, $record->source_id, (int) $saved->id );

		return 'made';
	}

	/**
	 * Settle what the other system counted as paid.
	 *
	 * Paid is worked out here from the payments, so an invoice the other
	 * system marked paid with less recorded against it than its total would
	 * arrive as part paid and, in time, overdue — years of settled invoices
	 * turning red on the day of the import. The difference is recorded as one
	 * payment that says what it is, and reported, so the books show the
	 * invoice as the business last knew it: paid.
	 */
	private function settle( DocumentRecord $record ): string {
		$over = $this->paid_over( $record );

		if ( null !== $over ) {
			return $over;
		}

		if ( ! $record->settled ) {
			return 'already';
		}

		$source_id = 'settle:' . $record->source_id;

		if ( null !== $this->map->find( Map::PAYMENT, $source_id ) ) {
			return 'already';
		}

		$document_id = $this->map->find( Map::DOCUMENT, $record->source_id );
		$document    = null === $document_id ? null : $this->documents->find( $document_id );

		// In a dry run of something not yet imported there is no document: go by what would be owing on it.
		$owing = ! $document instanceof Document && $this->dry_run ? $this->shadow->find( Map::DOCUMENT, $record->source_id ) : null;

		if ( null === $owing && ( ! $document instanceof Document || $document->balance() <= 0 ) ) {
			return 'already';
		}

		if ( 0 === $owing ) {
			return 'already';
		}

		$currency = strtoupper( trim( $record->currency ) );
		$currency = 3 === strlen( $currency ) ? $currency : Settings::currency();

		$this->problem(
			self::SETTLE,
			$record->source_id,
			sprintf(
				/**
				 * Filters the sentence the import report uses for a document
				 * that was called paid with less than its total recorded.
				 *
				 * @param string $sentence With %1$s for the number, %2$s the amount and %3$s the system it came from.
				 * @param string $type     The document's type.
				 */
				(string) apply_filters(
					'polite_reminder_import_settled_sentence',
					/* translators: 1: a document number, 2: an amount of money, 3: the system it was imported from. */
					__( '%1$s was marked paid in %3$s with %2$s of it not recorded as a payment. That amount has been added as a payment so it stays paid.', 'polite-reminder' ),
					(string) $record->type
				),
				$document instanceof Document ? $document->number : ( '' !== $record->number ? $record->number : $record->source_id ),
				$document instanceof Document
					? ( new Money( $document->balance(), $document->currency ) )->format()
					: ( new Money( (int) $owing, $currency ) )->format(),
				$this->source->label()
			),
			Reason::SETTLED
		);

		if ( $this->dry_run || ! $document instanceof Document ) {
			return 'made';
		}

		$latest = $this->payments->latest_for( (int) $document->id );

		/*
		 * The day of the last payment it does have; failing that the day it
		 * was due — for a type that is not a bill, which nothing is due on,
		 * the day it was raised. Never a day that has not come: something marked paid
		 * before it fell due was dated next week, and money cannot have
		 * moved then.
		 */
		$on    = $latest?->paid_on ?? ( DocumentType::is_bill( $document->type ) ? $document->due_date : null ) ?? $document->issue_date;
		$today = (string) wp_date( 'Y-m-d' );

		if ( null !== $on && $on > $today ) {
			$on = null !== $document->issue_date && $document->issue_date <= $today ? $document->issue_date : $today;
		}

		$saved = $this->payments->add(
			new Payment(
				document_id: (int) $document->id,
				amount: $document->balance(),
				paid_on: $on,
				method: Payment::OTHER,
				/* translators: %s: the system it was imported from. */
				note: sprintf( __( 'Marked as paid in %s. No payment was recorded there for this amount.', 'polite-reminder' ), $this->source->label() ),
			),
			[],
			false
		);

		if ( ! $saved instanceof Payment ) {
			return 'skipped';
		}

		$this->map->put( Map::PAYMENT, $source_id, (int) $saved->id );

		return 'made';
	}

	/**
	 * A document with more paid against it than it comes to.
	 *
	 * Two different things arrive looking like this, and the first rehearsal
	 * with real records had 133 of them, a million over between them.
	 *
	 * **One with no line items that the other system counted paid** lost
	 * what it said: nothing to add up — or only what a reader made of the
	 * figures beside it, its shipping — and money against it, nearly always
	 * the balancing payment the other system itself made when somebody
	 * marked it paid, which is what it came to on that day. Left as it is,
	 * it is an invoice for nothing with thousands paid, the client's
	 * statement says the business owes them the lot, and what was invoiced
	 * is short by it for good. So it is given one line for the rest of what
	 * was paid, saying what it is, and is reported: the same reasoning as
	 * the payment that settles one marked paid, the other way round. It is
	 * untaxed, since nothing says what the tax was.
	 *
	 * **Anything else paid past its total** was that way in the other
	 * system — a payment entered twice, an invoice cut down after it was
	 * paid — and which figure is the wrong one is the business's to say. It
	 * is imported as it was and reported, so there is a list to go through.
	 *
	 * @return string|null What became of it, or null where there is nothing over.
	 */
	private function paid_over( DocumentRecord $record ): ?string {
		$document_id = $this->map->find( Map::DOCUMENT, $record->source_id );
		$document    = null === $document_id ? null : $this->documents->find( $document_id );

		if ( $document instanceof Document ) {
			$gross    = $document->gross_total;
			$paid     = $document->paid_total;
			$lines    = $this->documents->lines( (int) $document->id );
			$bare     = [] === $lines || $record->no_items;
			$currency = $document->currency;
			$number   = '' !== $document->number ? $document->number : $record->source_id;
		} elseif ( $this->dry_run && null !== $this->shadow->find( self::NOTED_GROSS, $record->source_id ) ) {
			// Nothing was made, so go by what was noted of it.
			$gross    = (int) $this->shadow->find( self::NOTED_GROSS, $record->source_id );
			$paid     = (int) $this->shadow->find( self::NOTED_PAID, $record->source_id );
			$bare     = null !== $this->shadow->find( self::NOTED_BARE, $record->source_id );
			$currency = strtoupper( trim( $record->currency ) );
			$currency = 3 === strlen( $currency ) ? $currency : Settings::currency();
			$number   = '' !== $record->number ? $record->number : $record->source_id;
		} else {
			return null;
		}

		if ( $paid <= $gross ) {
			return null;
		}

		if ( ! ( $record->settled && $bare ) ) {
			$this->problem(
				self::SETTLE,
				$record->source_id,
				sprintf(
					/* translators: 1: a document number, 2: an amount of money, 3: the system it was imported from. */
					__( '%1$s has %2$s more recorded as paid in %3$s than it comes to. It has been imported as it was.', 'polite-reminder' ),
					$number,
					( new Money( $paid - $gross, $currency ) )->format(),
					$this->source->label()
				),
				Reason::OVERPAID
			);

			return 'already';
		}

		$this->problem(
			self::SETTLE,
			$record->source_id,
			sprintf(
				/* translators: 1: a document number, 2: the system it was imported from, 3: an amount of money. */
				__( '%1$s was marked paid in %2$s and has no line items there. One line for %3$s has been added, so it comes to what was paid.', 'polite-reminder' ),
				$number,
				$this->source->label(),
				( new Money( $paid - $gross, $currency ) )->format()
			),
			Reason::NO_LINES
		);

		if ( $this->dry_run || ! $document instanceof Document ) {
			return 'made';
		}

		// After whatever lines it has, which are saved again as they are: the lines are replaced whole.
		$this->documents->save_lines(
			$document,
			array_merge(
				array_map( static fn( $line ): LineInput => $line->input, $lines ),
				[
					new LineInput(
						/* translators: %s: the system it was imported from. */
						description: sprintf( __( 'Line items were not held in %s. This line brings the total to what was paid.', 'polite-reminder' ), $this->source->label() ),
						quantity: '1',
						unit_rate: ( new Money( $paid - $gross, $currency ) )->amount(),
					),
				]
			)
		);

		$this->events->record(
			Event::DOCUMENT,
			(int) $document->id,
			Event::TYPE_NOTE,
			/* translators: %s: the system it was imported from. */
			sprintf( __( 'It had no line items in %s. One line was added when it was imported, so it comes to what was paid.', 'polite-reminder' ), $this->source->label() ),
			EventStore::NOBODY
		);

		return 'made';
	}

	/* -----------------------------------------------------------------------
	 * Small things
	 * -------------------------------------------------------------------- */

	private function problem( string $kind, string $source_id, string $message, string $code ): void {
		$this->problems[] = [
			'kind'      => $kind,
			'source_id' => $source_id,
			'code'      => $code,
			'message'   => $message,
		];
	}

	/**
	 * Date a row when the record was made, not when it was imported, so "client
	 * since" and the order of a list are the business's own history.
	 */
	private function stamp( string $table, int $id, ?string $created_at ): void {
		global $wpdb;

		$stamp = null === $created_at ? '' : trim( $created_at );

		if ( 1 !== preg_match( '/^\d{4}-\d{2}-\d{2}( \d{2}:\d{2}:\d{2})?$/', $stamp ) || str_starts_with( $stamp, '0000' ) ) {
			return;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table
		$wpdb->update( Schema::table( $table ), [ 'created_at' => 10 === strlen( $stamp ) ? $stamp . ' 00:00:00' : $stamp ], [ 'id' => $id ] );
	}

	/** The running number in a printed one: "INV-0042" is 42, "2019-7" is 7. */
	private static function sequence( string $number ): int {
		return 1 === preg_match( '/(\d{1,15})\D*$/', $number, $found ) ? (int) $found[1] : 0;
	}

	/** A date as Y-m-d, or null when it is not one. */
	private static function day( ?string $date ): ?string {
		$date = null === $date ? '' : substr( trim( $date ), 0, 10 );

		if ( 1 !== preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/', $date, $parts ) ) {
			return null;
		}

		return (int) $parts[1] >= 1970 && checkdate( (int) $parts[2], (int) $parts[3], (int) $parts[1] ) ? $date : null;
	}

	/**
	 * Notes or terms as the editor here would have stored them: the
	 * formatting this plugin keeps, and none it does not. Another system's
	 * terms can be a page of its own markup — tables, rules, inline styles.
	 */
	private static function prose( ?string $html ): string {
		$html = trim( (string) $html );

		if ( '' === $html ) {
			return '';
		}

		// Cells and rows become breaks first, or a table's words run together when its tags are dropped.
		$html = (string) preg_replace( '#</(td|th)>\s*<(td|th)\b[^>]*>#i', ' ', $html );
		$html = (string) preg_replace( '#</tr>|<hr\b[^>]*>#i', '<br>', $html );

		return RichText::clean( $html );
	}

	private static function email( ?string $email ): ?string {
		$email = trim( (string) $email );

		return '' !== $email && false !== is_email( $email ) ? self::fit( $email, 255 ) : null;
	}

	/** A line of plain text, as this plugin's own forms keep one (no tags, no breaks), cut to the column. */
	private static function fit( string $value, int $length ): string {
		return mb_substr( sanitize_text_field( $value ), 0, $length );
	}

	private static function nullable( string $value ): ?string {
		return '' === trim( $value ) ? null : $value;
	}
}
