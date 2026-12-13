<?php
/**
 * Database schema.
 *
 * @package PoliteReminder
 */

declare( strict_types=1 );

namespace PoliteReminder\Install;

use PoliteReminder\Support\AddedFields;

defined( 'ABSPATH' ) || exit;

/**
 * Every table the plugin owns.
 *
 * Bump VERSION whenever a definition below changes. Installer compares it
 * against the stored version and runs dbDelta, which handles new tables and
 * added columns alike.
 */
final class Schema {

	public const VERSION = 48;

	/**
	 * Table name without the WordPress prefix.
	 */
	public static function table( string $name ): string {
		global $wpdb;

		return $wpdb->prefix . 'polite_' . $name;
	}

	/**
	 * @return string[] CREATE TABLE statements, formatted for dbDelta().
	 */
	public static function statements(): array {
		global $wpdb;

		/*
		 * Dynamic rows, said rather than left to the server: a client and a
		 * document have more text columns than a row in the older compact
		 * format can hold at four bytes a character, and a server whose
		 * default is still compact refuses the table ("Row size too large").
		 * Where dynamic is the default already, this changes nothing.
		 */
		$collate = $wpdb->get_charset_collate() . ' ROW_FORMAT=DYNAMIC';

		return [
			self::clients( $collate ),
			self::recipients( $collate ),
			self::events( $collate ),
			self::trail( $collate ),
			self::tax_rates( $collate ),
			self::documents( $collate ),
			self::document_lines( $collate ),
			self::document_counters( $collate ),
			self::payments( $collate ),
			self::import_map( $collate ),
			self::sent_mail( $collate ),
		];
	}

	/**
	 * Every email the plugin sent or tried to, a row a recipient (schema 45,
	 * 26 Nov 2026): the dashboard reads it for sends that failed. What it was about is
	 * written as it was then — the document's number, the client's name — so
	 * a row still reads once its document is deleted. `user_id` is who
	 * pressed the button; null when it sent itself.
	 */
	private static function sent_mail( string $collate ): string {
		return 'CREATE TABLE ' . self::table( 'sent_mail' ) . " (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			sent_at datetime DEFAULT NULL,
			kind varchar(40) NOT NULL DEFAULT '',
			subject varchar(255) NOT NULL DEFAULT '',
			recipient varchar(190) NOT NULL DEFAULT '',
			recipient_name varchar(190) NOT NULL DEFAULT '',
			client_id bigint(20) unsigned NOT NULL DEFAULT 0,
			client_name varchar(190) NOT NULL DEFAULT '',
			document_id bigint(20) unsigned NOT NULL DEFAULT 0,
			document_type varchar(20) NOT NULL DEFAULT '',
			document_number varchar(60) NOT NULL DEFAULT '',
			user_id bigint(20) unsigned DEFAULT NULL,
			sent tinyint(1) NOT NULL DEFAULT 1,
			reason varchar(255) NOT NULL DEFAULT '',
			PRIMARY KEY  (id),
			KEY sent_at (sent_at),
			KEY kind (kind),
			KEY client (client_id),
			KEY document (document_id)
		) $collate;";
	}

	/**
	 * Which record here came from which record in another system.
	 *
	 * One row a record an import made: the source ("sprout"), what kind of
	 * thing it is, the source's own id for it, and the id it has here. The
	 * unique key is what makes an import safe to run twice; the rows are what
	 * an undo deletes by. `source_id` is a string because not every system
	 * numbers its records.
	 */
	private static function import_map( string $collate ): string {
		return 'CREATE TABLE ' . self::table( 'import_map' ) . " (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			source varchar(40) NOT NULL DEFAULT '',
			kind varchar(20) NOT NULL DEFAULT '',
			source_id varchar(100) NOT NULL DEFAULT '',
			local_id bigint(20) unsigned NOT NULL DEFAULT 0,
			created_at datetime DEFAULT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY source_record (source,kind,source_id),
			KEY local_record (kind,local_id)
		) $collate;";
	}

	/**
	 * Who gets billed.
	 *
	 * `payment_terms` is nullable on purpose: NULL means "use whatever the site
	 * default is", which is a different thing from a client explicitly set to
	 * 30 days. Storing the default instead would silently freeze every existing
	 * client the day that default changes.
	 *
	 * There is no `currency` beside it. A site bills in one currency, set once
	 * in the settings, and a per-client override was a second answer to a
	 * question with one.
	 *
	 * `name_key` and `tax_key` are derived, never entered: reduced forms of
	 * the name and tax number that duplicate detection compares on. They are
	 * written by the repository on every save so they cannot drift from the
	 * values they come from, and they are indexed because the check runs on
	 * every save.
	 */
	private static function clients( string $collate ): string {
		return 'CREATE TABLE ' . self::table( 'clients' ) . " (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			type varchar(20) NOT NULL DEFAULT 'business',
			name varchar(255) NOT NULL DEFAULT '',
			contact_name varchar(255) DEFAULT NULL,
			email varchar(255) DEFAULT NULL,
			phone varchar(64) DEFAULT NULL,
			website varchar(255) DEFAULT NULL,
			address_line1 varchar(255) DEFAULT NULL,
			address_line2 varchar(255) DEFAULT NULL,
			address_city varchar(128) DEFAULT NULL,
			address_region varchar(128) DEFAULT NULL,
			address_postcode varchar(32) DEFAULT NULL,
			address_country char(2) DEFAULT NULL,
			tax_number varchar(64) DEFAULT NULL,
			name_key varchar(191) NOT NULL DEFAULT '',
			tax_key varchar(64) NOT NULL DEFAULT '',
			tax_rate_id bigint(20) unsigned DEFAULT NULL,
			payment_terms smallint(6) DEFAULT NULL,
			notes longtext DEFAULT NULL,
			status varchar(20) NOT NULL DEFAULT 'active',
			created_at datetime DEFAULT NULL,
			updated_at datetime DEFAULT NULL," . AddedFields::columns( AddedFields::CLIENT ) . "
			PRIMARY KEY  (id),
			KEY status (status),
			KEY email (email(191)),
			KEY name (name(64)),
			KEY name_key (name_key),
			KEY tax_key (tax_key),
			KEY tax_rate_id (tax_rate_id)
		) $collate;";
	}

	/**
	 * Who hears about it.
	 *
	 * Both wp_user_id and email are nullable, and at least one must be set.
	 * An accounts department that only needs invoices emailed should not be
	 * forced to have a WordPress login, and a client who logs in to view
	 * documents should not need their address duplicated.
	 *
	 * NULL `notifications` means "follow the site defaults" — so the common
	 * case, where every client is treated the same, costs no configuration
	 * at all. A JSON array here overrides them for this recipient.
	 */
	private static function recipients( string $collate ): string {
		return 'CREATE TABLE ' . self::table( 'client_recipients' ) . " (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			client_id bigint(20) unsigned NOT NULL DEFAULT 0,
			wp_user_id bigint(20) unsigned DEFAULT NULL,
			email varchar(255) DEFAULT NULL,
			name varchar(255) DEFAULT NULL,
			notifications longtext DEFAULT NULL,
			created_at datetime DEFAULT NULL,
			updated_at datetime DEFAULT NULL,
			PRIMARY KEY  (id),
			KEY client_id (client_id),
			KEY wp_user_id (wp_user_id)
		) $collate;";
	}

	/**
	 * What has happened to a client.
	 *
	 * Append-only: nothing here is edited or deleted. A record of what was
	 * said and done is worth nothing if it can be revised afterwards, and the
	 * awkward entry is exactly the one someone would want to tidy away.
	 *
	 * Notes people write and changes recorded automatically share one table
	 * so the client reads as a single story, with `type` to tell them apart.
	 */
	/**
	 * Everything that has happened to anything.
	 *
	 * One table for clients and documents both, rather than one each. What
	 * gets recorded is the same shape whatever it happened to — somebody did
	 * something at a time, and either wrote a sentence about it or changed
	 * some fields — and the filters, the counts and the reading of it are the
	 * same work twice if the rows live apart.
	 *
	 * Append-only, like the table it grew out of. There is no update and no
	 * delete: a trail that can be revised is not a trail. The client_events
	 * table it replaces is copied in and then left alone rather than dropped,
	 * for the same reason — an upgrade that deletes history is an upgrade that
	 * deletes history.
	 */
	private static function trail( string $collate ): string {
		return 'CREATE TABLE ' . self::table( 'events' ) . " (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			subject_type varchar(20) NOT NULL DEFAULT 'client',
			subject_id bigint(20) unsigned NOT NULL DEFAULT 0,
			user_id bigint(20) unsigned DEFAULT NULL,
			type varchar(20) NOT NULL DEFAULT 'note',
			body longtext DEFAULT NULL,
			changes longtext DEFAULT NULL," . AddedFields::columns( AddedFields::EVENT ) . "
			created_at datetime DEFAULT NULL,
			PRIMARY KEY  (id),
			KEY subject (subject_type,subject_id,created_at),
			KEY type (type),
			KEY created_at (created_at)
		) $collate;";
	}

	private static function events( string $collate ): string {
		return 'CREATE TABLE ' . self::table( 'client_events' ) . " (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			client_id bigint(20) unsigned NOT NULL DEFAULT 0,
			user_id bigint(20) unsigned DEFAULT NULL,
			type varchar(20) NOT NULL DEFAULT 'note',
			body longtext DEFAULT NULL,
			changes longtext DEFAULT NULL,
			created_at datetime DEFAULT NULL,
			PRIMARY KEY  (id),
			KEY client_created (client_id,created_at),
			KEY type (type)
		) $collate;";
	}

	/**
	 * Tax rates.
	 *
	 * Deliberately free of locale knowledge. Exempt, reverse charge and
	 * zero-rated are all simply a rate of 0 with a name — and `invoice_note`
	 * carries the wording that has to appear on the document, which is what
	 * those cases actually need. No enum of jurisdictions to maintain.
	 */
	/**
	 * Estimates and invoices, and any type an add-on names.
	 *
	 * One table with a `type`, not four. They differ in what they are called,
	 * what they are numbered, and what happens next — not in what they are
	 * made of. Converting an estimate to an invoice is then a new row with
	 * `parent_id` pointing back, rather than a copy between post types that
	 * loses the connection the moment anybody asks where a figure came from.
	 *
	 * The totals are stored, not derived on read. Being able to sort by what
	 * is owed, sum a quarter, or find everything over a thousand pounds
	 * without loading and adding up every line is the whole reason this is a
	 * real table.
	 *
	 * `bill_to` is a snapshot. An invoice has to keep saying what it said the
	 * day it was issued, and a client who moves premises must not silently
	 * rewrite three years of them.
	 */
	private static function documents( string $collate ): string {
		/*
		 * public_token is varchar(64) rather than char(32). The link was always
		 * a minted 32-character token; it can now be replaced with something a
		 * person chose, and a chosen one is whatever length they chose.
		 *
		 * access_password holds what was typed rather than a hash of it, which
		 * is a deliberate choice and the same one WordPress makes for a post's
		 * password. This is a shared code the sender has to be able to read
		 * back to tell a client — hashing it means it can only ever be replaced,
		 * never looked up, and somebody who cannot see what they set will write
		 * it on a note beside the screen instead. It is not an account password
		 * and nothing else is behind it: the worst it opens is this document.
		 *
		 * accept_redirect is its own column rather than a fifth accept_action,
		 * because it is a different question: which document to raise, and
		 * whether to send the client to it. Folded into one list they became
		 * exclusive, and being redirected to whichever document was raised —
		 * an ordinary thing to want — could not be said at all.
		 *
		 * accept_action is empty by default and empty is not one of the
		 * answers: it means whatever the site setting says, which is the
		 * absence of an opinion rather than an opinion. Changing that setting
		 * later therefore moves exactly the estimates that never expressed
		 * one, which is what somebody changing a default expects it to do.
		 *
		 * attachments is a JSON list of media library ids, the same shape and
		 * for the same reason as bill_to: it is a short ordered list read and
		 * written whole, always with the document and never without it, and a
		 * table of its own would buy ordering and joins that nothing here
		 * needs. What a file is called and how big it is stays in the media
		 * library, which is the thing that actually knows.
		 */
		return 'CREATE TABLE ' . self::table( 'documents' ) . " (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			type varchar(20) NOT NULL DEFAULT 'estimate',
			status varchar(20) NOT NULL DEFAULT 'draft',
			parent_id bigint(20) unsigned DEFAULT NULL,
			client_id bigint(20) unsigned NOT NULL DEFAULT 0,
			number varchar(64) NOT NULL DEFAULT '',
			number_series varchar(64) NOT NULL DEFAULT '',
			number_sequence bigint(20) unsigned NOT NULL DEFAULT 0,
			currency char(3) NOT NULL DEFAULT 'GBP',
			issue_date date DEFAULT NULL,
			valid_until date DEFAULT NULL,
			accept_action varchar(20) NOT NULL DEFAULT '',
			accept_redirect tinyint(1) NOT NULL DEFAULT 0,
			paid_total bigint(20) NOT NULL DEFAULT 0,
			due_date date DEFAULT NULL,
			reference varchar(191) DEFAULT NULL,
			subject varchar(255) DEFAULT NULL,
			notes text DEFAULT NULL,
			terms text DEFAULT NULL,
			bill_to longtext DEFAULT NULL,
			attachments longtext DEFAULT NULL,
			public_token varchar(64) DEFAULT NULL,
			access_password varchar(191) DEFAULT NULL,
			decided_name varchar(191) DEFAULT NULL,
			decided_ip varchar(45) DEFAULT NULL,
			decline_reason text DEFAULT NULL,
			net_total bigint(20) NOT NULL DEFAULT 0,
			discount_total bigint(20) NOT NULL DEFAULT 0,
			tax_total bigint(20) NOT NULL DEFAULT 0,
			gross_total bigint(20) NOT NULL DEFAULT 0,
			sent_at datetime DEFAULT NULL,
			accepted_at datetime DEFAULT NULL,
			declined_at datetime DEFAULT NULL,
			paid_at datetime DEFAULT NULL,
			created_at datetime DEFAULT NULL,
			updated_at datetime DEFAULT NULL," . AddedFields::columns( AddedFields::DOCUMENT ) . "
			PRIMARY KEY  (id),
			KEY type_status (type,status),
			KEY client_id (client_id),
			KEY number (number),
			KEY issue_date (issue_date),
			KEY parent_id (parent_id),
			UNIQUE KEY public_token (public_token)
		) $collate;";
	}

	/**
	 * What is on a document.
	 *
	 * `quantity` and `unit_rate` carry more decimal places than money does,
	 * because per-metre cable and per-hundred fasteners need them. The money
	 * columns are whole minor units, worked out once when the line is saved.
	 *
	 * `tax_rate` and `tax_name` are copies, not lookups. Editing the standard
	 * rate must change what happens next, never what a document already said.
	 *
	 * `kind` is what the line is — a task, a product or labour — and decides
	 * what else it carries: a product has its own unit, labour is
	 * counted in hours. Every line written before there were kinds is a task,
	 * which is what all of them were.
	 */
	private static function document_lines( string $collate ): string {
		return 'CREATE TABLE ' . self::table( 'document_lines' ) . " (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			document_id bigint(20) unsigned NOT NULL DEFAULT 0,
			sort_order int(11) NOT NULL DEFAULT 0,
			uid char(32) DEFAULT NULL,
			kind varchar(10) NOT NULL DEFAULT 'task',
			description text DEFAULT NULL,
			quantity decimal(16,4) NOT NULL DEFAULT 1.0000,
			unit varchar(32) DEFAULT NULL,
			unit_rate decimal(20,6) NOT NULL DEFAULT 0.000000,
			discount_type varchar(10) NOT NULL DEFAULT 'none',
			discount_percent decimal(8,4) NOT NULL DEFAULT 0.0000,
			discount_amount bigint(20) NOT NULL DEFAULT 0,
			tax_rate_id bigint(20) unsigned DEFAULT NULL,
			tax_rate decimal(8,4) NOT NULL DEFAULT 0.0000,
			tax_name varchar(100) DEFAULT NULL,
			subtotal bigint(20) NOT NULL DEFAULT 0,
			discount_total bigint(20) NOT NULL DEFAULT 0,
			net_total bigint(20) NOT NULL DEFAULT 0,
			tax_total bigint(20) NOT NULL DEFAULT 0,
			gross_total bigint(20) NOT NULL DEFAULT 0," . AddedFields::columns( AddedFields::LINE ) . "
			PRIMARY KEY  (id),
			KEY document_order (document_id,sort_order),
			KEY uid (uid)
		) $collate;";
	}

	/**
	 * The next number in each series.
	 *
	 * A row per series rather than an option, so handing one out is a single
	 * atomic statement. Two people saving an invoice in the same second must
	 * not be given the same number — accountants notice, and the fix after the
	 * fact is worse than the care beforehand.
	 */
	/**
	 * Money received against a document.
	 *
	 * A table rather than a column, because a payment is an event with a date
	 * and a reference on it and there is usually more than one — a part now
	 * and the balance later is the ordinary case, not the exception. What a
	 * column would buy is a number the document could carry, and the document
	 * carries that anyway in paid_total, kept in step whenever a row here
	 * changes. Reading a balance is then one row rather than a sum, which is
	 * what a list of two hundred invoices needs.
	 *
	 * amount is in minor units and signed. A refund is a payment of a negative
	 * amount rather than a second kind of row, because it is the same fact —
	 * money moved — and giving it its own table would mean every balance is
	 * two queries and one of them will eventually be forgotten.
	 */
	private static function payments( string $collate ): string {
		return 'CREATE TABLE ' . self::table( 'payments' ) . " (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			document_id bigint(20) unsigned NOT NULL,
			amount bigint(20) NOT NULL DEFAULT 0,
			paid_on date DEFAULT NULL,
			method varchar(40) NOT NULL DEFAULT '',
			reference varchar(191) NOT NULL DEFAULT '',
			note text DEFAULT NULL,
			recorded_by bigint(20) unsigned NOT NULL DEFAULT 0,
			created_at datetime DEFAULT NULL," . AddedFields::columns( AddedFields::PAYMENT ) . "
			PRIMARY KEY  (id),
			KEY document_id (document_id),
			KEY paid_on (paid_on)
		) {$collate};";
	}

	private static function document_counters( string $collate ): string {
		return 'CREATE TABLE ' . self::table( 'document_counters' ) . " (
			series varchar(64) NOT NULL,
			next_number bigint(20) unsigned NOT NULL DEFAULT 1,
			PRIMARY KEY  (series)
		) $collate;";
	}

	private static function tax_rates( string $collate ): string {
		return 'CREATE TABLE ' . self::table( 'tax_rates' ) . " (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			name varchar(100) NOT NULL DEFAULT '',
			rate decimal(8,4) NOT NULL DEFAULT 0.0000,
			invoice_note text DEFAULT NULL,
			is_default tinyint(1) NOT NULL DEFAULT 0,
			sort_order int(11) NOT NULL DEFAULT 0,
			created_at datetime DEFAULT NULL,
			updated_at datetime DEFAULT NULL,
			PRIMARY KEY  (id),
			KEY is_default (is_default)
		) $collate;";
	}
}
