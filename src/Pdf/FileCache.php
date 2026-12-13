<?php
/**
 * Rendered PDFs, kept until the document they show changes.
 *
 * @package PoliteReminder
 */

declare( strict_types=1 );

namespace PoliteReminder\Pdf;

defined( 'ABSPATH' ) || exit;

/**
 * The last PDF made of each document.
 *
 * Rendering is the slow part — seconds and tens of megabytes for a long
 * invoice on small hosting — and it was done afresh on every press of the
 * button, by every client, and by every mail scanner that opens the links
 * in incoming mail. The markup it is made from is cheap and comes out the
 * same every time for the same document, so the file is kept under a hash of
 * the markup: anything that would change the PDF — a line, a payment, the
 * logo, a colour, the template, an update to the plugin — changes the hash,
 * and the old file is simply never asked for again.
 *
 * One file a document, `{id}-{name}.pdf`: a new one replaces the old, and a
 * deleted document's goes with it. The name is the hash keyed with a random
 * secret this site made for itself (`SECRET`), so it cannot be worked out
 * from the document, even by somebody who has seen it, and the directory is
 * closed off besides.
 */
final class FileCache {

	/** Files not asked for in this long are cleared out. */
	private const KEEP_DAYS = 30;

	/** The option holding the site's own secret the files are named with. */
	public const SECRET = 'polite_reminder_pdf_secret';

	public function register(): void {
		add_action( 'polite_reminder_document_deleted', [ $this, 'forget' ] );
	}

	public static function key( string $html, string $foot ): string {
		return hash( 'sha256', \PoliteReminder\VERSION . "\0" . $foot . "\0" . $html );
	}

	public function get( int $document_id, string $key ): ?string {
		$path = $this->path( $document_id, $key );

		if ( '' === $path || ! is_readable( $path ) ) {
			return null;
		}

		$pdf = file_get_contents( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents

		if ( false === $pdf || ! str_starts_with( $pdf, '%PDF' ) ) {
			return null;
		}

		// Asked for: kept another KEEP_DAYS.
		touch( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_touch

		return $pdf;
	}

	/**
	 * Where the kept file is, for something that takes a file and not its
	 * contents: a mailer attaching it. Null where none is kept.
	 */
	public function file( int $document_id, string $key ): ?string {
		$path = $this->path( $document_id, $key );

		return '' !== $path && is_readable( $path ) ? $path : null;
	}

	/**
	 * Keep a file. A cache that cannot be written is a slower PDF, never a
	 * missing one, so a failure here is ignored.
	 */
	public function put( int $document_id, string $key, string $pdf ): void {
		$path = $this->path( $document_id, $key );

		if ( '' === $path ) {
			return;
		}

		$this->forget( $document_id );

		// Written aside and moved into place, so a request reading it never sees half a file.
		$part = $path . '.' . wp_generate_password( 8, false ) . '.part';

		if ( false !== file_put_contents( $part, $pdf ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			rename( $part, $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename
		}

		$this->prune();
	}

	/** Every file kept for a document. */
	public function forget( int $document_id ): void {
		$dir = $this->dir();

		if ( '' === $dir || $document_id <= 0 ) {
			return;
		}

		foreach ( glob( $dir . '/' . $document_id . '-*.pdf' ) ?: [] as $file ) {
			wp_delete_file( $file );
		}
	}

	/** Once a day at most: files nobody has asked for in KEEP_DAYS. */
	private function prune(): void {
		if ( false !== get_transient( 'polite_reminder_pdf_pruned' ) ) {
			return;
		}

		set_transient( 'polite_reminder_pdf_pruned', 1, DAY_IN_SECONDS );

		$before = time() - self::KEEP_DAYS * DAY_IN_SECONDS;

		$dir = $this->dir();

		// Two patterns rather than GLOB_BRACE, which PHP built against musl does not have.
		foreach ( array_merge( glob( $dir . '/*.pdf' ) ?: [], glob( $dir . '/*.part' ) ?: [] ) as $file ) {
			if ( (int) filemtime( $file ) < $before ) {
				wp_delete_file( $file );
			}
		}
	}

	private function path( int $document_id, string $key ): string {
		$dir = $this->dir();

		if ( '' === $dir || $document_id <= 0 || 1 !== preg_match( '/^[0-9a-f]{64}$/', $key ) ) {
			return '';
		}

		return $dir . '/' . $document_id . '-' . hash_hmac( 'sha256', $key, self::secret() ) . '.pdf';
	}

	/**
	 * Random, made once, kept in the database rather than beside the files.
	 * A new secret only means the kept files are made again.
	 */
	private static function secret(): string {
		$secret = (string) get_option( self::SECRET, '' );

		if ( strlen( $secret ) < 32 ) {
			$secret = wp_generate_password( 64, false, false );
			update_option( self::SECRET, $secret, false );

			// Files named the old way would never be asked for again: they go now.
			$uploads = wp_get_upload_dir();

			foreach ( glob( trailingslashit( (string) $uploads['basedir'] ) . 'polite-reminder/pdf/*.pdf' ) ?: [] as $file ) {
				wp_delete_file( $file );
			}
		}

		return $secret;
	}

	private function dir(): string {
		$uploads = wp_get_upload_dir();

		if ( ! empty( $uploads['error'] ) ) {
			return '';
		}

		$dir = trailingslashit( (string) $uploads['basedir'] ) . 'polite-reminder/pdf';

		if ( ! wp_mkdir_p( $dir ) ) {
			return '';
		}

		// Inside uploads, which is served: closed off as WordPress closes its own.
		foreach ( [
			'index.php' => "<?php\n// Silence is golden.\n",
			'.htaccess' => "<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nDeny from all\n</IfModule>\n",
		] as $name => $guard ) {
			if ( ! file_exists( $dir . '/' . $name ) ) {
				file_put_contents( $dir . '/' . $name, $guard ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			}
		}

		return $dir;
	}
}
