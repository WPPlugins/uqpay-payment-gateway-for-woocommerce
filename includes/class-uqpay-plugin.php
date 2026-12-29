<?php
/**
 * UQPAY Plugin — singleton orchestrator.
 *
 * Loads all includes, registers gateways, sets up hooks.
 */

defined( 'ABSPATH' ) || exit;

class UQPAY_Plugin {

	/** @var UQPAY_Plugin|null */
	private static $instance = null;

	/**
	 * Get singleton instance.
	 *
	 * @return UQPAY_Plugin
	 */
	public static function instance() {
		if ( is_null( self::$instance ) ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Constructor — load dependencies and register hooks.
	 */
	private function __construct() {
		$this->load_includes();
		$this->register_hooks();
	}

	/**
	 * Load required class files.
	 */
	private function load_includes() {
		require_once UQPAY_PLUGIN_DIR . 'includes/class-uqpay-logger.php';
		require_once UQPAY_PLUGIN_DIR . 'includes/class-uqpay-helper.php';
		require_once UQPAY_PLUGIN_DIR . 'includes/class-uqpay-api.php';
		require_once UQPAY_PLUGIN_DIR . 'includes/class-uqpay-payment-products.php';
		require_once UQPAY_PLUGIN_DIR . 'includes/class-uqpay-webhook.php';
		require_once UQPAY_PLUGIN_DIR . 'includes/class-uqpay-gateway-card.php';
		require_once UQPAY_PLUGIN_DIR . 'includes/class-uqpay-return-handler.php';
		require_once UQPAY_PLUGIN_DIR . 'includes/class-uqpay-status-check.php';
	}

	/**
	 * Register WordPress and WooCommerce hooks.
	 */
	private function register_hooks() {
		// Register payment gateways (classic checkout).
		add_filter( 'woocommerce_payment_gateways', array( $this, 'add_gateways' ) );

		// Blocks checkout registration is handled at the top level of the main plugin file
		// (woocommerce_blocks_loaded fires during plugins_loaded, before this class initializes).

		// Register webhook endpoint.
		add_action( 'woocommerce_api_uqpay_webhook', array( new UQPAY_Webhook(), 'handle' ) );

		// Return handler — customer redirected back from hosted checkout.
		add_action( 'woocommerce_api_uqpay_return', array( new UQPAY_Return_Handler(), 'handle' ) );

		// Status checks for customers who never return and webhooks that never arrive.
		UQPAY_Status_Check::init();

		// Plugin action links on Plugins page.
		add_filter( 'plugin_action_links_' . UQPAY_PLUGIN_BASENAME, array( $this, 'plugin_action_links' ) );

		// Background refresh of the payment products shown at checkout.
		add_action( UQPAY_Payment_Products::CRON_HOOK, array( 'UQPAY_Payment_Products', 'cron_refresh' ) );

		// Checkout styles (classic and Blocks), loaded with the page so they
		// also apply after the classic checkout refreshes via AJAX.
		add_action( 'wp_enqueue_scripts', array( $this, 'checkout_styles' ) );

		// Orders keep the saved gateway title, not the dynamic checkout label.
		add_action( 'woocommerce_checkout_create_order', array( $this, 'set_order_payment_title' ) );
		add_action( 'woocommerce_store_api_checkout_update_order_from_request', array( $this, 'set_order_payment_title' ) );

		// Lets process_refund() tell its own refund record from older ones.
		add_action( 'woocommerce_create_refund', array( 'UQPAY_Helper', 'set_current_refund' ) );

		// Admin notices.
		add_action( 'admin_notices', array( $this, 'admin_notices' ) );

		// Admin scripts and styles.
		add_action( 'admin_enqueue_scripts', array( $this, 'admin_scripts' ) );
	}

	/**
	 * Register UQPAY payment gateways with WooCommerce.
	 *
	 * @param array $gateways Existing gateways.
	 * @return array
	 */
	public function add_gateways( $gateways ) {
		$gateways[] = 'WC_Gateway_UQPAY_Card';
		return $gateways;
	}

	/**
	 * Store the saved gateway title on UQPAY orders (classic and Store API
	 * checkout), so orders, emails and the thank-you page say e.g.
	 * "Pay with UQPAY" rather than the dynamic checkout label.
	 *
	 * @param WC_Order $order Order being created (saved by WooCommerce afterwards).
	 */
	public function set_order_payment_title( $order ) {
		if ( ! $order instanceof WC_Order || UQPAY_GATEWAY_CARD_ID !== $order->get_payment_method() ) {
			return;
		}
		$gateways = WC()->payment_gateways()->payment_gateways();
		if ( isset( $gateways[ UQPAY_GATEWAY_CARD_ID ] ) ) {
			$order->set_payment_method_title( $gateways[ UQPAY_GATEWAY_CARD_ID ]->get_order_title() );
		}
	}

	/**
	 * Enqueue the checkout styles on checkout pages.
	 */
	public function checkout_styles() {
		if ( ! function_exists( 'is_checkout' ) || ! is_checkout() ) {
			return;
		}
		wp_enqueue_style(
			'uqpay-checkout-css',
			UQPAY_PLUGIN_URL . 'assets/css/uqpay-checkout.css',
			array(),
			UQPAY_PLUGIN_VERSION
		);
	}

	/**
	 * Add "Settings" link on the Plugins page.
	 *
	 * @param array $links Existing links.
	 * @return array
	 */
	public function plugin_action_links( $links ) {
		$url = admin_url( 'admin.php?page=wc-settings&tab=checkout&section=uqpay_card' );
		array_unshift(
			$links,
			'<a href="' . esc_url( $url ) . '">' . esc_html__( 'Settings', 'uqpay-payment-gateway-for-woocommerce' ) . '</a>'
		);
		return $links;
	}

	/**
	 * Show admin notices when credentials are missing or HTTPS is not active.
	 *
	 * Notices are restricted to a small set of relevant screens (Plugins page,
	 * Dashboard, and the WooCommerce settings/orders pages) so the plugin does
	 * not display alerts on every admin page (WP.org Plugin Guideline 11).
	 * They also use the `is-dismissible` class so the merchant can close them.
	 */
	public function admin_notices() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}

		// Limit notice scope: only render on screens where the merchant is
		// likely managing the store/plugin.
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen ) {
			return;
		}

		$allowed_screens = array(
			'dashboard',
			'plugins',
			'plugins-network',
			'woocommerce_page_wc-settings',
			'woocommerce_page_wc-orders',
		);
		if ( ! in_array( $screen->id, $allowed_screens, true ) ) {
			return;
		}

		$settings = get_option( UQPAY_SETTINGS_KEY, array() );

		if ( ( $settings['enabled'] ?? 'no' ) !== 'yes' ) {
			return;
		}

		$testmode       = ( $settings['testmode'] ?? 'yes' ) === 'yes';
		$client_id      = $testmode ? ( $settings['test_client_id'] ?? '' ) : ( $settings['live_client_id'] ?? '' );
		$client_secret  = $testmode ? ( $settings['test_client_secret'] ?? '' ) : ( $settings['live_client_secret'] ?? '' );
		$webhook_secret = $testmode ? ( $settings['test_webhook_secret'] ?? '' ) : ( $settings['live_webhook_secret'] ?? '' );

		// Missing credentials warning.
		if ( empty( $client_id ) || empty( $client_secret ) || empty( $webhook_secret ) ) {
			$missing = array();
			if ( empty( $client_id ) ) {
				$missing[] = $testmode
					? __( 'Test Client ID', 'uqpay-payment-gateway-for-woocommerce' )
					: __( 'Live Client ID', 'uqpay-payment-gateway-for-woocommerce' );
			}
			if ( empty( $client_secret ) ) {
				$missing[] = $testmode
					? __( 'Test API Key', 'uqpay-payment-gateway-for-woocommerce' )
					: __( 'Live API Key', 'uqpay-payment-gateway-for-woocommerce' );
			}
			if ( empty( $webhook_secret ) ) {
				$missing[] = $testmode
					? __( 'Test Webhook Secret', 'uqpay-payment-gateway-for-woocommerce' )
					: __( 'Live Webhook Secret', 'uqpay-payment-gateway-for-woocommerce' );
			}

			echo '<div class="notice notice-warning is-dismissible"><p>';
			echo wp_kses_post( sprintf(
				/* translators: 1: comma-separated missing credentials, 2: settings link */
				__( 'UQPAY Payment Gateway needs configuration. Missing: %1$s. %2$s', 'uqpay-payment-gateway-for-woocommerce' ),
				'<strong>' . esc_html( implode( ', ', $missing ) ) . '</strong>',
				'<a href="' . esc_url( admin_url( 'admin.php?page=wc-settings&tab=checkout&section=uqpay_card' ) ) . '">' . esc_html__( 'Configure now', 'uqpay-payment-gateway-for-woocommerce' ) . '</a>'
			) );
			echo '</p></div>';
		}

		// Two checks found no online products: hidden only when the
		// uqpay_hide_gateway_without_online_products filter allows it.
		if ( UQPAY_Payment_Products::is_hidden() ) {
			echo '<div class="notice notice-warning is-dismissible"><p>';
			echo wp_kses_post( sprintf(
				/* translators: %s: settings link */
				__( 'UQPAY Payment Gateway is hidden at checkout: two checks in a row found no active online payment products for this account. Ask UQPAY to activate online payment products, then save the UQPAY settings to check again. %s', 'uqpay-payment-gateway-for-woocommerce' ),
				'<a href="' . esc_url( admin_url( 'admin.php?page=wc-settings&tab=checkout&section=uqpay_card' ) ) . '">' . esc_html__( 'Open settings', 'uqpay-payment-gateway-for-woocommerce' ) . '</a>'
			) );
			echo '</p></div>';
		} elseif ( UQPAY_Payment_Products::has_confirmed_no_online_products() ) {
			echo '<div class="notice notice-warning is-dismissible"><p>';
			echo wp_kses_post( sprintf(
				/* translators: 1: payment method title, 2: settings link */
				__( 'UQPAY Payment Gateway: UQPAY found no active online payment products for this account. Buyers still see “%1$s” at checkout, without payment brand logos. Contact UQPAY to check which payment products are active on your account, then save the UQPAY settings to check again. %2$s', 'uqpay-payment-gateway-for-woocommerce' ),
				esc_html( UQPAY_Payment_Products::get_generic_title() ),
				'<a href="' . esc_url( admin_url( 'admin.php?page=wc-settings&tab=checkout&section=uqpay_card' ) ) . '">' . esc_html__( 'Open settings', 'uqpay-payment-gateway-for-woocommerce' ) . '</a>'
			) );
			echo '</p></div>';
		}

		// HTTPS warning (only for live mode).
		if ( ! $testmode && ! UQPAY_Helper::is_https() ) {
			echo '<div class="notice notice-warning is-dismissible"><p>';
			esc_html_e( 'UQPAY Payment Gateway: Your site is not using HTTPS. Card payments require HTTPS in production.', 'uqpay-payment-gateway-for-woocommerce' );
			echo '</p></div>';
		}
	}

	/**
	 * Enqueue admin scripts and styles on the UQPAY settings page.
	 *
	 * @param string $hook_suffix Current admin page.
	 */
	public function admin_scripts( $hook_suffix ) {
		if ( 'woocommerce_page_wc-settings' !== $hook_suffix ) {
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- WC settings page, nonce verified by WooCommerce.
		$section = isset( $_GET['section'] ) ? sanitize_text_field( wp_unslash( $_GET['section'] ) ) : '';
		if ( UQPAY_GATEWAY_CARD_ID !== $section ) {
			return;
		}

		wp_enqueue_style(
			'uqpay-admin-css',
			UQPAY_PLUGIN_URL . 'assets/css/uqpay-admin.css',
			array(),
			UQPAY_PLUGIN_VERSION
		);

		wp_enqueue_script(
			'uqpay-admin-js',
			UQPAY_PLUGIN_URL . 'assets/js/uqpay-admin.js',
			array( 'jquery' ),
			UQPAY_PLUGIN_VERSION,
			true
		);
	}
}
