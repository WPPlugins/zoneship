<?php
/**
 * "Regional" fields. None of these affect price — the fixed regional cost
 * is applied by ZoneShip_Shipping_Regional regardless of what is chosen
 * here. They are saved purely as informational order meta.
 */
// Template file, included from inside a function (wc_get_template / include): its variables are local, not globals.
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$region_list = ZoneShip_Settings::get_region_list();
?>
<div class="zoneship-regional-fields">
	<p class="form-row form-row-wide">
		<label for="zoneship_regional_region"><?php esc_html_e( 'Region', 'zoneship' ); ?>&nbsp;<span class="required">*</span></label>
		<select name="zoneship_regional_region" id="zoneship_regional_region" class="select">
			<option value=""><?php esc_html_e( '— Choose a region —', 'zoneship' ); ?></option>
			<?php foreach ( $region_list as $region ) : ?>
				<option value="<?php echo esc_attr( $region ); ?>"><?php echo esc_html( $region ); ?></option>
			<?php endforeach; ?>
		</select>
	</p>
	<p class="form-row form-row-wide">
		<label for="zoneship_regional_postcode"><?php esc_html_e( 'Postcode', 'zoneship' ); ?></label>
		<input type="text" class="input-text" name="zoneship_regional_postcode" id="zoneship_regional_postcode" />
	</p>
	<p class="form-row form-row-wide">
		<label for="zoneship_regional_address_detail"><?php esc_html_e( 'Address details', 'zoneship' ); ?></label>
		<textarea name="zoneship_regional_address_detail" id="zoneship_regional_address_detail" class="input-text" rows="3"></textarea>
	</p>
</div>
