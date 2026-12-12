<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * wc_ajax=zoneship_calculate — the only network call the distance-based map
 * widget makes while the customer drags the pin. It writes the coordinates
 * into the WC session (read back by ZoneShip_Shipping_Distance::calculate_shipping()
 * through the shipping package) and returns a JSON preview so the UI can
 * show distance/price before update_checkout runs.
 */
class ZoneShip_Ajax {

	const RATE_LIMIT_PER_MINUTE = 30;

	public function __construct() {
		add_action( 'wc_ajax_zoneship_calculate', array( $this, 'calculate' ) );
	}

	public function calculate() {
		check_ajax_referer( 'zoneship_checkout_nonce', 'nonce' );

		if ( $this->is_rate_limited() ) {
			wp_send_json_error( array( 'message' => __( 'Too many requests, please try again in a moment.', 'zoneship' ) ), 429 );
		}

		// With road distance (Premium) every call can trigger a billed Google
		// request. A preview only makes sense for someone who is actually checking
		// out, so an empty cart (no shipping needed) is refused.
		if ( ! WC()->session || ! WC()->cart || WC()->cart->is_empty() || ! WC()->cart->needs_shipping() ) {
			wp_send_json_error( array( 'message' => __( 'Your cart is empty or does not need shipping.', 'zoneship' ) ) );
		}

		$raw_lat = isset( $_POST['lat'] ) ? wp_unslash( $_POST['lat'] ) : null; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$raw_lng = isset( $_POST['lng'] ) ? wp_unslash( $_POST['lng'] ) : null; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$coords  = ZoneShip_Geo_Helper::sanitize_coords( $raw_lat, $raw_lng );

		if ( null === $coords ) {
			wp_send_json_error( array( 'message' => __( 'Invalid coordinates.', 'zoneship' ) ) );
		}

		list( $lat, $lng ) = $coords;

		WC()->session->set( 'zoneship_customer_lat', $lat );
		WC()->session->set( 'zoneship_customer_lng', $lng );

		$is_within_area = ZoneShip_Geo_Helper::is_within_area( $lat, $lng );

		$response = array(
			'is_within_area'   => $is_within_area,
			'distance_km'      => null,
			'duration_min'     => null,
			'calculated_price' => null,
		);

		$outside_allowed             = ZoneShip_Pricing_Engine::outside_delivery_enabled();
		$response['outside_allowed'] = $outside_allowed;

		if ( $is_within_area || $outside_allowed ) {
			$distance   = ZoneShip_Geo_Helper::get_distance_duration( $lat, $lng );
			$cart_total = ZoneShip_Pricing_Engine::cart_total_for_threshold();
			$price      = $is_within_area
				? ZoneShip_Pricing_Engine::calculate_price( $distance['distance_km'], $cart_total )
				: ZoneShip_Pricing_Engine::calculate_outside_price( $distance['distance_km'], $cart_total );

			WC()->session->set( 'zoneship_distance_km', $distance['distance_km'] );
			WC()->session->set( 'zoneship_duration_min', $distance['duration_min'] );

			$response['distance_km']      = $distance['distance_km'];
			$response['duration_min']     = $distance['duration_min'];
			$response['calculated_price'] = $price;
			$response['distance_source']  = $distance['source'];

			$threshold = ZoneShip_Settings::get( 'zoneship_free_shipping_threshold', '' );

			if ( '' !== $threshold && $cart_total >= (float) $threshold ) {
				$response['free_shipping']         = true;
				// Plain text for the browser (rendered with jQuery .text()):
				// wc_price() returns HTML with entities (&nbsp;, &euro;), so
				// strip the tags AND decode the entities, or they show literally.
				$response['free_shipping_message'] = html_entity_decode(
					wp_strip_all_tags(
						sprintf(
							/* translators: %s: free shipping threshold amount */
							__( 'Your order is over %s, so delivery is free!', 'zoneship' ),
							wc_price( $threshold )
						)
					),
					ENT_QUOTES,
					get_bloginfo( 'charset' )
				);
			} else {
				$response['free_shipping'] = false;
			}
		} else {
			WC()->session->set( 'zoneship_distance_km', null );
			WC()->session->set( 'zoneship_duration_min', null );

			// Lets the Premium road-distance boundary explain the refusal
			// ("x km away, limit is y km").
			$response = apply_filters( 'zoneship_out_of_area_response', $response, $lat, $lng );
		}

		// WooCommerce writes the session on shutdown, i.e. after this JSON
		// has already reached the browser — the rate refresh the browser
		// sends right after could still read the previous pin. Persist now.
		if ( is_callable( array( WC()->session, 'save_data' ) ) ) {
			WC()->session->save_data();
		}

		wp_send_json_success( $response );
	}

	/**
	 * Each call can trigger a billed, blocking Google Routes API
	 * request — without a cap, a script hitting this public,
	 * unauthenticated endpoint could rack up API costs or tie up PHP
	 * workers. 30 requests per fixed one-minute window per IP is far above
	 * what a real customer dragging a (debounced) pin ever needs. The
	 * window is fixed, not sliding: the expiry is set once when the counter
	 * is created, so a customer adjusting the pin slowly for ten minutes is
	 * never locked out.
	 */
	private function is_rate_limited() {
		$ip = ZoneShip_Core::get_client_ip();

		if ( '' === $ip ) {
			return false;
		}

		$limit  = (int) apply_filters( 'zoneship_calculate_rate_limit', self::RATE_LIMIT_PER_MINUTE );
		$key    = 'zoneship_rl_' . md5( $ip );
		$bucket = get_transient( $key );
		$now    = time();

		if ( ! is_array( $bucket ) || empty( $bucket['until'] ) || (int) $bucket['until'] <= $now ) {
			set_transient(
				$key,
				array(
					'n'     => 1,
					'until' => $now + MINUTE_IN_SECONDS,
				),
				MINUTE_IN_SECONDS
			);
			return false;
		}

		if ( (int) $bucket['n'] >= $limit ) {
			return true;
		}

		// The window end is stored in the value itself and re-used as the
		// TTL, so the window stays fixed on both the options table and a
		// persistent object cache.
		$bucket['n'] = (int) $bucket['n'] + 1;
		set_transient( $key, $bucket, max( 1, (int) $bucket['until'] - $now ) );

		return false;
	}
}
