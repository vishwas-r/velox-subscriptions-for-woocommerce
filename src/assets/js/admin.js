( function( $ ) {
	'use strict';
	$( document ).on( 'woocommerce_variations_loaded', function() {
		$( '.velox-sub-variation-fields' ).closest( '.woocommerce_variation' ).addClass( 'velox-sub-has-fields' );
	} );
}( jQuery ) );
