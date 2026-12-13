<?php
/**
 * Who gets told what, and when.
 *
 * Four moments, two audiences. A client is told when a document is waiting for
 * them; the business is told when a client has done something about one. Those
 * are different audiences with different addresses and different reasons for
 * hearing from us, and keeping the distinction explicit is what stops a
 * customer's private note ending up in a client's inbox.
 *
 * Everything hangs off actions rather than being called from the repositories,
 * so the code that issues a document knows nothing about email and a site that
 * wants none of this can unhook the lot in a line.
 *
 * @package PoliteReminder
 */

declare( strict_types=1 );

namespace PoliteReminder\Mail;

use PoliteReminder\Domain\Client;
use PoliteReminder\Domain\Document;
use PoliteReminder\Domain\DocumentStatus;
use PoliteReminder\Domain\Event;
use PoliteReminder\Domain\DocumentType;
use PoliteReminder\Domain\Payment;
use PoliteReminder\Pdf\DocumentFile;
use PoliteReminder\Repository\ClientRepository;
use PoliteReminder\Repository\DocumentRepository;
use PoliteReminder\Repository\EventStore;
use PoliteReminder\Repository\RecipientRepository;
use PoliteReminder\Support\Notifications;
use PoliteReminder\Support\PublicLink;
use PoliteReminder\Support\Settings;
use PoliteReminder\Support\Words;

defined( 'ABSPATH' ) || exit;

final class Notifier {

	/** How many holds are open: while any is, an issued document's announcement waits. */
	private static int $held = 0;

	/** @var array<int, true> The documents issued while held, by id. */
	private static array $waiting = [];

	/** @var array<int, string[]> Who each document's announcement reached in this request, by id. */
	private static array $announced = [];

	/** @var array<int, string[]> Who each document's announcement failed to reach in this request, by id. */
	private static array $unannounced = [];

	/** @var string[] Who the last send reached. */
	private static array $went = [];

	public function register(): void {
		add_action( 'polite_reminder_document_issued', [ $this, 'document_issued' ] );
		add_action( 'polite_reminder_document_answered', [ $this, 'document_answered' ], 10, 3 );
		add_action( 'polite_reminder_hold_notifications', [ self::class, 'hold' ] );
		add_action( 'polite_reminder_release_notifications', [ self::class, 'release' ] );
	}

	/**
	 * Wait to announce what is issued until the work around it is done.
	 *
	 * Issuing is the moment a document gets its number and link, and it
	 * happens part way through a save: in the editor before the lines were
	 * written, so the email gave the total before them (£0.00 for a new
	 * one), and before the link's chosen ending, so it gave a link that
	 * stopped working the same second. And issuing an estimate the client
	 * has already answered — a draft set straight to Accepted — announced it
	 * as waiting for an answer. Held, the announcement goes when the save
	 * releases it, from the document as it finally stands.
	 *
	 * Through the polite_reminder_hold_notifications and
	 * polite_reminder_release_notifications actions, so what issues knows
	 * nothing about email. Holds nest; the last release sends.
	 */
	public static function hold(): void {
		++self::$held;
	}

	public static function release(): void {
		self::$held = max( 0, self::$held - 1 );

		if ( self::$held > 0 ) {
			return;
		}

		$waiting       = array_keys( self::$waiting );
		self::$waiting = [];

		foreach ( $waiting as $id ) {
			$document = ( new DocumentRepository() )->find( $id );

			if ( $document instanceof Document ) {
				self::announce( $document );
			}
		}
	}

	/* -----------------------------------------------------------------------
	 * To the client
	 * -------------------------------------------------------------------- */

	/**
	 * A document has been issued, so the person it is for can be told.
	 *
	 * Issuing is the moment a document gains a number and a link — which is to
	 * say, the moment it becomes something that can be sent. Before that it is
	 * a draft with no address, and there is nothing to point anybody at.
	 */
	public function document_issued( Document $document ): void {
		if ( self::$held > 0 ) {
			self::$waiting[ (int) $document->id ] = true;

			return;
		}

		self::announce( $document );
	}

	/**
	 * The notification that issuing a document of this type sends, or
	 * nothing where it sends none.
	 *
	 * An add-on's type can answer none through the filter: without that it
	 * goes out as an invoice does — "Invoice Available", to everybody on the
	 * client's People. It can still be sent on purpose, from its Send panel.
	 * The screens that warn before issuing ask here too, so they do not warn
	 * of an email that will not go.
	 */
	public static function issue_event( string $type ): string {
		$event = DocumentType::ESTIMATE === $type ? 'estimate_sent' : 'invoice_sent';

		/**
		 * Filters the notification that goes when a document of a type is
		 * issued, or '' for none.
		 *
		 * @param string $event The notification.
		 * @param string $type  The document's type.
		 */
		return (string) apply_filters( 'polite_reminder_issue_event', $event, $type );
	}

	/**
	 * Tell the client a document is waiting for them — when it is: pending.
	 * One issued already accepted, declined or paid is not waiting for
	 * anything, and "you can accept or decline it online" about an estimate
	 * they have already accepted is wrong on its face.
	 */
	private static function announce( Document $document ): void {
		$event = self::issue_event( $document->type );

		if ( '' === $event || ! Settings::notify_on( $event ) || DocumentStatus::PENDING !== $document->status ) {
			return;
		}

		$everyone = self::client_recipients( $document, $event );

		/**
		 * Filters who is told a document was issued: the dialog that asks
		 * before issuing leaves off whoever was unticked, or everybody for
		 * "Issue without sending" (`Admin\IssueDialog`). Only ever narrows
		 * the list it is given.
		 *
		 * @param string[] $to       Recipients, "Name <address>" or an address.
		 * @param Document $document The document issued.
		 */
		$to = array_values( array_intersect( $everyone, (array) apply_filters( 'polite_reminder_issue_recipients', $everyone, $document ) ) );

		if ( [] === $to && [] !== $everyone ) {
			( new EventStore() )->record(
				Event::DOCUMENT,
				(int) $document->id,
				Event::TYPE_STATUS,
				/* translators: %s: the name of a notification. */
				sprintf( __( 'Issued without sending %s.', 'polite-reminder' ), Notifications::events()[ $event ] ?? $event )
			);

			return;
		}

		self::send_and_record( $document, $to, $event, true );

		self::$announced[ (int) $document->id ]   = self::$went;
		self::$unannounced[ (int) $document->id ] = array_values( array_diff( $to, self::$went ) );
	}

	/**
	 * Who should have been told this document was issued, in this request,
	 * and was not: the email could not be sent. The editor said "issued and
	 * numbered", as if nothing had been meant to go.
	 *
	 * @return string[]
	 */
	public static function unannounced( int $document_id ): array {
		return self::$unannounced[ $document_id ] ?? [];
	}

	/**
	 * Who was told this document was issued, in this request. The editor
	 * says so after its save, rather than only "saved" with an email gone.
	 *
	 * @return string[]
	 */
	public static function announced( int $document_id ): array {
		return self::$announced[ $document_id ] ?? [];
	}

	/**
	 * Send, and write in the document's History who it went to — as the
	 * Send panel does. An automatic send left no trace, so "did they get
	 * it" had no answer on the document.
	 *
	 * @param string[] $to
	 * @param array<string, string> $extra
	 */
	public static function send_and_record( Document $document, array $to, string $event, bool $automatic, string $note = '', array $extra = [] ): int {
		$went = [];

		foreach ( $to as $address ) {
			$letter = self::compose( $event, $document, [ $address ], $note, self::name_in( $address ), $extra );

			if ( null !== $letter && ( $automatic ? Postman::by_itself( static fn(): bool => Postman::send( $letter ) ) : Postman::send( $letter ) ) ) {
				$went[] = $address;
			}
		}

		self::$went = $went;

		if ( [] !== $went ) {
			$name = Notifications::events()[ $event ] ?? $event;

			( new EventStore() )->record(
				Event::DOCUMENT,
				(int) $document->id,
				Event::TYPE_STATUS,
				$automatic
					/* translators: 1: the name of a notification. 2: a list of email addresses. */
					? sprintf( __( '%1$s sent automatically to %2$s.', 'polite-reminder' ), $name, implode( ', ', $went ) )
					/* translators: 1: the name of a notification. 2: a list of email addresses. */
					: sprintf( __( '%1$s sent to %2$s.', 'polite-reminder' ), $name, implode( ', ', $went ) ),
				// Nobody's doing when it sent itself; whoever pressed the button when it did not.
				$automatic ? EventStore::NOBODY : null
			);
		}

		$failed = array_values( array_diff( $to, $went ) );

		// Not sent is said where it is looked for: on the document.
		if ( [] !== $failed ) {
			( new EventStore() )->record(
				Event::DOCUMENT,
				(int) $document->id,
				Event::TYPE_NOTE,
				/* translators: 1: the name of a notification. 2: a list of email addresses. */
				sprintf( __( '%1$s could not be sent to %2$s.', 'polite-reminder' ), Notifications::events()[ $event ] ?? $event, implode( ', ', $failed ) ),
				$automatic ? EventStore::NOBODY : null
			);
		}

		return count( $went );
	}

	/**
	 * Build one notification from its template.
	 *
	 * Every message this plugin sends goes through here, so the wording a
	 * business edits is the wording that arrives — there is no second copy
	 * compiled in for some of them.
	 */
	public static function compose( string $event, Document $document, array $to, string $note = '', string $contact = '', array $extra = [] ): ?Letter {
		if ( [] === $to ) {
			return null;
		}

		$template = Templates::get( $event );
		$values   = Tokens::values( $document, $note, $contact, $extra );

		$subject = trim( Tokens::fill( $template['subject'], $values ) );

		if ( '' === $subject ) {
			return null;
		}

		/*
		 * Both versions, resolved. The format setting decides which is sent,
		 * and that decision belongs to the postman — a letter built here with
		 * only one body would bake today's setting into a message that might
		 * be retried tomorrow under the other.
		 */
		return new Letter(
			to:          $to,
			subject:     $subject,
			heading:     '',
			paragraphs:  [],
			body_html:   trim( Tokens::fill( $template['body_html'], $values ) ),
			body_text:   trim( Tokens::fill( $template['body_plain'], $values ) ),
			kind:        $event,
			document_id: (int) $document->id,
			client_id:   $document->client_id,
			attachments: self::enclosed( $event, $document ),
		);
	}

	/**
	 * The document as a PDF, for a notification to carry: the name the file
	 * goes by and where it is, or nothing.
	 *
	 * Every notification can carry one, and does unless its own box in the
	 * editor is unticked (the owner, 2 Dec 2026): an accounts department
	 * files the attachment and does not follow links. It is the file the
	 * client's page and the editor give, from the same place (DocumentFile),
	 * so the copy in the inbox is the copy behind the link.
	 *
	 * Nothing for a document not yet issued, which has no number to be filed
	 * under. Nothing to a client about a document behind a password: the
	 * password is there because the email might be read by somebody else,
	 * and the attachment would hand them what it guards. The business's own
	 * notifications about the same document still carry it.
	 *
	 * And nothing where the file cannot be made. The message still goes: a
	 * reminder that was not sent is worse than one sent without its invoice.
	 *
	 * @return array<string, string> File name => absolute path.
	 */
	public static function enclosed( string $event, Document $document ): array {
		$wanted = Settings::notify_pdf( $event ) && $document->is_issued();

		if ( $wanted && '' !== trim( (string) $document->access_password ) && 'business' !== ( Notifications::audiences()[ $event ] ?? 'client' ) ) {
			$wanted = false;
		}

		/**
		 * Filters whether a notification carries its document as a PDF.
		 *
		 * @param bool     $wanted   Whether it is attached.
		 * @param string   $event    The notification.
		 * @param Document $document The document it is about.
		 */
		if ( ! apply_filters( 'polite_reminder_notification_pdf', $wanted, $event, $document ) ) {
			return [];
		}

		$file = new DocumentFile();

		if ( ! $file->available() ) {
			return [];
		}

		try {
			return [ $file->filename( $document ) => $file->path( $document ) ];
		} catch ( \Throwable $failed ) {
			return [];
		}
	}

	/**
	 * Send a document to whoever is named, and say how many left.
	 *
	 * Public and static because two things want it: this class, when a
	 * document is issued and the setting says to, and the Send panel on the
	 * editing screen, when somebody presses the button. Both produce the same
	 * email — a client should not be able to tell whether it went out by
	 * itself or because somebody sent it — so there is one place that builds
	 * it rather than two that would drift.
	 *
	 * @param string[] $to    Addresses, or "Name <address>".
	 * @param string   $note  Something added for this send only.
	 * @param string   $event Which notification to send. The document's own
	 *                        announcement when not said, which is what every
	 *                        caller meant before there was a choice.
	 */
	public static function send_document( Document $document, array $to, string $note = '', string $event = '', array $extra = [] ): int {
		if ( '' === $event ) {
			$event = DocumentType::ESTIMATE === $document->type ? 'estimate_sent' : 'invoice_sent';
		}

		$sent = 0;

		/*
		 * One message each rather than one to everybody, because the greeting
		 * is a token: [contact_name] has to be the person reading it, and a
		 * single message to four addresses can only name one of them.
		 */
		foreach ( $to as $address ) {
			$letter = self::compose( $event, $document, [ $address ], $note, self::name_in( $address ), $extra );

			if ( null !== $letter && Postman::send( $letter ) ) {
				++$sent;
			}
		}

		return $sent;
	}

	/** The name out of "Name <address>", or nothing when it is a bare address. */
	private static function name_in( string $address ): string {
		if ( 1 === preg_match( '/^\s*"?([^"<]+?)"?\s*<[^>]+>\s*$/', $address, $found ) ) {
			return trim( $found[1] );
		}

		return '';
	}

	/* -----------------------------------------------------------------------
	 * To the business
	 * -------------------------------------------------------------------- */

	/**
	 * A client has answered an estimate.
	 *
	 * Only acceptance is sent. A decline is worth knowing and is in the trail
	 * on the document, but an email announcing it lands at the exact moment
	 * somebody least wants a notification — and unlike an acceptance there is
	 * nothing to do about it in the next five minutes.
	 */
	public function document_answered( Document $document, string $status, string $name ): void {
		if ( DocumentStatus::ACCEPTED !== $status || ! Settings::notify_on( 'estimate_accepted' ) ) {
			return;
		}

		$to = Settings::notify_admin_email();

		if ( '' === $to ) {
			return;
		}

		$letter = self::compose( 'estimate_accepted', $document, [ $to ], '', $name, [ 'raised' => self::raised( $document ) ] );

		if ( null !== $letter ) {
			// Set off by the client, not sent by anybody here.
			Postman::by_itself( static fn(): bool => Postman::send( $letter ) );
		}
	}

	/**
	 * What accepting raised, for the business: "Draft invoice, to check and
	 * send", "Invoice INV-0042, sent to the client". The acceptance email
	 * said only that it was accepted, and the next thing to do — check the
	 * invoice it made — was not mentioned.
	 */
	private static function raised( Document $estimate ): string {
		$said = [];

		foreach ( ( new DocumentRepository() )->children( (int) $estimate->id ) as $child ) {
			$noun = DocumentType::label( $child->type );

			if ( ! $child->is_issued() ) {
				/* translators: %s: what the business calls an invoice, lower case. */
				$said[] = sprintf( __( 'Draft %s, to check and send', 'polite-reminder' ), Words::in_sentence( $noun ) );
			} elseif ( [] !== self::announced( (int) $child->id ) ) {
				/* translators: 1: what the business calls an invoice. 2: its number. */
				$said[] = sprintf( __( '%1$s %2$s, sent to the client', 'polite-reminder' ), $noun, $child->display_number() );
			} else {
				/* translators: 1: what the business calls an invoice. 2: its number. */
				$said[] = sprintf( __( '%1$s %2$s, issued', 'polite-reminder' ), $noun, $child->display_number() );
			}
		}

		return [] === $said ? __( 'Nothing', 'polite-reminder' ) : implode( '; ', $said );
	}

	/* -----------------------------------------------------------------------
	 * Odds and ends
	 * -------------------------------------------------------------------- */

	/**
	 * The name to write to somebody on People by.
	 *
	 * The main contact's row holds no name of its own: it is the client's
	 * contact name, kept on the client. Without this every email to them
	 * opened "Dear Harbour Marine Ltd," with the person's name one field away.
	 */
	public static function recipient_name( ?Client $client, string $name, string $address ): string {
		if ( ( '' === $name || $name === $address ) && $client instanceof Client
			&& '' !== trim( (string) $client->contact_name )
			&& 0 === strcasecmp( trim( (string) $client->email ), trim( $address ) ) ) {
			return trim( (string) $client->contact_name );
		}

		return $name;
	}

	/**
	 * The addresses a client-bound message goes to.
	 *
	 * From the client's own recipients, who each carry their own list of what
	 * they want to hear about — so the person who handles purchase orders can
	 * be told about estimates and left out of payment chasing.
	 *
	 * Public and static because the reminder sweep asks the same question:
	 * who, of this client's people, hears about this event.
	 *
	 * @return string[]
	 */
	public static function client_recipients( Document $document, string $event ): array {
		$out = [];

		foreach ( self::people_for( (int) $document->client_id, $event ) as [ $name, $address ] ) {
			$out[] = '' === $name ? $address : sprintf( '%s <%s>', $name, $address );
		}

		return $out;
	}

	/**
	 * A client's people who receive a notification, each a name ('' where
	 * there is none but the address) and an address. The dialog before
	 * issuing lists them; `client_recipients()` sends to them.
	 *
	 * @return array<int, array{0: string, 1: string}>
	 */
	public static function people_for( int $client_id, string $event ): array {
		$out    = [];
		$client = $client_id > 0 ? ( new ClientRepository() )->find( $client_id ) : null;

		foreach ( ( new RecipientRepository() )->for_event( $client_id, $event ) as $recipient ) {
			$address = (string) $recipient->email_address();

			if ( '' === $address ) {
				continue;
			}

			$name  = self::recipient_name( $client, $recipient->display_name(), $address );
			$out[] = [ $name === $address ? '' : $name, $address ];
		}

		return $out;
	}


}
