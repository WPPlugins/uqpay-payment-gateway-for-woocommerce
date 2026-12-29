<?php
/**
 * UQPAY Payment Gateway Uninstall.
 *
 * Runs when the plugin is deleted (not deactivated) from WordPress admin.
 * Cleans up all plugin options and transients.
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

// Remove gateway settings and the cached payment products.
delete_option( 'woocommerce_uqpay_card_settings' );
delete_option( 'uqpay_payment_products' );
wp_clear_scheduled_hook( 'uqpay_refresh_payment_products' );
if ( function_exists( 'as_unschedule_all_actions' ) ) {
	as_unschedule_all_actions( 'uqpay_check_payment_status' );
}

// Clear auth token and event deduplication transients.
global $wpdb;
// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Cleanup on uninstall; transients API has no wildcard delete.
$wpdb->query(
	$wpdb->prepare(
		"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s",
		'_transient_uqpay_%',
		'_transient_timeout_uqpay_%'
	)
);
