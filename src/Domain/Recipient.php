<?php
/**
 * Recipient entity.
 *
 * @package PoliteReminder
 */

declare( strict_types=1 );

namespace PoliteReminder\Domain;

use PoliteReminder\Support\Notifications;

defined( 'ABSPATH' ) || exit;

/**
 * Somebody who hears about a client's documents.
 *
 * Either a linked WordPress user or a bare email address. An accounts
 * department that only needs invoices emailed should not be made to have a
 * login, and someone who does log in should not have their address stored
 * twice and left to drift.
 */
final class Recipient {

	/**
	 * @param string[]|null $notifications Null means "follow the site defaults".
	 */
	public function __construct(
		public readonly ?int $id = null,
		public readonly int $client_id = 0,
		public readonly ?int $wp_user_id = null,
		public readonly ?string $email = null,
		public readonly ?string $name = null,
		public readonly ?array $notifications = null,
		public readonly ?string $created_at = null,
		public readonly ?string $updated_at = null,
	) {}

	public function has_login(): bool {
		return null !== $this->wp_user_id;
	}

	/**
	 * Where mail actually goes.
	 *
	 * The stored address wins over the linked account's, so changing a
	 * WordPress password or login email never silently redirects invoices.
	 */
	public function email_address(): ?string {
		if ( null !== $this->email ) {
			return $this->email;
		}

		if ( null === $this->wp_user_id ) {
			return null;
		}

		$user = get_userdata( $this->wp_user_id );

		return ( $user && $user->user_email ) ? $user->user_email : null;
	}

	public function display_name(): string {
		if ( null !== $this->name ) {
			return $this->name;
		}

		if ( null !== $this->wp_user_id ) {
			$user = get_userdata( $this->wp_user_id );

			if ( $user ) {
				return $user->display_name ?: $user->user_login;
			}
		}

		return (string) ( $this->email_address() ?? __( '(unknown)', 'polite-reminder' ) );
	}

	/**
	 * Whether this recipient should be told about an event.
	 *
	 * A null subscription list means the site defaults apply, which for now
	 * is everything — so the common case needs no configuration at all.
	 */
	public function wants( string $event ): bool {
		if ( null === $this->notifications ) {
			return true;
		}

		return in_array( $event, $this->notifications, true );
	}

	/**
	 * True when the linked account has since been deleted.
	 */
	public function is_orphaned(): bool {
		return null !== $this->wp_user_id && ! get_userdata( $this->wp_user_id );
	}

	/**
	 * @param array<string, mixed> $row
	 */
	public static function from_row( array $row ): self {
		$notifications = null;

		if ( isset( $row['notifications'] ) && is_string( $row['notifications'] ) && '' !== $row['notifications'] ) {
			$decoded = json_decode( $row['notifications'], true );

			if ( is_array( $decoded ) ) {
				$notifications = Notifications::filter_known( array_map( 'strval', $decoded ) );
			}
		} elseif ( isset( $row['notifications'] ) && is_array( $row['notifications'] ) ) {
			$notifications = Notifications::filter_known( array_map( 'strval', $row['notifications'] ) );
		}

		return new self(
			id:            isset( $row['id'] ) ? (int) $row['id'] : null,
			client_id:     (int) ( $row['client_id'] ?? 0 ),
			wp_user_id:    ! empty( $row['wp_user_id'] ) ? (int) $row['wp_user_id'] : null,
			email:         self::nullable( $row['email'] ?? null ),
			name:          self::nullable( $row['name'] ?? null ),
			notifications: $notifications,
			created_at:    self::nullable( $row['created_at'] ?? null ),
			updated_at:    self::nullable( $row['updated_at'] ?? null ),
		);
	}

	/**
	 * @return array<string, mixed>
	 */
	public function to_row(): array {
		return [
			'client_id'     => $this->client_id,
			'wp_user_id'    => $this->wp_user_id,
			'email'         => $this->email,
			'name'          => $this->name,
			'notifications' => null === $this->notifications ? null : (string) wp_json_encode( array_values( $this->notifications ) ),
		];
	}

	/**
	 * @param array<string, mixed> $changes
	 */
	public function with( array $changes ): self {
		$row = $this->to_row();

		$row['id']            = $this->id;
		$row['created_at']    = $this->created_at;
		$row['updated_at']    = $this->updated_at;
		/*
		 * array_key_exists, not ??, because null is a meaningful value here —
		 * it means "follow the site defaults". With ?? there was no way to put
		 * a recipient back onto defaults once they had been given an explicit
		 * list: passing null read as "not supplied" and kept the old one.
		 */
		$row['notifications'] = array_key_exists( 'notifications', $changes )
			? $changes['notifications']
			: $this->notifications;

		unset( $changes['notifications'] );

		return self::from_row( array_merge( $row, $changes ) );
	}

	private static function nullable( mixed $value ): ?string {
		if ( null === $value ) {
			return null;
		}

		$value = trim( (string) $value );

		return '' === $value ? null : $value;
	}
}
