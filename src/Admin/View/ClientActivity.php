<?php
/**
 * A client's history.
 *
 * @package PoliteReminder
 */

declare( strict_types=1 );

namespace PoliteReminder\Admin\View;

use PoliteReminder\Domain\Client;
use PoliteReminder\Domain\Event;
use PoliteReminder\Repository\EventStore;
use PoliteReminder\Support\Dates;

defined( 'ABSPATH' ) || exit;

/**
 * The History panel, as a document's editor draws it: a note to add, saved
 * with the page, and everything that has happened to the client under it,
 * newest first. Nothing here can be edited or removed: a record of what was
 * said and done is worth little if it can be revised.
 *
 * The first few show; the rest are a click away, and the view links narrow
 * what is already on the page.
 */
final class ClientActivity {

	/** How many show before "Show all". */
	private const FIRST = 12;

	public function __construct( private readonly EventStore $events = new EventStore() ) {}

	public function render( Client $client, string $typed = '' ): void {
		printf(
			'<label for="pr-new-note" class="pr-block-label">%1$s</label><textarea id="pr-new-note" name="new_note" rows="3" class="widefat">%2$s</textarea>',
			esc_html__( 'Add a note', 'polite-reminder' ),
			esc_textarea( $typed )
		);

		$events = null === $client->id ? [] : $this->events->for_subject( Event::CLIENT, (int) $client->id );

		if ( [] === $events ) {
			return;
		}

		$kind   = static fn( Event $e ): string => $e->is_note() ? Event::TYPE_NOTE : ( Event::TYPE_CREATED === $e->type ? Event::TYPE_CREATED : Event::TYPE_CHANGE );
		$counts = array_count_values( array_map( $kind, $events ) );
		$links  = [ '' => [ __( 'Everything', 'polite-reminder' ), count( $events ) ] ];

		foreach ( [ Event::TYPE_NOTE => __( 'Notes', 'polite-reminder' ), Event::TYPE_CHANGE => __( 'Edits', 'polite-reminder' ) ] as $key => $label ) {
			if ( ( $counts[ $key ] ?? 0 ) > 0 ) {
				$links[ $key ] = [ $label, (int) $counts[ $key ] ];
			}
		}

		// WordPress's own view links, narrowing what is already on the page.
		if ( count( $links ) > 1 ) {
			echo '<ul class="subsubsub pr-history-filters">';

			$last = array_key_last( $links );

			foreach ( $links as $key => [ $label, $count ] ) {
				printf(
					'<li><a href="#" class="pr-timeline-filter%1$s" data-filter="%2$s"%3$s>%4$s <span class="count">(%5$d)</span></a>%6$s</li>',
					'' === $key ? ' current' : '',
					esc_attr( $key ),
					'' === $key ? ' aria-current="true"' : '',
					esc_html( $label ),
					(int) $count,
					$key === $last ? '' : ' |'
				);
			}

			echo '</ul>';
		}

		echo '<ol class="pr-history pr-timeline">';

		foreach ( array_values( $events ) as $i => $event ) {
			$this->entry( $event, $kind( $event ), $i >= self::FIRST );
		}

		echo '</ol>';

		if ( count( $events ) > self::FIRST ) {
			printf(
				'<p class="pr-timeline-more"><button type="button" class="button button-small" data-pr-more>%s</button></p>',
				esc_html(
					sprintf(
						/* translators: %d: how many entries there are. */
						__( 'Show all %d', 'polite-reminder' ),
						count( $events )
					)
				)
			);
		}
	}

	/** One entry, as a document's history draws one. */
	private function entry( Event $event, string $kind, bool $later ): void {
		$stamp = (int) mysql2date( 'U', (string) $event->created_at, false );

		printf(
			'<li class="pr-history-entry pr-history-%1$s pr-timeline-entry" data-kind="%2$s"%3$s><div class="pr-history-meta"><span class="pr-history-type">%4$s</span> <strong>%5$s</strong> <time datetime="%6$s" title="%7$s">%8$s</time></div>',
			esc_attr( $event->type ),
			esc_attr( $kind ),
			$later ? ' data-later hidden' : '',
			esc_html(
				match ( $kind ) {
					Event::TYPE_NOTE    => __( 'Note', 'polite-reminder' ),
					Event::TYPE_CREATED => __( 'Created', 'polite-reminder' ),
					default             => __( 'Edit', 'polite-reminder' ),
				}
			),
			esc_html( $event->author() ),
			esc_attr( (string) mysql2date( 'c', (string) $event->created_at, false ) ),
			esc_attr( Dates::written_at( (string) $event->created_at ) ),
			esc_html(
				sprintf(
					/* translators: %s: a length of time, such as "3 hours". */
					__( '%s ago', 'polite-reminder' ),
					human_time_diff( $stamp, (int) current_time( 'timestamp' ) ) // phpcs:ignore WordPress.DateTime.CurrentTimeTimestamp
				)
			)
		);

		if ( $event->is_note() ) {
			printf( '<div class="pr-history-body">%s</div>', wp_kses_post( wpautop( esc_html( (string) $event->body ) ) ) );
		} elseif ( Event::TYPE_CHANGE === $kind && [] !== (array) $event->changes ) {
			echo '<ul class="pr-history-changes">';

			foreach ( (array) $event->changes as $change ) {
				printf(
					'<li><span class="pr-history-field">%s</span> <span class="pr-history-from">%s</span>'
					. ' <span class="pr-history-arrow" aria-hidden="true">&rarr;</span>'
					. ' <span class="pr-history-to">%s</span></li>',
					esc_html( (string) ( $change['label'] ?? '' ) ),
					esc_html( (string) ( $change['from'] ?? '' ) ),
					esc_html( (string) ( $change['to'] ?? '' ) )
				);
			}

			echo '</ul>';
		} elseif ( null !== $event->body && '' !== (string) $event->body ) {
			printf( '<p class="pr-history-body">%s</p>', esc_html( (string) $event->body ) );
		}

		echo '</li>';
	}
}
