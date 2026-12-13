<?php
/**
 * Client entity.
 *
 * @package PoliteReminder
 */

declare( strict_types=1 );

namespace PoliteReminder\Domain;

use PoliteReminder\Support\AddedFields;
use PoliteReminder\Support\PostalAddress;

defined( 'ABSPATH' ) || exit;

/**
 * Somebody who gets billed.
 *
 * A plain object that knows nothing about the database. Reading and writing is
 * the repository's job — keeping that boundary is what lets the interesting
 * logic be tested without a database behind it.
 */
final class Client {

	public const TYPE_BUSINESS   = 'business';
	public const TYPE_INDIVIDUAL = 'individual';

	public const STATUS_ACTIVE   = 'active';
	public const STATUS_ARCHIVED = 'archived';

	/**
	 * @param array<string, string|null> $address Keys: line1, line2, city, region, postcode, country.
	 */
	public function __construct(
		public readonly ?int $id = null,
		public readonly string $type = self::TYPE_BUSINESS,
		public readonly string $name = '',
		public readonly ?string $contact_name = null,
		public readonly ?string $email = null,
		public readonly ?string $phone = null,
		public readonly ?string $website = null,
		public readonly array $address = [],
		public readonly ?string $tax_number = null,
		public readonly ?int $tax_rate_id = null,
		public readonly ?int $payment_terms = null,
		public readonly ?string $notes = null,
		public readonly string $status = self::STATUS_ACTIVE,
		public readonly ?string $created_at = null,
		public readonly ?string $updated_at = null,
		mixed ...$added,
	) {
		$this->added = $added;
	}

	/**
	 * What add-ons keep on the client, by field (Support\AddedFields). Given
	 * to the constructor by name, as any field is, and read back by name.
	 *
	 * @var array<string, mixed>
	 */
	public readonly array $added;

	/**
	 * A field an add-on keeps on the client: what it holds, or what the field
	 * starts as. Null for a name nothing has added.
	 *
	 * @return mixed
	 */
	public function __get( string $name ) {
		return AddedFields::value( AddedFields::CLIENT, $name, $this->added );
	}

	public function __isset( string $name ): bool {
		return null !== $this->__get( $name );
	}

	public function is_individual(): bool {
		return self::TYPE_INDIVIDUAL === $this->type;
	}

	public function is_archived(): bool {
		return self::STATUS_ARCHIVED === $this->status;
	}

	/**
	 * What to show when the client has no name yet.
	 */
	public function display_name(): string {
		$name = trim( $this->name );

		return '' !== $name ? $name : __( '(no name)', 'polite-reminder' );
	}

	/**
	 * The address as it would appear on a document, blank lines dropped.
	 *
	 * @return string[]
	 */
	public function address_lines(): array {
		return PostalAddress::lines( $this->address );
	}

	public function has_address(): bool {
		return [] !== $this->address_lines();
	}

	/**
	 * Where goods go, as it would appear on a document.
	 *
	 * Falls back to the billing address, because something always has to be
	 * printed on a delivery note and the billing address is the best guess.
	 *
	 * @return string[]
	 */
	/**
	 * A copy of this client with some fields changed.
	 *
	 * The properties are readonly, so without this the only way to change one
	 * field is to construct a new Client by hand — and anything forgotten
	 * silently becomes null, which the repository then writes over the top of
	 * good data. Copy-and-change makes the safe path the easy one.
	 *
	 * Accepts column names, plus 'address' as a partial array merged over the
	 * existing address rather than replacing it.
	 *
	 * @param array<string, mixed> $changes
	 */
	public function with( array $changes ): self {
		$row = $this->to_row();

		$row['id']         = $this->id;
		$row['created_at'] = $this->created_at;
		$row['updated_at'] = $this->updated_at;

		if ( isset( $changes['address'] ) && is_array( $changes['address'] ) ) {
			foreach ( array_merge( $this->address, $changes['address'] ) as $key => $value ) {
				$row[ 'address_' . $key ] = $value;
			}

			unset( $changes['address'] );
		}

		return self::from_row( array_merge( $row, $changes ) );
	}

	/**
	 * @param array<string, mixed> $row A row from the clients table.
	 */
	public static function from_row( array $row ): self {
		return new self(
			// What add-ons keep on it first: PHP takes an unpacked list only ahead of named arguments.
			...AddedFields::read( AddedFields::CLIENT, $row ),
			id:            isset( $row['id'] ) ? (int) $row['id'] : null,
			type:          (string) ( $row['type'] ?? self::TYPE_BUSINESS ),
			name:          (string) ( $row['name'] ?? '' ),
			contact_name:  self::nullable_string( $row['contact_name'] ?? null ),
			email:         self::nullable_string( $row['email'] ?? null ),
			phone:         self::nullable_string( $row['phone'] ?? null ),
			website:       self::nullable_string( $row['website'] ?? null ),
			address:       [
				'line1'    => self::nullable_string( $row['address_line1'] ?? null ),
				'line2'    => self::nullable_string( $row['address_line2'] ?? null ),
				'city'     => self::nullable_string( $row['address_city'] ?? null ),
				'region'   => self::nullable_string( $row['address_region'] ?? null ),
				'postcode' => self::nullable_string( $row['address_postcode'] ?? null ),
				'country'  => self::nullable_string( $row['address_country'] ?? null ),
			],
			tax_number:    self::nullable_string( $row['tax_number'] ?? null ),
			tax_rate_id:   isset( $row['tax_rate_id'] ) ? (int) $row['tax_rate_id'] : null,
			payment_terms: isset( $row['payment_terms'] ) ? (int) $row['payment_terms'] : null,
			notes:         self::nullable_string( $row['notes'] ?? null ),
			status:        (string) ( $row['status'] ?? self::STATUS_ACTIVE ),
			created_at:    self::nullable_string( $row['created_at'] ?? null ),
			updated_at:    self::nullable_string( $row['updated_at'] ?? null ),
		);
	}

	/**
	 * Columns ready for $wpdb, without id or timestamps — the repository owns those.
	 *
	 * @return array<string, mixed>
	 */
	public function to_row(): array {
		return [
			'type'             => $this->type,
			'name'             => $this->name,
			'contact_name'     => $this->contact_name,
			'email'            => $this->email,
			'phone'            => $this->phone,
			'website'          => $this->website,
			'address_line1'    => $this->address['line1'] ?? null,
			'address_line2'    => $this->address['line2'] ?? null,
			'address_city'     => $this->address['city'] ?? null,
			'address_region'   => $this->address['region'] ?? null,
			'address_postcode' => $this->address['postcode'] ?? null,
			'address_country'  => $this->address['country'] ?? null,
			'tax_number'       => $this->tax_number,
			'tax_rate_id'      => $this->tax_rate_id,
			'payment_terms'    => $this->payment_terms,
			'notes'            => $this->notes,
			'status'           => $this->status,
		] + AddedFields::stored( AddedFields::CLIENT, $this->added );
	}

	/**
	 * Empty strings from a form become NULL, so "not set" is one value in the
	 * database rather than two that behave differently.
	 */
	private static function nullable_string( mixed $value ): ?string {
		if ( null === $value ) {
			return null;
		}

		$value = trim( (string) $value );

		return '' === $value ? null : $value;
	}
}
