<?php
/**
 * The address a client opens a document at.
 *
 * @package PoliteReminder
 */

declare( strict_types=1 );

namespace PoliteReminder\Support;

use PoliteReminder\Domain\DocumentType;

defined( 'ABSPATH' ) || exit;

/**
 * Unguessable links to a document, and the rewrite rules behind them.
 *
 * The token is the whole of the security here, so it is 128 bits from the
 * cryptographic source rather than anything derived from the document: an id,
 * a hash of the number, or a counter is guessable from a link you were sent
 * legitimately, and one client walking to another client's quotation by adding
 * one is not a bug you get to explain away.
 *
 * It is minted on demand and stored, not computed. A computed token changes
 * the day the secret behind it changes, which silently breaks every link
 * already sitting in somebody's inbox.
 */
final class PublicLink {

	public const QUERY_VAR = 'pr_document';

	/**
	 * Set when the same link is being asked for as a file rather than a page.
	 *
	 * The token is what authorises both, so the file hangs off the document's
	 * own address rather than having an address of its own — there is nothing
	 * a second one could check that this one does not.
	 */
	public const QUERY_PDF = 'pr_pdf';

	/**
	 * Set when a link arrived at an address the document has since moved
	 * from — an older name for the type — so it can be sent on to where the
	 * document is now.
	 */
	public const QUERY_MOVED = 'pr_moved';

	/** The addresses a document could always be found at, whatever it is called now. */
	private const ORIGINAL_BASES = [ 'estimate', 'invoice' ];

	public const FORMER_BASES = 'polite_reminder_former_bases';

	/**
	 * Words the address cannot take: WordPress's own, and the ones every site
	 * has. A business calling its invoices "Page" should not take over paging.
	 */
	private const RESERVED = [
		'page', 'feed', 'feeds', 'search', 'category', 'tag', 'author', 'attachment', 'embed', 'comments',
		'comment-page', 'trackback', 'date', 'year', 'month', 'day', 'wp-admin', 'wp-login', 'wp-json',
		'wp-content', 'wp-includes', 'admin', 'login', 'register', 'type', 'sitemap', 'robots', 'favicon',
		'index', 'blog', 'post', 'posts', 'document',
	];

	/**
	 * The first path segment, per document type.
	 *
	 * What the business calls the document, made into an address: invoices
	 * called "Bill" are at /bill/. The words the address was built from
	 * before stay working (see rules()), so a link already in somebody's
	 * inbox is sent on rather than lost when the name changes.
	 *
	 * Filterable too, because a plugin claiming a path on someone's site
	 * should let them move it.
	 */
	public static function base( string $type ): string {
		/*
		 * Every kind of bill is published at the invoice address, not one of its own.
		 *
		 * The type can be changed at any time and the client already has the
		 * link. A separate segment meant the address moved the moment somebody
		 * moved a select — the document the client was sent stopped answering,
		 * and there was nothing on either screen to say why. It is the same
		 * document; it keeps the same address.
		 */
		$base = match ( true ) {
			DocumentType::ESTIMATE === $type => self::named( Words::singular(), 'estimate' ),
			// Every kind of bill, under the invoice's.
			DocumentType::is_bill( $type )   => self::named( Words::invoice(), 'invoice' ),
			default                          => 'document',
		};

		/**
		 * Filters the URL segment a document type is published under.
		 *
		 * @param string $base The segment, with no slashes.
		 * @param string $type The document type.
		 */
		$base = (string) apply_filters( 'polite_reminder_public_base', $base, $type );

		return trim( sanitize_title( $base ) ) ?: 'document';
	}

	/**
	 * A name as an address segment, or the original one when the name will
	 * not make one: nothing left once it is made safe (a name written wholly
	 * in a script that has no Latin form), a word WordPress or every site
	 * already uses, or the address of a page or post that exists.
	 */
	private static function named( string $name, string $original ): string {
		static $known = [];

		if ( isset( $known[ $name ] ) ) {
			return $known[ $name ];
		}

		$slug = self::to_token( $name );

		$usable = '' !== $slug
			&& $slug === $original
			|| ( '' !== $slug
				&& ! in_array( $slug, self::RESERVED, true )
				&& ! in_array( $slug, self::ORIGINAL_BASES, true )
				&& null === get_page_by_path( $slug, OBJECT, array_values( get_post_types( [ 'public' => true ] ) ) ) );

		return $known[ $name ] = $usable ? $slug : $original;
	}

	/**
	 * Every address a document has been published under that it is not
	 * published under now — the originals, and each name used since — for
	 * the rules that send those links on.
	 *
	 * @return string[]
	 */
	public static function former_bases(): array {
		$current = [ self::base( DocumentType::ESTIMATE ), self::base( DocumentType::INVOICE ) ];
		$past    = (array) get_option( self::FORMER_BASES, [] );

		return array_values( array_diff( array_unique( array_merge( self::ORIGINAL_BASES, $past ) ), $current ) );
	}

	public static function mint(): string {
		return bin2hex( random_bytes( 16 ) );
	}

	/**
	 * The shortest ending somebody is allowed to choose.
	 *
	 * Not a security measure — six characters of somebody's own choosing are
	 * guessable at any length, which is why choosing one is a decision the
	 * screen warns about. This only stops a link so short it would collide
	 * with the next one by accident.
	 */
	public const MIN_LENGTH = 6;

	/**
	 * Whether a string can be the ending of a document's link.
	 *
	 * Wider than it was. It used to be exactly the 32 hex characters mint()
	 * produces, because that was the only thing that ever wrote one; a link
	 * can now be given an ending somebody typed, so this has to accept what a
	 * person would type — lower case, digits and hyphens — while still
	 * accepting everything already minted, which it does: hex is a subset.
	 *
	 * No leading or trailing hyphen, so a link cannot end in a stray dash that
	 * is invisible when it wraps in an email.
	 */
	/**
	 * Whether an ending has the shape of one this plugin made at random —
	 * 128 bits, 32 hex characters — rather than one somebody typed. Only
	 * the second kind can be found by guessing.
	 */
	public static function is_random( string $value ): bool {
		return 1 === preg_match( '/^[a-f0-9]{32}$/', $value );
	}

	public static function is_token( string $value ): bool {
		if ( strlen( $value ) < self::MIN_LENGTH || strlen( $value ) > 64 ) {
			return false;
		}

		return 1 === preg_match( '/^[a-z0-9]+(?:-[a-z0-9]+)*$/', $value );
	}

	/**
	 * What somebody typed, as a link ending — or '' if nothing usable is left.
	 *
	 * Deliberately lossy. Anything that is not a letter, a digit or a hyphen
	 * becomes a hyphen, runs of them collapse, and the ends are trimmed. A
	 * link is going into an email and a browser's address bar, and the least
	 * surprising thing it can do is look like what was typed with the spaces
	 * turned into dashes.
	 */
	public static function to_token( string $value ): string {
		$value = strtolower( remove_accents( trim( $value ) ) );
		$value = (string) preg_replace( '/[^a-z0-9]+/', '-', $value );
		$value = trim( $value, '-' );

		return substr( $value, 0, 64 );
	}

	/**
	 * The same document, as a file.
	 */
	public static function pdf_url( string $type, string $token ): string {
		$url = self::url( $type, $token );

		if ( '' === $url ) {
			return '';
		}

		if ( ! get_option( 'permalink_structure' ) ) {
			return add_query_arg( self::QUERY_PDF, '1', $url );
		}

		return trailingslashit( $url ) . 'pdf/';
	}

	public static function url( string $type, string $token ): string {
		if ( ! self::is_token( $token ) ) {
			return '';
		}

		$base = self::base( $type );

		/*
		 * Pretty permalinks are not a given. A site with plain permalinks has
		 * no rewrite rules at all, and a link that only works on some sites is
		 * worse than an ugly one that always does.
		 */
		if ( ! get_option( 'permalink_structure' ) ) {
			return add_query_arg( self::QUERY_VAR, $token, home_url( '/' ) );
		}

		return home_url( '/' . $base . '/' . $token . '/' );
	}

	/**
	 * @return array<string, string>
	 */
	public static function rules(): array {
		$rules = [];
		$bases = [];

		/*
		 * Every type's, an add-on's included: one published under the
		 * address base() gives anything else needs a rule for it, or its
		 * link opens the site's "page not found".
		 */
		foreach ( DocumentType::all() as $type ) {
			$bases[ self::base( $type ) ] = '';
		}

		// The addresses it has moved from, after the ones it is at now.
		foreach ( self::former_bases() as $former ) {
			$bases[ $former ] = '&' . self::QUERY_MOVED . '=1';
		}

		foreach ( $bases as $base => $moved ) {

			/*
			 * Matching what is_token() accepts rather than only what mint()
			 * makes, since a link can be given an ending somebody chose. The
			 * rule is deliberately no looser than that: whatever it matches
			 * gets looked up as a document, and a pattern that swallowed more
			 * would be answering for addresses that are not ours.
			 *
			 * The longer pattern first: the shorter one ends in an optional
			 * slash and would otherwise never let "/pdf" be reached.
			 */
			$ending = '([a-z0-9]+(?:-[a-z0-9]+)*)';

			$rules[ '^' . $base . '/' . $ending . '/pdf/?$' ] = 'index.php?' . self::QUERY_VAR . '=$matches[1]&' . self::QUERY_PDF . '=1' . $moved;
			$rules[ '^' . $base . '/' . $ending . '/?$' ]     = 'index.php?' . self::QUERY_VAR . '=$matches[1]' . $moved;
		}

		return $rules;
	}

	/**
	 * The rules are added rather than the whole set rewritten, and flushing is
	 * left to activation and to a base actually changing. Flushing on every
	 * load rebuilds the rule set on every request, which is the single most
	 * common way a plugin makes a site slow.
	 */
	public static function register_rules(): void {
		foreach ( self::rules() as $pattern => $target ) {
			add_rewrite_rule( $pattern, $target, 'top' );
		}
	}

	/**
	 * Flush only when the rules we would add are not the rules in place.
	 */
	public static function flush_if_stale(): void {
		$rules     = self::rules();
		$signature = md5( (string) wp_json_encode( $rules ) );

		/*
		 * The signature says what was last flushed, not what WordPress still
		 * holds. Anything that rebuilds the rules while this plugin is not
		 * loaded — saving Permalinks while it is switched off, another
		 * plugin activated with this one skipped — leaves them out, and with
		 * the signature unchanged nothing put them back: every client link
		 * was a 404 until the rules changed. So the first rule is looked for
		 * too. Plain permalinks store no rules at all, and are left alone.
		 */
		$stored = get_option( 'rewrite_rules' );
		$held   = ! is_array( $stored ) || [] === $stored || isset( $stored[ (string) array_key_first( $rules ) ] );

		if ( $held && get_option( 'polite_reminder_rewrite_signature' ) === $signature ) {
			return;
		}

		/*
		 * Remember every address a document is published under, so a later
		 * rename keeps the links sent under this one working.
		 */
		$former = (array) get_option( self::FORMER_BASES, [] );

		foreach ( [ DocumentType::ESTIMATE, DocumentType::INVOICE ] as $type ) {
			$former[] = self::base( $type );
		}

		update_option( self::FORMER_BASES, array_values( array_unique( $former ) ), true );

		self::register_rules();
		flush_rewrite_rules( false );
		update_option( 'polite_reminder_rewrite_signature', $signature, true );
	}
}
