/**
 * The logo picker.
 *
 * Nothing here writes the image anywhere — it only records which attachment
 * was chosen. The document renders it from that id, so replacing the file in
 * the media library replaces it on every document, and deleting the file does
 * not leave a broken URL baked into a setting.
 */
( function ( $ ) {
	'use strict';

	$( function () {
		var config = window.PoliteReminderSettings || {};
		var field = document.getElementById( 'pr-logo-id' );
		var preview = document.getElementById( 'pr-logo-preview' );
		var choose = document.getElementById( 'pr-logo-choose' );
		var remove = document.getElementById( 'pr-logo-remove' );
		var frame;

		if ( ! field || ! choose || ! window.wp || ! window.wp.media ) {
			return;
		}

		choose.addEventListener( 'click', function () {
			// Built once and reopened, so it remembers where you were.
			if ( ! frame ) {
				frame = window.wp.media( {
					title: config.title || 'Choose a logo',
					button: { text: config.button || 'Use this logo' },
					library: { type: 'image' },
					multiple: false
				} );

				frame.on( 'select', function () {
					var image = frame.state().get( 'selection' ).first().toJSON();
					var url = image.sizes && image.sizes.medium ? image.sizes.medium.url : image.url;

					field.value = image.id;
					preview.innerHTML = '';

					var img = document.createElement( 'img' );
					img.src = url;
					img.alt = '';
					preview.appendChild( img );

					if ( remove ) {
						remove.hidden = false;
					}
				} );
			}

			frame.open();
		} );

		if ( remove ) {
			remove.addEventListener( 'click', function () {
				field.value = '0';
				preview.innerHTML = '';

				var empty = document.createElement( 'span' );
				empty.className = 'pr-logo-empty';
				empty.textContent = preview.getAttribute( 'data-empty' ) || 'No logo yet';
				preview.appendChild( empty );

				remove.hidden = true;
			} );
		}
	} );

	/*
	 * A link that points at a panel opens it. Core remembers collapsed
	 * panels per user, so Getting started's link to Test Notifications could
	 * land on a closed box with nothing to see.
	 */
	if ( window.location.hash ) {
		var target = document.getElementById( window.location.hash.slice( 1 ) );

		if ( target && target.classList.contains( 'postbox' ) && target.classList.contains( 'closed' ) ) {
			target.classList.remove( 'closed' );

			var toggle = target.querySelector( '.handlediv' );

			if ( toggle ) {
				toggle.setAttribute( 'aria-expanded', 'true' );
			}

			target.scrollIntoView();
		}
	}

	/*
	 * The sample amount under the separators, redrawn as the fields change.
	 *
	 * The same rules as Money::formatting(): an empty symbol falls back to
	 * the currency's own; the two separators are decided together, so both
	 * empty means the locale's pair while one filled in makes the other's
	 * emptiness deliberate. The sample is 1,234,567.89 held to the
	 * currency's places and shown to however many the site asks for.
	 */
	var sample = document.querySelector( '.pr-money-sample' );

	function redrawSample() {
		var field = function ( id ) {
			var el = document.getElementById( id );

			return el ? el.value : '';
		};

		var held = parseInt( sample.getAttribute( 'data-exponent' ), 10 ) || 0;
		var asked = field( 'currency_decimals' );
		var places = '' === asked ? held : Math.max( 0, Math.min( 4, parseInt( asked, 10 ) || 0 ) );

		var decimal = field( 'decimal_separator' );
		var thousands = field( 'thousand_separator' );
		var chosen = '' !== decimal || '' !== thousands;

		if ( ! chosen ) {
			decimal = sample.getAttribute( 'data-decimal' ) || '.';
			thousands = sample.getAttribute( 'data-thousands' ) || '';
		} else if ( '' === decimal ) {
			decimal = '.';
		}

		var fixed = ( 123456789 / Math.pow( 10, held ) ).toFixed( places ).split( '.' );
		var whole = fixed[ 0 ].replace( /\B(?=(\d{3})+(?!\d))/g, thousands );
		var number = fixed[ 1 ] ? whole + decimal + fixed[ 1 ] : whole;

		var symbol = field( 'currency_symbol' ).trim() || sample.getAttribute( 'data-symbol' ) || '';

		sample.textContent = 'after' === field( 'currency_position' )
			? number + ' ' + symbol
			: symbol + number;
	}

	if ( sample ) {
		[ 'currency_symbol', 'currency_position', 'decimal_separator', 'thousand_separator', 'currency_decimals' ]
			.forEach( function ( id ) {
				var el = document.getElementById( id );

				if ( el ) {
					el.addEventListener( 'input', redrawSample );
					el.addEventListener( 'change', redrawSample );
				}
			} );
	}

	/*
	 * The tax list: one row per tax, cloned and removed in place.
	 *
	 * A new row is a copy of the last one with its answers cleared and its id
	 * zeroed — an id of zero is how the save tells a new tax from a saved one.
	 * The last row is never removed, only emptied: the panel needs one row to
	 * copy, and a cleared row saves as no taxes anyway.
	 */
	document.addEventListener( 'click', function ( event ) {
		var add = event.target.closest( '.pr-tax-add' );

		if ( add ) {
			var list = document.querySelector( '.pr-tax-rates' );
			var last = list ? list.querySelector( '.pr-tax-rate:last-child' ) : null;

			if ( last ) {
				var row = last.cloneNode( true );

				row.querySelectorAll( 'input' ).forEach( function ( input ) {
					input.value = input.name === 'tax_id[]' ? '0' : '';
				} );

				list.appendChild( row );
				row.querySelector( 'input[name="tax_name[]"]' ).focus();
			}

			return;
		}

		var remove = event.target.closest( '.pr-tax-remove' );

		if ( ! remove ) {
			return;
		}

		var target = remove.closest( '.pr-tax-rate' );
		var rows = document.querySelectorAll( '.pr-tax-rate' );

		if ( rows.length > 1 ) {
			target.remove();

			return;
		}

		target.querySelectorAll( 'input' ).forEach( function ( input ) {
			input.value = input.name === 'tax_id[]' ? '0' : '';
		} );
	} );
}( jQuery ) );

/**
 * The state and ZIP code labels in Company Info, renamed for the country as
 * it is picked — a county and a postcode for Britain, a province and a
 * postal code for Canada — from the words the country select carries.
 */
( function () {
	'use strict';

	var country = document.getElementById( 'business_country' );

	if ( ! country || ! country.dataset.prAddressLabels ) {
		return;
	}

	var words = JSON.parse( country.dataset.prAddressLabels );

	function rename( field, list ) {
		var label = document.querySelector( 'label[for="' + field + '"]' );

		if ( label ) {
			label.textContent = list[ country.value ] || list[ '' ];
		}
	}

	country.addEventListener( 'change', function () {
		rename( 'business_region', words.region );
		rename( 'business_postcode', words.postcode );
	} );
}() );
