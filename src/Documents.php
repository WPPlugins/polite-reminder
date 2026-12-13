<?php
/**
 * What documents contribute to the rest of the plugin.
 *
 * @package PoliteReminder
 */

declare( strict_types=1 );

namespace PoliteReminder;

use PoliteReminder\Domain\Client;
use PoliteReminder\Domain\DocumentType;
use PoliteReminder\Domain\Money;
use PoliteReminder\Repository\DocumentRepository;
use PoliteReminder\Support\DateRange;
use PoliteReminder\Support\Settings;
use PoliteReminder\Support\Words;

defined( 'ABSPATH' ) || exit;

/**
 * Fills in the seams the client screens left for documents.
 *
 * The clients list and the delete guard were both written before documents
 * existed, each ending in a filter with a documented shape and a zero for an
 * answer. This is what answers them — so nothing in the client screens has to
 * change now that there is something to say.
 */
final class Documents {

	private DocumentRepository $documents;

	public function __construct( ?DocumentRepository $documents = null ) {
		$this->documents = $documents ?? new DocumentRepository();
	}

	public function register(): void {
		add_filter( 'polite_reminder_client_totals', [ $this, 'client_totals' ], 10, 2 );
		add_filter( 'polite_reminder_client_stats', [ $this, 'client_stats' ], 10, 2 );
		add_filter( 'polite_reminder_client_deletion_blockers', [ $this, 'deletion_blockers' ], 10, 2 );
	}

	/**
	 * @param array<int, array{estimates: int, invoices: int, outstanding: int}> $totals
	 * @param int[]                                                             $ids
	 * @return array<int, array{estimates: int, invoices: int, outstanding: int}>
	 */
	public function client_totals( array $totals, array $ids ): array {
		foreach ( $this->documents->totals_for_clients( $ids ) as $client_id => $found ) {
			$totals[ $client_id ] = array_merge( $totals[ $client_id ] ?? [], $found );
		}

		return $totals;
	}

	/**
	 * The headline figures on a client's record.
	 *
	 * The other half of the seam the list totals already use. The record has
	 * carried these five tiles since before documents existed, four of them
	 * showing a hardcoded zero — so a client with ten paid invoices read as a
	 * client who had never been billed.
	 *
	 * The shape is the screen's, not this class's: labels and tones stay where
	 * they were, and only the numbers come from here.
	 *
	 * @param array<int, array{label: string, value: string, note?: string, tone?: string}> $stats
	 * @return array<int, array{label: string, value: string, note?: string, tone?: string}>
	 */
	public function client_stats( array $stats, Client $client ): array {
		/*
		 * The range the record is showing, read here rather than passed in
		 * because this is a filter on a screen's figures and the screen is
		 * where the query string lives.
		 */
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- choosing a view.
		$range = DateRange::valid( isset( $_GET['range'] ) ? sanitize_key( wp_unslash( $_GET['range'] ) ) : '' );

		$account = $this->documents->account( (int) $client->id, DateRange::since( $range ) );
		$money   = static fn( int $minor ): string => ( new Money( $minor, Settings::currency() ) )->format();

		// What the windowed figures are counting, said on the tile itself.
		$window = DateRange::FALLBACK === $range
			? __( 'All time', 'polite-reminder' )
			: DateRange::label( $range );

		// Each figure opens the documents it counts, for this client.
		$list = static fn( string $type, string $status = '' ): string => add_query_arg(
			array_filter( [ 'page' => \PoliteReminder\Admin\Kind::of( $type )->page, 'client' => (int) $client->id, 'status' => $status ] ),
			admin_url( 'admin.php' )
		);

		foreach ( $stats as $i => $stat ) {
			$stats[ $i ] = match ( $stat['label'] ) {
				__( 'Outstanding', 'polite-reminder' ) => array_merge(
					$stat,
					[
						'value' => $money( $account['outstanding'] ),
						'tone'  => $account['outstanding'] > 0 ? 'owed' : 'quiet',
						'href'  => $list( DocumentType::INVOICE ),
					]
				),
				__( 'Overdue', 'polite-reminder' )     => array_merge(
					$stat,
					[
						'value' => $money( $account['overdue'] ),
						'tone'  => $account['overdue'] > 0 ? 'overdue' : 'quiet',
						'href'  => $list( DocumentType::INVOICE, 'overdue' ),
					]
				),
				__( 'Paid', 'polite-reminder' )        => array_merge(
					$stat,
					[
						'value' => $money( $account['received'] ),
						'note'  => $window,
						'tone'  => $account['received'] > 0 ? 'good' : 'quiet',
						'href'  => $list( DocumentType::INVOICE, 'paid' ),
					]
				),
				__( 'Invoiced', 'polite-reminder' )    => array_merge( $stat, [ 'value' => $money( $account['invoiced'] ), 'note' => $window, 'href' => $list( DocumentType::INVOICE ) ] ),
				__( 'Invoices', 'polite-reminder' )    => array_merge( $stat, [ 'value' => number_format_i18n( $account['invoices'] ), 'note' => $window, 'href' => $list( DocumentType::INVOICE ) ] ),
				Words::plural()                        => array_merge( $stat, [ 'value' => number_format_i18n( $account['estimates'] ), 'note' => $window, 'href' => $list( DocumentType::ESTIMATE ) ] ),
				default                                => $stat,
			};
		}

		return $stats;
	}

	/**
	 * @param string[] $blockers
	 * @return string[]
	 */
	public function deletion_blockers( array $blockers, int $client_id ): array {
		return array_merge( $blockers, $this->documents->deletion_blockers( $client_id ) );
	}
}
