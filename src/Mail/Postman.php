<?php
/**
 * The one place this plugin sends mail from.
 *
 * Everything goes through here so that four things are decided once rather
 * than at every call site: what the message looks like, who it claims to be
 * from, that a failure is reported rather than thrown, and that the filters it
 * needs are taken off again afterwards.
 *
 * That last one is not fussiness. `wp_mail` is shared: the content type and
 * the from address are set by filters that apply to every plugin's mail, so a
 * plugin that adds them and leaves them on sends somebody else's password
 * reset as HTML from the wrong address. They are added immediately before the
 * send and removed immediately after, in a finally block, because an exception
 * on the way through would otherwise leave them attached for the rest of the
 * request.
 *
 * @package PoliteReminder
 */

declare( strict_types=1 );

namespace PoliteReminder\Mail;

use PoliteReminder\Support\Colour;
use PoliteReminder\Support\Settings;

defined( 'ABSPATH' ) || exit;

final class Postman {

	/**
	 * Send one letter. Never throws; answers whether it left the building.
	 *
	 * "Left the building" is the most this can honestly report. wp_mail
	 * returning true means the message was handed to a mail transport without
	 * complaint — not that it was accepted by the far end, and certainly not
	 * that anybody read it. Anything claiming more than that would be a lie in
	 * a support conversation six months from now.
	 */
	/** How deep inside by_itself() this request is: an email sent there sent itself. */
	private static int $itself = 0;

	/**
	 * Run a send that is nobody's doing, though somebody's save set it off —
	 * an announcement on issuing, say — so the record of
	 * what was sent says Automatic and not the member of staff saving.
	 *
	 * @template T
	 * @param callable(): T $send
	 * @return T
	 */
	public static function by_itself( callable $send ): mixed {
		++self::$itself;

		try {
			return $send();
		} finally {
			--self::$itself;
		}
	}

	public static function send( Letter $letter ): bool {
		if ( [] === $letter->to ) {
			return false;
		}

		$plain = Templates::FORMAT_PLAIN === Templates::format();
		$text  = $letter->as_text();
		$body  = $plain ? $text : self::wrap( $letter );

		$as_html   = static fn(): string => $plain ? 'text/plain' : 'text/html';
		$from      = static fn(): string => self::from_address();
		$from_name = static fn(): string => self::from_name();

		/*
		 * The text half of the message. wp_mail has no argument for it, so it
		 * is set on the mailer itself as the body is prepared — which is also
		 * the only moment it can be done.
		 */
		$alternative = static function ( $mailer ) use ( $text, $plain ): void {
			if ( $plain ) {
				return;
			}

			$mailer->AltBody = $text; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.NotSnakeCase
		};

		// What the mail system said when it refused: kept for the support report, since nothing else records it.
		$reason = '';
		$heard  = static function ( $error ) use ( &$reason ): void {
			$reason = is_wp_error( $error ) ? $error->get_error_message() : '';
		};

		add_filter( 'wp_mail_content_type', $as_html );
		add_filter( 'wp_mail_from', $from );
		add_filter( 'wp_mail_from_name', $from_name );
		add_action( 'phpmailer_init', $alternative );
		add_action( 'wp_mail_failed', $heard );

		try {
			$sent = wp_mail(
				$letter->to,
				$letter->subject,
				$body,
				[ 'Reply-To: ' . self::reply_to() ],
				$letter->attachments
			);
		} catch ( \Throwable $failed ) {
			/*
			 * A mail server that is refusing connections must not take a
			 * settings page down with it. The caller decides what to tell
			 * somebody; this only decides that the request survives.
			 */
			$sent   = false;
			$reason = $failed->getMessage();
		} finally {
			remove_filter( 'wp_mail_content_type', $as_html );
			remove_filter( 'wp_mail_from', $from );
			remove_filter( 'wp_mail_from_name', $from_name );
			remove_action( 'phpmailer_init', $alternative );
			remove_action( 'wp_mail_failed', $heard );
		}

		MailLog::note( (bool) $sent, $reason, $letter->to );
		SentLog::record( $letter, (bool) $sent, $reason, self::$itself > 0 );

		return (bool) $sent;
	}

	/* -----------------------------------------------------------------------
	 * Who it comes from
	 * -------------------------------------------------------------------- */

	/**
	 * The envelope address, which is deliberately not the business's own.
	 *
	 * Mail claiming to be from a Gmail or Outlook address, sent by a web
	 * server that is not Gmail or Outlook, fails SPF and DMARC and lands in
	 * spam — and the person it fails for is the customer, who concludes the
	 * plugin does not work. So the From is an address at the site's own
	 * domain, which is the one domain this server has any chance of being
	 * authorised to send for, and the business's real address goes in Reply-To
	 * where a reply will reach them.
	 *
	 * Filterable, because a site with its own properly configured mail domain
	 * should be able to say so.
	 */
	public static function from_address(): string {
		$host = wp_parse_url( home_url(), PHP_URL_HOST );
		$host = is_string( $host ) ? preg_replace( '/^www\./', '', $host ) : '';

		/*
		 * The host has to look like a mail domain, which means a dot in it.
		 *
		 * A site served from `localhost`, or from a bare Docker service name,
		 * produces `no-reply@localhost` — and PHPMailer rejects that outright
		 * as an invalid address, so nothing sends at all. It is the default
		 * state of every local development install, including this one, where
		 * it made the whole notification system look broken when the fault was
		 * one missing dot.
		 *
		 * The business's own address is the fallback: on a host like that
		 * there is no domain worth claiming to be from anyway.
		 */
		$usable = '' !== $host && str_contains( $host, '.' );

		return (string) apply_filters(
			'polite_reminder_mail_from',
			$usable ? 'no-reply@' . $host : Settings::business_email()
		);
	}

	public static function from_name(): string {
		$own = trim( (string) Settings::get( 'notify_from_name', '' ) );

		return (string) apply_filters(
			'polite_reminder_mail_from_name',
			'' !== $own ? $own : Settings::business_name()
		);
	}

	/**
	 * Whether anything better than PHP's own mail() is carrying the post.
	 *
	 * The plugin deliberately sends through wp_mail() and configures no
	 * transport of its own — SMTP is site-wide plumbing with one right answer
	 * per site, and every SMTP plugin already provides it for the whole of
	 * WordPress. But out of the box wp_mail() hands the message to the web
	 * server, which most hosts either refuse or send from an address no spam
	 * filter trusts. That is the single most common reason invoicing email
	 * silently vanishes, and nothing about it is visible from inside — so the
	 * best that can be done is to notice the default state and say so.
	 *
	 * Two shapes of SMTP plugin exist and each leaves a different fingerprint.
	 * Some replace the pluggable wp_mail() outright, so the function is no
	 * longer defined in wp-includes. The rest keep core's wp_mail() and
	 * reconfigure its mailer through phpmailer_init. Checking at render time
	 * is safe from our own send path: Postman only hooks phpmailer_init for
	 * the duration of a send and removes it in a finally.
	 *
	 * Filterable, because a server whose local mail genuinely works — its own
	 * MTA, a sendmail path to a relay — is configured in a way no WordPress
	 * hook can reveal.
	 */
	public static function transport_configured(): bool {
		$pluggable = (string) ( new \ReflectionFunction( 'wp_mail' ) )->getFileName();

		$configured = ! str_contains( $pluggable, 'wp-includes' )
			|| false !== has_action( 'phpmailer_init' );

		return (bool) apply_filters( 'polite_reminder_mail_configured', $configured );
	}

	/** Where a reply goes: the business, always. */
	public static function reply_to(): string {
		$email = Settings::business_email();
		$name  = Settings::business_name();

		$address = (string) apply_filters( 'polite_reminder_mail_reply_to', $email );

		return '' === $name ? $address : sprintf( '%s <%s>', $name, $address );
	}

	/* -----------------------------------------------------------------------
	 * What it looks like
	 * -------------------------------------------------------------------- */

	/**
	 * The letter, as HTML an email client will not argue with.
	 *
	 * The chrome comes from the layout template — the business\'s own, where
	 * one has been saved, or the design that ships. This only resolves the
	 * layout\'s shortcodes and supplies the content: the authored message with
	 * the design applied, or the composed blocks for messages the plugin
	 * writes itself, such as the test.
	 */
	private static function wrap( Letter $letter ): string {
		$brand = Colour::normalise( Settings::accent_colour() );
		$on    = Colour::readable_ink( $brand );
		$link  = Colour::readable_on( $brand, '#ffffff' );

		$content = null !== $letter->body_html
			? self::styled( wp_kses( $letter->body_html, Templates::allowed_html() ), $brand, $on, $link )
			: self::composed( $letter, $brand, $on );

		/*
		 * The line an inbox shows beside the subject. Taken from the message
		 * itself, so every email previews as its own first sentence rather
		 * than as the business name five times in a row.
		 */
		$preview = trim( (string) preg_replace( '/\s+/', ' ', $letter->as_text() ) );

		return strtr(
			Templates::layout(),
			[
				'[subject]'            => esc_html( $letter->subject ),
				'[preview_text]'       => esc_html( mb_substr( $preview, 0, 140 ) ),
				'[accent_colour]'      => esc_attr( $brand ),
				'[accent_text_colour]' => esc_attr( $on ),
				'[business_name]'      => esc_html( Settings::business_name() ),
				'[logo]'               => self::letterhead(),
				'[content]'            => $content,
				'[footer]'             => self::footer( $letter ),
			]
		);
	}

	/**
	 * How large the logo is ever drawn in an email, in pixels.
	 *
	 * Smaller than the document's own caps on purpose. The card is 600px
	 * wide with 40px of padding each side, and a logo sized for the top of
	 * an A4 quotation fills half of that — a letterhead in a message is a
	 * mark, not a masthead.
	 */
	private const LOGO_WIDEST  = 220;
	private const LOGO_TALLEST = 56;

	/**
	 * The letterhead: the logo where one is set, the business name where not.
	 *
	 * The same rule the client-facing document follows, because it is the
	 * same letterhead — a business that uploads a logo expects it wherever
	 * its documents present themselves. The image's alt is the business
	 * name, so a client whose mail reader blocks images reads the name in
	 * the logo's place rather than a broken frame.
	 */
	public static function letterhead(): string {
		$logo = Settings::logo_id();
		$name = Settings::business_name();
		$url  = $logo > 0 ? wp_get_attachment_image_url( $logo, 'full' ) : false;

		if ( ! is_string( $url ) || '' === $url ) {
			return esc_html( $name );
		}

		/*
		 * Stamped with the file's modification time. Mail readers that fetch
		 * images through a privacy proxy (Apple Mail, Gmail) cache what they
		 * fetch by address, and keep a failed fetch as long as a good one —
		 * an image that was unreachable for a moment, say while the site was
		 * deploying, stayed a broken frame in every later email that used
		 * the same address. A stamp also means a replaced logo is fetched
		 * afresh rather than served from that cache.
		 */
		$file  = get_attached_file( $logo );
		$stamp = is_string( $file ) && file_exists( $file ) ? (string) filemtime( $file ) : (string) $logo;

		return sprintf(
			'<img src="%1$s" alt="%2$s" width="%3$d" style="display:block;border:0;max-width:100%%;height:auto;">',
			esc_url( add_query_arg( 'v', $stamp, $url ) ),
			esc_attr( $name ),
			self::logo_width( $logo )
		);
	}

	/**
	 * The width the logo is drawn at.
	 *
	 * The arithmetic mirrors the document page's cap because the reasoning
	 * is the same — never enlarge past sharpness, hold tall logos by their
	 * height expressed as a width — but the numbers are not, and sharing the
	 * code would share the numbers. Email clients honour a width attribute
	 * where they ignore most CSS, which is why the answer has to be a pixel
	 * count rather than a rule.
	 */
	private static function logo_width( int $logo ): int {
		$meta   = wp_get_attachment_metadata( $logo );
		$width  = (int) ( is_array( $meta ) ? ( $meta['width'] ?? 0 ) : 0 );
		$height = (int) ( is_array( $meta ) ? ( $meta['height'] ?? 0 ) : 0 );

		if ( $width < 1 ) {
			return self::LOGO_WIDEST;
		}

		$caps = [ self::LOGO_WIDEST, (int) round( $width * 1.25 ) ];

		if ( $height > 0 ) {
			$caps[] = (int) round( self::LOGO_TALLEST * $width / $height );
		}

		return (int) max( 1, min( $caps ) );
	}

	/**
	 * The blocks for a letter the plugin composed itself — a heading, some
	 * paragraphs, perhaps a button and a run of facts. The test message is
	 * one of these; every notification a business can edit is not.
	 */
	private static function composed( Letter $letter, string $brand, string $on ): string {
		$ink   = Templates::INK;
		$body  = Templates::BODY;
		$muted = Templates::MUTED;
		$line  = Templates::LINE;

		$out = sprintf(
			'<h1 style="margin:0 0 16px;font-size:22px;line-height:1.3;color:%1$s;font-weight:700;letter-spacing:-0.01em;">%2$s</h1>',
			esc_attr( $ink ),
			esc_html( $letter->heading )
		);

		foreach ( $letter->paragraphs as $paragraph ) {
			$out .= sprintf(
				'<p style="margin:0 0 16px;font-size:15px;line-height:1.65;color:%1$s;">%2$s</p>',
				esc_attr( $body ),
				esc_html( $paragraph )
			);
		}

		if ( null !== $letter->action ) {
			$out .= self::button( $letter->action['url'], $letter->action['label'], $brand, $on );

			$out .= sprintf(
				'<p style="margin:0 0 16px;font-size:12px;line-height:1.5;color:%1$s;word-break:break-all;">%2$s</p>',
				esc_attr( $muted ),
				esc_html( $letter->action['url'] )
			);
		}

		if ( [] !== $letter->facts ) {
			$out .= '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" '
				. 'style="border-collapse:collapse;margin:6px 0 18px;">';

			foreach ( $letter->facts as $label => $value ) {
				$out .= sprintf(
					'<tr><th style="padding:9px 0;text-align:left;font-weight:500;font-size:14px;color:%1$s;border-bottom:1px solid %2$s;">%3$s</th>'
					. '<td style="padding:9px 0;text-align:right;font-weight:600;font-size:14px;color:%4$s;border-bottom:1px solid %2$s;">%5$s</td></tr>',
					esc_attr( $muted ),
					esc_attr( $line ),
					esc_html( (string) $label ),
					esc_attr( $ink ),
					esc_html( $value )
				);
			}

			$out .= '</table>';
		}

		return $out;
	}

	/**
	 * Put the design onto an authored body.
	 *
	 * The template somebody edits is plain HTML — headings, paragraphs, a
	 * link, perhaps a small table — because a template full of style
	 * attributes is a template nobody dares touch. The styles land here, on
	 * the way out, and only on bare tags: anything the author styled
	 * themselves is left exactly as they styled it.
	 */
	private static function styled( string $html, string $brand, string $on, string $link ): string {
		$ink   = Templates::INK;
		$body  = Templates::BODY;
		$muted = Templates::MUTED;
		$line  = Templates::LINE;

		/*
		 * What an empty shortcode leaves behind. A template writes <p>[note]</p>
		 * and most sends carry no note, which would arrive as a blank paragraph
		 * — a gap with no reason. Same for a details row whose value resolved
		 * to nothing: a label pointing at nothing reads as something missing,
		 * and the honest rendering of an absent fact is no row at all.
		 */
		// Empty inside its emphasis too: <p><strong>[document_subject]</strong></p> with no subject left a gap (D57).
		$html = (string) preg_replace( '#<p>(?:\s|<(strong|em|b|i)>\s*</\1>)*</p>#', '', $html );
		$html = (string) preg_replace( '#<tr>\s*<th>[^<]*</th>\s*<td>\s*</td>\s*</tr>\s*#', '', $html );

		/*
		 * The button first, while its class is still distinguishable from a
		 * plain link. Wrapped in its own table because padding on an anchor is
		 * one of the things Outlook throws away — as a padded cell the button
		 * keeps its shape there, and everywhere else nothing changes.
		 */
		$html = (string) preg_replace_callback(
			'/<a([^>]*?)class="button"([^>]*?)>(.*?)<\/a>/is',
			static function ( array $found ) use ( $brand, $on, $muted ): string {
				$href = '';

				if ( 1 === preg_match( '/href="([^"]*)"/i', $found[1] . ' ' . $found[2], $at ) ) {
					$href = $at[1];
				}

				/*
				 * And the address under it, as a composed letter has: a mail
				 * program that blocks the button leaves nothing else to
				 * click (D54).
				 */
				$under = '' === $href ? '' : sprintf(
					'<p style="margin:0 0 16px;font-size:12px;line-height:1.5;color:%1$s;word-break:break-all;">%2$s</p>',
					esc_attr( $muted ),
					// The href arrives escaped for an attribute; printed as text it is decoded once first.
					esc_html( html_entity_decode( $href, ENT_QUOTES ) )
				);

				return self::button( $href, wp_strip_all_tags( $found[3] ), $brand, $on ) . $under;
			},
			$html
		);

		$sizes = [
			'1' => '24',
			'2' => '21',
			'3' => '19',
			'4' => '16',
		];

		$rules = [
			'/<h([1-4])>/'      => static fn( array $m ): string => sprintf(
				'<h%1$s style="margin:0 0 14px;font-size:%2$spx;line-height:1.3;color:%3$s;font-weight:700;letter-spacing:-0.01em;">',
				$m[1],
				$sizes[ $m[1] ],
				$ink
			),
			'/<p>/'             => static fn(): string => sprintf( '<p style="margin:0 0 16px;font-size:15px;line-height:1.65;color:%s;">', $body ),
			'/<ul>/'            => static fn(): string => '<ul style="margin:0 0 16px;padding-left:22px;">',
			'/<ol>/'            => static fn(): string => '<ol style="margin:0 0 16px;padding-left:22px;">',
			'/<li>/'            => static fn(): string => sprintf( '<li style="margin:0 0 6px;font-size:15px;line-height:1.6;color:%s;">', $body ),
			'/<blockquote>/'    => static fn(): string => sprintf( '<blockquote style="margin:0 0 16px;padding:2px 0 2px 16px;border-left:3px solid %s;color:%s;">', $line, $muted ),
			'/<hr\s*\/?>/'    => static fn(): string => sprintf( '<hr style="border:0;border-top:1px solid %s;margin:22px 0;">', $line ),
			'/<table>/'         => static fn(): string => '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="border-collapse:collapse;margin:6px 0 18px;">',
			'/<th>/'            => static fn(): string => sprintf( '<th style="padding:9px 0;text-align:left;font-weight:500;font-size:14px;color:%s;border-bottom:1px solid %s;">', $muted, $line ),
			'/<td>/'            => static fn(): string => sprintf( '<td style="padding:9px 0;text-align:right;font-weight:600;font-size:14px;color:%s;border-bottom:1px solid %s;">', $ink, $line ),
			'/<a href="([^"]*)">/' => static fn( array $m ): string => sprintf( '<a href="%s" style="color:%s;font-weight:600;">', $m[1], $link ),
		];

		foreach ( $rules as $pattern => $replace ) {
			$html = (string) preg_replace_callback( $pattern, $replace, $html );
		}

		return $html;
	}

	/** The one filled thing on the message. */
	private static function button( string $url, string $label, string $brand, string $on ): string {
		return sprintf(
			'<table role="presentation" cellpadding="0" cellspacing="0" border="0" style="margin:6px 0 20px;">'
			. '<tr><td style="border-radius:8px;background:%1$s;">'
			. '<a href="%2$s" style="display:inline-block;padding:13px 30px;border-radius:8px;background:%1$s;'
			. 'color:%3$s;font-family:-apple-system,\'Segoe UI\',Roboto,Helvetica,Arial,sans-serif;'
			. 'font-size:15px;font-weight:600;text-decoration:none;">%4$s</a></td></tr></table>',
			esc_attr( $brand ),
			esc_url( $url ),
			esc_attr( $on ),
			esc_html( $label )
		);
	}

	/** Who sent it and how to reach them — the part that makes it not spam. */
	private static function footer( Letter $letter ): string {
		$parts = array_filter(
			[
				Settings::business_name(),
				Settings::business_email(),
				Settings::business_phone(),
			],
			static fn( string $value ): bool => '' !== $value
		);

		$out = implode( '&nbsp;&nbsp;·&nbsp;&nbsp;', array_map( 'esc_html', $parts ) );

		// The registration line the document's footer carries: a VAT number belongs here too (D50).
		$registration = Settings::business_registration();

		if ( '' !== $registration ) {
			$out .= sprintf( '<br>%s', esc_html( $registration ) );
		}

		if ( '' !== $letter->footnote ) {
			$out .= sprintf( '<br><br>%s', esc_html( $letter->footnote ) );
		}

		return $out;
	}
}
