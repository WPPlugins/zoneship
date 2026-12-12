<?php
/**
 * Data removal on plugin deletion, shared by both builds:
 * - Free (WordPress.org) zip: called from uninstall.php.
 * - Premium zip: has no uninstall.php (Freemius requires its own uninstall
 *   hook instead, so it can report the uninstall and free the license slot);
 *   premium/license.php calls this from Freemius's `after_uninstall` action.
 *
 * Only removes data when the admin opted in via "Remove data on uninstall" —
 * never delete silently. On multisite every site is checked for its own
 * opt-in and cleaned individually.
 *
 * @package ZoneShip
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

function zoneship_uninstall_site() {
	global $wpdb;

	if ( 'yes' !== get_option( 'zoneship_remove_data_on_uninstall', 'no' ) ) {
		return;
	}

	$pickups_table = $wpdb->prefix . 'zoneship_pickups';
	// Uninstall only: drop the plugin's own table (name from $wpdb->prefix, no user input).
	$wpdb->query( "DROP TABLE IF EXISTS `{$pickups_table}`" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, PluginCheck.Security.DirectDB.UnescapedDBParameter

	$option_keys = array(
		'zoneship_db_version',
		'zoneship_remove_data_on_uninstall',
		'zoneship_store_address',
		'zoneship_store_lat',
		'zoneship_store_lng',
		'zoneship_google_maps_api_key',
		'zoneship_server_api_key',
		'zoneship_google_map_id',
		'zoneship_boundary_type',
		'zoneship_radius_measure',
		'zoneship_boundary_radius_km',
		'zoneship_boundary_polygon_json',
		'zoneship_outside_enabled',
		'zoneship_outside_base_cost',
		'zoneship_outside_price_per_km',
		'zoneship_outside_max_charge',
		'zoneship_pin_address_max_km',
		'zoneship_pricing_mode',
		'zoneship_simple_base_cost',
		'zoneship_simple_price_per_km',
		'zoneship_distance_unit',
		'zoneship_tiered_rules_json',
		'zoneship_min_charge',
		'zoneship_max_charge',
		'zoneship_free_shipping_threshold',
		'zoneship_decimal_places',
		'zoneship_regional_price',
		'zoneship_regional_region_list',
		'zoneship_regional_disabled_gateways',
		'zoneship_pickup_source',
		// Legacy options from earlier versions (zoneship_license: license
		// activation, removed in 2.2.1), kept here so upgrading-then-
		// uninstalling still cleans up fully.
		'zoneship_license',
		'zoneship_settings',
	);

	foreach ( $option_keys as $option_key ) {
		delete_option( $option_key );
	}

	// Cached distance lookups, geocodes, rate-limit buckets and admin
	// notices (options-table transients; an object cache expires its own).
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- bulk transient cleanup on uninstall, no API for LIKE deletes.
	$wpdb->query(
		$wpdb->prepare(
			"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s",
			$wpdb->esc_like( '_transient_zoneship_' ) . '%',
			$wpdb->esc_like( '_transient_timeout_zoneship_' ) . '%'
		)
	);
}

/**
 * Whether another ZoneShip copy (Free or Premium, in another folder) is still
 * installed — then its settings and pickups are still in use and must stay.
 */
function zoneship_other_copy_installed() {
	$this_dir = basename( dirname( __DIR__ ) );

	foreach ( (array) glob( WP_PLUGIN_DIR . '/*/zoneship.php' ) as $main_file ) {
		if ( basename( dirname( $main_file ) ) !== $this_dir ) {
			return true;
		}
	}

	return false;
}

/** Runs zoneship_uninstall_site() for this site, or for every site on multisite. */
function zoneship_uninstall_cleanup() {
	if ( zoneship_other_copy_installed() ) {
		return;
	}

	if ( is_multisite() ) {
		foreach ( get_sites(
			array(
				'fields' => 'ids',
				'number' => 0,
			)
		) as $zoneship_blog_id ) {
			switch_to_blog( $zoneship_blog_id );
			zoneship_uninstall_site();
			restore_current_blog();
		}
	} else {
		zoneship_uninstall_site();
	}
}
