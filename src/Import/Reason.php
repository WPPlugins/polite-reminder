<?php
/**
 * Why a record was left out of an import, or changed on its way in.
 *
 * A reason is said in a sentence about the one record, for the report's
 * file; this is the same thing as a word, so a screen can count how many
 * records share it without reading the sentences.
 *
 * @package PoliteReminder
 */

declare( strict_types=1 );

namespace PoliteReminder\Import;

defined( 'ABSPATH' ) || exit;

final class Reason {

	/* Not imported. */

	/** In the other system's trash. */
	public const TRASH = 'trash';

	/** A payment the other system did not count as money received. */
	public const NOT_COUNTED = 'not_counted';

	/** A payment for a document that is not imported. */
	public const NO_DOCUMENT = 'no_document';

	/** A figure that could not be read. */
	public const UNREADABLE = 'unreadable';

	/** It could not be saved. */
	public const FAILED = 'failed';

	/** Left out by the source, for a reason of its own. */
	public const LEFT_OUT = 'left_out';

	/* Imported, with a change. */

	/** Its client was not found: filed under the stand-in client. */
	public const NO_CLIENT = 'no_client';

	/** Its total here differs from the total the other system stored. */
	public const TOTAL = 'total';

	/** Counted as paid there with a balance: a payment added for the balance. */
	public const SETTLED = 'settled';

	/** Counted paid with no lines: given one line for what was paid. */
	public const NO_LINES = 'no_lines';

	/** More paid than it comes to, as it was in the source: imported as it was, and listed. */
	public const OVERPAID = 'overpaid';

	/** The reasons a record is not imported, in the order a report lists them. */
	public const NOT_IMPORTED = [ self::TRASH, self::NOT_COUNTED, self::NO_DOCUMENT, self::UNREADABLE, self::FAILED, self::LEFT_OUT ];

	/** The changes made to a record that is imported. */
	public const CHANGED = [ self::NO_CLIENT, self::TOTAL, self::SETTLED, self::NO_LINES, self::OVERPAID ];
}
