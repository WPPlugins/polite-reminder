<?php
/**
 * What differs between one kind of document's screens and another's.
 *
 * @package PoliteReminder
 */

declare( strict_types=1 );

namespace PoliteReminder\Admin;

use PoliteReminder\Domain\DocumentType;
use PoliteReminder\Support\Words;

defined( 'ABSPATH' ) || exit;

/**
 * The handful of things a document's screens need to know about its kind.
 *
 * Estimates and invoices are the same three screens — a list, an editor, and
 * the copy the client reads — over the same table, with the same filters,
 * history, attachments and wording. What actually differs is small enough to
 * write down: what the thing is called, which admin page it lives on, and what
 * its id is called in a query string.
 *
 * It is written down here rather than being a second copy of three files,
 * because a second copy is two places to fix everything and one of them will
 * be missed. That is not a guess — the client history and the document history
 * were nearly built that way, and the trail is one table now for the same
 * reason.
 */
final class Kind {

	private function __construct(
		public readonly string $type,
		public readonly string $page,
		public readonly string $param,
	) {}

	public static function of( string $type ): self {
		/*
		 * Invoices have a slug of their own. They used to sit on the parent's,
		 * because whichever screen goes first in the menu must — and that is
		 * the dashboard now.
		 */
		/*
		 * An add-on's type lives on the invoices screen, under the invoices'
		 * own query name. A screen of its own would be one a document leaves
		 * the moment its type is changed, and a page kept off the menu is one
		 * WordPress refuses to render.
		 */
		return DocumentType::ESTIMATE !== $type && DocumentType::is_valid( $type )
			? new self( $type, Menu::SLUG . '-invoices', 'invoice' )
			: new self( DocumentType::ESTIMATE, Menu::SLUG . '-estimates', 'estimate' );
	}

	/**
	 * Which kind this request is about.
	 *
	 * The screens are registered once and serve both, so the kind cannot come
	 * from whichever instance happened to hook the action. It comes from the
	 * request: forms post it outright, and every admin URL already carries the
	 * page it belongs to.
	 *
	 * Anything else is an estimate — the same answer a request with nothing on
	 * it gets, because a kind guessed wrong should be the harmless one rather
	 * than the one that bills somebody.
	 */
	public static function from_request(): self {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- choosing which screen, not acting.
		$posted = isset( $_REQUEST['document_type'] )
			? sanitize_key( wp_unslash( $_REQUEST['document_type'] ) )
			: '';

		/*
		 * A kind nobody can start on this site is answered by the screen it
		 * lives on. One that already exists is opened by its own type
		 * whatever this says: see for_document().
		 */
		if ( DocumentType::is_valid( $posted ) && ! in_array( $posted, self::startable(), true ) ) {
			$posted = self::of( $posted )->page === self::of( DocumentType::INVOICE )->page ? DocumentType::INVOICE : DocumentType::ESTIMATE;
		}

		if ( DocumentType::is_valid( $posted ) ) {
			return self::of( $posted );
		}

		$page = isset( $_REQUEST['page'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['page'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		foreach ( [ DocumentType::INVOICE, DocumentType::ESTIMATE ] as $type ) {
			$kind = self::of( $type );

			if ( $page === $kind->page ) {
				return $kind;
			}
		}

		return self::of( DocumentType::ESTIMATE );
	}

	/**
	 * The kinds of document a new one can be started as.
	 *
	 * @return string[]
	 */
	public static function startable(): array {
		/**
		 * Filters the kinds of document that can be started on this site:
		 * an estimate and an invoice, and any an add-on names that it lets
		 * be started.
		 *
		 * @param string[] $types Document types.
		 */
		$types = (array) apply_filters( 'polite_reminder_startable_types', [ DocumentType::ESTIMATE, DocumentType::INVOICE ] );

		return array_values( array_filter( $types, static fn( $type ): bool => is_string( $type ) && DocumentType::is_valid( $type ) ) );
	}

	/**
	 * The kind a document is edited as. An add-on's type that is not a bill
	 * is reached through the invoices' screen and is not an invoice: it has
	 * its own word, and what it shows there is the add-on's to say.
	 */
	public function for_document( ?\PoliteReminder\Domain\Document $document ): self {
		if ( null === $document || DocumentType::ESTIMATE === $document->type || DocumentType::is_bill( $document->type ) || ! DocumentType::is_valid( $document->type ) ) {
			return $this;
		}

		return self::of( $document->type )->page === $this->page ? self::of( $document->type ) : $this;
	}

	public function is_invoice(): bool {
		return DocumentType::INVOICE === $this->type;
	}

	/**
	 * The kinds this screen's list shows: estimates on one, and every kind
	 * of bill on the other. A bill's type is a field on it, so one list
	 * shows them all — two lists would mean a document leaving the screen
	 * you were looking at the moment its type changed.
	 *
	 * @return string[]
	 */
	public function list_types(): array {
		return DocumentType::ESTIMATE === $this->type ? [ DocumentType::ESTIMATE ] : DocumentType::bills();
	}

	/**
	 * Whether money is taken against this kind.
	 *
	 * An estimate is agreed to, not paid. Everything else on these screens is
	 * something somebody settles, which is what decides whether a payments
	 * panel and a balance belong on it.
	 */
	public function takes_money(): bool {
		return DocumentType::ESTIMATE !== $this->type;
	}

	/**
	 * The other kind.
	 *
	 * There are two, and each one's screens talk about the other: an estimate
	 * is invoiced as something, an invoice is raised from something. Asking
	 * for it this way rather than writing the opposite type out at each call
	 * site means a third kind, if there is ever one, is a change here.
	 */
	public function other(): self {
		return self::of( DocumentType::ESTIMATE === $this->type ? DocumentType::INVOICE : DocumentType::ESTIMATE );
	}

	/**
	 * What one is called.
	 *
	 * An estimate asks Words, because what to call it is a setting: a yard
	 * sends quotations and an agency sends proposals. An invoice is an
	 * invoice.
	 */
	public function singular(): string {
		return DocumentType::ESTIMATE === $this->type ? Words::singular() : DocumentType::label( $this->type );
	}

	public function plural(): string {
		return DocumentType::ESTIMATE === $this->type ? Words::plural() : DocumentType::plural( $this->type );
	}

	public function lower(): string {
		return DocumentType::ESTIMATE === $this->type
			? Words::lower()
			: Words::in_sentence( DocumentType::label( $this->type ) );
	}

	public function lower_plural(): string {
		return DocumentType::ESTIMATE === $this->type
			? Words::lower_plural()
			: Words::in_sentence( DocumentType::plural( $this->type ) );
	}

	/**
	 * The date a document is answered by, which is a different date and a
	 * different question for each kind.
	 */
	public function deadline_label(): string {
		return DocumentType::ESTIMATE === $this->type
			? __( 'Valid until', 'polite-reminder' )
			: __( 'Due', 'polite-reminder' );
	}

	/**
	 * The column that date lives in.
	 *
	 * An estimate is good until a day; an invoice is owed by one. They are not
	 * the same fact and are not the same column — an estimate with a due date
	 * would be a promise nobody made.
	 */
	public function deadline_field(): string {
		return DocumentType::ESTIMATE === $this->type ? 'valid_until' : 'due_date';
	}

	/**
	 * The admin page, with arguments.
	 *
	 * @param array<string, mixed> $args
	 */
	public function url( array $args = [] ): string {
		return add_query_arg(
			array_merge( [ 'page' => $this->page ], array_filter( $args, static fn( $value ): bool => null !== $value ) ),
			admin_url( 'admin.php' )
		);
	}
}
