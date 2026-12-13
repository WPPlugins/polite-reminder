<?php
/**
 * The files hung off a document.
 *
 * @package PoliteReminder
 */

declare( strict_types=1 );

namespace PoliteReminder\Support;

use PoliteReminder\Domain\Document;

defined( 'ABSPATH' ) || exit;

/**
 * What the media library knows about a document's attachments.
 *
 * The document stores nothing but a list of ids, so everything a reader sees —
 * the name, the size, the address, the kind of file — is read back from the
 * library at the moment it is drawn. Which means renaming a file in the media
 * library renames it on the estimate, and deleting one takes it off rather
 * than leaving a link to a 404 behind.
 */
final class Attachments {

	/**
	 * Everything that is still there, in the order it was attached.
	 *
	 * Ids that no longer resolve are dropped rather than drawn: a file deleted
	 * from the library is a file the client cannot open, and an entry pointing
	 * at nothing is worse than no entry. The list is not written back — a
	 * missing file may be a restore-from-trash away, and a draw is not the
	 * place to decide that.
	 *
	 * @param int[] $ids
	 *
	 * @return array<int, array{id: int, name: string, url: string, mime: string, kind: string, size: string}>
	 */
	public static function list( array $ids ): array {
		$files = [];

		foreach ( $ids as $id ) {
			$file = self::one( (int) $id );

			if ( null !== $file ) {
				$files[] = $file;
			}
		}

		return $files;
	}

	/**
	 * The same, for a document.
	 *
	 * @return array<int, array{id: int, name: string, url: string, mime: string, kind: string, size: string}>
	 */
	public static function for_document( Document $document ): array {
		return self::list( $document->attachments );
	}

	/**
	 * One file, or null if it is not there any more.
	 *
	 * @return array{id: int, name: string, url: string, mime: string, kind: string, size: string}|null
	 */
	public static function one( int $id ): ?array {
		if ( $id <= 0 || 'attachment' !== get_post_type( $id ) ) {
			return null;
		}

		$url = (string) wp_get_attachment_url( $id );

		if ( '' === $url ) {
			return null;
		}

		$path = get_attached_file( $id );
		$name = is_string( $path ) && '' !== $path ? basename( $path ) : basename( $url );

		/*
		 * The title, not the filename, when somebody has bothered to set one:
		 * "Rigging survey 2026" reads better on an estimate than
		 * "rigging-survey-2026-final-v3.pdf". The filename is the fallback
		 * because WordPress sets the title from it, so the two are usually the
		 * same thing anyway.
		 */
		$title = trim( (string) get_the_title( $id ) );

		return [
			'id'   => $id,
			'name' => '' !== $title ? $title : $name,
			'url'  => $url,
			'mime' => (string) get_post_mime_type( $id ),
			'kind' => self::kind( $name, (string) get_post_mime_type( $id ) ),
			'size' => self::size( $id, is_string( $path ) ? $path : '' ),
		];
	}

	/**
	 * A short badge for what kind of file it is.
	 *
	 * The extension, upper case. Not a mapping of mime types onto friendly
	 * words — "PDF" and "XLSX" are what people already call these things, and
	 * a table of nice names is a table that is wrong for the first file nobody
	 * thought of. Falls back to the mime's subtype when there is no extension.
	 */
	public static function kind( string $name, string $mime ): string {
		$extension = strtolower( (string) pathinfo( $name, PATHINFO_EXTENSION ) );

		if ( '' !== $extension ) {
			return strtoupper( substr( $extension, 0, 5 ) );
		}

		$subtype = strtoupper( substr( (string) strrchr( $mime, '/' ), 1 ) );

		return '' !== $subtype ? substr( $subtype, 0, 5 ) : __( 'File', 'polite-reminder' );
	}

	/**
	 * How big it is, in words.
	 *
	 * Empty rather than "0 B" when the file cannot be measured — a size that
	 * is not known is better left unsaid than reported as nothing.
	 */
	public static function size( int $id, string $path = '' ): string {
		if ( '' === $path ) {
			$path = (string) get_attached_file( $id );
		}

		if ( '' === $path || ! is_readable( $path ) ) {
			return '';
		}

		$bytes = filesize( $path );

		if ( false === $bytes || $bytes <= 0 ) {
			return '';
		}

		return (string) size_format( $bytes, $bytes >= MB_IN_BYTES ? 1 : 0 );
	}
}
