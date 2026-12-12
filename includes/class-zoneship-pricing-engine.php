<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Turns a distance into a final price for the distance-based delivery
 * method: the Simple Formula (base + price per unit) — or whatever the
 * `zoneship_distance_price` filter returns (Premium: tiered table) — then
 * clamps with min/max charge and applies the free-shipping threshold.
 *
 * Every public method takes the distance in KILOMETRES (what the geo
 * helper produces). Admin-entered prices, tier ranges and caps are in the
 * configured distance unit, so the km value is converted first.
 */
class ZoneShip_Pricing_Engine {

	/**
	 * The cart amount the free-shipping threshold is compared against:
	 * the item subtotal after coupon discounts, before tax and shipping.
	 * Filterable for stores that want to include tax.
	 */
	public static function cart_total_for_threshold() {
		if ( ! function_exists( 'WC' ) || ! WC()->cart ) {
			return 0.0;
		}

		$cart  = WC()->cart;
		$total = (float) $cart->get_subtotal() - (float) $cart->get_discount_total();

		return (float) apply_filters( 'zoneship_free_shipping_cart_total', max( 0, $total ), $cart );
	}

	private static function is_free_by_threshold( $cart_total ) {
		$threshold = ZoneShip_Settings::get( 'zoneship_free_shipping_threshold', '' );

		return '' !== $threshold && null !== $threshold && (float) $cart_total >= (float) $threshold;
	}

	/**
	 * @param float $distance_km Distance from store to customer, in km.
	 * @param float $cart_total  Cart amount used for the free shipping threshold.
	 */
	public static function calculate_price( $distance_km, $cart_total = 0 ) {
		if ( self::is_free_by_threshold( $cart_total ) ) {
			return 0.0;
		}

		$distance = ZoneShip_Settings::to_unit( (float) $distance_km );

		// Filter receives the distance in the configured unit; null = use the simple formula.
		$price = apply_filters( 'zoneship_distance_price', null, $distance );
		$price = is_numeric( $price ) ? (float) $price : self::calculate_simple( $distance );

		$price = self::apply_clamps( $price );

		return round( $price, self::decimals() );
	}

	public static function outside_delivery_enabled() {
		return 'yes' === ZoneShip_Settings::get( 'zoneship_outside_enabled', 'no' );
	}

	/**
	 * Out-of-boundary tariff: its own base cost + per-unit price and its own
	 * optional max cap. The inside min/max clamps and the tiered table
	 * deliberately do NOT apply here — outside pricing is a separate, simple
	 * tariff. The global free shipping threshold still applies.
	 */
	public static function calculate_outside_price( $distance_km, $cart_total = 0 ) {
		if ( self::is_free_by_threshold( $cart_total ) ) {
			return 0.0;
		}

		$distance       = ZoneShip_Settings::to_unit( (float) $distance_km );
		$base           = (float) ZoneShip_Settings::get( 'zoneship_outside_base_cost', 8 );
		$price_per_unit = (float) ZoneShip_Settings::get( 'zoneship_outside_price_per_km', 0 );

		$price = $base + ( $distance * $price_per_unit );

		$max = ZoneShip_Settings::get( 'zoneship_outside_max_charge', '' );

		if ( '' !== $max && null !== $max && $price > (float) $max ) {
			$price = (float) $max;
		}

		return round( max( 0, $price ), self::decimals() );
	}

	private static function decimals() {
		return min( 4, max( 0, (int) ZoneShip_Settings::get( 'zoneship_decimal_places', 2 ) ) );
	}

	/** @param float $distance Distance in the configured unit. */
	public static function calculate_simple( $distance ) {
		$base           = (float) ZoneShip_Settings::get( 'zoneship_simple_base_cost', 0 );
		$price_per_unit = (float) ZoneShip_Settings::get( 'zoneship_simple_price_per_km', 0 );

		return $base + ( $distance * $price_per_unit );
	}

	private static function apply_clamps( $price ) {
		$min = ZoneShip_Settings::get( 'zoneship_min_charge', '' );
		$max = ZoneShip_Settings::get( 'zoneship_max_charge', '' );

		if ( '' !== $min && null !== $min && $price < (float) $min ) {
			$price = (float) $min;
		}

		if ( '' !== $max && null !== $max && $price > (float) $max ) {
			$price = (float) $max;
		}

		return max( 0, $price );
	}
}
