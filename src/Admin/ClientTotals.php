<?php
/**
 * Per-client figures for the list.
 *
 * @package PoliteReminder
 */

declare( strict_types=1 );

namespace PoliteReminder\Admin;

use PoliteReminder\Domain\Money;
use PoliteReminder\Support\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * How many documents each client has, and what they still owe.
 *
 * Fetched for a whole page of clients at once rather than per row. A list
 * table renders twenty rows, and a per-row lookup is twenty queries that
 * become a hundred the day someone raises the page size — the sort of thing
 * that is invisible in development and obvious in production.
 *
 * The numbers are zero until documents exist. The filter is the seam they
 * attach to, and the shape is fixed now so neither screen changes later.
 */
final class ClientTotals {

	/**
	 * @param int[] $ids
	 * @return array<int, array{estimates: int, invoices: int, outstanding: int}>
	 */
	public static function for_clients( array $ids ): array {
		$ids = array_values( array_unique( array_filter( array_map( 'intval', $ids ) ) ) );

		if ( [] === $ids ) {
			return [];
		}

		$totals = [];

		foreach ( $ids as $id ) {
			$totals[ $id ] = [
				'estimates'   => 0,
				'invoices'    => 0,
				'outstanding' => 0,
			];
		}

		/**
		 * Filters the per-client totals shown in the clients list.
		 *
		 * Implementations should fetch all the ids in one query.
		 *
		 * @param array<int, array{estimates: int, invoices: int, outstanding: int}> $totals Keyed by client id.
		 * @param int[]                                                              $ids    The clients on this page.
		 */
		$totals = apply_filters( 'polite_reminder_client_totals', $totals, $ids );

		// A filter that drops a client would otherwise take a column with it.
		foreach ( $ids as $id ) {
			$totals[ $id ] = [
				'estimates'   => (int) ( $totals[ $id ]['estimates'] ?? 0 ),
				'invoices'    => (int) ( $totals[ $id ]['invoices'] ?? 0 ),
				'outstanding' => (int) ( $totals[ $id ]['outstanding'] ?? 0 ),
			];
		}

		return $totals;
	}

	/**
	 * Minor units as money, in the site currency.
	 *
	 * There is one currency, so there is nothing to pass in. It went through
	 * the value object rather than a symbol table of its own the moment that
	 * object existed: the table knew three currencies and assumed two decimal
	 * places, which is wrong for the yen and wrong for the dinar.
	 */
	public static function money( int $minor ): string {
		return ( new Money( $minor, Settings::currency() ) )->format();
	}
}
