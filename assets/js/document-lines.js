/**
 * The line editor: adding, removing, reordering, and totals as you type.
 *
 * The arithmetic here mirrors Totals.php exactly, in BigInt. It would have
 * been shorter to multiply a couple of floats and round the answer, and it
 * would have been wrong by a penny often enough to matter — and a preview that
 * disagrees with the figure the server saves is worse than no preview at all,
 * because it teaches people not to believe the screen.
 *
 * The server recalculates everything on save regardless. This is a preview,
 * not a source of truth, and nothing it computes is ever submitted.
 */
( function () {
	'use strict';

	var config = window.PoliteReminderLines || {};

	// What add-ons do to the totals before they are drawn; see filterSums().
	var sumFilters = [];

	// What add-ons say about whether a line counts; see filterCounts().
	var countFilters = [];

	// What add-ons say goes with a line when it is removed; see filterRemovalPrompt().
	var removalFilters = [];

	// Whether start() has run: before it there is nothing drawn to redraw.
	var started = false;

	// How many places an amount is held to, which the currency decides.
	var SCALE = parseInt( config.scale, 10 );

	if ( isNaN( SCALE ) ) {
		SCALE = 2;
	}

	// And how many are shown, which the site can ask to be fewer. The two
	// part company on a site that shows whole units.
	var PLACES = parseInt( config.exponent, 10 );

	if ( isNaN( PLACES ) ) {
		PLACES = SCALE;
	}

	var QUANTITY_SCALE = 4;
	var RATE_SCALE = 6;
	var PERCENT_SCALE = 4;

	/**
	 * Separators read the way Money::normalise_number() reads them, so the
	 * screen never shows a figure the save will not keep: both marks, and
	 * the rightmost is the point; one mark repeated is grouping in threes;
	 * one mark once before exactly three digits is the site's decimal point
	 * if it is the site's, and refused if not; otherwise a decimal point.
	 */
	function readSeparators( text ) {
		var mark = config.decimal || '.';
		var dots = ( text.match( /\./g ) || [] ).length;
		var commas = ( text.match( /,/g ) || [] ).length;
		var sign;

		text = text.replace( /_/g, '' );

		if ( dots > 0 && commas > 0 ) {
			var point = text.lastIndexOf( '.' ) > text.lastIndexOf( ',' ) ? '.' : ',';

			return text.split( '.' === point ? ',' : '.' ).join( '' ).replace( point, '.' );
		}

		if ( dots + commas > 1 ) {
			sign = dots > 0 ? '\\.' : ',';

			if ( ! new RegExp( '^[1-9]\\d{0,2}(' + sign + '\\d{3})+$' ).test( text ) ) {
				return null;
			}

			return text.replace( new RegExp( sign, 'g' ), '' );
		}

		if ( dots + commas === 1 ) {
			sign = dots > 0 ? '.' : ',';

			if ( sign !== mark && /^[1-9]\d{0,2}[.,]\d{3}$/.test( text ) ) {
				return null;
			}

			return text.replace( sign, '.' );
		}

		return text;
	}

	/**
	 * A decimal string as a scaled BigInt, or null if it is not a number.
	 */
	function scaled( value, places ) {
		var text = String( value == null ? '' : value ).trim();

		// The same tidying the server does: symbols and spaces are noise.
		text = text.replace( /[\s £$€¥]/g, '' );

		if ( text === '' ) {
			return 0n;
		}

		var negative = text.charAt( 0 ) === '-';
		text = text.replace( /^-/, '' );

		text = readSeparators( text );

		if ( null === text ) {
			return null;
		}

		if ( ! /^\d*(\.\d*)?$/.test( text ) || text === '' || text === '.' ) {
			return null;
		}

		var parts = text.split( '.' );
		var whole = parts[ 0 ] || '0';
		var digits = parts[ 1 ] || '';
		var fraction = digits.slice( 0, places );

		while ( fraction.length < places ) {
			fraction += '0';
		}

		// Rounded half away from zero, as the server and the database round
		// it: cut short, 2.33335 showed £583.33 and saved as £583.34.
		var result = BigInt( whole + fraction ) + ( digits.length > places && digits.charAt( places ) >= '5' ? 1n : 0n );

		return negative ? -result : result;
	}

	/**
	 * Divide, rounding half away from zero — as the server does.
	 */
	function divideRounded( numerator, denominator ) {
		if ( denominator === 0n ) {
			return 0n;
		}

		var negative = ( numerator < 0n ) !== ( denominator < 0n );
		var n = numerator < 0n ? -numerator : numerator;
		var d = denominator < 0n ? -denominator : denominator;

		var quotient = n / d;

		if ( ( n - quotient * d ) * 2n >= d ) {
			quotient += 1n;
		}

		return negative ? -quotient : quotient;
	}

	function pow10( places ) {
		return BigInt( '1' + '0'.repeat( places ) );
	}

	function percentOf( minor, percentScaled ) {
		return divideRounded( minor * percentScaled, 100n * pow10( PERCENT_SCALE ) );
	}

	/**
	 * Every figure one line contributes, in minor units.
	 */
	function lineTotals( fields ) {
		var quantity = scaled( fields.quantity, QUANTITY_SCALE );
		var rate = scaled( fields.rate, RATE_SCALE );

		if ( quantity === null || rate === null ) {
			return null;
		}

		// quantity x rate, then rounded once to minor units: the product
		// carries QUANTITY_SCALE + RATE_SCALE places, and minor units want
		// SCALE, so the divisor is the difference.
		var product = quantity * rate;
		var subtotal = divideRounded( product, pow10( QUANTITY_SCALE + RATE_SCALE - SCALE ) );

		var discount = 0n;

		// Toward nought on a credit line as on a charge, and a percentage held to 0-100, as the server does.
		if ( fields.discountType === 'percent' ) {
			var percent = scaled( fields.discountValue, PERCENT_SCALE );
			var hundred = 100n * pow10( PERCENT_SCALE );

			percent = percent === null || percent < 0n ? 0n : ( percent > hundred ? hundred : percent );
			discount = percentOf( subtotal, percent );
		} else if ( fields.discountType === 'amount' ) {
			var amount = scaled( fields.discountValue, SCALE );
			discount = amount === null ? 0n : ( amount < 0n ? -amount : amount );
			discount = subtotal < 0n ? -discount : discount;
		}

		var magnitude = subtotal < 0n ? -subtotal : subtotal;

		if ( ( discount < 0n ? -discount : discount ) > magnitude ) {
			discount = subtotal;
		}

		var afterDiscount = subtotal - discount;
		var taxRate = scaled( fields.taxRate, PERCENT_SCALE );

		if ( taxRate === null ) {
			taxRate = 0n;
		}

		var net = afterDiscount;
		var tax = percentOf( net, taxRate );
		var gross = net + tax;

		return { subtotal: subtotal, discount: discount, net: net, tax: tax, gross: gross };
	}

	/**
	 * Minor units as something to read, using the site's own separators.
	 */
	function money( minor ) {
		var negative = minor < 0n;
		var value = negative ? -minor : minor;

		// Held to SCALE places and shown to PLACES. Rounded rather than cut,
		// so a site showing whole units does not lose one on half of them.
		if ( PLACES < SCALE ) {
			value = divideRounded( value, pow10( SCALE - PLACES ) );
		} else if ( PLACES > SCALE ) {
			value = value * pow10( PLACES - SCALE );
		}

		var digits = value.toString().padStart( PLACES + 1, '0' );

		var whole = PLACES === 0 ? digits : digits.slice( 0, -PLACES );
		var fraction = PLACES === 0 ? '' : digits.slice( -PLACES );

		// An empty separator is an answer — no grouping — so it cannot be
		// written `config.thousands || ','`, which puts the comma back.
		var thousands = typeof config.thousands === 'string' ? config.thousands : ',';

		whole = whole.replace( /\B(?=(\d{3})+(?!\d))/g, thousands );

		var text = fraction === '' ? whole : whole + ( config.decimal || '.' ) + fraction;
		var symbol = config.symbol || '';

		text = config.symbolAfter ? text + ' ' + symbol : symbol + text;

		return ( negative ? '-' : '' ) + text;
	}

	function fieldsOf( row ) {
		var type = row.querySelector( '.pr-line-discount-type' );
		var amount = value( row, '.pr-line-discount-value' );

		return {
			quantity: value( row, '.pr-line-quantity' ),
			rate: value( row, '.pr-line-rate' ),
			// An empty discount box is no discount, whichever unit the switch
			// happens to be showing.
			discountType: amount.trim() === '' ? 'none' : ( type ? type.value : 'none' ),
			discountValue: amount,
			taxRate: selectedTaxRate( row )
		};
	}

	function value( row, selector ) {
		var field = row.querySelector( selector );

		return field ? field.value : '';
	}

	function selectedTaxRate( row ) {
		var select = row.querySelector( '.pr-line-tax' );

		if ( ! select ) {
			return '0';
		}

		var option = select.options[ select.selectedIndex ];

		return option ? ( option.getAttribute( 'data-rate' ) || '0' ) : '0';
	}

	/*
	 * The table, not a list. A line is a tbody of its own — holding the gap
	 * above it, the line, and the thread under it — so that adding, removing and
	 * dragging one move all three together. They were three loose rows once,
	 * and moving a line left its gap and its thread behind.
	 */
	function table() {
		return document.querySelector( '.pr-sheet-edit .pr-items' );
	}

	function rows() {
		var list = table();

		return list ? Array.prototype.slice.call( list.querySelectorAll( 'tbody.pr-line' ) ) : [];
	}

	/*
	 * Sections. The lines of a kind sit together under that kind's header,
	 * the sections in the order their first line was added.
	 */
	function kindOf( body ) {
		return body.classList.contains( 'pr-section-head' )
			? body.getAttribute( 'data-kind' )
			: ( body.querySelector( '.pr-line-kind-value' ) || { value: 'task' } ).value;
	}

	function headOf( kind ) {
		var list = table();

		return list ? list.querySelector( 'tbody.pr-section-head[data-kind="' + kind + '"]' ) : null;
	}

	// A section's lines: everything after its header up to the next one.
	function membersOf( head ) {
		var members = [];
		var next = head.nextElementSibling;

		while ( next && ! next.classList.contains( 'pr-section-head' ) ) {
			if ( next.classList.contains( 'pr-line' ) ) {
				members.push( next );
			}

			next = next.nextElementSibling;
		}

		return members;
	}

	// The header a body sits under, wherever it has been put.
	function sectionAbove( body ) {
		var prev = body.previousElementSibling;

		while ( prev && ! prev.classList.contains( 'pr-section-head' ) ) {
			prev = prev.previousElementSibling;
		}

		return prev;
	}

	// A section with no lines left has no header either.
	function dropEmptySections() {
		var list = table();

		if ( list ) {
			list.querySelectorAll( 'tbody.pr-section-head' ).forEach( function ( head ) {
				if ( ! membersOf( head ).length ) {
					head.remove();
				}
			} );
		}
	}

	/**
	 * Redraw every line total and the document footer.
	 */
	function recalculate() {
		var net = 0n;
		var tax = 0n;
		var gross = 0n;
		var byRate = {};

		rows().forEach( function ( row ) {
			var totals = lineTotals( fieldsOf( row ) );
			var cell = row.querySelector( '.pr-line-total' );
			var off = row.querySelector( '.pr-line-discount-total' );

			if ( ! totals ) {
				// Something unreadable was typed. Saying so beats showing a
				// total worked out from a number nobody meant.
				if ( cell ) {
					cell.textContent = '—';
					cell.classList.add( 'pr-line-unreadable' );
				}

				if ( off ) {
					off.textContent = '—';
				}

				return;
			}

			// What the discount takes off, under the amount it comes off.
			if ( off ) {
				off.textContent = money( -totals.discount );
			}

			/*
			 * Before discount and tax, as the client's copy prints it: with the
			 * discount rows under it, the column adds up to the Subtotal. It showed the line with
			 * its tax added: $540 here, $450 on the document.
			 */
			if ( cell ) {
				cell.textContent = money( totals.subtotal );
				cell.classList.remove( 'pr-line-unreadable' );
			}

			// A line that does not count is priced but not in the sum.
			var out = ! counts( row );

			row.classList.toggle( 'pr-line-uncounted', out );

			if ( out ) {
				return;
			}

			net += totals.net;
			tax += totals.tax;
			gross += totals.gross;

			var rate = selectedTaxRate( row );
			byRate[ rate ] = byRate[ rate ] || { net: 0n, tax: 0n, label: taxLabel( row ) };
			byRate[ rate ].net += totals.net;
			byRate[ rate ].tax += totals.tax;
		} );

		// After discounts, as the client's copy has it: each line's discount
		// is a row of its own in the column above.
		drawTotals( {
			subtotal: net,
			byRate: byRate,
			gross: gross
		} );
	}

	/**
	 * Whether a line is part of the sum: every line is, unless an add-on
	 * says otherwise.
	 */
	function counts( row ) {
		return countFilters.reduce( function ( so, filter ) {
			return !! filter( row, so );
		}, true );
	}

	function taxLabel( row ) {
		var select = row.querySelector( '.pr-line-tax' );

		if ( ! select ) {
			return '';
		}

		var option = select.options[ select.selectedIndex ];

		return option ? option.textContent : '';
	}

	/**
	 * Redraw the totals under the lines.
	 *
	 * The whole table rather than four figures written into named slots. The
	 * rows a document has depend on what is on it — a discount line only when
	 * something is discounted, one row per tax rate — so which rows exist is
	 * part of what changes, and slots to write into can only be kept in step
	 * with that by hand. They were not: the markup moved and the script went
	 * on writing to selectors nothing rendered any more.
	 */
	function drawTotals( sums ) {
		var target = document.querySelector( '.pr-sums table' );

		if ( ! target ) {
			return;
		}

		var out = [ { key: 'subtotal', label: config.subtotalLabel || 'Subtotal', amount: sums.subtotal } ];

		Object.keys( sums.byRate ).forEach( function ( rate, at ) {
			if ( sums.byRate[ rate ].tax !== 0n ) {
				out.push( { key: 'tax-' + at, label: sums.byRate[ rate ].label, amount: sums.byRate[ rate ].tax } );
			}
		} );

		/*
		 * What has been paid, which this does not work out and must not lose.
		 *
		 * Everything above is recalculated from the lines as they are typed.
		 * The money received is not a function of the lines — it is a set of
		 * rows in a table nobody is editing here — so it is handed in and
		 * carried through. Without that, this wrote the sums back without it
		 * and the balance vanished the moment the page loaded: the server
		 * rendered it, and the first redraw took it away.
		 */
		var paid = BigInt( config.paid || 0 );

		if ( 0n === paid ) {
			out.push( { key: 'total', label: config.totalLabel || 'Total', amount: sums.gross, className: 'pr-sum-total' } );
		} else {
			out.push( { key: 'total', label: config.totalLabel || 'Total', amount: sums.gross } );

			out.push( {
				key: 'paid',
				label: paid < 0n ? ( config.refundedLabel || 'Refunded' ) : ( config.paidLabel || 'Paid' ),
				amount: -paid,
				className: 'pr-sum-paid'
			} );

			/*
			 * Never below zero, the same as Document::balance(). An
			 * overpayment is somebody else's problem to sort out and not money
			 * owed back, which is what a negative balance would read as.
			 */
			var owing = sums.gross - paid;

			if ( owing < 0n ) {
				owing = 0n;
			}

			out.push( { key: 'balance', label: config.balanceLabel || 'Balance due', amount: owing, className: 'pr-sum-total' } );
		}

		/*
		 * The same rows, keyed the same way, as the server's
		 * polite_reminder_document_sums filter: whatever adds a row to the
		 * client's copy adds it here too, or the screen it is set on loses the
		 * row at the first keystroke.
		 */
		sumFilters.forEach( function ( filter ) {
			var changed = filter( out, { gross: sums.gross, paid: paid } );

			if ( Array.isArray( changed ) ) {
				out = changed;
			}
		} );

		target.innerHTML = out.map( function ( row ) {
			return sumRow( row.label, money( row.amount ), row.className );
		} ).join( '' );

		// The figure in the summary card at the top is the same total, and a
		// document showing two different ones is worse than showing none.
		var headline = document.querySelector( '.pr-headline strong' );

		if ( headline ) {
			headline.textContent = money( sums.gross );
		}
	}

	function sumRow( label, amount, className ) {
		return '<tr class="' + ( className || '' ) + '"><th>' + escapeHtml( label )
			+ '</th><td>' + escapeHtml( amount ) + '</td></tr>';
	}

	function escapeHtml( text ) {
		var div = document.createElement( 'div' );
		div.appendChild( document.createTextNode( String( text ) ) );

		return div.innerHTML;
	}

	/**
	 * Renumber the name attributes so submitted order matches shown order.
	 *
	 * The rows carry their index in their field names, so moving a row in the
	 * page has to move it in the form too — otherwise the order someone drags
	 * into place is not the order that gets saved.
	 */
	function reindex() {
		rows().forEach( function ( row, index ) {
			row.querySelectorAll( '[name]' ).forEach( function ( field ) {
				field.name = field.name.replace( /lines\[\d+\]/, 'lines[' + index + ']' );
			} );

			// The label's `for` carries the index too, or two lines end up
			// pointing their labels at the same field.
			row.querySelectorAll( '[id],[for]' ).forEach( function ( field ) {
				[ 'id', 'for' ].forEach( function ( attribute ) {
					var value = field.getAttribute( attribute );

					if ( value ) {
						field.setAttribute( attribute, value.replace( /pr-line-\d+-/, 'pr-line-' + index + '-' ) );
					}
				} );
			} );

		} );
	}

	/**
	 * Put a line on the end of its section, or start the section at the
	 * foot of the table with it.
	 *
	 * @param {Object} kind   What it is: `kind`.
	 * @param {Object} values What it says, when it arrives filled in.
	 */
	function addLine( kind, values ) {
		var template = document.getElementById( 'pr-line-template' );
		var list = table();

		if ( ! template || ! list ) {
			return;
		}

		var markup = template.innerHTML.replace( /__INDEX__/g, String( rows().length ) );

		/*
		 * Parsed inside a table. A tbody handed to any other element is thrown
		 * away by the parser along with everything in it — innerHTML on a div
		 * returned nothing at all here, silently.
		 */
		var holder = document.createElement( 'table' );

		holder.innerHTML = markup;

		var row = holder.querySelector( 'tbody.pr-line' );

		if ( ! row ) {
			return;
		}

		makeKind( row, kind || {} );
		place( row, ( kind && kind.kind ) || 'task' );
		identify( row );
		currencyUnits( row );

		// On the document's rate, when the document is at one. Otherwise a new
		// line arrives at the default and quietly disagrees with the control
		// that says what this document is taxed at.
		applyDocumentTax();
		syncTaxName( row );

		if ( values ) {
			fill( row, values );
		}

		reindex();
		recalculate();

		var first = row.querySelector( '.pr-line-description' );

		if ( first ) {
			syncDescription( first );
			first.focus();
		}

		// A line that arrives written wants its quantity next, not its words.
		var quantity = values ? row.querySelector( '.pr-line-quantity' ) : null;

		if ( quantity ) {
			quantity.focus();
			quantity.select();
		}

		return row;
	}

	/**
	 * Under its kind's header, after the last of its kind.
	 */
	function place( row, kind ) {
		var list = table();
		var head = headOf( kind );

		if ( ! head ) {
			var template = document.getElementById( 'pr-section-template-' + kind );
			var holder = document.createElement( 'table' );

			holder.innerHTML = template ? template.innerHTML : '';
			head = holder.querySelector( 'tbody.pr-section-head' );

			if ( ! head ) {
				list.appendChild( row );

				return;
			}

			list.appendChild( head );
		}

		var members = membersOf( head );
		var after = members.length ? members[ members.length - 1 ] : head;

		list.insertBefore( row, after.nextElementSibling );
	}

	/**
	 * Write what a line says into a new one: its description, figures,
	 * a product's unit, and a rate of tax of its own if it has one.
	 */
	function fill( row, values ) {
		var set = function ( selector, value ) {
			var field = row.querySelector( selector );

			if ( field && undefined !== value && null !== value ) {
				field.value = String( value );
			}
		};

		if ( values.description ) {
			row.querySelector( '.pr-line-description' ).innerHTML = values.description;
		}

		set( '.pr-line-rate', values.unit_rate );
		set( '.pr-line-quantity', values.quantity );
		// An identity given to it: what an add-on that filled the line knows it by afterwards.
		set( '.pr-line-uid', values.uid );

		if ( 'product' === values.kind && values.unit ) {
			set( 'input.pr-line-unit', values.unit );
		}

		var tax = row.querySelector( '.pr-line-tax' );

		// A rate of its own: the line takes it, and the document shows the
		// column if that makes the lines disagree.
		if ( tax && values.tax_rate && hasOption( tax, String( values.tax_rate ) ) ) {
			tax.value = String( values.tax_rate );
			syncTaxName( row );
			settleTaxColumn();
		}
	}

	/**
	 * A line of a given kind, filled in: how an add-on puts a line of its
	 * own on the document.
	 */
	function addFilled( values ) {
		return addLine( { kind: values.kind || 'task' }, values );
	}

	/**
	 * Turn a new line, cloned from a task, into the kind asked for.
	 */
	function makeKind( row, kind ) {
		if ( ! kind.kind || 'task' === kind.kind ) {
			return;
		}

		row.classList.remove( 'pr-kind-task' );
		row.classList.add( 'pr-kind-' + kind.kind );
		row.querySelector( '.pr-line-kind-value' ).value = kind.kind;

		// An expense is one figure: one of it, and the stylesheet puts the quantity's box away.
		if ( 'expense' === kind.kind ) {
			var one = row.querySelector( '.pr-line-quantity' );

			if ( one ) {
				one.value = '1';
			}
		}

		if ( 'product' !== kind.kind ) {
			return;
		}

		var unit = document.getElementById( 'pr-line-unit-template' );
		var hidden = row.querySelector( 'input.pr-line-unit[type="hidden"]' );
		var cell = row.querySelector( 'td.pr-c-unit' );
		var index = String( rows().length );

		// The product's own unit box, in the Unit column, takes over from the hidden one.
		if ( hidden ) {
			hidden.remove();
		}

		if ( unit && cell ) {
			cell.innerHTML = unit.innerHTML.replace( /__INDEX__/g, index );
		}
	}

	/* ---------------------------------------------------------------------
	 * The Add a line menu
	 * ------------------------------------------------------------------ */

	function addMenu() {
		return document.getElementById( 'pr-add-menu' );
	}

	function lineMenu() {
		return document.getElementById( 'pr-line-menu' );
	}

	// The menu that is open, the button that opened it, and the line it is for.
	var opened = null;

	function menuItems( menu ) {
		return menu ? Array.prototype.slice.call( menu.querySelectorAll( '[role^="menuitem"]' ) ).filter( function ( item ) {
			var holder = item.closest( 'li' );

			return ! item.hidden && ! ( holder && holder.hidden );
		} ) : [];
	}

	/*
	 * Fixed, from where the button is. The sheet clips what hangs out of it,
	 * and the menu opens near its foot — so it is placed against the window
	 * and closed rather than chased when the page moves. A line's menu hangs
	 * from the right of its ⋯, which is at the right of the page.
	 */
	function openMenu( menu, button, row ) {
		if ( ! menu ) {
			return;
		}

		closeMenu( false );

		var at = button.getBoundingClientRect();

		menu.hidden = false;
		menu.style.left = Math.round( row ? at.right - menu.offsetWidth : at.left ) + 'px';
		menu.style.top = Math.round( at.bottom + 4 ) + 'px';

		// Above the button when there is no room for it below.
		if ( at.bottom + 4 + menu.offsetHeight > window.innerHeight && at.top - 4 - menu.offsetHeight > 0 ) {
			menu.style.top = Math.round( at.top - 4 - menu.offsetHeight ) + 'px';
		}

		button.setAttribute( 'aria-expanded', 'true' );
		opened = { menu: menu, button: button, row: row || null };

		var first = menuItems( menu )[ 0 ];

		if ( first ) {
			first.focus( { preventScroll: true } );
		}
	}

	function closeMenu( refocus ) {
		if ( ! opened ) {
			return;
		}

		var was = opened;

		opened = null;
		was.menu.hidden = true;
		was.button.setAttribute( 'aria-expanded', 'false' );
		doom( was.row, false );

		if ( refocus && was.button.isConnected ) {
			was.button.focus();
		}
	}

	/**
	 * A line's ⋯: the menu, offering a discount only when it has none.
	 */
	function openLineMenu( button ) {
		var row = button.closest( '.pr-line' );
		var menu = lineMenu();

		if ( ! row || ! menu ) {
			return;
		}

		var offer = menu.querySelector( '.pr-line-menu-discount' );
		var discount = row.querySelector( '.pr-discount-row' );

		if ( offer ) {
			offer.closest( 'li' ).hidden = ! discount || ! discount.hidden;
		}

		// For whatever else is on the menu to say what it offers this line.
		row.dispatchEvent( new CustomEvent( 'pr-line-menu-open', { bubbles: true, detail: { menu: menu } } ) );

		openMenu( menu, button, row );
	}

	/*
	 * The line goes red while Remove is pointed at or focused, as it did
	 * under the cross this menu replaced: what is about to go is the thing
	 * you are looking at. The menu is not inside the line, so a class does
	 * what :has() did.
	 */
	function doom( row, on ) {
		if ( row ) {
			row.classList.toggle( 'pr-line-doomed', on );
		}
	}

	function onMenuKey( event ) {
		var items = menuItems( opened ? opened.menu : null );
		var at = items.indexOf( document.activeElement );

		if ( 'Escape' === event.key ) {
			event.preventDefault();
			closeMenu( true );
		} else if ( ! items.length ) {
			return;
		} else if ( 'ArrowDown' === event.key || 'ArrowUp' === event.key ) {
			event.preventDefault();
			at = ( at + ( 'ArrowDown' === event.key ? 1 : -1 ) + items.length ) % items.length;
			items[ at ].focus();
		} else if ( 'Home' === event.key || 'End' === event.key ) {
			event.preventDefault();
			items[ 'Home' === event.key ? 0 : items.length - 1 ].focus();
		} else if ( 'Tab' === event.key ) {
			closeMenu( false );
		}
	}

	/**
	 * Show a line's discount row, and put the cursor in it.
	 */
	function showDiscount( row ) {
		var discount = row.querySelector( '.pr-discount-row' );

		if ( ! discount ) {
			return;
		}

		discount.hidden = false;

		var field = discount.querySelector( '.pr-line-discount-value' );

		if ( field ) {
			field.focus();
		}
	}

	/**
	 * The amount half of the discount's switch, in the document's currency.
	 * The markup is drawn in the site's, which a client billed in another
	 * one does not use.
	 */
	function currencyUnits( scope ) {
		if ( ! config.symbol ) {
			return;
		}

		scope.querySelectorAll( '.pr-discount-unit[data-type="amount"]' ).forEach( function ( button ) {
			button.textContent = config.symbol;
		} );
	}

	/**
	 * Take a line's discount off, and its row with it.
	 */
	function removeDiscount( row ) {
		var discount = row.querySelector( '.pr-discount-row' );
		var field = row.querySelector( '.pr-line-discount-value' );

		if ( field ) {
			field.value = '';
		}

		if ( discount ) {
			discount.hidden = true;
		}

		recalculate();

		var button = row.querySelector( '.pr-line-menu-button' );

		if ( button ) {
			button.focus();
		}
	}

	/**
	 * Give a new line an identity of its own.
	 *
	 * The template is rendered from a line that has never been saved, so its
	 * uid is empty — which made every line added in one sitting share one,
	 * and anything an add-on hung off the first line answered for them all.
	 * The same 32 hex characters the repository would have minted, minted
	 * here instead so the markup is right before it is saved; an add-on with
	 * something on the line hears `pr-line-identified` and renames its own.
	 */
	function identify( row ) {
		var bytes = new Uint8Array( 16 );

		( window.crypto || window.msCrypto ).getRandomValues( bytes );

		var uid = Array.prototype.map.call( bytes, function ( byte ) {
			return ( '0' + byte.toString( 16 ) ).slice( -2 );
		} ).join( '' );

		var field = row.querySelector( '.pr-line-uid' );

		if ( field ) {
			field.value = uid;
		}

		row.dispatchEvent( new CustomEvent( 'pr-line-identified', { bubbles: true, detail: { uid: uid } } ) );
	}

	/**
	 * Whether there is anything on this line to lose.
	 *
	 * A line added a moment ago and not yet typed into is not worth a
	 * question, and asking about one teaches people to dismiss the question
	 * that matters. Anything written, priced or asked about is.
	 */
	function worthKeeping( row ) {
		var description = row.querySelector( '.pr-line-description' );
		var rate = row.querySelector( '.pr-line-rate' );

		return ( description && description.textContent.trim() !== '' )
			|| ( rate && rate.value.trim() !== '' && parseFloat( rate.value ) !== 0 )
			|| removalPrompt( row ) !== ( config.removeLine || 'Remove this line?' );
	}

	/**
	 * What the question says. An add-on that keeps something with a line —
	 * something that goes when the line does, and cannot be typed again —
	 * says so here (filterRemovalPrompt()), and a line it speaks for is
	 * always asked about.
	 */
	function removalPrompt( row ) {
		var prompt = config.removeLine || 'Remove this line?';

		removalFilters.forEach( function ( filter ) {
			var changed = filter( row, prompt );

			if ( 'string' === typeof changed && '' !== changed ) {
				prompt = changed;
			}
		} );

		return prompt;
	}

	function removeLine( row ) {
		row.parentNode.removeChild( row );
		dropEmptySections();
		reindex();

		// The lines left may agree now that one of them has gone.
		settleTaxColumn();
		recalculate();
	}

	function move( row, offset ) {
		var siblings = rows();
		var at = siblings.indexOf( row );
		var to = at + offset;

		// Within its own section only.
		if ( to < 0 || to >= siblings.length || kindOf( siblings[ to ] ) !== kindOf( row ) ) {
			return;
		}

		if ( offset < 0 ) {
			row.parentNode.insertBefore( row, siblings[ to ] );
		} else {
			row.parentNode.insertBefore( siblings[ to ], row );
		}

		reindex();
	}

	/**
	 * A section past the one before or after it, its lines with it.
	 */
	function moveSection( head, offset ) {
		var list = table();
		var heads = Array.prototype.slice.call( list.querySelectorAll( 'tbody.pr-section-head' ) );
		var other = heads[ heads.indexOf( head ) + offset ];

		if ( ! other ) {
			return;
		}

		var group = [ head ].concat( membersOf( head ) );

		if ( offset < 0 ) {
			group.forEach( function ( body ) {
				list.insertBefore( body, other );
			} );
		} else {
			var members = membersOf( other );
			var after = ( members.length ? members[ members.length - 1 ] : other ).nextElementSibling;

			group.forEach( function ( body ) {
				list.insertBefore( body, after );
			} );
		}

		reindex();
	}

	/**
	 * Put every line on one rate, or let them differ.
	 *
	 * Choosing a rate closes the column and applies it, which is the only
	 * honest thing it can do: a document showing one rate has to be at one
	 * rate, and leaving a line on something else while the control says
	 * otherwise is a figure nobody can account for.
	 */
	function onDocumentTax( select ) {
		var list = table();

		if ( ! list ) {
			return;
		}

		if ( select.value === 'mixed' ) {
			list.classList.add( 'pr-shows-taxes' );

			var first = list.querySelector( '.pr-line-tax' );

			if ( first ) {
				first.focus();
			}

			return;
		}

		/*
		 * Ask before flattening a document that is deliberately mixed.
		 *
		 * Going from one rate to another is the whole point of the control and
		 * needs no ceremony. Going from several rates to one throws away
		 * distinctions somebody made on purpose — a zero rated line among the
		 * standard ones — and it does it to every line at once from a single
		 * dropdown, with the damage only becoming real, and permanent, at the
		 * next Save.
		 */
		if ( distinctRates().length > 1 && ! window.confirm( config.flatten || 'Put every line on this rate?' ) ) {
			select.value = 'mixed';

			return;
		}

		list.classList.remove( 'pr-shows-taxes' );
		applyDocumentTax();
		recalculate();
	}

	/**
	 * Write the document's rate onto every line.
	 *
	 * The name goes with the rate. It is what the client's copy prints beside
	 * the figure and what an old document keeps after somebody edits the list
	 * of rates, so a rate written without its name is a line that later says
	 * "20%" where it used to say "VAT 20%".
	 */
	function applyDocumentTax() {
		var select = document.querySelector( '.pr-doc-tax' );

		if ( ! select || select.value === 'mixed' ) {
			return;
		}

		rows().forEach( function ( row ) {
			var line = row.querySelector( '.pr-line-tax' );

			if ( line ) {
				line.value = select.value;
				syncTaxName( row );
			}
		} );
	}

	/**
	 * The distinct rates the lines are currently at.
	 */
	function distinctRates() {
		var seen = {};

		rows().forEach( function ( row ) {
			var line = row.querySelector( '.pr-line-tax' );

			if ( line ) {
				seen[ line.value ] = true;
			}
		} );

		return Object.keys( seen );
	}

	/**
	 * Put the tax column away once the lines agree, and bring it back when
	 * they stop agreeing.
	 *
	 * The column exists to show a disagreement. Setting the last line that
	 * differed to match the rest left it standing, with a control above it
	 * still reading "Different per line…" — which by then was not true of
	 * anything on the page. The server worked this out when it drew the table
	 * and then nothing ever worked it out again.
	 */
	function settleTaxColumn() {
		var list = table();
		var select = document.querySelector( '.pr-doc-tax' );

		if ( ! list || ! select ) {
			return;
		}

		var rates = distinctRates();

		if ( 1 === rates.length && hasOption( select, rates[ 0 ] ) ) {
			list.classList.remove( 'pr-shows-taxes' );
			select.value = rates[ 0 ];

			return;
		}

		if ( rates.length > 1 ) {
			list.classList.add( 'pr-shows-taxes' );
			select.value = 'mixed';
		}
	}

	function hasOption( select, value ) {
		return Array.prototype.some.call( select.options, function ( option ) {
			return option.value === value;
		} );
	}

	function onClick( event ) {
		var adder = event.target.closest( '.pr-add-line' );

		if ( adder ) {
			event.preventDefault();

			if ( addMenu() && addMenu().hidden ) {
				openMenu( addMenu(), adder );
			} else {
				closeMenu( false );
			}

			return;
		}

		var more = event.target.closest( '.pr-line-menu-button' );

		if ( more ) {
			event.preventDefault();

			if ( opened && opened.button === more ) {
				closeMenu( false );
			} else {
				openLineMenu( more );
			}

			return;
		}

		// The bin under a line's ⋯: the line goes, asked about first when there is something on it to lose.
		var bin = event.target.closest( '.pr-line-bin' );

		if ( bin ) {
			event.preventDefault();

			var binned = bin.closest( '.pr-line' );

			closeMenu( false );

			if ( binned && ( ! worthKeeping( binned ) || window.confirm( removalPrompt( binned ) ) ) ) {
				removeLine( binned );
			} else if ( binned ) {
				doom( binned, false );
			}

			return;
		}

		var choice = event.target.closest( '.pr-line-menu-discount, .pr-line-menu-remove, .pr-line-menu-extra' );

		if ( choice ) {
			event.preventDefault();

			var chosen = opened ? opened.row : null;

			closeMenu( false );

			if ( ! chosen ) {
				return;
			}

			// An item something else put on the menu: told which line, and the sums redrawn after it.
			if ( choice.classList.contains( 'pr-line-menu-extra' ) ) {
				chosen.dispatchEvent( new CustomEvent( 'pr-line-menu-choice', { bubbles: true, detail: { action: choice.getAttribute( 'data-action' ) || '' } } ) );
				recalculate();

				return;
			}

			if ( choice.classList.contains( 'pr-line-menu-discount' ) ) {
				showDiscount( chosen );
			} else if ( ! worthKeeping( chosen ) || window.confirm( removalPrompt( chosen ) ) ) {
				removeLine( chosen );
			} else {
				chosen.querySelector( '.pr-line-menu-button' ).focus();
			}

			return;
		}

		var kind = event.target.closest( '.pr-add-kind' );

		if ( kind ) {
			event.preventDefault();
			closeMenu( false );
			addLine( { kind: kind.getAttribute( 'data-kind' ) } );

			return;
		}

		// Anywhere else closes it.
		if ( ! event.target.closest( '.pr-add-menu' ) ) {
			closeMenu( false );
		}

		var tool = event.target.closest( '.pr-editor-button' );

		/*
		 * The toolbar belongs to the editor it sits in, whatever that editor
		 * is editing. It used to find its region by going up to the line and
		 * back down to the description, which worked for the only rich region
		 * there was and found nothing for the notes and terms.
		 */
		if ( tool ) {
			var box = tool.closest( '.pr-editor' );
			var editable = box ? box.querySelector( '[contenteditable]' ) : null;

			if ( editable ) {
				event.preventDefault();
				format( editable, tool.getAttribute( 'data-command' ) );
			}

			return;
		}

		var row = event.target.closest( '.pr-line' );

		if ( ! row ) {
			return;
		}

		var unit = event.target.closest( '.pr-discount-unit' );

		if ( unit ) {
			event.preventDefault();
			setDiscountUnit( row, unit.getAttribute( 'data-type' ) );

			return;
		}

		if ( event.target.closest( '.pr-remove-discount' ) ) {
			event.preventDefault();
			removeDiscount( row );
		}
	}

	/**
	 * Make a line's discount a percentage or an amount.
	 */
	function setDiscountUnit( row, kind ) {
		var type = row.querySelector( '.pr-line-discount-type' );

		if ( ! type || ( 'percent' !== kind && 'amount' !== kind ) ) {
			return;
		}

		type.value = kind;
		row.querySelectorAll( '.pr-discount-unit' ).forEach( function ( button ) {
			button.setAttribute( 'aria-pressed', button.getAttribute( 'data-type' ) === kind ? 'true' : 'false' );
		} );

		recalculate();
	}

	/**
	 * Move a line with the keyboard, from the same handle used to drag it.
	 */
	function onKeydown( event ) {
		if ( event.target.closest( '.pr-add-menu' ) ) {
			onMenuKey( event );

			return;
		}

		var handle = event.target.closest( '.pr-drag' );

		if ( ! handle || ( event.key !== 'ArrowUp' && event.key !== 'ArrowDown' ) ) {
			return;
		}

		event.preventDefault();

		if ( handle.classList.contains( 'pr-section-drag' ) ) {
			moveSection( handle.closest( '.pr-section-head' ), event.key === 'ArrowUp' ? -1 : 1 );
		} else {
			move( handle.closest( '.pr-line' ), event.key === 'ArrowUp' ? -1 : 1 );
		}

		handle.focus();
	}

	function onInput( event ) {
		// Before the guard below: the document's rate sits under the table,
		// not in it, so a check for "inside the table" never sees it.
		if ( event.target.classList.contains( 'pr-doc-tax' ) ) {
			onDocumentTax( event.target );

			return;
		}

		/*
		 * Before the guard below, because notes and terms are rich regions
		 * that live outside the line table — one on the document under it, one
		 * in the panel beside it.
		 */
		var loose = event.target.closest( '[data-pr-rich]' );

		if ( loose ) {
			syncRich( loose );

			return;
		}

		if ( ! event.target.closest( '.pr-sheet-edit .pr-items' ) ) {
			return;
		}

		var editable = event.target.closest( '.pr-line-description' );

		if ( editable ) {
			syncDescription( editable );

			return;
		}

		if ( event.target.classList.contains( 'pr-line-tax' ) ) {
			syncTaxName( event.target.closest( '.pr-line' ) );
			settleTaxColumn();
		}

		// A product's unit counts towards nothing.
		if ( event.target.classList.contains( 'pr-line-unit' ) ) {
			return;
		}

		recalculate();
	}

	/**
	 * Keep the stored tax name saying what the dropdown says.
	 *
	 * The name is stored beside the rate so a document keeps its own wording
	 * for ever. That is right until somebody changes the rate on a line, at
	 * which point the label and the name are describing different things and
	 * the one that gets saved is the invisible one.
	 */
	function syncTaxName( row ) {
		if ( ! row ) {
			return;
		}

		var select = row.querySelector( '.pr-line-tax' );
		var name = row.querySelector( '.pr-line-tax-name' );

		if ( ! select || ! name ) {
			return;
		}

		var option = select.options[ select.selectedIndex ];

		name.value = option ? option.textContent.trim() : '';
	}

	/* ---------------------------------------------------------------------
	 * The description editor
	 * ------------------------------------------------------------------ */

	/**
	 * Mirror the editable region into the field that actually gets submitted.
	 *
	 * A contenteditable is not a form control and posts nothing, so every edit
	 * has to be copied across. Doing it on input rather than on submit means a
	 * line dragged elsewhere, or a form saved by a keyboard shortcut, still
	 * carries what was typed.
	 */
	/**
	 * Whichever kind of rich region this is.
	 *
	 * A line's description is mirrored into the field beside it in its row;
	 * everything else is mirrored by name. Both are contenteditables that post
	 * nothing, and everything that edits one — the toolbar, pasting, inserting
	 * a link — goes through here rather than knowing which is which.
	 */
	function sync( editable ) {
		if ( editable.hasAttribute( 'data-pr-rich' ) ) {
			syncRich( editable );

			return;
		}

		syncDescription( editable );
	}

	/**
	 * Mirror a named rich region into every field and copy that carries it.
	 *
	 * By name, not by position: notes appear twice on this screen, once on the
	 * document and once in the panel, and only the document's carries the name
	 * the save reads. Writing to all of them means it does not matter which
	 * one was typed into.
	 */
	function syncRich( editable ) {
		var name = editable.getAttribute( 'data-pr-rich' );
		var html = editable.innerHTML.trim();
		var empty = editable.textContent.trim() === '' && ! editable.querySelector( 'img' );

		Array.prototype.forEach.call(
			document.querySelectorAll( '[data-pr-rich-value="' + name.replace( /"/g, '' ) + '"]' ),
			function ( field ) {
				field.value = html;
			}
		);

		/*
		 * And the placeholder state on every copy, not just this one — the
		 * other copy is written to by field-sync, which moves the words across
		 * and fires nothing, so nothing else would notice it had stopped being
		 * empty.
		 */
		Array.prototype.forEach.call(
			document.querySelectorAll( '[data-pr-rich="' + name.replace( /"/g, '' ) + '"]' ),
			function ( region ) {
				region.classList.toggle( 'pr-editor-empty', empty );
			}
		);
	}

	function syncDescription( editable ) {
		var row = editable.closest( '.pr-line' );

		if ( ! row ) {
			return;
		}

		var field = row.querySelector( '.pr-line-description-value' );

		if ( field ) {
			field.value = editable.innerHTML.trim();
		}

		editable.classList.toggle( 'pr-editor-empty', editable.textContent.trim() === '' && ! editable.querySelector( 'img' ) );
	}

	/**
	 * Apply a formatting command to the selection.
	 *
	 * execCommand is deprecated and every browser still implements it. The
	 * alternative is writing a selection and range engine, which is a great
	 * deal of code to get wrong in ways that lose somebody's text. It is kept
	 * behind this one function so replacing it later touches one place.
	 */
	function format( editable, command ) {
		editable.focus();

		var commands = {
			bold: 'bold',
			italic: 'italic',
			underline: 'underline',
			bullets: 'insertUnorderedList',
			numbers: 'insertOrderedList'
		};

		if ( commands[ command ] ) {
			document.execCommand( commands[ command ], false, null );
			sync( editable );

			return;
		}

		if ( command === 'link' ) {
			insertLink( editable );

			return;
		}

		if ( command === 'image' ) {
			insertImage( editable );
		}
	}

	function insertLink( editable ) {
		var existing = document.getSelection();
		var selected = existing ? existing.toString() : '';
		var url = window.prompt( config.linkPrompt || 'Address', 'https://' );

		if ( ! url ) {
			return;
		}

		// Only ordinary web and mail addresses. A javascript: URL typed into
		// this box would be a link the client's browser runs.
		if ( ! /^(https?:|mailto:)/i.test( url ) ) {
			window.alert( config.linkInvalid || 'That does not look like a web address.' );

			return;
		}

		editable.focus();

		if ( selected === '' ) {
			document.execCommand( 'insertHTML', false, '<a href="' + escapeHtml( url ) + '">' + escapeHtml( url ) + '</a>' );
		} else {
			document.execCommand( 'createLink', false, url );
		}

		sync( editable );
	}

	/**
	 * Pick an image from the media library and put it in the line.
	 */
	function insertImage( editable ) {
		if ( ! window.wp || ! window.wp.media ) {
			window.alert( config.mediaMissing || 'The media library is not available on this screen.' );

			return;
		}

		var frame = window.wp.media( {
			title: config.mediaTitle || 'Choose an image',
			library: { type: 'image' },
			button: { text: config.mediaButton || 'Use this image' },
			multiple: false
		} );

		frame.on( 'select', function () {
			var picked = frame.state().get( 'selection' ).first().toJSON();

			// The medium size where there is one: a full-resolution photograph
			// on an invoice line is a slow page and a large PDF.
			var source = picked.sizes && picked.sizes.medium ? picked.sizes.medium : picked;

			editable.focus();
			document.execCommand(
				'insertHTML',
				false,
				'<img src="' + escapeHtml( source.url ) + '" alt="' + escapeHtml( picked.alt || '' ) + '" />'
			);

			sync( editable );
			recalculate();
		} );

		frame.open();
	}

	/**
	 * Paste as text, not as whatever the clipboard was carrying.
	 *
	 * Pasting from a browser or a word processor brings fonts, colours and
	 * spans that the allowlist strips on save — so the screen would show one
	 * thing and the saved line would be another.
	 */
	function onPaste( event ) {
		// Any rich region, not only a line's description: pasting formatted
		// text into the terms has the same problem and the same answer.
		var editable = event.target.closest( '.pr-line-description, [data-pr-rich]' );

		if ( ! editable ) {
			return;
		}

		event.preventDefault();

		var text = ( event.clipboardData || window.clipboardData ).getData( 'text/plain' );

		document.execCommand( 'insertText', false, text );
		sync( editable );
	}


	/**
	 * Dragging a line to move it.
	 *
	 * The arrow buttons stay. Dragging is quicker with a mouse and impossible
	 * without one, and a list that can only be reordered by dragging is a list
	 * some people cannot reorder at all.
	 */
	/**
	 * The gap left behind while a line is in the air.
	 *
	 * An empty tbody has no height however much is set on it — a table sizes
	 * itself from its rows — so the placeholder is a tbody with a row in it,
	 * spanning every column, and the height goes on the cell.
	 */
	// The row a line or a header is: the one a pointer took hold of.
	function mainRow( item ) {
		return item.find( 'tr.pr-has-gutter, tr.pr-row, tr.pr-section-row' ).first();
	}

	function placeholderFor( item ) {
		var body = document.createElement( 'tbody' );
		var columns = mainRow( item ).children().length;

		body.className = 'pr-line-placeholder';
		body.innerHTML = '<tr><td colspan="' + columns + '"></td></tr>';

		return body;
	}

	/**
	 * The thing that follows the pointer while a line is being dragged.
	 *
	 * A tbody lifted out of its table and positioned absolutely stops being a
	 * table at all and collapses to nothing, so the clone is given a table of
	 * its own. The column widths have to be carried across with it: a table
	 * works its columns out from its contents, and one holding a single line
	 * works out different ones from the table that line came from.
	 *
	 * The line itself and nothing else. The gap above it and the thread
	 * below it belong to where the line sits, not to the line in the air.
	 */
	function helperFor( event, item ) {
		var widths = mainRow( item ).children().map( function () {
			return this.getBoundingClientRect().width;
		} ).get();

		var clone = item.clone();

		clone.find( 'tr.pr-line-gap, tr.pr-note-row' ).remove();
		mainRow( clone ).children().each( function ( at ) {
			this.style.width = widths[ at ] + 'px';
		} );

		return window.jQuery( '<table class="pr-items pr-line-helper"></table>' )
			.css( {
				width: item.closest( 'table' ).outerWidth() + 'px',
				tableLayout: 'fixed'
			} )
			.append( clone );
	}

	function makeSortable() {
		var list = table();

		if ( ! list || ! window.jQuery || ! window.jQuery.fn.sortable ) {
			return;
		}

		var carried = [];

		window.jQuery( list ).sortable( {
			// A line, or a section's header, which carries its lines with it.
			items: '> tbody.pr-line, > tbody.pr-section-head',
			/*
			 * No handle: the line is the handle. Taking hold of a row and
			 * moving it is what a pointer tries first, and a separate grip to
			 * find before you could do that was a step in the way of the
			 * obvious thing.
			 *
			 * Which makes the cancel list the whole of the safety. Everything
			 * you can type in or press is on it — a drag must not start from a
			 * field, from the cross that removes the line, or from the bubble
			 * that opens its thread. Buttons were taken off this list
			 * once, when the handle was itself a button; with no handle they
			 * belong back on it.
			 */
			cancel: 'input,textarea,select,option,button,a,[contenteditable]',
			axis: 'y',
			tolerance: 'pointer',
			helper: helperFor,
			/*
			 * Into the sheet, not out to the body. The default is the dragged
			 * thing's own parent — the table — and a table inside a table
			 * renders like one. The body was the other obvious answer and was
			 * worse: every rule that dresses these fields is written inside
			 * .pr-sheet-edit, so out there the dragged copy came up with its
			 * formatting toolbar showing and its delete button lit.
			 */
			appendTo: '.pr-sheet-edit',
			placeholder: {
				element: placeholderFor,
				update: function ( container, placeholder ) {
					placeholder.find( 'td' ).css( 'height', container.currentItem.outerHeight() + 'px' );
				}
			},
			start: function ( event, ui ) {
				ui.item.addClass( 'pr-line-dragging' );

				// A header goes on its own, its lines taken out until it lands.
				carried = ui.item.hasClass( 'pr-section-head' ) ? membersOf( ui.item[ 0 ] ) : [];

				carried.forEach( function ( body ) {
					body.remove();
				} );

				if ( carried.length ) {
					window.jQuery( list ).sortable( 'refreshPositions' );
				}
			},
			stop: function ( event, ui ) {
				var body = ui.item[ 0 ];

				ui.item.removeClass( 'pr-line-dragging' );

				if ( body.classList.contains( 'pr-section-head' ) ) {
					/*
					 * Dropped among another section's lines: to whichever end
					 * of that section is nearer, before its header or after
					 * its last line.
					 */
					var host = sectionAbove( body );
					var after = [];
					var next = body.nextElementSibling;

					while ( next && next.classList.contains( 'pr-line' ) ) {
						after.push( next );
						next = next.nextElementSibling;
					}

					if ( host && after.length ) {
						// The dragged header ends the host's run here, so its members are the lines above.
						var before = membersOf( host ).length;

						list.insertBefore( body, before < after.length ? host : next );
					}

					carried.reduce( function ( after, line ) {
						list.insertBefore( line, after.nextElementSibling );

						return line;
					}, body );

					carried = [];
				} else {
					var head = sectionAbove( body );

					// A line stays in its own section.
					if ( ! head || head.getAttribute( 'data-kind' ) !== kindOf( body ) ) {
						window.jQuery( list ).sortable( 'cancel' );
					}
				}

				reindex();
			}
		} );
	}

	function start() {
		if ( ! table() ) {
			return;
		}

		/*
		 * Enter starts a paragraph; shift-Enter breaks a line inside one.
		 * That distinction is what lets the two be spaced differently — a gap
		 * between paragraphs and none between the lines of a list — and
		 * without it every browser picks its own wrapper and they cannot be
		 * told apart. <p> also happens to be on the allowlist; <div> is not.
		 */
		try {
			document.execCommand( 'defaultParagraphSeparator', false, 'p' );
		} catch ( e ) {
			// Older engines do not offer it; the styling degrades, nothing breaks.
		}

		makeSortable();

		document.addEventListener( 'click', onClick );
		document.addEventListener( 'keydown', onKeydown );
		document.addEventListener( 'input', onInput );
		document.addEventListener( 'change', onInput );

		// The line goes red while its bin is pointed at or focused: what is about to go is the thing you are looking at.
		[ [ 'mouseover', true ], [ 'focusin', true ], [ 'mouseout', false ], [ 'focusout', false ] ].forEach( function ( pair ) {
			document.addEventListener( pair[ 0 ], function ( event ) {
				var bin = event.target.closest ? event.target.closest( '.pr-line-bin' ) : null;

				if ( bin ) {
					doom( bin.closest( '.pr-line' ), pair[ 1 ] );
				}
			} );
		} );

		// And while a menu's own Remove is, where something still puts one there.
		var remover = document.querySelector( '#pr-line-menu .pr-line-menu-remove' );

		if ( remover ) {
			[ 'mouseenter', 'focus' ].forEach( function ( type ) {
				remover.addEventListener( type, function () { doom( opened && opened.row, true ); } );
			} );
			[ 'mouseleave', 'blur' ].forEach( function ( type ) {
				remover.addEventListener( type, function () { doom( opened && opened.row, false ); } );
			} );
		}

		// The menu is placed against the window, so it goes when the page moves.
		window.addEventListener( 'scroll', function () { closeMenu( false ); }, true );
		window.addEventListener( 'resize', function () { closeMenu( false ); } );

		rows().forEach( function ( row ) {
			var description = row.querySelector( '.pr-line-description' );

			if ( description ) {
				syncDescription( description );
			}

		} );

		currencyUnits( document );
		reindex();
		started = true;
		recalculate();
	}

	window.PoliteReminderLines = {
		add: addFilled,
		closeMenu: closeMenu,
		// For whatever moves a line itself: the form's order, and the sums.
		reindex: reindex,
		recalculate: recalculate,
		/*
		 * For an add-on with rows of its own under the lines. The filter is
		 * handed the rows — { key, label, amount (minor units, BigInt),
		 * className } — and { gross, paid }, and returns the rows to draw.
		 * Added after the editor has drawn them, they are drawn again.
		 */
		filterSums: function ( filter ) {
			if ( 'function' !== typeof filter ) {
				return;
			}

			sumFilters.push( filter );

			if ( started ) {
				recalculate();
			}
		},
		/*
		 * For an add-on that leaves some lines out of the sum. The filter is
		 * handed the line's tbody and whether it counts so far, and returns
		 * whether it counts. Added after the editor has drawn the sums, they
		 * are drawn again.
		 */
		filterCounts: function ( filter ) {
			if ( 'function' !== typeof filter ) {
				return;
			}

			countFilters.push( filter );

			if ( started ) {
				recalculate();
			}
		},
		/*
		 * For an add-on that keeps something with a line. The filter is
		 * handed the line's tbody and the question asked before it is
		 * removed, and returns the question to ask instead — or nothing,
		 * where the line carries nothing of its own.
		 */
		filterRemovalPrompt: function ( filter ) {
			if ( 'function' === typeof filter ) {
				removalFilters.push( filter );
			}
		},
		// A typed amount in the currency's minor units, as the server reads one; null when it is not a number.
		minor: function ( text ) {
			return scaled( text, SCALE );
		},
	};

	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', start );
	} else {
		start();
	}
}() );
