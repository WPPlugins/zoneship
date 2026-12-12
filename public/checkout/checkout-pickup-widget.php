<?php
/**
 * Store-pickup widget: pickup location picker + address/hours detail +
 * navigation-app deep links (Google Maps, Waze, Yandex, generic geo:) for
 * whichever location is currently selected. All rendering after the
 * <select> is filled in by public/assets/js/checkout-map.js once a location
 * is chosen — this template only needs to exist when at least one pickup
 * location is configured.
 *
 * @var array $pickups Enabled pickup locations.
 */
// Template file, included from inside a function (wc_get_template / include): its variables are local, not globals.
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( empty( $pickups ) ) {
	echo '<p class="zoneship-pickup-widget__empty">' . esc_html__( 'No pickup locations are configured at the moment.', 'zoneship' ) . '</p>';
	return;
}
?>
<div class="zoneship-pickup-widget">
	<p class="form-row form-row-wide">
		<label for="zoneship_pickup_location">
			<?php esc_html_e( 'Pickup location', 'zoneship' ); ?> <span class="required">*</span>
		</label>
		<select name="zoneship_pickup_location" id="zoneship_pickup_location" class="zoneship-pickup-select select">
			<option value=""><?php esc_html_e( '— Choose a location —', 'zoneship' ); ?></option>
			<?php foreach ( $pickups as $pickup ) : ?>
				<option value="<?php echo esc_attr( $pickup['id'] ); ?>">
					<?php echo esc_html( $pickup['name'] ); ?>
				</option>
			<?php endforeach; ?>
		</select>
	</p>

	<div class="zoneship-pickup-details"></div>
	<div class="zoneship-pickup-map-preview"></div>
	<div class="zoneship-pickup-nav-buttons"></div>
</div>
