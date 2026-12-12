<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Pure geo math (haversine) and the radius boundary check. No WooCommerce
 * dependency here on purpose, so it stays reusable by the AJAX handler and
 * the shipping method's server-side recheck independently.
 *
 * The Premium module (premium/class-zoneship-premium.php, only shipped in
 * the Premium zip) extends both lookups through filters: polygon boundary
 * and road-distance boundary via `zoneship_is_within_area`, Google Routes
 * API road distance via `zoneship_distance_duration`.
 *
 * All distances returned by this class are in kilometres. Admin-entered
 * limits (radius) are converted from the configured unit here, and the
 * pricing engine converts km into the configured unit before pricing.
 */
class ZoneShip_Geo_Helper {

	const EARTH_RADIUS_KM = 6371.0088;

	public static function haversine_km( $lat1, $lng1, $lat2, $lng2 ) {
		$lat1 = deg2rad( (float) $lat1 );
		$lng1 = deg2rad( (float) $lng1 );
		$lat2 = deg2rad( (float) $lat2 );
		$lng2 = deg2rad( (float) $lng2 );

		$dlat = $lat2 - $lat1;
		$dlng = $lng2 - $lng1;

		$a = sin( $dlat / 2 ) ** 2 + cos( $lat1 ) * cos( $lat2 ) * sin( $dlng / 2 ) ** 2;
		$c = 2 * atan2( sqrt( $a ), sqrt( 1 - $a ) );

		return self::EARTH_RADIUS_KM * $c;
	}

	/**
	 * Validates a coordinate pair coming from the browser: must be scalar,
	 * numeric and inside the WGS84 range. Returns [lat, lng] floats or null.
	 */
	public static function sanitize_coords( $lat, $lng ) {
		if ( ! is_scalar( $lat ) || ! is_scalar( $lng ) || ! is_numeric( $lat ) || ! is_numeric( $lng ) ) {
			return null;
		}

		$lat = (float) $lat;
		$lng = (float) $lng;

		if ( $lat < -90 || $lat > 90 || $lng < -180 || $lng > 180 ) {
			return null;
		}

		return array( $lat, $lng );
	}

	/**
	 * Configured boundary radius, always in km (the admin enters it in the
	 * configured unit).
	 */
	public static function radius_km() {
		return ZoneShip_Settings::to_km( (float) ZoneShip_Settings::get( 'zoneship_boundary_radius_km', 25 ) );
	}

	/** Store origin as [lat, lng] floats. */
	public static function store_coords() {
		return array(
			(float) ZoneShip_Settings::get( 'zoneship_store_lat', 0 ),
			(float) ZoneShip_Settings::get( 'zoneship_store_lng', 0 ),
		);
	}

	/**
	 * Checks a lat/lng against the delivery boundary: a straight-line radius
	 * around the store. A `zoneship_is_within_area` filter returning a
	 * boolean replaces the check (Premium: polygon / radius measured by road).
	 */
	public static function is_within_area( $lat, $lng ) {
		$lat = (float) $lat;
		$lng = (float) $lng;

		$within = apply_filters( 'zoneship_is_within_area', null, $lat, $lng );

		if ( null !== $within ) {
			return (bool) $within;
		}

		list( $store_lat, $store_lng ) = self::store_coords();

		return self::haversine_km( $store_lat, $store_lng, $lat, $lng ) <= self::radius_km();
	}

	/**
	 * Store → customer distance and a rough duration: a straight-line
	 * (haversine) estimate — free local math, no API call. The
	 * `zoneship_distance_duration` filter may replace it with a measured
	 * road distance (Premium).
	 *
	 * @return array{distance_km: float, duration_min: float, source: string}
	 */
	public static function get_distance_duration( $dest_lat, $dest_lng ) {
		list( $store_lat, $store_lng ) = self::store_coords();

		$estimate = self::fallback_estimate( $store_lat, $store_lng, (float) $dest_lat, (float) $dest_lng );
		$result   = apply_filters( 'zoneship_distance_duration', $estimate, (float) $dest_lat, (float) $dest_lng );

		return ( is_array( $result ) && isset( $result['distance_km'], $result['duration_min'], $result['source'] ) ) ? $result : $estimate;
	}

	/** @return array{distance_km: float, duration_min: float, source: string} */
	public static function fallback_estimate( $lat1, $lng1, $lat2, $lng2 ) {
		$km = self::haversine_km( $lat1, $lng1, $lat2, $lng2 );

		return array(
			'distance_km'  => round( $km, 2 ),
			'duration_min' => round( ( $km / 40 ) * 60, 1 ), // rough 40km/h city-average estimate.
			'source'       => 'haversine_fallback',
		);
	}
}
