/**
 * ZoneShip on the WooCommerce Checkout block.
 *
 * Renders the same 3-card method selector + panels as the classic checkout
 * (checkout-method-selector.php and friends) as a fill of the
 * ExperimentalOrderShippingPackages slot (inside the "Shipping options"
 * step). No build step: plain wp.element.createElement.
 *
 * - The map itself is driven by checkout-map.js, which works off the same
 *   element ids/classes; this file gives it a small adapter through
 *   window.ZoneShipCheckoutHost (own address search input, rate refresh via
 *   extensionCartUpdate(), order lock via the checkout validation store).
 * - Region / postcode / address detail / pickup location are sent to the
 *   server with extensionCartUpdate( { namespace: 'zoneship' } ) and kept in
 *   the session (ZoneShip_Checkout::store_api_update()); the order is
 *   validated and its meta written from there in guard_store_api_checkout().
 * - Like the classic card skin, the visible panel is OUR state: the distance
 *   rate only exists once a pin is placed, so WooCommerce's own "first rate
 *   wins" choice must not hide the map. When the chosen method has a rate,
 *   it is selected in the native list; until the distance rate exists
 *   (no pin yet) "Place order" is blocked with a validation error. A real
 *   click on WooCommerce's own rate radios is followed (another plugin's
 *   rate closes the ZoneShip panels: method '').
 * - Cash on delivery is hidden while the Regional rate is selected (same
 *   rule as the classic checkout's woocommerce_available_payment_gateways
 *   filter, which the server still enforces).
 */
( function ( $, wp, wc ) {
	'use strict';

	if (
		'undefined' === typeof ZoneShipCheckout ||
		! wp || ! wp.element || ! wp.plugins || ! wp.data ||
		! wc || ! wc.blocksCheckout || ! wc.blocksCheckout.ExperimentalOrderShippingPackages
	) {
		return;
	}

	var el                = wp.element.createElement;
	var useState          = wp.element.useState;
	var useEffect         = wp.element.useEffect;
	var useRef            = wp.element.useRef;
	var useSelect         = wp.data.useSelect;
	var blocksCheckout    = wc.blocksCheckout;
	var CART_STORE        = 'wc/store/cart';
	var VALIDATION_STORE  = 'wc/store/validation';
	var LOCK_ERROR_ID     = 'zoneship-out-of-area';
	var NO_RATE_ERROR_ID  = 'zoneship-no-rate';
	var METHOD_IDS        = [ 'zoneship_distance', 'zoneship_regional', 'zoneship_pickup' ];
	var NS                = ZoneShipCheckout.storeApiNs || 'zoneship';
	var cfg               = ZoneShipCheckout;

	function t( key ) {
		return ( cfg.i18n && cfg.i18n[ key ] ) || key;
	}

	function pushToServer( data ) {
		if ( 'function' !== typeof blocksCheckout.extensionCartUpdate ) {
			return;
		}

		blocksCheckout.extensionCartUpdate( { namespace: NS, data: data || {} } ).catch( function ( err ) {
			if ( window.console ) {
				console.warn( 'ZoneShip: cart update failed', err );
			}
		} );
	}

	/* ---- Adapter for checkout-map.js ---- */

	window.ZoneShipCheckoutHost = {
		addressInput: '#zoneship-address-search',
		refreshRates: function () {
			// The pin is already in the session (wc_ajax=zoneship_calculate);
			// an empty update makes the Store API recalculate the rates.
			pushToServer( {} );
		},
		setOrderLock: function ( lock, message ) {
			var dispatch = wp.data.dispatch( VALIDATION_STORE );

			if ( ! dispatch ) {
				return;
			}

			if ( lock ) {
				var errors = {};
				errors[ LOCK_ERROR_ID ] = { message: message, hidden: false };
				dispatch.setValidationErrors( errors );
			} else {
				dispatch.clearValidationError( LOCK_ERROR_ID );
			}
		},
	};

	/* ---- Shipping-rate helpers (Store API cart shape) ---- */

	function methodOf( rate ) {
		var id = String( ( rate && ( rate.method_id || rate.rate_id ) ) || '' );

		for ( var i = 0; i < METHOD_IDS.length; i++ ) {
			if ( 0 === id.indexOf( METHOD_IDS[ i ] ) ) {
				return METHOD_IDS[ i ];
			}
		}

		return '';
	}

	/** { method: { rate, packageId } } for the first package offering it. */
	function indexRates( packages ) {
		var found = {};

		( packages || [] ).forEach( function ( pkg ) {
			( pkg.shipping_rates || [] ).forEach( function ( rate ) {
				var m = methodOf( rate );

				if ( m && ! found[ m ] ) {
					found[ m ] = { rate: rate, packageId: pkg.package_id };
				}
			} );
		} );

		return found;
	}

	function selectedMethod( packages ) {
		var selected = '';

		( packages || [] ).forEach( function ( pkg ) {
			( pkg.shipping_rates || [] ).forEach( function ( rate ) {
				if ( rate.selected && ! selected ) {
					selected = methodOf( rate );
				}
			} );
		} );

		return selected;
	}

	function formatPrice( rate ) {
		var minor = parseInt( rate.currency_minor_unit, 10 ) || 0;
		var value = ( parseInt( rate.price, 10 ) || 0 ) / Math.pow( 10, minor );
		var text  = value.toFixed( minor );

		if ( rate.currency_decimal_separator ) {
			text = text.replace( '.', rate.currency_decimal_separator );
		}

		return ( rate.currency_prefix || '' ) + text + ( rate.currency_suffix || '' );
	}

	/* ---- Panels ---- */

	function DistancePanel() {
		return el( 'div', { className: 'zoneship-map-widget' },
			el( 'p', { className: 'zoneship-blocks-field' },
				el( 'label', { htmlFor: 'zoneship-address-search' }, t( 'searchAddress' ) ),
				el( 'input', { type: 'text', id: 'zoneship-address-search', className: 'zoneship-blocks-input', autoComplete: 'off' } )
			),
			el( 'button', { type: 'button', id: 'zoneship-locate-btn', className: 'button zoneship-locate-btn' }, t( 'useMyLocation' ) ),
			el( 'p', { className: 'zoneship-map-widget__hint' }, t( 'mapHint' ) ),
			el( 'div', { id: 'zoneship-map-canvas', className: 'zoneship-map-canvas' } ),
			el( 'p', { id: 'zoneship-road-measure-note', className: 'zoneship-map-widget__hint zoneship-hidden' }, t( 'roadMeasureNote' ) ),
			el( 'div', { id: 'zoneship-distance-info', className: 'zoneship-distance-info zoneship-hidden' },
				el( 'span', { className: 'zoneship-distance-info__distance' } ),
				el( 'span', { className: 'zoneship-distance-info__source' } ),
				el( 'span', { className: 'zoneship-distance-info__free zoneship-hidden' } )
			),
			el( 'div', { id: 'zoneship-area-warning', className: 'zoneship-area-warning zoneship-hidden', role: 'alert' }, t( 'outOfArea' ) )
		);
	}

	function RegionalPanel( props ) {
		var v = props.values;

		return el( 'div', { className: 'zoneship-regional-fields' },
			el( 'p', { className: 'zoneship-blocks-field' },
				el( 'label', { htmlFor: 'zoneship_regional_region' }, t( 'region' ), ' *' ),
				el( 'select', {
					id: 'zoneship_regional_region',
					className: 'zoneship-blocks-input',
					value: v.region,
					onChange: function ( e ) {
						props.onChange( 'region', e.target.value, true );
					},
				},
				el( 'option', { value: '' }, t( 'chooseRegion' ) ),
				( cfg.regions || [] ).map( function ( region ) {
					return el( 'option', { key: region, value: region }, region );
				} ) )
			),
			el( 'p', { className: 'zoneship-blocks-field' },
				el( 'label', { htmlFor: 'zoneship_regional_postcode' }, t( 'postcode' ) ),
				el( 'input', {
					type: 'text',
					id: 'zoneship_regional_postcode',
					className: 'zoneship-blocks-input',
					value: v.postcode,
					onChange: function ( e ) {
						props.onChange( 'postcode', e.target.value, false );
					},
					onBlur: props.onCommit,
				} )
			),
			el( 'p', { className: 'zoneship-blocks-field' },
				el( 'label', { htmlFor: 'zoneship_regional_address_detail' }, t( 'addressDetail' ) ),
				el( 'textarea', {
					id: 'zoneship_regional_address_detail',
					className: 'zoneship-blocks-input',
					rows: 3,
					value: v.detail,
					onChange: function ( e ) {
						props.onChange( 'detail', e.target.value, false );
					},
					onBlur: props.onCommit,
				} )
			)
		);
	}

	function PickupPanel( props ) {
		var pickups = cfg.pickups || [];

		if ( ! pickups.length ) {
			return el( 'p', { className: 'zoneship-pickup-widget__empty' }, t( 'noPickups' ) );
		}

		// Details / nav links / Premium map preview are rendered into the
		// three containers by checkout-map.js on the select's change event.
		return el( 'div', { className: 'zoneship-pickup-widget' },
			el( 'p', { className: 'zoneship-blocks-field' },
				el( 'label', { htmlFor: 'zoneship_pickup_location' }, t( 'pickupLocation' ), ' *' ),
				el( 'select', {
					id: 'zoneship_pickup_location',
					className: 'zoneship-pickup-select zoneship-blocks-input',
					value: props.values.pickup_id,
					onChange: function ( e ) {
						props.onChange( 'pickup_id', e.target.value, true );
					},
				},
				el( 'option', { value: '' }, t( 'choosePickup' ) ),
				pickups.map( function ( p ) {
					return el( 'option', { key: p.id, value: String( p.id ) }, p.name );
				} ) )
			),
			el( 'div', { className: 'zoneship-pickup-details' } ),
			el( 'div', { className: 'zoneship-pickup-map-preview' } ),
			el( 'div', { className: 'zoneship-pickup-nav-buttons' } )
		);
	}

	/* ---- Selector ---- */

	function ZoneShipSelector() {
		var packages = useSelect( function ( select ) {
			var store = select( CART_STORE );
			return store && store.getShippingRates ? store.getShippingRates() : [];
		}, [] );

		var methodState = useState( METHOD_IDS[ 0 ] );
		var method      = methodState[ 0 ];
		var setMethod   = methodState[ 1 ];

		var valuesState = useState( { region: '', postcode: '', detail: '', pickup_id: '' } );
		var values      = valuesState[ 0 ];
		var setValues   = valuesState[ 1 ];

		var pendingRate = useRef( '' );

		var rates = indexRates( packages );

		// The cards are the single source of truth (like the classic skin):
		// whenever the chosen method has a rate that is not the selected
		// one — first load, a rate that just appeared after a pin, or a
		// stale cart response that reverted the selection — select it.
		// WooCommerce's own "first rate wins" choice is never followed.
		useEffect( function () {
			var entry = rates[ method ];

			if ( ! entry || entry.rate.selected ) {
				pendingRate.current = '';
				return;
			}

			if ( pendingRate.current === entry.rate.rate_id ) {
				return;
			}

			var cart = wp.data.dispatch( CART_STORE );

			if ( cart && cart.selectShippingRate ) {
				pendingRate.current = entry.rate.rate_id;
				cart.selectShippingRate( entry.rate.rate_id, entry.packageId ).then( function () {
					pendingRate.current = '';
				}, function () {
					pendingRate.current = '';
				} );
			}
		}, [ method, packages ] );

		// The customer clicked a radio in WooCommerce's own rate list (some
		// themes show it next to the cards). Only real clicks count — our
		// selectShippingRate() and store refreshes fire no change event.
		// A ZoneShip rate opens its card; any other plugin's rate closes
		// the ZoneShip panels so nothing of ours overrides that choice.
		useEffect( function () {
			var selector = '.wc-block-components-shipping-rates-control input[type="radio"]';

			$( document.body ).on( 'change.zoneshipNative', selector, function ( e ) {
				if ( $( e.target ).closest( '#zoneship-method-selector' ).length ) {
					return;
				}

				setMethod( methodOf( { rate_id: e.target.value } ) );
			} );

			return function () {
				$( document.body ).off( 'change.zoneshipNative' );
			};
		}, [] );

		// Distance chosen but no rate yet (no pin): WooCommerce still has
		// another rate selected, so block "Place order" until there is one.
		useEffect( function () {
			var dispatch = wp.data.dispatch( VALIDATION_STORE );

			if ( ! dispatch ) {
				return;
			}

			if ( 'zoneship_distance' === method && ! rates.zoneship_distance ) {
				var errors = {};
				errors[ NO_RATE_ERROR_ID ] = { message: t( 'pinRequired' ), hidden: false };
				dispatch.setValidationErrors( errors );
			} else {
				dispatch.clearValidationError( NO_RATE_ERROR_ID );
			}
		}, [ method, packages ] );

		// Tell checkout-map.js (map init, order lock) about the open panel.
		useEffect( function () {
			$( document.body ).trigger( 'zoneship_method_activated', [ method ] );
		}, [ method ] );

		// Panels unmount with the slot fill; lift the lock if we go away.
		useEffect( function () {
			return function () {
				var dispatch = wp.data.dispatch( VALIDATION_STORE );

				window.ZoneShipCheckoutHost.setOrderLock( false );

				if ( dispatch ) {
					dispatch.clearValidationError( NO_RATE_ERROR_ID );
				}
			};
		}, [] );

		function onChange( key, value, commit ) {
			var next = $.extend( {}, values );
			next[ key ] = value;
			setValues( next );

			if ( commit ) {
				pushToServer( next );
			}
		}

		function onCommit() {
			pushToServer( values );
		}

		function card( id, label ) {
			var entry  = rates[ id ];
			var active = id === method;

			return el( 'div', {
				key: id,
				className: 'zoneship-method-card' + ( active ? ' zoneship-method-card--active' : '' ),
				'data-method': id,
				role: 'button',
				tabIndex: 0,
				'aria-pressed': active,
				onClick: function () {
					setMethod( id );
				},
				onKeyDown: function ( e ) {
					if ( 'Enter' === e.key || ' ' === e.key ) {
						e.preventDefault();
						setMethod( id );
					}
				},
			},
			el( 'div', { className: 'zoneship-method-card__header' }, label ),
			el( 'div', { className: 'zoneship-method-card__price' }, entry ? formatPrice( entry.rate ) : ' ' ) );
		}

		function panel( id, child ) {
			// Hidden, never unmounted: the map and typed values survive switching.
			return el( 'div', {
				key: id,
				className: 'zoneship-method-panel' + ( id === method ? '' : ' zoneship-hidden' ),
				'data-panel': id,
			}, child );
		}

		var panelProps = { values: values, onChange: onChange, onCommit: onCommit };
		// wp_localize_script stringifies: true → "1", false → "".
		var showPickup = !! cfg.showPickup && '0' !== cfg.showPickup;

		// No own heading: the cards sit inside WooCommerce's "Shipping
		// options" step, which already has one.
		return el( 'div', { id: 'zoneship-method-selector', className: 'zoneship-method-selector zoneship-method-selector--blocks', role: 'group', 'aria-label': t( 'methodTitle' ) },
			el( 'div', { className: 'zoneship-method-cards' },
				card( 'zoneship_distance', t( 'cardDistance' ) ),
				card( 'zoneship_regional', t( 'cardRegional' ) ),
				! showPickup ? null : card( 'zoneship_pickup', ( cfg.pickups && cfg.pickups.length ) ? t( 'cardPickup' ) : t( 'cardPickupNone' ) )
			),
			panel( 'zoneship_distance', el( DistancePanel ) ),
			panel( 'zoneship_regional', el( RegionalPanel, panelProps ) ),
			! showPickup ? null : panel( 'zoneship_pickup', el( PickupPanel, panelProps ) )
		);
	}

	wp.plugins.registerPlugin( 'zoneship-checkout', {
		scope: 'woocommerce-checkout',
		render: function () {
			return el( blocksCheckout.ExperimentalOrderShippingPackages, null, el( ZoneShipSelector ) );
		},
	} );

	/* ---- Cash on delivery off for Regional ---- */

	if ( wc.wcBlocksRegistry && 'function' === typeof wc.wcBlocksRegistry.registerPaymentMethodExtensionCallbacks ) {
		var regionalDisabled = cfg.regionalDisabledGateways || [];
		var callbacks        = {};

		// canMakePayment argument: selectedShippingMethods ({ packageId: rateId })
		// and cart.shippingRates (packages); either is enough.
		var isRegionalChosen = function ( arg ) {
			var chosen = ( arg && arg.selectedShippingMethods ) || {};
			var found  = Object.keys( chosen ).some( function ( key ) {
				return 0 === String( chosen[ key ] ).indexOf( 'zoneship_regional' );
			} );

			return found || 'zoneship_regional' === selectedMethod( arg && arg.cart && arg.cart.shippingRates );
		};

		regionalDisabled.forEach( function ( gatewayId ) {
			callbacks[ gatewayId ] = function ( arg ) {
				return ! isRegionalChosen( arg );
			};
		} );

		wc.wcBlocksRegistry.registerPaymentMethodExtensionCallbacks( 'zoneship', callbacks );
	}
} )( jQuery, window.wp, window.wc );
