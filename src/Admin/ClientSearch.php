<?php
/**
 * Finding a client to put a document on.
 *
 * @package PoliteReminder
 */

declare( strict_types=1 );

namespace PoliteReminder\Admin;

use PoliteReminder\Domain\Client;
use PoliteReminder\Repository\ClientRepository;

defined( 'ABSPATH' ) || exit;

/**
 * Searches clients for the document screens, and lists them when nothing has
 * been typed yet.
 *
 * A select listing every client is fine for twenty and useless for two
 * thousand, and the point at which it stops being fine is not announced — the
 * same trap a plain user dropdown fell into on the client screen. So the list
 * is capped and the caller is told the real total, which is what lets it say
 * "showing 50 of 340" rather than quietly pretending 50 is all of them.
 *
 * An empty term is a question, not a mistake: it means "who is there?", and
 * refusing to answer it is what made the field a search box you had to already
 * know the answer to use.
 */
final class ClientSearch {

	public const ACTION = 'polite_reminder_search_clients';
	public const NONCE  = 'polite_reminder_client_search';

	/**
	 * How many to send back at once.
	 *
	 * The list scrolls, so this is not the handful a dropdown can show without
	 * becoming unusable — it is how many are worth sending before typing a
	 * letter or two narrows it far better than scrolling ever will.
	 */
	private const LIMIT = 50;

	private ClientRepository $clients;

	public function __construct( ?ClientRepository $clients = null ) {
		$this->clients = $clients ?? new ClientRepository();
	}

	public function register(): void {
		add_action( 'wp_ajax_' . self::ACTION, [ $this, 'handle' ] );
	}

	public function handle(): void {
		if ( ! current_user_can( Menu::CAPABILITY ) ) {
			wp_send_json_error( [ 'message' => __( 'Not allowed.', 'polite-reminder' ) ], 403 );
		}

		check_ajax_referer( self::NONCE );

		$term = isset( $_GET['term'] ) ? sanitize_text_field( wp_unslash( $_GET['term'] ) ) : '';

		$found = $this->clients->query(
			[
				'search'   => $term,
				'status'   => Client::STATUS_ACTIVE,
				'per_page' => self::LIMIT,
			]
		);

		$results = [];

		foreach ( $found['items'] as $client ) {
			$results[] = [
				'id'   => (int) $client->id,
				'name' => $client->display_name(),
				'note' => implode( ', ', array_filter( [ $client->email, $client->address['city'] ?? null ] ) ),
				/*
				 * The address travels with the name. The document shows it
				 * under the field, and choosing a different client used to
				 * leave the last one's address sitting there — a document
				 * addressed to one company at another's premises, until the
				 * page was reloaded.
				 */
				'address' => $client->address_lines(),
				'terms'   => $client->payment_terms,
			];
		}

		/*
		 * The total is the count matching the term, not the count returned, so
		 * the field can say when it is showing part of the answer.
		 */
		wp_send_json_success(
			[
				'results' => $results,
				'total'   => (int) $found['total'],
			]
		);
	}
}
