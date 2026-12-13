<?php
/**
 * The markup the plugin draws for itself, as an allowlist for wp_kses().
 *
 * @package PoliteReminder
 */

declare( strict_types=1 );

namespace PoliteReminder\Support;

defined( 'ABSPATH' ) || exit;

/**
 * Every piece of markup the plugin builds before printing it — a form
 * control, a chart, a section of the client's page, what a filter hands
 * back — is printed through wp_kses() with this list, so it is escaped at
 * the point of output however it was put together.
 *
 * It is what a post may hold, plus what the plugin's own screens are made
 * of: forms and their controls, dialogs and templates, and the inline SVG of
 * its icons and charts. Every tag takes the attributes a page of the plugin
 * hangs behaviour and accessibility on (data-*, the aria-* it uses, hidden,
 * tabindex and the rest), and nothing takes an event handler.
 *
 * Not for anything a person typed: a line's description and the settings'
 * rich text go through RichText's much shorter list.
 */
final class Html {

	/**
	 * Built once a request.
	 *
	 * @var array<string, array<string, bool>>|null
	 */
	private static ?array $allowed = null;

	/**
	 * Attributes every tag on the list may carry.
	 */
	private const GLOBAL = [
		'class',
		'id',
		'style',
		'title',
		'role',
		'hidden',
		'tabindex',
		'lang',
		'dir',
		'data-*',
		'contenteditable',
		'spellcheck',
		'autocapitalize',
		'inputmode',
		'enterkeyhint',
		'draggable',
		'translate',
		'aria-activedescendant',
		'aria-autocomplete',
		'aria-busy',
		'aria-checked',
		'aria-controls',
		'aria-current',
		'aria-describedby',
		'aria-disabled',
		'aria-expanded',
		'aria-haspopup',
		'aria-hidden',
		'aria-invalid',
		'aria-label',
		'aria-labelledby',
		'aria-live',
		'aria-modal',
		'aria-multiline',
		'aria-orientation',
		'aria-placeholder',
		'aria-pressed',
		'aria-readonly',
		'aria-required',
		'aria-selected',
		'aria-sort',
		'aria-valuemax',
		'aria-valuemin',
		'aria-valuenow',
		'aria-valuetext',
	];

	/**
	 * What an SVG shape is painted with.
	 */
	private const PAINT = [
		'fill',
		'fill-opacity',
		'fill-rule',
		'clip-rule',
		'clip-path',
		'stroke',
		'stroke-width',
		'stroke-linecap',
		'stroke-linejoin',
		'stroke-dasharray',
		'stroke-dashoffset',
		'stroke-miterlimit',
		'stroke-opacity',
		'opacity',
		'transform',
		'vector-effect',
		'shape-rendering',
		'pathlength',
	];

	/**
	 * @return array<string, array<string, bool>>
	 */
	public static function allowed(): array {
		if ( null !== self::$allowed ) {
			return self::$allowed;
		}

		$own = [
			'form'           => [ 'action', 'method', 'enctype', 'accept-charset', 'novalidate', 'target', 'name', 'autocomplete' ],
			'input'          => [
				'type',
				'name',
				'value',
				'checked',
				'disabled',
				'readonly',
				'required',
				'placeholder',
				'min',
				'max',
				'step',
				'minlength',
				'maxlength',
				'size',
				'pattern',
				'autocomplete',
				'autofocus',
				'form',
				'list',
				'multiple',
				'accept',
				'capture',
				'alt',
				'src',
				'width',
				'height',
				'formaction',
				'formmethod',
				'formenctype',
				'formnovalidate',
				'formtarget',
			],
			'select'         => [ 'name', 'multiple', 'disabled', 'required', 'size', 'form', 'autocomplete', 'autofocus' ],
			'option'         => [ 'value', 'selected', 'disabled', 'label' ],
			'optgroup'       => [ 'label', 'disabled' ],
			'textarea'       => [ 'name', 'rows', 'cols', 'placeholder', 'disabled', 'readonly', 'required', 'minlength', 'maxlength', 'wrap', 'form', 'autocomplete', 'autofocus' ],
			'button'         => [ 'type', 'name', 'value', 'form', 'disabled', 'autofocus', 'formaction', 'formmethod', 'formenctype', 'formnovalidate', 'formtarget', 'popovertarget', 'popovertargetaction' ],
			'label'          => [ 'for', 'form' ],
			'fieldset'       => [ 'disabled', 'form', 'name' ],
			'legend'         => [],
			'output'         => [ 'for', 'form', 'name' ],
			'datalist'       => [],
			'progress'       => [ 'value', 'max' ],
			'meter'          => [ 'value', 'min', 'max', 'low', 'high', 'optimum' ],
			'template'       => [],
			'noscript'       => [],
			'dialog'         => [ 'open', 'closedby' ],
			'details'        => [ 'open', 'name' ],
			'summary'        => [],
			'time'           => [ 'datetime' ],
			'a'              => [ 'href', 'target', 'rel', 'download', 'hreflang', 'type' ],
			'img'            => [ 'src', 'srcset', 'sizes', 'alt', 'width', 'height', 'loading', 'decoding', 'fetchpriority' ],
			'table'          => [ 'cellspacing', 'cellpadding', 'border', 'width' ],
			'td'             => [ 'colspan', 'rowspan', 'headers', 'align', 'width' ],
			'th'             => [ 'colspan', 'rowspan', 'headers', 'scope', 'align', 'width', 'abbr' ],
			'col'            => [ 'span', 'width' ],
			'colgroup'       => [ 'span' ],
			'ol'             => [ 'start', 'reversed', 'type' ],
			'li'             => [ 'value' ],

			'svg'            => [ 'xmlns', 'viewbox', 'width', 'height', 'x', 'y', 'preserveaspectratio', 'focusable', 'overflow', 'version' ],
			'g'              => [],
			'path'           => [ 'd' ],
			'circle'         => [ 'cx', 'cy', 'r' ],
			'ellipse'        => [ 'cx', 'cy', 'rx', 'ry' ],
			'rect'           => [ 'x', 'y', 'width', 'height', 'rx', 'ry' ],
			'line'           => [ 'x1', 'y1', 'x2', 'y2' ],
			'polyline'       => [ 'points' ],
			'polygon'        => [ 'points' ],
			'text'           => [ 'x', 'y', 'dx', 'dy', 'text-anchor', 'dominant-baseline', 'font-size', 'font-weight', 'font-family' ],
			'tspan'          => [ 'x', 'y', 'dx', 'dy', 'text-anchor', 'dominant-baseline', 'font-size', 'font-weight', 'font-family' ],
			'title'          => [],
			'desc'           => [],
			'defs'           => [],
			'lineargradient' => [ 'x1', 'y1', 'x2', 'y2', 'gradientunits', 'gradienttransform' ],
			'radialgradient' => [ 'cx', 'cy', 'r', 'fx', 'fy', 'gradientunits', 'gradienttransform' ],
			'stop'           => [ 'offset', 'stop-color', 'stop-opacity' ],
			'clippath'       => [ 'clippathunits' ],
		];

		$svg = [ 'svg', 'g', 'path', 'circle', 'ellipse', 'rect', 'line', 'polyline', 'polygon', 'text', 'tspan' ];

		$tags = wp_kses_allowed_html( 'post' );

		foreach ( $own as $tag => $attributes ) {
			if ( in_array( $tag, $svg, true ) ) {
				$attributes = array_merge( $attributes, self::PAINT );
			}

			$tags[ $tag ] = array_merge( is_array( $tags[ $tag ] ?? null ) ? $tags[ $tag ] : [], array_fill_keys( $attributes, true ) );
		}

		$global = array_fill_keys( self::GLOBAL, true );

		foreach ( $tags as $tag => $attributes ) {
			$tags[ $tag ] = array_merge( is_array( $attributes ) ? $attributes : [], $global );
		}

		self::$allowed = $tags;

		return $tags;
	}
}
