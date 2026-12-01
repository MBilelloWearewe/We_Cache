/*!
 * We Cache — lazy backgrounds (G8.2).
 *
 * Only loaded when "Diferir fondos" is on. The optimizer moves the inline
 * `background-image` of a Divi section to `data-we-bg`; this script puts it
 * back when the section is about to enter the viewport. No dependencies, no
 * globals, under 2 KB.
 */
( function () {
	'use strict';

	var nodes = document.querySelectorAll( '[data-we-bg]' );

	if ( ! nodes.length ) {
		return;
	}

	function apply( node ) {
		var url = node.getAttribute( 'data-we-bg' );

		if ( ! url ) {
			return;
		}

		node.style.backgroundImage = 'url("' + url.replace( /"/g, '%22' ) + '")';
		node.removeAttribute( 'data-we-bg' );
		node.classList.remove( 'we-cache-bg' );
	}

	if ( ! ( 'IntersectionObserver' in window ) ) {
		Array.prototype.forEach.call( nodes, apply );
		return;
	}

	var observer = new IntersectionObserver(
		function ( entries ) {
			entries.forEach( function ( entry ) {
				if ( ! entry.isIntersecting ) {
					return;
				}

				apply( entry.target );
				observer.unobserve( entry.target );
			} );
		},
		{ rootMargin: '300px 0px' }
	);

	Array.prototype.forEach.call( nodes, function ( node ) {
		observer.observe( node );
	} );
}() );
