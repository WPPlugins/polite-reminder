<?php
/**
 * The bundled renderer.
 *
 * @package PoliteReminder
 */

declare( strict_types=1 );

namespace PoliteReminder\Pdf;

use PoliteReminder\Vendor\Dompdf\Dompdf;
use PoliteReminder\Vendor\Dompdf\Options;

defined( 'ABSPATH' ) || exit;

/**
 * Dompdf, configured to be safe to point at a document.
 *
 * Every option below that says "false" is switched off deliberately, and the
 * reason is the same each time: this renders a document whose contents came
 * from a form, and an add-on may print what a client typed into the page.
 * A renderer is a small browser. A small browser
 * running on the server, allowed to fetch URLs, is a way to ask the server to
 * fetch things on somebody else's behalf — including addresses only the server
 * can reach. It is switched off, and the one remote thing a document legitimately
 * needs, the letterhead, is read from disk and carried inside the markup.
 */
final class DompdfRenderer implements Renderer {

	/**
	 * Where the engine is allowed to read from: nowhere.
	 *
	 * Dompdf resolves relative paths and file:// URLs against this. The
	 * document carries its own images as data URIs and its own CSS inline, so
	 * there is nothing left for it to open — and the empty directory says so
	 * in a way a comment cannot.
	 */
	private function chroot(): array {
		$own = [
			plugin_dir_path( \PoliteReminder\PLUGIN_FILE ) . 'src/Pdf/nothing',
			// And the bundled faces, which the stylesheet names by path.
			plugin_dir_path( \PoliteReminder\PLUGIN_FILE ) . 'assets/fonts',
		];

		/**
		 * Filters the directories of fonts the PDF engine may read, beside
		 * the plugin's own, for an add-on with a face of its own. Each has to be a directory
		 * that exists: anything else is left out, so this cannot be used to
		 * name a file or a place that is not there.
		 *
		 * @param string[] $directories Absolute paths.
		 */
		$more = array_filter(
			array_map( 'strval', (array) apply_filters( 'polite_reminder_pdf_font_directories', [] ) ),
			static fn( string $directory ): bool => '' !== $directory && is_dir( $directory )
		);

		return array_values( array_unique( array_merge( $own, $more ) ) );
	}

	public function available(): bool {
		return class_exists( Dompdf::class )
			&& extension_loaded( 'mbstring' )
			&& extension_loaded( 'dom' );
	}

	/**
	 * How far up from the bottom edge of the paper the running foot sits.
	 *
	 * Inside the page margin, which is 16mm, so it is under the document
	 * rather than in it. In points, because that is what the canvas counts in.
	 */
	private const FOOT_FROM_BOTTOM = 30.0;

	public function render( string $html, string $foot = '', string $css = '' ): string {
		if ( ! $this->available() ) {
			throw new RenderFailed( 'The PDF engine is not installed on this server.' );
		}

		$options = new Options();
		$options->set( 'isRemoteEnabled', false );
		$options->set( 'isJavascriptEnabled', false );
		$options->set( 'isPhpEnabled', false );
		$options->set( 'chroot', $this->chroot() );
		$options->set( 'defaultPaperSize', 'a4' );
		$options->set( 'defaultMediaType', 'print' );

		/*
		 * DejaVu, not Helvetica. The engine's built-in fonts are the fourteen
		 * PDF core ones, which are Latin-1 and would render a Greek client's
		 * name, or a Polish street, as a row of question marks on their own
		 * quotation. DejaVu ships with the engine and covers Latin, Greek and
		 * Cyrillic; it is embedded in the file, so it also renders the same on
		 * a machine that has never heard of it.
		 */
		$options->set( 'defaultFont', 'DejaVu Sans' );

		/*
		 * Somewhere writable for the font cache. The engine's own directory is
		 * inside the plugin, which on a well-run site is not writable — and a
		 * renderer that fails because it could not cache a font is a renderer
		 * that fails on exactly the hosts that were set up properly.
		 */
		$cache = $this->font_cache();

		$options->set( 'fontDir', $cache );
		$options->set( 'fontCache', $cache );

		$options->set( 'tempDir', get_temp_dir() );

		/*
		 * Room to work. A long invoice takes far more memory and time than
		 * the page around it, and on small hosting the defaults ran out part
		 * way, which is a fatal error no catch reaches — a blank page. Raised
		 * the way WordPress raises them for its own image work, only for
		 * this request; a host that forbids it is no worse off.
		 */
		wp_raise_memory_limit( 'polite_reminder_pdf' );

		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 120 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, Squiz.PHP.DiscouragedFunctions.Discouraged -- disabled on some hosts, and a warning would end up in the file.
		}

		$engine = new Dompdf( $options );
		// The page's own @page rule says the same for a document; a sheet an add-on prints has none.
		$engine->setPaper( \PoliteReminder\Support\Settings::paper(), 'portrait' );

		try {
			$engine->loadHtml( $html, 'UTF-8' );

			if ( '' !== $css ) {
				$engine->getCss()->load_css( $css );
			}

			$engine->render();

			if ( '' !== $foot ) {
				$this->stamp_foot( $engine, $foot );
			}

			$pdf = $engine->output();
		} catch ( \Throwable $e ) {
			throw new RenderFailed( 'The document could not be rendered: ' . esc_html( $e->getMessage() ) );
		}

		if ( null === $pdf || '' === $pdf || ! str_starts_with( $pdf, '%PDF' ) ) {
			throw new RenderFailed( 'The renderer produced something that is not a PDF.' );
		}

		return $pdf;
	}

	/**
	 * Write the running foot onto every sheet.
	 *
	 * Drawn on the canvas rather than laid out in the markup, and the reason is
	 * the page count. CSS has counter(page) and counter(pages); this engine
	 * fills in the first and returns zero for the second, because when it lays
	 * out sheet one it does not yet know how many there will be. The canvas is
	 * written to after the whole document is paginated, which is the only point
	 * at which the answer exists.
	 *
	 * It also avoids a second problem: a position:fixed element pulled down
	 * into the page margin reads to this engine as content past the bottom of
	 * the sheet, and it obligingly adds sheets to hold it — a two-page estimate
	 * came out as fourteen.
	 */
	private function stamp_foot( Dompdf $engine, string $foot ): void {
		$canvas = $engine->getCanvas();
		$width  = (float) $canvas->get_width();
		$height = (float) $canvas->get_height();

		$font = $engine->getFontMetrics()->getFont( 'DejaVu Sans' );

		if ( null === $font ) {
			return;
		}

		$margin = 45.4; // 16mm, the page margin, in points.
		$at     = $height - self::FOOT_FROM_BOTTOM;
		$grey   = [ 0.6, 0.64, 0.69 ];
		$points = 7.0;

		$canvas->page_line( $margin, $at - 6, $width - $margin, $at - 6, [ 0.87, 0.89, 0.92 ], 0.5 );

		/*
		 * Two halves, so the document's name sits at the left margin and the
		 * sheet number at the right one. page_text substitutes the count for
		 * {PAGE_NUM} and {PAGE_COUNT} as it writes each sheet; the right-hand
		 * half is placed by measuring the widest it can get to, since the text
		 * is not known until then — "9 / 9" is wider than "1 / 9".
		 */
		[ $what, $sheets ] = $this->foot_halves( $foot );

		$canvas->page_text( $margin, $at, $what, $font, $points, $grey );

		if ( '' === $sheets ) {
			return;
		}

		$widest = $engine->getFontMetrics()->getTextWidth(
			str_replace( [ '{PAGE_NUM}', '{PAGE_COUNT}' ], '00', $sheets ),
			$font,
			$points
		);

		$canvas->page_text( $width - $margin - $widest, $at, $sheets, $font, $points, $grey );
	}

	/**
	 * The foot, split into what goes left and what goes right.
	 *
	 * @return array{0: string, 1: string}
	 */
	private function foot_halves( string $foot ): array {
		$foot = str_replace( [ '{page}', '{pages}' ], [ '{PAGE_NUM}', '{PAGE_COUNT}' ], $foot );

		if ( ! str_contains( $foot, '|' ) ) {
			return [ $foot, '' ];
		}

		[ $left, $right ] = explode( '|', $foot, 2 );

		return [ trim( $left ), trim( $right ) ];
	}

	/**
	 * A writable directory for the embedded fonts: the plugin's own folder in
	 * uploads, or the system's temporary one where uploads cannot be written.
	 * Never the engine's own, which is inside the plugin.
	 */
	private function font_cache(): string {
		$uploads = wp_get_upload_dir();
		$temp    = untrailingslashit( get_temp_dir() );

		if ( ! empty( $uploads['error'] ) ) {
			return $temp;
		}

		$dir = trailingslashit( (string) $uploads['basedir'] ) . 'polite-reminder/fonts';

		if ( ! wp_mkdir_p( $dir ) ) {
			return $temp;
		}

		/*
		 * The font cache holds .ttf and .ufm files under predictable names. It
		 * is inside uploads, which is served, so it is closed off the same way
		 * WordPress closes its own private directories.
		 */
		$guard = $dir . '/index.php';

		if ( ! file_exists( $guard ) ) {
			file_put_contents( $guard, "<?php\n// Silence is golden.\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		}

		return $dir;
	}
}
