( function( $ ) {
	'use strict';

	$( function() {
		var types = window.veloxSubProductTypes || {};

		if ( types.simple ) {
			$( '.product_data_tabs .general_tab, .options_group.pricing, .show_if_simple' )
				.addClass( 'show_if_' + types.simple );
		}
		if ( types.variable ) {
			$( '.variations_tab, .enable_variation' )
				.addClass( 'show_if_' + types.variable );
		}

		$( '#product-type' ).trigger( 'change' );
	} );
}( jQuery ) );
