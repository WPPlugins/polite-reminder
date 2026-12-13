<?php
/**
 * One email, described rather than written out.
 *
 * Every message this plugin sends is the same shape: who it is to, a subject,
 * a line or two of plain sentences, usually one thing to click, and the
 * business's details underneath. Describing that rather than building HTML at
 * each call site means the layout is decided once — which matters more in
 * email than anywhere else, because there is no stylesheet to fix it later and
 * no way to tell what it looked like when it arrived.
 *
 * @package PoliteReminder
 */

declare( strict_types=1 );

namespace PoliteReminder\Mail;

defined( 'ABSPATH' ) || exit;

final class Letter {

	/**
	 * @param string[]                  $to          Addresses, or "Name <address>".
	 * @param string[]                  $paragraphs  Plain sentences. Escaped on the way out.
	 * @param array{label: string, url: string}|null $action One thing to click.
	 * @param array<string, string>     $facts       Small print above the footer: label => value.
	 * @param string[]                  $attachments Absolute paths.
	 */
	public function __construct(
		public readonly array $to,
		public readonly string $subject,
		public readonly string $heading,
		public readonly array $paragraphs,
		public readonly ?array $action = null,
		public readonly array $facts = [],
		public readonly array $attachments = [],
		public readonly string $footnote = '',

		/*
		 * A body the business wrote, which replaces the heading, paragraphs,
		 * button and facts above rather than joining them. Those describe a
		 * letter this plugin composes; this is one somebody composed
		 * themselves, and putting our furniture around their words would be
		 * second-guessing the thing they were given a field to decide.
		 */
		public readonly ?string $body_html = null,

		/** The plain-text counterpart, authored rather than derived. */
		public readonly ?string $body_text = null,

		/*
		 * What it is and what it is about, for the record of what was sent
		 * (`SentLog`): a notification's key ("invoice_reminder") or another
		 * kind of email an add-on sends, and the document and client.
		 */
		public readonly string $kind = '',
		public readonly int $document_id = 0,
		public readonly int $client_id = 0,
	) {}

	/**
	 * A copy with some fields changed, every other carried over.
	 *
	 * @param array<string, mixed> $changes
	 */
	public function with( array $changes ): self {
		return new self( ...array_merge( get_object_vars( $this ), $changes ) );
	}

	/**
	 * The same message as text, for the part of the world that reads it that
	 * way — and for spam filters, which treat an HTML-only message as a small
	 * mark against it.
	 */
	public function as_text(): string {
		if ( null !== $this->body_text ) {
			/*
			 * An empty shortcode leaves its blank lines behind — a template
			 * writes [note] on a line of its own, most sends carry no note,
			 * and the gap where it was reads as a hole. The HTML path strips
			 * empty paragraphs for the same reason.
			 */
			$text = (string) preg_replace( "/\n{3,}/", "\n\n", trim( $this->body_text ) );

			return $text . "\n";
		}

		if ( null !== $this->body_html ) {
			return Templates::to_text( $this->body_html ) . "\n";
		}

		$out = [ $this->heading, '' ];

		foreach ( $this->paragraphs as $paragraph ) {
			$out[] = wp_strip_all_tags( $paragraph );
			$out[] = '';
		}

		if ( null !== $this->action ) {
			$out[] = $this->action['label'] . ': ' . $this->action['url'];
			$out[] = '';
		}

		foreach ( $this->facts as $label => $value ) {
			$out[] = $label . ': ' . wp_strip_all_tags( $value );
		}

		if ( '' !== $this->footnote ) {
			$out[] = '';
			$out[] = wp_strip_all_tags( $this->footnote );
		}

		return trim( implode( "\n", $out ) ) . "\n";
	}
}
