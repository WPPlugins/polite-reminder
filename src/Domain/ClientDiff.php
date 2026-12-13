<?php
/**
 * Describing what changed on a client.
 *
 * @package PoliteReminder
 */

declare( strict_types=1 );

namespace PoliteReminder\Domain;

use PoliteReminder\Support\Countries;

defined( 'ABSPATH' ) || exit;

/**
 * Turns two versions of a client into something a person can read.
 *
 * The history is for people, so it records "Payment terms 30 to 14" rather
 * than a column name and a raw value. Codes are resolved to names for the
 * same reason: nobody remembers what GB meant six months later, and they
 * certainly will not recognise a tax rate id.
 */
final class ClientDiff {

	/**
	 * @return array<int, array{label: string, from: string, to: string}>
	 */
	public static function between( Client $old, Client $new ): array {
		$changes = [];

		foreach ( self::fields() as $key => $label ) {
			$before = self::render( $key, $old );
			$after  = self::render( $key, $new );

			if ( $before !== $after ) {
				$changes[] = [
					'label' => $label,
					'from'  => $before,
					'to'    => $after,
				];
			}
		}

		return $changes;
	}

	/**
	 * @return array<string, string>
	 */
	private static function fields(): array {
		return [
			'type'          => __( 'Type', 'polite-reminder' ),
			'name'          => __( 'Name', 'polite-reminder' ),
			'contact_name'  => __( 'Contact name', 'polite-reminder' ),
			'email'         => __( 'Email', 'polite-reminder' ),
			'phone'         => __( 'Phone', 'polite-reminder' ),
			'website'       => __( 'Website', 'polite-reminder' ),
			'address'       => __( 'Billing address', 'polite-reminder' ),
			'tax_number'    => __( 'Tax number', 'polite-reminder' ),
			'payment_terms' => __( 'Payment terms', 'polite-reminder' ),
			'status'        => __( 'Status', 'polite-reminder' ),
		];
	}

	private static function render( string $key, Client $client ): string {
		$blank = __( 'not set', 'polite-reminder' );

		switch ( $key ) {
			case 'address':
				$lines = $client->address_lines();
				$country = Countries::name( $client->address['country'] ?? null );

				if ( null !== $country ) {
					$lines[] = $country;
				}

				return [] === $lines ? $blank : implode( ', ', $lines );

			case 'payment_terms':
				return null === $client->payment_terms
					? __( 'site default', 'polite-reminder' )
					: sprintf(
						/* translators: %d: number of days. */
						_n( '%d day', '%d days', $client->payment_terms, 'polite-reminder' ),
						$client->payment_terms
					);

			case 'type':
				return $client->is_individual()
					? __( 'Individual', 'polite-reminder' )
					: __( 'Business', 'polite-reminder' );

			default:
				$value = $client->{$key} ?? null;

				return ( null === $value || '' === $value ) ? $blank : (string) $value;
		}
	}
}
