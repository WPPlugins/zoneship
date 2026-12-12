<?php
/**
 * Fires on plugin deletion (not deactivation). Only removes data when the
 * admin has explicitly opted in via the "Remove data on uninstall" setting —
 * never delete silently. On multisite every site is checked for its own
 * opt-in and cleaned individually.
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

require_once __DIR__ . '/includes/uninstall-cleanup.php';

zoneship_uninstall_cleanup();
