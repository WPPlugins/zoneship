<?php
// Pickup locations live in the plugin's own table (wp_zoneship_pickups): no
// WordPress API exists for it, so direct $wpdb calls are required. Reads are
// cached in the object cache (group "zoneship") and flushed on every write.
// The table name comes from $wpdb->prefix only, never from user input.
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Pickup locations: CRUD only. Rendering on checkout and the
 * map widget live in ZoneShip_Checkout.
 */
class ZoneShip_Pickup {

	public static function table_name() {
		global $wpdb;
		return $wpdb->prefix . 'zoneship_pickups';
	}

	public static function create_table() {
		global $wpdb;
		$table_name      = self::table_name();
		$charset_collate = $wpdb->get_charset_collate();

		$sql = "CREATE TABLE {$table_name} (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			name VARCHAR(191) NOT NULL,
			address TEXT NOT NULL,
			lat DECIMAL(10,7) NOT NULL DEFAULT 0,
			lng DECIMAL(10,7) NOT NULL DEFAULT 0,
			hours VARCHAR(255) NOT NULL DEFAULT '',
			enabled TINYINT(1) NOT NULL DEFAULT 1,
			sort_order INT NOT NULL DEFAULT 0,
			created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
			PRIMARY KEY  (id)
		) {$charset_collate};";

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta( $sql );
	}

	public function get_pickups( $enabled_only = false ) {
		global $wpdb;
		$table     = self::table_name();
		$cache_key = $enabled_only ? 'pickups_enabled' : 'pickups_all';
		$cached    = wp_cache_get( $cache_key, 'zoneship' );
		if ( is_array( $cached ) ) {
			return $cached;
		}

		if ( $enabled_only ) {
			$rows = $wpdb->get_results(
				$wpdb->prepare( "SELECT * FROM {$table} WHERE enabled = %d ORDER BY sort_order ASC, id ASC", 1 ),
				ARRAY_A
			);
		} else {
			$rows = $wpdb->get_results( "SELECT * FROM {$table} ORDER BY sort_order ASC, id ASC", ARRAY_A );
		}

		$rows = $rows ? $rows : array();
		wp_cache_set( $cache_key, $rows, 'zoneship' );

		return $rows;
	}

	/** Drop cached pickup lists after a write. */
	private static function flush_cache() {
		wp_cache_delete( 'pickups_enabled', 'zoneship' );
		wp_cache_delete( 'pickups_all', 'zoneship' );
	}

	public function get_pickup( $id ) {
		global $wpdb;
		$table = self::table_name();
		return $wpdb->get_row(
			$wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", $id ),
			ARRAY_A
		);
	}

	public function count_pickups() {
		global $wpdb;
		$table = self::table_name();
		return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table}" );
	}

	public function save_pickup( $data, $id = 0 ) {
		global $wpdb;
		$table = self::table_name();

		$row = array(
			'name'       => sanitize_text_field( $data['name'] ),
			'address'    => sanitize_textarea_field( $data['address'] ),
			'lat'        => isset( $data['lat'] ) ? (float) $data['lat'] : 0,
			'lng'        => isset( $data['lng'] ) ? (float) $data['lng'] : 0,
			'hours'      => isset( $data['hours'] ) ? sanitize_text_field( $data['hours'] ) : '',
			'enabled'    => empty( $data['enabled'] ) ? 0 : 1,
			'sort_order' => isset( $data['sort_order'] ) ? (int) $data['sort_order'] : 0,
		);

		$formats = array( '%s', '%s', '%f', '%f', '%s', '%d', '%d' );

		if ( $id > 0 ) {
			$wpdb->update( $table, $row, array( 'id' => $id ), $formats, array( '%d' ) );
			self::flush_cache();
			ZoneShip_Core::bust_shipping_cache();
			return $id;
		}

		$wpdb->insert( $table, $row, $formats );
		self::flush_cache();
		ZoneShip_Core::bust_shipping_cache();
		return (int) $wpdb->insert_id;
	}

	public function delete_pickup( $id ) {
		global $wpdb;
		$table  = self::table_name();
		$result = $wpdb->delete( $table, array( 'id' => $id ), array( '%d' ) );
		self::flush_cache();
		ZoneShip_Core::bust_shipping_cache();
		return $result;
	}
}
