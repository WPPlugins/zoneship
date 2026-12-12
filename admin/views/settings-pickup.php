<?php
/**
 * @var array  $pickups
 * @var string $notice  Error message from the last save/delete, if any.
 */
// Template file, included from inside a function (wc_get_template / include): its variables are local, not globals.
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$is_premium = ZoneShip_Core::is_premium();
$edit_id        = isset( $_GET['pickup_id'] ) ? absint( $_GET['pickup_id'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
$editing_pickup = $edit_id ? zoneship()->pickup->get_pickup( $edit_id ) : null;

if ( ! empty( $notice ) ) {
	echo '<div class="notice notice-error"><p>' . esc_html( $notice ) . '</p></div>';
}
?>
<div class="zoneship-admin-panel">

	<?php if ( ! $is_premium ) : ?>
		<p class="description">
			<?php
			esc_html_e( 'Free version: pickup locations are listed on checkout without an interactive map. Upgrade to ZoneShip Premium for a map + directions on checkout.', 'zoneship' );
			echo ' ' . ZoneShip_Core::upgrade_button(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped inside.
			?>
		</p>
	<?php endif; ?>

	<table class="widefat striped zoneship-table">
		<thead>
			<tr>
				<th><?php esc_html_e( 'Name', 'zoneship' ); ?></th>
				<th><?php esc_html_e( 'Address', 'zoneship' ); ?></th>
				<th><?php esc_html_e( 'Hours', 'zoneship' ); ?></th>
				<th><?php esc_html_e( 'Status', 'zoneship' ); ?></th>
				<th></th>
			</tr>
		</thead>
		<tbody>
			<?php if ( empty( $pickups ) ) : ?>
				<tr><td colspan="5"><?php esc_html_e( 'No pickup locations yet.', 'zoneship' ); ?></td></tr>
			<?php endif; ?>
			<?php foreach ( $pickups as $pickup ) : ?>
				<tr>
					<td><?php echo esc_html( $pickup['name'] ); ?></td>
					<td><?php echo esc_html( $pickup['address'] ); ?></td>
					<td><?php echo esc_html( $pickup['hours'] ); ?></td>
					<td><?php echo $pickup['enabled'] ? esc_html__( 'Enabled', 'zoneship' ) : esc_html__( 'Disabled', 'zoneship' ); ?></td>
					<td>
						<a href="<?php echo esc_url( add_query_arg( array( 'pickup_id' => (int) $pickup['id'] ) ) ); ?>"><?php esc_html_e( 'Edit', 'zoneship' ); ?></a>
						&nbsp;|&nbsp;
						<span class="zoneship-inline-form" data-zoneship-action="zoneship_delete_pickup" data-zoneship-confirm="<?php echo esc_attr__( 'Delete this pickup location?', 'zoneship' ); ?>">
							<input type="hidden" name="action" value="zoneship_delete_pickup" />
							<input type="hidden" name="pickup_id" value="<?php echo esc_attr( $pickup['id'] ); ?>" />
							<?php wp_nonce_field( 'zoneship_delete_pickup' ); ?>
							<button type="button" class="button-link-delete zoneship-submit">
								<?php esc_html_e( 'Delete', 'zoneship' ); ?>
							</button>
						</span>
					</td>
				</tr>
			<?php endforeach; ?>
		</tbody>
	</table>

	<h3>
		<?php echo $editing_pickup ? esc_html__( 'Edit Pickup Location', 'zoneship' ) : esc_html__( 'Add New Pickup Location', 'zoneship' ); ?>
	</h3>

		<div class="zoneship-form" data-zoneship-action="zoneship_save_pickup">
			<input type="hidden" name="action" value="zoneship_save_pickup" />
			<input type="hidden" name="pickup_id" value="<?php echo esc_attr( $editing_pickup ? $editing_pickup['id'] : 0 ); ?>" />
			<?php wp_nonce_field( 'zoneship_save_pickup' ); ?>

			<table class="form-table">
				<tr>
					<th><label for="name"><?php esc_html_e( 'Location name', 'zoneship' ); ?></label></th>
					<td><input type="text" name="name" id="name" class="regular-text" required
						value="<?php echo esc_attr( $editing_pickup['name'] ?? '' ); ?>" /></td>
				</tr>
				<tr>
					<th><label for="address"><?php esc_html_e( 'Address', 'zoneship' ); ?></label></th>
					<td><textarea name="address" id="address" rows="2" class="large-text" required><?php echo esc_textarea( $editing_pickup['address'] ?? '' ); ?></textarea></td>
				</tr>
				<tr>
					<th><label for="lat"><?php esc_html_e( 'Latitude (Premium map)', 'zoneship' ); ?></label></th>
					<td><input type="number" step="any" min="-90" max="90" name="lat" id="lat" class="regular-text"
						value="<?php echo esc_attr( $editing_pickup['lat'] ?? '' ); ?>" /></td>
				</tr>
				<tr>
					<th><label for="lng"><?php esc_html_e( 'Longitude (Premium map)', 'zoneship' ); ?></label></th>
					<td><input type="number" step="any" min="-180" max="180" name="lng" id="lng" class="regular-text"
						value="<?php echo esc_attr( $editing_pickup['lng'] ?? '' ); ?>" /></td>
				</tr>
				<tr>
					<th><label for="hours"><?php esc_html_e( 'Business hours', 'zoneship' ); ?></label></th>
					<td><input type="text" name="hours" id="hours" class="regular-text"
						placeholder="<?php esc_attr_e( 'Mon-Fri 09:00-18:00', 'zoneship' ); ?>"
						value="<?php echo esc_attr( $editing_pickup['hours'] ?? '' ); ?>" /></td>
				</tr>
				<tr>
					<th><label for="sort_order"><?php esc_html_e( 'Sort order', 'zoneship' ); ?></label></th>
					<td><input type="number" name="sort_order" id="sort_order" class="small-text"
						value="<?php echo esc_attr( $editing_pickup['sort_order'] ?? 0 ); ?>" /></td>
				</tr>
				<tr>
					<th><label for="enabled"><?php esc_html_e( 'Enabled', 'zoneship' ); ?></label></th>
					<td><input type="checkbox" name="enabled" id="enabled" value="1"
						<?php checked( isset( $editing_pickup['enabled'] ) ? (bool) $editing_pickup['enabled'] : true ); ?> /></td>
				</tr>
			</table>

			<p class="submit">
				<button type="button" class="button button-primary zoneship-submit">
					<?php echo $editing_pickup ? esc_html__( 'Update Location', 'zoneship' ) : esc_html__( 'Add Location', 'zoneship' ); ?>
				</button>
			</p>
		</div>
</div>
