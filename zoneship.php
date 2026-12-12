<?php
/**
 * Plugin Name: ZoneShip
 * Plugin URI: https://zoneship.io
 * Description: Universal delivery zones & pickup locations for WooCommerce — payment-agnostic, zero hardcode. Distance-based delivery with a map, radius/polygon boundary and configurable pricing algorithm, plus regional flat-rate delivery and pickup locations.
 * Version: 2.6.7
 * Author: Zoneship.io
 * Author URI: https://profiles.wordpress.org/luxenllc/
 * Text Domain: zoneship
 * Domain Path: /languages
 * Requires at least: 6.0
 * Requires PHP: 7.4
 * Requires Plugins: woocommerce
 * WC requires at least: 8.0
 * WC tested up to: 11.3
 * License: GPL v2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/*
 * Two ZoneShip copies active at once — e.g. the WordPress.org plugin
 * (folder zoneship/) and ZoneShip Premium as delivered by Freemius (folder
 * zoneship-premium/, which WordPress loads first): only the first one runs;
 * this one stays idle and asks to be deactivated instead of a fatal
 * "cannot redeclare" error.
 */
if ( defined( 'ZONESHIP_FILE' ) ) {
	add_action(
		'admin_notices',
		function () {
			if ( current_user_can( 'activate_plugins' ) ) {
				echo '<div class="notice notice-error"><p>' . esc_html__( 'Two copies of ZoneShip are active (for example ZoneShip and ZoneShip Premium). Only one of them is running — deactivate and delete the other one.', 'zoneship' ) . '</p></div>';
			}
		}
	);
	return;
}

define( 'ZONESHIP_VERSION', '2.6.7' );
define( 'ZONESHIP_FILE', __FILE__ );
define( 'ZONESHIP_PATH', plugin_dir_path( __FILE__ ) );
define( 'ZONESHIP_URL', plugin_dir_url( __FILE__ ) );
// Where "Upgrade to Premium" links point (Free build only). Redirect this page
// to the sales platform once chosen — no plugin release needed.
define( 'ZONESHIP_PREMIUM_URL', 'https://zoneship.io/premium' );

/**
 * Free vs Premium: the Free (WordPress.org) zip has no premium/ code and
 * never contacts any licensing service. The Premium zip (ZONESHIP_PREMIUM_BUILD
 * is added there by build.sh) loads premium/license.php, which activates the
 * site's license through Freemius — see ZoneShip_Core::is_premium().
 */
if ( defined( 'ZONESHIP_PREMIUM_BUILD' ) && is_readable( ZONESHIP_PATH . 'premium/license.php' ) ) {
	require_once ZONESHIP_PATH . 'premium/license.php';
}

require_once ZONESHIP_PATH . 'includes/class-zoneship-core.php';

register_activation_hook( __FILE__, array( 'ZoneShip_Core', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'ZoneShip_Core', 'deactivate' ) );

// Multisite: a site created after network activation needs its own table.
add_action( 'wp_initialize_site', array( 'ZoneShip_Core', 'on_new_site' ), 20 );

/**
 * WooCommerce feature compatibility. Orders are only ever touched through
 * the WC_Order CRUD API, so High-Performance Order Storage is supported.
 * Both the classic (shortcode) checkout and the Cart/Checkout Blocks are
 * supported (Blocks: public/assets/js/checkout-blocks.js).
 */
add_action(
	'before_woocommerce_init',
	function () {
		if ( class_exists( '\Automattic\WooCommerce\Utilities\FeaturesUtil' ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', __FILE__, true );
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', __FILE__, true );
		}
	}
);

/**
 * Boot the plugin once all plugins are loaded so we can safely detect
 * WooCommerce and bail out gracefully if it's missing.
 */
function zoneship_init() {
	if ( ! class_exists( 'WooCommerce' ) ) {
		add_action( 'admin_notices', 'zoneship_missing_woocommerce_notice' );
		return;
	}

	ZoneShip_Core::instance();
}
add_action( 'plugins_loaded', 'zoneship_init' );

/**
 * Access the running ZoneShip_Core instance (pickup, settings modules).
 */
function zoneship() {
	return ZoneShip_Core::instance();
}

function zoneship_missing_woocommerce_notice() {
	if ( ! current_user_can( 'activate_plugins' ) ) {
		return;
	}
	echo '<div class="notice notice-error"><p>' .
		esc_html__( 'ZoneShip requires WooCommerce to be installed and active.', 'zoneship' ) .
		'</p></div>';
}
