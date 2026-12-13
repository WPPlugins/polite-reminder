<?php
/**
 * Tax rate storage.
 *
 * @package PoliteReminder
 */

declare( strict_types=1 );

namespace PoliteReminder\Repository;

use PoliteReminder\Install\Schema;

defined( 'ABSPATH' ) || exit;

/**
 * The taxes a business charges, named.
 *
 * The table has existed since the schema's first draft — clients even carry a
 * tax_rate_id column pointing at it — and nothing ever wrote a row. The line
 * editor offered a hardcoded VAT trio instead, which is exactly the baked-in
 * British assumption this plugin is not allowed to have.
 *
 * Rows are edited as a set on the settings screen, so writes are wholesale —
 * but by id, never delete-and-recreate: a row's id is what anything referring
 * to a tax holds, and recreating the set would silently repoint every
 * reference at whichever row landed on the old number.
 */
final class TaxRateRepository {

	private function table(): string {
		return Schema::table( 'tax_rates' );
	}

	/**
	 * Every rate, default first, then in the order they were arranged.
	 *
	 * @return array<int, array{id: int, name: string, rate: string, is_default: bool}>
	 */
	public function all(): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table.
		$rows = (array) $wpdb->get_results(
			$wpdb->prepare( 'SELECT id, name, rate, is_default FROM %i ORDER BY is_default DESC, sort_order ASC, id ASC', $this->table() ),
			ARRAY_A
		);

		return array_map(
			static fn( array $row ): array => [
				'id'         => (int) $row['id'],
				'name'       => (string) $row['name'],
				'rate'       => self::trim_rate( (string) $row['rate'] ),
				'is_default' => (bool) $row['is_default'],
			],
			$rows
		);
	}

	/**
	 * Replace the set with what the settings screen submitted.
	 *
	 * The first row is the default — it is the one a new line starts on, and
	 * an explicit control for that is a second question the screen does not
	 * need to ask: the list is ordered, and first already reads as primary.
	 *
	 * @param array<int, array{id: int, name: string, rate: string}> $rows
	 */
	public function save_all( array $rows ): void {
		global $wpdb;

		$now  = current_time( 'mysql' );
		$keep = [];

		foreach ( array_values( $rows ) as $order => $row ) {
			$record = [
				'name'       => $row['name'],
				'rate'       => $row['rate'],
				'is_default' => 0 === $order ? 1 : 0,
				'sort_order' => $order,
				'updated_at' => $now,
			];

			$id = $row['id'];

			if ( $id > 0 ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
				$wpdb->update( $this->table(), $record, [ 'id' => $id ] );
			} else {
				$record['created_at'] = $now;

				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
				$wpdb->insert( $this->table(), $record );

				$id = (int) $wpdb->insert_id;
			}

			$keep[] = $id;
		}

		if ( [] === $keep ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table.
			$wpdb->query( $wpdb->prepare( 'DELETE FROM %i', $this->table() ) );

			return;
		}

		$ids = array_map( 'intval', $keep );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table.
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE id NOT IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')', ...[ $this->table(), ...$ids ] ) );
	}

	/**
	 * The rates as the line editor offers them: label keyed by rate.
	 *
	 * "None" leads, because a line with no tax is an answer every document
	 * needs available. With nothing configured, None is all there is: a new
	 * install used to be offered "VAT 20%" and "VAT 5%", Britain's rates,
	 * wherever it was. An install from before 24 Nov 2026 that never set its
	 * own rates still is (`legacy_tax_choices`, set by the upgrade), so its
	 * lines keep the rates they were written with.
	 *
	 * Two configured rates that resolve to the same percentage collapse to
	 * one entry — the key is the rate, because that is what the line stores.
	 *
	 * @return array<string, string>
	 */
	public function choices(): array {
		$choices = [ '0' => __( 'None', 'polite-reminder' ) ];

		foreach ( $this->all() as $row ) {
			$key = self::trim_rate( $row['rate'] );

			if ( isset( $choices[ $key ] ) ) {
				continue;
			}

			$choices[ $key ] = sprintf(
				/* translators: 1: what the tax is called, such as VAT. 2: the rate, as a percentage. */
				_x( '%1$s %2$s%%', 'a named tax rate on the line editor', 'polite-reminder' ),
				$row['name'],
				$key
			);
		}

		if ( 1 === count( $choices ) && \PoliteReminder\Support\Settings::get( 'legacy_tax_choices', false ) ) {
			$choices['20'] = __( 'VAT 20%', 'polite-reminder' );
			$choices['5']  = __( 'VAT 5%', 'polite-reminder' );
		}

		return $choices;
	}

	/**
	 * A stored decimal, without the trailing noise the column pads on.
	 *
	 * decimal(8,4) hands back "20.0000", and a label built from it would read
	 * "VAT 20.0000%". The digits that mean something stay: 8.25 is 8.25.
	 */
	private static function trim_rate( string $rate ): string {
		// Only the fraction is trimmed. rtrim on the whole string eats an
		// integer's own zeros too, and 20 became 2.
		if ( ! str_contains( $rate, '.' ) ) {
			return '' === $rate ? '0' : $rate;
		}

		$trimmed = rtrim( rtrim( $rate, '0' ), '.' );

		return '' === $trimmed ? '0' : $trimmed;
	}
}
