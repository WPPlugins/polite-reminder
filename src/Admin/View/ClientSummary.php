<?php
/**
 * The client's page.
 *
 * @package PoliteReminder
 */

declare( strict_types=1 );

namespace PoliteReminder\Admin\View;

use PoliteReminder\Admin\Menu;
use PoliteReminder\Admin\ClientStats;
use PoliteReminder\Admin\Ui;
use PoliteReminder\Admin\Screen\Clients;
use PoliteReminder\Domain\Client;
use PoliteReminder\Repository\ClientRepository;
use PoliteReminder\Repository\EventStore;
use PoliteReminder\Repository\RecipientRepository;

defined( 'ABSPATH' ) || exit;

/**
 * Everything about one client, in one place, changed where it is read.
 *
 * Drawn the way Settings and the document editor are: the heading with Save
 * at the right of it, then core's panels of fields that are always fields,
 * and one Save for all of it — the details, the billing, who gets which
 * emails, and a note for the history. A new client is the same page with the
 * first two panels.
 */
final class ClientSummary {

	/**
	 * The arrangement this page was last rearranged to. A person's saved order
	 * from before it would put panels back where they no longer belong, so it
	 * is set aside once when this changes.
	 */
	private const LAYOUT = '5';

	private ClientFields $fields;

	public function __construct(
		private readonly RecipientRepository $recipients = new RecipientRepository(),
		private readonly EventStore $events = new EventStore(),
	) {
		$this->fields = new ClientFields();
	}

	/** What a refused save came back with: the errors, and what was typed. */
	public function with( ClientFields $fields ): self {
		$this->fields = $fields;

		return $this;
	}

	/**
	 * The panels: id => [ title, body, context ].
	 *
	 * @return array<string, array{0: string, 1: callable, 2: string}>
	 */
	public function boxes( Client $client ): array {
		$boxes = [
			'pr-box-details' => [
				__( 'Details', 'polite-reminder' ),
				fn() => $this->fields->details( $client ),
			],
			'pr-box-billing' => [
				__( 'Billing', 'polite-reminder' ),
				fn() => $this->fields->billing( $client ),
			],
		];

		// A client not yet saved has nobody on it and nothing in its history.
		if ( null !== $client->id ) {
			$boxes['pr-box-people']   = [ __( 'People', 'polite-reminder' ), fn() => $this->people_body( $client ) ];
			$boxes['pr-box-activity'] = [ __( 'History', 'polite-reminder' ), fn() => ( new ClientActivity( $this->events ) )->render( $client, $this->fields->typed( 'new_note' ) ) ];

			/**
			 * Filters the client page's panels: id => [ title, body callback ].
			 * An add-on adds a panel of its own.
			 *
			 * @param array<string, array{0: string, 1: callable, 2?: string}> $boxes
			 * @param Client                                                 $client
			 */
			$boxes = (array) apply_filters( 'polite_reminder_client_boxes', $boxes, $client );
		}

		foreach ( $boxes as $id => $box ) {
			$boxes[ $id ] = [ (string) $box[0], $box[1], 'normal' ];
		}

		return $boxes;
	}

	/**
	 * Tell WordPress what is on this screen. The panels can be dragged and
	 * closed, and both are remembered; there is no Screen Options (the
	 * owner's call, as on Settings), so none can be hidden — and one hidden
	 * from it before would have no way back, so nothing is.
	 */
	public function register_boxes( \WP_Screen $screen, Client $client ): void {
		Ui::sortable_support( $screen->id );

		add_filter( 'screen_options_show_screen', '__return_false' );
		add_filter(
			'hidden_meta_boxes',
			static fn( array $hidden, \WP_Screen $for ): array => $for->id === $screen->id ? [] : $hidden,
			10,
			2
		);

		$user = get_current_user_id();

		if ( $user > 0 && self::LAYOUT !== get_user_meta( $user, 'polite_reminder_client_layout', true ) ) {
			delete_user_meta( $user, 'meta-box-order_' . $screen->id );
			update_user_meta( $user, 'polite_reminder_client_layout', self::LAYOUT );
		}

		foreach ( $this->boxes( $client ) as $id => [ $title, $body, $context ] ) {
			add_meta_box( $id, $title, $body, $screen, $context );
		}
	}

	private static function url( array $args = [] ): string {
		return add_query_arg( array_merge( [ 'page' => Menu::SLUG . '-clients' ], $args ), admin_url( 'admin.php' ) );
	}

	/** The page, for a client or for a new one (a Client with no id). */
	public function render( Client $client ): void {
		$screen = get_current_screen();
		$id     = $screen instanceof \WP_Screen ? $screen->id : 'polite-reminder-client';
		$saved  = null !== $client->id;

		echo '<div class="wrap pr-client-page">';

		printf( '<form id="pr-client-form" method="post" action="%s" novalidate>', esc_url( admin_url( 'admin-post.php' ) ) );
		printf( '<input type="hidden" name="action" value="%s"><input type="hidden" name="client_id" value="%d">', esc_attr( Clients::SAVE_ACTION ), (int) $client->id );
		wp_nonce_field( Clients::SAVE_ACTION );

		$this->header( $client );
		$this->fields->notices();

		if ( $saved ) {
			Ui::stats( ClientStats::for_client( $client, $this->recipients ) );
		}

		echo '<div class="pr-record">';
		do_meta_boxes( $id, 'normal', $client );
		echo '</div></form>';

		self::config( $client );

		echo '</div>';
	}

	/**
	 * The heading, as Settings has it: where this is ahead of the client's
	 * name, and at the right what is done to the record — archive, delete,
	 * and Save.
	 */
	private function header( Client $client ): void {
		echo '<div class="pr-nav"><div class="pr-nav-plain pr-nav-head"><div class="pr-nav-title">';

		printf(
			'<h1 class="wp-heading-inline"><span class="pr-crumb"><a href="%1$s">%2$s</a></span>%3$s</h1>',
			esc_url( self::url() ),
			esc_html__( 'Clients', 'polite-reminder' ),
			esc_html( null === $client->id ? __( 'Add Client', 'polite-reminder' ) : $client->display_name() )
		);

		if ( $client->is_archived() ) {
			printf( '<span class="pr-status-chip pr-status-chip-grey">%s</span>', esc_html__( 'Archived', 'polite-reminder' ) );
		}

		echo '</div><div class="pr-nav-save">';

		if ( null !== $client->id ) {
			$this->record_actions( $client );
		}

		submit_button( __( 'Save', 'polite-reminder' ), 'primary', 'submit', false );

		echo '</div></div></div><hr class="wp-header-end">';
	}

	/** Archive or restore, and delete where nothing stops it: the editor's icon buttons. */
	private function record_actions( Client $client ): void {
		$id       = (int) $client->id;
		$action   = $client->is_archived() ? 'restore' : 'archive';
		$label    = $client->is_archived() ? __( 'Restore client', 'polite-reminder' ) : __( 'Archive client', 'polite-reminder' );
		$blockers = ( new ClientRepository() )->deletion_blockers( $id );

		printf(
			'<a href="%1$s" class="button pr-icon-button" aria-label="%2$s" title="%2$s"><span class="dashicons dashicons-%3$s" aria-hidden="true"></span></a>',
			esc_url( wp_nonce_url( self::url( [ 'action' => $action, 'client' => $id, 'back' => 'client' ] ), \PoliteReminder\Admin\Screen\Clients::row_nonce( $action, $id ) ) ),
			esc_attr( $label ),
			esc_attr( $client->is_archived() ? 'backup' : 'archive' )
		);

		// Kept, but still a button: pressing it says why, rather than doing nothing.
		if ( [] !== $blockers ) {
			printf(
				'<a href="%1$s" class="button pr-icon-button" data-pr-blocked="%2$s" aria-label="%3$s" title="%3$s"><span class="dashicons dashicons-trash" aria-hidden="true"></span></a>',
				esc_url( wp_nonce_url( self::url( [ 'action' => 'delete', 'client' => $id, 'back' => 'client' ] ), \PoliteReminder\Admin\Screen\Clients::row_nonce( 'delete', $id ) ) ),
				esc_attr( self::undeletable( $client, $blockers ) ),
				esc_attr__( 'Delete permanently', 'polite-reminder' )
			);

			return;
		}

		printf(
			'<a href="%1$s" class="button pr-icon-button pr-icon-danger" onclick="return confirm(%2$s)" aria-label="%3$s" title="%3$s"><span class="dashicons dashicons-trash" aria-hidden="true"></span></a>',
			esc_url( wp_nonce_url( self::url( [ 'action' => 'delete', 'client' => $id ] ), \PoliteReminder\Admin\Screen\Clients::row_nonce( 'delete', $id ) ) ),
			esc_attr(
				(string) wp_json_encode(
					sprintf(
						/* translators: %s: the client name. */
						__( 'Delete %s permanently? Its people and history go with it. This cannot be undone.', 'polite-reminder' ),
						$client->display_name()
					)
				)
			),
			esc_attr__( 'Delete permanently', 'polite-reminder' )
		);
	}

	/**
	 * Why a client cannot be deleted, in a sentence.
	 *
	 * @param string[] $blockers What is attached, such as "3 invoices".
	 */
	public static function undeletable( Client $client, array $blockers ): string {
		return sprintf(
			/* translators: 1: the client's name. 2: what is attached, such as "4 invoices and 3 estimates". */
			__( '%1$s has %2$s, so it cannot be deleted. Archive it instead.', 'polite-reminder' ),
			$client->display_name(),
			ClientFields::sentence_list( $blockers )
		);
	}

	/** What the page's script needs. */
	private static function config( Client $client ): void {
		// On the page's own script, which Clients enqueued for the footer.
		wp_add_inline_script(
			'polite-reminder-client-page',
			'window.PoliteReminderClient = ' . wp_json_encode(
				[
					'ajaxUrl' => admin_url( 'admin-ajax.php' ),
					'client'  => (int) $client->id,
					'users'   => [
						'action' => \PoliteReminder\Admin\UserSearch::ACTION,
						'nonce'  => wp_create_nonce( \PoliteReminder\Admin\UserSearch::NONCE ),
						'none'   => __( 'No matching users', 'polite-reminder' ),
					],
					'names'   => [
						'business'   => __( 'Company name', 'polite-reminder' ),
						'individual' => __( 'Full name', 'polite-reminder' ),
					],
					'failed'  => __( 'That did not work. Check your connection and try again.', 'polite-reminder' ),
				]
			) . ';',
			'before'
		);
	}

	/**
	 * The People panel's body: drawn here, and again after somebody is added
	 * or removed, or an add-on's action on a person is done.
	 *
	 * @param array{0: string, 1: string}|array{} $said What that came to: tone and text.
	 */
	public function people_body( Client $client, array $said = [] ): void {
		echo '<div data-pr-panel="people">';
		( new ClientPeople( $this->recipients ) )->view( $client, $this->fields, $said );
		echo '</div>';
	}
}
