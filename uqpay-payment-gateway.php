<?php
/**
 * Plugin Name: UQPAY Payment Gateway for WooCommerce
 * Description: Accept credit/debit card payments on your WooCommerce store via UQPAY. Supports 3D Secure (3DS) authentication.
 * Version: 1.2.1
 * Author: UQPAY
 * Author URI: https://www.uqpay.com
 * License: GPLv2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: uqpay-payment-gateway-for-woocommerce
 * Domain Path: /languages
 * Requires at least: 5.8
 * Requires PHP: 7.4
 * Requires Plugins: woocommerce
 * WC requires at least: 7.0
 * WC tested up to: 11.3
 */

defined( 'ABSPATH' ) || exit;

// Plugin constants.
define( 'UQPAY_PLUGIN_VERSION', '1.2.1' );
define( 'UQPAY_PLUGIN_FILE', __FILE__ );
define( 'UQPAY_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'UQPAY_PLUGIN_URL', plugin_dir_url( __FILE__ ) );
define( 'UQPAY_PLUGIN_BASENAME', plugin_basename( __FILE__ ) );

// API Base URLs.
define( 'UQPAY_API_SANDBOX_URL', 'https://api-sandbox.uqpaytech.com/api' );
define( 'UQPAY_API_LIVE_URL', 'https://api.uqpay.com/api' );

// Hosted Checkout Portal URLs.
define( 'UQPAY_CHECKOUT_SANDBOX_URL', 'https://checkout-sandbox.uqpaytech.com' );
define( 'UQPAY_CHECKOUT_LIVE_URL', 'https://checkout.uqpay.com' );

// Gateway IDs.
define( 'UQPAY_GATEWAY_CARD_ID', 'uqpay_card' );

// WooCommerce settings option key.
define( 'UQPAY_SETTINGS_KEY', 'woocommerce_uqpay_card_settings' );

// Order meta keys.
define( 'UQPAY_META_PI_ID', '_uqpay_payment_intent_id' );
define( 'UQPAY_META_INTENTS', '_uqpay_intents' );
define( 'UQPAY_META_ATTEMPT_ID', '_uqpay_payment_attempt_id' );
define( 'UQPAY_META_METHOD', '_uqpay_payment_method' );
define( 'UQPAY_META_ENVIRONMENT', '_uqpay_environment' );
define( 'UQPAY_META_ACCOUNT_ID', '_uqpay_account_id' );
define( 'UQPAY_META_REFUND_ID', '_uqpay_refund_id' );
define( 'UQPAY_META_FAILED_REFUND_ID', '_uqpay_failed_refund_id' );
define( 'UQPAY_META_REFUND_LOCK', '_uqpay_refund_lock' );
define( 'UQPAY_META_PENDING_REFUND', '_uqpay_pending_refund' );

// Payment intent status.
define( 'UQPAY_STATUS_SUCCEEDED', 'SUCCEEDED' );

// Activation / Deactivation hooks.
register_activation_hook( __FILE__, 'uqpay_activate' );
register_deactivation_hook( __FILE__, 'uqpay_deactivate' );

/**
 * Plugin activation.
 */
function uqpay_activate() {
	// Ensure WooCommerce is active.
	if ( ! class_exists( 'WooCommerce' ) ) {
		deactivate_plugins( plugin_basename( __FILE__ ) );
		wp_die(
			esc_html__( 'UQPAY Payment Gateway requires WooCommerce to be installed and active.', 'uqpay-payment-gateway-for-woocommerce' ),
			'Plugin Activation Error',
			array( 'back_link' => true )
		);
	}
}

/**
 * Plugin deactivation.
 */
function uqpay_deactivate() {
	// Clear cached auth tokens.
	// Key must match UQPAY_API::get_auth_token() which uses md5( client_id . client_secret ).
	$settings = get_option( UQPAY_SETTINGS_KEY, array() );
	delete_transient( 'uqpay_auth_token_' . md5( ( $settings['test_client_id'] ?? '' ) . ( $settings['test_client_secret'] ?? '' ) ) );
	delete_transient( 'uqpay_auth_token_' . md5( ( $settings['live_client_id'] ?? '' ) . ( $settings['live_client_secret'] ?? '' ) ) );

	// Stop the background refresh of the payment products shown at checkout.
	wp_clear_scheduled_hook( 'uqpay_refresh_payment_products' );

	// Stop the scheduled payment status checks.
	if ( function_exists( 'as_unschedule_all_actions' ) ) {
		as_unschedule_all_actions( 'uqpay_check_payment_status' );
	}
}

// Declare HPOS (High-Performance Order Storage) compatibility.
add_action( 'before_woocommerce_init', function () {
	if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
		\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility(
			'custom_order_tables',
			__FILE__,
			true
		);
	}
} );

// Hook Blocks integration at top level — woocommerce_blocks_loaded fires during
// plugins_loaded, so hooking inside a plugins_loaded callback is too late.
add_action( 'woocommerce_blocks_loaded', 'uqpay_register_blocks_support' );

/**
 * Register Blocks checkout payment method integrations.
 *
 * Must be hooked at the top level of the plugin file (not inside plugins_loaded)
 * because woocommerce_blocks_loaded fires during the WC plugins_loaded callback.
 */
function uqpay_register_blocks_support() {
	if ( ! class_exists( 'Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType' ) ) {
		return;
	}

	require_once UQPAY_PLUGIN_DIR . 'includes/class-uqpay-blocks-base.php';
	require_once UQPAY_PLUGIN_DIR . 'includes/class-uqpay-blocks-card.php';

	add_action(
		'woocommerce_blocks_payment_method_type_registration',
		function ( $registry ) {
			$registry->register( new UQPAY_Blocks_Card() );
		}
	);
}

// Init after WooCommerce is loaded.
add_action( 'plugins_loaded', 'uqpay_init', 11 );

/**
 * Initialize the plugin.
 */
function uqpay_init() {
	if ( ! class_exists( 'WC_Payment_Gateway' ) ) {
		add_action( 'admin_notices', 'uqpay_woocommerce_missing_notice' );
		return;
	}

	require_once UQPAY_PLUGIN_DIR . 'includes/class-uqpay-plugin.php';
	UQPAY_Plugin::instance();
}

/**
 * WooCommerce missing admin notice.
 *
 * Restricted to the Plugins page and Dashboard so it does not fire on every
 * admin screen (WP.org Plugin Guideline 11 — no admin dashboard hijacking).
 */
function uqpay_woocommerce_missing_notice() {
	$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
	if ( ! $screen ) {
		return;
	}

	$allowed_screens = array( 'dashboard', 'plugins', 'plugins-network' );
	if ( ! in_array( $screen->id, $allowed_screens, true ) ) {
		return;
	}

	echo '<div class="notice notice-error is-dismissible"><p>';
	echo esc_html__( 'UQPAY Payment Gateway requires WooCommerce to be installed and active.', 'uqpay-payment-gateway-for-woocommerce' );
	echo '</p></div>';
}
