<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Persists per-method order meta for the distance-based and regional
 * delivery methods, and renders it back on the admin order screen. Pickup
 * location meta is handled separately in ZoneShip_Checkout, since it comes
 * from the pickup-location DB table rather than session/POST values.
 */
class ZoneShip_Order_Meta {

	public function __construct() {
		add_action( 'woocommerce_checkout_update_order_meta', array( $this, 'save_order_meta' ) );
		add_action( 'woocommerce_admin_order_data_after_shipping_address', array( $this, 'display_admin_order_meta' ) );
	}

	/**
	 * The ZoneShip method on the order, if any. Multi-package orders may
	 * carry several shipping lines; the first ZoneShip one wins.
	 */
	public static function get_chosen_method_id( WC_Order $order ) {
		foreach ( $order->get_shipping_methods() as $item ) {
			$id = $item->get_method_id();
			if ( 0 === strpos( (string) $id, 'zoneship_' ) ) {
				return $id;
			}
		}
		return '';
	}

	public function save_order_meta( $order_id ) {
		$order = wc_get_order( $order_id );

		if ( ! $order ) {
			return;
		}

		// phpcs:disable WordPress.Security.NonceVerification.Missing -- WooCommerce verified woocommerce-process_checkout before this hook.
		$values = array(
			'region'   => isset( $_POST['zoneship_regional_region'] ) && is_scalar( $_POST['zoneship_regional_region'] ) ? sanitize_text_field( wp_unslash( $_POST['zoneship_regional_region'] ) ) : '',
			'postcode' => isset( $_POST['zoneship_regional_postcode'] ) && is_scalar( $_POST['zoneship_regional_postcode'] ) ? sanitize_text_field( wp_unslash( $_POST['zoneship_regional_postcode'] ) ) : '',
			'detail'   => isset( $_POST['zoneship_regional_address_detail'] ) && is_scalar( $_POST['zoneship_regional_address_detail'] ) ? sanitize_textarea_field( wp_unslash( $_POST['zoneship_regional_address_detail'] ) ) : '',
		);
		// phpcs:enable

		if ( self::write_meta( $order, self::get_chosen_method_id( $order ), $values ) ) {
			$order->save();
		}
	}

	/**
	 * Writes the distance / regional order meta. Shared by the classic
	 * checkout (values from POST) and the Blocks checkout (values from the
	 * session, see ZoneShip_Checkout::guard_store_api_checkout()). Does not
	 * save the order. Returns false when the order has no distance/regional
	 * method.
	 *
	 * @param WC_Order $order
	 * @param string   $method_id
	 * @param array    $values    region, postcode, detail (already sanitized).
	 */
	public static function write_meta( WC_Order $order, $method_id, array $values ) {
		if ( 'zoneship_distance' === $method_id ) {
			$session = WC()->session;
			$coords  = ZoneShip_Checkout::get_session_coords();

			$order->update_meta_data( '_zoneship_delivery_method', 'distance' );
			$order->update_meta_data( '_zoneship_delivery_lat', $coords ? (string) $coords[0] : '' );
			$order->update_meta_data( '_zoneship_delivery_lng', $coords ? (string) $coords[1] : '' );
			$order->update_meta_data( '_zoneship_delivery_distance_km', $session ? (string) $session->get( 'zoneship_distance_km' ) : '' );
			$order->update_meta_data( '_zoneship_delivery_estimated_minutes', $session ? (string) $session->get( 'zoneship_duration_min' ) : '' );

			$gap = $session ? $session->get( 'zoneship_pin_address_gap_km' ) : null;
			if ( null !== $gap && '' !== $gap ) {
				$order->update_meta_data( '_zoneship_pin_address_gap_km', (string) $gap );
			}
		} elseif ( 'zoneship_regional' === $method_id ) {
			$region   = isset( $values['region'] ) ? (string) $values['region'] : '';
			$postcode = isset( $values['postcode'] ) ? (string) $values['postcode'] : '';
			$detail   = isset( $values['detail'] ) ? (string) $values['detail'] : '';

			// Never store a region that is not on the admin's list, even if
			// validation was bypassed by another plugin.
			if ( ! in_array( $region, ZoneShip_Settings::get_region_list(), true ) ) {
				$region = '';
			}

			$order->update_meta_data( '_zoneship_delivery_method', 'regional' );
			$order->update_meta_data( '_zoneship_regional_region', $region );
			$order->update_meta_data( '_zoneship_regional_postcode', $postcode );
			$order->update_meta_data( '_zoneship_regional_address_detail', $detail );

			if ( $region ) {
				$order->set_shipping_city( $region );
			}
			if ( $postcode ) {
				$order->set_shipping_postcode( $postcode );
			}
		} else {
			return false;
		}

		return true;
	}

	public function display_admin_order_meta( $order ) {
		$method = $order->get_meta( '_zoneship_delivery_method' );

		if ( ! $method ) {
			return;
		}

		$unit = ZoneShip_Settings::unit_label();

		echo '<div class="zoneship-admin-order-meta">';
		echo '<h4>' . esc_html__( 'Delivery details (ZoneShip)', 'zoneship' ) . '</h4>';

		if ( 'distance' === $method ) {
			$lat = $order->get_meta( '_zoneship_delivery_lat' );
			$lng = $order->get_meta( '_zoneship_delivery_lng' );

			echo '<p><strong>' . esc_html__( 'Method:', 'zoneship' ) . '</strong> ' . esc_html__( 'Distance-based delivery', 'zoneship' ) . '</p>';

			if ( $lat && $lng ) {
				$maps_link = 'https://www.google.com/maps/dir/?api=1&destination=' . rawurlencode( $lat . ',' . $lng );
				echo '<p><strong>' . esc_html__( 'Coordinates:', 'zoneship' ) . '</strong> <a href="' . esc_url( $maps_link ) . '" target="_blank" rel="noopener noreferrer">' . esc_html( $lat . ', ' . $lng ) . '</a></p>';
			}

			$distance_km = $order->get_meta( '_zoneship_delivery_distance_km' );
			if ( '' !== $distance_km ) {
				echo '<p><strong>' . esc_html__( 'Distance:', 'zoneship' ) . '</strong> ' . esc_html( round( ZoneShip_Settings::to_unit( (float) $distance_km ), 2 ) . ' ' . $unit ) . '</p>';
			}

			$minutes = $order->get_meta( '_zoneship_delivery_estimated_minutes' );
			if ( '' !== $minutes ) {
				echo '<p><strong>' . esc_html__( 'Estimated time:', 'zoneship' ) . '</strong> ' . esc_html( $minutes ) . ' ' . esc_html__( 'min', 'zoneship' ) . '</p>';
			}

			$gap = $order->get_meta( '_zoneship_pin_address_gap_km' );
			if ( '' !== $gap ) {
				echo '<p><strong>' . esc_html__( 'Pin vs. typed address:', 'zoneship' ) . '</strong> ' . esc_html( round( ZoneShip_Settings::to_unit( (float) $gap ), 2 ) . ' ' . $unit ) . '</p>';
			}
		} elseif ( 'regional' === $method ) {
			echo '<p><strong>' . esc_html__( 'Method:', 'zoneship' ) . '</strong> ' . esc_html__( 'Regional', 'zoneship' ) . '</p>';
			echo '<p><strong>' . esc_html__( 'Region:', 'zoneship' ) . '</strong> ' . esc_html( $order->get_meta( '_zoneship_regional_region' ) ) . '</p>';
			echo '<p><strong>' . esc_html__( 'Postcode:', 'zoneship' ) . '</strong> ' . esc_html( $order->get_meta( '_zoneship_regional_postcode' ) ) . '</p>';
			echo '<p><strong>' . esc_html__( 'Address details:', 'zoneship' ) . '</strong> ' . nl2br( esc_html( $order->get_meta( '_zoneship_regional_address_detail' ) ) ) . '</p>';
		}

		echo '</div>';
	}
}
