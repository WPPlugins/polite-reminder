<?php
/**
 * Headline figures for a client.
 *
 * @package PoliteReminder
 */

declare( strict_types=1 );

namespace PoliteReminder\Admin;

use PoliteReminder\Domain\Money;
use PoliteReminder\Support\Settings;
use PoliteReminder\Support\Words;
use PoliteReminder\Domain\Client;
use PoliteReminder\Repository\RecipientRepository;

defined( 'ABSPATH' ) || exit;

/**
 * What a client owes and what has been sent them.
 *
 * Filtered rather than worked out here, because the numbers come from
 * documents — which do not exist yet. When they do they populate these without
 * either screen changing. The zeroes are honest in the meantime: a client with
 * no invoices does owe nothing.
 */
final class ClientStats {

	/**
	 * @return array<int, array{label: string, value: string, note?: string, tone?: string}>
	 */
	public static function for_client( Client $client, ?RecipientRepository $recipients = null ): array {
		$people = null === $client->id
			? 0
			: count( ( $recipients ?? new RecipientRepository() )->for_client( (int) $client->id ) );

		// Nothing owed reads as calm; a balance reads as something to act on.
		// Written as a comparison now so it is already right when documents land.
		$outstanding = 0;

		$stats = [
			/*
			 * Overdue leads, then the outstanding it is part of. The first
			 * figure on the page should be the one you would act on, and red
			 * against amber settles which that is before the numbers are read.
			 */
			[
				'label' => __( 'Overdue', 'polite-reminder' ),
				'value' => self::money( 0 ),
				'note'  => __( 'Late, as of today', 'polite-reminder' ),
				'tone'  => 'quiet',
			],
			[
				'label' => __( 'Outstanding', 'polite-reminder' ),
				'value' => self::money( $outstanding ),
				'note'  => __( 'Owed, as of today', 'polite-reminder' ),
				'tone'  => $outstanding > 0 ? 'owed' : 'quiet',
			],
			/*
			 * The one figure here that is good news. Nearly derivable —
			 * invoiced less outstanding — but not quite: this counts money
			 * recorded against a draft, and an overpayment, neither of which
			 * that subtraction would find. And a row of four money figures
			 * where three are things you are owed reads as a debt collection
			 * screen rather than an account.
			 */
			[
				'label' => __( 'Paid', 'polite-reminder' ),
				'value' => self::money( 0 ),
				'note'  => __( 'All time', 'polite-reminder' ),
				'tone'  => 'good',
			],
			[
				'label' => __( 'Invoiced', 'polite-reminder' ),
				'value' => self::money( 0 ),
				'note'  => __( 'All time', 'polite-reminder' ),
			],
			[
				'label' => __( 'Invoices', 'polite-reminder' ),
				'value' => '0',
			],
			[
				'label' => Words::plural(),
				'value' => '0',
			],
			[
				'key'   => 'people',
				'label' => __( 'People', 'polite-reminder' ),
				'value' => number_format_i18n( $people ),
				'note'  => __( 'Receive documents', 'polite-reminder' ),
			],
		];

		/**
		 * Filters the headline figures for a client.
		 *
		 * @param array  $stats  Each with label, value, and optionally key, note, tone, href and new_tab.
		 * @param Client $client The client.
		 */
		return apply_filters( 'polite_reminder_client_stats', $stats, $client );
	}

	/** Minor units as money, in the one currency the site uses. */
	private static function money( int $minor ): string {
		return ( new Money( $minor, Settings::currency() ) )->format();
	}
}
