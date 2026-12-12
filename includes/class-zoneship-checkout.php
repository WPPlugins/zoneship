<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Wires the checkout page together: injects the 3-card method selector
 * (distance / regional / pickup) right after the billing form on the
 * classic checkout, or registers the same selector as a slot fill on the
 * Blocks checkout (public/assets/js/checkout-blocks.js, data pushed to the
 * session through a Store API update callback), enqueues the map JS, runs delivery validation, and provides a
 * belt-and-suspenders rate filter in case an out-of-area distance rate ever
 * survives calculate_shipping (e.g. a stale cached rate from a previous
 * boundary). Does not touch payment logic — WooCommerce gateways are
 * untouched except for disabling COD on the Regional method (third-party
 * carrier delivery, no cash collection possible on our end).
 */
class ZoneShip_Checkout {

	const FIELD_NAME   = 'zoneship_pickup_location';
	const NONCE_ACTION = 'zoneship_checkout_nonce';

	/** Store API extensionCartUpdate() namespace used by checkout-blocks.js. */
	const STORE_API_NAMESPACE = 'zoneship';

	const SESSION_KEYS = array(
		'zoneship_customer_lat',
		'zoneship_customer_lng',
		'zoneship_distance_km',
		'zoneship_duration_min',
		'zoneship_pin_address_gap_km',
		// Blocks checkout only (the classic checkout posts these with the form).
		'zoneship_regional_region',
		'zoneship_regional_postcode',
		'zoneship_regional_address_detail',
		'zoneship_pickup_id',
	);

	public function __construct() {
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue_assets' ), 100 );
		add_filter( 'woocommerce_cart_shipping_packages', array( $this, 'add_coords_to_packages' ) );
		add_filter( 'woocommerce_available_payment_gateways', array( $this, 'filter_payment_gateways_for_regional' ) );
		add_filter( 'woocommerce_checkout_posted_data', array( $this, 'guard_address_field_collision' ), 20 );
		add_action( 'woocommerce_after_checkout_billing_form', array( $this, 'render_method_selector' ) );
		add_filter( 'woocommerce_package_rates', array( $this, 'filter_out_of_area_rate' ), 10, 2 );
		add_filter( 'woocommerce_package_rates', array( $this, 'filter_pickup_rate' ), 11 );
		// Enabling/disabling WooCommerce Local Pickup changes which pickup rate is offered.
		add_action( 'update_option_woocommerce_pickup_location_settings', array( 'ZoneShip_Core', 'bust_shipping_cache' ) );
		add_action( 'update_option_pickup_location_pickup_locations', array( 'ZoneShip_Core', 'bust_shipping_cache' ) );
		add_action( 'woocommerce_checkout_process', array( $this, 'validate_checkout' ) );
		add_action( 'woocommerce_checkout_update_order_meta', array( $this, 'save_pickup_selection' ) );
		add_action( 'woocommerce_checkout_order_processed', array( $this, 'clear_session' ) );
		add_action( 'woocommerce_store_api_checkout_order_processed', array( $this, 'clear_session' ) );
		add_action( 'woocommerce_store_api_checkout_update_order_from_request', array( $this, 'guard_store_api_checkout' ), 10, 2 );
		add_action( 'woocommerce_admin_order_data_after_shipping_address', array( $this, 'display_pickup_in_admin' ) );
		add_action( 'woocommerce_order_details_after_order_table', array( $this, 'display_pickup_for_customer' ) );
		// WooCommerce may fire woocommerce_blocks_loaded before our own
		// plugins_loaded boot runs — register right away in that case.
		if ( did_action( 'woocommerce_blocks_loaded' ) ) {
			$this->register_store_api_callback();
		} else {
			add_action( 'woocommerce_blocks_loaded', array( $this, 'register_store_api_callback' ) );
		}
	}

	/** Any checkout page (classic or Blocks), except the order-received page. */
	private function is_checkout_page() {
		return function_exists( 'is_checkout' ) && is_checkout() && ! is_order_received_page();
	}

	/**
	 * The current checkout page renders the Checkout block — either in the
	 * page content, or (block themes) through the checkout template, which
	 * WooCommerce reports via CartCheckoutUtils.
	 */
	private function is_blocks_checkout_page() {
		if ( ! $this->is_checkout_page() ) {
			return false;
		}

		if ( function_exists( 'has_block' ) && has_block( 'woocommerce/checkout' ) ) {
			return true;
		}

		$utils = '\\Automattic\\WooCommerce\\Blocks\\Utils\\CartCheckoutUtils';

		return class_exists( $utils ) && method_exists( $utils, 'is_checkout_block_default' ) && call_user_func( array( $utils, 'is_checkout_block_default' ) );
	}

	/**
	 * The store's checkout page uses the Checkout block. Unlike
	 * is_blocks_checkout_page() this does not depend on the current request,
	 * so it also works inside Store API / wc-ajax rate calculations.
	 */
	public static function store_uses_blocks_checkout() {
		$page_id = function_exists( 'wc_get_page_id' ) ? wc_get_page_id( 'checkout' ) : 0;
		if ( $page_id > 0 && function_exists( 'has_block' ) && has_block( 'woocommerce/checkout', $page_id ) ) {
			return true;
		}

		$utils = '\\Automattic\\WooCommerce\\Blocks\\Utils\\CartCheckoutUtils';

		return class_exists( $utils ) && method_exists( $utils, 'is_checkout_block_default' ) && call_user_func( array( $utils, 'is_checkout_block_default' ) );
	}

	/**
	 * Drop the ZoneShip pickup rate when WooCommerce Local Pickup takes over
	 * (setting "Pickup option on checkout"), so pickup is never offered twice.
	 */
	public function filter_pickup_rate( $rates ) {
		if ( ZoneShip_Settings::zoneship_pickup_visible( self::store_uses_blocks_checkout() ) ) {
			return $rates;
		}

		foreach ( $rates as $rate_id => $rate ) {
			if ( is_object( $rate ) && method_exists( $rate, 'get_method_id' ) && 'zoneship_pickup' === $rate->get_method_id() ) {
				unset( $rates[ $rate_id ] );
			}
		}

		return $rates;
	}

	private function is_classic_checkout_page() {
		return $this->is_checkout_page() && ! $this->is_blocks_checkout_page();
	}

	/**
	 * Blocks checkout: checkout-blocks.js sends the region / postcode /
	 * address detail / pickup location with extensionCartUpdate(); they are
	 * kept in the session (validated here, and again at order time) and the
	 * cart is recalculated, which also refreshes the distance rate after a
	 * pin move (the pin itself is stored by wc_ajax=zoneship_calculate).
	 */
	public function register_store_api_callback() {
		if ( ! function_exists( 'woocommerce_store_api_register_update_callback' ) ) {
			return;
		}

		woocommerce_store_api_register_update_callback(
			array(
				'namespace' => self::STORE_API_NAMESPACE,
				'callback'  => array( $this, 'store_api_update' ),
			)
		);
	}

	/**
	 * @param array $data Untrusted data from the browser.
	 */
	public function store_api_update( $data ) {
		if ( ! WC()->session || ! is_array( $data ) ) {
			return;
		}

		if ( isset( $data['region'] ) && is_scalar( $data['region'] ) ) {
			$region = sanitize_text_field( (string) $data['region'] );
			WC()->session->set( 'zoneship_regional_region', in_array( $region, ZoneShip_Settings::get_region_list(), true ) ? $region : '' );
		}

		if ( isset( $data['postcode'] ) && is_scalar( $data['postcode'] ) ) {
			WC()->session->set( 'zoneship_regional_postcode', substr( sanitize_text_field( (string) $data['postcode'] ), 0, 32 ) );
		}

		if ( isset( $data['detail'] ) && is_scalar( $data['detail'] ) ) {
			WC()->session->set( 'zoneship_regional_address_detail', substr( sanitize_textarea_field( (string) $data['detail'] ), 0, 1000 ) );
		}

		if ( isset( $data['pickup_id'] ) && is_scalar( $data['pickup_id'] ) ) {
			$pickup_id = absint( $data['pickup_id'] );
			$pickup    = $pickup_id ? zoneship()->pickup->get_pickup( $pickup_id ) : null;
			WC()->session->set( 'zoneship_pickup_id', ( $pickup && ! empty( $pickup['enabled'] ) ) ? $pickup_id : 0 );
		}
	}

	/** Blocks checkout values kept in the session by store_api_update(). */
	private static function session_fields() {
		$session = function_exists( 'WC' ) ? WC()->session : null;

		return array(
			'region'    => $session ? (string) $session->get( 'zoneship_regional_region' ) : '',
			'postcode'  => $session ? (string) $session->get( 'zoneship_regional_postcode' ) : '',
			'detail'    => $session ? (string) $session->get( 'zoneship_regional_address_detail' ) : '',
			'pickup_id' => $session ? absint( $session->get( 'zoneship_pickup_id' ) ) : 0,
		);
	}

	/**
	 * Current pin coordinates from the session as [lat, lng] floats, or
	 * null when none/invalid.
	 */
	public static function get_session_coords() {
		if ( ! function_exists( 'WC' ) || ! WC()->session ) {
			return null;
		}

		return ZoneShip_Geo_Helper::sanitize_coords(
			WC()->session->get( 'zoneship_customer_lat' ),
			WC()->session->get( 'zoneship_customer_lng' )
		);
	}

	/**
	 * WooCommerce caches computed shipping rates per package hash. The pin
	 * position changes the price but lives in our session, not in the
	 * package, so it is copied in here — a moved pin now produces a new
	 * hash and a fresh calculation instead of the previous pin's cached rate.
	 */
	public function add_coords_to_packages( $packages ) {
		$coords = self::get_session_coords();

		foreach ( $packages as $key => $package ) {
			$packages[ $key ]['zoneship_lat'] = $coords ? $coords[0] : null;
			$packages[ $key ]['zoneship_lng'] = $coords ? $coords[1] : null;
		}

		return $packages;
	}

	/**
	 * A completed order must not leak its pin into the next order placed
	 * in the same session — the customer would see a distance rate with an
	 * empty map and get charged for the previous address.
	 */
	public function clear_session() {
		if ( ! function_exists( 'WC' ) || ! WC()->session ) {
			return;
		}

		foreach ( self::SESSION_KEYS as $key ) {
			WC()->session->set( $key, null );
		}
	}

	public function enqueue_assets() {
		if ( ! $this->is_checkout_page() ) {
			return;
		}

		$is_blocks = $this->is_blocks_checkout_page();
		$api_key   = ZoneShip_Settings::get( 'zoneship_google_maps_api_key' );
		$pickups   = zoneship()->pickup->get_pickups( true );

		wp_enqueue_style( 'zoneship-checkout', ZONESHIP_URL . 'public/assets/css/public.css', array(), ZONESHIP_VERSION );
		ZoneShip_Settings::enqueue_maps_helper();

		if ( $is_blocks ) {
			wp_enqueue_script( 'zoneship-checkout-map', ZONESHIP_URL . 'public/assets/js/checkout-map.js', array( 'jquery', 'zoneship-maps' ), ZONESHIP_VERSION, true );
			wp_enqueue_script(
				'zoneship-checkout-blocks',
				ZONESHIP_URL . 'public/assets/js/checkout-blocks.js',
				array( 'jquery', 'wp-element', 'wp-plugins', 'wp-data', 'wc-blocks-checkout', 'wc-blocks-registry', 'zoneship-checkout-map' ),
				ZONESHIP_VERSION,
				true
			);
		} else {
			wp_enqueue_script( 'zoneship-method-switcher', ZONESHIP_URL . 'public/assets/js/checkout-method-switcher.js', array( 'jquery' ), ZONESHIP_VERSION, true );
			wp_enqueue_script( 'zoneship-checkout-map', ZONESHIP_URL . 'public/assets/js/checkout-map.js', array( 'jquery', 'zoneship-method-switcher', 'zoneship-maps' ), ZONESHIP_VERSION, true );
		}

		// Free sends a plain radius boundary; the Premium module overrides
		// boundaryType / radiusMeasure / polygon / showPickupMap through the
		// zoneship_checkout_script_data filter.
		wp_localize_script(
			'zoneship-checkout-map',
			'ZoneShipCheckout',
			apply_filters(
				'zoneship_checkout_script_data',
				array(
					'ajaxUrl'                  => class_exists( 'WC_AJAX' ) ? WC_AJAX::get_endpoint( 'zoneship_calculate' ) : '',
					'nonce'                    => wp_create_nonce( self::NONCE_ACTION ),
					'storeLat'                 => (float) ZoneShip_Settings::get( 'zoneship_store_lat', 0 ),
					'storeLng'                 => (float) ZoneShip_Settings::get( 'zoneship_store_lng', 0 ),
					'boundaryType'             => 'radius',
					'radiusKm'                 => ZoneShip_Geo_Helper::radius_km(),
					'radiusMeasure'            => 'straight',
					'polygon'                  => array(),
					'hasApiKey'                => ! empty( $api_key ),
					'mapsScriptUrl'            => ZoneShip_Settings::maps_script_url(),
					'mapId'                    => ZoneShip_Settings::map_id(),
					'unit'                     => ZoneShip_Settings::unit(),
					'debounceMs'               => 700,
					'pickups'                  => array_map(
						function ( $p ) {
							return array(
								'id'      => (int) $p['id'],
								'name'    => $p['name'],
								'address' => $p['address'],
								'lat'     => (float) $p['lat'],
								'lng'     => (float) $p['lng'],
								'hours'   => $p['hours'],
							);
						},
						$pickups
					),
					'showPickupMap'            => false,
					'fieldName'                => self::FIELD_NAME,
					'isBlocks'                 => $is_blocks,
					'storeApiNs'               => self::STORE_API_NAMESPACE,
					'regions'                  => $is_blocks ? ZoneShip_Settings::get_region_list() : array(),
					'showPickup'               => ZoneShip_Settings::zoneship_pickup_visible( $is_blocks ),
					'regionalDisabledGateways' => $is_blocks ? ZoneShip_Settings::regional_disabled_gateways() : array(),
					'i18n'                     => array(
						'outOfArea'       => __( 'Sorry, this location is outside our delivery area.', 'zoneship' ),
						'outOfAreaWithKm' => __( 'Sorry, this address is outside our delivery area — it is {distance} away, the maximum allowed distance is {limit}.', 'zoneship' ),
						'outOfAreaOrder'  => __( 'The order cannot be placed because the chosen address is outside our delivery area. Move the pin inside the area or choose another delivery method.', 'zoneship' ),
						'outsideNote'     => __( 'Note: the chosen address is outside the main delivery area — delivery to this address is priced at the out-of-area rate.', 'zoneship' ),
						'sourceReal'      => __( '(real road distance)', 'zoneship' ),
						'sourceEstimate'  => __( '(estimate, straight line)', 'zoneship' ),
						'locating'        => __( 'Locating…', 'zoneship' ),
						'geoDenied'       => __( 'Could not access your location, please pick it on the map.', 'zoneship' ),
						'geoUnsupported'  => __( 'Your browser does not support geolocation, please pick your location on the map.', 'zoneship' ),
						'distanceLabel'   => __( 'Total distance', 'zoneship' ),
						'noApiKey'        => __( 'The map is unavailable, please enter your address as text.', 'zoneship' ),
						'poweredByGoogle' => __( 'Powered by Google', 'zoneship' ),
						'calcError'       => __( 'The distance could not be calculated, please try again.', 'zoneship' ),
						'shippingLabel'   => __( 'Delivery', 'zoneship' ),
						'chooseLocation'  => __( 'Choose a pickup location', 'zoneship' ),
						'hours'           => __( 'Hours', 'zoneship' ),
						'getDirections'   => __( 'Get directions', 'zoneship' ),
						'storeMarker'     => __( 'Store', 'zoneship' ),
						'yourAddress'     => __( 'Your address', 'zoneship' ),
						'unitKm'          => __( 'km', 'zoneship' ),
						'unitMile'        => __( 'mi', 'zoneship' ),
						// Blocks checkout widget (checkout-blocks.js).
						'methodTitle'     => __( 'Delivery method', 'zoneship' ),
						'cardDistance'    => __( 'Delivery', 'zoneship' ),
						'cardRegional'    => __( 'Regional', 'zoneship' ),
						'cardPickup'      => __( 'Store pickup', 'zoneship' ),
						'cardPickupNone'  => __( 'Store pickup (unavailable)', 'zoneship' ),
						'useMyLocation'   => __( 'Use my location', 'zoneship' ),
						'searchAddress'   => __( 'Search for your delivery address', 'zoneship' ),
						'mapHint'         => __( 'Click the map where you want the delivery — a pin is placed there (drag it to fine-tune). Alternatively, type into the address field above or press "Use my location".', 'zoneship' ),
						'roadMeasureNote' => __( 'Note: the delivery boundary is checked by real road distance — the circle on the map is only an approximation.', 'zoneship' ),
						'region'          => __( 'Region', 'zoneship' ),
						'chooseRegion'    => __( '— Choose a region —', 'zoneship' ),
						'postcode'        => __( 'Postcode', 'zoneship' ),
						'addressDetail'   => __( 'Address details', 'zoneship' ),
						'pickupLocation'  => __( 'Pickup location', 'zoneship' ),
						'choosePickup'    => __( '— Choose a location —', 'zoneship' ),
						'noPickups'       => __( 'No pickup locations are configured at the moment.', 'zoneship' ),
						'pinRequired'     => __( 'Please choose your delivery address on the map.', 'zoneship' ),
					),
				)
			)
		);
	}

	public function render_method_selector() {
		if ( ! $this->is_classic_checkout_page() ) {
			return;
		}

		$pickups = zoneship()->pickup->get_pickups( true );
		wc_get_template(
			'checkout-method-selector.php',
			array(
				'pickups'     => $pickups,
				'show_pickup' => ZoneShip_Settings::zoneship_pickup_visible( false ),
			),
			'',
			ZONESHIP_PATH . 'public/checkout/'
		);
	}

	/**
	 * Second line of defense: if a distance-based rate is somehow present
	 * while the current package coordinates are outside the boundary, strip
	 * it so checkout can never charge/allow an out-of-area delivery.
	 */
	public function filter_out_of_area_rate( $rates, $package ) {
		$coords = ZoneShip_Geo_Helper::sanitize_coords(
			isset( $package['zoneship_lat'] ) ? $package['zoneship_lat'] : null,
			isset( $package['zoneship_lng'] ) ? $package['zoneship_lng'] : null
		);

		$blocked = null === $coords || (
			! ZoneShip_Geo_Helper::is_within_area( $coords[0], $coords[1] )
			&& ! ZoneShip_Pricing_Engine::outside_delivery_enabled()
		);

		if ( ! $blocked ) {
			return $rates;
		}

		foreach ( $rates as $key => $rate ) {
			if ( 0 === strpos( $key, 'zoneship_distance' ) ) {
				unset( $rates[ $key ] );
			}
		}

		return $rates;
	}

	/**
	 * Regional deliveries are shipped through third-party carriers, so cash
	 * on delivery is not possible — hide COD whenever the Regional method is
	 * chosen. WooCommerce re-runs this filter on every update_checkout, so
	 * the payment list refreshes as the customer switches methods.
	 */
	public function filter_payment_gateways_for_regional( $gateways ) {
		if ( is_admin() || ! WC()->session ) {
			return $gateways;
		}

		$chosen   = WC()->session->get( 'chosen_shipping_methods' );
		$regional = false;

		foreach ( is_array( $chosen ) ? $chosen : array() as $method ) {
			if ( 0 === strpos( (string) $method, 'zoneship_regional' ) ) {
				$regional = true;
				break;
			}
		}

		if ( ! $regional ) {
			return $gateways;
		}

		$disabled = ZoneShip_Settings::regional_disabled_gateways();

		foreach ( $disabled as $gateway_id ) {
			unset( $gateways[ $gateway_id ] );
		}

		return $gateways;
	}

	/**
	 * Guards against a checkout field NAME colliding with a WC_Order setter
	 * — some checkout field editor plugins rename the address field to
	 * `billing_address`, but WC_Order::set_billing_address() expects an
	 * array, not a string, and WC_Checkout::create_order() blindly calls
	 * set_{field} for every posted field. Converting the string into the
	 * address-array form the setter expects keeps order creation working no
	 * matter how the field is named.
	 */
	public function guard_address_field_collision( $data ) {
		foreach ( array( 'billing_address', 'shipping_address' ) as $key ) {
			if ( isset( $data[ $key ] ) && is_string( $data[ $key ] ) && '' !== $data[ $key ] ) {
				$line_key = $key . '_1';

				if ( empty( $data[ $line_key ] ) ) {
					$data[ $line_key ] = $data[ $key ];
				}

				$data[ $key ] = array( 'address_1' => $data[ $key ] );
			}
		}

		return $data;
	}

	/**
	 * The ZoneShip method chosen for any package (multi-package carts pick
	 * the first ZoneShip one), or '' when none of ours is chosen.
	 */
	private static function chosen_zoneship_method( $chosen ) {
		foreach ( is_array( $chosen ) ? $chosen : array( $chosen ) as $method ) {
			$method = (string) $method;
			foreach ( array( 'zoneship_distance', 'zoneship_regional', 'zoneship_pickup' ) as $id ) {
				if ( 0 === strpos( $method, $id ) ) {
					return $id;
				}
			}
		}

		return '';
	}

	/**
	 * Validates the chosen ZoneShip method's requirements. Returns a list
	 * of error messages (empty when everything is fine). Shared by the
	 * classic checkout and the Store API guard.
	 *
	 * @param string $method  One of the three ZoneShip method ids or ''.
	 * @param array  $posted  Posted checkout fields (region, postcode, pickup id, address).
	 */
	private function collect_errors( $method, array $posted ) {
		$errors = array();

		if ( 'zoneship_distance' === $method ) {
			$coords = self::get_session_coords();

			if ( null === $coords ) {
				$errors[] = __( 'Please choose your delivery address on the map.', 'zoneship' );
			} elseif (
				! ZoneShip_Geo_Helper::is_within_area( $coords[0], $coords[1] )
				&& ! ZoneShip_Pricing_Engine::outside_delivery_enabled()
			) {
				$errors[] = __( 'Sorry, this location is outside our delivery area.', 'zoneship' );
			} else {
				// Premium: pin-vs-typed-address anti-tampering check.
				$errors = apply_filters( 'zoneship_distance_checkout_errors', $errors, $coords, $posted );
			}
		} elseif ( 'zoneship_regional' === $method ) {
			$region = isset( $posted['region'] ) ? $posted['region'] : '';

			if ( '' === $region ) {
				$errors[] = __( 'Please choose a region.', 'zoneship' );
			} elseif ( ! in_array( $region, ZoneShip_Settings::get_region_list(), true ) ) {
				$errors[] = __( 'The chosen region is not valid, please choose one from the list.', 'zoneship' );
			}
		} elseif ( 'zoneship_pickup' === $method ) {
			$pickup_id = isset( $posted['pickup_id'] ) ? absint( $posted['pickup_id'] ) : 0;
			$pickup    = $pickup_id ? zoneship()->pickup->get_pickup( $pickup_id ) : null;

			if ( ! $pickup || empty( $pickup['enabled'] ) ) {
				$errors[] = __( 'Please choose a pickup location.', 'zoneship' );
			}
		}

		return $errors;
	}

	private function posted_fields_from_request() {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- WooCommerce verified woocommerce-process_checkout before this hook.
		$parts = array();
		foreach ( array( 'billing_address_1', 'billing_address_2', 'billing_city', 'billing_postcode', 'billing_state', 'billing_country' ) as $field ) {
			if ( ! empty( $_POST[ $field ] ) && is_scalar( $_POST[ $field ] ) ) {
				$parts[] = sanitize_text_field( wp_unslash( $_POST[ $field ] ) );
			}
		}

		return array(
			'region'    => isset( $_POST['zoneship_regional_region'] ) && is_scalar( $_POST['zoneship_regional_region'] ) ? sanitize_text_field( wp_unslash( $_POST['zoneship_regional_region'] ) ) : '',
			'pickup_id' => isset( $_POST[ self::FIELD_NAME ] ) && is_scalar( $_POST[ self::FIELD_NAME ] ) ? absint( $_POST[ self::FIELD_NAME ] ) : 0,
			'address'   => implode( ', ', $parts ),
		);
		// phpcs:enable
	}

	public function validate_checkout() {
		if ( empty( $_POST['shipping_method'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing
			return;
		}

		$method = self::chosen_zoneship_method( wp_unslash( $_POST['shipping_method'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized

		if ( '' === $method ) {
			return;
		}

		foreach ( $this->collect_errors( $method, $this->posted_fields_from_request() ) as $message ) {
			wc_add_notice( $message, 'error' );
		}
	}

	/**
	 * Blocks (Store API) checkout: the classic validation and order-meta
	 * hooks never fire there. Validates the same requirements against the
	 * values checkout-blocks.js stored in the session (pin, region, pickup
	 * location) and refuses to create an incomplete order; on success writes
	 * the same order meta as the classic checkout.
	 *
	 * @param WC_Order        $order
	 * @param WP_REST_Request $request
	 */
	public function guard_store_api_checkout( $order, $request ) {
		$chosen = array();
		foreach ( $order->get_shipping_methods() as $item ) {
			$chosen[] = $item->get_method_id();
		}

		$method = self::chosen_zoneship_method( $chosen );

		if ( '' === $method ) {
			return;
		}

		// The Blocks checkout collects the shipping address; fall back to
		// billing when only that one is filled in.
		$address = $order->get_address( 'shipping' );
		if ( empty( $address['address_1'] ) ) {
			$address = $order->get_address( 'billing' );
		}

		$fields            = self::session_fields();
		$fields['address'] = implode( ', ', array_filter( array( $address['address_1'], $address['address_2'], $address['city'], $address['postcode'], $address['state'], $address['country'] ) ) );

		$errors = $this->collect_errors( $method, $fields );

		if ( $errors ) {
			if ( class_exists( '\Automattic\WooCommerce\StoreApi\Exceptions\RouteException' ) ) {
				throw new \Automattic\WooCommerce\StoreApi\Exceptions\RouteException( 'zoneship_checkout_incomplete', esc_html( $errors[0] ), 400 );
			}
			return;
		}

		if ( 'zoneship_pickup' === $method ) {
			self::write_pickup_meta( $order, $fields['pickup_id'] );
		} else {
			ZoneShip_Order_Meta::write_meta( $order, $method, $fields );
		}
		// The Store API saves the order after this hook.
	}

	/**
	 * Pickup order meta, shared by both checkouts. Does not save the order.
	 *
	 * @return bool false when the location does not exist / is disabled.
	 */
	private static function write_pickup_meta( WC_Order $order, $pickup_id ) {
		$pickup = $pickup_id ? zoneship()->pickup->get_pickup( $pickup_id ) : null;

		if ( ! $pickup || empty( $pickup['enabled'] ) ) {
			return false;
		}

		$order->update_meta_data( '_zoneship_delivery_method', 'pickup' );
		$order->update_meta_data( '_zoneship_pickup_id', (string) $pickup_id );
		$order->update_meta_data( '_zoneship_pickup_name', $pickup['name'] );
		$order->update_meta_data( '_zoneship_pickup_address', $pickup['address'] );

		return true;
	}

	public function save_pickup_selection( $order_id ) {
		if ( empty( $_POST[ self::FIELD_NAME ] ) || ! is_scalar( $_POST[ self::FIELD_NAME ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing
			return;
		}

		if ( ! isset( $_POST['woocommerce-process-checkout-nonce'] ) ||
			! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['woocommerce-process-checkout-nonce'] ) ), 'woocommerce-process_checkout' ) ) {
			return;
		}

		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			return;
		}

		// Only record a pickup location when the pickup method was actually chosen.
		$chosen = array();
		foreach ( $order->get_shipping_methods() as $item ) {
			$chosen[] = $item->get_method_id();
		}
		if ( 'zoneship_pickup' !== self::chosen_zoneship_method( $chosen ) ) {
			return;
		}

		if ( self::write_pickup_meta( $order, absint( $_POST[ self::FIELD_NAME ] ) ) ) {
			$order->save();
		}
	}

	public function display_pickup_in_admin( $order ) {
		$name = $order->get_meta( '_zoneship_pickup_name' );
		if ( ! $name ) {
			return;
		}
		$address = $order->get_meta( '_zoneship_pickup_address' );
		echo '<p><strong>' . esc_html__( 'ZoneShip Pickup Location:', 'zoneship' ) . '</strong><br />' .
			esc_html( $name ) . ( $address ? '<br />' . esc_html( $address ) : '' ) . '</p>';
	}

	public function display_pickup_for_customer( $order ) {
		$name = $order->get_meta( '_zoneship_pickup_name' );
		if ( ! $name ) {
			return;
		}
		$address = $order->get_meta( '_zoneship_pickup_address' );
		echo '<section class="zoneship-order-pickup">';
		echo '<h2>' . esc_html__( 'Pickup Location', 'zoneship' ) . '</h2>';
		echo '<p>' . esc_html( $name ) . ( $address ? '<br />' . esc_html( $address ) : '' ) . '</p>';
		echo '</section>';
	}
}
