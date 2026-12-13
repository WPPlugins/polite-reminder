/**
 * The document, answering the Customizer as it is changed.
 *
 * The colours and the faces need no reload. Each colour is turned into the
 * tints the page derives from it — the lift, the soft tint, the edge, the
 * readable ink — with the same arithmetic as Support\Colour, so what the
 * preview shows is what the page will show. Everything else (template,
 * logo, the names) reloads the preview, which the Customizer does on its
 * own.
 */
( function ( api ) {
	'use strict';

	var config = window.PoliteReminderCustomize || {};
	var root = document.documentElement;

	function rgb( hex ) {
		var h = hex.replace( '#', '' );

		if ( h.length === 3 ) {
			h = h[ 0 ] + h[ 0 ] + h[ 1 ] + h[ 1 ] + h[ 2 ] + h[ 2 ];
		}

		return [ parseInt( h.slice( 0, 2 ), 16 ), parseInt( h.slice( 2, 4 ), 16 ), parseInt( h.slice( 4, 6 ), 16 ) ];
	}

	function hex( channels ) {
		return '#' + channels.map( function ( c ) {
			var s = Math.round( Math.max( 0, Math.min( 255, c ) ) ).toString( 16 );

			return s.length === 1 ? '0' + s : s;
		} ).join( '' );
	}

	function mix( base, with_, weight ) {
		var a = rgb( base );
		var b = rgb( with_ );

		return hex( [ 0, 1, 2 ].map( function ( i ) {
			return a[ i ] * ( 1 - weight ) + b[ i ] * weight;
		} ) );
	}

	function hsl( colour ) {
		var c = rgb( colour ).map( function ( v ) { return v / 255; } );
		var r = c[ 0 ];
		var g = c[ 1 ];
		var b = c[ 2 ];
		var max = Math.max( r, g, b );
		var min = Math.min( r, g, b );
		var light = ( max + min ) / 2;
		var delta = max - min;
		var sat;
		var hue;

		if ( delta === 0 ) {
			return [ 0, 0, light ];
		}

		sat = delta / ( 1 - Math.abs( 2 * light - 1 ) );

		if ( max === r ) {
			hue = ( ( g - b ) / delta ) % 6;
		} else if ( max === g ) {
			hue = ( b - r ) / delta + 2;
		} else {
			hue = ( r - g ) / delta + 4;
		}

		hue *= 60;

		return [ hue < 0 ? hue + 360 : hue, sat, light ];
	}

	function fromHsl( hue, sat, light ) {
		var c = ( 1 - Math.abs( 2 * light - 1 ) ) * sat;
		var x = c * ( 1 - Math.abs( ( ( hue / 60 ) % 2 ) - 1 ) );
		var m = light - c / 2;
		var p;

		if ( hue < 60 ) { p = [ c, x, 0 ]; } else if ( hue < 120 ) { p = [ x, c, 0 ]; } else if ( hue < 180 ) { p = [ 0, c, x ]; } else if ( hue < 240 ) { p = [ 0, x, c ]; } else if ( hue < 300 ) { p = [ x, 0, c ]; } else { p = [ c, 0, x ]; }

		return hex( p.map( function ( v ) { return ( v + m ) * 255; } ) );
	}

	function atLightness( colour, light ) {
		var parts = hsl( colour );

		return fromHsl( parts[ 0 ], parts[ 1 ], Math.max( 0, Math.min( 1, light ) ) );
	}

	function luminance( colour ) {
		var c = rgb( colour ).map( function ( v ) {
			var part = v / 255;

			return part <= 0.03928 ? part / 12.92 : Math.pow( ( part + 0.055 ) / 1.055, 2.4 );
		} );

		return 0.2126 * c[ 0 ] + 0.7152 * c[ 1 ] + 0.0722 * c[ 2 ];
	}

	function contrast( a, b ) {
		var one = luminance( a );
		var two = luminance( b );

		return ( Math.max( one, two ) + 0.05 ) / ( Math.min( one, two ) + 0.05 );
	}

	function readableOn( colour, background ) {
		var towards = luminance( background ) > 0.5 ? '#000000' : '#ffffff';
		var step;
		var candidate;

		for ( step = 0; step <= 20; step++ ) {
			candidate = mix( colour, towards, step * 0.05 );

			if ( contrast( candidate, background ) >= 4.5 ) {
				return candidate;
			}
		}

		return towards;
	}

	function readableInk( background ) {
		return contrast( background, '#ffffff' ) >= contrast( background, '#131822' ) ? '#ffffff' : '#131822';
	}

	var hexColour = new RegExp( '^#[0-9a-fA-F]{6}$' );

	function isColour( value ) {
		return hexColour.test( value || '' );
	}

	function set( element, name, value ) {
		if ( value ) {
			element.style.setProperty( name, value );
		} else {
			element.style.removeProperty( name );
		}
	}

	/*
	 * Each colour, and what the page derives from it. The accent has a
	 * default the template supplies; the others fall back to the
	 * stylesheet's own when cleared, by having their properties removed.
	 */
	var painters = {
		accent: function ( accent ) {
			var ink;

			if ( ! isColour( accent ) ) {
				accent = ( config.accents || {} )[ config.template ] || '#2f4a7d';
			}

			ink = readableInk( accent );

			set( root, '--doc-accent', accent );
			set( root, '--doc-accent-lift', mix( accent, '#ffffff', 0.15 ) );
			set( root, '--doc-accent-soft', atLightness( accent, 0.94 ) );
			set( root, '--doc-accent-edge', atLightness( accent, 0.82 ) );
			set( root, '--doc-accent-ink', readableOn( accent, '#ffffff' ) );
			set( root, '--doc-on-accent', ink );
			set( root, '--doc-on-accent-soft', mix( ink, accent, 0.28 ) );
		},
		button: function ( colour ) {
			var on = isColour( colour );

			set( root, '--doc-button', on ? colour : '' );
			set( root, '--doc-button-lift', on ? mix( colour, '#ffffff', 0.15 ) : '' );
			set( root, '--doc-on-button', on ? readableInk( colour ) : '' );
		},
		tool: function ( colour ) {
			var on = isColour( colour );

			set( root, '--doc-tool', on ? colour : '' );
			set( root, '--doc-tool-edge', on ? mix( colour, '#22262d', 0.5 ) : '' );
			set( root, '--doc-tool-soft', on ? mix( colour, '#22262d', 0.86 ) : '' );
		},
		page: function ( colour ) {
			var on = isColour( colour );

			set( document.body, '--doc-page', on ? colour : '' );
			set( document.body, '--doc-page-glow', on ? mix( colour, '#ffffff', 0.5 ) : '' );
		},
		open: function ( colour ) {
			set( root, '--doc-open-line', isColour( colour ) ? atLightness( colour, 0.86 ) : '' );
		},
		yes: function ( colour ) { state( 'yes', colour ); },
		no: function ( colour ) { state( 'no', colour ); },
		warn: function ( colour ) { state( 'warn', colour ); }
	};

	function state( name, colour ) {
		var on = isColour( colour );

		set( root, '--doc-' + name, on ? colour : '' );
		set( root, '--doc-' + name + '-soft', on ? atLightness( colour, 0.95 ) : '' );
		set( root, '--doc-' + name + '-line', on ? atLightness( colour, 0.86 ) : '' );
		set( root, '--doc-' + name + '-edge', on ? atLightness( colour, 0.82 ) : '' );
	}

	Object.keys( painters ).forEach( function ( place ) {
		api( config.option + '[colour_' + place + ']', function ( setting ) {
			setting.bind( painters[ place ] );
		} );
	} );

	api( config.option + '[document_font]', function ( setting ) {
		setting.bind( function ( font ) {
			set( root, '--doc-font', ( config.fonts || {} )[ font ] || '' );
		} );
	} );

	( config.places || [] ).forEach( function ( place ) {
		api( config.option + '[font_' + place + ']', function ( setting ) {
			setting.bind( function ( font ) {
				set( root, '--doc-font-' + place, ( config.fonts || {} )[ font ] || '' );
			} );
		} );
	} );
}( window.wp.customize ) );
