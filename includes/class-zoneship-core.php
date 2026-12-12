<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Plugin bootstrap: activation/schema, module loading, shipping method
 * registration and i18n. Everything else lives in its own class.
 */
class ZoneShip_Core {

	private static $instance = null;

	public $pickup;
	public $settings;

	/** @var ZoneShip_Premium|null Loaded only in the Premium build (or with ZONESHIP_FORCE_PREMIUM in dev). */
	public $premium = null;

	/** @var bool Whether the Premium module is loaded (see is_premium()). */
	private static $premium_active = false;

	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	private function __construct() {
		$this->includes();
		$this->init_hooks();
	}

	private function includes() {
		require_once ZONESHIP_PATH . 'includes/class-zoneship-pickup.php';
		require_once ZONESHIP_PATH . 'includes/class-zoneship-geo-helper.php';
		require_once ZONESHIP_PATH . 'includes/class-zoneship-pricing-engine.php';
		require_once ZONESHIP_PATH . 'includes/class-zoneship-settings.php';
		require_once ZONESHIP_PATH . 'includes/class-zoneship-shipping-method.php';
		require_once ZONESHIP_PATH . 'includes/class-zoneship-ajax.php';
		require_once ZONESHIP_PATH . 'includes/class-zoneship-order-meta.php';
		require_once ZONESHIP_PATH . 'includes/class-zoneship-checkout.php';
		require_once ZONESHIP_PATH . 'includes/class-zoneship-privacy.php';

		$this->pickup   = new ZoneShip_Pickup();
		$this->settings = new ZoneShip_Settings();

		// The premium/ directory only exists in the Premium zip (build.sh
		// strips it from the Free one) — and in the source tree, where
		// ZONESHIP_FORCE_PREMIUM can switch it on for development.
		$premium_file = ZONESHIP_PATH . 'premium/class-zoneship-premium.php';
		$forced       = defined( 'ZONESHIP_FORCE_PREMIUM' ) && ZONESHIP_FORCE_PREMIUM;

		// Premium zip: the license gate lives in premium/license.php.
		$unlocked = function_exists( 'zoneship_premium_unlocked' ) && zoneship_premium_unlocked();

		if ( ( $forced || $unlocked ) && is_readable( $premium_file ) ) {
			require_once $premium_file;
			self::$premium_active = true;
			$this->premium        = new ZoneShip_Premium();
		}
	}

	private function init_hooks() {
		add_action( 'init', array( $this, 'maybe_upgrade' ), 5 );
		add_filter( 'woocommerce_shipping_methods', array( $this, 'register_shipping_methods' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( ZONESHIP_FILE ), array( $this, 'plugin_action_links' ) );

		new ZoneShip_Ajax();
		new ZoneShip_Order_Meta();
		new ZoneShip_Checkout();
		new ZoneShip_Privacy();
	}

	/** "Settings" link on the Plugins screen. */
	public function plugin_action_links( $links ) {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return $links;
		}

		$url = admin_url( 'admin.php?page=wc-settings&tab=shipping&section=' . ZoneShip_Settings::SECTION_MAIN );
		array_unshift( $links, '<a href="' . esc_url( $url ) . '">' . esc_html__( 'Settings', 'zoneship' ) . '</a>' );

		if ( ! self::is_premium() ) {
			$upgrade = self::upgrade_link();
			$links[] = '<a href="' . esc_url( $upgrade['url'] ) . '" class="zoneship-upgrade-link" target="_blank" rel="noopener noreferrer">' . esc_html( $upgrade['label'] ) . '</a>';
		}

		return $links;
	}

	/**
	 * "Upgrade to Premium" button for Free-build teasers. Empty on Premium.
	 *
	 * @param string $class Extra CSS class.
	 */
	public static function upgrade_button( $class = '' ) {
		if ( self::is_premium() ) {
			return '';
		}

		$upgrade = self::upgrade_link();

		return sprintf(
			'<a href="%1$s" class="button button-small zoneship-upgrade-button %2$s" target="_blank" rel="noopener noreferrer">%3$s</a>',
			esc_url( $upgrade['url'] ),
			esc_attr( $class ),
			esc_html( $upgrade['label'] )
		);
	}

	/**
	 * Target and label of the "Upgrade to Premium" links. The Premium zip
	 * turns them into "Activate license" until the site is activated
	 * (filter `zoneship_upgrade_link`).
	 *
	 * @return array { url, label }
	 */
	private static function upgrade_link() {
		$default = array(
			'url'   => ZONESHIP_PREMIUM_URL,
			'label' => __( 'Upgrade to Premium', 'zoneship' ),
		);
		$link    = apply_filters( 'zoneship_upgrade_link', $default );

		return ( is_array( $link ) && ! empty( $link['url'] ) && ! empty( $link['label'] ) ) ? $link : $default;
	}

	public function register_shipping_methods( $methods ) {
		$methods['zoneship_distance'] = 'ZoneShip_Shipping_Distance';
		$methods['zoneship_regional'] = 'ZoneShip_Shipping_Regional';
		$methods['zoneship_pickup']   = 'ZoneShip_Pickup_Method';
		return $methods;
	}

	/**
	 * Whether the Premium module is loaded. The Premium zip (built by
	 * build.sh, sold through Freemius) loads it once the site's license is
	 * activated (premium/license.php). The Free (WordPress.org) zip has no
	 * premium/ code at all, so nothing — not even ZONESHIP_FORCE_PREMIUM —
	 * can unlock it.
	 *
	 * ZONESHIP_FORCE_PREMIUM is a local-development-only switch for the
	 * source tree (which does contain premium/). Never define it on a
	 * production site.
	 */
	public static function is_premium() {
		return self::$premium_active;
	}

	/**
	 * WooCommerce caches computed package shipping rates keyed by a hash
	 * that includes WC_Cache_Helper's "shipping" transient version. Pickup
	 * locations live in our own table, outside WooCommerce's native
	 * shipping-zone save flow, so nothing tells WooCommerce those cached
	 * rates are stale when an admin edits one. Bumping the version here
	 * forces every shopper's next rate calculation to run fresh.
	 */
	public static function bust_shipping_cache() {
		if ( class_exists( 'WC_Cache_Helper' ) ) {
			WC_Cache_Helper::get_transient_version( 'shipping', true );
		}
	}

	/**
	 * Client IP for rate limiting. REMOTE_ADDR is the only value that
	 * cannot be spoofed, but behind a CDN/reverse proxy it is the proxy's
	 * address and every shopper would share one bucket. A site owner who
	 * runs behind a trusted proxy can name the header to use by defining
	 * ZONESHIP_TRUSTED_PROXY_HEADER (e.g. 'HTTP_CF_CONNECTING_IP' or
	 * 'HTTP_X_FORWARDED_FOR') in wp-config.php; it is never read otherwise.
	 */
	public static function get_client_ip() {
		$ip = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';

		if ( defined( 'ZONESHIP_TRUSTED_PROXY_HEADER' ) && ZONESHIP_TRUSTED_PROXY_HEADER && ! empty( $_SERVER[ ZONESHIP_TRUSTED_PROXY_HEADER ] ) ) {
			$forwarded = sanitize_text_field( wp_unslash( $_SERVER[ ZONESHIP_TRUSTED_PROXY_HEADER ] ) );
			// X-Forwarded-For may be a list; the first entry is the client.
			$first = trim( explode( ',', $forwarded )[0] );
			if ( filter_var( $first, FILTER_VALIDATE_IP ) ) {
				$ip = $first;
			}
		}

		return filter_var( $ip, FILTER_VALIDATE_IP ) ? $ip : '';
	}

	/* ---------------------------------------------------------------- */
	/* Activation / schema                                               */
	/* ---------------------------------------------------------------- */

	public static function activate( $network_wide = false ) {
		require_once ZONESHIP_PATH . 'includes/class-zoneship-pickup.php';

		if ( $network_wide && is_multisite() ) {
			foreach ( get_sites(
				array(
					'fields' => 'ids',
					'number' => 0,
				)
			) as $blog_id ) {
				switch_to_blog( $blog_id );
				self::install_site();
				restore_current_blog();
			}
			return;
		}

		self::install_site();
	}

	/**
	 * Creates the table on a site created after network activation.
	 *
	 * @param WP_Site $site
	 */
	public static function on_new_site( $site ) {
		if ( ! function_exists( 'is_plugin_active_for_network' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		if ( ! is_plugin_active_for_network( plugin_basename( ZONESHIP_FILE ) ) ) {
			return;
		}
		require_once ZONESHIP_PATH . 'includes/class-zoneship-pickup.php';
		switch_to_blog( (int) $site->blog_id );
		self::install_site();
		restore_current_blog();
	}

	private static function install_site() {
		ZoneShip_Pickup::create_table();
		update_option( 'zoneship_db_version', ZONESHIP_VERSION );
	}

	/**
	 * Plugin updates never fire the activation hook, so schema changes are
	 * applied here by comparing the stored DB version on every load.
	 * dbDelta() is idempotent, which keeps this safe to run once per
	 * version bump.
	 */
	public function maybe_upgrade() {
		if ( get_option( 'zoneship_db_version' ) === ZONESHIP_VERSION ) {
			return;
		}
		self::install_site();
		self::bust_shipping_cache();
	}

	public static function deactivate() {
		// Intentionally no destructive cleanup on deactivation — only
		// uninstall.php (opt-in) removes data.
	}
}
