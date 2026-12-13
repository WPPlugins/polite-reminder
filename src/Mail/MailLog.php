<?php
/**
 * The last email that went, and the last few that did not.
 *
 * @package PoliteReminder
 */

declare( strict_types=1 );

namespace PoliteReminder\Mail;

defined( 'ABSPATH' ) || exit;

/**
 * "My client never got the invoice" is the ticket an invoicing plugin gets
 * most, and a refused send left no trace anywhere: wp_mail returns false and
 * the moment passes. This keeps when mail last went and the last ten
 * failures — when, what the mail system said, and the recipients' domains
 * only, since the report it feeds is pasted into a ticket and a client's
 * address is not ours to paste.
 */
final class MailLog {

	private const OPTION = 'polite_reminder_mail_log';
	private const KEEP   = 10;

	/**
	 * @param string[] $to
	 */
	public static function note( bool $sent, string $reason, array $to ): void {
		$log = self::read();

		if ( $sent ) {
			$log['last_sent'] = time();
		} else {
			array_unshift(
				$log['failures'],
				[
					'at'      => time(),
					'reason'  => '' !== $reason ? mb_substr( $reason, 0, 300 ) : 'wp_mail returned false with no reason',
					'domains' => implode( ', ', array_unique( array_map( static fn( string $a ): string => (string) substr( (string) strrchr( $a, '@' ), 1 ), array_map( 'strval', $to ) ) ) ),
				]
			);

			$log['failures'] = array_slice( $log['failures'], 0, self::KEEP );
		}

		update_option( self::OPTION, $log, false );
	}

	/**
	 * @return array{last_sent: int, failures: array<int, array{at: int, reason: string, domains: string}>}
	 */
	public static function read(): array {
		$log = get_option( self::OPTION, [] );
		$log = is_array( $log ) ? $log : [];

		return [
			'last_sent' => (int) ( $log['last_sent'] ?? 0 ),
			'failures'  => array_values( array_filter( (array) ( $log['failures'] ?? [] ), 'is_array' ) ),
		];
	}
}
