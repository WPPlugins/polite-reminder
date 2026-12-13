<?php
/**
 * The shortcodes a notification can be written with.
 *
 * Every one is listed beside the editor with a sentence saying what it does,
 * because a token nobody can find is a token nobody uses — and the list is
 * generated from this catalogue rather than typed out twice, so the
 * documentation cannot drift from what actually resolves.
 *
 * Deliberately not WordPress's own shortcode API. These run against a document
 * and a business, not against post content, and registering them globally
 * would let any post on the site print an invoice total by typing
 * `[invoice_total]` into a paragraph.
 *
 * @package PoliteReminder
 */

declare( strict_types=1 );

namespace PoliteReminder\Mail;

use PoliteReminder\Admin\Kind;
use PoliteReminder\Domain\Client;
use PoliteReminder\Domain\Document;
use PoliteReminder\Domain\DocumentType;
use PoliteReminder\Domain\Money;
use PoliteReminder\Domain\Payment;
use PoliteReminder\Repository\ClientRepository;
use PoliteReminder\Repository\PaymentRepository;
use PoliteReminder\Support\PublicLink;
use PoliteReminder\Support\Settings;
use PoliteReminder\Support\Shown;
use PoliteReminder\Support\Words;
use PoliteReminder\Support\Dates;

defined( 'ABSPATH' ) || exit;

final class Tokens {

	/**
	 * What each token is for, keyed by the token itself.
	 *
	 * @return array<string, string>
	 */
	public static function catalogue(): array {
		$tokens = [
			'document_type'    => __( 'Estimate or Invoice, whichever this is.', 'polite-reminder' ),
			'document_noun'    => __( 'The same, as it reads in a sentence: estimate or invoice.', 'polite-reminder' ),
			'document_number'  => __( 'The document number, such as INV-0042.', 'polite-reminder' ),
			'document_subject' => __( 'What the document is for.', 'polite-reminder' ),
			'document_url'     => __( 'The address the client reads it at.', 'polite-reminder' ),
			'edit_url'         => __( 'The document in the editor, for notifications to you.', 'polite-reminder' ),
			'document_total'   => __( 'The total, formatted with its currency.', 'polite-reminder' ),
			'document_due'     => __( 'The due date of an invoice.', 'polite-reminder' ),
			'due_status'       => __( '"is due on", "is due today" or "was due on" and the due date of an invoice.', 'polite-reminder' ),
			'document_valid'   => __( 'The date an estimate is valid until.', 'polite-reminder' ),
			'document_issued'  => __( 'The date the document was issued.', 'polite-reminder' ),
			'amount_due'       => __( 'What is still outstanding on an invoice.', 'polite-reminder' ),
			'amount_paid'      => __( 'What has been paid against it so far.', 'polite-reminder' ),
			'payment_amount'   => __( 'The amount of the latest payment.', 'polite-reminder' ),
			'payment_date'     => __( 'The date that payment was made.', 'polite-reminder' ),
			'payment_method'   => __( 'How it was paid, such as Card or Bank transfer.', 'polite-reminder' ),
			'client_name'      => __( 'The client this document is for.', 'polite-reminder' ),
			'contact_name'     => __( 'The person being written to, where one is named.', 'polite-reminder' ),
			'business_name'    => __( 'Your business name.', 'polite-reminder' ),
			'business_email'   => __( 'Your business email address.', 'polite-reminder' ),
			'business_phone'   => __( 'Your business telephone number.', 'polite-reminder' ),
			'raised'           => __( 'What accepting an estimate raised, and whether it was sent.', 'polite-reminder' ),
			'note'             => __( 'The note typed on the Send panel, if there was one.', 'polite-reminder' ),
			'date'             => __( "Today's date.", 'polite-reminder' ),
		];

		/**
		 * Filters the shortcodes available in notifications.
		 *
		 * An add-on registering an event of its own will want tokens of its
		 * own, and both the resolver and the list beside the editor read this.
		 *
		 * @param array<string, string> $tokens Description keyed by token.
		 */
		return apply_filters( 'polite_reminder_notification_tokens', $tokens );
	}

	/**
	 * What each token resolves to for one document.
	 *
	 * Missing things become an empty string rather than the token's own name.
	 * A client reading "Due [document_due]" is worse than reading nothing —
	 * the second looks like a sentence that did not need a date, the first
	 * looks like software that has broken.
	 *
	 * @return array<string, string>
	 */
	/**
	 * @param array<string, string> $extra Values belonging to the event rather
	 *                                     than to the document, which the
	 *                                     event passes.
	 */
	public static function values( Document $document, string $note = '', string $contact = '', array $extra = [] ): array {
		$client   = $document->client_id > 0 ? ( new ClientRepository() )->find( (int) $document->client_id ) : null;
		$estimate = DocumentType::ESTIMATE === $document->type;
		$money    = static fn( int $pence ): string => ( new Money( $pence, $document->currency ) )->format();

		$values = [
			// What it is: an add-on's type was announced as an invoice (D53).
			'document_type'    => DocumentType::label( $document->type ),
			'document_noun'    => Words::in_sentence( DocumentType::label( $document->type ) ),
			'document_number'  => $document->is_issued() ? $document->display_number() : '',
			'document_subject' => (string) ( Shown::document( $document )->subject ?? '' ),
			'document_url'     => self::url( $document ),
			'edit_url'         => null === $document->id ? '' : Kind::of( $document->type )->url( [ 'action' => 'edit', Kind::of( $document->type )->param => (int) $document->id ] ),
			'document_total'   => $money( $document->gross_total ),
			'document_due'     => $estimate ? '' : self::day( $document->due_date ),
			'due_status'       => $estimate ? '' : self::due_status( $document->due_date ),
			'document_valid'   => $estimate ? self::day( $document->valid_until ) : '',
			'document_issued'  => self::day( $document->issue_date ),
			'amount_due'       => $money( max( 0, $document->balance() ) ),
			'amount_paid'      => $money( (int) $document->paid_total ),

			/*
			 * The payment a message is about. An event passes it; otherwise
			 * it is the latest one on the document. Without it a message said
			 * what had been paid in all and never what had just been paid.
			 */
			'payment_amount'   => '',
			'payment_date'     => '',
			'payment_method'   => '',
			'client_name'      => $client instanceof Client ? $client->display_name() : '',

			/*
			 * The person being written to, or the client itself when no person
			 * is named. Templates open with "Dear [contact_name]," and a bare
			 * address with no name attached was arriving as "Dear ," — a
			 * greeting pointing at nobody, in the first line anybody reads.
			 */
			'contact_name'     => '' !== $contact
				? $contact
				: ( $client instanceof Client ? $client->display_name() : '' ),
			'business_name'    => Settings::business_name(),
			'business_email'   => Settings::business_email(),
			'business_phone'   => Settings::business_phone(),
			'note'             => $note,
			'date'             => self::day( (string) wp_date( 'Y-m-d' ) ),
		];

		/*
		 * Anything the event supplied wins over the empty default, and only
		 * for tokens this catalogue knows — an event cannot invent a token by
		 * naming one, which is the same rule fill() follows.
		 */
		if ( ! $estimate && $document->id > 0 ) {
			$latest = ( new PaymentRepository() )->latest_for( (int) $document->id );

			if ( $latest instanceof Payment && ! $latest->is_refund() ) {
				$values = array_merge( $values, self::payment( $latest, $document ) );
			}
		}

		// A token an add-on registered is known too, empty until something fills it.
		$values += array_fill_keys( array_keys( self::catalogue() ), '' );

		foreach ( $extra as $token => $value ) {
			if ( array_key_exists( $token, $values ) ) {
				$values[ $token ] = (string) $value;
			}
		}

		/**
		 * Filters the resolved values for one document.
		 *
		 * @param array<string, string> $values   Value keyed by token.
		 * @param Document              $document The document being written about.
		 */
		return apply_filters( 'polite_reminder_notification_token_values', $values, $document );
	}

	/**
	 * Put the values into a template.
	 *
	 * Only tokens this catalogue knows are replaced. Anything else in square
	 * brackets is left exactly as typed — somebody writing "[see attached]" in
	 * a covering note means those words, and a resolver that ate every bracket
	 * it found would quietly delete them.
	 *
	 * @param array<string, string> $values
	 */
	public static function fill( string $template, array $values ): string {
		$find    = [];
		$replace = [];

		foreach ( $values as $token => $value ) {
			$find[]    = '[' . $token . ']';
			$replace[] = $value;
		}

		return str_replace( $find, $replace, $template );
	}

	/**
	 * What one payment fills in: for an event to pass as its extra values.
	 *
	 * @return array{payment_amount: string, payment_date: string, payment_method: string}
	 */
	public static function payment( Payment $payment, Document $document ): array {
		$on = $payment->paid_on ?? ( null !== $payment->created_at ? substr( $payment->created_at, 0, 10 ) : null );

		return [
			'payment_amount' => ( new Money( $payment->amount, $document->currency ) )->format(),
			'payment_date'   => self::day( $on ),
			'payment_method' => Payment::method_label( $payment->method ),
		];
	}

	private static function url( Document $document ): string {
		if ( null === $document->public_token || ! PublicLink::is_token( $document->public_token ) ) {
			return '';
		}

		return PublicLink::url( $document->type, $document->public_token );
	}

	/**
	 * "is due on 1 November", "is due today" or "was due on 1 November".
	 *
	 * Reminders said "is due by 1 November" on 9 November, to a client
	 * already late — which reads as either a mistake or a second chance.
	 */
	public static function due_status( ?string $due, ?string $today = null ): string {
		$day = self::day( $due );

		if ( '' === $day ) {
			return __( 'is due', 'polite-reminder' );
		}

		$today ??= (string) wp_date( 'Y-m-d' );

		if ( $due === $today ) {
			return __( 'is due today', 'polite-reminder' );
		}

		return $due < $today
			/* translators: %s: the due date. */
			? sprintf( __( 'was due on %s', 'polite-reminder' ), $day )
			/* translators: %s: the due date. */
			: sprintf( __( 'is due on %s', 'polite-reminder' ), $day );
	}

	private static function day( ?string $date ): string {
		if ( null === $date || '' === $date ) {
			return '';
		}

		return Dates::say( Dates::format(), $date );
	}
}
