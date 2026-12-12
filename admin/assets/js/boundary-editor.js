/**
 * Runs only on WooCommerce > Settings > Shipping > ZoneShip:
 *  1) Store pin + Places Autocomplete on the store address field
 *  2) Radius circle bound live to the radius number field
 *
 * Once the map is ready it fires `zoneship_admin_map_ready` on document with
 * { map, circle } — the Premium module's own script (premium-admin.js, only
 * in the Premium zip) hooks in there for the polygon editor.
 */
( function ( $ ) {
	'use strict';

	if ( 'undefined' === typeof ZoneShipAdminMap ) {
		return;
	}

	var STORE_LAT   = parseFloat( ZoneShipAdminMap.storeLat );
	var STORE_LNG   = parseFloat( ZoneShipAdminMap.storeLng );
	var RADIUS_KM   = parseFloat( ZoneShipAdminMap.radiusKm ) || 25; // already converted to km server-side.
	var KM_PER_UNIT = parseFloat( ZoneShipAdminMap.kmPerUnit ) || 1; // the radius INPUT is in the configured unit.

	function t( key ) {
		return ( ZoneShipAdminMap.i18n && ZoneShipAdminMap.i18n[ key ] ) || key;
	}

	var map, storeMarker, overlayCircle;

	function showMapFallback( $canvas ) {
		$canvas.text( t( 'noApiKey' ) ).addClass( 'zoneship-map-canvas--fallback' );
	}

	function initMap() {
		var $canvas = $( '#zoneship-admin-map' );

		if ( ! $canvas.length ) {
			return;
		}

		if ( ! ZoneShipAdminMap.hasApiKey || ! window.ZoneShipMaps ) {
			showMapFallback( $canvas );
			return;
		}

		window.ZoneShipMaps.load( ZoneShipAdminMap.mapsScriptUrl ).then( function ( libs ) {
			buildMap( libs, $canvas );
		} ).catch( function ( err ) {
			if ( window.console ) {
				console.error( 'ZoneShip admin: map init failed', err );
			}
			showMapFallback( $canvas );
		} );
	}

	function buildMap( libs, $canvas ) {
		var storePos = { lat: STORE_LAT || 0, lng: STORE_LNG || 0 };

		map = new libs.Map( $canvas.get( 0 ), {
			center: storePos,
			zoom: STORE_LAT ? 11 : 2,
			mapId: ZoneShipAdminMap.mapId,
		} );

		storeMarker = window.ZoneShipMaps.createMarker( libs, {
			map: map,
			position: storePos,
			glyph: 'A',
			draggable: true,
			title: t( 'storeMarker' ),
			onDragEnd: function ( pos ) {
				setStoreCoords( pos.lat, pos.lng );
			},
		} );

		try {
			initAutocomplete( libs );
		} catch ( err ) {
			if ( window.console ) {
				console.error( 'ZoneShip admin: autocomplete init failed', err );
			}
		}

		initRadiusCircle();

		$( document ).trigger( 'zoneship_admin_map_ready', [ { map: map, circle: overlayCircle } ] );
	}

	function setStoreCoords( lat, lng ) {
		$( '#zoneship_store_lat' ).val( lat );
		$( '#zoneship_store_lng' ).val( lng );

		if ( overlayCircle ) {
			overlayCircle.setCenter( { lat: lat, lng: lng } );
		}
	}

	function initAutocomplete( libs ) {
		window.ZoneShipMaps.attachAutocomplete( libs, $( '#zoneship_store_address' ).get( 0 ), {
			attribution: t( 'poweredByGoogle' ),
			getBias: function () {
				return STORE_LAT ? map.getBounds() || null : null;
			},
			onSelect: function ( place ) {
				map.panTo( { lat: place.lat, lng: place.lng } );
				map.setZoom( 14 );
				storeMarker.position = { lat: place.lat, lng: place.lng };
				setStoreCoords( place.lat, place.lng );
			},
		} );
	}

	function initRadiusCircle() {
		overlayCircle = new google.maps.Circle( {
			center: { lat: STORE_LAT || 0, lng: STORE_LNG || 0 },
			radius: RADIUS_KM * 1000,
			map: map,
			clickable: false,
			strokeColor: '#2c7be5',
			fillColor: '#2c7be5',
			fillOpacity: 0.12,
		} );

		$( '#zoneship_boundary_radius_km' )
			.off( 'input.zoneship change.zoneship' )
			.on( 'input.zoneship change.zoneship', function () {
				var km = ( parseFloat( $( this ).val() ) || 0 ) * KM_PER_UNIT;
				overlayCircle.setRadius( km * 1000 );
			} );
	}

	$( initMap );
} )( jQuery );
