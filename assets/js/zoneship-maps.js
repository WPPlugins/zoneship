/**
 * Shared Google Maps glue for the admin boundary editor and the checkout map.
 *
 * Built only on the current (non-legacy) Maps JavaScript APIs:
 *  - libraries loaded through google.maps.importLibrary() (loading=async),
 *  - google.maps.marker.AdvancedMarkerElement instead of google.maps.Marker,
 *  - Places API (New) AutocompleteSuggestion instead of
 *    google.maps.places.Autocomplete — attached to an EXISTING <input> (the
 *    WooCommerce billing field / the store address field) with a small
 *    dropdown of our own, because PlaceAutocompleteElement renders its own
 *    input and cannot take over a field WooCommerce already owns,
 *  - google.maps.routes.Route instead of DirectionsService/DirectionsRenderer.
 *
 * Exposed as window.ZoneShipMaps; no build step, plain ES5 + Promises.
 */
( function ( window, document ) {
	'use strict';

	var loadPromise = null;

	function hasImportLibrary() {
		return 'undefined' !== typeof window.google && window.google.maps && 'function' === typeof window.google.maps.importLibrary;
	}

	/**
	 * Guarantees at most ONE Maps JS API instance on the page — loading it
	 * twice (e.g. another plugin's own copy) corrupts its internal custom
	 * elements and silently breaks map click/marker events. If a copy is
	 * already on the page it is reused; importLibrary() works no matter how
	 * that copy was loaded.
	 *
	 * Resolves with the classes ZoneShip needs; optional libraries that fail
	 * to load (Places/Routes not enabled on the key, very old pinned
	 * version) resolve as null so the map itself still works.
	 */
	function load( scriptUrl ) {
		if ( loadPromise ) {
			return loadPromise;
		}

		loadPromise = new Promise( function ( resolve, reject ) {
			if ( ! hasImportLibrary() && ! document.querySelector( 'script[src*="maps.googleapis.com/maps/api/js"]' ) ) {
				if ( ! scriptUrl ) {
					reject( new Error( 'no-script-url' ) );
					return;
				}

				var s   = document.createElement( 'script' );
				s.src   = scriptUrl;
				s.async = true;
				s.onerror = function () {
					reject( new Error( 'script-load-failed' ) );
				};
				document.head.appendChild( s );
			}

			var tries = 0;

			( function waitForApi() {
				if ( hasImportLibrary() ) {
					resolve();
					return;
				}

				if ( ++tries > 150 ) { // ~15s.
					reject( new Error( 'maps-api-timeout' ) );
					return;
				}

				setTimeout( waitForApi, 100 );
			} )();
		} ).then( function () {
			var importLibrary = window.google.maps.importLibrary;

			function optional( name ) {
				return importLibrary( name ).catch( function ( err ) {
					warn( 'library "' + name + '" unavailable', err );
					return null;
				} );
			}

			return Promise.all( [
				importLibrary( 'maps' ),
				importLibrary( 'marker' ),
				optional( 'places' ),
				optional( 'routes' ),
				optional( 'geocoding' ),
			] ).then( function ( libs ) {
				var places = libs[ 2 ];
				var routes = libs[ 3 ];

				return {
					Map: libs[ 0 ].Map,
					AdvancedMarkerElement: libs[ 1 ].AdvancedMarkerElement,
					PinElement: libs[ 1 ].PinElement,
					AutocompleteSuggestion: places && places.AutocompleteSuggestion ? places.AutocompleteSuggestion : null,
					AutocompleteSessionToken: places && places.AutocompleteSessionToken ? places.AutocompleteSessionToken : null,
					Route: routes && routes.Route && 'function' === typeof routes.Route.computeRoutes ? routes.Route : null,
					Geocoder: libs[ 4 ] && libs[ 4 ].Geocoder ? libs[ 4 ].Geocoder : null,
				};
			} );
		} );

		return loadPromise;
	}

	function warn( message, err ) {
		if ( window.console && console.warn ) {
			console.warn( 'ZoneShip maps: ' + message, err || '' );
		}
	}

	/** LatLng | LatLngLiteral | LatLngAltitude -> {lat, lng} numbers. */
	function toLiteral( pos ) {
		if ( ! pos ) {
			return null;
		}

		return {
			lat: 'function' === typeof pos.lat ? pos.lat() : Number( pos.lat ),
			lng: 'function' === typeof pos.lng ? pos.lng() : Number( pos.lng ),
		};
	}

	/**
	 * AdvancedMarkerElement with an optional single-letter pin glyph
	 * ("A" = store, "B" = customer). onDragEnd receives {lat, lng}.
	 */
	function createMarker( libs, opts ) {
		var markerOpts = {
			map: opts.map || null,
			position: opts.position,
			title: opts.title || '',
			gmpDraggable: !! opts.draggable,
		};

		if ( opts.glyph && libs.PinElement ) {
			markerOpts.content = new libs.PinElement( { glyphText: opts.glyph, glyphColor: '#ffffff' } );
		}

		var marker = new libs.AdvancedMarkerElement( markerOpts );

		if ( opts.draggable && 'function' === typeof opts.onDragEnd ) {
			var lastKey = '';

			// "gmp-dragend" only — the legacy "dragend" via addListener()
			// makes Maps log a deprecation warning on every page. The
			// handler still runs once per resulting position.
			var handler = function () {
				var pos = toLiteral( marker.position );
				var key = pos ? pos.lat + ',' + pos.lng : '';

				if ( ! pos || key === lastKey ) {
					return;
				}

				lastKey = key;
				opts.onDragEnd( pos );
			};

			marker.addEventListener( 'gmp-dragend', handler );
		}

		return marker;
	}

	function formattableText( value ) {
		if ( ! value ) {
			return '';
		}

		return 'string' === typeof value.text ? value.text : String( value );
	}

	var acCounter = 0;

	/**
	 * Places (New) autocomplete on an existing text input. The input keeps
	 * its name/id/value (WooCommerce still owns and submits it); suggestions
	 * render in a body-level listbox positioned under the field.
	 *
	 * opts.getBias()  -> LatLngBounds|LatLngBoundsLiteral|null, re-read per request.
	 * opts.onSelect({lat, lng, address}) after the user picks a suggestion.
	 * opts.attribution -> footer text (Google requires attribution for Places
	 * predictions).
	 */
	function attachAutocomplete( libs, input, opts ) {
		if ( ! input || ! libs.AutocompleteSuggestion || ! libs.AutocompleteSessionToken ) {
			return null;
		}

		var listId       = 'zoneship-ac-list-' + ( ++acCounter );
		var list         = document.createElement( 'ul' );
		var suggestions  = [];
		var activeIndex  = -1;
		var sessionToken = null;
		var timer        = null;
		var requestSeq   = 0;
		var disabled     = false;

		list.id        = listId;
		list.className = 'zoneship-ac-list';
		list.setAttribute( 'role', 'listbox' );
		list.hidden = true;
		document.body.appendChild( list );

		// The browser's own address autofill dropdown would sit on top of ours.
		input.setAttribute( 'autocomplete', 'off' );
		input.setAttribute( 'role', 'combobox' );
		input.setAttribute( 'aria-autocomplete', 'list' );
		input.setAttribute( 'aria-controls', listId );
		input.setAttribute( 'aria-expanded', 'false' );

		function position() {
			var rect = input.getBoundingClientRect();

			list.style.top   = ( rect.bottom + window.pageYOffset ) + 'px';
			list.style.left  = ( rect.left + window.pageXOffset ) + 'px';
			list.style.width = rect.width + 'px';
		}

		function close() {
			list.hidden = true;
			suggestions = [];
			activeIndex = -1;
			input.setAttribute( 'aria-expanded', 'false' );
			input.removeAttribute( 'aria-activedescendant' );
		}

		function setActive( index ) {
			var items = list.querySelectorAll( '.zoneship-ac-item' );

			activeIndex = index;

			for ( var i = 0; i < items.length; i++ ) {
				items[ i ].classList.toggle( 'is-active', i === index );
				items[ i ].setAttribute( 'aria-selected', i === index ? 'true' : 'false' );
			}

			if ( index >= 0 && items[ index ] ) {
				input.setAttribute( 'aria-activedescendant', items[ index ].id );
			} else {
				input.removeAttribute( 'aria-activedescendant' );
			}
		}

		function render() {
			list.innerHTML = '';

			if ( ! suggestions.length ) {
				close();
				return;
			}

			suggestions.forEach( function ( prediction, i ) {
				var li   = document.createElement( 'li' );
				var main = document.createElement( 'span' );
				var sub  = document.createElement( 'span' );

				li.id        = listId + '-' + i;
				li.className = 'zoneship-ac-item';
				li.setAttribute( 'role', 'option' );
				li.setAttribute( 'aria-selected', 'false' );

				main.className   = 'zoneship-ac-item__main';
				main.textContent = formattableText( prediction.mainText ) || formattableText( prediction.text );
				sub.className    = 'zoneship-ac-item__sub';
				sub.textContent  = formattableText( prediction.secondaryText );

				li.appendChild( main );
				li.appendChild( sub );

				// mousedown (not click) so the input's blur doesn't close the
				// list before the selection registers.
				li.addEventListener( 'mousedown', function ( e ) {
					e.preventDefault();
					select( i );
				} );

				list.appendChild( li );
			} );

			if ( opts.attribution ) {
				var footer = document.createElement( 'li' );
				footer.className   = 'zoneship-ac-attribution';
				footer.textContent = opts.attribution;
				footer.setAttribute( 'aria-hidden', 'true' );
				list.appendChild( footer );
			}

			position();
			list.hidden = false;
			input.setAttribute( 'aria-expanded', 'true' );
			setActive( -1 );
		}

		function fetchSuggestions() {
			var value = input.value.trim();

			if ( disabled || value.length < 3 ) {
				close();
				return;
			}

			if ( ! sessionToken ) {
				sessionToken = new libs.AutocompleteSessionToken();
			}

			var request = { input: value, sessionToken: sessionToken };
			var bias    = 'function' === typeof opts.getBias ? opts.getBias() : null;

			if ( bias ) {
				request.locationBias = bias;
			}

			var seq = ++requestSeq;

			libs.AutocompleteSuggestion.fetchAutocompleteSuggestions( request ).then( function ( res ) {
				if ( seq !== requestSeq || document.activeElement !== input ) {
					return;
				}

				suggestions = ( res && res.suggestions ? res.suggestions : [] )
					.map( function ( s ) {
						return s.placePrediction;
					} )
					.filter( Boolean );

				render();
			} ).catch( function ( err ) {
				// Typically "Places API (New)" not enabled for this key. Stop
				// here instead of firing a failing (and logged) request per
				// keystroke; the field keeps working as plain text.
				disabled = true;
				close();
				warn( 'address autocomplete disabled — is "Places API (New)" enabled for this API key?', err );
			} );
		}

		function select( index ) {
			var prediction = suggestions[ index ];

			if ( ! prediction ) {
				return;
			}

			var fallbackText = formattableText( prediction.text );
			var place        = prediction.toPlace();

			close();
			input.value = fallbackText;

			place.fetchFields( { fields: [ 'location', 'formattedAddress' ] } ).then( function () {
				// A selection ends the billing session; the next keystroke starts a new one.
				sessionToken = null;

				var loc = toLiteral( place.location );

				input.value = place.formattedAddress || fallbackText;
				triggerChange( input );

				if ( loc && 'function' === typeof opts.onSelect ) {
					opts.onSelect( { lat: loc.lat, lng: loc.lng, address: input.value } );
				}
			} ).catch( function ( err ) {
				sessionToken = null;
				triggerChange( input );
				warn( 'place details request failed', err );
			} );
		}

		input.addEventListener( 'input', function () {
			clearTimeout( timer );
			timer = setTimeout( fetchSuggestions, 250 );
		} );

		input.addEventListener( 'keydown', function ( e ) {
			if ( list.hidden ) {
				return;
			}

			if ( 'ArrowDown' === e.key ) {
				e.preventDefault();
				setActive( Math.min( activeIndex + 1, suggestions.length - 1 ) );
			} else if ( 'ArrowUp' === e.key ) {
				e.preventDefault();
				setActive( Math.max( activeIndex - 1, 0 ) );
			} else if ( 'Enter' === e.key && activeIndex >= 0 ) {
				// Only swallow Enter when a suggestion is highlighted — otherwise
				// it must still submit the form (e.g. WooCommerce checkout).
				e.preventDefault();
				select( activeIndex );
			} else if ( 'Escape' === e.key ) {
				close();
			}
		} );

		input.addEventListener( 'blur', function () {
			setTimeout( close, 150 );
		} );

		window.addEventListener( 'resize', function () {
			if ( ! list.hidden ) {
				position();
			}
		} );

		return { close: close };
	}

	/** Fires both a native and a jQuery change (WooCommerce listens via jQuery). */
	function triggerChange( input ) {
		if ( window.jQuery ) {
			window.jQuery( input ).trigger( 'change' );
		} else {
			input.dispatchEvent( new Event( 'change', { bubbles: true } ) );
		}
	}

	window.ZoneShipMaps = {
		load: load,
		toLiteral: toLiteral,
		createMarker: createMarker,
		attachAutocomplete: attachAutocomplete,
	};
} )( window, document );
