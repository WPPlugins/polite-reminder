<?php
/**
 * Who is at the other end of a request.
 *
 * @package PoliteReminder
 */

declare( strict_types=1 );

namespace PoliteReminder\Support;

defined( 'ABSPATH' ) || exit;

/**
 * What can honestly be said about a visitor.
 *
 * All of it is self-reported except the address, and the address is only as
 * good as what is in front of the server. Everything here is therefore a
 * best-effort reading of what arrived, recorded because it is useful for
 * telling one opening from another — not because it identifies anybody.
 */
final class Visitor {

	/**
	 * The address the request came from, when it can be believed.
	 *
	 * REMOTE_ADDR only. The forwarded-for headers are set by whoever sent the
	 * request unless a proxy in front is known to overwrite them, so trusting
	 * them by default records whatever the visitor felt like claiming — worse
	 * than recording nothing, because it looks like evidence.
	 */
	public static function ip(): ?string {
		$address = isset( $_SERVER['REMOTE_ADDR'] )
			? sanitize_text_field( wp_unslash( (string) $_SERVER['REMOTE_ADDR'] ) )
			: '';

		/**
		 * Filters the address recorded against a visitor.
		 *
		 * Sites behind a proxy or CDN can point this at the header their own
		 * infrastructure sets and can vouch for. It is also where to hang
		 * anonymising — returning a masked address, or an empty string to
		 * record none at all — for anybody who would rather not keep them.
		 *
		 * @param string $address The value of REMOTE_ADDR.
		 */
		$address = (string) apply_filters( 'polite_reminder_client_ip', $address );

		return '' === $address || false === filter_var( $address, FILTER_VALIDATE_IP ) ? null : $address;
	}

	/**
	 * Which country the request came from, when something already knows.
	 *
	 * Read from a header, never looked up. A lookup means an outbound request
	 * in the middle of serving the client's own page — their wait, their
	 * address handed to a third party, and a page that fails to load when that
	 * third party is down. None of that is worth a flag.
	 *
	 * So: whatever is in front of the site is asked, because it has already
	 * done the work. Cloudflare sets CF-IPCountry, App Engine sets its own,
	 * and Apache with mod_geoip sets a third. Sites with none of them get no
	 * country, which is the honest answer rather than a guessed one.
	 *
	 * These are headers, so they are only as trustworthy as what sets them —
	 * a proxy that overwrites them, or nothing, in which case a visitor can
	 * claim to be anywhere. It is a flag beside an address, not evidence.
	 */
	public static function country(): ?string {
		$code = '';

		foreach (
			[
				'HTTP_CF_IPCOUNTRY',
				'HTTP_CLOUDFRONT_VIEWER_COUNTRY',
				'HTTP_X_APPENGINE_COUNTRY',
				'HTTP_X_COUNTRY_CODE',
				'GEOIP_COUNTRY_CODE',
			] as $header
		) {
			if ( ! empty( $_SERVER[ $header ] ) ) {
				$code = sanitize_text_field( wp_unslash( (string) $_SERVER[ $header ] ) );

				break;
			}
		}

		/**
		 * Filters the country a visitor is recorded as coming from.
		 *
		 * Where to hang a real lookup — a local MaxMind database, or an API
		 * called from somewhere that is not the client's page load. Return a
		 * two-letter ISO code, or an empty string for none.
		 *
		 * @param string      $code    A two-letter code, or '' if nothing knows.
		 * @param string|null $address The address the request came from.
		 */
		$code = (string) apply_filters( 'polite_reminder_visitor_country', $code, self::ip() );

		$code = strtoupper( trim( $code ) );

		/*
		 * XX is what Cloudflare sends for a request it cannot place, and T1
		 * for one arriving over Tor. Both are answers, and neither is a
		 * country — taking them at face value would put a flag on the page for
		 * a place that does not exist.
		 */
		return Countries::is_valid( $code ) ? $code : null;
	}

	/**
	 * A country's flag, from its code.
	 *
	 * The two letters as regional indicator symbols, which is what a flag
	 * emoji is — no image, no font to ship, and it follows whatever the
	 * reader's system already does with them. On Windows that is the two
	 * letters themselves, because Windows ships no flag glyphs; beside the
	 * country's name, which is always written out, that reads as a label
	 * rather than as something missing.
	 */
	public static function flag( string $code ): string {
		$code = strtoupper( trim( $code ) );

		if ( 1 !== preg_match( '/^[A-Z]{2}$/', $code ) ) {
			return '';
		}

		$flag = '';

		foreach ( str_split( $code ) as $letter ) {
			// 0x1F1E6 is the regional indicator for A, and the alphabet runs
			// from there in the same order as ASCII. Written out as its four
			// UTF-8 bytes by hand: mb_chr() needs mbstring, which a host may
			// not have.
			$point = 0x1F1E6 + ( ord( $letter ) - ord( 'A' ) );
			$flag .= chr( 0xF0 | ( $point >> 18 ) ) . chr( 0x80 | ( ( $point >> 12 ) & 0x3F ) ) . chr( 0x80 | ( ( $point >> 6 ) & 0x3F ) ) . chr( 0x80 | ( $point & 0x3F ) );
		}

		return $flag;
	}

	/**
	 * What the browser called itself, trimmed to something storable.
	 */
	public static function agent(): string {
		$agent = isset( $_SERVER['HTTP_USER_AGENT'] )
			? sanitize_text_field( wp_unslash( (string) $_SERVER['HTTP_USER_AGENT'] ) )
			: '';

		return mb_substr( trim( $agent ), 0, 400 );
	}

	/**
	 * The browser and the machine, in the words people use for them.
	 *
	 * A short list, checked in an order that matters: Edge and Opera both
	 * claim to be Chrome, Chrome claims to be Safari, and every one of them
	 * claims to be Mozilla. Read in the wrong order they all come out as
	 * something they are not, which is worse than "Unknown" — it is a
	 * confident wrong answer in a record somebody is relying on.
	 *
	 * Best effort and nothing more. An agent string is whatever the sender
	 * decided to send.
	 *
	 * Null reads the request; a string is read as given. Not an empty default,
	 * which made "" mean both "ask the request" and "the agent was empty" —
	 * and the second of those is the case that matters, because a request with
	 * no agent at all is a machine.
	 *
	 * @return array{browser: string, platform: string, kind: string}
	 */
	public static function describe( ?string $agent = null ): array {
		$agent = $agent ?? self::agent();

		return [
			'browser'  => self::browser( $agent ),
			'platform' => self::platform( $agent ),
			'kind'     => self::kind( $agent ),
		];
	}

	private static function browser( string $agent ): string {
		foreach (
			[
				'Edg/'      => 'Edge',
				'OPR/'      => 'Opera',
				'SamsungBr' => 'Samsung Internet',
				'Firefox/'  => 'Firefox',
				'CriOS'     => 'Chrome',
				'Chrome/'   => 'Chrome',
				'FxiOS'     => 'Firefox',
				'Safari/'   => 'Safari',
			] as $needle => $name
		) {
			if ( str_contains( $agent, $needle ) ) {
				return $name;
			}
		}

		return __( 'Unknown browser', 'polite-reminder' );
	}

	private static function platform( string $agent ): string {
		foreach (
			[
				'iPhone'      => 'iPhone',
				'iPad'        => 'iPad',
				'Android'     => 'Android',
				'Mac OS X'    => 'Mac',
				'Macintosh'   => 'Mac',
				'Windows NT'  => 'Windows',
				'CrOS'        => 'ChromeOS',
				'Linux'       => 'Linux',
			] as $needle => $name
		) {
			if ( str_contains( $agent, $needle ) ) {
				return $name;
			}
		}

		return __( 'Unknown device', 'polite-reminder' );
	}

	/**
	 * Phone, tablet or computer.
	 *
	 * Read from the agent rather than from wp_is_mobile(), which answers about
	 * the request WordPress is currently serving — right here, wrong the
	 * moment this is asked about a string that arrived earlier.
	 */
	private static function kind( string $agent ): string {
		if ( str_contains( $agent, 'iPad' ) || ( str_contains( $agent, 'Android' ) && ! str_contains( $agent, 'Mobile' ) ) ) {
			return __( 'tablet', 'polite-reminder' );
		}

		if ( str_contains( $agent, 'iPhone' ) || str_contains( $agent, 'Mobile' ) ) {
			return __( 'phone', 'polite-reminder' );
		}

		return __( 'computer', 'polite-reminder' );
	}

	/**
	 * Whether this looks like something fetching the link rather than reading it.
	 *
	 * Mail clients, chat apps and security scanners open every link that goes
	 * through them, seconds after it is sent and from an address nowhere near
	 * the person it was sent to. Recording those as openings would mean an
	 * estimate is reliably "opened" before the client has seen it — which is
	 * the one thing this record exists to tell you, and would make it a lie.
	 */
	public static function is_machine( ?string $agent = null ): bool {
		$agent = $agent ?? self::agent();

		if ( '' === $agent ) {
			// Browsers send one. Things that are not browsers often do not.
			return true;
		}

		foreach (
			[
				'bot',
				'crawler',
				'spider',
				'slurp',
				'preview',
				'fetcher',
				'curl',
				'wget',
				'python-requests',
				'headless',
				'monitoring',
				'slack',
				'discord',
				'whatsapp',
				'telegram',
				'facebookexternalhit',
				'skypeuripreview',
				'bingpreview',
				'proofpoint',
				'barracuda',
				'mimecast',
				'microsoft office',
				'ms-office',
			] as $needle
		) {
			if ( str_contains( strtolower( $agent ), $needle ) ) {
				return true;
			}
		}

		return false;
	}
}
