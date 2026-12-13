<?php
/**
 * A client's people, on the client's page.
 *
 * @package PoliteReminder
 */

declare( strict_types=1 );

namespace PoliteReminder\Admin\View;

use PoliteReminder\Admin\Screen\Clients;
use PoliteReminder\Domain\Client;
use PoliteReminder\Domain\Recipient;
use PoliteReminder\Repository\RecipientRepository;
use PoliteReminder\Support\Notifications;
use PoliteReminder\Support\Html;
use PoliteReminder\Support\Input;

defined( 'ABSPATH' ) || exit;

/**
 * Who at the client hears from the business, and about what: a row a
 * person, their emails ticked in the row, and somebody new at the foot.
 * Part of the client's one form, saved with everything else on the page.
 */
final class ClientPeople {

	/** What a refused save came back with, for the rows to draw their ticks from. */
	private ?ClientFields $typed = null;

	public function __construct( private readonly RecipientRepository $recipients = new RecipientRepository() ) {}

	/**
	 * Everybody at the client, one row each: who they are, the emails they
	 * are sent, and — through `polite_reminder_person_parts` — what else an
	 * add-on knows about them.
	 */
	/**
	 * @param array{0: string, 1: string}|array{} $said What the last add or remove came to: tone and text.
	 */
	public function view( Client $client, ?ClientFields $typed = null, array $said = [] ): void {
		$this->typed = $typed;
		$rows  = [];
		$main  = strtolower( trim( (string) $client->email ) );
		$named = '' !== trim( (string) $client->contact_name ) ? (string) $client->contact_name : $client->display_name();

		foreach ( $this->recipients->for_client( (int) $client->id ) as $person ) {
			// The client's own address: its main contact, first, under the contact's name.
			$is_main = '' !== $main && strtolower( (string) $person->email_address() ) === $main;
			$row     = [
				'key'    => 'p' . (int) $person->id,
				'name'   => $is_main && null === $person->name ? $named : $person->display_name(),
				'email'  => (string) $person->email_address(),
				'note'   => '',
				'person' => $person,
				'main'   => $is_main,
				'user'   => null,
				'orphan' => $person->is_orphaned(),
			];

			if ( $is_main ) {
				array_unshift( $rows, $row );
			} else {
				$rows[] = $row;
			}
		}

		/**
		 * Filters who is listed: an add-on can add somebody the client's
		 * records do not name. Each row needs a
		 * 'key' unique on the page.
		 *
		 * @param array<int, array<string, mixed>> $rows
		 * @param Client                           $client
		 */
		$rows = (array) apply_filters( 'polite_reminder_people_rows', $rows, $client );

		/**
		 * Filters the heading of the column an add-on fills in each row, and
		 * so whether there is one: empty for none.
		 *
		 * @param string $label
		 * @param Client $client
		 */
		$state = (string) apply_filters( 'polite_reminder_people_state_label', '', $client );

		echo '<div class="pr-people-said">';

		if ( [] !== $said ) {
			printf( '<div class="notice notice-%1$s inline" role="status"><p>%2$s</p></div>', 'success' === $said[0] ? 'success' : 'error', esc_html( $said[1] ) );
		}

		/**
		 * Fires above the list: where an add-on says what its last action did.
		 *
		 * @param Client $client
		 */
		do_action( 'polite_reminder_people_before', $client );

		echo '</div>';

		if ( [] !== $rows ) {
			printf(
				'<div class="pr-people-list%1$s"><div class="pr-person-row pr-person-head" aria-hidden="true"><span>%2$s</span><span>%3$s</span>%4$s<span></span></div>',
				'' === $state ? '' : ' pr-people-with-state',
				esc_html__( 'Person', 'polite-reminder' ),
				esc_html__( 'Emails', 'polite-reminder' ),
				'' === $state ? '' : '<span>' . esc_html( $state ) . '</span>'
			);

			foreach ( $rows as $row ) {
				$this->row( $client, $row, '' !== $state );
			}

			echo '</div>';
		}

		/**
		 * Fires under the list.
		 *
		 * @param Client $client
		 */
		do_action( 'polite_reminder_people_after', $client );

		$this->add( $client, $typed ?? new ClientFields() );
	}

	/**
	 * @param array<string, mixed> $row
	 */
	private function row( Client $client, array $row, bool $state ): void {
		$name   = (string) $row['name'];
		$email  = (string) $row['email'];
		$person = $row['person'] ?? null;
		$main   = ! empty( $row['main'] );
		$about  = array_filter(
			[
				'' === $email || $email === $name ? '' : esc_html( $email ),
				$main ? esc_html__( 'Main contact', 'polite-reminder' ) : '',
				empty( $row['orphan'] ) ? '' : '<span class="pr-warn">' . esc_html__( 'account missing', 'polite-reminder' ) . '</span>',
			]
		);

		/**
		 * Filters what a row says beyond who and which emails: 'state', for
		 * the add-on's column. Markup, escaped by whoever fills it.
		 *
		 * @param array{state: string} $parts
		 * @param Client               $client
		 * @param array<string, mixed> $row
		 */
		$parts = (array) apply_filters( 'polite_reminder_person_parts', [ 'state' => '' ], $client, $row );

		printf(
			'<div class="pr-person-row pr-person" data-pr-row="%1$s"><span class="pr-person-who"><span class="pr-person-name">%2$s</span><span class="pr-person-email">%3$s</span></span>',
			esc_attr( (string) ( $row['key'] ?? '' ) ),
			esc_html( $name ),
			wp_kses( implode( ' · ', $about ), Html::allowed() )
		);

		echo '<div class="pr-person-emails">';

		if ( $person instanceof Recipient ) {
			printf( '<input type="hidden" name="people[]" value="%d">', (int) $person->id );
			$this->emails( $person );
		} else {
			printf( '<span class="pr-muted">%s</span>', esc_html( (string) $row['note'] ) );
		}

		echo '</div>';

		if ( $state ) {
			echo '<span class="pr-person-state">' . wp_kses( (string) ( $parts['state'] ?? '' ), Html::allowed() ) . '</span>';
		}

		// The main contact is taken off by changing the client's email in Details.
		echo '<span class="pr-person-acts">';

		if ( $person instanceof Recipient && ! $main ) {
			printf(
				'<a class="submitdelete" href="%1$s" data-pr-ajax="%2$s" data-pr-args="%3$s" data-pr-nonce="%4$s" data-pr-confirm="%5$s">%6$s</a>',
				esc_url( wp_nonce_url( add_query_arg( [ 'action' => Clients::REMOVE_PERSON, 'client' => (int) $client->id, 'person' => (int) $person->id ], admin_url( 'admin-post.php' ) ), Clients::REMOVE_PERSON ) ),
				esc_attr( Clients::REMOVE_PERSON ),
				esc_attr( (string) wp_json_encode( [ 'person' => (int) $person->id ] ) ),
				esc_attr( wp_create_nonce( Clients::REMOVE_PERSON ) ),
				esc_attr(
					sprintf(
						/* translators: %s: a person's name. */
						__( 'Take %s off this client? They stop getting its emails.', 'polite-reminder' ),
						$name
					)
				),
				esc_html__( 'Remove', 'polite-reminder' )
			);
		}

		echo '</span></div>';
	}

	/** The emails one person is sent: everything the site sends, or a choice of them. */
	private function emails( Recipient $person ): void {
		$id       = (int) $person->id;
		$defaults = null === $person->notifications;
		$wants    = fn( string $event ): bool => $person->wants( $event );

		/*
		 * After a refused save, the ticks as they were left, not as they are
		 * stored: the details came back as typed and the ticks reverted, so
		 * the second Save quietly undid the first's choices.
		 */
		$posted = $this->typed?->typed_list( 'people' );

		if ( null !== $posted && in_array( (string) $id, array_map( 'strval', $posted ), true ) ) {
			$defaults = isset( ( $this->typed?->typed_list( 'defaults' ) ?? [] )[ $id ] );
			$ticked   = array_map( 'strval', (array) ( ( $this->typed?->typed_list( 'notify' ) ?? [] )[ $id ] ?? [] ) );
			$wants    = static fn( string $event ): bool => in_array( $event, $ticked, true );
		}

		printf(
			'<div class="pr-events"><label class="pr-events-default"><input type="checkbox" class="pr-default-toggle" name="defaults[%1$d]" value="1"%2$s> %3$s</label><div class="pr-events-list">',
			(int) $id,
			checked( $defaults, true, false ),
			esc_html__( 'Everything the site sends', 'polite-reminder' )
		);

		foreach ( Notifications::client_events() as $event => $label ) {
			printf(
				'<label><input type="checkbox" name="notify[%1$d][]" value="%2$s"%3$s%4$s> %5$s</label>',
				(int) $id,
				esc_attr( $event ),
				checked( $defaults || $wants( $event ), true, false ),
				$defaults ? ' disabled' : '',
				esc_html( $label )
			);
		}

		echo '</div></div>';
	}

	/**
	 * Somebody new: a name and an address, or a user of this site. Add puts
	 * them on straight away; without the script it saves the page, which
	 * adds them too.
	 */
	private function add( Client $client, ClientFields $typed ): void {
		$error = $typed->error_for( 'new_email' );

		printf(
			'<h3 class="pr-subhead">%1$s</h3><div class="pr-columns">'
			. '<table class="form-table pr-compact pr-stacked" role="presentation"><tbody><tr><th scope="row"><label for="pr-new-name">%2$s</label></th><td><input type="text" id="pr-new-name" name="new_name" value="%4$s" autocomplete="off"></td></tr></tbody></table>'
			. '<table class="form-table pr-compact pr-stacked" role="presentation"><tbody><tr%6$s><th scope="row"><label for="pr-new-email">%3$s</label></th><td><input type="%7$s" id="pr-new-email" name="new_email" value="%5$s" autocomplete="off"%8$s>%9$s</td></tr></tbody></table>'
			. '</div>',
			esc_html__( 'Add someone', 'polite-reminder' ),
			esc_html__( 'Name', 'polite-reminder' ),
			esc_html__( 'Email', 'polite-reminder' ),
			esc_attr( $typed->typed( 'new_name' ) ),
			esc_attr( $typed->typed( 'new_email' ) ),
			'' === $error ? '' : ' class="pr-has-error"',
			'' === $error ? 'email' : 'text',
			'' === $error ? '' : ' aria-invalid="true" aria-describedby="pr-new_email-error"',
			wp_kses( $error, Html::allowed() )
		);

		/*
		 * A site user instead of an address, for a client whose people have
		 * accounts here. A search rather than a list: a list stopped at 500
		 * accounts with no indication.
		 */
		printf(
			'<details class="pr-people-user"><summary>%1$s</summary><div class="pr-user-search">'
			. '<input type="search" id="pr-user-search" autocomplete="off" placeholder="%2$s" aria-label="%2$s"'
			. ' aria-controls="pr-user-results" aria-expanded="false" role="combobox" aria-autocomplete="list">'
			. '<input type="hidden" name="new_wp_user_id" id="pr-new-user" value="0">'
			. '<ul id="pr-user-results" class="pr-user-results" role="listbox" hidden></ul>'
			. '<p class="pr-user-chosen" hidden><strong class="pr-user-chosen-name"></strong> <button type="button" class="button-link pr-user-clear">%3$s</button></p>'
			. '</div></details>',
			esc_html__( 'Or a user of this site', 'polite-reminder' ),
			esc_attr__( 'Search by name, username or email', 'polite-reminder' ),
			esc_html__( 'Clear', 'polite-reminder' )
		);

		printf(
			'<div class="pr-people-add-said"></div><p class="pr-people-add-acts"><button type="submit" class="button" name="pr_add_person" value="1" data-pr-add="%1$s" data-pr-nonce="%2$s">%3$s</button></p>',
			esc_attr( Clients::ADD_PERSON ),
			esc_attr( wp_create_nonce( Clients::ADD_PERSON ) ),
			esc_html__( 'Add', 'polite-reminder' )
		);
	}

	/**
	 * What is wrong with the person being added, by field, before anything
	 * on the page is saved.
	 *
	 * @return array<string, string>
	 */
	public function check( int $client_id ): array {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- the caller verified.
		$user_id = isset( $_POST['new_wp_user_id'] ) ? (int) $_POST['new_wp_user_id'] : 0;
		$typed   = isset( $_POST['new_email'] ) ? trim( sanitize_text_field( wp_unslash( $_POST['new_email'] ) ) ) : '';
		// phpcs:enable

		if ( '' !== $typed && ! is_email( $typed ) ) {
			return [ 'new_email' => __( 'That does not look like an email address.', 'polite-reminder' ) ];
		}

		// A name alone is nobody to send to: an email address or a user of this site is what a person is.
		if ( '' === $typed && $user_id <= 0 && isset( $_POST['new_name'] ) && '' !== trim( sanitize_text_field( wp_unslash( $_POST['new_name'] ) ) ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- the caller verified.
			return [ 'new_email' => __( 'Enter an email address, or choose a user of this site.', 'polite-reminder' ) ];
		}

		if ( $user_id > 0 && ! get_userdata( $user_id ) ) {
			return [ 'new_email' => __( 'That WordPress user no longer exists.', 'polite-reminder' ) ];
		}

		if ( ( $user_id > 0 || '' !== $typed ) && $client_id > 0 && $this->recipients->exists( $client_id, $user_id ?: null, '' === $typed ? null : sanitize_email( $typed ) ) ) {
			return [ 'new_email' => __( 'That person is already on this client.', 'polite-reminder' ) ];
		}

		return [];
	}

	/**
	 * Take somebody off the client. Not the main contact: that is the
	 * client's own address, changed in Details. Answers their name, or null
	 * when there was nobody to take off.
	 */
	public function remove( Client $client, int $id ): ?string {
		$person = $this->recipients->find( $id );
		$main   = strtolower( trim( (string) $client->email ) );

		if ( null === $person || $person->client_id !== (int) $client->id || ( '' !== $main && strtolower( (string) $person->email_address() ) === $main ) ) {
			return null;
		}

		$this->recipients->delete( $id );

		return $person->display_name();
	}

	/**
	 * Everything the page posted about People: each person's emails, and the
	 * one being added. Answers what went wrong, or an empty string.
	 */
	public function apply( int $client_id ): string {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- the caller verified.
		$defaults = array_keys( Input::ticked( 'defaults' ) );
		$notify   = Input::lists_by_id( 'notify' );
		$posted   = Input::ids( 'people' );
		$user_id  = isset( $_POST['new_wp_user_id'] ) ? (int) $_POST['new_wp_user_id'] : 0;
		$typed    = isset( $_POST['new_email'] ) ? trim( sanitize_text_field( wp_unslash( $_POST['new_email'] ) ) ) : '';
		$name     = isset( $_POST['new_name'] ) ? trim( sanitize_text_field( wp_unslash( $_POST['new_name'] ) ) ) : '';
		// phpcs:enable

		// Refused before anything is written, not quietly thrown away after.
		$wrong = $this->check( $client_id );

		if ( [] !== $wrong ) {
			return (string) reset( $wrong );
		}

		foreach ( $this->recipients->for_client( $client_id ) as $person ) {
			$id = (int) $person->id;

			// Only the people the form listed: somebody added since it was drawn is left as they are.
			if ( ! in_array( $id, $posted, true ) ) {
				continue;
			}

			/*
			 * Null means "follow the site defaults" and is deliberately not a
			 * list that happens to contain everything, or saving would freeze
			 * today's defaults onto every row.
			 */
			$events = in_array( $id, $defaults, true )
				? null
				: Notifications::filter_known( array_map( 'strval', (array) ( $notify[ $id ] ?? [] ) ) );

			$this->recipients->save( $person->with( [ 'notifications' => $events ] ) );
		}

		$email = '' === $typed ? null : sanitize_email( $typed );

		if ( $user_id <= 0 && null === $email ) {
			return '';
		}

		$this->recipients->save(
			new Recipient(
				client_id: $client_id,
				wp_user_id: $user_id ?: null,
				email: $email,
				name: '' === $name ? null : $name,
			)
		);

		return '';
	}
}
