<?php
/**
 * A document as somebody reads it, rather than as it is stored.
 *
 * @package PoliteReminder
 */

declare( strict_types=1 );

namespace PoliteReminder\Support;

use PoliteReminder\Domain\Document;
use PoliteReminder\Domain\DocumentLine;

defined( 'ABSPATH' ) || exit;

/**
 * What is stored is what the editor shows and saves. Everywhere else a
 * document is read — its page and PDF, its emails, the lists — asks here
 * first, so an add-on that words a document differently from how it is
 * kept can say so once.
 */
final class Shown {

	public static function document( Document $document ): Document {
		/**
		 * Filters a document as it is read outside the editor.
		 *
		 * @param Document $document The document as stored.
		 */
		$shown = apply_filters( 'polite_reminder_document_shown', $document );

		return $shown instanceof Document ? $shown : $document;
	}

	/**
	 * @param DocumentLine[] $lines
	 * @return DocumentLine[]
	 */
	public static function lines( Document $document, array $lines ): array {
		/**
		 * Filters a document's lines as they are read outside the editor.
		 *
		 * @param DocumentLine[] $lines    The lines as stored.
		 * @param Document       $document The document they are on.
		 */
		$shown = apply_filters( 'polite_reminder_document_lines_shown', $lines, $document );

		return is_array( $shown ) ? array_values( array_filter( $shown, static fn( $line ): bool => $line instanceof DocumentLine ) ) : $lines;
	}
}
