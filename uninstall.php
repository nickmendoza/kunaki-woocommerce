<?php
defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

// Read this before the options below are deleted.
$kunaki_wc_delete_data = 'yes' === get_option( 'kunaki_wc_delete_data_on_uninstall', 'no' );

delete_option( 'kunaki_wc_user_id' );
delete_option( 'kunaki_wc_password' );
delete_option( 'kunaki_wc_mode' );
delete_option( 'kunaki_wc_debug_log' );
delete_option( 'kunaki_wc_sync_interval' );
delete_option( 'kunaki_wc_decrypt_failed' );
delete_option( 'kunaki_wc_max_retries' );
delete_option( 'kunaki_wc_circuit_breaker' );
delete_option( 'kunaki_wc_circuit_threshold' );
delete_option( 'kunaki_wc_circuit_cooldown' );
delete_option( 'kunaki_wc_delete_data_on_uninstall' );
delete_option( 'kunaki_wc_alerts_enabled' );
delete_option( 'kunaki_wc_alert_email_enabled' );
delete_option( 'kunaki_wc_alert_email_address' );
delete_option( 'kunaki_wc_alert_slack_enabled' );
delete_option( 'kunaki_wc_alert_slack_webhook' );
delete_option( 'kunaki_wc_alert_outage_open' );
delete_option( 'kunaki_wc_catch_up_notice' );
delete_option( 'kunaki_wc_catch_up_unreported' );

wp_clear_scheduled_hook( 'kunaki_wc_sync_order_status' );
wp_clear_scheduled_hook( 'kunaki_wc_retry_failed_orders' );

// What the update checker keeps: when it last asked GitHub and what it found.
// It is stored network-wide on multisite, hence the site option. The library
// removes its own cron job at deactivation; this covers one that never ran.
delete_site_option( 'external_updates-kunaki-woocommerce' );
delete_site_transient( 'puc_manual_check_errors-kunaki-woocommerce' );
wp_clear_scheduled_hook( 'puc_cron_check_updates-kunaki-woocommerce' );

// Pending background submissions and alerts (Action Scheduler ships with WooCommerce).
if ( function_exists( 'as_unschedule_all_actions' ) ) {
	// Hook only: passed a group as well, this would only cancel jobs with no args.
	as_unschedule_all_actions( 'kunaki_wc_submit_order' );
	as_unschedule_all_actions( 'kunaki_wc_send_alert' );
}

global $wpdb;

// Clean up per-order locks. The durable markers, and the record a send that
// died leaves, are order data: they stop an order being submitted twice, so
// they're only removed along with the order data.
$kunaki_wc_patterns = array(
	'_kunaki_lock_',
	'_kunaki_sync_lock_',
);
if ( $kunaki_wc_delete_data ) {
	$kunaki_wc_patterns[] = '_kunaki_submitted_';
	$kunaki_wc_patterns[] = '_kunaki_failed_';
	$kunaki_wc_patterns[] = '_kunaki_sending_';
}
foreach ( $kunaki_wc_patterns as $kunaki_wc_prefix ) {
	$wpdb->query( $wpdb->prepare(
		"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s",
		$wpdb->esc_like( $kunaki_wc_prefix ) . '%'
	) );
}

// Clean up dashboard widget transient.
delete_transient( 'kunaki_dashboard_counts' );

// Clean up Kunaki outage flag used at checkout.
delete_transient( 'kunaki_wc_rates_unavailable' );

// Clean up delivery estimator transient.
delete_transient( 'kunaki_manufacturing_stats' );

// Order history and product links are kept unless the store opted to remove them.
// Without them, reinstalling couldn't track past orders or could resubmit them.
if ( $kunaki_wc_delete_data ) {
	// The records of when the plugin was inactive. Kept by default for the
	// same reason as the durable markers: after a delete and reinstall, orders
	// paid in between are still picked up, and orders that waited through a
	// day or more inactive are still held. A quick delete and reinstall is a
	// short break, which doesn't write the second record again.
	delete_option( 'kunaki_wc_catch_up' );
	delete_option( 'kunaki_wc_catch_up_last_gap' );

	// Clean up order meta (postmeta and HPOS custom order tables).
	$kunaki_wc_order_meta_keys = array(
		'_kunaki_order_id',
		'_kunaki_submitted',
		'_kunaki_fulfillment_error',
		'_kunaki_fulfillment_failed_at',
		'_kunaki_fulfillment_attempts',
		'_kunaki_fulfillment_exhausted',
		'_kunaki_fulfillment_last_error',
		'_kunaki_address_hash',
		'_kunaki_chosen_shipping',
		'_kunaki_needs_shipping',
		'_kunaki_all_items',
		'_kunaki_order_status',
		'_kunaki_tracking_type',
		'_kunaki_tracking_id',
		'_kunaki_sync_note_pending',
		'_kunaki_submitted_at',
		'_kunaki_shipped_at',
	);
	foreach ( $kunaki_wc_order_meta_keys as $kunaki_wc_meta_key ) {
		$wpdb->query( $wpdb->prepare(
			"DELETE FROM {$wpdb->postmeta} WHERE meta_key = %s",
			$kunaki_wc_meta_key
		) );
	}

	// HPOS custom order meta table (if WooCommerce created it).
	$kunaki_wc_hpos_table = $wpdb->prefix . 'wc_orders_meta';
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $kunaki_wc_hpos_table ) ) === $kunaki_wc_hpos_table ) {
		foreach ( $kunaki_wc_order_meta_keys as $kunaki_wc_meta_key ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->query( $wpdb->prepare(
				'DELETE FROM `' . esc_sql( $kunaki_wc_hpos_table ) . '` WHERE meta_key = %s',
				$kunaki_wc_meta_key
			) );
		}
	}

	// Clean up product meta.
	$wpdb->query( $wpdb->prepare(
		"DELETE FROM {$wpdb->postmeta} WHERE meta_key = %s",
		'_kunaki_product_id'
	) );
}

// Clean up transients (shipping rate cache + validation errors).
$kunaki_wc_transient_patterns = array(
	'_transient_kunaki_ship_',
	'_transient_timeout_kunaki_ship_',
	'_transient_kunaki_wc_product_meta_error_',
	'_transient_timeout_kunaki_wc_product_meta_error_',
);
foreach ( $kunaki_wc_transient_patterns as $kunaki_wc_prefix ) {
	$wpdb->query( $wpdb->prepare(
		"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s",
		$wpdb->esc_like( $kunaki_wc_prefix ) . '%'
	) );
}
