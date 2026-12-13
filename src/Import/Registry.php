<?php
/**
 * The sources an import can read from.
 *
 * @package PoliteReminder
 */

declare( strict_types=1 );

namespace PoliteReminder\Import;

use PoliteReminder\Import\Sources\Csv;
use PoliteReminder\Import\Sources\GetPaid;
use PoliteReminder\Import\Sources\JetpackCrm;
use PoliteReminder\Import\Sources\SlicedInvoices;
use PoliteReminder\Import\Sources\SproutInvoices;

defined( 'ABSPATH' ) || exit;

final class Registry {

	/**
	 * Every source, by its key, in the order the screen lists them.
	 *
	 * Filtered, so a site can add a reader of its own — and so a rehearsal
	 * can point one at a copy.
	 *
	 * @return array<string, Source>
	 */
	public static function all(): array {
		$sources = [];

		foreach ( (array) apply_filters( 'polite_reminder_import_sources', [ new SproutInvoices(), new SlicedInvoices(), new GetPaid(), new JetpackCrm(), new Csv() ] ) as $source ) {
			if ( $source instanceof Source ) {
				$sources[ $source->key() ] = $source;
			}
		}

		return $sources;
	}

	public static function find( string $key ): ?Source {
		return self::all()[ $key ] ?? null;
	}
}
