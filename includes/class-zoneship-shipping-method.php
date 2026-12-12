<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'WC_Shipping_Method' ) ) {
	return;
}

/**
 * "Distance-based delivery" — reads the pin coordinates the customer set on
 * checkout and re-derives distance/boundary/price server-side on every rate
 * calculation. Never trusts a price coming from the browser.
 *
 * The coordinates are read from the shipping PACKAGE, where
 * ZoneShip_Checkout::add_coords_to_packages() copies them from the session.
 * WooCommerce caches computed rates per package hash, so anything that
 * changes the price has to be part of the package — reading the session
 * directly here would let a moved pin keep the previous pin's cached rate.
 */
class ZoneShip_Shipping_Distance extends WC_Shipping_Method {

	public function __construct( $instance_id = 0 ) {
		$this->id                 = 'zoneship_distance';
		$this->instance_id        = absint( $instance_id );
		$this->method_title       = __( 'ZoneShip — Distance-based delivery', 'zoneship' );
		$this->method_description = __( 'Delivery priced by the distance from the store to the customer\'s address. The boundary and pricing algorithm are configured under WooCommerce → Settings → Shipping → ZoneShip.', 'zoneship' );
		$this->supports           = array( 'shipping-zones', 'instance-settings' );

		$this->init();
	}

	public function init() {
		$this->init_form_fields();
		$this->init_settings();

		$this->title   = $this->get_option( 'title', __( 'Distance-based delivery', 'zoneship' ) );
		$this->enabled = $this->get_option( 'enabled', 'yes' );

		add_action( 'woocommerce_update_options_shipping_' . $this->id, array( $this, 'process_admin_options' ) );
	}

	public function init_form_fields() {
		$this->instance_form_fields = array(
			'enabled' => array(
				'title'   => __( 'Enabled', 'zoneship' ),
				'type'    => 'checkbox',
				'default' => 'yes',
			),
			'title'   => array(
				'title'       => __( 'Method title', 'zoneship' ),
				'type'        => 'text',
				'default'     => __( 'Distance-based delivery', 'zoneship' ),
				'description' => __( 'Shown at checkout. Boundary/pricing settings live under WooCommerce → Settings → Shipping → ZoneShip.', 'zoneship' ),
				'desc_tip'    => true,
			),
		);
	}

	public function calculate_shipping( $package = array() ) {
		$coords = ZoneShip_Geo_Helper::sanitize_coords(
			isset( $package['zoneship_lat'] ) ? $package['zoneship_lat'] : null,
			isset( $package['zoneship_lng'] ) ? $package['zoneship_lng'] : null
		);

		if ( null === $coords ) {
			return;
		}

		list( $lat, $lng ) = $coords;

		$is_within = ZoneShip_Geo_Helper::is_within_area( $lat, $lng );

		if ( ! $is_within && ! ZoneShip_Pricing_Engine::outside_delivery_enabled() ) {
			return;
		}

		$distance   = ZoneShip_Geo_Helper::get_distance_duration( $lat, $lng );
		$cart_total = ZoneShip_Pricing_Engine::cart_total_for_threshold();

		$price = $is_within
			? ZoneShip_Pricing_Engine::calculate_price( $distance['distance_km'], $cart_total )
			: ZoneShip_Pricing_Engine::calculate_outside_price( $distance['distance_km'], $cart_total );

		$this->add_rate(
			array(
				'id'        => $this->get_rate_id(),
				'label'     => $this->title,
				'cost'      => $price,
				'package'   => $package,
				'meta_data' => array(
					'distance_km'  => $distance['distance_km'],
					'duration_min' => $distance['duration_min'],
				),
			)
		);
	}
}

/**
 * "Regional" — flat rate regardless of region/postcode/address detail.
 * Those fields are informational order meta only, they never affect price.
 */
class ZoneShip_Shipping_Regional extends WC_Shipping_Method {

	public function __construct( $instance_id = 0 ) {
		$this->id                 = 'zoneship_regional';
		$this->instance_id        = absint( $instance_id );
		$this->method_title       = __( 'ZoneShip — Regional (flat rate)', 'zoneship' );
		$this->method_description = __( 'Flat-rate delivery to the regions outside the main delivery boundary.', 'zoneship' );
		$this->supports           = array( 'shipping-zones', 'instance-settings' );

		$this->init();
	}

	public function init() {
		$this->init_form_fields();
		$this->init_settings();

		$this->title   = $this->get_option( 'title', __( 'Regional', 'zoneship' ) );
		$this->enabled = $this->get_option( 'enabled', 'yes' );

		add_action( 'woocommerce_update_options_shipping_' . $this->id, array( $this, 'process_admin_options' ) );
	}

	public function init_form_fields() {
		$this->instance_form_fields = array(
			'enabled' => array(
				'title'   => __( 'Enabled', 'zoneship' ),
				'type'    => 'checkbox',
				'default' => 'yes',
			),
			'title'   => array(
				'title'       => __( 'Method title', 'zoneship' ),
				'type'        => 'text',
				'default'     => __( 'Regional', 'zoneship' ),
				'description' => __( 'The price and region list live under WooCommerce → Settings → Shipping → ZoneShip.', 'zoneship' ),
				'desc_tip'    => true,
			),
		);
	}

	public function calculate_shipping( $package = array() ) {
		// No region list configured means nothing can be chosen at
		// checkout, so the method is not offered at all.
		if ( empty( ZoneShip_Settings::get_region_list() ) ) {
			return;
		}

		$price = (float) ZoneShip_Settings::get( 'zoneship_regional_price', 0 );

		$this->add_rate(
			array(
				'id'      => $this->get_rate_id(),
				'label'   => $this->title,
				'cost'    => $price,
				'package' => $package,
			)
		);
	}
}

/**
 * "ZoneShip Pickup" — a $0/flat local-pickup style option. Selecting it at
 * checkout reveals the pickup-location picker (+ map on Premium) handled by
 * ZoneShip_Checkout.
 */
class ZoneShip_Pickup_Method extends WC_Shipping_Method {

	public function __construct( $instance_id = 0 ) {
		$this->id                 = 'zoneship_pickup';
		$this->instance_id        = absint( $instance_id );
		$this->method_title       = __( 'ZoneShip — Store pickup', 'zoneship' );
		$this->method_description = __( 'The customer collects the order from a pickup location configured under WooCommerce → Settings → Shipping → ZoneShip Pickup.', 'zoneship' );
		$this->supports           = array( 'shipping-zones', 'instance-settings' );

		$this->init();
	}

	public function init() {
		$this->instance_form_fields = array(
			'title' => array(
				'title'    => __( 'Method title', 'zoneship' ),
				'type'     => 'text',
				'default'  => __( 'Store pickup', 'zoneship' ),
				'desc_tip' => true,
			),
			'cost'  => array(
				'title'       => __( 'Pickup fee', 'zoneship' ),
				'type'        => 'text',
				'default'     => '0',
				'description' => __( 'Optional handling fee for self-pickup. Leave 0 for free pickup.', 'zoneship' ),
				'desc_tip'    => true,
			),
		);
		$this->init_instance_settings();

		$this->title   = $this->get_instance_option( 'title', __( 'Store pickup', 'zoneship' ) );
		$this->enabled = 'yes';
	}

	public function calculate_shipping( $package = array() ) {
		if ( empty( zoneship()->pickup->get_pickups( true ) ) ) {
			return;
		}

		$cost = (float) $this->get_instance_option( 'cost', 0 );

		$this->add_rate(
			array(
				'id'      => $this->get_rate_id(),
				'label'   => $this->title,
				'cost'    => $cost,
				'package' => $package,
			)
		);
	}
}
