<?php
/**
 * Clients screen.
 *
 * @package PoliteReminder
 */

declare( strict_types=1 );

namespace PoliteReminder\Admin\Screen;

use PoliteReminder\Admin\ClientsListTable;
use PoliteReminder\Admin\FormState;
use PoliteReminder\Admin\Menu;
use PoliteReminder\Admin\Ui;
use PoliteReminder\Admin\View\ClientFields;
use PoliteReminder\Admin\View\ClientPeople;
use PoliteReminder\Admin\View\ClientSummary;
use PoliteReminder\Domain\Client;
use PoliteReminder\Domain\ClientDiff;
use PoliteReminder\Domain\Event;
use PoliteReminder\Domain\ClientMatch;
use PoliteReminder\Domain\MatchKey;
use PoliteReminder\Repository\EventStore;
use PoliteReminder\Repository\ClientRepository;
use PoliteReminder\Repository\RecipientRepository;
use PoliteReminder\Support\Countries;
use PoliteReminder\Support\Input;

defined( 'ABSPATH' ) || exit;

/**
 * Lists, edits and saves clients.
 *
 * Saving happens on admin_post rather than while rendering, so a successful
 * save can redirect. Without that, a refresh resubmits the form and you get
 * duplicate clients — the classic reason to answer a POST with a redirect
 * rather than a page.
 */
final class Clients {

	/** The nonce for one action on one client: a link to archive it cannot delete it. */
	public static function row_nonce( string $action, int $id ): string {
		return 'polite_reminder_client_' . $action . '_' . $id;
	}

	public const SAVE_ACTION = 'polite_reminder_save_client';

	/**
	 * The fields the client's page is drawn again from after a refused
	 * save. Only these are read for it; the People ticks are read
	 * separately, each as what it is.
	 */
	private const REDRAWN = [
		'type',
		'name',
		'address_line1',
		'address_line2',
		'address_city',
		'address_region',
		'address_postcode',
		'address_country',
		'contact_name',
		'email',
		'phone',
		'website',
		'tax_number',
		'payment_terms',
		'new_name',
		'new_email',
		'new_note',
	];

	/** Somebody added to People, straight away. */
	public const ADD_PERSON = 'polite_reminder_add_person';

	/** Somebody taken off People, straight away. */
	public const REMOVE_PERSON = 'polite_reminder_remove_person';

	private ClientRepository $clients;
	private RecipientRepository $recipients;
	private EventStore $events;

	/**
	 * Built when the screen is prepared, so its panels can register early.
	 *
	 * Static, because the object that prepares the screen is not the one that
	 * draws it: the menu draws with an instance of its own. The panels are
	 * the prepared page's closures, so drawing with a second page gave the
	 * refused save's stash to the second while the panels read the first —
	 * the duplicate notice appeared and every field came back empty.
	 */
	private static ?ClientSummary $page = null;

	public function __construct( ?ClientRepository $clients = null, ?RecipientRepository $recipients = null, ?EventStore $events = null ) {
		$this->clients    = $clients ?? new ClientRepository();
		$this->recipients = $recipients ?? new RecipientRepository();
		$this->events     = $events ?? new EventStore();
	}

	public function register(): void {
		add_action( 'admin_post_' . self::SAVE_ACTION, [ $this, 'handle_save' ] );

		// People's Add and Remove act at once: in place, or as a link without the script.
		foreach ( [ self::ADD_PERSON => 'handle_add_person', self::REMOVE_PERSON => 'handle_remove_person' ] as $hook => $method ) {
			add_action( 'admin_post_' . $hook, [ $this, $method ] );
			add_action( 'wp_ajax_' . $hook, [ $this, $method ] );
		}

		// Never leave a row pointing at an account that no longer exists.
		add_action( 'deleted_user', [ $this->recipients, 'forget_user' ] );
		add_action( 'admin_init', [ $this, 'handle_bulk_action' ] );
		add_action( 'admin_init', [ $this, 'handle_row_action' ] );

		/*
		 * Set up while the screen loads rather than at render time, because
		 * core builds the Screen Options panel before the callback that draws
		 * the table runs. Keyed off the screen itself rather than a guessed
		 * load-{hook} name, which depends on how the parent menu title was
		 * sanitised into a screen id.
		 */
		add_action( 'current_screen', [ $this, 'prepare_screen' ] );
	}

	/**
	 * Tell core which columns exist, so Screen Options can offer them.
	 */
	public function prepare_screen( \WP_Screen $screen ): void {
		// Nothing is read or set up for somebody who may not manage clients.
		if ( ! current_user_can( Menu::CAPABILITY ) ) {
			return;
		}

		// And only on the screen WordPress is drawing for the clients page.
		if ( ! Menu::is_our_screen( $screen, Menu::SLUG . '-clients' ) ) {
			return;
		}

		/*
		 * Only when the list is what is being shown.
		 *
		 * This slug serves three screens — the list, a client's page, and a
		 * new client — and the column options describe a table only the list
		 * has. Offered on the others, ticking one saved correctly and changed
		 * nothing visible, which reads exactly like Screen Options being broken.
		 */
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- deciding which view this is.
		$action = isset( $_GET['action'] ) ? sanitize_key( wp_unslash( $_GET['action'] ) ) : '';
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- deciding which view this is.
		$client = isset( $_GET['client'] ) && ! is_array( $_GET['client'] ) ? (int) $_GET['client'] : 0;

		/*
		 * A client's page, or a new client: its panels are meta boxes,
		 * registered here so Screen Options can list them — the panel is
		 * drawn in the admin header, before render() runs.
		 */
		$record = ( '' === $action || 'edit' === $action ) && $client > 0 ? $this->clients->find( $client ) : null;

		if ( 'new' === $action ) {
			$record = new Client();
		}

		if ( $record instanceof Client ) {
			self::$page = new ClientSummary( $this->recipients, $this->events );
			self::$page->register_boxes( $screen, $record );
			self::enqueue();
		}

		if ( '' !== $action || $client > 0 ) {
			return;
		}

		add_filter(
			'manage_' . $screen->id . '_columns',
			static fn(): array => ( new ClientsListTable( new ClientRepository() ) )->get_columns()
		);

		add_filter(
			'default_hidden_columns',
			static fn( array $hidden, \WP_Screen $for ): array => $for->id === $screen->id
				? array_merge( $hidden, ClientsListTable::default_hidden() )
				: $hidden,
			10,
			2
		);

		add_screen_option(
			'per_page',
			[
				'label'   => __( 'Clients per page', 'polite-reminder' ),
				'default' => 20,
				'option'  => 'polite_reminder_clients_per_page',
			]
		);
	}

	private function page_url( array $args = [] ): string {
		return add_query_arg(
			array_merge( [ 'page' => Menu::SLUG . '-clients' ], $args ),
			admin_url( 'admin.php' )
		);
	}

	/* ---------------------------------------------------------------------
	 * Routing
	 * ------------------------------------------------------------------ */

	public function render(): void {
		if ( ! current_user_can( Menu::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to manage clients.', 'polite-reminder' ), '', [ 'response' => 403 ] );
		}

		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- choosing a view, not acting.
		$action = isset( $_GET['action'] ) ? sanitize_key( wp_unslash( $_GET['action'] ) ) : '';
		// client[] from the list's tick boxes, cast to int, was client #1.
		$id     = isset( $_GET['client'] ) && ! is_array( $_GET['client'] ) ? (int) $_GET['client'] : 0;
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		$page   = self::$page ?? new ClientSummary( $this->recipients, $this->events );
		$client = 'new' === $action ? new Client() : ( $id > 0 ? $this->clients->find( $id ) : null );

		// A client's page, or a new one: "edit" is the same page, so every old link still lands.
		if ( $client instanceof Client ) {
			$this->render_notice( $client );
			$page->with( ClientFields::stashed() )->render( $client );

			return;
		}

		$this->render_list();
	}

	/* ---------------------------------------------------------------------
	 * List
	 * ------------------------------------------------------------------ */

	private function render_list(): void {
		$table = new ClientsListTable( $this->clients );
		$table->prepare_items();

		echo '<div class="wrap">';

		printf( '<h1 class="wp-heading-inline">%s</h1>', esc_html__( 'Clients', 'polite-reminder' ) );

		printf(
			' <a href="%s" class="page-title-action">%s</a>',
			esc_url( $this->page_url( [ 'action' => 'new' ] ) ),
			esc_html__( 'Add Client', 'polite-reminder' )
		);

		echo '<hr class="wp-header-end" />';

		$this->render_notice();

		$table->views();

		echo '<form method="get">';
		printf( '<input type="hidden" name="page" value="%s" />', esc_attr( Menu::SLUG . '-clients' ) );
		$table->search_box( __( 'Search clients', 'polite-reminder' ), 'client-search' );
		$table->display();
		echo '</form>';

		echo '</div>';
	}

	/* ---------------------------------------------------------------------
	 * Form
	 * ------------------------------------------------------------------ */

	/**
	 * Screen styles.
	 *
	 * Attached to core's `common` stylesheet rather than printed in the body:
	 * a style element after the page has started rendering causes a reflow,
	 * and there is no core helper for printing one inline the way there is for
	 * scripts.
	 */

	public function handle_save(): void {
		if ( ! current_user_can( Menu::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to manage clients.', 'polite-reminder' ), '', [ 'response' => 403 ] );
		}

		check_admin_referer( self::SAVE_ACTION );

		$id     = isset( $_POST['client_id'] ) ? (int) $_POST['client_id'] : 0;
		$people = new ClientPeople( $this->recipients );
		$result = $this->save_details( $id, $id > 0 ? $people->check( $id ) : [] );

		/*
		 * A rejected save keeps what was typed. Discarding an address because
		 * one character of an email was wrong is the sort of thing that makes
		 * people stop trusting a form.
		 */
		if ( ! isset( $result['client'] ) ) {
			// The People ticks go too: they are arrays, and the scalar stash redrew them from the database.
			// Each is read as what it is (ids, ticked ids, a list for each id), so no posted key is kept as it came.
			$typed             = Input::scalars( FormState::fields( 'client', self::REDRAWN ) );
			$typed['people']   = Input::ids( 'people' );
			$typed['defaults'] = Input::ticked( 'defaults' );
			$typed['notify']   = Input::lists_by_id( 'notify' );

			FormState::stash( $result['errors'] ?? [], $typed, $result['matches'] ?? [] );

			wp_safe_redirect(
				$this->page_url(
					[
						'action'  => $id > 0 ? null : 'new',
						'client'  => $id ?: null,
						'message' => isset( $result['matches'] ) ? 'duplicate' : 'invalid',
					]
				)
			);
			exit;
		}

		// The rest of the page, saved with the details: who gets what, and the note.
		if ( $id > 0 ) {
			$people->apply( $id );

			$note = $this->posted_textarea( 'new_note' );

			if ( null !== $note ) {
				$this->events->note( Event::CLIENT, $id, $note );
			}
		}

		wp_safe_redirect(
			$this->page_url(
				[
					'client'  => (int) $result['client']->id,
					'message' => $id > 0 ? 'updated' : 'created',
				]
			)
		);
		exit;
	}

	/**
	 * The details, from what was posted: saved, or what was wrong with them.
	 *
	 * Duplicates are held rather than raised as an error, because the
	 * submission is perfectly valid — it just looks like a client that already
	 * exists. So the save is stopped once, the matches are shown, and
	 * submitting again with "save anyway" goes through.
	 *
	 * @param array<string, string> $also What is wrong elsewhere on the page, which stops the save too.
	 * @return array{client?: Client, errors?: array<string, string>, matches?: array<int, array<string, mixed>>}
	 */
	private function save_details( int $id, array $also = [] ): array {
		$existing = $id > 0 ? $this->clients->find( $id ) : null;

		[ $changes, $errors ] = $this->validate();

		if ( [] !== $errors || [] !== $also ) {
			return [ 'errors' => $errors + $also ];
		}

		$client = $existing instanceof Client ? $existing->with( $changes ) : Client::from_row( $changes );

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- the caller verified.
		if ( empty( $_POST['allow_duplicate'] ) && self::identity_changed( $existing, $client ) ) {
			$matches = $this->new_matches( $client, $existing, $id );

			if ( [] !== $matches ) {
				return [ 'matches' => array_map( [ $this, 'match_summary' ], $matches ) ];
			}
		}

		$saved = $this->clients->save( $client );

		/*
		 * History is written from the saved record rather than the
		 * submission, so it reflects what was actually stored.
		 */
		if ( $existing instanceof Client ) {
			$this->events->change( Event::CLIENT, (int) $saved->id, ClientDiff::between( $existing, $saved ) );
		} else {
			$this->events->record( Event::CLIENT, (int) $saved->id, Event::TYPE_CREATED );
		}

		return [ 'client' => $saved ];
	}

	/** Somebody new on People, from the Add button beside their fields. */
	public function handle_add_person(): void {
		$client = $this->people_client( self::ADD_PERSON );
		$people = new ClientPeople( $this->recipients );
		$wrong  = $people->check( (int) $client->id );

		// phpcs:disable WordPress.Security.NonceVerification.Missing -- checked in people_client().
		$user = isset( $_POST['new_wp_user_id'] ) ? get_userdata( (int) $_POST['new_wp_user_id'] ) : false;
		$who  = $user instanceof \WP_User ? $user->display_name : trim( sanitize_text_field( wp_unslash( $_POST['new_name'] ?? '' ) ) );
		$who  = '' !== $who ? $who : trim( sanitize_text_field( wp_unslash( $_POST['new_email'] ?? '' ) ) );
		// phpcs:enable

		if ( [] === $wrong && '' === $who ) {
			$wrong = [ 'new_email' => __( 'Enter an email address, or choose a user of this site.', 'polite-reminder' ) ];
		}

		if ( [] !== $wrong ) {
			// Without the script the page is drawn again: what was typed and what was wrong go with it.
			if ( ! wp_doing_ajax() ) {
				FormState::stash( $wrong, Input::scalars( FormState::fields( 'client', self::REDRAWN ) ) );
			}

			$this->people_done( $client, 'error', (string) reset( $wrong ), 'person-not-added' );
		}

		$people->apply( (int) $client->id );

		/* translators: %s: a person's name or email address. */
		$this->people_done( $client, 'success', sprintf( __( '%s added to People.', 'polite-reminder' ), $who ), 'person-added' );
	}

	/** Somebody taken off People, from the Remove on their row. */
	public function handle_remove_person(): void {
		$client = $this->people_client( self::REMOVE_PERSON );
		$name   = ( new ClientPeople( $this->recipients ) )->remove( $client, isset( $_REQUEST['person'] ) ? absint( $_REQUEST['person'] ) : 0 ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- checked in people_client().

		if ( null === $name ) {
			$this->people_done( $client, 'error', __( 'That person could not be removed.', 'polite-reminder' ), 'person-not-removed' );
		}

		/* translators: %s: a person's name. */
		$this->people_done( $client, 'success', sprintf( __( '%s removed from People.', 'polite-reminder' ), $name ), 'person-removed' );
	}

	private function people_client( string $action ): Client {
		if ( ! current_user_can( Menu::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to manage clients.', 'polite-reminder' ), '', [ 'response' => 403 ] );
		}

		// In place it arrives over admin-ajax; without the script, as a link through admin-post.
		if ( wp_doing_ajax() ) {
			check_ajax_referer( $action );
		} else {
			check_admin_referer( $action );
		}

		$client = $this->clients->find( isset( $_REQUEST['client'] ) ? absint( $_REQUEST['client'] ) : 0 ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- checked above.

		if ( ! $client instanceof Client ) {
			wp_die( esc_html__( 'That client no longer exists.', 'polite-reminder' ), '', [ 'response' => 404 ] );
		}

		return $client;
	}

	/**
	 * In place, the People panel drawn again for the page to take the new
	 * rows from; otherwise back to the client's page, saying what happened.
	 */
	private function people_done( Client $client, string $tone, string $text, string $message ): never {
		if ( wp_doing_ajax() ) {
			ob_start();
			( new ClientSummary( $this->recipients, $this->events ) )->people_body( $client, 'success' === $tone ? [ $tone, $text ] : [] );

			wp_send_json_success( [ 'html' => (string) ob_get_clean(), 'error' => 'success' === $tone ? '' : $text ] );
		}

		wp_safe_redirect( $this->page_url( [ 'client' => (int) $client->id, 'message' => $message ] ) . '#pr-box-people' );
		exit;
	}

	/** The page's own stylesheet and script, on a client's page and on a new client. */
	private static function enqueue(): void {
		add_action(
			'admin_enqueue_scripts',
			static function (): void {
				$base = plugin_dir_path( \PoliteReminder\PLUGIN_FILE );
				$url  = plugins_url( '', \PoliteReminder\PLUGIN_FILE );

				wp_enqueue_style( 'polite-reminder-client-page', $url . '/assets/css/client-page.css', [], (string) filemtime( $base . 'assets/css/client-page.css' ) );
				wp_enqueue_script( 'polite-reminder-client-page', $url . '/assets/js/client-page.js', [], (string) filemtime( $base . 'assets/js/client-page.js' ), true );
			}
		);
	}

	/**
	 * Bulk archive and restore.
	 *
	 * Bulk submissions arrive as client[] under the list table's own
	 * bulk-clients nonce, which is a different shape and a different nonce
	 * from a single row action — so casting $_GET['client'] to int would
	 * quietly turn an array of ten into the number 1.
	 */
	public function handle_bulk_action(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- verified below.
		$page   = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';
		$action = isset( $_GET['action'] ) ? sanitize_key( wp_unslash( $_GET['action'] ) ) : '';
		$action = ( '' === $action || '-1' === $action ) && isset( $_GET['action2'] )
			? sanitize_key( wp_unslash( $_GET['action2'] ) )
			: $action;
		$ids    = isset( $_GET['client'] ) && is_array( $_GET['client'] )
			? Input::whole( map_deep( wp_unslash( $_GET['client'] ), 'absint' ) )
			: [];
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		if ( Menu::SLUG . '-clients' !== $page || ! in_array( $action, [ 'archive', 'restore', 'delete' ], true ) || [] === $ids ) {
			return;
		}

		if ( ! current_user_can( Menu::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to manage clients.', 'polite-reminder' ), '', [ 'response' => 403 ] );
		}

		check_admin_referer( 'bulk-clients' );

		if ( 'delete' === $action ) {
			$deleted = 0;

			foreach ( array_filter( $ids ) as $id ) {
				$client = $this->clients->find( $id );

				if ( $client instanceof Client && $this->clients->delete( $id ) ) {
					/** This action is documented in src/Admin/Screen/Clients.php */
					do_action( 'polite_reminder_client_removed', $client );
					++$deleted;
				}
			}

			// Told plainly when some were kept back, rather than reporting a
			// tidy success over a partial one.
			wp_safe_redirect(
				$this->page_url(
					[
						'message' => $deleted === count( array_filter( $ids ) ) ? 'deleted' : 'delete-partial',
						'count'   => $deleted,
					]
				)
			);
			exit;
		}

		foreach ( array_filter( $ids ) as $id ) {
			'archive' === $action ? $this->clients->archive( $id ) : $this->clients->restore( $id );

		$this->events->change(
			Event::CLIENT,
			$id,
			[
				[
					'label' => __( 'Status', 'polite-reminder' ),
					'from'  => 'archive' === $action ? __( 'Active', 'polite-reminder' ) : __( 'Archived', 'polite-reminder' ),
					'to'    => 'archive' === $action ? __( 'Archived', 'polite-reminder' ) : __( 'Active', 'polite-reminder' ),
				],
			]
		);
		}

		wp_safe_redirect( $this->page_url( [ 'message' => $action . 'd' ] ) );
		exit;
	}

	/**
	 * The clients this save newly collides with.
	 *
	 * Only the new ones. A client can sit alongside a namesake quite happily —
	 * two yards called Marine Services, or an old record kept for reference —
	 * and once that has been seen and accepted, raising it again every time
	 * somebody corrects a phone number or an address teaches people to click
	 * the warning away without reading it, which is worse than not having one.
	 *
	 * So the question asked is not "does this look like another client" but
	 * "does it look like one it did not look like before".
	 *
	 * @return ClientMatch[]
	 */
	private function new_matches( Client $client, ?Client $existing, int $id ): array {
		$matches = $this->clients->find_matches( $client, $id > 0 ? $id : null );

		if ( ! $existing instanceof Client || [] === $matches ) {
			return $matches;
		}

		$already = array_map(
			static fn( ClientMatch $match ): int => (int) $match->client->id,
			$this->clients->find_matches( $existing, $id )
		);

		return array_values(
			array_filter(
				$matches,
				static fn( ClientMatch $match ): bool => ! in_array( (int) $match->client->id, $already, true )
			)
		);
	}

	/**
	 * Whether this save touched anything duplicate detection looks at.
	 *
	 * A shortcut, not the rule: if none of the keys changed then the set of
	 * clients this one matches cannot have changed either, so the two queries
	 * behind new_matches() can be skipped. What a save is actually held for
	 * is decided there.
	 */
	private static function identity_changed( ?Client $existing, Client $client ): bool {
		if ( ! $existing instanceof Client ) {
			return true;
		}

		return MatchKey::for_name( $existing->name ) !== MatchKey::for_name( $client->name )
			|| MatchKey::for_email( $existing->email ) !== MatchKey::for_email( $client->email )
			|| MatchKey::for_tax_number( $existing->tax_number ) !== MatchKey::for_tax_number( $client->tax_number );
	}

	/**
	 * A match reduced to what the warning panel needs.
	 *
	 * Entities are kept out of the transient: a stored object that later fails
	 * to unserialize is a fatal on a screen someone is part-way through using.
	 *
	 * @return array{id: int, name: string, email: string, status: string, confidence: string, reasons: string[]}
	 */
	private function match_summary( ClientMatch $match ): array {
		return [
			'id'         => (int) $match->client->id,
			'name'       => (string) $match->client->name,
			'email'      => (string) $match->client->email,
			'status'     => (string) $match->client->status,
			'confidence' => $match->confidence,
			'reasons'    => $match->reasons,
		];
	}

	public function handle_row_action(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- verified below.
		$page   = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';
		$action = isset( $_GET['action'] ) ? sanitize_key( wp_unslash( $_GET['action'] ) ) : '';
		$id     = isset( $_GET['client'] ) && ! is_array( $_GET['client'] ) ? (int) $_GET['client'] : 0;
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		if ( Menu::SLUG . '-clients' !== $page || ! in_array( $action, [ 'archive', 'restore', 'delete' ], true ) || $id <= 0 ) {
			return;
		}

		if ( ! current_user_can( Menu::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to manage clients.', 'polite-reminder' ), '', [ 'response' => 403 ] );
		}

		check_admin_referer( self::row_nonce( $action, $id ) );

		// From the client's own page, back to it.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- verified above.
		$back = isset( $_GET['back'] ) && 'client' === sanitize_key( wp_unslash( $_GET['back'] ) );

		if ( 'delete' === $action ) {
			/*
			 * Re-checked here, not trusted from the page: it was drawn before
			 * the click, and an invoice can be raised in between. Refused from
			 * the client's page, it goes back there to say why.
			 */
			$client  = $this->clients->find( $id );
			$deleted = $client instanceof Client && $this->clients->delete( $id );

			if ( $deleted ) {
				/**
				 * Fires once somebody has deleted a client from the admin: not
				 * when an import's undo or a test deletes one.
				 *
				 * @param Client $client The client, as it was.
				 */
				do_action( 'polite_reminder_client_removed', $client );
			}

			wp_safe_redirect(
				$this->page_url( array_filter( [ 'message' => $deleted ? 'deleted' : 'delete-blocked', 'client' => $back && ! $deleted ? $id : null ] ) )
			);
			exit;
		}

		'archive' === $action ? $this->clients->archive( $id ) : $this->clients->restore( $id );

		$this->events->change(
			Event::CLIENT,
			$id,
			[
				[
					'label' => __( 'Status', 'polite-reminder' ),
					'from'  => 'archive' === $action ? __( 'Active', 'polite-reminder' ) : __( 'Archived', 'polite-reminder' ),
					'to'    => 'archive' === $action ? __( 'Archived', 'polite-reminder' ) : __( 'Active', 'polite-reminder' ),
				],
			]
		);

		wp_safe_redirect( $this->page_url( array_filter( [ 'message' => $action . 'd', 'client' => $back ? $id : null ] ) ) );
		exit;
	}

	/**
	 * Read the submission, rejecting anything malformed.
	 *
	 * The earlier version quietly turned an invalid email or country into NULL
	 * and reported a successful save, so a mistyped address vanished with no
	 * indication. Anything wrong is now named and nothing is written.
	 *
	 * Blank stays valid throughout: these are optional fields, and "not
	 * supplied" is not the same as "wrong".
	 *
	 * @return array{0: array<string, mixed>, 1: array<string, string>}
	 */
	private function validate(): array {
		$errors = [];

		$name = $this->posted_text( 'name' );

		if ( null === $name ) {
			$errors['name'] = __( 'A client needs a name.', 'polite-reminder' );
		}

		$email = $this->posted_text( 'email' );

		if ( null !== $email && ! is_email( $email ) ) {
			$errors['email'] = __( 'That does not look like an email address.', 'polite-reminder' );
		}

		/*
		 * esc_url_raw is no use as a test: it prepends a scheme and hands back
		 * a non-empty string for almost anything, so "not a url" passed. Parse
		 * it instead, and insist on a dot in the host — a website with no dot
		 * is a typo rather than an intranet name, in this context.
		 */
		$website = $this->posted_text( 'website' );

		if ( null !== $website ) {
			$candidate = preg_match( '#^[a-z][a-z0-9+.-]*://#i', $website ) ? $website : 'https://' . $website;
			$host      = wp_parse_url( $candidate, PHP_URL_HOST );

			if ( ! filter_var( $candidate, FILTER_VALIDATE_URL ) || ! is_string( $host ) || ! str_contains( $host, '.' ) ) {
				$errors['website'] = __( 'That does not look like a web address.', 'polite-reminder' );
			} else {
				// Typing boatyard.com should store a usable link.
				$website = $candidate;
			}
		}

		$terms = $this->posted_text( 'payment_terms' );

		if ( null !== $terms && ( ! ctype_digit( $terms ) || (int) $terms > 3650 ) ) {
			$errors['payment_terms'] = __( 'Payment terms must be a whole number of days.', 'polite-reminder' );
		}

		$countries = [];

		foreach ( [ 'address_country' ] as $field ) {
			$value = $this->posted_text( $field );

			if ( null !== $value && ! Countries::is_valid( $value ) ) {
				$errors[ $field ] = __( 'Choose a country from the list.', 'polite-reminder' );
			}

			$countries[ $field ] = null === $value ? null : strtoupper( $value );
		}

		$changes = [
			'type'              => $this->posted_choice( 'type', [ Client::TYPE_BUSINESS, Client::TYPE_INDIVIDUAL ], Client::TYPE_BUSINESS ),
			'name'              => (string) $name,
			'contact_name'      => $this->posted_text( 'contact_name' ),
			'email'             => null === $email ? null : sanitize_email( $email ),
			'phone'             => $this->posted_text( 'phone' ),
			'website'           => null === $website ? null : esc_url_raw( $website ),
			'address_line1'     => $this->posted_text( 'address_line1' ),
			'address_line2'     => $this->posted_text( 'address_line2' ),
			'address_city'      => $this->posted_text( 'address_city' ),
			'address_region'    => $this->posted_text( 'address_region' ),
			'address_postcode'  => $this->posted_text( 'address_postcode' ),
			'address_country'   => $countries['address_country'],
			'tax_number'        => $this->posted_text( 'tax_number' ),
			'payment_terms'     => null === $terms ? null : (int) $terms,
		];

		/**
		 * Filters what the client form changes, and what it got wrong: where
		 * an add-on reads a field of its own.
		 *
		 * @param array{0: array<string, mixed>, 1: array<string, string>} $read The changes and the errors.
		 */
		[ $changes, $errors ] = (array) apply_filters( 'polite_reminder_client_changes', [ $changes, $errors ] );

		return [ $changes, $errors ];
	}

	/* ---------------------------------------------------------------------
	 * Input, narrowed
	 * ------------------------------------------------------------------ */

	private function posted_text( string $key ): ?string {
		$value = isset( $_POST[ $key ] ) ? sanitize_text_field( wp_unslash( $_POST[ $key ] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing

		return '' === trim( $value ) ? null : $value;
	}

	private function posted_textarea( string $key ): ?string {
		$value = isset( $_POST[ $key ] ) ? sanitize_textarea_field( wp_unslash( $_POST[ $key ] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing

		return '' === trim( $value ) ? null : $value;
	}
	/**
	 * @param string[] $allowed
	 */
	private function posted_choice( string $key, array $allowed, string $default ): string {
		$value = isset( $_POST[ $key ] ) ? sanitize_key( wp_unslash( $_POST[ $key ] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing

		return in_array( $value, $allowed, true ) ? $value : $default;
	}

	private function render_notice( ?Client $client = null ): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display only.
		$message = isset( $_GET['message'] ) ? sanitize_key( wp_unslash( $_GET['message'] ) ) : '';

		$notices = [
			'created'       => [ 'success', __( 'Client added.', 'polite-reminder' ) ],
			'updated'       => [ 'success', __( 'Client saved.', 'polite-reminder' ) ],
			'archived'      => [ 'success', __( 'Client archived.', 'polite-reminder' ) ],
			'restored'      => [ 'success', __( 'Client restored.', 'polite-reminder' ) ],
			'deleted'       => [ 'success', __( 'Client deleted.', 'polite-reminder' ) ],
			'delete-blocked'  => [ 'error', __( 'This client has documents against it and cannot be deleted. Archive it instead.', 'polite-reminder' ) ],
			'delete-partial'  => [ 'warning', __( 'Some clients were deleted. The rest have documents against them and were kept.', 'polite-reminder' ) ],
			'invalid'       => [ 'error', __( 'Not saved. Correct the fields marked below.', 'polite-reminder' ) ],
			'duplicate'     => [ 'warning', __( 'Not saved. This appears to match an existing client.', 'polite-reminder' ) ],
			'person-added'       => [ 'success', __( 'Added to People.', 'polite-reminder' ) ],
			'person-not-added'   => [ 'error', __( 'Nobody was added. Check the email address.', 'polite-reminder' ) ],
			'person-removed'     => [ 'success', __( 'Removed from People.', 'polite-reminder' ) ],
			'person-not-removed' => [ 'error', __( 'That person could not be removed.', 'polite-reminder' ) ],
		];

		/**
		 * Filters what the client screen can say after something was done:
		 * message => [ notice type, words ]. An add-on adds what its own
		 * actions say.
		 *
		 * @param array<string, array{0: string, 1: string}> $notices
		 */
		$notices = (array) apply_filters( 'polite_reminder_client_notices', $notices );

		if ( ! isset( $notices[ $message ] ) ) {
			return;
		}

		[ $type, $text ] = $notices[ $message ];

		// On the client's own page, which is what is attached.
		$blockers = 'delete-blocked' === $message && null !== $client?->id ? $this->clients->deletion_blockers( (int) $client->id ) : [];

		if ( [] !== $blockers ) {
			$text = ClientSummary::undeletable( $client, $blockers );
		}

		printf(
			'<div class="notice notice-%s is-dismissible"><p>%s</p></div>',
			esc_attr( $type ),
			esc_html( $text )
		);
	}
}
