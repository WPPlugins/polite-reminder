<?php
/**
 * Adding a client without leaving the document you are writing.
 *
 * @package PoliteReminder
 */

declare( strict_types=1 );

namespace PoliteReminder\Admin;

use PoliteReminder\Domain\Client;
use PoliteReminder\Repository\ClientRepository;

defined( 'ABSPATH' ) || exit;

/**
 * Creates a client from the document screens.
 *
 * The client record has a screen of its own with two dozen fields on it, and
 * this is not a second copy of that. It takes the two things you know when
 * somebody rings up wanting a quotation — who they are, and where to send it —
 * and leaves the rest to be filled in later on the record itself.
 *
 * The alternative was a link to the clients screen, which means leaving a
 * half-written estimate to go and fill in a form, and coming back to a blank
 * one. That is the whole reason this exists.
 */
final class ClientCreate {

	public const ACTION = 'polite_reminder_create_client';
	public const NONCE  = 'polite_reminder_client_create';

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

		$name  = isset( $_POST['name'] ) ? sanitize_text_field( wp_unslash( $_POST['name'] ) ) : '';
		$email = isset( $_POST['email'] ) ? trim( sanitize_text_field( wp_unslash( $_POST['email'] ) ) ) : '';
		$type  = isset( $_POST['type'] ) && Client::TYPE_INDIVIDUAL === sanitize_key( wp_unslash( $_POST['type'] ) )
			? Client::TYPE_INDIVIDUAL
			: Client::TYPE_BUSINESS;

		$name = trim( $name );

		if ( '' === $name ) {
			wp_send_json_error( [ 'field' => 'name', 'message' => __( 'A client needs a name.', 'polite-reminder' ) ], 400 );
		}

		/*
		 * The same rule the client screen keeps: a mistyped address is
		 * refused rather than quietly stored, because an invoice sent to
		 * nobody looks exactly like an invoice sent.
		 */
		if ( '' !== $email && ! is_email( $email ) ) {
			wp_send_json_error( [ 'field' => 'email', 'message' => __( 'That does not look like an email address.', 'polite-reminder' ) ], 400 );
		}

		$candidate = Client::from_row(
			[
				'type'  => $type,
				'name'  => $name,
				'email' => '' === $email ? null : sanitize_email( $email ),
			]
		);

		/*
		 * Somebody already on the list is pointed out, not substituted.
		 *
		 * This chose the match outright to begin with, which was wrong twice
		 * over: two clients can honestly share a name — two Smiths, two firms
		 * called after the same village — and even when it is the same one,
		 * quietly attaching a record you did not pick is a decision taken out
		 * of your hands. The same rule the client screen keeps: show what was
		 * found, and let the person who can tell decide.
		 */
		$matches = $this->clients->find_matches( $candidate );

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- checked above.
		$anyway = ! empty( $_POST['allow_duplicate'] );

		if ( [] !== $matches && ! $anyway ) {
			wp_send_json_success(
				[
					'held'    => true,
					'message' => _n(
						'Somebody like this is already on the list.',
						'These are already on the list.',
						count( $matches ),
						'polite-reminder'
					),
					/*
					 * Capped. The list hangs under a field on a document
					 * screen, and a name shared by thirty archived records
					 * would push the estimate off the bottom of the window.
					 */
					'matches' => array_map(
						fn( $match ): array => $this->describe( $match->client ),
						array_slice( $matches, 0, 5 )
					),
				]
			);
		}

		$saved = $this->clients->save( $candidate );

		wp_send_json_success( array_merge( $this->describe( $saved ), [ 'held' => false ] ) );
	}

	/**
	 * The same shape ClientSearch sends, so the field can take it without
	 * knowing which of the two it came from.
	 *
	 * @return array{id: int, name: string, note: string, address: string[], terms: ?int}
	 */
	private function describe( Client $client ): array {
		return [
			'id'      => (int) $client->id,
			'name'    => $client->display_name(),
			'note'    => implode( ', ', array_filter( [ $client->email, $client->address['city'] ?? null ] ) ),
			'address' => $client->address_lines(),
			'terms'   => $client->payment_terms,
		];
	}
}
