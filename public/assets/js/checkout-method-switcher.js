/**
 * Skins the 3 native WooCommerce shipping-method radios as cards without
 * touching how WooCommerce actually calculates rates. The native
 * shipping-method list (whatever markup the active theme/plugin renders it
 * with — a <ul>, a custom <table>, etc.) still exists in the DOM (just
 * visually hidden) and is what actually gets submitted at checkout.
 *
 * `selectedMethod` (which panel/card is visually active) is OUR state,
 * driven only by explicit customer actions (clicking a card; defaulting to
 * the distance method on first load). We deliberately do NOT let
 * WooCommerce's automatic "check the first available rate" behaviour drive
 * the visible panel — the distance method genuinely has no rate until a pin
 * is placed, so on a fresh checkout WC would auto-check e.g. Regional
 * instead, silently hiding the map panel the customer never chose.
 *
 * Panels are never destroyed/re-rendered when switching methods, only
 * shown/hidden, so anything the customer already typed (pin position,
 * region, postcode, pickup selection) survives switching methods and back.
 */
( function ( $ ) {
	'use strict';

	var METHOD_IDS     = [ 'zoneship_distance', 'zoneship_regional', 'zoneship_pickup' ];
	var DEFAULT_METHOD  = METHOD_IDS[ 0 ];

	$( function () {
		var $selector      = $( '#zoneship-method-selector' );
		var selectedMethod = DEFAULT_METHOD;

		if ( ! $selector.length ) {
			return;
		}

		function findNativeRadio( methodId ) {
			return $( 'input[name^="shipping_method"]' )
				.filter( function () {
					return 0 === String( $( this ).val() ).indexOf( methodId );
				} )
				.first();
		}

		function hideNativeMethodList() {
			var $radios = $( 'input[name^="shipping_method"]' );

			if ( $radios.length ) {
				$radios.closest( 'ul, table, .shipping__table' ).addClass( 'zoneship-native-hidden' );
			}

			$( 'ul.woocommerce-shipping-methods, table.shipping__table' ).addClass( 'zoneship-native-hidden' );
		}

		function applyActiveStyles() {
			METHOD_IDS.forEach( function ( id ) {
				var isActive = id === selectedMethod;
				$selector.find( '.zoneship-method-card[data-method="' + id + '"]' ).toggleClass( 'zoneship-method-card--active', isActive );
				$selector.find( '.zoneship-method-panel[data-panel="' + id + '"]' ).toggle( isActive );
			} );
		}

		function activatePanel( methodId ) {
			var changed = methodId !== selectedMethod;

			selectedMethod = methodId;
			applyActiveStyles();

			if ( changed ) {
				$( document.body ).trigger( 'zoneship_method_activated', [ selectedMethod ] );
			}
		}

		/**
		 * The order review table's native "Shipping" row gets its content
		 * hidden by hideNativeMethodList(), which means the shipping price
		 * disappeared from the order summary entirely. This inserts a
		 * clean, always-visible replacement row right after it, kept in
		 * sync on every syncFromNative() call.
		 */
		function updateShippingSummaryRow() {
			var $card = $selector.find( '.zoneship-method-card[data-method="' + selectedMethod + '"]' );
			var label = $.trim( $card.find( '.zoneship-method-card__header' ).text() );
			var price = $.trim( $selector.find( '[data-price-for="' + selectedMethod + '"]' ).text() );

			if ( ! price || ! label ) {
				$( '#zoneship-shipping-summary-row' ).remove();
				return;
			}

			var $nativeRow = $( 'tr.woocommerce-shipping-totals' ).first();

			if ( ! $nativeRow.length ) {
				return; // theme doesn't use the standard WC totals table structure.
			}

			var $summaryRow = $( '#zoneship-shipping-summary-row' );

			if ( ! $summaryRow.length ) {
				$summaryRow = $( '<tr id="zoneship-shipping-summary-row" class="woocommerce-shipping-totals shipping"><th></th><td></td></tr>' );
				$nativeRow.after( $summaryRow );
			}

			var shippingLabel = ( window.ZoneShipCheckout && ZoneShipCheckout.i18n && ZoneShipCheckout.i18n.shippingLabel ) || 'Shipping';

			$summaryRow.find( 'th' ).text( shippingLabel );
			$summaryRow.find( 'td' ).text( label + ' — ' + price );
		}

		function syncFromNative() {
			hideNativeMethodList();

			METHOD_IDS.forEach( function ( methodId ) {
				var $radio = findNativeRadio( methodId );
				var $card  = $selector.find( '.zoneship-method-card[data-method="' + methodId + '"]' );
				var $price = $selector.find( '[data-price-for="' + methodId + '"]' );

				if ( ! $radio.length ) {
					if ( methodId !== selectedMethod ) {
						$card.addClass( 'zoneship-method-card--unavailable' );
					}
					$price.html( '&nbsp;' );
					return;
				}

				$card.removeClass( 'zoneship-method-card--unavailable' );

				var $row      = $radio.closest( 'li, tr' );
				var priceText = $row.length ? $.trim( $row.find( '.woocommerce-Price-amount' ).first().text() ) : '';

				$price.text( priceText || '0' );
			} );

			applyActiveStyles();

			var $selectedRadio = findNativeRadio( selectedMethod );

			if ( $selectedRadio.length ) {
				if ( ! $selectedRadio.is( ':checked' ) ) {
					$selectedRadio.prop( 'checked', true ).trigger( 'change' );
				}
			} else {
				$( 'input[name^="shipping_method"]:checked' ).prop( 'checked', false );
			}

			updateShippingSummaryRow();
		}

		$selector.on( 'click keypress', '.zoneship-method-card', function ( e ) {
			if ( 'keypress' === e.type && 13 !== e.which && 32 !== e.which ) {
				return;
			}

			e.preventDefault();

			var methodId = $( this ).data( 'method' );

			activatePanel( methodId );

			var $radio = findNativeRadio( methodId );

			if ( $radio.length && ! $radio.is( ':checked' ) ) {
				$radio.prop( 'checked', true ).trigger( 'change' );
			}
		} );

		$( document.body ).on( 'updated_checkout', syncFromNative );

		applyActiveStyles();
		syncFromNative();
	} );
} )( jQuery );
