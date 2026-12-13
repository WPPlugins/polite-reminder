<?php
/**
 * Every email the plugin sent, or tried to.
 *
 * @package PoliteReminder
 */

declare( strict_types=1 );

namespace PoliteReminder\Mail;

use PoliteReminder\Admin\Menu;
use PoliteReminder\Domain\Client;
use PoliteReminder\Domain\Document;
use PoliteReminder\Install\Schema;
use PoliteReminder\Repository\ClientRepository;
use PoliteReminder\Repository\DocumentRepository;
use PoliteReminder\Support\Notifications;

defined( 'ABSPATH' ) || exit;

/**
 * Written by `Postman::send()`, the one place every email leaves, a row a
 * recipient, whether it went or not (the owner asked for a record of
 * every notification, 25 Nov 2026). Before it, only an email about a document
 * left a trace, as a sentence in that document's History.
 *
 * Who sent it is the member of staff whose press of a button sent it; an
 * email that sends itself — an announcement on issuing, anything a
 * client's own action set off — names nobody, and the
 * page says Automatic. `Postman::by_itself()` marks the first kind where a
 * member of staff happens to be the one saving.
 */
final class SentLog {

	public static function table(): string {
		return Schema::table( 'sent_mail' );
	}

	/**
	 * The kinds of email that are not notifications, by name.
	 *
	 * @return array<string, string>
	 */
	public static function others(): array {
		return (array) apply_filters(
			'polite_reminder_sent_kinds',
			[
				'test' => __( 'Test message', 'polite-reminder' ),
			]
		);
	}

	/**
	 * Every kind, by name: the notifications, then the rest.
	 *
	 * @return array<string, string>
	 */
	public static function kinds(): array {
		return Notifications::events() + self::others();
	}

	public static function kind_label( string $kind ): string {
		return self::kinds()[ $kind ] ?? ( '' !== $kind ? $kind : __( 'Email', 'polite-reminder' ) );
	}

	/**
	 * An address as written to it: "Kit Lowe <kit@example.com>" is two parts.
	 *
	 * @return array{0: string, 1: string} The address and the name.
	 */
	public static function split( string $to ): array {
		if ( 1 === preg_match( '/^\s*"?([^"<]*?)"?\s*<([^>]+)>\s*$/', $to, $found ) ) {
			return [ trim( $found[2] ), trim( $found[1] ) ];
		}

		return [ trim( $to ), '' ];
	}

	public static function record( Letter $letter, bool $sent, string $reason, bool $automatic ): void {
		global $wpdb;

		$document = $letter->document_id > 0 ? ( new DocumentRepository() )->find( $letter->document_id ) : null;
		$client   = $letter->client_id > 0 ? $letter->client_id : ( $document instanceof Document ? $document->client_id : 0 );
		$named    = $client > 0 ? ( new ClientRepository() )->find( $client ) : null;
		$user     = get_current_user_id();
		// Only a member of staff is named: a client who is signed in set it off but did not send it.
		$by = ! $automatic && $user > 0 && user_can( $user, Menu::CAPABILITY ) ? $user : null;

		foreach ( $letter->to as $to ) {
			[ $address, $name ] = self::split( (string) $to );

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- a log of our own.
			$wpdb->insert(
				self::table(),
				[
					'sent_at'         => current_time( 'mysql' ),
					'kind'            => mb_substr( $letter->kind, 0, 40 ),
					'subject'         => mb_substr( $letter->subject, 0, 255 ),
					'recipient'       => mb_substr( $address, 0, 190 ),
					'recipient_name'  => mb_substr( $name, 0, 190 ),
					'client_id'       => $client,
					'client_name'     => $named instanceof Client ? mb_substr( $named->name, 0, 190 ) : '',
					'document_id'     => $document instanceof Document ? (int) $document->id : 0,
					'document_type'   => $document instanceof Document ? $document->type : '',
					'document_number' => $document instanceof Document ? mb_substr( $document->number, 0, 60 ) : '',
					'user_id'         => $by,
					'sent'            => $sent ? 1 : 0,
					'reason'          => $sent ? '' : mb_substr( '' !== $reason ? $reason : __( 'The mail system did not say why.', 'polite-reminder' ), 0, 255 ),
				]
			);
		}
	}

	/**
	 * The rows asked for, newest first, and how many there are in all.
	 *
	 * @param array{from?: string, to?: string, search?: string, kind?: string, sent?: string} $asked
	 * @return array{rows: array<int, array<string, mixed>>, total: int}
	 */
	public static function find( array $asked, int $page = 1, int $per = 25 ): array {
		global $wpdb;

		[ $where, $args ] = self::where( $asked );

		$table = self::table();
		$sql   = "SELECT * FROM %i WHERE {$where} ORDER BY sent_at DESC, id DESC";
		$count = "SELECT COUNT(*) FROM %i WHERE {$where}";

		if ( $per > 0 ) {
			$sql   .= ' LIMIT %d OFFSET %d';
			$limits = [ $per, max( 0, $page - 1 ) * $per ];
		} else {
			$limits = [];
		}

		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery, PluginCheck.Security.DirectDB.UnescapedDBParameter -- the clauses are built from fixed text; the table and the values are prepared.
		$rows  = (array) $wpdb->get_results( $wpdb->prepare( $sql, $table, ...array_merge( $args, $limits ) ), ARRAY_A );
		$total = (int) $wpdb->get_var( $wpdb->prepare( $count, $table, ...$args ) );
		// phpcs:enable

		return [ 'rows' => $rows, 'total' => $total ];
	}

	/**
	 * @param array{from?: string, to?: string, search?: string, kind?: string, sent?: string} $asked
	 * @return array{0: string, 1: array<int, string|int>}
	 */
	private static function where( array $asked ): array {
		global $wpdb;

		$where = [ '1=1' ];
		$args  = [];

		if ( '' !== ( $asked['from'] ?? '' ) ) {
			$where[] = 'sent_at >= %s';
			$args[]  = $asked['from'] . ' 00:00:00';
		}

		if ( '' !== ( $asked['to'] ?? '' ) ) {
			$where[] = 'sent_at <= %s';
			$args[]  = $asked['to'] . ' 23:59:59';
		}

		if ( '' !== ( $asked['kind'] ?? '' ) ) {
			$where[] = 'kind = %s';
			$args[]  = $asked['kind'];
		}

		if ( 'sent' === ( $asked['sent'] ?? '' ) || 'failed' === ( $asked['sent'] ?? '' ) ) {
			$where[] = 'sent = %d';
			$args[]  = 'sent' === $asked['sent'] ? 1 : 0;
		}

		$search = trim( (string) ( $asked['search'] ?? '' ) );

		if ( '' !== $search ) {
			$like    = '%' . $wpdb->esc_like( $search ) . '%';
			$where[] = '(recipient LIKE %s OR recipient_name LIKE %s OR client_name LIKE %s OR document_number LIKE %s OR subject LIKE %s)';
			array_push( $args, $like, $like, $like, $like, $like );
		}

		return [ implode( ' AND ', $where ), $args ];
	}

	/**
	 * A client erased takes the addresses written to on its behalf with it.
	 */
	public static function forget_client( int $client_id ): void {
		global $wpdb;

		$wpdb->delete( self::table(), [ 'client_id' => $client_id ] ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a log of our own.
	}
}
