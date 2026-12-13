<?php
/**
 * Notification events.
 *
 * @package PoliteReminder
 */

declare( strict_types=1 );

namespace PoliteReminder\Support;

use PoliteReminder\Domain\DocumentType;

defined( 'ABSPATH' ) || exit;

/**
 * The things a recipient can be told about.
 *
 * Registered through a filter rather than hardcoded, so an add-on can offer
 * its own events without a schema change or a core edit — which is the
 * difference between a plugin and somebody's in-house tool.
 */
final class Notifications {

	/**
	 * @return array<string, string> Label keyed by event.
	 */
	public static function events(): array {
		$events = [
			'estimate_sent'     => sprintf( /* translators: %s: what the business calls an estimate. */ __( '%s Available', 'polite-reminder' ), Words::singular() ),
			'estimate_accepted' => sprintf( /* translators: %s: what the business calls an estimate. */ __( '%s Accepted', 'polite-reminder' ), Words::singular() ),
			'invoice_sent'      => __( 'Invoice Available', 'polite-reminder' ),
			'invoice_reminder'  => __( 'Payment Reminder', 'polite-reminder' ),
		];

		/**
		 * Filters the notification events a recipient can subscribe to.
		 *
		 * @param array<string, string> $events Label keyed by event.
		 */
		return apply_filters( 'polite_reminder_notification_events', $events );
	}

	/**
	 * Whether anything on this site sends a notification by itself, and so
	 * whether it has a Send automatically switch. Everything this plugin
	 * sends does, except Payment Reminder: this plugin sends it only by
	 * hand, from a document's Send panel. An add-on that sends it by
	 * itself says so through the filter.
	 */
	public static function sends_itself( string $event ): bool {
		/**
		 * Filters whether a notification is ever sent with nobody pressing
		 * anything, which is what its Send automatically switch governs.
		 *
		 * @param bool   $sends Whether it is.
		 * @param string $event The notification.
		 */
		return (bool) apply_filters( 'polite_reminder_sends_itself', 'invoice_reminder' !== $event, $event );
	}

	/**
	 * When a notification is sent by itself, said under its Send
	 * automatically switch (the owner asked for it, 25 Nov 2026).
	 *
	 * @return string The sentence, or '' where there is none.
	 */
	public static function when( string $event ): string {
		$estimate = Words::with_article( Words::singular() );
		$invoice  = Words::with_article( Words::invoice() );
		$when     = [
			/* translators: %s: what the business calls an estimate, with "a" or "an". */
			'estimate_sent'     => sprintf( __( 'Sent to the client when %s is issued as Pending.', 'polite-reminder' ), $estimate ),
			/* translators: %s: what the business calls an estimate, with "a" or "an". */
			'estimate_accepted' => sprintf( __( 'Sent to you when a client accepts %s online.', 'polite-reminder' ), $estimate ),
			/* translators: %s: what the business calls an invoice, with "a" or "an". */
			'invoice_sent'      => sprintf( __( 'Sent to the client when %s is issued as Pending.', 'polite-reminder' ), $invoice ),
		];

		/**
		 * Filters the sentence under a notification's Send automatically
		 * switch saying when it is sent.
		 *
		 * @param string $when  The sentence, or ''.
		 * @param string $event The notification.
		 */
		return (string) apply_filters( 'polite_reminder_notification_when', $when[ $event ] ?? '', $event );
	}

	/**
	 * Who each notification is addressed to.
	 *
	 * Two audiences, and the difference matters everywhere: a client is told
	 * a document is waiting for them, the business is told a client has done
	 * something about one. The settings screen groups the list by this, and
	 * the admin address only governs the business's own — so the answer has
	 * to live here, once, rather than being re-decided per screen.
	 *
	 * @return array<string, string> 'client' or 'business', keyed by event.
	 */
	public static function audiences(): array {
		$audiences = [
			'estimate_sent'     => 'client',
			'estimate_accepted' => 'business',
			'invoice_sent'      => 'client',
			'invoice_reminder'  => 'client',
		];

		/**
		 * Filters which audience each notification event is addressed to.
		 *
		 * An add-on registering an event of its own says here whether it is
		 * for the client or the business. Anything unregistered is treated
		 * as client-facing.
		 *
		 * @param array<string, string> $audiences 'client' or 'business', keyed by event.
		 */
		return apply_filters( 'polite_reminder_notification_audiences', $audiences );
	}

	public static function is_valid( string $event ): bool {
		return isset( self::events()[ $event ] );
	}

	/**
	 * The notifications a client's person can subscribe to.
	 *
	 * The client-facing ones only. Estimate Accepted is addressed to the
	 * business and never sent to a client's people, so offering it on a
	 * person's subscription list is offering a tick that does nothing.
	 *
	 * @return array<string, string> Label keyed by event.
	 */
	public static function client_events(): array {
		$audiences = self::audiences();

		return array_filter(
			self::events(),
			static fn( string $event ): bool => 'client' === ( $audiences[ $event ] ?? 'client' ),
			ARRAY_FILTER_USE_KEY
		);
	}

	/**
	 * The notifications the Send panel can send for one document.
	 *
	 * Client-facing only, and only the ones that make sense said about this
	 * kind of document: an estimate has nothing due and nothing paid, so
	 * offering it a payment reminder is offering a sentence that cannot be
	 * finished. Everything that is not an estimate bills like an invoice,
	 * which is the same rule the automatic notification applies.
	 *
	 * A Payment Reminder is sent from here, by hand.
	 *
	 * @return array<string, string> Label keyed by event, in menu order.
	 */
	public static function for_sending( string $type ): array {
		$offer = match ( true ) {
			DocumentType::ESTIMATE === $type => [ 'estimate_sent' ],
			DocumentType::is_bill( $type )   => [ 'invoice_sent', 'invoice_reminder' ],
			// Nothing is due on what is not a bill, so there is nothing to remind anybody of.
			default                          => [ 'invoice_sent' ],
		};

		/**
		 * Filters which notifications the Send panel offers for a document.
		 *
		 * @param string[] $offer Event keys, in menu order.
		 * @param string   $type  The document's type.
		 */
		$offer = (array) apply_filters( 'polite_reminder_document_send_events', $offer, $type );

		$labels = self::events();
		$out    = [];

		foreach ( $offer as $event ) {
			if ( isset( $labels[ $event ] ) ) {
				$out[ $event ] = $labels[ $event ];
			}
		}

		/**
		 * Filters what the Send panel calls each notification it offers for
		 * a type: the one notification may be named for what is being sent.
		 *
		 * @param array<string, string> $out  Label keyed by event.
		 * @param string                $type The document's type.
		 */
		return (array) apply_filters( 'polite_reminder_document_send_labels', $out, $type );
	}

	/**
	 * Discards anything not currently registered.
	 *
	 * An event belonging to a deactivated add-on would otherwise be silently
	 * stripped on the next save, quietly unsubscribing people.
	 *
	 * @param string[] $events
	 * @return string[]
	 */
	public static function filter_known( array $events ): array {
		return array_values( array_intersect( $events, array_keys( self::events() ) ) );
	}
}
