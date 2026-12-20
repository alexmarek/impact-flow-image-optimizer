<?php
/**
 * Remove the plugin's settings when it is deleted.
 *
 * This deliberately KEEPS two kinds of post meta:
 *
 * - `_ifio_backup`: the record that lets an optimised image be restored. The
 *   plugin is often updated by deleting it and uploading the new version, which
 *   runs this file. Dropping the records then would strand every restore.
 * - `_ifio_decorative`: an editor's decision that an image is decorative. That
 *   is content, not plugin state.
 *
 * @package ImpactFlow_Image_Optimizer
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

/**
 * Clean one site.
 */
function ifio_uninstall_site(): void {
	global $wpdb;

	delete_option( 'impactflow_image_optimizer_settings' );
	delete_post_meta_by_key( '_ifio_result' );

	// Locks left behind by a killed run.
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- One-off cleanup of lock options on uninstall.
	$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( 'ifio_' ) . '%' . $wpdb->esc_like( '.lock' ) ) );
}

if ( is_multisite() ) {
	foreach ( get_sites( array( 'number' => 0, 'fields' => 'ids' ) ) as $ifio_site_id ) {
		switch_to_blog( (int) $ifio_site_id );
		ifio_uninstall_site();
		restore_current_blog();
	}
} else {
	ifio_uninstall_site();
}
