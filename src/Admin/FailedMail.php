<?php
/**
 * Automatic emails that could not be sent, for the dashboard.
 *
 * @package PoliteReminder
 */

declare( strict_types=1 );

namespace PoliteReminder\Admin;

use PoliteReminder\Mail\SentLog;

defined( 'ABSPATH' ) || exit;

/**
 * An email that sent itself and failed — an invoice's announcement, or one
 * an add-on sends — was written in the document's
 * History and nowhere anybody would look without opening it. The dashboard's
 * Needs attention lists them until each is dismissed, or the same email to
 * the same document has gone since (the owner, 26 Nov 2026).
 *
 * Dismissed is kept in one option: every failure up to an id (Dismiss on the
 * summary line), and single ids above it.
 */
final class FailedMail {

	public const ACTION = 'polite_reminder_failed_mail_dismiss';
	public const OPTION = 'polite_reminder_failed_mail_dismissed';

	/** More than this and it is one line: the site's mail is likely down, not one address wrong. */
	public const ROWS = 3;

	public function register(): void {
		add_action( 'admin_post_' . self::ACTION, [ self::class, 'dismiss' ] );
	}

	/**
	 * What has not been dismissed, newest first: one an email a document,
	 * however many of its recipients it failed for.
	 *
	 * @return array<int, array{ids: int[], document_id: int, kind: string, number: string, client_id: int, client_name: string}>
	 */
	public static function unseen(): array {
		global $wpdb;

		$seen  = self::seen();
		$table = SentLog::table();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own tables.
		$rows = (array) $wpdb->get_results(
			$wpdb->prepare(
				'SELECT f.id, f.document_id, f.kind, f.document_number, f.client_id, f.client_name FROM %i f'
				// A document deleted since leaves nothing to do.
				. ' JOIN %i d ON d.id = f.document_id'
				. ' WHERE f.sent = 0 AND f.user_id IS NULL AND f.document_id > 0 AND f.id > %d'
				// Gone since, to that document, of that kind: nothing to look at.
				. ' AND NOT EXISTS ( SELECT 1 FROM %i s WHERE s.sent = 1 AND s.document_id = f.document_id AND s.kind = f.kind AND s.id > f.id )'
				. ' ORDER BY f.id DESC LIMIT 200',
				$table,
				\PoliteReminder\Install\Schema::table( 'documents' ),
				$seen['upto'],
				$table
			),
			ARRAY_A
		);

		$found = [];

		foreach ( $rows as $row ) {
			$id = (int) $row['id'];

			if ( in_array( $id, $seen['ids'], true ) ) {
				continue;
			}

			$key = (int) $row['document_id'] . '|' . (string) $row['kind'];

			if ( ! isset( $found[ $key ] ) ) {
				$found[ $key ] = [
					'ids'         => [],
					'document_id' => (int) $row['document_id'],
					'kind'        => (string) $row['kind'],
					'number'      => (string) $row['document_number'],
					'client_id'   => (int) $row['client_id'],
					'client_name' => (string) $row['client_name'],
				];
			}

			$found[ $key ]['ids'][] = $id;
		}

		return array_values( $found );
	}

	/** @return array{upto: int, ids: int[]} */
	private static function seen(): array {
		$stored = get_option( self::OPTION, [] );
		$stored = is_array( $stored ) ? $stored : [];

		return [
			'upto' => (int) ( $stored['upto'] ?? 0 ),
			'ids'  => array_values( array_map( 'intval', (array) ( $stored['ids'] ?? [] ) ) ),
		];
	}

	/**
	 * These dismissed; or, with $upto, everything to that id.
	 *
	 * @param int[] $ids
	 */
	public static function forget( array $ids, int $upto = 0 ): void {
		$seen = self::seen();

		$seen['upto'] = max( $seen['upto'], $upto );
		$seen['ids']  = array_values( array_filter( array_unique( array_merge( $seen['ids'], array_map( 'intval', $ids ) ) ), static fn( int $id ): bool => $id > $seen['upto'] ) );

		update_option( self::OPTION, $seen, false );
	}

	/** The Dismiss link: these ids, or everything to $upto. */
	public static function dismiss_url( array $ids, int $upto = 0 ): string {
		return wp_nonce_url(
			add_query_arg(
				array_filter(
					[
						'action' => self::ACTION,
						'ids'    => implode( ',', array_map( 'intval', $ids ) ),
						'upto'   => $upto,
					]
				),
				admin_url( 'admin-post.php' )
			),
			self::ACTION
		);
	}

	public static function dismiss(): void {
		if ( ! current_user_can( Menu::CAPABILITY ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'polite-reminder' ), 403 );
		}

		check_admin_referer( self::ACTION );

		$ids  = isset( $_GET['ids'] ) ? array_filter( array_map( 'absint', explode( ',', sanitize_text_field( wp_unslash( $_GET['ids'] ) ) ) ) ) : [];
		$upto = isset( $_GET['upto'] ) ? absint( $_GET['upto'] ) : 0;

		self::forget( $ids, $upto );

		wp_safe_redirect( add_query_arg( 'page', Menu::SLUG, admin_url( 'admin.php' ) ) . '#pr-dash-attention' );
		exit;
	}
}
