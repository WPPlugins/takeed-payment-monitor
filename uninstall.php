<?php
/**
 * Removes the findings table, the options and the scheduled actions when the plugin is deleted. Nothing else:
 * orders, statuses, stock and refunds were never changed by this plugin.
 *
 * @package TakeedPaymentMonitor
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

/**
 * Removes the data of the current site.
 */
function takpm_uninstall_site() {
	global $wpdb;
	foreach ( array( 'takpm_scan_start', 'takpm_scan_batch', 'takpm_digest' ) as $takpm_hook ) {
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( $takpm_hook, array(), 'takpm' );
		}
		wp_clear_scheduled_hook( $takpm_hook );
	}
	// WooCommerce inactive: Action Scheduler is not loaded, remove the pending actions from its table directly.
	if ( ! function_exists( 'as_unschedule_all_actions' ) ) {
		$takpm_actions = $wpdb->prefix . 'actionscheduler_actions';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- one-time cleanup at uninstall.
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $takpm_actions ) ) ) === $takpm_actions ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- one-time cleanup at uninstall.
			$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE hook IN (%s, %s, %s) AND status = %s', $takpm_actions, 'takpm_scan_start', 'takpm_scan_batch', 'takpm_digest', 'pending' ) );
		}
	}
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.DirectDatabaseQuery.SchemaChange -- uninstall removes the plugin's own table.
	$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $wpdb->prefix . 'takpm_findings' ) );
	foreach ( array( 'takpm_settings', 'takpm_db_version', 'takpm_scan', 'takpm_scan_interval', 'takpm_digest_last' ) as $takpm_option ) {
		delete_option( $takpm_option );
	}
}

if ( is_multisite() ) {
	foreach ( get_sites( array( 'fields' => 'ids' ) ) as $takpm_blog_id ) {
		switch_to_blog( $takpm_blog_id );
		takpm_uninstall_site();
		restore_current_blog();
	}
} else {
	takpm_uninstall_site();
}
