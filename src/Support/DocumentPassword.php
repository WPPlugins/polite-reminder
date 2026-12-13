<?php
/**
 * The optional password on a document's public link.
 *
 * @package PoliteReminder
 */

declare( strict_types=1 );

namespace PoliteReminder\Support;

use PoliteReminder\Domain\Document;

defined( 'ABSPATH' ) || exit;

/**
 * Whether somebody may open a document, when a password has been set on it.
 *
 * Off unless a password is set, which is the whole of the default: a document
 * with none behaves exactly as it did, and the link alone is the credential.
 *
 * The rules live here rather than in the router because there are two ways to
 * reach a document — the page and the file — and a gate on one of them is not
 * a gate. Anything that serves a document asks this first.
 */
final class DocumentPassword {

	/**
	 * How long a visitor stays let in, in seconds.
	 *
	 * A working day. Long enough that reading a quotation, going away to think
	 * and coming back does not ask again; short enough that a shared computer
	 * does not stay open on somebody's prices for a month.
	 */
	private const LIFETIME = 10 * HOUR_IN_SECONDS;

	public static function required( Document $document ): bool {
		return '' !== (string) ( $document->access_password ?? '' );
	}

	/**
	 * The name of the cookie that says this visitor has been let in.
	 *
	 * Per document, so being given one client's password does not open
	 * another's, and hashed so the cookie jar does not list which documents
	 * somebody has been reading.
	 */
	public static function cookie_name( Document $document ): string {
		return 'pr_doc_' . substr( hash_hmac( 'sha256', (string) $document->id, wp_salt( 'auth' ) ), 0, 20 );
	}

	/**
	 * What a correct answer is worth: a value that proves it without carrying
	 * it. This is what goes in the cookie.
	 *
	 * Derived from the password and the site's own salt, so it cannot be
	 * computed anywhere else and stops working the moment the password
	 * changes — which is what makes changing the password lock people out,
	 * as it should.
	 */
	public static function proof( Document $document ): string {
		return hash_hmac(
			'sha256',
			$document->id . '|' . (string) $document->access_password,
			wp_salt( 'auth' )
		);
	}

	public static function unlocked( Document $document ): bool {
		if ( ! self::required( $document ) ) {
			return true;
		}

		// Somebody who can edit the document is not a stranger to it.
		if ( current_user_can( \PoliteReminder\Admin\Menu::CAPABILITY ) ) {
			return true;
		}

		$name = self::cookie_name( $document );
		$held = isset( $_COOKIE[ $name ] ) ? sanitize_text_field( wp_unslash( $_COOKIE[ $name ] ) ) : '';

		/**
		 * Filters whether this visitor may read a password-protected document
		 * without typing the password, for an add-on that knows who the
		 * visitor is another way.
		 *
		 * @param bool     $unlocked Whether the password has been given.
		 * @param Document $document The document.
		 */
		return (bool) apply_filters( 'polite_reminder_document_unlocked', '' !== $held && hash_equals( self::proof( $document ), $held ), $document );
	}

	/**
	 * Whether what was typed is the password.
	 *
	 * hash_equals, so the comparison takes the same time whatever is wrong
	 * with the answer. Trimmed at the ends only, because a password typed from
	 * an email arrives with whatever the mail client put around it and a
	 * trailing space is not a decision anybody made.
	 */
	public static function matches( Document $document, string $given ): bool {
		return hash_equals( trim( (string) $document->access_password ), trim( $given ) );
	}

	/**
	 * Let this visitor in until the cookie runs out.
	 */
	public static function remember( Document $document ): void {
		setcookie(
			self::cookie_name( $document ),
			self::proof( $document ),
			[
				'expires'  => time() + self::LIFETIME,
				'path'     => (string) ( wp_parse_url( home_url( '/' ), PHP_URL_PATH ) ?: '/' ),
				'secure'   => is_ssl(),
				'httponly' => true,
				'samesite' => 'Lax',
			]
		);
	}
}
