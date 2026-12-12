/* global jQuery, ZoneShipAdmin */
( function ( $ ) {
	'use strict';

	if ( typeof ZoneShipAdmin === 'undefined' ) {
		return;
	}

	/**
	 * The pickup CRUD "forms" are plain containers, not real <form>
	 * elements — WooCommerce already wraps the whole settings tab in its own
	 * <form id="mainform">, and a real nested <form> here would be invalid
	 * HTML that browsers silently drop. So these submit via fetch to
	 * admin-post.php instead of native form submission.
	 */
	function submitInlineForm( e ) {
		var $container = $( e.currentTarget ).closest( '[data-zoneship-action]' );
		var confirmMsg = $container.data( 'zoneship-confirm' );

		if ( confirmMsg && ! window.confirm( confirmMsg ) ) {
			return;
		}

		var $button = $( e.currentTarget ).prop( 'disabled', true );
		var data    = $container.find( ':input' ).serialize();

		$.post( ZoneShipAdmin.ajaxPostUrl, data )
			.always( function () {
				window.location.reload();
			} )
			.fail( function () {
				$button.prop( 'disabled', false );
			} );
	}
} )( jQuery );
