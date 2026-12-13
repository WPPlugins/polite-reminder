<?php
/**
 * What an estimate offers, as one string.
 *
 * @package PoliteReminder
 */

declare( strict_types=1 );

namespace PoliteReminder\Support;

use PoliteReminder\Domain\Document;
use PoliteReminder\Domain\LineInput;
use PoliteReminder\Repository\DocumentRepository;

defined( 'ABSPATH' ) || exit;

/**
 * The client's Accept form carries the version of the estimate it was drawn
 * from, and an answer to a different version is not recorded: a tab left
 * open from yesterday accepted whatever the estimate had since been changed
 * to (review A10, 26 Nov 2026). Who it is for, its lines as stored, its
 * words and its total; not its status or dates, which change without
 * changing what is offered.
 */
final class Offer {

	public static function version( Document $document ): string {
		$lines = [];

		foreach ( ( new DocumentRepository() )->lines( (int) $document->id ) as $line ) {
			$input = $line->input;

			/**
			 * Filters what of a line is part of what an estimate offers:
			 * a change to any of it makes an open Accept form out of date.
			 *
			 * @param array<int, mixed> $parts What is offered.
			 * @param LineInput         $input The line.
			 */
			$lines[] = (array) apply_filters(
				'polite_reminder_offer_line',
				[
					$input->kind,
					$input->description,
					Decimal::tidy( $input->quantity ),
					Decimal::tidy( $input->unit_rate ),
					$input->discount_type,
					Decimal::tidy( $input->discount_percent ),
					$input->discount_amount,
					Decimal::tidy( $input->tax_rate ),
				],
				$input
			);
		}

		return substr(
			hash( 'sha256', (string) wp_json_encode( [ $document->client_id, $document->currency, (string) $document->subject, (string) $document->notes, (string) $document->terms, $lines ] ) ),
			0,
			32
		);
	}
}
