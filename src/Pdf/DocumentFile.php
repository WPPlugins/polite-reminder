<?php
/**
 * A document, as a file.
 *
 * @package PoliteReminder
 */

declare( strict_types=1 );

namespace PoliteReminder\Pdf;

use PoliteReminder\Domain\Document;
use PoliteReminder\Front\View\DocumentPage;
use PoliteReminder\Repository\ClientRepository;
use PoliteReminder\Repository\DocumentRepository;
use PoliteReminder\Support\Settings;
use PoliteReminder\Support\Shown;

defined( 'ABSPATH' ) || exit;

/**
 * Renders a stored document to PDF bytes, and names the result.
 *
 * The one place anything else in the plugin asks for a PDF: the client's page,
 * the editing screen, and the email that will carry one all come through here,
 * so all three get the same file. An attachment that differs from the download
 * that differs from the print is three documents with one number on them.
 */
final class DocumentFile {

	public function __construct(
		private readonly Renderer $renderer = new DompdfRenderer(),
		private readonly FileCache $cache = new FileCache(),
	) {}

	/**
	 * Whether a PDF can be produced on this server at all.
	 */
	public function available(): bool {
		return $this->renderer->available();
	}

	/**
	 * @throws RenderFailed When the document cannot be rendered.
	 */
	public function bytes( Document $document ): string {
		return $this->made( $document )[0];
	}

	/**
	 * The PDF as a file on disk, which is what a mailer attaches.
	 *
	 * The kept copy, where there is one: it was made or read a moment ago and
	 * nothing is written twice. Where the cache cannot be written, a
	 * temporary file, named .pdf so the mailer says what it is, and deleted
	 * when the request ends — after every message that carries it has gone.
	 *
	 * @throws RenderFailed When the document cannot be rendered, or no file can be written.
	 */
	public function path( Document $document ): string {
		[ $pdf, $key ] = $this->made( $document );

		$kept = $this->cache->file( (int) $document->id, $key );

		if ( null !== $kept ) {
			return $kept;
		}

		$made = (string) wp_tempnam( 'document' );
		$file = $made . '.pdf';

		if ( '' === $made || false === file_put_contents( $file, $pdf ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- a temporary file for the mailer.
			wp_delete_file( $made );

			throw new RenderFailed( 'The PDF could not be written to a temporary file.' );
		}

		wp_delete_file( $made );
		add_action(
			'shutdown',
			static function () use ( $file ): void {
				wp_delete_file( $file );
			}
		);

		return $file;
	}

	/**
	 * The PDF and the key it is kept under.
	 *
	 * @return array{0: string, 1: string}
	 * @throws RenderFailed When the document cannot be rendered.
	 */
	private function made( Document $document ): array {
		$documents = new DocumentRepository();
		$client    = ( new ClientRepository() )->find( $document->client_id );

		$shown = Shown::document( $document );

		$page = new DocumentPage();
		$html = $page->printed(
			$shown,
			$client,
			Shown::lines( $shown, $documents->lines( (int) $document->id ) )
		);
		$css  = $page->print_css();

		$foot = $this->foot( $document );
		$key  = FileCache::key( $css . $html, $foot );
		$id   = (int) $document->id;

		$pdf = $this->cache->get( $id, $key );

		if ( null === $pdf ) {
			$pdf = $this->renderer->render( $html, $foot, $css );
			$this->cache->put( $id, $key, $pdf );
		}

		return [ $pdf, $key ];
	}

	/**
	 * The line printed at the bottom of every sheet.
	 *
	 * Which document this is, and which sheet of it. A PDF is the copy that
	 * gets printed, split up and handed round a meeting, and page three of a
	 * quotation with nothing on it saying so is page three of anything.
	 *
	 * The bar divides what goes at the left margin from what goes at the right;
	 * the two braces are filled in by the renderer, which is the only thing
	 * that knows how many sheets the document came to.
	 */
	private function foot( Document $document ): string {
		return sprintf(
			'%1$s %2$s — %3$s | %4$s',
			DocumentPage::noun( $document ),
			$document->display_number(),
			Settings::business_name(),
			/* translators: 1: this sheet's number, 2: how many sheets there are. */
			sprintf( __( '%1$s of %2$s', 'polite-reminder' ), '{page}', '{pages}' )
		);
	}

	/**
	 * What the file is called once it is in somebody's downloads.
	 *
	 * The number first, because that is what it will be searched for, then
	 * the subject, which says what the job was (the owner's call, 26 Nov
	 * 2026; it was the business name). Nothing in it that a filesystem
	 * argues with.
	 */
	public function filename( Document $document ): string {
		$parts = [
			$document->display_number(),
			$document->subject,
		];

		$name = '';

		foreach ( $parts as $part ) {
			$part = sanitize_file_name( (string) $part );
			$part = trim( (string) preg_replace( '/[^A-Za-z0-9]+/', '-', $part ), '-' );

			if ( '' !== $part ) {
				$name .= ( '' === $name ? '' : '-' ) . $part;
			}
		}

		if ( '' === $name ) {
			$name = 'document';
		}

		return mb_substr( $name, 0, 120 ) . '.pdf';
	}
}
