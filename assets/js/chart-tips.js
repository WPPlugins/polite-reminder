/**
 * Chart tooltips that appear as soon as the pointer reaches a slice or a
 * point. The browser's own tooltip, from a <title>, waits about a second
 * and made the charts feel slow to answer.
 */
( function () {
	'use strict';

	var tip = null;

	function show( target, event ) {
		if ( ! tip ) {
			tip = document.createElement( 'div' );
			tip.className = 'pr-chart-tip';
			tip.setAttribute( 'aria-hidden', 'true' );
			document.body.appendChild( tip );
		}

		tip.textContent = target.getAttribute( 'data-tip' );
		tip.style.display = 'block';
		move( event );
	}

	function move( event ) {
		var x;
		var y;

		if ( ! tip || tip.style.display !== 'block' ) {
			return;
		}

		x = event.clientX + 14;
		y = event.clientY + 14;

		if ( x + tip.offsetWidth > window.innerWidth - 8 ) {
			x = event.clientX - tip.offsetWidth - 14;
		}

		if ( y + tip.offsetHeight > window.innerHeight - 8 ) {
			y = event.clientY - tip.offsetHeight - 14;
		}

		tip.style.left = x + 'px';
		tip.style.top = y + 'px';
	}

	function hide() {
		if ( tip ) {
			tip.style.display = 'none';
		}
	}

	document.addEventListener( 'mouseover', function ( event ) {
		var target = event.target.closest ? event.target.closest( '[data-tip]' ) : null;

		if ( target ) {
			show( target, event );
		} else {
			hide();
		}
	} );

	document.addEventListener( 'mousemove', move );
	document.addEventListener( 'scroll', hide, true );
}() );
