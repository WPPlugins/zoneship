<?php
/**
 * Distance-based delivery map widget: geolocation button, map canvas
 * (populated by checkout-map.js with the A/B markers + polyline + service
 * area overlay), distance/duration readout, and the out-of-area warning.
 * A plain address text field still exists in the standard billing form
 * above this — the map is a convenience layer, not a hard dependency.
 *
 * The pin position is never posted with the form: it is sent to the server
 * by AJAX as it changes and stored in the WooCommerce session, which is
 * what the shipping method reads.
 */
// Template file, included from inside a function (wc_get_template / include): its variables are local, not globals.
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
?>
<div class="zoneship-map-widget">
	<button type="button" id="zoneship-locate-btn" class="button zoneship-locate-btn">
		<?php esc_html_e( 'Use my location', 'zoneship' ); ?>
	</button>

	<p class="zoneship-map-widget__hint">
		<?php esc_html_e( 'Click the map where you want the delivery — a pin is placed there (drag it to fine-tune). Alternatively, type into the address field above or press "Use my location".', 'zoneship' ); ?>
	</p>

	<div id="zoneship-map-canvas" class="zoneship-map-canvas"></div>

	<p id="zoneship-road-measure-note" class="zoneship-map-widget__hint zoneship-hidden">
		<?php esc_html_e( 'Note: the delivery boundary is checked by real road distance — the circle on the map is only an approximation.', 'zoneship' ); ?>
	</p>

	<div id="zoneship-distance-info" class="zoneship-distance-info zoneship-hidden">
		<span class="zoneship-distance-info__distance"></span>
		<span class="zoneship-distance-info__source"></span>
		<span class="zoneship-distance-info__free zoneship-hidden"></span>
	</div>

	<div id="zoneship-area-warning" class="zoneship-area-warning zoneship-hidden" role="alert">
		<?php esc_html_e( 'Sorry, this location is outside our delivery area.', 'zoneship' ); ?>
	</div>
</div>
