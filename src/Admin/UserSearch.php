<?php
/**
 * Finding WordPress users to attach to a client.
 *
 * @package PoliteReminder
 */

declare( strict_types=1 );

namespace PoliteReminder\Admin;

defined( 'ABSPATH' ) || exit;

/**
 * Searches users for the client screen.
 *
 * A plain wp_dropdown_users listed the first 500 accounts and silently stopped.
 * On a site with more registered customers than that, the person you wanted was
 * simply absent with nothing to explain why — which reads as the plugin being
 * broken, and fairly.
 */
final class UserSearch {

	public const ACTION = 'polite_reminder_search_users';
	public const NONCE  = 'polite_reminder_user_search';

	private const LIMIT = 20;

	public function register(): void {
		add_action( 'wp_ajax_' . self::ACTION, [ $this, 'handle' ] );
	}

	public function handle(): void {
		if ( ! current_user_can( Menu::CAPABILITY ) ) {
			wp_send_json_error( [ 'message' => __( 'Not allowed.', 'polite-reminder' ) ], 403 );
		}

		check_ajax_referer( self::NONCE );

		$term = isset( $_GET['term'] ) ? sanitize_text_field( wp_unslash( $_GET['term'] ) ) : '';

		if ( strlen( $term ) < 2 ) {
			wp_send_json_success( [ 'results' => [] ] );
		}

		wp_send_json_success( [ 'results' => self::search( $term ) ] );
	}

	/**
	 * @return array<int, array{id: int, name: string, login: string, email: string}>
	 */
	public static function search( string $term ): array {
		$query = new \WP_User_Query(
			[
				'search'         => '*' . $term . '*',
				'search_columns' => [ 'user_login', 'user_email', 'user_nicename', 'display_name' ],
				'number'         => self::LIMIT,
				'orderby'        => 'display_name',
				'fields'         => [ 'ID', 'display_name', 'user_login', 'user_email' ],
			]
		);

		$results = [];

		foreach ( $query->get_results() as $user ) {
			$results[] = [
				'id'    => (int) $user->ID,
				'name'  => $user->display_name ?: $user->user_login,
				'login' => $user->user_login,
				'email' => $user->user_email,
			];
		}

		return $results;
	}
}
