<?php
/**
 * The 3-card method selector. The cards are a custom skin drawn on top of
 * WooCommerce's native shipping-method radios (rendered separately inside
 * the order review table) — see assets/js/checkout-method-switcher.js for
 * how a card click drives the underlying radio input.
 *
 * @var array $pickups     Enabled pickup locations (may be empty).
 * @var bool  $show_pickup Whether the ZoneShip pickup option is offered.
 */
// Template file, included from inside a function (wc_get_template / include): its variables are local, not globals.
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$show_pickup  = ! isset( $show_pickup ) || $show_pickup;
$pickup_label = ! empty( $pickups ) ? __( 'Store pickup', 'zoneship' ) : __( 'Store pickup (unavailable)', 'zoneship' );
?>
<div id="zoneship-method-selector" class="zoneship-method-selector">
	<h3 class="zoneship-method-selector__title"><?php esc_html_e( 'Delivery method', 'zoneship' ); ?></h3>

	<div class="zoneship-method-cards">
		<div class="zoneship-method-card" data-method="zoneship_distance" role="button" tabindex="0">
			<div class="zoneship-method-card__header"><?php esc_html_e( 'Delivery', 'zoneship' ); ?></div>
			<div class="zoneship-method-card__price" data-price-for="zoneship_distance">&nbsp;</div>
		</div>
		<div class="zoneship-method-card" data-method="zoneship_regional" role="button" tabindex="0">
			<div class="zoneship-method-card__header"><?php esc_html_e( 'Regional', 'zoneship' ); ?></div>
			<div class="zoneship-method-card__price" data-price-for="zoneship_regional">&nbsp;</div>
		</div>
		<?php if ( $show_pickup ) : ?>
		<div class="zoneship-method-card" data-method="zoneship_pickup" role="button" tabindex="0">
			<div class="zoneship-method-card__header"><?php echo esc_html( $pickup_label ); ?></div>
			<div class="zoneship-method-card__price" data-price-for="zoneship_pickup">&nbsp;</div>
		</div>
		<?php endif; ?>
	</div>

	<div class="zoneship-method-panel" data-panel="zoneship_distance">
		<?php wc_get_template( 'checkout-distance-widget.php', array(), '', ZONESHIP_PATH . 'public/checkout/' ); ?>
	</div>
	<div class="zoneship-method-panel" data-panel="zoneship_regional">
		<?php wc_get_template( 'checkout-regional-fields.php', array(), '', ZONESHIP_PATH . 'public/checkout/' ); ?>
	</div>
	<?php if ( $show_pickup ) : ?>
	<div class="zoneship-method-panel" data-panel="zoneship_pickup">
		<?php wc_get_template( 'checkout-pickup-widget.php', array( 'pickups' => $pickups ), '', ZONESHIP_PATH . 'public/checkout/' ); ?>
	</div>
	<?php endif; ?>
</div>
