<?php
/**
 * The question asked before a document is issued to Pending when issuing
 * it emails the client.
 *
 * @package PoliteReminder
 */

declare( strict_types=1 );

namespace PoliteReminder\Admin;

use PoliteReminder\Mail\Notifier;
use PoliteReminder\Support\Notifications;
use PoliteReminder\Support\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * "Issue this estimate? The Estimate Available notification will be emailed
 * to these recipients:", each ticked, then Cancel, Issue without sending and
 * Issue and send (the owner's design, 25 Nov 2026, from a mock-up). Asked
 * only when the notification is on and somebody would receive it; otherwise
 * the document is simply issued. Replaced the browser's own confirm box,
 * which could only stop the issue, not the email.
 *
 * The editor and the lists both ask here who would be emailed — for the
 * client chosen at that moment, which in the editor may not be the one
 * saved — and send the answer with the save: `pr_issue` ('send' or
 * 'quiet') and `pr_issue_to[]`, the addresses left ticked. Those only ever
 * narrow the list the notifier was going to send to.
 */
final class IssueDialog {

	public const ACTION = 'polite_reminder_issue_recipients';
	public const NONCE  = 'polite_reminder_issue';

	public function register(): void {
		add_action( 'wp_ajax_' . self::ACTION, [ $this, 'handle' ] );
	}

	/**
	 * The choice is read wherever a document is issued from, not only on
	 * admin pages: the list's dropdown saves through admin-ajax.
	 */
	public static function register_choice(): void {
		add_filter( 'polite_reminder_issue_recipients', [ self::class, 'chosen' ], 10, 1 );
	}

	/**
	 * What the scripts need to ask.
	 *
	 * @return array<string, string>
	 */
	public static function config(): array {
		return [
			'ajaxUrl' => admin_url( 'admin-ajax.php' ),
			'action'  => self::ACTION,
			'nonce'   => wp_create_nonce( self::NONCE ),
			'cancel'  => __( 'Cancel', 'polite-reminder' ),
			'quiet'   => __( 'Issue without sending', 'polite-reminder' ),
			'send'    => __( 'Issue and send', 'polite-reminder' ),
			'failed'  => __( 'Not saved. Try again.', 'polite-reminder' ),
		];
	}

	public function handle(): void {
		if ( ! current_user_can( Menu::CAPABILITY ) ) {
			wp_send_json_error( [ 'message' => __( 'Not allowed.', 'polite-reminder' ) ], 403 );
		}

		check_ajax_referer( self::NONCE );

		$client = isset( $_POST['client'] ) ? (int) $_POST['client'] : 0;
		$type   = isset( $_POST['type'] ) ? sanitize_key( wp_unslash( $_POST['type'] ) ) : '';

		wp_send_json_success( self::question( $client, $type ) );
	}

	/**
	 * What to ask before issuing a document of this type for this client:
	 * `ask` false when there is nothing to ask.
	 *
	 * @return array<string, mixed>
	 */
	public static function question( int $client, string $type ): array {
		$event  = Notifier::issue_event( $type );
		$people = '' === $event || ! Settings::notify_on( $event ) ? [] : Notifier::people_for( $client, $event );

		if ( [] === $people ) {
			return [ 'ask' => false ];
		}

		/* translators: %s: the name of a notification, such as "Estimate Available". */
		$sentence = __( 'The %s notification will be emailed to these recipients:', 'polite-reminder' );
		$parts    = explode( '%s', $sentence, 2 );

		return [
			'ask'      => true,
			'title'    => sprintf(
				/* translators: %s: what the business calls the document, lower case. */
				__( 'Issue this %s?', 'polite-reminder' ),
				Kind::of( $type )->lower()
			),
			'before'   => $parts[0],
			'name'     => Notifications::events()[ $event ] ?? $event,
			'after'    => $parts[1] ?? '',
			'settings' => add_query_arg(
				[
					'page'         => Menu::SLUG . '-settings',
					'section'      => 'notifications',
					'notification' => $event,
				],
				admin_url( 'admin.php' )
			),
			'contacts' => add_query_arg( [ 'page' => Menu::SLUG . '-clients', 'client' => $client ], admin_url( 'admin.php' ) ) . '#pr-box-people',
			'edit'     => __( 'Edit contacts', 'polite-reminder' ),
			'people'   => array_map(
				static fn( array $person ): array => [ 'name' => $person[0], 'address' => $person[1] ],
				$people
			),
		];
	}

	/**
	 * What the dialog chose for the document being issued in this request:
	 * how ('send' or 'quiet') and the addresses left ticked. Null when
	 * nothing was asked.
	 *
	 * @var array{how: string, to: string[]}|null
	 */
	private static ?array $choice = null;

	/**
	 * Hand over what the dialog chose.
	 *
	 * Called by the two forms the dialog is sent from, the editor's save and
	 * the lists' status dropdown, each straight after its own capability and
	 * nonce checks, with the values it read from its own post. Nothing here
	 * reads the request.
	 *
	 * @param string   $how 'send', 'quiet', or '' when the dialog was not shown.
	 * @param string[] $to  The addresses left ticked.
	 */
	public static function choose( string $how, array $to ): void {
		self::$choice = null;

		if ( '' === $how ) {
			return;
		}

		self::$choice = [
			'how' => $how,
			'to'  => array_values( array_map( 'strtolower', array_filter( $to, 'is_string' ) ) ),
		];
	}

	/** Nothing chosen: an issue from anywhere else tells everybody. */
	public static function forget(): void {
		self::$choice = null;
	}

	/**
	 * Who is left to tell, from what the dialog chose. Nothing chosen,
	 * nothing changed: an issue from anywhere else tells everybody. This
	 * only ever takes people off.
	 *
	 * @param string[] $to
	 * @return string[]
	 */
	public static function chosen( array $to ): array {
		if ( null === self::$choice ) {
			return $to;
		}

		if ( 'send' !== self::$choice['how'] ) {
			return [];
		}

		$keep = self::$choice['to'];

		return array_values(
			array_filter(
				$to,
				static fn( string $one ): bool => in_array( strtolower( self::address( $one ) ), $keep, true )
			)
		);
	}

	/** The address in "Name <address>", or the whole of a bare one. */
	private static function address( string $recipient ): string {
		return 1 === preg_match( '/<([^<>]+)>\s*$/', $recipient, $m ) ? trim( $m[1] ) : trim( $recipient );
	}
}
