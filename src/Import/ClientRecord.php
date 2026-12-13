<?php
/**
 * A client as another system kept it, in the shape the importer takes.
 *
 * @package PoliteReminder
 */

declare( strict_types=1 );

namespace PoliteReminder\Import;

defined( 'ABSPATH' ) || exit;

final class ClientRecord {

	/**
	 * @param string                                                        $source_id What the other system calls it.
	 * @param array<string, string|null>                                    $address   Keys: line1, line2, city, region, postcode, country.
	 * @param list<array{wp_user_id: ?int, email: ?string, name: ?string}> $people    Who is written to, the main contact first.
	 */
	public function __construct(
		public readonly string $source_id,
		public readonly string $name,
		public readonly ?string $email = null,
		public readonly ?string $contact_name = null,
		public readonly ?string $phone = null,
		public readonly ?string $website = null,
		public readonly array $address = [],
		public readonly ?string $tax_number = null,
		public readonly ?string $created_at = null,
		public readonly array $people = [],
	) {}
}
