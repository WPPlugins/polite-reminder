<?php
/**
 * Which record here came from which record there.
 *
 * What makes an import safe to run twice, and what lets one be taken back:
 * a client or a document already in the map is not brought across again, and
 * undoing an import removes exactly what the map says it made — never
 * something a person has since entered by hand.
 *
 * @package PoliteReminder
 */

declare( strict_types=1 );

namespace PoliteReminder\Import;

use PoliteReminder\Install\Schema;

defined( 'ABSPATH' ) || exit;

final class Map {

	public const CLIENT   = 'client';
	public const DOCUMENT = 'document';
	public const PAYMENT  = 'payment';

	/**
	 * What a dry run adds to a source's key to keep its own notes of what
	 * it would have made, apart from what an import did make.
	 */
	public const CHECK = '~check';

	public function __construct( private readonly string $source ) {}

	private static function table(): string {
		return Schema::table( 'import_map' );
	}

	/** Forget everything this source has here. Not an undo: nothing the rows point at is touched. */
	public function clear(): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table
		$wpdb->delete( self::table(), [ 'source' => $this->source ] );
	}

	/** When this source last made something, as the site's clock had it, or null when it never has. */
	public function latest(): ?string {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table
		$when = $wpdb->get_var( $wpdb->prepare( 'SELECT MAX(created_at) FROM %i WHERE source = %s', self::table(), $this->source ) );

		return null === $when || '' === $when ? null : (string) $when;
	}

	/**
	 * The day each of these documents was imported, by id, from whichever
	 * source brought it. A document made here is not in it.
	 *
	 * @param int[] $ids
	 * @return array<int, string> Y-m-d.
	 */
	public static function imported_on( array $ids ): array {
		global $wpdb;

		$ids = array_values( array_filter( array_map( 'intval', $ids ) ) );

		if ( [] === $ids ) {
			return [];
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table
		$rows = (array) $wpdb->get_results(
			$wpdb->prepare(
				'SELECT local_id, MIN(created_at) AS made FROM %i WHERE kind = %s AND source NOT LIKE %s AND local_id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ') GROUP BY local_id',
				...[ self::table(), self::DOCUMENT, '%' . $wpdb->esc_like( self::CHECK ), ...$ids ]
			),
			ARRAY_A
		);

		$on = [];

		foreach ( $rows as $row ) {
			$on[ (int) $row['local_id'] ] = substr( (string) $row['made'], 0, 10 );
		}

		return $on;
	}

	/** The id here of a source's record, or null when it has not been brought across. */
	public function find( string $kind, string $source_id ): ?int {
		global $wpdb;

		if ( '' === $source_id ) {
			return null;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table
		$id = $wpdb->get_var(
			$wpdb->prepare(
				'SELECT local_id FROM %i WHERE source = %s AND kind = %s AND source_id = %s',
				self::table(),
				$this->source,
				$kind,
				$source_id
			)
		);

		return null === $id ? null : (int) $id;
	}

	public function put( string $kind, string $source_id, int $local_id ): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table
		$wpdb->query(
			$wpdb->prepare(
				'INSERT INTO %i (source, kind, source_id, local_id, created_at) VALUES (%s, %s, %s, %d, %s) '
				. 'ON DUPLICATE KEY UPDATE local_id = VALUES(local_id)',
				self::table(),
				$this->source,
				$kind,
				$source_id,
				$local_id,
				current_time( 'mysql' )
			)
		);
	}

	public function forget( string $kind, string $source_id ): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table
		$wpdb->delete(
			self::table(),
			[
				'source'    => $this->source,
				'kind'      => $kind,
				'source_id' => $source_id,
			]
		);
	}

	/**
	 * Some of what this source made, newest first — the order to undo in.
	 *
	 * @return list<array{source_id: string, local_id: int}>
	 */
	public function made( string $kind, int $limit ): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT source_id, local_id FROM %i WHERE source = %s AND kind = %s ORDER BY id DESC LIMIT %d',
				self::table(),
				$this->source,
				$kind,
				$limit
			),
			ARRAY_A
		);

		return array_map(
			static fn( array $row ): array => [
				'source_id' => (string) $row['source_id'],
				'local_id'  => (int) $row['local_id'],
			],
			(array) $rows
		);
	}

	/**
	 * How many of each kind this source has made.
	 *
	 * @return array<string, int>
	 */
	public function counts(): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table
		$rows = $wpdb->get_results(
			$wpdb->prepare( 'SELECT kind, COUNT(*) AS n FROM %i WHERE source = %s GROUP BY kind', self::table(), $this->source ),
			ARRAY_A
		);

		$out = [];

		foreach ( (array) $rows as $row ) {
			$out[ (string) $row['kind'] ] = (int) $row['n'];
		}

		return $out;
	}
}
