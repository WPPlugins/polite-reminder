<?php
/**
 * @package PoliteReminder
 */

declare( strict_types=1 );

namespace PoliteReminder\Pdf;

defined( 'ABSPATH' ) || exit;

/**
 * The renderer could not produce a file.
 *
 * Its own type so the callers can tell "this document cannot be rendered"
 * apart from every other RuntimeException that might come out of a library,
 * and answer it with a message rather than a white screen.
 */
final class RenderFailed extends \RuntimeException {}
