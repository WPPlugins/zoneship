<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Adds "ZoneShip" / "ZoneShip Pickup" sections under WooCommerce →
 * Settings → Shipping (not a separate top-level tab) — store origin + map,
 * delivery boundary, pricing algorithm, regional delivery and pickup
 * locations all live where a WooCommerce admin already expects shipping
 * configuration to be.
 */
class ZoneShip_Settings {

	const SECTION_MAIN   = 'zoneship';
	const SECTION_PICKUP = 'zoneship_pickup';

	const KM_PER_MILE = 1.609344;

	public function __construct() {
		add_filter( 'woocommerce_get_sections_shipping', array( $this, 'add_sections' ) );
		add_filter( 'woocommerce_get_settings_shipping', array( $this, 'add_settings' ), 10, 2 );
		add_action( 'woocommerce_settings_save_shipping', array( $this, 'save_current_section' ), 5 );
		add_action( 'admin_init', array( $this, 'maybe_save_textarea_fields_early' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_admin_assets' ) );

		add_action( 'woocommerce_admin_field_zoneship_map_picker', array( $this, 'render_map_picker' ) );
		add_action( 'woocommerce_admin_field_zoneship_pickup_list', array( $this, 'render_pickup_section' ) );
		add_action( 'woocommerce_admin_field_zoneship_premium_notice', array( $this, 'render_premium_notice' ) );

		foreach ( array_keys( self::premium_select_values() ) as $option_id ) {
			add_filter( 'woocommerce_admin_settings_sanitize_option_' . $option_id, array( $this, 'sanitize_premium_select' ), 10, 2 );
		}

		add_action( 'admin_post_zoneship_save_pickup', array( $this, 'handle_save_pickup' ) );
		add_action( 'admin_post_zoneship_delete_pickup', array( $this, 'handle_delete_pickup' ) );
	}

	public static function get( $key, $default = '' ) {
		return get_option( $key, $default );
	}

	/**
	 * Select values that only the Premium module implements. The Free build
	 * does not list them, and a stale value (e.g. after switching from
	 * Premium) falls back to the field default on save.
	 *
	 * @return array<string, string[]> option id => premium-only values.
	 */
	public static function premium_select_values() {
		return array(
			'zoneship_boundary_type'  => array( 'polygon' ),
			'zoneship_radius_measure' => array( 'road' ),
			'zoneship_pricing_mode'   => array( 'tiered' ),
		);
	}

	/**
	 * woocommerce_admin_settings_sanitize_option_{id}: a premium-only
	 * select value posted on Free falls back to the field default.
	 */
	public function sanitize_premium_select( $value, $option ) {
		$locked = self::premium_select_values();
		$id     = isset( $option['id'] ) ? $option['id'] : '';

		if ( ! ZoneShip_Core::is_premium() && isset( $locked[ $id ] ) && in_array( (string) $value, $locked[ $id ], true ) ) {
			return isset( $option['default'] ) ? $option['default'] : '';
		}

		return $value;
	}

	/**
	 * Premium-only fields are flagged with 'zoneship_premium'. The Free
	 * (WordPress.org) build has no Premium code, so those fields and the
	 * Premium-only select values are simply left out — nothing is shown
	 * disabled or locked. A single informational note points to the separate
	 * ZoneShip Premium plugin instead.
	 */
	private function apply_premium_gates( array $fields ) {
		if ( ZoneShip_Core::is_premium() ) {
			return $fields;
		}

		$premium_values = self::premium_select_values();
		$out            = array();

		foreach ( $fields as $field ) {
			if ( ! empty( $field['zoneship_premium'] ) ) {
				continue;
			}

			if ( isset( $field['id'], $premium_values[ $field['id'] ], $field['options'] ) ) {
				foreach ( $premium_values[ $field['id'] ] as $value ) {
					unset( $field['options'][ $value ] );
				}
			}

			$out[] = $field;

			if ( 'title' === $field['type'] && 1 === count( $out ) ) {
				$out[] = array( 'type' => 'zoneship_premium_notice' );
			}
		}

		return $out;
	}

	public function render_premium_notice() {
		?>
		<tr valign="top" class="zoneship-premium-notice">
			<td colspan="2" class="forminp">
				<p class="description">
					<?php
					esc_html_e( 'Polygon delivery areas, tiered pricing tables and real road distance are available in ZoneShip Premium, a separate plugin.', 'zoneship' );
					echo ' ' . ZoneShip_Core::upgrade_button(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped inside.
					?>
				</p>
			</td>
		</tr>
		<?php
	}

	/**
	 * Maps JavaScript API bootstrap URL (empty without a key). Libraries are
	 * pulled in by assets/js/zoneship-maps.js via importLibrary(), so none
	 * are listed here.
	 */
	public static function maps_script_url() {
		$api_key = self::get( 'zoneship_google_maps_api_key' );

		if ( ! $api_key ) {
			return '';
		}

		return add_query_arg(
			array(
				'key'     => rawurlencode( $api_key ),
				'v'       => 'weekly',
				'loading' => 'async',
			),
			'https://maps.googleapis.com/maps/api/js'
		);
	}

	/**
	 * Map ID for the JS maps — Advanced Markers refuse to render without one.
	 * Google's shared DEMO_MAP_ID keeps a fresh install working, but it is
	 * meant for testing; a store should create its own (free) Map ID.
	 */
	public static function map_id() {
		$map_id = trim( (string) self::get( 'zoneship_google_map_id', '' ) );

		return '' !== $map_id ? $map_id : 'DEMO_MAP_ID';
	}

	/** Registers the shared Maps helper (loader, markers, autocomplete). */
	public static function enqueue_maps_helper() {
		wp_enqueue_style( 'zoneship-maps', ZONESHIP_URL . 'assets/css/zoneship-maps.css', array(), ZONESHIP_VERSION );
		wp_enqueue_script( 'zoneship-maps', ZONESHIP_URL . 'assets/js/zoneship-maps.js', array( 'jquery' ), ZONESHIP_VERSION, true );
	}

	/* ---------------------------------------------------------------- */
	/* Distance unit helpers                                             */
	/* ---------------------------------------------------------------- */

	/** 'km' or 'mile' — the unit every admin-entered distance/price uses. */
	public static function unit() {
		return 'mile' === self::get( 'zoneship_distance_unit', 'km' ) ? 'mile' : 'km';
	}

	public static function unit_label() {
		return 'mile' === self::unit() ? __( 'mi', 'zoneship' ) : __( 'km', 'zoneship' );
	}

	/** Converts a km value into the configured unit. */
	public static function to_unit( $km ) {
		return 'mile' === self::unit() ? (float) $km / self::KM_PER_MILE : (float) $km;
	}

	/** Converts an admin-entered value (configured unit) into km. */
	public static function to_km( $value ) {
		return 'mile' === self::unit() ? (float) $value * self::KM_PER_MILE : (float) $value;
	}

	/** Installed payment gateways as id => title, for the Regional setting. */
	private static function payment_gateway_options() {
		$options = array();

		if ( ! function_exists( 'WC' ) || ! WC()->payment_gateways() ) {
			return $options;
		}

		foreach ( WC()->payment_gateways()->payment_gateways() as $id => $gateway ) {
			$title          = $gateway->get_method_title() ? $gateway->get_method_title() : $gateway->get_title();
			$options[ $id ] = wp_strip_all_tags( (string) $title );
		}

		return $options;
	}

	/**
	 * Gateway ids hidden while the Regional method is chosen. Defaults to
	 * Cash on Delivery (the behaviour before this became a setting); an
	 * empty selection hides nothing. Still filterable.
	 *
	 * @return string[]
	 */
	public static function regional_disabled_gateways() {
		$value = get_option( 'zoneship_regional_disabled_gateways', array( 'cod' ) );
		$ids   = is_array( $value ) ? array_values( array_filter( array_map( 'sanitize_key', $value ) ) ) : array();

		return array_values( (array) apply_filters( 'zoneship_regional_disabled_gateways', $ids ) );
	}

	/**
	 * WooCommerce's own Local Pickup (Checkout block "Pickup" tab) is
	 * enabled and has at least one enabled location.
	 */
	public static function wc_local_pickup_enabled() {
		$settings = get_option( 'woocommerce_pickup_location_settings', array() );
		if ( ! is_array( $settings ) || empty( $settings['enabled'] ) || 'yes' !== $settings['enabled'] ) {
			return false;
		}

		foreach ( (array) get_option( 'pickup_location_pickup_locations', array() ) as $location ) {
			if ( ! isset( $location['enabled'] ) || $location['enabled'] ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether the ZoneShip pickup rate should be offered. $is_blocks: the
	 * checkout renders the Checkout block (WooCommerce Local Pickup only
	 * exists there).
	 */
	public static function zoneship_pickup_visible( $is_blocks ) {
		$source = get_option( 'zoneship_pickup_source', 'auto' );

		if ( 'woocommerce' === $source ) {
			$visible = false;
		} elseif ( 'zoneship' === $source ) {
			$visible = true;
		} else {
			$visible = ! ( $is_blocks && self::wc_local_pickup_enabled() );
		}

		return (bool) apply_filters( 'zoneship_pickup_visible', $visible, $is_blocks );
	}

	/** Admin-entered region names, one per line, trimmed and de-duplicated. */
	public static function get_region_list() {
		$list = (string) self::get( 'zoneship_regional_region_list', '' );

		return array_values( array_unique( array_filter( array_map( 'trim', explode( "\n", $list ) ) ) ) );
	}

	public function add_sections( $sections ) {
		$sections[ self::SECTION_MAIN ]   = __( 'ZoneShip', 'zoneship' );
		$sections[ self::SECTION_PICKUP ] = __( 'ZoneShip Pickup', 'zoneship' );
		return $sections;
	}

	private function current_section_param() {
		return isset( $_GET['section'] ) && is_scalar( $_GET['section'] ) ? sanitize_key( wp_unslash( $_GET['section'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
	}

	private function is_zoneship_screen() {
		return isset( $_GET['tab'] ) // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			&& 'shipping' === $_GET['tab'] // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			&& in_array( $this->current_section_param(), array( self::SECTION_MAIN, self::SECTION_PICKUP ), true );
	}

	public function enqueue_admin_assets( $hook ) {
		if ( 'woocommerce_page_wc-settings' !== $hook || ! $this->is_zoneship_screen() ) {
			return;
		}

		wp_enqueue_style( 'zoneship-admin', ZONESHIP_URL . 'admin/assets/css/admin.css', array(), ZONESHIP_VERSION );
		wp_enqueue_script( 'zoneship-admin', ZONESHIP_URL . 'admin/assets/js/admin.js', array( 'jquery' ), ZONESHIP_VERSION, true );
		wp_localize_script(
			'zoneship-admin',
			'ZoneShipAdmin',
			array(
				'ajaxPostUrl' => admin_url( 'admin-post.php' ),
			)
		);

		if ( self::SECTION_MAIN !== $this->current_section_param() ) {
			return;
		}

		$api_key = self::get( 'zoneship_google_maps_api_key' );

		// Like the checkout side, the Maps JS API is only injected here if
		// nothing has already loaded it — see assets/js/zoneship-maps.js.
		self::enqueue_maps_helper();
		wp_enqueue_script(
			'zoneship-admin-boundary-editor',
			ZONESHIP_URL . 'admin/assets/js/boundary-editor.js',
			array( 'jquery', 'zoneship-maps' ),
			ZONESHIP_VERSION,
			true
		);

		wp_localize_script(
			'zoneship-admin-boundary-editor',
			'ZoneShipAdminMap',
			array(
				'storeLat'      => (float) self::get( 'zoneship_store_lat', 0 ),
				'storeLng'      => (float) self::get( 'zoneship_store_lng', 0 ),
				'radiusKm'      => ZoneShip_Geo_Helper::radius_km(),
				'kmPerUnit'     => 'mile' === self::unit() ? self::KM_PER_MILE : 1,
				'hasApiKey'     => ! empty( $api_key ),
				'mapsScriptUrl' => self::maps_script_url(),
				'mapId'         => self::map_id(),
				'i18n'          => array(
					'noApiKey'        => __( 'Enter and save a Google Maps API key first to display the map.', 'zoneship' ),
					'poweredByGoogle' => __( 'Powered by Google', 'zoneship' ),
					'storeMarker'     => __( 'Store', 'zoneship' ),
				),
			)
		);
	}

	public function render_map_picker() {
		?>
		<tr valign="top">
			<th scope="row" class="titledesc"></th>
			<td class="forminp">
				<div id="zoneship-admin-map" class="zoneship-admin-map"></div>
				<p class="description"><?php esc_html_e( 'Type into the address field (autocomplete) or drag marker A on the map to pinpoint the store. Depending on the boundary type below, a radius circle or the (Premium) polygon drawing tool becomes active.', 'zoneship' ); ?></p>
			</td>
		</tr>
		<?php
	}

	public function add_settings( $settings, $current_section = '' ) {
		if ( self::SECTION_PICKUP === $current_section ) {
			return array(
				array(
					'title' => __( 'Pickup Locations', 'zoneship' ),
					'type'  => 'title',
					'id'    => 'zoneship_pickup_title',
				),
				array( 'type' => 'zoneship_pickup_list' ),
				array(
					'type' => 'sectionend',
					'id'   => 'zoneship_pickup_title',
				),
			);
		}

		if ( self::SECTION_MAIN !== $current_section ) {
			return $settings;
		}

		$unit = self::unit_label();

		return $this->apply_premium_gates(
			array(

				array(
					'title' => __( 'Store (origin) address', 'zoneship' ),
					'type'  => 'title',
					'id'    => 'zoneship_store_title',
				),
				array(
					'title'   => __( 'Store address', 'zoneship' ),
					'id'      => 'zoneship_store_address',
					'type'    => 'text',
					'desc'    => __( 'Type with Places Autocomplete; the coordinates are filled in automatically when an address is selected.', 'zoneship' ),
					'class'   => 'zoneship-store-address-input regular-text',
					'default' => '',
				),
				array(
					'title'             => __( 'Store latitude', 'zoneship' ),
					'id'                => 'zoneship_store_lat',
					'type'              => 'text',
					'class'             => 'zoneship-store-lat-input',
					'default'           => '',
					'custom_attributes' => array( 'readonly' => 'readonly' ),
				),
				array(
					'title'             => __( 'Store longitude', 'zoneship' ),
					'id'                => 'zoneship_store_lng',
					'type'              => 'text',
					'class'             => 'zoneship-store-lng-input',
					'default'           => '',
					'custom_attributes' => array( 'readonly' => 'readonly' ),
				),
				array( 'type' => 'zoneship_map_picker' ),
				array(
					'title'   => __( 'Google Maps API key (browser)', 'zoneship' ),
					'id'      => 'zoneship_google_maps_api_key',
					'type'    => 'text',
					'desc'    => __( 'Loads the checkout/admin map. Enable Maps JavaScript API, Places API (New), Routes API and Geocoding API for it. Restrict this key to your domain by HTTP referrer in the Google Cloud console — it is visible to every visitor of the checkout page. ZoneShip never ships with a bundled key.', 'zoneship' ),
					'class'   => 'regular-text',
					'default' => '',
				),
				array(
					'title'   => __( 'Google Map ID', 'zoneship' ),
					'id'      => 'zoneship_google_map_id',
					'type'    => 'text',
					'desc'    => __( 'Google requires a Map ID for the map markers. Create one (free) in the Google Cloud console under Google Maps Platform → Map Management, type JavaScript. If empty, Google\'s DEMO_MAP_ID is used, which is meant for testing only.', 'zoneship' ),
					'class'   => 'regular-text',
					'default' => '',
				),
				array(
					'title'            => __( 'Server-side API key (optional, Premium)', 'zoneship' ),
					'id'               => 'zoneship_server_api_key',
					'type'             => 'password',
					'zoneship_premium' => 'text',
					'desc'             => __( 'Used only for server-side requests (Routes API, Geocoding API). If empty, the browser key above is used. If that key is restricted by HTTP referrer, server requests will be rejected — enter a separate, IP-restricted key here in that case.', 'zoneship' ),
					'class'            => 'regular-text',
					'default'          => '',
				),
				array(
					'type'             => 'zoneship_test_road_distance',
					'zoneship_premium' => 'button',
					'teaser_label'     => __( 'Test road distance (Routes API)', 'zoneship' ),
				),
				array(
					'type' => 'sectionend',
					'id'   => 'zoneship_store_title',
				),

				array(
					'title' => __( 'Distance unit', 'zoneship' ),
					'type'  => 'title',
					'desc'  => __( 'Every distance and per-distance price below (radius, prices per unit, tier ranges, caps) is entered in this unit.', 'zoneship' ),
					'id'    => 'zoneship_unit_title',
				),
				array(
					'title'   => __( 'Unit', 'zoneship' ),
					'id'      => 'zoneship_distance_unit',
					'type'    => 'select',
					'default' => 'km',
					'options' => array(
						'km'   => __( 'Kilometres', 'zoneship' ),
						'mile' => __( 'Miles', 'zoneship' ),
					),
				),
				array(
					'type' => 'sectionend',
					'id'   => 'zoneship_unit_title',
				),

				array(
					'title' => __( 'Delivery area boundary', 'zoneship' ),
					'type'  => 'title',
					'id'    => 'zoneship_boundary_title',
				),
				array(
					'title'   => __( 'Boundary type', 'zoneship' ),
					'id'      => 'zoneship_boundary_type',
					'type'    => 'select',
					'class'   => 'zoneship-boundary-type-select',
					'default' => 'radius',
					'options' => array(
						'radius'  => __( 'Radius (circle)', 'zoneship' ),
						'polygon' => __( 'Polygon (free-form boundary) — Premium', 'zoneship' ),
					),
				),
				array(
					'title'   => __( 'Radius measurement', 'zoneship' ),
					'id'      => 'zoneship_radius_measure',
					'type'    => 'select',
					'default' => 'straight',
					'desc'    => __( 'Straight line: fast, ignores real road distance. Real road distance (Premium): checks the actual driving distance (Google Routes API) for every address.', 'zoneship' ),
					'options' => array(
						'straight' => __( 'Straight line (haversine) — fast', 'zoneship' ),
						'road'     => __( 'Real road distance (Routes API) — Premium', 'zoneship' ),
					),
				),
				array(
					/* translators: %s: distance unit */
					'title'             => sprintf( __( 'Delivery radius (%s)', 'zoneship' ), $unit ),
					'id'                => 'zoneship_boundary_radius_km',
					'type'              => 'number',
					'class'             => 'zoneship-boundary-radius-input',
					'default'           => '25',
					'custom_attributes' => array(
						'step' => '0.1',
						'min'  => '0',
					),
				),
				array(
					'title'            => __( 'Polygon coordinates (JSON, Premium)', 'zoneship' ),
					'id'               => 'zoneship_boundary_polygon_json',
					'type'             => 'textarea',
					'zoneship_premium' => 'textarea',
					'class'            => 'zoneship-boundary-polygon-json',
					'desc'             => __( 'Filled in automatically by the drawing tool on the admin map.', 'zoneship' ),
					'default'          => '[]',
				),
				array(
					'title'   => __( 'Delivery outside the boundary', 'zoneship' ),
					'id'      => 'zoneship_outside_enabled',
					'type'    => 'select',
					'desc'    => __( 'With "Accept at a different rate", addresses outside the area are not blocked — they are delivered at the separate prices below.', 'zoneship' ),
					'default' => 'no',
					'options' => array(
						'no'  => __( 'Block (no delivery outside the area)', 'zoneship' ),
						'yes' => __( 'Accept at a different rate', 'zoneship' ),
					),
				),
				array(
					'title'             => __( 'Out-of-area base cost', 'zoneship' ),
					'id'                => 'zoneship_outside_base_cost',
					'type'              => 'number',
					'default'           => '8',
					'custom_attributes' => array(
						'step' => '0.01',
						'min'  => '0',
					),
				),
				array(
					/* translators: %s: distance unit */
					'title'             => sprintf( __( 'Out-of-area price per %s', 'zoneship' ), $unit ),
					'id'                => 'zoneship_outside_price_per_km',
					'type'              => 'number',
					'default'           => '0.5',
					'custom_attributes' => array(
						'step' => '0.01',
						'min'  => '0',
					),
				),
				array(
					'title'             => __( 'Out-of-area maximum charge', 'zoneship' ),
					'id'                => 'zoneship_outside_max_charge',
					'type'              => 'number',
					'desc'              => __( 'Empty = no limit.', 'zoneship' ),
					'default'           => '',
					'custom_attributes' => array(
						'step' => '0.01',
						'min'  => '0',
					),
				),
				array(
					/* translators: %s: distance unit */
					'title'             => sprintf( __( 'Max. pin-to-address gap (%s, Premium)', 'zoneship' ), $unit ),
					'id'                => 'zoneship_pin_address_max_km',
					'type'              => 'number',
					'zoneship_premium'  => 'number',
					'desc'              => __( 'Anti-tampering check: the address the customer types is geocoded server-side (Google Geocoding API, billed) and the order is refused when the map pin is further away from it than this. Empty = disabled. The measured gap is always recorded on the order when enabled.', 'zoneship' ),
					'default'           => '',
					'custom_attributes' => array(
						'step' => '0.1',
						'min'  => '0',
					),
				),
				array(
					'type' => 'sectionend',
					'id'   => 'zoneship_boundary_title',
				),

				array(
					'title' => __( 'Distance-based pricing algorithm', 'zoneship' ),
					'type'  => 'title',
					'id'    => 'zoneship_pricing_title',
				),
				array(
					'title'   => __( 'Pricing mode', 'zoneship' ),
					'id'      => 'zoneship_pricing_mode',
					'type'    => 'select',
					'class'   => 'zoneship-pricing-mode-select',
					'default' => 'simple',
					'options' => array(
						'simple' => __( 'Simple formula', 'zoneship' ),
						'tiered' => __( 'Tiered table — Premium', 'zoneship' ),
					),
				),
				array(
					'title'             => __( 'Base cost', 'zoneship' ),
					'id'                => 'zoneship_simple_base_cost',
					'type'              => 'number',
					'class'             => 'zoneship-pricing-simple-field',
					'default'           => '2',
					'custom_attributes' => array(
						'step' => '0.01',
						'min'  => '0',
					),
				),
				array(
					/* translators: %s: distance unit */
					'title'             => sprintf( __( 'Price per %s', 'zoneship' ), $unit ),
					'id'                => 'zoneship_simple_price_per_km',
					'type'              => 'number',
					'class'             => 'zoneship-pricing-simple-field',
					'default'           => '0.5',
					'custom_attributes' => array(
						'step' => '0.01',
						'min'  => '0',
					),
				),
				array(
					'title'            => __( 'Tiered rules (JSON, Premium)', 'zoneship' ),
					'id'               => 'zoneship_tiered_rules_json',
					'type'             => 'textarea',
					'zoneship_premium' => 'textarea',
					'class'            => 'zoneship-pricing-tiered-field zoneship-tiered-rules-json',
					'desc'             => __( 'Filled in by the table builder below (min_km, max_km, base_cost, price_per_km, break — the *_km keys hold the configured unit).', 'zoneship' ),
					'default'          => '[]',
				),
				array(
					'type'             => 'zoneship_tiered_table',
					'zoneship_premium' => 'hide',
				),
				array(
					'title'             => __( 'Minimum charge', 'zoneship' ),
					'id'                => 'zoneship_min_charge',
					'type'              => 'number',
					'default'           => '',
					'custom_attributes' => array(
						'step' => '0.01',
						'min'  => '0',
					),
				),
				array(
					'title'             => __( 'Maximum charge', 'zoneship' ),
					'id'                => 'zoneship_max_charge',
					'type'              => 'number',
					'desc'              => __( 'Empty = no limit.', 'zoneship' ),
					'default'           => '',
					'custom_attributes' => array(
						'step' => '0.01',
						'min'  => '0',
					),
				),
				array(
					'title'             => __( 'Free shipping threshold', 'zoneship' ),
					'id'                => 'zoneship_free_shipping_threshold',
					'type'              => 'number',
					'desc'              => __( 'When the cart subtotal (after coupon discounts, before tax) reaches this amount, the distance-based method costs 0. Empty = disabled.', 'zoneship' ),
					'default'           => '',
					'custom_attributes' => array(
						'step' => '0.01',
						'min'  => '0',
					),
				),
				array(
					'title'             => __( 'Rounding (decimal places)', 'zoneship' ),
					'id'                => 'zoneship_decimal_places',
					'type'              => 'number',
					'default'           => '2',
					'custom_attributes' => array(
						'step' => '1',
						'min'  => '0',
						'max'  => '4',
					),
				),
				array(
					'type' => 'sectionend',
					'id'   => 'zoneship_pricing_title',
				),

				array(
					'title' => __( '"Regional" settings', 'zoneship' ),
					'type'  => 'title',
					'desc'  => __( 'A separate flat-rate delivery method for regions outside the boundary.', 'zoneship' ),
					'id'    => 'zoneship_regional_title',
				),
				array(
					'title'             => __( 'Regional flat price', 'zoneship' ),
					'id'                => 'zoneship_regional_price',
					'type'              => 'number',
					'default'           => '10',
					'custom_attributes' => array(
						'step' => '0.01',
						'min'  => '0',
					),
				),
				array(
					'title'   => __( 'Region list', 'zoneship' ),
					'id'      => 'zoneship_regional_region_list',
					'type'    => 'textarea',
					'desc'    => __( 'One region/district name per line. Do not include places inside the main delivery boundary. The Regional method is only offered when this list is not empty.', 'zoneship' ),
					'class'   => 'zoneship-region-list',
					'default' => '',
				),
				array(
					'title'    => __( 'Payment methods hidden for Regional', 'zoneship' ),
					'id'       => 'zoneship_regional_disabled_gateways',
					'type'     => 'multiselect',
					'class'    => 'wc-enhanced-select',
					'options'  => self::payment_gateway_options(),
					'default'  => array( 'cod' ),
					'desc'     => __( 'These payment methods are not offered when the customer chooses Regional delivery — e.g. Cash on Delivery when a third-party carrier delivers and cannot collect cash. Leave empty to keep every payment method available.', 'zoneship' ),
					'desc_tip' => false,
				),
				array(
					'type' => 'sectionend',
					'id'   => 'zoneship_regional_title',
				),

				array(
					'title' => __( 'Store pickup', 'zoneship' ),
					'type'  => 'title',
					'id'    => 'zoneship_pickup_source_title',
					'desc'  => self::wc_local_pickup_enabled()
						? __( 'WooCommerce Local Pickup is currently enabled.', 'zoneship' )
						: __( 'WooCommerce Local Pickup is currently disabled.', 'zoneship' ),
				),
				array(
					'title'    => __( 'Pickup option on checkout', 'zoneship' ),
					'id'       => 'zoneship_pickup_source',
					'type'     => 'select',
					'default'  => 'auto',
					'options'  => array(
						'auto'        => __( 'Automatic — hide ZoneShip pickup when WooCommerce Local Pickup is enabled', 'zoneship' ),
						'zoneship'    => __( 'Always show ZoneShip pickup', 'zoneship' ),
						'woocommerce' => __( 'Never show ZoneShip pickup', 'zoneship' ),
					),
					'desc'     => __( 'Prevents the pickup option from appearing twice. WooCommerce Local Pickup only works on the Checkout block, so on the classic checkout the ZoneShip pickup is always shown in Automatic mode.', 'zoneship' ),
					'desc_tip' => false,
				),
				array(
					'type' => 'sectionend',
					'id'   => 'zoneship_pickup_source_title',
				),

				array(
					'title' => __( 'Data', 'zoneship' ),
					'type'  => 'title',
					'id'    => 'zoneship_data_title',
				),
				array(
					'title'   => __( 'Remove data on uninstall', 'zoneship' ),
					'desc'    => __( 'Permanently delete all ZoneShip pickup locations and settings when the plugin is deleted.', 'zoneship' ),
					'id'      => 'zoneship_remove_data_on_uninstall',
					'type'    => 'checkbox',
					'default' => 'no',
				),
				array(
					'type' => 'sectionend',
					'id'   => 'zoneship_data_title',
				),
			)
		);
	}

	/**
	 * WooCommerce's own settings-save flow only knows how to save fields
	 * returned for the CURRENT section, so this fires safely for every
	 * shipping sub-page — it just has nothing to do outside ours.
	 */
	public function save_current_section() {
		global $current_section;

		if ( self::SECTION_MAIN !== $current_section ) {
			return; // Pickup CRUD saves through its own admin-post handlers.
		}

		$settings = $this->add_settings( array(), self::SECTION_MAIN );
		WC_Admin_Settings::save_fields( $settings );

		// Radius/price/store-origin changes affect rates but live outside
		// WooCommerce's shipping-zone save flow.
		ZoneShip_Core::bust_shipping_cache();
	}

	/**
	 * Belt-and-suspenders fix: on this WooCommerce install, `textarea`-type
	 * fields silently fail to persist through WC_Admin_Settings::save_fields()
	 * (text/number/select/checkbox fields on the same settings page save
	 * correctly — verified directly; root cause not isolated). Running on
	 * `admin_init` — earlier and independent of WooCommerce's own settings
	 * save pipeline and its hook ordering — saves these fields directly from
	 * $_POST, sidestepping whatever is eating them.
	 */
	public function maybe_save_textarea_fields_early() {
		if ( empty( $_POST['_wpnonce'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing
			return;
		}

		if ( ! isset( $_GET['page'], $_GET['tab'] ) // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			|| 'wc-settings' !== $_GET['page'] // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			|| 'shipping' !== $_GET['tab'] // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			|| self::SECTION_MAIN !== $this->current_section_param() ) {
			return;
		}

		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}

		check_admin_referer( 'woocommerce-settings' );

		$settings = $this->add_settings( array(), self::SECTION_MAIN );

		foreach ( $settings as $field ) {
			if ( ! isset( $field['id'], $field['type'] ) || 'textarea' !== $field['type'] ) {
				continue;
			}

			if ( ! isset( $_POST[ $field['id'] ] ) || ! is_scalar( $_POST[ $field['id'] ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing
				continue;
			}

			$value = sanitize_textarea_field( wp_unslash( $_POST[ $field['id'] ] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing

			// The two JSON fields must stay valid JSON arrays; anything else
			// is reset so the engine never has to guess.
			if ( in_array( $field['id'], array( 'zoneship_boundary_polygon_json', 'zoneship_tiered_rules_json' ), true ) ) {
				$decoded = json_decode( $value, true );
				$value   = is_array( $decoded ) ? wp_json_encode( array_values( $decoded ) ) : '[]';
			}

			update_option( $field['id'], $value );
		}

		ZoneShip_Core::bust_shipping_cache();
	}

	public function render_pickup_section() {
		$pickups = zoneship()->pickup->get_pickups();
		$notice  = $this->pop_admin_notice();
		include ZONESHIP_PATH . 'admin/views/settings-pickup.php';
	}

	public function handle_save_pickup() {
		$this->verify_admin_request( 'zoneship_save_pickup' );

		// phpcs:disable WordPress.Security.NonceVerification.Missing -- verified in verify_admin_request().
		$id     = isset( $_POST['pickup_id'] ) ? absint( $_POST['pickup_id'] ) : 0;
		$coords = ZoneShip_Geo_Helper::sanitize_coords(
			isset( $_POST['lat'] ) ? wp_unslash( $_POST['lat'] ) : 0, // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
			isset( $_POST['lng'] ) ? wp_unslash( $_POST['lng'] ) : 0 // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		);

		$data = array(
			'name'       => isset( $_POST['name'] ) && is_scalar( $_POST['name'] ) ? sanitize_text_field( wp_unslash( $_POST['name'] ) ) : '',
			'address'    => isset( $_POST['address'] ) && is_scalar( $_POST['address'] ) ? sanitize_textarea_field( wp_unslash( $_POST['address'] ) ) : '',
			'lat'        => $coords ? $coords[0] : 0,
			'lng'        => $coords ? $coords[1] : 0,
			'hours'      => isset( $_POST['hours'] ) && is_scalar( $_POST['hours'] ) ? sanitize_text_field( wp_unslash( $_POST['hours'] ) ) : '',
			'enabled'    => isset( $_POST['enabled'] ) ? 1 : 0,
			'sort_order' => isset( $_POST['sort_order'] ) ? absint( $_POST['sort_order'] ) : 0,
		);
		// phpcs:enable

		if ( '' === $data['name'] ) {
			$this->redirect_to_section( self::SECTION_PICKUP, new WP_Error( 'zoneship_pickup_name', __( 'A pickup location needs a name.', 'zoneship' ) ) );
		}

		$result = zoneship()->pickup->save_pickup( $data, $id );
		$this->redirect_to_section( self::SECTION_PICKUP, is_wp_error( $result ) ? $result : null );
	}

	public function handle_delete_pickup() {
		$this->verify_admin_request( 'zoneship_delete_pickup' );
		$id = isset( $_POST['pickup_id'] ) ? absint( $_POST['pickup_id'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		if ( $id ) {
			zoneship()->pickup->delete_pickup( $id );
		}
		$this->redirect_to_section( self::SECTION_PICKUP );
	}

	private function verify_admin_request( $action ) {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'zoneship' ) );
		}
		check_admin_referer( $action );
	}

	/**
	 * Admin notices travel through a short-lived, per-user transient
	 * instead of a query parameter, so a crafted link can never make an
	 * admin see an arbitrary message.
	 */
	private function redirect_to_section( $section, $error = null ) {
		if ( $error instanceof WP_Error ) {
			set_transient( 'zoneship_notice_' . get_current_user_id(), $error->get_error_message(), MINUTE_IN_SECONDS );
		}

		wp_safe_redirect(
			add_query_arg(
				array(
					'page'    => 'wc-settings',
					'tab'     => 'shipping',
					'section' => $section,
				),
				admin_url( 'admin.php' )
			)
		);
		exit;
	}

	private function pop_admin_notice() {
		$key    = 'zoneship_notice_' . get_current_user_id();
		$notice = get_transient( $key );

		if ( false !== $notice ) {
			delete_transient( $key );
		}

		return is_string( $notice ) ? $notice : '';
	}
}
