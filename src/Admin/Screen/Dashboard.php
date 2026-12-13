<?php
/**
 * The first screen: what is owed, what needs doing, what just happened.
 *
 * @package PoliteReminder
 */

declare( strict_types=1 );

namespace PoliteReminder\Admin\Screen;

use PoliteReminder\Admin\Kind;
use PoliteReminder\Admin\Menu;
use PoliteReminder\Admin\Ui;
use PoliteReminder\Admin\View\Chart;
use PoliteReminder\Domain\Document;
use PoliteReminder\Domain\DocumentStatus;
use PoliteReminder\Domain\DocumentType;
use PoliteReminder\Domain\Event;
use PoliteReminder\Domain\Money;
use PoliteReminder\Repository\ClientRepository;
use PoliteReminder\Repository\DocumentRepository;
use PoliteReminder\Repository\EventStore;
use PoliteReminder\Repository\PaymentRepository;
use PoliteReminder\Domain\Payment;
use PoliteReminder\Support\Settings;
use PoliteReminder\Support\Words;
use PoliteReminder\Support\Dates;
use PoliteReminder\Support\Notifications;
use PoliteReminder\Mail\Notifier;
use PoliteReminder\Mail\SentLog;
use PoliteReminder\Support\Html;

defined( 'ABSPATH' ) || exit;

/**
 * Four things, in the order somebody opens the page for them.
 *
 * Four figures — what is overdue, what falls due within the payment terms,
 * what estimates are waiting on a reply, and what came in this month — then
 * estimates and invoices by status beside the totals paid by period, the one
 * list with jobs in it beside what clients have done lately, and invoiced
 * against paid as running totals.
 *
 * It was eleven panels, a date slider and a caption under each: receivables
 * by age, payment methods, who owes most, estimate outcomes, payment times,
 * copies of the invoice and estimate lists. Each was defensible and together
 * they were a report nobody read; the owner found it too much, and messy.
 * The repository still answers all of those questions if a reports screen
 * ever wants them.
 */
final class Dashboard {

	/** How many overdue invoices the list names before it hands over to the full list. */
	private const OVERDUE_SHOWN = 5;

	/** How many things the activity list shows. */
	private const ACTIVITY_SHOWN = 8;

	private DocumentRepository $documents;

	public function __construct( ?DocumentRepository $documents = null ) {
		$this->documents = $documents ?? new DocumentRepository();
	}

	public function register(): void {}

	public function render(): void {
		if ( ! current_user_can( Menu::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to view this page.', 'polite-reminder' ), '', [ 'response' => 403 ] );
		}

		echo '<div class="wrap pr-dashboard">';
		printf( '<h1 class="wp-heading-inline">%s</h1>', esc_html__( 'Dashboard', 'polite-reminder' ) );

		// The lists' own Add buttons, so work can start from here (D22).
		foreach ( [ DocumentType::ESTIMATE, DocumentType::INVOICE ] as $type ) {
			$kind = Kind::of( $type );

			printf(
				' <a href="%s" class="page-title-action">%s</a>',
				esc_url( add_query_arg( [ 'page' => $kind->page, 'action' => 'new' ], admin_url( 'admin.php' ) ) ),
				esc_html(
					sprintf(
						/* translators: %s: what the business calls an estimate or an invoice. */
						__( 'Add %s', 'polite-reminder' ),
						$kind->singular()
					)
				)
			);
		}

		echo '<hr class="wp-header-end" />';

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- which notice to show; nothing is changed.
		$message = isset( $_GET['message'] ) ? sanitize_key( wp_unslash( $_GET['message'] ) ) : '';
		$notices = Documents::remind_notices();

		if ( isset( $notices[ $message ] ) ) {
			printf( '<div class="notice notice-%1$s is-dismissible"><p>%2$s</p></div>', esc_attr( $notices[ $message ][0] ), esc_html( $notices[ $message ][1] ) );
		}

		/** Fires where the dashboard's notices are drawn, for an add-on's own. */
		do_action( 'polite_reminder_screen_notices', 'dashboard' );

		/*
		 * A site with nothing on it gets told what to do rather than shown
		 * empty panels: the one day this screen is certain to be somebody's
		 * first is the day it has no data.
		 */
		if ( ! $this->documents->any() ) {
			$this->first_run();
			echo '</div>';

			return;
		}

		$this->figures();

		echo '<div class="pr-dash-charts">';
		Ui::panel( Kind::of( DocumentType::ESTIMATE )->plural(), fn() => $this->shares( DocumentType::ESTIMATE ), '', 'pr-dash-pie' );
		Ui::panel( Kind::of( DocumentType::INVOICE )->plural(), fn() => $this->shares( DocumentType::INVOICE ), '', 'pr-dash-pie' );
		Ui::panel( __( 'Totals', 'polite-reminder' ), fn() => $this->totals(), '', 'pr-dash-totals' );
		echo '</div>';

		echo '<div class="pr-dash-grid">';
		Ui::panel( __( 'Needs attention', 'polite-reminder' ), fn() => $this->attention(), '', 'pr-dash-attention' );
		Ui::panel( __( 'Recent activity', 'polite-reminder' ), fn() => $this->activity(), '', 'pr-dash-activity' );
		echo '</div>';

		Ui::panel( __( 'Invoiced and paid', 'polite-reminder' ), fn() => $this->year(), '', 'pr-dash-line' );

		echo '</div>';
	}

	/* ---------------------------------------------------------------------
	 * The figures
	 * ------------------------------------------------------------------ */

	/**
	 * What is overdue; what falls due within the payment terms set in
	 * Settings; what estimates are waiting on a reply; what came in this
	 * month, against last month.
	 */
	private function figures(): void {
		Ui::stats( $this->stats() );
	}

	/**
	 * A small version of this screen, for the site's own dashboard: the four
	 * figures, the three most overdue invoices, and the way here.
	 */
	public function widget(): void {
		if ( ! $this->documents->any() ) {
			printf(
				'<p><a class="button button-primary" href="%1$s">%2$s</a></p>',
				esc_url( Kind::of( DocumentType::INVOICE )->url( [ 'action' => 'new' ] ) ),
				esc_html__( 'Create your first invoice', 'polite-reminder' )
			);

			return;
		}

		Ui::stats( $this->stats() );

		$late = $this->documents->most_overdue( 3 );

		if ( [] !== $late ) {
			$names = ( new ClientRepository() )->names_for(
				array_values( array_filter( array_map( static fn( array $row ): int => (int) $row['document']->client_id, $late ) ) )
			);

			printf( '<h3 class="pr-widget-heading">%s</h3>', esc_html__( 'Most overdue', 'polite-reminder' ) );
			echo '<ul class="pr-chase">';

			foreach ( $late as [ 'document' => $document, 'days' => $days ] ) {
				$this->chase_row( $document, $days, (string) ( $names[ $document->client_id ] ?? '' ) );
			}

			echo '</ul>';
		}

		printf(
			'<p class="pr-widget-foot"><a href="%1$s">%2$s</a></p>',
			esc_url( add_query_arg( 'page', Menu::SLUG, admin_url( 'admin.php' ) ) ),
			esc_html__( 'Open the Polite Reminder dashboard', 'polite-reminder' )
		);
	}

	/** @var array<string, int>|null */
	private ?array $ledger_cache = null;

	/** The ledger once a page, not once a panel. */
	private function ledger(): array {
		return $this->ledger_cache ??= $this->documents->ledger( '' );
	}

	/**
	 * @return array<int, array<string, mixed>>
	 */
	private function stats(): array {
		$ledger  = $this->ledger();
		$today   = (string) wp_date( 'Y-m-d' );
		$month   = (string) wp_date( 'Y-m-01' );
		$before  = Dates::shift( $month, '-1 month' );
		[ $now, $then ] = $this->documents->received_between( [ [ $month, Dates::shift( $today, '+1 day' ) ], [ $before, $month ] ] );
		$terms   = max( 1, Settings::payment_terms() );
		$soon    = $this->documents->due_within( $terms );
		$overdue = (int) $ledger['overdue'];
		$waiting = $this->documents->awaiting_reply();

		return [
			[
				'label' => __( 'Overdue', 'polite-reminder' ),
				'value' => self::money( $overdue ),
				'tone'  => $overdue > 0 ? 'overdue' : 'quiet',
				// Invoices only, as the figure counts: the list would otherwise add an add-on's kinds of bill.
				'href'  => add_query_arg( 'type', DocumentType::INVOICE, self::list_url( Menu::SLUG . '-invoices', 'overdue' ) ),
			],
			[
				'label' => sprintf(
					/* translators: %s: a number of days, the payment terms from Settings. */
					_n( 'Due in the next %s day', 'Due in the next %s days', $terms, 'polite-reminder' ),
					number_format_i18n( $terms )
				),
				'value' => self::money( $soon ),
				'tone'  => $soon > 0 ? 'owed' : 'quiet',
				'href'  => add_query_arg( [ 'due_within' => $terms, 'type' => DocumentType::INVOICE ], self::list_url( Menu::SLUG . '-invoices', '' ) ),
			],
			[
				'label' => __( 'Awaiting reply', 'polite-reminder' ),
				'value' => self::money( $waiting['value'] ),
				'note'  => sprintf(
					'%1$s %2$s',
					number_format_i18n( $waiting['count'] ),
					1 === $waiting['count'] ? Words::lower() : Words::lower_plural()
				),
				'tone'  => $waiting['count'] > 0 ? 'waiting' : 'quiet',
				'href'  => self::list_url( Menu::SLUG . '-estimates', DocumentStatus::PENDING ),
			],
			[
				'label' => __( 'Paid this month', 'polite-reminder' ),
				'value' => self::money( $now ),
				/* translators: %s: an amount. */
				'note'  => sprintf( __( '%s last month', 'polite-reminder' ), self::money( $then ) ),
				'tone'  => $now > 0 ? 'good' : 'quiet',
				'href'  => add_query_arg( 'paid_month', (string) wp_date( 'Ym' ), self::list_url( Menu::SLUG . '-invoices', '' ) ),
			],
		];
	}

	/* ---------------------------------------------------------------------
	 * Needs attention
	 * ------------------------------------------------------------------ */

	/**
	 * The jobs, in one list: the invoices somebody would ring about, longest
	 * overdue first, then the documents that have stopped moving. Anything at
	 * zero is left out, and an empty list says so rather than showing
	 * headings with nothing under them.
	 */
	private function attention(): void {
		$late   = $this->documents->most_overdue( self::OVERDUE_SHOWN );
		$lines  = $this->stalled();
		$failed = \PoliteReminder\Admin\FailedMail::unseen();

		if ( [] === $late && [] === $lines && [] === $failed ) {
			Ui::empty_state( __( 'Nothing needs you right now.', 'polite-reminder' ), 'owl-happy.svg' );

			return;
		}

		// First: a client who was never told is the most pressing thing here.
		if ( [] !== $failed ) {
			$this->failed_mail( $failed );
		}

		if ( [] !== $late ) {
			$names = ( new ClientRepository() )->names_for(
				array_values( array_filter( array_map( static fn( array $row ): int => (int) $row['document']->client_id, $late ) ) )
			);

			echo '<ul class="pr-chase pr-chase-acts">';

			foreach ( $late as [ 'document' => $document, 'days' => $days ] ) {
				$this->chase_row( $document, $days, (string) ( $names[ $document->client_id ] ?? '' ), true );
			}

			echo '</ul>';
		}

		if ( [] !== $lines ) {
			echo '<ul class="pr-todo">';

			foreach ( $lines as $line ) {
				printf(
					'<li class="pr-todo-row pr-todo-%1$s"><a class="pr-todo-what" href="%2$s">%3$s</a><span class="pr-todo-worth">%4$s</span></li>',
					esc_attr( $line['tone'] ),
					esc_url( $line['href'] ),
					esc_html( $line['text'] ),
					esc_html( $line['value'] )
				);
			}

			echo '</ul>';
		}

		$overdue = (int) $this->ledger()['overdue'];

		if ( $overdue > 0 ) {
			printf(
				'<p class="pr-dash-more"><a href="%1$s">%2$s</a></p>',
				esc_url( self::list_url( Menu::SLUG . '-invoices', 'overdue' ) ),
				esc_html__( 'All overdue invoices', 'polite-reminder' )
			);
		}
	}

	/**
	 * The documents that have stopped moving: invoices not sent, estimates
	 * accepted and not invoiced, estimates about to run out, estimates not
	 * sent. Not the ones that already expired — those are over, and a count
	 * of them was the largest number in the old list and the least useful.
	 *
	 * @return array<int, array{text: string, value: string, tone: string, href: string}>
	 */
	private function stalled(): array {
		$found = $this->documents->attention();

		$lines = [
			/* translators: %s: how many, with the noun, e.g. "3 invoices". */
			'unsent_invoices'  => [ __( '%s not sent', 'polite-reminder' ), 'late', add_query_arg( 'type', DocumentType::INVOICE, self::list_url( Menu::SLUG . '-invoices', 'draft' ) ) ],
			/* translators: %s: how many, with the noun, e.g. "3 estimates". */
			'unbilled'         => [ __( '%s accepted, not yet invoiced', 'polite-reminder' ), 'late', self::list_url( Menu::SLUG . '-estimates', 'accepted' ) ],
			/* translators: %s: how many, with the noun, e.g. "3 estimates". */
			'expiring'         => [ __( '%s expiring within 7 days', 'polite-reminder' ), 'owed', add_query_arg( 'due_within', Document::EXPIRING_DAYS, self::list_url( Menu::SLUG . '-estimates', '' ) ) ],
			/* translators: %s: how many, with the noun, e.g. "3 estimates". */
			'unsent_estimates' => [ __( '%s not sent', 'polite-reminder' ), 'quiet', self::list_url( Menu::SLUG . '-estimates', 'draft' ) ],
		];

		$rows = [];

		foreach ( $lines as $key => [ $text, $tone, $href ] ) {
			$count = (int) ( $found[ $key ]['count'] ?? 0 );

			if ( $count < 1 ) {
				continue;
			}

			$noun = 'unsent_invoices' === $key
				? Words::in_sentence( 1 === $count ? Words::invoice() : DocumentType::plural( DocumentType::INVOICE ) )
				: ( 1 === $count ? Words::lower() : Words::lower_plural() );

			$rows[] = [
				'text'  => sprintf( $text, number_format_i18n( $count ) . ' ' . $noun ),
				'value' => self::money( (int) ( $found[ $key ]['value'] ?? 0 ) ),
				'tone'  => $tone,
				'href'  => $href,
			];
		}

		return $rows;
	}

	/**
	 * One overdue invoice: which, who, how late, how much. The client is the
	 * point of the row — ringing somebody about it needs to know who.
	 */
	private function chase_row( Document $document, int $days, string $client, bool $act = false ): void {
		printf(
			'<li class="pr-chase-row">'
			. '<span class="pr-chase-what"><a href="%1$s">%2$s</a>%3$s</span>'
			. '<span class="pr-chase-when"><span class="pr-overdue">%4$s</span>',
			esc_url( self::edit_url( $document ) ),
			esc_html( $document->display_number() ),
			'' === $client
				? ''
				: sprintf(
					'<a class="pr-chase-who" href="%1$s">%2$s</a>',
					esc_url( add_query_arg( [ 'page' => Menu::SLUG . '-clients', 'client' => (int) $document->client_id ], admin_url( 'admin.php' ) ) ),
					esc_html( $client )
				),
			esc_html(
				/* translators: %s: a number of days. */
				sprintf( _n( '%s day late', '%s days late', $days, 'polite-reminder' ), number_format_i18n( $days ) )
			)
		);

		if ( $act ) {
			self::remind_link( $document );
		}

		printf( '</span><span class="pr-chase-money">%s</span></li>', esc_html( self::money( $document->balance() ) ) );
	}

	/**
	 * Automatic emails that could not be sent: a row each, as the overdue
	 * ones are, with Dismiss. More than a few is one line pointing at the
	 * email test, since the site's mail is then the likelier trouble.
	 *
	 * @param array<int, array{ids: int[], document_id: int, kind: string, number: string, client_id: int, client_name: string}> $failed
	 */
	private function failed_mail( array $failed ): void {
		if ( count( $failed ) > \PoliteReminder\Admin\FailedMail::ROWS ) {
			$count = count( $failed );

			printf(
				'<ul class="pr-todo"><li class="pr-todo-row pr-todo-late"><a class="pr-todo-what" href="%1$s">%2$s</a><span class="pr-todo-worth"><a class="pr-chase-act" href="%3$s">%4$s</a></span></li></ul>',
				esc_url( add_query_arg( [ 'page' => Menu::SLUG . '-settings', 'section' => 'notifications' ], admin_url( 'admin.php' ) ) . '#pr-notify-test' ),
				/* translators: %s: a number of emails. */
				esc_html( sprintf( _n( '%s email could not be sent', '%s emails could not be sent', $count, 'polite-reminder' ), number_format_i18n( $count ) ) ),
				esc_url( \PoliteReminder\Admin\FailedMail::dismiss_url( [], max( array_merge( ...array_column( $failed, 'ids' ) ) ) ) ),
				esc_html__( 'Dismiss', 'polite-reminder' )
			);

			return;
		}

		echo '<ul class="pr-chase pr-chase-acts">';

		foreach ( $failed as $email ) {
			$document = $this->documents->find( $email['document_id'] );
			$number   = $document instanceof Document ? $document->display_number() : $email['number'];

			printf(
				'<li class="pr-chase-row">'
				. '<span class="pr-chase-what">%1$s%2$s</span>'
				. '<span class="pr-chase-when"><span class="pr-overdue">%3$s</span><a class="pr-chase-act" href="%4$s">%5$s</a></span>'
				. '<span class="pr-chase-money">%6$s</span></li>',
				$document instanceof Document ? sprintf( '<a href="%1$s">%2$s</a>', esc_url( self::edit_url( $document ) ), esc_html( $number ) ) : esc_html( $number ),
				'' === $email['client_name'] || $email['client_id'] <= 0
					? ''
					: sprintf(
						'<a class="pr-chase-who" href="%1$s">%2$s</a>',
						esc_url( add_query_arg( [ 'page' => Menu::SLUG . '-clients', 'client' => $email['client_id'] ], admin_url( 'admin.php' ) ) ),
						esc_html( $email['client_name'] )
					),
				/* translators: %s: the name of an email, such as "Invoice Available". */
				esc_html( sprintf( __( '%s not sent', 'polite-reminder' ), SentLog::kind_label( $email['kind'] ) ) ),
				esc_url( \PoliteReminder\Admin\FailedMail::dismiss_url( $email['ids'] ) ),
				esc_html__( 'Dismiss', 'polite-reminder' ),
				$document instanceof Document ? esc_html( ( new Money( $document->is_issued() && DocumentType::is_bill( $document->type ) ? $document->balance() : $document->gross_total, (string) $document->currency ) )->format() ) : ''
			);
		}

		echo '</ul>';
	}

	/**
	 * Send reminder on an overdue row (D23): the invoice list's own action,
	 * the same confirmation naming who it goes to, and back here after.
	 * Nothing when the reminder is switched off or nobody would receive it.
	 */
	private static function remind_link( Document $document ): void {
		if ( ! isset( Notifications::for_sending( $document->type )['invoice_reminder'] ) ) {
			return;
		}

		$to = Notifier::client_recipients( $document, 'invoice_reminder' );

		if ( [] === $to ) {
			return;
		}

		$kind = Kind::of( $document->type );

		printf(
			'<a class="pr-chase-act" href="%1$s" onclick="return confirm(%2$s)">%3$s</a>',
			esc_url(
				wp_nonce_url(
					add_query_arg( [ 'page' => $kind->page, 'action' => 'remind', $kind->param => (int) $document->id, 'from' => 'dashboard' ], admin_url( 'admin.php' ) ),
					Documents::row_nonce( 'remind', (int) $document->id )
				)
			),
			esc_attr(
				(string) wp_json_encode(
					sprintf(
						/* translators: 1: a document number, 2: a list of email addresses. */
						__( 'Send a payment reminder for %1$s to %2$s?', 'polite-reminder' ),
						$document->display_number(),
						implode( ', ', $to )
					)
				)
			),
			esc_html__( 'Send reminder', 'polite-reminder' )
		);
	}

	/* ---------------------------------------------------------------------
	 * Recent activity
	 * ------------------------------------------------------------------ */

	/**
	 * What clients did and what money arrived, newest first: an estimate
	 * accepted or declined, a document opened, a question asked, a payment
	 * recorded. The things somebody would otherwise find out by opening each
	 * document in turn.
	 */
	private function activity(): void {
		$items = [];

		/*
		 * Payments from the payments themselves, so a payment recorded without
		 * a history entry (an import, say) is still news.
		 */
		foreach ( ( new PaymentRepository() )->recent( self::ACTIVITY_SHOWN ) as $row ) {
			$payment = $row['payment'];

			$items[] = [
				'at'       => (string) $payment->paid_on,
				'text'     => (int) $payment->amount < 0
					/* translators: %s: an amount. */
					? sprintf( __( '%s refunded.', 'polite-reminder' ), self::money( -(int) $payment->amount ) )
					: sprintf(
						/* translators: 1: an amount; 2: how it was paid, such as "bank transfer". */
						__( '%1$s received by %2$s.', 'polite-reminder' ),
						self::money( (int) $payment->amount ),
						Payment::method_in_sentence( $payment->method )
					),
				'tone'     => (int) $payment->amount < 0 ? 'no' : 'paid',
				'document' => (int) $row['document_id'],
			];
		}

		/**
		 * Filters the kinds of History entry the dashboard's recent activity
		 * shows besides payments: what the client did. An add-on that writes
		 * entries for the client's own doings names them here.
		 *
		 * @param string[] $types Event types.
		 */
		$types = array_map( 'strval', (array) apply_filters( 'polite_reminder_dashboard_activity_types', [ Event::TYPE_CLIENT, Event::TYPE_VIEW ] ) );

		foreach ( ( new EventStore() )->recent_on_documents( $types, self::ACTIVITY_SHOWN * 2 ) as $event ) {
			/**
			 * Filters whether one entry is shown in the recent activity.
			 *
			 * @param bool  $shown Whether it is.
			 * @param Event $event The entry.
			 */
			if ( ! apply_filters( 'polite_reminder_dashboard_activity_shown', true, $event ) ) {
				continue;
			}

			[ $text, $tone ] = self::said( $event );

			$items[] = [
				'at'       => (string) $event->created_at,
				'text'     => $text,
				'tone'     => $tone,
				'document' => $event->subject_id,
			];
		}

		usort( $items, static fn( array $a, array $b ): int => strcmp( $b['at'], $a['at'] ) );

		$rows = [];

		$found = $this->documents->find_many( array_column( $items, 'document' ) );

		foreach ( $items as $item ) {
			$document = $found[ (int) $item['document'] ] ?? null;

			if ( null !== $document ) {
				$rows[] = [ $item, $document ];
			}

			if ( count( $rows ) >= self::ACTIVITY_SHOWN ) {
				break;
			}
		}

		if ( [] === $rows ) {
			Ui::empty_state( __( 'Nothing yet.', 'polite-reminder' ) );

			return;
		}

		$names = ( new ClientRepository() )->names_for(
			array_values( array_filter( array_map( static fn( array $row ): int => (int) $row[1]->client_id, $rows ) ) )
		);

		echo '<ul class="pr-activity">';

		foreach ( $rows as [ $item, $document ] ) {
			$client = (string) ( $names[ $document->client_id ] ?? '' );

			printf(
				'<li class="pr-activity-row pr-activity-%1$s"><span class="pr-activity-dot" aria-hidden="true"></span>'
				. '<span class="pr-activity-text">%2$s<span class="pr-activity-about"><a href="%3$s">%4$s</a>%5$s · %6$s</span></span></li>',
				esc_attr( $item['tone'] ),
				esc_html( $item['text'] ),
				esc_url( self::edit_url( $document ) ),
				esc_html( $document->display_number() ),
				'' === $client ? '' : ' · ' . esc_html( $client ),
				esc_html( self::when( $item['at'] ) )
			);
		}

		echo '</ul>';
	}

	/**
	 * What an entry says, and the colour of its dot. The history's own
	 * sentence, except for a first view, whose sentence names an IP address.
	 *
	 * @return array{0: string, 1: string}
	 */
	private static function said( Event $event ): array {
		$body = trim( (string) $event->body );

		return match ( $event->type ) {
			Event::TYPE_VIEW    => [ __( 'Opened for the first time.', 'polite-reminder' ), 'seen' ],
			// Both sentences the repository writes for a decline: with the client's name, and without.
			Event::TYPE_CLIENT  => [ $body, str_starts_with( $body, __( 'Declined', 'polite-reminder' ) ) || str_starts_with( $body, __( 'The client declined it.', 'polite-reminder' ) ) ? 'no' : 'yes' ],
			default             => [ $body, 'said' ],
		};
	}

	/* ---------------------------------------------------------------------
	 * The charts and the totals
	 * ------------------------------------------------------------------ */

	/**
	 * A kind of document by status, as a ring with the counts underneath,
	 * each linked to the list filtered to it.
	 */
	private function shares( string $type ): void {
		$kind  = Kind::of( $type );
		$found = $this->documents->status_shares( $type, $kind->list_types() );
		$order = DocumentType::ESTIMATE === $type
			? [
				DocumentStatus::DRAFT    => 'quiet',
				DocumentStatus::PENDING  => 'fine',
				DocumentStatus::ACCEPTED => 'paid',
				DocumentStatus::DECLINED => 'worst',
				DocumentStatus::EXPIRED  => 'late',
			]
			: [
				DocumentStatus::DRAFT     => 'quiet',
				DocumentStatus::PENDING   => 'fine',
				DocumentStatus::PART_PAID => 'owed',
				DocumentStatus::OVERDUE   => 'worst',
				DocumentStatus::PAID      => 'paid',
			];

		$slices = [];
		$count  = 0;

		foreach ( $order as $status => $tone ) {
			$value  = (int) ( $found[ $status ] ?? 0 );
			$count += $value;

			$slices[] = [
				'label' => DocumentStatus::label( $status ),
				'value' => $value,
				'tone'  => $tone,
				'text'  => number_format_i18n( $value ),
				'href'  => self::list_url( $kind->page, $status ),
			];
		}

		echo wp_kses( Chart::ring( $slices, number_format_i18n( $count ), $kind->lower_plural() ), Html::allowed() );
	}

	/**
	 * Everything invoiced and everything paid since the first invoice, as
	 * running totals. Both lines only climb; the shaded gap between them is
	 * what was owed at each point, so its last width is the Outstanding
	 * figure in Totals, and a gap that widens is money arriving slower than
	 * it is billed.
	 */
	private function year(): void {
		$rows     = [];
		$invoiced = 0;
		$paid     = 0;

		foreach ( $this->documents->money_over_time( '' ) as $row ) {
			$invoiced += (int) $row['invoiced'];
			$paid     += (int) $row['received'];

			// Months and quarters are keyed Y-m; their labels gain the year, since this spans several.
			$label = 1 === preg_match( '/^([0-9]{4})-([0-9]{2})$/', (string) $row['key'], $m )
				? Dates::say( 'M Y', $m[1] . '-' . $m[2] . '-01' )
				: (string) $row['label'];

			$rows[] = [
				'key'      => (string) $row['key'],
				'label'    => $label,
				'invoiced' => $invoiced,
				'received' => $paid,
				'tip'      => sprintf(
					/* translators: 1: a month; 2: invoiced to date; 3: paid to date; 4: the difference. */
					__( '%1$s — invoiced %2$s, paid %3$s, owed %4$s', 'polite-reminder' ),
					$label,
					self::money( $invoiced ),
					self::money( $paid ),
					self::money( max( 0, $invoiced - $paid ) )
				),
			];
		}

		$chart = Chart::lines(
			$rows,
			static fn( int $minor ): string => self::money( $minor ),
			__( 'Invoiced', 'polite-reminder' ),
			__( 'Paid', 'polite-reminder' ),
			1200,
			300,
			__( 'Owed', 'polite-reminder' )
		);

		echo wp_kses( $chart, Html::allowed() );
	}

	/**
	 * What is outstanding, and what was paid over the usual periods, each
	 * linked to the invoices behind it. Paid is counted by the day the money
	 * arrived; the week starts on the site's first day of the week.
	 */
	private function totals(): void {
		$today = (string) wp_date( 'Y-m-d' );
		$day   = static fn( string $date, string $shift ): string => (string) gmdate( 'Y-m-d', (int) strtotime( $date . ' ' . $shift ) );
		$back  = ( (int) wp_date( 'w' ) - (int) get_option( 'start_of_week', 1 ) + 7 ) % 7;
		$week  = $day( $today, '-' . $back . ' days' );
		$month = (string) wp_date( 'Y-m-01' );
		$year  = (string) wp_date( 'Y-01-01' );
		$page  = Menu::SLUG . '-invoices';

		$periods = [
			[ __( 'Paid this week', 'polite-reminder' ), $week, $today ],
			[ __( 'Paid last week', 'polite-reminder' ), $day( $week, '-7 days' ), $day( $week, '-1 day' ) ],
			[ __( 'Paid month to date', 'polite-reminder' ), $month, $today ],
			[ __( 'Paid last month', 'polite-reminder' ), $day( $month, '-1 month' ), $day( $month, '-1 day' ) ],
			[ __( 'Paid year to date', 'polite-reminder' ), $year, $today ],
			[ __( 'Paid last year', 'polite-reminder' ), $day( $year, '-1 year' ), $day( $year, '-1 day' ) ],
		];

		echo '<table class="pr-totals"><tbody>';

		printf(
			'<tr><th scope="row"><a href="%1$s">%2$s</a></th><td>%3$s</td></tr>',
			esc_url( add_query_arg( [ 'unpaid' => 1, 'type' => DocumentType::INVOICE ], self::list_url( $page, '' ) ) ),
			esc_html__( 'Outstanding', 'polite-reminder' ),
			esc_html( self::money( (int) $this->ledger()['outstanding'] ) )
		);

		$received = $this->documents->received_between(
			array_map( static fn( array $p ): array => [ $p[1], $day( $p[2], '+1 day' ) ], $periods )
		);

		foreach ( $periods as $i => [ $label, $from, $to ] ) {
			printf(
				'<tr><th scope="row"><a href="%1$s">%2$s</a></th><td>%3$s</td></tr>',
				esc_url( add_query_arg( [ 'paid_from' => $from, 'paid_to' => $to ], self::list_url( $page, '' ) ) ),
				esc_html( $label ),
				esc_html( self::money( (int) $received[ $i ] ) )
			);
		}

		echo '</tbody></table>';
	}

	/* ---------------------------------------------------------------------
	 * Small things
	 * ------------------------------------------------------------------ */

	/**
	 * Nothing here yet, and what to do about it.
	 */
	private function first_run(): void {
		Ui::panel(
			__( 'No data yet', 'polite-reminder' ),
			static function (): void {
				printf(
					'<p class="pr-first-owl"><img src="%s" alt="" width="120" height="120" /></p>',
					esc_url( plugins_url( 'assets/owl-asleep.svg', \PoliteReminder\PLUGIN_FILE ) )
				);

				printf(
					'<p><a class="button button-primary" href="%1$s">%2$s</a> <a class="button" href="%3$s">%4$s</a></p>',
					esc_url( Kind::of( DocumentType::INVOICE )->url( [ 'action' => 'new' ] ) ),
					esc_html__( 'Create your first invoice', 'polite-reminder' ),
					esc_url( \PoliteReminder\Admin\Screen\Settings::start_url() ),
					esc_html__( 'Getting started', 'polite-reminder' )
				);
			},
			'pr-first-run'
		);
	}

	private static function edit_url( Document $document ): string {
		$kind = Kind::of( $document->type );

		return $kind->url( [ 'action' => 'edit', $kind->param => (int) $document->id ] );
	}

	private static function list_url( string $page, string $status ): string {
		return add_query_arg( array_filter( [ 'page' => $page, 'status' => $status ] ), admin_url( 'admin.php' ) );
	}

	/**
	 * A date said the way somebody would say it out loud.
	 */
	private static function when( string $date ): string {
		if ( '' === $date ) {
			return '';
		}

		// Day against day, both in the site's own calendar: a local timestamp read as UTC and shifted back was a day out either side of midnight.
		$today = (int) strtotime( (string) wp_date( 'Y-m-d' ) );
		$days  = (int) floor( ( $today - (int) strtotime( substr( $date, 0, 10 ) ) ) / DAY_IN_SECONDS );

		return match ( true ) {
			$days <= 0 => __( 'Today', 'polite-reminder' ),
			1 === $days => __( 'Yesterday', 'polite-reminder' ),
			$days < 7   => sprintf(
				/* translators: %s: a number of days. */
				_n( '%s day ago', '%s days ago', $days, 'polite-reminder' ),
				number_format_i18n( $days )
			),
			// The date as written: through a timestamp it could land on the day before, west of Greenwich.
			default     => (string) mysql2date( 'j M', substr( $date, 0, 10 ) ),
		};
	}

	private static function money( int $minor ): string {
		return ( new Money( $minor, Settings::currency() ) )->format();
	}
}
