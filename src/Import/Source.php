<?php
/**
 * Somewhere records can be imported from: another invoicing plugin's data on
 * this site, or a file.
 *
 * A source only reads and translates. It says what the other system held in
 * the importer's own records; everything that writes — and everything that
 * must be the same whatever the source, such as emailing nobody, keeping the
 * numbers and being safe to run twice — is the Importer's.
 *
 * Reads are paged by a cursor the source defines (for a plugin's posts, the
 * last post id seen), so a long import can run a request at a time.
 *
 * @package PoliteReminder
 */

declare( strict_types=1 );

namespace PoliteReminder\Import;

defined( 'ABSPATH' ) || exit;

interface Source {

	public const ESTIMATES = 'estimates';
	public const INVOICES  = 'invoices';

	/** A short name for the map and for hooks: lower case, no spaces. */
	public function key(): string;

	/** What it is called on screen. A product's name, so not translated. */
	public function label(): string;

	/** Whether there is anything of this source's on the site. */
	public function available(): bool;

	/**
	 * How many of each there are to bring across.
	 *
	 * @return array{clients: int, estimates: int, invoices: int, payments: int}
	 */
	public function counts(): array;

	/** @return Page<ClientRecord> */
	public function clients( string $after, int $limit ): Page;

	/**
	 * @param string $kind self::ESTIMATES or self::INVOICES.
	 * @return Page<DocumentRecord>
	 */
	public function documents( string $kind, string $after, int $limit ): Page;

	/** @return Page<PaymentRecord> */
	public function payments( string $after, int $limit ): Page;
}
