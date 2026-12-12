<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Registers ZoneShip's order meta (precise delivery coordinates, regional
 * address details, pickup location) with WooCommerce's personal-data
 * exporter and eraser, so "Export personal data" includes it and "Erase
 * personal data" actually removes it from the order.
 */
class ZoneShip_Privacy {

	const META_KEYS = array(
		'_zoneship_delivery_lat',
		'_zoneship_delivery_lng',
		'_zoneship_delivery_distance_km',
		'_zoneship_delivery_estimated_minutes',
		'_zoneship_pin_address_gap_km',
		'_zoneship_regional_region',
		'_zoneship_regional_postcode',
		'_zoneship_regional_address_detail',
		'_zoneship_pickup_id',
		'_zoneship_pickup_name',
		'_zoneship_pickup_address',
	);

	public function __construct() {
		add_filter( 'woocommerce_privacy_export_order_personal_data_props', array( $this, 'export_props' ), 10, 2 );
		add_filter( 'woocommerce_privacy_export_order_personal_data_prop', array( $this, 'export_prop_value' ), 10, 3 );
		add_action( 'woocommerce_privacy_remove_order_personal_data', array( $this, 'erase' ) );
	}

	public function export_props( $props, $order ) {
		$props['zoneship_delivery_coordinates'] = __( 'ZoneShip delivery coordinates', 'zoneship' );
		$props['zoneship_regional_region']      = __( 'ZoneShip delivery region', 'zoneship' );
		$props['zoneship_regional_postcode']    = __( 'ZoneShip delivery postcode', 'zoneship' );
		$props['zoneship_regional_address']     = __( 'ZoneShip delivery address details', 'zoneship' );
		$props['zoneship_pickup_location']      = __( 'ZoneShip pickup location', 'zoneship' );
		return $props;
	}

	public function export_prop_value( $value, $prop, $order ) {
		switch ( $prop ) {
			case 'zoneship_delivery_coordinates':
				$lat = $order->get_meta( '_zoneship_delivery_lat' );
				$lng = $order->get_meta( '_zoneship_delivery_lng' );
				return ( $lat && $lng ) ? $lat . ', ' . $lng : '';
			case 'zoneship_regional_region':
				return (string) $order->get_meta( '_zoneship_regional_region' );
			case 'zoneship_regional_postcode':
				return (string) $order->get_meta( '_zoneship_regional_postcode' );
			case 'zoneship_regional_address':
				return (string) $order->get_meta( '_zoneship_regional_address_detail' );
			case 'zoneship_pickup_location':
				$name    = $order->get_meta( '_zoneship_pickup_name' );
				$address = $order->get_meta( '_zoneship_pickup_address' );
				return trim( $name . ( $address ? ' — ' . $address : '' ) );
		}
		return $value;
	}

	/**
	 * @param WC_Order $order
	 */
	public function erase( $order ) {
		foreach ( self::META_KEYS as $key ) {
			$order->delete_meta_data( $key );
		}
		$order->save();
	}
}
