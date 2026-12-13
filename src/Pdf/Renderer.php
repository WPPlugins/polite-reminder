<?php
/**
 * Turning a page of markup into a PDF.
 *
 * @package PoliteReminder
 */

declare( strict_types=1 );

namespace PoliteReminder\Pdf;

defined( 'ABSPATH' ) || exit;

/**
 * An engine that renders HTML to PDF bytes.
 *
 * An interface for one implementation, which is usually a smell. It is here
 * because the choice of engine is the part of this most likely to change and
 * the part hardest to change late. A bundled pure-PHP renderer is the only
 * kind that can be assumed to work on a customer's hosting — no binaries, no
 * shell, no outbound requests — and it pays for that with a CSS engine from
 * 2011. A site that wants the browser's own typesetting will want to point
 * this at a rendering service instead, and that should be a class, not a
 * rewrite.
 */
interface Renderer {

	/**
	 * Whether this engine can run here at all.
	 *
	 * Asked before anything is offered to anybody, so a host missing an
	 * extension gets a page without a PDF button rather than a button that
	 * produces a stack trace.
	 */
	public function available(): bool;

	/**
	 * @param string $html A complete, standalone HTML document.
	 * @param string $foot A line to print at the foot of every sheet. May
	 *                     contain {page} and {pages}, which only the engine
	 *                     can fill in — nothing before this point knows how
	 *                     many sheets the document came to.
	 * @param string $css  The styles the document is set in, given to the
	 *                     engine beside the markup.
	 *
	 * @throws RenderFailed When the engine cannot produce a file.
	 */
	public function render( string $html, string $foot = '', string $css = '' ): string;
}
