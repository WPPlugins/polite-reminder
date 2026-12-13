<?php
/**
 * A colour setting that shows what it is until it is changed.
 *
 * @package PoliteReminder
 */

declare( strict_types=1 );

namespace PoliteReminder\Admin;

use PoliteReminder\Support\Colour;
use WP_Customize_Setting;

defined( 'ABSPATH' ) || exit;

/*
 * Its own file, loaded when the Customizer asks for it: the class it extends
 * exists only while the Customizer is running.
 */

/**
 * Stored as '' — "the default" — but shown as the colour that default is.
 *
 * A colour stored as nothing drew an empty swatch, so every control looked
 * grey and said nothing about the page. The stored value stays '' so the
 * accent keeps following the template and the buttons keep following the
 * accent; the control is simply told what that comes to right now, and a
 * choice that lands on it is stored as '' again.
 */
final class ColourSetting extends WP_Customize_Setting {

	/** The stored colour, normalised; the default when nothing usable is stored. */
	public function value() {
		$stored = Colour::normalise( (string) parent::value() );

		return '' !== $stored ? $stored : (string) $this->default;
	}

	/** @param mixed $value */
	public function sanitize( $value ) {
		$colour = Colour::normalise( (string) $value );

		return $colour === (string) $this->default ? '' : $colour;
	}
}
