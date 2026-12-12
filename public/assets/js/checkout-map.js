/**
 * Distance-based delivery map widget: geolocation, Places Autocomplete on
 * the existing billing address_1 field, a draggable pin, the straight
 * A(store)->B(customer) line, the radius/polygon service-area overlay, and the
 * debounced AJAX round-trip that turns a pin move into a server-verified
 * distance + price. Also drives the pickup-location widget's details/nav
 * buttons once a location is selected (the Premium pickup map preview
 * listens to the `zoneship_pickup_map` event, and the Premium driving-route
 * line listens to `zoneship_pin_moved`).
 *
 * Works on both checkouts. On the Blocks checkout, checkout-blocks.js renders
 * the same markup (as a slot fill) and sets window.ZoneShipCheckoutHost
 * (address input selector, rate refresh, order lock) — see host() below.
 *
 * All coordinate math that decides price/eligibility happens server-side in
 * class-zoneship-ajax.php / class-zoneship-shipping-method.php — this file
 * only ever sends lat/lng and renders what the server answers.
 */
( function ( $ ) {
	'use strict';

	if ( 'undefined' === typeof ZoneShipCheckout ) {
		return;
	}

	// wp_localize_script() casts every top-level scalar to a string, and the
	// Google Maps API rejects strings for lat/lng — normalize once instead
	// of relying on implicit coercion everywhere below.
	var STORE_LAT   = parseFloat( ZoneShipCheckout.storeLat );
	var STORE_LNG   = parseFloat( ZoneShipCheckout.storeLng );
	var RADIUS_KM   = parseFloat( ZoneShipCheckout.radiusKm ) || 25;
	var DEBOUNCE_MS = parseInt( ZoneShipCheckout.debounceMs, 10 ) || 700;

	var map, mapsLibs, storeMarker, customerMarker, polyline, overlay, geocoder;
	var mapInitialized = false;
	var mapCanvasEl     = null; // the canvas the map was built in (Blocks may re-render it).
	var debounceTimer  = null;
	var outOfArea      = false;
	var pendingPosition = null; // a pin set (geolocation) before the map finished loading.

	function t( key ) {
		return ( ZoneShipCheckout.i18n && ZoneShipCheckout.i18n[ key ] ) || key;
	}

	/** Blocks checkout adapter, or null on the classic checkout. */
	function host() {
		return window.ZoneShipCheckoutHost || null;
	}

	function getAddressField() {
		var h = host();
		return $( ( h && h.addressInput ) || '#billing_address_1' ).first();
	}

	/** Asks WooCommerce to recalculate the shipping rates. */
	function refreshRates() {
		var h = host();

		if ( h && h.refreshRates ) {
			h.refreshRates();
		} else {
			$( document.body ).trigger( 'update_checkout' );
		}
	}

	function formatDistance( km ) {
		km = parseFloat( km ) || 0;
		if ( 'mile' === ZoneShipCheckout.unit ) {
			return ( km / 1.609344 ).toFixed( 1 ) + ' ' + t( 'unitMile' );
		}
		return km.toFixed( 1 ) + ' ' + t( 'unitKm' );
	}

	/**
	 * Widget elements start hidden via the zoneship-hidden class (no inline
	 * styles in markup); toggling the class instead of
	 * .show()/.hide() keeps each element's own CSS display (flex etc.).
	 */
	function setVisible( $el, visible ) {
		$el.toggleClass( 'zoneship-hidden', ! visible );
	}

	function loadMaps() {
		return window.ZoneShipMaps.load( ZoneShipCheckout.mapsScriptUrl );
	}

	function showMapFallback( $canvas ) {
		$canvas.text( t( 'noApiKey' ) ).addClass( 'zoneship-map-canvas--fallback' );
	}

	function initMap() {
		var $canvas = $( '#zoneship-map-canvas' );

		// Built already, in the canvas that is still on the page.
		if ( mapInitialized && $canvas.get( 0 ) === mapCanvasEl ) {
			return;
		}

		mapInitialized = true;
		mapCanvasEl    = $canvas.get( 0 ) || null;
		map            = null;
		customerMarker = null;

		if ( ! ZoneShipCheckout.hasApiKey || ! $canvas.length || ! window.ZoneShipMaps ) {
			showMapFallback( $canvas );
			return;
		}

		loadMaps().then( function ( libs ) {
			buildMap( libs, $canvas );
		} ).catch( function ( err ) {
			if ( window.console ) {
				console.error( 'ZoneShip: map init failed', err );
			}
			showMapFallback( $canvas );
		} );
	}

	function buildMap( libs, $canvas ) {
		var storePos = { lat: STORE_LAT, lng: STORE_LNG };

		mapsLibs = libs;

		map = new libs.Map( $canvas.get( 0 ), {
			center: storePos,
			zoom: 12,
			mapId: ZoneShipCheckout.mapId,
		} );

		geocoder = libs.Geocoder ? new libs.Geocoder() : null;

		storeMarker = window.ZoneShipMaps.createMarker( libs, {
			map: map,
			position: storePos,
			glyph: 'A',
			title: t( 'storeMarker' ),
		} );

		polyline = new google.maps.Polyline( {
			path: [ storePos, storePos ],
			map: null,
			clickable: false,
			strokeColor: '#2c7be5',
			strokeWeight: 3,
		} );

		drawOverlay();

		map.addListener( 'click', function ( e ) {
			var pos = { lat: e.latLng.lat(), lng: e.latLng.lng() };
			ensureCustomerMarker( pos );
			handleNewPosition( pos.lat, pos.lng, true );
		} );

		window.ZoneShipMaps.attachAutocomplete( libs, getAddressField().get( 0 ), {
			attribution: t( 'poweredByGoogle' ),
			getBias: function () {
				return map.getBounds() || null;
			},
			onSelect: function ( place ) {
				map.panTo( { lat: place.lat, lng: place.lng } );
				ensureCustomerMarker( { lat: place.lat, lng: place.lng } );
				handleNewPosition( place.lat, place.lng, false );
			},
		} );

		if ( 'radius' === ZoneShipCheckout.boundaryType && 'road' === ZoneShipCheckout.radiusMeasure ) {
			setVisible( $( '#zoneship-road-measure-note' ), true );
		}

		if ( pendingPosition ) {
			map.panTo( pendingPosition );
			ensureCustomerMarker( pendingPosition );
			pendingPosition = null;
		}
	}

	function ensureCustomerMarker( pos ) {
		if ( customerMarker ) {
			customerMarker.position = pos;
			return;
		}

		customerMarker = window.ZoneShipMaps.createMarker( mapsLibs, {
			map: map,
			position: pos,
			glyph: 'B',
			draggable: true,
			title: t( 'yourAddress' ),
			onDragEnd: function ( p ) {
				handleNewPosition( p.lat, p.lng, true );
			},
		} );

		if ( polyline ) {
			polyline.setMap( map );
		}
	}

	function drawOverlay() {
		var storePos = { lat: STORE_LAT, lng: STORE_LNG };

		if ( 'polygon' === ZoneShipCheckout.boundaryType && ZoneShipCheckout.polygon && ZoneShipCheckout.polygon.length >= 3 ) {
			overlay = new google.maps.Polygon( {
				paths: ZoneShipCheckout.polygon,
				map: map,
				clickable: false,
				strokeColor: '#2c7be5',
				fillColor: '#2c7be5',
				fillOpacity: 0.12,
				strokeOpacity: 0.6,
				strokeWeight: 1,
			} );
		} else {
			var isRoadMeasure = 'road' === ZoneShipCheckout.radiusMeasure;

			overlay = new google.maps.Circle( {
				center: storePos,
				radius: RADIUS_KM * 1000,
				map: map,
				clickable: false,
				strokeColor: '#2c7be5',
				fillColor: '#2c7be5',
				fillOpacity: isRoadMeasure ? 0.06 : 0.12,
				strokeOpacity: isRoadMeasure ? 0.25 : 0.6,
				strokeWeight: 1,
			} );
		}
	}

	function reverseGeocodeToAddressField( lat, lng ) {
		if ( ! geocoder ) {
			return;
		}

		geocoder.geocode( { location: { lat: lat, lng: lng } }, function ( results, status ) {
			if ( 'OK' === status && results[ 0 ] ) {
				var $field = getAddressField().val( results[ 0 ].formatted_address );

				// React-controlled input on the Blocks checkout needs the event.
				if ( host() ) {
					$field.trigger( 'change' );
				}
			}
		} );
	}

	function handleNewPosition( lat, lng, doReverseGeocode ) {
		if ( polyline ) {
			polyline.setMap( map );
			polyline.setPath( [ { lat: STORE_LAT, lng: STORE_LNG }, { lat: lat, lng: lng } ] );
		}

		// Lets the Premium module draw the driving route (it debounces and
		// hides the straight line itself). The Free plugin makes no Routes call.
		$( document.body ).trigger( 'zoneship_pin_moved', [ {
			map: map,
			straightLine: polyline,
			lat: lat,
			lng: lng,
		} ] );

		if ( doReverseGeocode ) {
			reverseGeocodeToAddressField( lat, lng );
		}

		clearTimeout( debounceTimer );
		debounceTimer = setTimeout( function () {
			sendCoordinatesToServer( lat, lng );
		}, DEBOUNCE_MS );
	}

	function sendCoordinatesToServer( lat, lng ) {
		$.post( ZoneShipCheckout.ajaxUrl, {
			lat: lat,
			lng: lng,
			nonce: ZoneShipCheckout.nonce,
		} )
			.done( function ( response ) {
				if ( ! response || ! response.success ) {
					showWarning( ( response && response.data && response.data.message ) || t( 'calcError' ) );
					return;
				}

				renderResult( response.data );
			} )
			.fail( function () {
				showWarning( t( 'calcError' ) );
			} );
	}

	/**
	 * Locks/unlocks the "Place order" button while the distance method is
	 * the open one and the chosen pin is outside the delivery zone.
	 */
	function applyOrderLock() {
		var distanceOpen = $( '.zoneship-method-panel[data-panel="zoneship_distance"]' ).is( ':visible' );
		var lock         = outOfArea && distanceOpen;
		var $btn         = $( '#place_order' );
		var h            = host();

		if ( h && h.setOrderLock ) {
			h.setOrderLock( lock, t( 'outOfAreaOrder' ) );
			return;
		}

		$btn.prop( 'disabled', lock ).toggleClass( 'zoneship-order-locked', lock );

		if ( lock ) {
			if ( ! $( '#zoneship-place-order-note' ).length ) {
				$btn.after( '<p id="zoneship-place-order-note" class="zoneship-area-warning" role="alert"></p>' );
			}
			$( '#zoneship-place-order-note' ).text( t( 'outOfAreaOrder' ) );
		} else {
			$( '#zoneship-place-order-note' ).remove();
		}
	}

	function showWarning( message ) {
		setVisible( $( '#zoneship-area-warning' ).text( message ), true );
		setVisible( $( '#zoneship-distance-info' ), false );
		refreshRates();
	}

	function renderResult( data ) {
		if ( ! data.is_within_area && ! data.outside_allowed ) {
			outOfArea = true;
			applyOrderLock();

			var message = t( 'outOfArea' );

			if ( null !== data.distance_km && null !== data.radius_limit_km && undefined !== data.radius_limit_km ) {
				message = t( 'outOfAreaWithKm' )
					.replace( '{distance}', formatDistance( data.distance_km ) )
					.replace( '{limit}', formatDistance( data.radius_limit_km ) );
			}

			showWarning( message );
			return;
		}

		outOfArea = false;
		applyOrderLock();

		if ( ! data.is_within_area && data.outside_allowed ) {
			setVisible( $( '#zoneship-area-warning' ).text( t( 'outsideNote' ) ), true );
		} else {
			setVisible( $( '#zoneship-area-warning' ), false );
		}

		var $info = $( '#zoneship-distance-info' );
		$info.find( '.zoneship-distance-info__distance' ).text( t( 'distanceLabel' ) + ': ' + formatDistance( data.distance_km ) );
		$info.find( '.zoneship-distance-info__source' ).text(
			'google_routes' === data.distance_source ? t( 'sourceReal' ) : t( 'sourceEstimate' )
		);

		var $free = $info.find( '.zoneship-distance-info__free' );

		if ( data.free_shipping && data.free_shipping_message ) {
			// Plain text: the server strips the price markup before sending.
			setVisible( $free.text( data.free_shipping_message ), true );
		} else {
			setVisible( $free, false );
		}

		setVisible( $info, true );

		refreshRates();
	}

	function locateMe() {
		if ( ! navigator.geolocation ) {
			showWarning( t( 'geoUnsupported' ) );
			return;
		}

		var $btn = $( '#zoneship-locate-btn' );
		$btn.prop( 'disabled', true ).text( t( 'locating' ) );

		navigator.geolocation.getCurrentPosition(
			function ( position ) {
				var lat = position.coords.latitude;
				var lng = position.coords.longitude;

				restoreLocateBtn( $btn );

				if ( ! mapInitialized ) {
					initMap();
				}

				if ( map ) {
					map.panTo( { lat: lat, lng: lng } );
					ensureCustomerMarker( { lat: lat, lng: lng } );
				} else {
					pendingPosition = { lat: lat, lng: lng };
				}

				handleNewPosition( lat, lng, true );
			},
			function () {
				restoreLocateBtn( $btn );
				showWarning( t( 'geoDenied' ) );
			}
		);
	}

	function restoreLocateBtn( $btn ) {
		$btn.prop( 'disabled', false ).text( $btn.data( 'original-label' ) );
	}

	/* ---- Pickup widget: details / nav links / static map for the selected location ---- */

	var pickupsById = {};
	( ZoneShipCheckout.pickups || [] ).forEach( function ( pickup ) {
		pickupsById[ pickup.id ] = pickup;
	} );

	function escapeHtml( str ) {
		return $( '<div>' ).text( str || '' ).html();
	}

	function renderPickupSelection( pickup ) {
		var $details = $( '.zoneship-pickup-details' );
		var $navBtns = $( '.zoneship-pickup-nav-buttons' );
		var $mapPrev = $( '.zoneship-pickup-map-preview' );

		if ( ! pickup ) {
			$details.empty();
			$navBtns.empty();
			$mapPrev.empty();
			return;
		}

		var detailsHtml = '<p class="zoneship-pickup-address">' + escapeHtml( pickup.address ) + '</p>';
		if ( pickup.hours ) {
			detailsHtml += '<p class="zoneship-pickup-hours"><strong>' + escapeHtml( t( 'hours' ) ) + ':</strong> ' + escapeHtml( pickup.hours ) + '</p>';
		}
		$details.html( detailsHtml );

		if ( pickup.lat && pickup.lng ) {
			var coords     = pickup.lat + ',' + pickup.lng;
			var googleUrl  = 'https://www.google.com/maps/dir/?api=1&destination=' + encodeURIComponent( coords );
			var wazeUrl    = 'https://waze.com/ul?ll=' + encodeURIComponent( coords ) + '&navigate=yes';
			var yandexUrl  = 'yandexmaps://maps.yandex.ru/?pt=' + encodeURIComponent( pickup.lng + ',' + pickup.lat ) + '&z=16&l=map';
			var geoUrl     = 'geo:' + encodeURIComponent( coords ) + '?q=' + encodeURIComponent( coords );

			$navBtns.html(
				'<a class="button zoneship-nav-btn zoneship-nav-btn--google" href="' + googleUrl + '" target="_blank" rel="noopener noreferrer">' + escapeHtml( t( 'getDirections' ) ) + ' (Google)</a> ' +
				'<a class="button zoneship-nav-btn zoneship-nav-btn--waze" href="' + wazeUrl + '" target="_blank" rel="noopener noreferrer">Waze</a> ' +
				'<a class="button zoneship-nav-btn zoneship-nav-btn--yandex" href="' + yandexUrl + '">Yandex</a> ' +
				'<a class="zoneship-pickup-widget__other-app" href="' + geoUrl + '">' + escapeHtml( t( 'getDirections' ) ) + '</a>'
			);

			// The map itself is drawn by the Premium module (premium-checkout.js).
			if ( ZoneShipCheckout.showPickupMap && ZoneShipCheckout.hasApiKey ) {
				$mapPrev.html(
					'<a href="' + googleUrl + '" target="_blank" rel="noopener noreferrer" class="zoneship-pickup-widget__map-preview" id="zoneship-pickup-map"></a>'
				);
				$( document.body ).trigger( 'zoneship_pickup_map', [ pickup ] );
			} else {
				$mapPrev.empty();
			}
		} else {
			$navBtns.empty();
			$mapPrev.empty();
		}
	}

	$( document.body ).on( 'change', '#zoneship_pickup_location', function () {
		renderPickupSelection( pickupsById[ $( this ).val() ] );
	} );

	// Delegated: on the Blocks checkout the button is rendered later (React).
	$( document.body ).on( 'click', '#zoneship-locate-btn', function ( e ) {
		var $btn = $( e.currentTarget );

		e.preventDefault();

		if ( undefined === $btn.data( 'original-label' ) ) {
			$btn.data( 'original-label', $btn.text() );
		}

		locateMe();
	} );

	// Bound immediately, not on DOM ready: the Blocks checkout may render
	// (and fire this) before jQuery's ready handlers run.
	$( document.body ).on( 'zoneship_method_activated', function ( e, methodId ) {
		if ( 'zoneship_distance' === methodId ) {
			initMap();
		}

		applyOrderLock();
	} );

	$( document.body ).on( 'updated_checkout', applyOrderLock );

	$( function () {
		if ( $( '.zoneship-method-panel[data-panel="zoneship_distance"]' ).is( ':visible' ) ) {
			initMap();
		}
	} );
} )( jQuery );
