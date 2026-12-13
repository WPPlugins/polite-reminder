<?php
/**
 * Activation and migrations.
 *
 * @package PoliteReminder
 */

declare( strict_types=1 );

namespace PoliteReminder\Install;

use PoliteReminder\Domain\Client;
use PoliteReminder\Domain\Document;
use PoliteReminder\Domain\DocumentStatus;
use PoliteReminder\Domain\DocumentType;
use PoliteReminder\Domain\Event;
use PoliteReminder\Domain\MatchKey;
use PoliteReminder\Support\Autoload;
use PoliteReminder\Support\PublicLink;
use PoliteReminder\Support\Settings;
use PoliteReminder\Repository\ClientRepository;
use PoliteReminder\Repository\DocumentRepository;

defined( 'ABSPATH' ) || exit;

/**
 * Owns every change to the database.
 */
final class Installer {

	/** How long a first install waits for another request that is already making the tables, in seconds. */
	private const FIRST_INSTALL_WAIT = 10;

	private const VERSION_OPTION = 'polite_reminder_db_version';

	/** Which build of MatchKey the stored keys were made with. */
	private const MATCH_KEY_OPTION = 'polite_reminder_match_key_version';

	/** Why the tables could not be made, while they cannot: shown to whoever manages the plugin. */
	public const ERROR_OPTION = 'polite_reminder_install_error';

	/** The notifications a new install starts with on. */
	public const ON_FROM_THE_START = [ 'estimate_sent', 'invoice_sent', 'estimate_accepted' ];

	/**
	 * Runs on activation.
	 */
	public static function activate(): void {
		self::maybe_upgrade();

		// So the next admin page is Getting started — see Menu::welcome_once().
		update_option( \PoliteReminder\Admin\Menu::WELCOME_OPTION, 1, false );
	}

	/**
	 * Brings the schema up to what this code expects.
	 *
	 * Safe to call on every request: it reads one autoloaded option and
	 * returns immediately unless the stored version is behind. Called on boot
	 * as well as on activation, because plenty of installs are updated by
	 * uploading files over the top, which never fires the activation hook.
	 */
	public static function maybe_upgrade(): bool {
		// Read on every request, front end included.
		Autoload::ensure( [ self::VERSION_OPTION, self::MATCH_KEY_OPTION, PublicLink::FORMER_BASES, \PoliteReminder\Admin\Screen\Settings::TESTED_OPTION ] );

		$installed = (int) get_option( self::VERSION_OPTION, 0 );

		// Checked before the early return: the way match keys are built can
		// change without the schema changing, and when it does every stored
		// key has to be rebuilt or old rows stop matching new ones.
		self::maybe_rebuild_match_keys();
		self::maybe_split_wording();

		if ( $installed >= Schema::VERSION ) {
			return false;
		}

		/*
		 * One request at a time. Two arriving together after an update both
		 * saw the old version and both ran every step, and several steps move
		 * rows — notes into the history, events into the trail — so the second
		 * pass copied them again. The lock is not waited on: a request that
		 * finds the upgrade under way carries on, and the next one finds it
		 * done.
		 */
		global $wpdb;

		/*
		 * Except on a first install, where there is nothing to carry on with:
		 * the tables are not there until the request making them has finished,
		 * so this one waits for it, a few seconds at most. Not once the
		 * database has refused a table, though: every request tries again
		 * then, and they would only queue behind each other's failed tries.
		 */
		$lock = self::upgrade_lock();
		$wait = 0 === $installed && ! is_array( get_option( self::ERROR_OPTION ) ) ? self::FIRST_INSTALL_WAIT : 0;

		$quiet = $wpdb->suppress_errors();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a lock, not data
		$held = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK( %s, %d )', $lock, $wait ) );
		$wpdb->suppress_errors( $quiet );

		/*
		 * 0 is another request holding it. No answer at all is a server with
		 * no such lock to give (some clustered databases): the install goes
		 * ahead without one there, since waiting for a lock that never comes
		 * would mean never installing, and saying nothing about it.
		 */
		if ( null !== $held && 1 !== (int) $held ) {
			return false;
		}

		try {
			// Read again, from the table: the request that held the lock may have just finished.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the cache is what must be bypassed
			$installed = (int) $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", self::VERSION_OPTION ) );

			if ( $installed >= Schema::VERSION ) {
				// Both: an option not there a moment ago is remembered as missing, apart from the autoloaded set.
				wp_cache_delete( 'alloptions', 'options' );
				wp_cache_delete( 'notoptions', 'options' );

				return false;
			}

			return self::upgrade_from( $installed );
		} finally {
			if ( null !== $held ) {
				$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK( %s )', $lock ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- a lock, not data
			}
		}
	}

	/**
	 * The upgrade lock's name, which is this site's alone.
	 *
	 * A lock's name belongs to the whole database server, not to one
	 * database. Under one name for everybody, two sites on a server that
	 * switched the plugin on in the same second shared it: the second found
	 * it taken, left the install to "the request doing it", and ran without
	 * its tables. The database's name and the table prefix tell one site
	 * from another, and one site of a network from the next.
	 */
	public static function upgrade_lock(): string {
		global $wpdb;

		return 'polite_reminder_upgrade_' . md5( ( defined( 'DB_NAME' ) ? (string) DB_NAME : '' ) . '|' . $wpdb->prefix );
	}

	/**
	 * Whether every table is there to be used. Not while the database is
	 * refusing one: then the plugin says so (notice()) and does nothing
	 * else, rather than query a table that is not there on every page.
	 *
	 * Nor while nothing has been installed at all, which is a request that
	 * arrived while another was still making the tables and gave up waiting
	 * for it: the next one finds them made.
	 */
	public static function ready(): bool {
		$installed = (int) get_option( self::VERSION_OPTION, 0 );

		if ( $installed >= Schema::VERSION ) {
			return true;
		}

		return $installed > 0 && ! is_array( get_option( self::ERROR_OPTION ) );
	}

	/** Says which tables the database refused, while it refuses them. */
	public static function notice(): void {
		$problem = get_option( self::ERROR_OPTION );

		if ( ! is_array( $problem ) || ! current_user_can( \PoliteReminder\Admin\Menu::CAPABILITY ) ) {
			return;
		}

		printf(
			'<div class="notice notice-error"><p>%1$s</p>%2$s</div>',
			esc_html(
				sprintf(
					/* translators: %s: the names of the database tables. */
					__( 'Polite Reminder could not create its database tables: %s.', 'polite-reminder' ),
					implode( ', ', array_map( 'strval', (array) ( $problem['tables'] ?? [] ) ) )
				)
			),
			'' !== (string) ( $problem['error'] ?? '' ) ? '<p><code>' . esc_html( (string) $problem['error'] ) . '</code></p>' : ''
		);
	}

	/**
	 * The tables Schema describes that the database does not have.
	 *
	 * @return string[]
	 */
	private static function missing_tables(): array {
		global $wpdb;

		$missing = [];

		foreach ( Schema::statements() as $statement ) {
			if ( 1 !== preg_match( '/CREATE TABLE\s+`?([A-Za-z0-9_]+)`?/', $statement, $match ) ) {
				continue;
			}

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- whether the table exists now, not a cached answer.
			if ( $match[1] !== $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $match[1] ) ) ) ) {
				$missing[] = $match[1];
			}
		}

		return $missing;
	}

	/**
	 * The clients' email index held the whole address, 255 characters,
	 * which is more than an older MySQL allows in one index at four bytes a
	 * character (767 bytes). Dropped here so dbDelta makes it again on the
	 * first 191 characters: dbDelta cannot change an index, only add one.
	 */
	private static function shorten_the_email_index(): void {
		global $wpdb;

		$table = Schema::table( 'clients' );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a one-off upgrade step.
		$index = $wpdb->get_row( $wpdb->prepare( 'SHOW INDEX FROM %i WHERE Key_name = %s', $table, 'email' ) );

		if ( null !== $index && null === $index->Sub_part ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- MySQL's column name.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- dbDelta cannot change an index.
			$wpdb->query( $wpdb->prepare( 'ALTER TABLE %i DROP INDEX email', $table ) );
		}
	}

	/** Every step from the version installed to this one. */
	private static function upgrade_from( int $installed ): bool {
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		if ( $installed > 0 && $installed < 47 ) {
			self::shorten_the_email_index();
		}

		global $wpdb;

		/*
		 * A table the server refuses is said once, on the admin's screens
		 * (below), not printed into whatever page was loading.
		 */
		$quiet = $wpdb->suppress_errors();
		$error = '';

		foreach ( Schema::statements() as $statement ) {
			dbDelta( $statement );

			if ( '' !== (string) $wpdb->last_error ) {
				$error = (string) $wpdb->last_error;
			}
		}

		$wpdb->suppress_errors( $quiet );

		/*
		 * Nothing is recorded, and no step runs, until every table is there.
		 * A table the server refused stays missing otherwise, with the version
		 * saying it was made; this way the next request tries again, and the
		 * admin is told why in the meantime.
		 */
		$missing = self::missing_tables();

		if ( [] !== $missing ) {
			update_option(
				self::ERROR_OPTION,
				[
					'tables' => $missing,
					'error'  => $error,
				],
				false
			);

			return false;
		}

		delete_option( self::ERROR_OPTION );

		if ( $installed < 3 ) {
			self::move_notes_into_history();
		}

		if ( $installed < 6 ) {
			self::rename_document_statuses();
		}

		if ( $installed < 10 ) {
			self::give_lines_an_identity();
		}

		if ( $installed < 16 ) {
			self::move_client_events_into_the_trail();
		}

		if ( $installed < 18 ) {
			self::give_documents_an_address();
		}

		if ( $installed < 19 ) {
			self::number_what_has_gone_out();
		}

		if ( $installed < 22 ) {
			self::split_the_accept_action();
		}

		if ( $installed < 23 ) {
			self::forget_payments_against_nothing();
		}

		if ( $installed < 24 ) {
			self::unflatten_frozen_addresses();
		}

		if ( $installed < 25 ) {
			self::unpay_what_was_never_paid();
		}

		if ( $installed < 28 ) {
			self::file_payments_under_payments();
		}

		/*
		 * Again, because 28 shipped filing a removed payment as a credit and
		 * that was wrong: a credit is money that went back to the client, and
		 * a removal says the money was never there. An install that upgraded
		 * in between has entries saying a refund nobody was paid.
		 */
		if ( $installed < 29 ) {
			self::file_payments_under_payments();
		}

		if ( $installed < 30 ) {
			self::rename_corrections();
		}

		if ( $installed < 31 ) {
			self::forget_theme_choices();
		}

		if ( $installed < 32 ) {
			self::drop_client_currency();
		}

		if ( $installed < 33 ) {
			self::drop_delivery_address();
		}

		if ( $installed < 35 ) {
			self::drop_prices_include_tax();
		}

		if ( $installed < 36 ) {
			self::seed_tax_rates();
		}

		if ( $installed < 38 ) {
			self::put_main_contacts_on_people();
		}

		if ( $installed > 0 && $installed < 41 ) {
			self::keep_british_defaults();
		}

		if ( 0 === $installed ) {
			self::start_with_notifications_on();
		}

		update_option( self::VERSION_OPTION, Schema::VERSION, true );

		/**
		 * Fires after the schema has been created or upgraded.
		 *
		 * @param int $version The schema version now installed.
		 */
		do_action( 'polite_reminder_schema_upgraded', Schema::VERSION );

		return true;
	}

	/**
	 * Give every existing line a uid.
	 *
	 * A line's row id does not survive a save: the lines are replaced
	 * wholesale every time, so anything hung off one would be orphaned by
	 * the next press of Save. The uid does survive, because the form carries
	 * it back.
	 */
	/**
	 * Client history into the trail that now holds everything.
	 *
	 * Copied, not moved. The old table is left exactly as it was: an upgrade
	 * that goes wrong halfway must not be an upgrade that has eaten somebody's
	 * history, and a table nobody reads costs nothing to keep.
	 *
	 * Row by row, and skipping what is already there. The first version of
	 * this refused to run at all if the new table held any client entry, on
	 * the grounds that it must have run already — and on the machine it was
	 * written on it had not: the table was created by one release and the
	 * migration written into the next, so the version had already moved past
	 * it and thirteen entries were quietly left behind. A copy that is safe to
	 * run twice needs no such guess, and this one matches on when a thing
	 * happened and what it said — including, and this cost three entries, what
	 * it changed. Matching on time and body alone folded three edits made in
	 * the same second into one, because a change entry says nothing in its
	 * body: everything that tells one apart from another is in its payload.
	 *
	 * In PHP rather than as INSERT ... SELECT ... WHERE NOT EXISTS, because
	 * MySQL will not let a subquery read the table being inserted into. The
	 * volumes here are a history, not a log — tens of rows, occasionally
	 * hundreds.
	 */
	private static function move_client_events_into_the_trail(): void {
		global $wpdb;

		$trail = Schema::table( 'events' );
		$old   = Schema::table( 'client_events' );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a one-off upgrade step
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $old ) ) !== $old ) {
			return;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a one-off upgrade step
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i ORDER BY id ASC', $old ), ARRAY_A ) ?: [];

		if ( [] === $rows ) {
			return;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a one-off upgrade step
		$there = $wpdb->get_results(
			$wpdb->prepare( 'SELECT subject_id, type, created_at, body, changes FROM %i WHERE subject_type = %s', $trail, 'client' ),
			ARRAY_A
		) ?: [];

		$seen = [];

		foreach ( $there as $row ) {
			$seen[ self::event_key( $row ) ] = true;
		}

		foreach ( $rows as $row ) {
			$key = self::event_key( $row + [ 'subject_id' => $row['client_id'] ] );

			if ( isset( $seen[ $key ] ) ) {
				continue;
			}

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
			$wpdb->insert(
				$trail,
				[
					'subject_type' => 'client',
					'subject_id'   => (int) $row['client_id'],
					'user_id'      => null === $row['user_id'] ? null : (int) $row['user_id'],
					'type'         => (string) $row['type'],
					'body'         => $row['body'],
					'changes'      => $row['changes'],
					'created_at'   => $row['created_at'],
				]
			);

			$seen[ $key ] = true;
		}
	}

	/**
	 * What makes one recorded event the same as another.
	 *
	 * Not the id: the two tables number their rows separately, and the whole
	 * question is whether this entry has already been carried across. So:
	 * whose it is, what kind it is, when it happened, and everything it said —
	 * both the sentence and the list of fields, because a change entry has no
	 * sentence and three of them in one second are three different edits.
	 *
	 * @param array<string, mixed> $row
	 */
	private static function event_key( array $row ): string {
		return implode(
			'|',
			[
				(int) ( $row['subject_id'] ?? 0 ),
				(string) ( $row['type'] ?? '' ),
				(string) ( $row['created_at'] ?? '' ),
				md5( (string) ( $row['body'] ?? '' ) . '/' . (string) ( $row['changes'] ?? '' ) ),
			]
		);
	}

	private static function give_lines_an_identity(): void {
		global $wpdb;

		$lines = Schema::table( 'document_lines' );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a one-off upgrade step
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT id FROM %i WHERE uid IS NULL OR uid = ''", $lines ), ARRAY_A );

		foreach ( (array) $rows as $row ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a one-off upgrade step
			$wpdb->update( $lines, [ 'uid' => bin2hex( random_bytes( 16 ) ) ], [ 'id' => (int) $row['id'] ], [ '%s' ], [ '%d' ] );
		}
	}

	/**
	 * Bring stored statuses in line with what they are now called.
	 *
	 * "Sent" described what we did; "pending" describes what is being waited
	 * for, which is the more useful thing for a status to say. "Cancelled"
	 * became "archived". Renaming in the code alone would leave every existing
	 * document in a state nothing recognises — shown nowhere, filterable by
	 * nothing, and impossible to set back.
	 */
	private static function rename_document_statuses(): void {
		global $wpdb;

		$documents = Schema::table( 'documents' );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a one-off upgrade step
		$columns = $wpdb->get_col( $wpdb->prepare( 'SHOW COLUMNS FROM %i', $documents ) );

		if ( ! in_array( 'status', (array) $columns, true ) ) {
			return;
		}

		foreach (
			[
				'sent'      => DocumentStatus::PENDING,
				'cancelled' => DocumentStatus::ARCHIVED,
			] as $was => $now
		) {
			$wpdb->update( $documents, [ 'status' => $now ], [ 'status' => $was ] ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a one-off upgrade step
		}
	}

	/**
	 * Rebuild every match key when the way they are built has changed.
	 *
	 * Covers both the first run — where clients that existed before the
	 * columns did would otherwise be invisible to duplicate detection, which
	 * is precisely the wrong half — and every later change to the reduction.
	 */
	/**
	 * The one set of notes and terms becomes two.
	 *
	 * An estimate is offered on different words from the ones an invoice is
	 * billed on, and for as long as they shared a field a business could have
	 * one or the other. Splitting them would silently empty the invoice's
	 * side on every install that had written any, so what was there is copied
	 * to both — which is what it was already printing on both.
	 *
	 * The old key is left where it is rather than deleted. It is the fallback
	 * the getters read when neither new one is set, so an install that skips
	 * this — restored from a backup, say — still prints what it always did.
	 */
	private static function maybe_split_wording(): void {
		$settings = Settings::all();
		$write    = [];

		foreach ( [ 'notes', 'terms' ] as $field ) {
			$shared = trim( (string) ( $settings[ 'default_' . $field ] ?? '' ) );

			if ( '' === $shared ) {
				continue;
			}

			foreach ( [ 'estimate', 'invoice' ] as $kind ) {
				$key = $kind . '_' . $field;

				// Only where nothing has been said since, so a business that
				// has already separated them is not written over.
				if ( '' === trim( (string) ( $settings[ $key ] ?? '' ) ) ) {
					$write[ $key ] = $shared;
				}
			}
		}

		if ( [] !== $write ) {
			Settings::update( $write );
		}
	}

	private static function maybe_rebuild_match_keys(): void {
		if ( (int) get_option( self::MATCH_KEY_OPTION, 0 ) === MatchKey::VERSION ) {
			return;
		}

		// The columns have to exist before they can be filled; on a first
		// install the schema below creates them and this runs next time.
		global $wpdb;

		// Asked quietly: on a first install, and after Delete everything, there is no table yet, and that is not an error to log.
		$shown   = $wpdb->suppress_errors();
		$columns = $wpdb->get_col( $wpdb->prepare( 'SHOW COLUMNS FROM %i', Schema::table( 'clients' ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a one-off upgrade check

		$wpdb->suppress_errors( $shown );

		if ( ! in_array( 'name_key', (array) $columns, true ) ) {
			return;
		}

		self::build_match_keys();

		update_option( self::MATCH_KEY_OPTION, MatchKey::VERSION, true );
	}

	/**
	 * Write name_key and tax_key for every client from its current name.
	 */
	private static function build_match_keys(): void {
		global $wpdb;

		$clients = Schema::table( 'clients' );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a one-off upgrade step
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT id, name, tax_number FROM %i', $clients ), ARRAY_A ) ?: [];

		foreach ( $rows as $row ) {
			$wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a one-off upgrade step
				$clients,
				[
					'name_key' => MatchKey::for_name( $row['name'] ?? null ),
					'tax_key'  => MatchKey::for_tax_number( $row['tax_number'] ?? null ),
				],
				[ 'id' => (int) $row['id'] ]
			);
		}
	}

	/**
	 * Carry any note written before there was a history into it.
	 *
	 * Notes used to be one overwritable field on the client. Leaving them
	 * behind in a column nothing reads any more would lose them silently,
	 * which is exactly the failure the history exists to prevent.
	 */
	/**
	 * Mint an address for every document that has none.
	 *
	 * Addresses used to be minted at the moment a document was issued, so
	 * drafts had none — and with no address there is no way to look at one as
	 * it will arrive, and no PDF of it. They are minted on save now, which
	 * covers everything written from here on; this is the ones already
	 * written.
	 *
	 * A draft still is not public. The front-end router turns one away unless
	 * whoever asked can edit documents.
	 */
	private static function give_documents_an_address(): void {
		global $wpdb;

		$table = Schema::table( 'documents' );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a one-off upgrade step
		$ids = $wpdb->get_col( $wpdb->prepare( "SELECT id FROM %i WHERE public_token IS NULL OR public_token = ''", $table ) );

		if ( [] === $ids ) {
			return;
		}

		$documents = new DocumentRepository();

		foreach ( $ids as $id ) {
			$document = $documents->find( (int) $id );

			if ( ! $document instanceof Document ) {
				continue;
			}

			/*
			 * One at a time, and a failure to allocate one is not a failure to
			 * upgrade. token_for() throws when it cannot find a free address
			 * in five attempts, which at 128 bits means the random source is
			 * broken — worth stopping that one document over, not the site.
			 */
			try {
				$documents->token_for( $document );
			} catch ( \Throwable $e ) {
				continue;
			}
		}
	}

	/**
	 * Give a number to anything whose status says it has gone out.
	 *
	 * Issuing used to be a button rather than something a status did, so a
	 * document could be set to pending — or accepted, or paid — and never take
	 * a number. That leaves a record saying two things that cannot both be
	 * true: it has gone to the client, and it has no number to be referred to
	 * by. On the estimate that raised it, it showed as "Invoice (draft)"
	 * beside the word Pending.
	 *
	 * A number is what it is owed rather than one being burnt on it. Drafts
	 * are not touched: a draft has no number because it has not gone anywhere,
	 * which is the whole difference between the two.
	 */
	private static function number_what_has_gone_out(): void {
		global $wpdb;

		$table = Schema::table( 'documents' );

		$sent = [
			DocumentStatus::PENDING,
			DocumentStatus::ACCEPTED,
			DocumentStatus::DECLINED,
			DocumentStatus::PAID,
		];

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a one-off upgrade step
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT id FROM %i WHERE ( number IS NULL OR number = '' ) AND status IN (" . implode( ',', array_fill( 0, count( $sent ), '%s' ) ) . ')',
				...[ $table, ...$sent ]
			)
		);

		if ( [] === $ids ) {
			return;
		}

		$documents = new DocumentRepository();

		foreach ( $ids as $id ) {
			$document = $documents->find( (int) $id );

			if ( ! $document instanceof Document ) {
				continue;
			}

			/*
			 * Through the same method the screens use, so the status it is
			 * already in is what it keeps — issuing on its own leaves a
			 * document pending, and an invoice that was paid must not come
			 * back from an upgrade unpaid.
			 */
			try {
				$documents->issue_if_sent( $document, $document->status );
			} catch ( \Throwable $e ) {
				continue;
			}
		}
	}

	/**
	 * Pull "redirect" out of the list of documents to raise.
	 *
	 * They were one list and so exclusive. Which document to raise and
	 * whether to send the client to it are two questions, and they are two
	 * columns now.
	 *
	 * "draft" was the invoice answer and is renamed to say so; "send" was an
	 * invoice with a redirect and becomes exactly that.
	 */
	private static function split_the_accept_action(): void {
		global $wpdb;

		$table = Schema::table( 'documents' );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a one-off upgrade step
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET accept_action = %s WHERE accept_action = %s', $table, 'invoice', 'draft' ) );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a one-off upgrade step
		$wpdb->query(
			$wpdb->prepare(
				'UPDATE %i SET accept_action = %s, accept_redirect = 1 WHERE accept_action = %s',
				$table,
				'invoice',
				'send'
			)
		);
	}

	/**
	 * Delete payments whose document is gone.
	 *
	 * Payments were added after DocumentRepository::delete() was written and
	 * nothing came back to it, so every document deleted since left its
	 * payments behind — rows pointing at nothing, which no screen can reach
	 * and no total will ever include again.
	 *
	 * Harmless while the id stays unused. The moment one is reused they are
	 * somebody else's money against somebody else's invoice, which is why
	 * they go rather than being left as clutter.
	 */
	private static function forget_payments_against_nothing(): void {
		global $wpdb;

		$payments  = Schema::table( 'payments' );
		$documents = Schema::table( 'documents' );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a one-off upgrade step
		$wpdb->query(
			$wpdb->prepare( 'DELETE p FROM %i p LEFT JOIN %i d ON d.id = p.document_id WHERE d.id IS NULL', $payments, $documents )
		);
	}

	/**
	 * Put the fields back on addresses frozen as finished lines.
	 *
	 * A document's billing address is copied onto it when it is issued, so a
	 * client who moves premises does not rewrite what was already sent. It was
	 * copied as formatted lines, which froze the layout along with the
	 * content — every document issued before this prints the old shape for
	 * ever, however the shape improves.
	 *
	 * Only where nothing is at stake. A document whose frozen lines are still
	 * exactly what its client's address produces has not diverged from that
	 * client, so replacing the lines with the fields changes how it is
	 * arranged and nothing else. Anywhere the two have drifted — a client who
	 * moved, an address edited since — the lines are what was sent and they
	 * stay, because a layout improvement is not worth guessing at content.
	 */
	private static function unflatten_frozen_addresses(): void {
		global $wpdb;

		$documents = new DocumentRepository();
		$clients   = new ClientRepository();
		$table     = Schema::table( 'documents' );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a one-off upgrade step
		$ids = $wpdb->get_col( $wpdb->prepare( "SELECT id FROM %i WHERE bill_to IS NOT NULL AND bill_to <> ''", $table ) );

		foreach ( $ids as $id ) {
			$document = $documents->find( (int) $id );

			if ( ! $document instanceof Document ) {
				continue;
			}

			$frozen = $document->bill_to;

			if ( isset( $frozen['address'] ) || ! isset( $frozen['lines'] ) ) {
				continue;
			}

			$client = $clients->find( (int) $document->client_id );

			if ( ! $client instanceof Client ) {
				continue;
			}

			/*
			 * The old shape, rebuilt to compare against. Every field on its
			 * own line, the country left off — which is what address_lines()
			 * did before it learned to arrange them.
			 */
			$was = array_values(
				array_filter(
					array_map(
						static fn( $key ): string => trim( (string) ( $client->address[ $key ] ?? '' ) ),
						[ 'line1', 'line2', 'city', 'region', 'postcode' ]
					),
					'strlen'
				)
			);

			if ( $was !== array_values( (array) $frozen['lines'] ) ) {
				continue;
			}

			$documents->save(
				$document->with(
					[
						'bill_to' => [
							'name'    => (string) ( $frozen['name'] ?? $client->display_name() ),
							'address' => $client->address,
						],
					]
				)
			);
		}
	}

	/**
	 * Take "paid" off documents with money still owing on them.
	 *
	 * Paid used to be a status somebody set. It is worked out from what has
	 * been received now — a document is paid when the money is against it —
	 * so a row still saying paid with a balance outstanding is a leftover of
	 * the old rule, and it is not a harmless one: it said paid on the client's
	 * page, and it kept the document from ever being counted late however far
	 * past its due date it went.
	 *
	 * Set back to pending, which is what a document with money owing on it is.
	 * Nothing is invented — no payment is written to justify the word, because
	 * a payment with a made-up date is worse than a status that was wrong.
	 *
	 * Only where a payment contradicts the word. A document marked paid with
	 * nothing recorded against it is somebody saying the money arrived and
	 * nothing to say otherwise, so it keeps its status; one with a part
	 * payment on it is a row disagreeing with its own ledger.
	 */
	private static function unpay_what_was_never_paid(): void {
		global $wpdb;

		$table = Schema::table( 'documents' );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a one-off upgrade step
		$wpdb->query(
			$wpdb->prepare(
				'UPDATE %i SET status = %s WHERE type <> %s AND status = %s AND paid_total > 0 AND paid_total < gross_total',
				$table,
				DocumentStatus::PENDING,
				DocumentType::ESTIMATE,
				DocumentStatus::PAID
			)
		);
	}

	/**
	 * Move payment entries out of the status trail and into their own.
	 *
	 * They were recorded as status entries because there was no better kind
	 * for them; now there is, and a history where the payments before today
	 * are filed under Status and the ones after are filed under Payments is
	 * worse than either arrangement on its own.
	 *
	 * Matched on the sentence, which is the only thing that tells them apart.
	 * That means an install whose entries were written in another language
	 * keeps them where they are — no worse off than before this ran, and
	 * nothing else is touched.
	 */
	private static function file_payments_under_payments(): void {
		global $wpdb;

		$table = Schema::table( 'events' );

		// Money in.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a one-off upgrade step
		$wpdb->query(
			$wpdb->prepare(
				'UPDATE %i SET type = %s WHERE type = %s AND body LIKE %s',
				$table,
				Event::TYPE_PAYMENT,
				Event::TYPE_STATUS,
				$wpdb->esc_like( 'Payment recorded: ' ) . '%'
			)
		);

		/*
		 * Money the other way: a refund, which is entered as a payment of a
		 * negative amount. Money::format() puts the sign before the symbol,
		 * so the sentence reads "Payment recorded: -£25.00".
		 */
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a one-off upgrade step
		$wpdb->query(
			$wpdb->prepare(
				'UPDATE %i SET type = %s WHERE type IN ( %s, %s ) AND body LIKE %s',
				$table,
				Event::TYPE_CREDIT,
				Event::TYPE_STATUS,
				Event::TYPE_PAYMENT,
				$wpdb->esc_like( 'Payment recorded: -' ) . '%'
			)
		);

		/*
		 * And a payment removed, which is neither: it says the money was
		 * never there, where a credit says it came and went back. Credits are
		 * in the list because one release filed removals as those.
		 */
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a one-off upgrade step
		$wpdb->query(
			$wpdb->prepare(
				'UPDATE %i SET type = %s WHERE type IN ( %s, %s, %s ) AND body LIKE %s',
				$table,
				Event::TYPE_DELETED,
				Event::TYPE_STATUS,
				Event::TYPE_PAYMENT,
				Event::TYPE_CREDIT,
				$wpdb->esc_like( 'Payment removed' ) . '%'
			)
		);
	}

	/**
	 * The kind that was called a correction is called what it is.
	 *
	 * It covers lines and payments taken off a document, and
	 * "deleted" is the word somebody scanning a history for a missing thing
	 * is looking for.
	 */
	private static function rename_corrections(): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a one-off upgrade step
		$wpdb->query(
			$wpdb->prepare(
				'UPDATE %i SET type = %s WHERE type = %s',
				Schema::table( 'events' ),
				Event::TYPE_DELETED,
				'correction'
			)
		);
	}

	/**
	 * Forget which appearance each person chose.
	 *
	 * These screens were drawn light or dark per person, and that is gone —
	 * so the meta recording the choice is a row per user answering a question
	 * nothing asks. Deleted rather than left: a preference for a feature that
	 * no longer exists is litter that outlives every upgrade.
	 */
	/**
	 * Take the delivery address columns away.
	 *
	 * Eight of them, and nothing ever read them but the form that wrote them
	 * and the history that described the change. No document printed a
	 * delivery address, so nothing a client was ever sent will differ for
	 * their going.
	 *
	 * Dropped one at a time and only if present, because dbDelta never removes
	 * a column and an install part-way through this list is likelier than one
	 * that has all eight or none.
	 */
	private static function drop_delivery_address(): void {
		global $wpdb;

		$clients = Schema::table( 'clients' );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a one-off upgrade step
		$columns = (array) $wpdb->get_col( $wpdb->prepare( 'SHOW COLUMNS FROM %i', $clients ) );

		$going = [
			'use_shipping',
			'shipping_name',
			'shipping_line1',
			'shipping_line2',
			'shipping_city',
			'shipping_region',
			'shipping_postcode',
			'shipping_country',
		];

		foreach ( $going as $column ) {
			if ( ! in_array( $column, $columns, true ) ) {
				continue;
			}

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- dbDelta never drops a column
			$wpdb->query( $wpdb->prepare( 'ALTER TABLE %i DROP COLUMN %i', $clients, $column ) );
		}
	}

	/**
	 * Take the per-client currency column away.
	 *
	 * dbDelta adds columns and changes them; it never drops one, so a column
	 * removed from the schema stays in the table for ever unless something
	 * says otherwise. Checked before dropping because this also runs on an
	 * install that never had it.
	 *
	 * Nothing is migrated out first. The column held an override of the site
	 * currency, and the site has one currency — so every value in it was
	 * either NULL or the same as the setting, and neither is worth keeping.
	 */
	private static function drop_client_currency(): void {
		global $wpdb;

		$clients = Schema::table( 'clients' );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a one-off upgrade step
		$columns = (array) $wpdb->get_col( $wpdb->prepare( 'SHOW COLUMNS FROM %i', $clients ) );

		if ( ! in_array( 'currency', $columns, true ) ) {
			return;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- dbDelta never drops a column
		$wpdb->query( $wpdb->prepare( 'ALTER TABLE %i DROP COLUMN currency', $clients ) );
	}

	/**
	 * Take the tax-inclusive pricing column away.
	 *
	 * The setting is gone, so the snapshot of it on each document is a fact
	 * about a question nobody is asked any more. Nothing is migrated out: the
	 * column was zero on every document in existence, which is the only case
	 * where the totals a document already shows are unchanged by its going.
	 *
	 * dbDelta adds columns and changes them but never drops one, so this has
	 * to say it. Checked first because it also runs on a fresh install, which
	 * never had the column at all.
	 */
	private static function drop_prices_include_tax(): void {
		global $wpdb;

		$documents = Schema::table( 'documents' );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a one-off upgrade step
		$columns = (array) $wpdb->get_col( $wpdb->prepare( 'SHOW COLUMNS FROM %i', $documents ) );

		if ( ! in_array( 'prices_include_tax', $columns, true ) ) {
			return;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- dbDelta never drops a column
		$wpdb->query( $wpdb->prepare( 'ALTER TABLE %i DROP COLUMN prices_include_tax', $documents ) );
	}

	/**
	 * Keep what an existing install has been printing, now that a new one
	 * starts from its own country.
	 *
	 * Until schema 41 an install that had never saved these read pounds, the
	 * day before the month ("2 September, 2026"), A4, and "VAT 20%" and
	 * "VAT 5%" on every line. Those are now worked out from where the site
	 * is, which for a British business on a WordPress installed in American
	 * English would be dollars and US Letter from one day to the next. So an
	 * install being upgraded has each one it never chose written down as it
	 * was; only a fresh install (version 0) starts from its country. A value
	 * already stored is left alone.
	 */
	private static function keep_british_defaults(): void {
		$stored = \PoliteReminder\Support\Settings::all();
		$keep   = [];

		foreach ( [ 'currency' => 'GBP', 'date_format' => 'j F, Y', 'paper_size' => 'a4' ] as $key => $was ) {
			if ( '' === trim( (string) ( $stored[ $key ] ?? '' ) ) ) {
				$keep[ $key ] = $was;
			}
		}

		if ( [] === ( new \PoliteReminder\Repository\TaxRateRepository() )->all() ) {
			$keep['legacy_tax_choices'] = 1;
		}

		if ( [] !== $keep ) {
			\PoliteReminder\Support\Settings::update( $keep );
		}
	}

	/**
	 * A new install starts with the everyday emails on (the owner, 2 Dec
	 * 2026; review C1): Estimate Available and Invoice Available to the
	 * client, and Estimate Accepted to the business. With all of them off,
	 * the first invoice was issued and nobody was told.
	 *
	 * Issuing asks first who will be emailed, with Issue without sending, so
	 * a client is not written to from a half-set-up site without somebody
	 * seeing the names. Payment Reminder stays off, and an add-on's own are
	 * the add-on's to start. Only a fresh install: an existing site keeps what it has, and a
	 * choice already stored is left alone.
	 */
	private static function start_with_notifications_on(): void {
		if ( null !== \PoliteReminder\Support\Settings::get( 'notify', null ) ) {
			return;
		}

		\PoliteReminder\Support\Settings::update( [ 'notify' => array_fill_keys( self::ON_FROM_THE_START, true ) ] );
	}

	/**
	 * Move the single default tax into the tax_rates table.
	 *
	 * The table has been in the schema since the first draft and nothing
	 * ever wrote a row: the settings held one name and one rate, and the
	 * line editor offered a hardcoded trio. Now the table is the list the
	 * settings screen edits, so the configured default becomes its first
	 * row — checked for emptiness first, because this also runs on an
	 * install that configured its rates before upgrading again.
	 */
	private static function seed_tax_rates(): void {
		global $wpdb;

		$table = Schema::table( 'tax_rates' );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a one-off upgrade step
		if ( 0 < (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $table ) ) ) {
			return;
		}

		$name = \PoliteReminder\Support\Settings::default_tax_name();
		$rate = \PoliteReminder\Support\Settings::default_tax_rate();

		if ( '' === $name && ( '' === $rate || '0' === $rate ) ) {
			return;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->insert(
			$table,
			[
				'name'       => $name,
				'rate'       => $rate,
				'is_default' => 1,
				'sort_order' => 0,
				'created_at' => current_time( 'mysql' ),
				'updated_at' => current_time( 'mysql' ),
			]
		);
	}

	/**
	 * The single payment choice becomes the first entry of the method map.
	 *
	 * There was one setting for one provider; now each payment method holds
	 * its own. A site that had a provider on keeps it on, filed under its method.
	 * Skipped where the map already exists, because this also runs on an
	 * install that has been configured since.
	 */
	/**
	 * Every client's own address onto People, as its main contact.
	 *
	 * Until 38 the address on the client was never sent anything: automatic
	 * emails went to People alone, and a client with nobody there heard
	 * nothing. Now the main contact is on People like anybody else (the
	 * owner's call, 24 Sep 2026), sent everything until somebody narrows it.
	 */
	private static function put_main_contacts_on_people(): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a one-off upgrade step
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT id, email FROM %i WHERE email IS NOT NULL AND email <> ''", Schema::table( 'clients' ) ), ARRAY_A ) ?: [];

		foreach ( $rows as $row ) {
			\PoliteReminder\Repository\ClientRepository::keep_main_contact( (int) $row['id'], null, (string) $row['email'] );
		}
	}

	private static function forget_theme_choices(): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- a one-off upgrade step
		$wpdb->delete( $wpdb->usermeta, [ 'meta_key' => 'polite_reminder_theme' ] );

		wp_cache_flush();
	}

	private static function move_notes_into_history(): void {
		global $wpdb;

		$clients = Schema::table( 'clients' );
		$events  = Schema::table( 'client_events' );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a one-off upgrade step
		$columns = $wpdb->get_col( $wpdb->prepare( 'SHOW COLUMNS FROM %i', $clients ) );

		if ( ! in_array( 'notes', (array) $columns, true ) ) {
			return;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a one-off upgrade step
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT id, notes, created_at FROM %i WHERE notes IS NOT NULL AND notes <> ''", $clients ), ARRAY_A ) ?: [];

		foreach ( $rows as $row ) {
			$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
				$events,
				[
					'client_id'  => (int) $row['id'],
					'user_id'    => null,
					'type'       => 'note',
					'body'       => $row['notes'],
					'created_at' => $row['created_at'] ?: current_time( 'mysql' ),
				]
			);

			$wpdb->update( $clients, [ 'notes' => null ], [ 'id' => (int) $row['id'] ] ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a one-off upgrade step
		}
	}

	/**
	 * Which tables exist right now. Used by diagnostics.
	 *
	 * @return array<string, bool>
	 */
	public static function table_status(): array {
		global $wpdb;

		$status = [];

		foreach ( [ 'clients', 'client_recipients', 'tax_rates' ] as $name ) {
			$table = Schema::table( $name );

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- diagnostics must see the live schema
			$found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) );

			$status[ $table ] = ( $found === $table );
		}

		return $status;
	}
}
