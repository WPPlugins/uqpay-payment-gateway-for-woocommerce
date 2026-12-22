<?php
/**
 * UQPAY Card Payment Gateway.
 *
 * Handles credit/debit card payments via UQPAY hosted checkout (PCI DSS SAQ A compliant).
 * Customer is redirected to checkout.uqpay.com for payment, then returned to WooCommerce.
 *
 * Merchant flow: Enable gateway → enter credentials → save.
 * Customer flow: Select card → Place Order → redirected to hosted checkout → pay → returned to store.
 */

defined( 'ABSPATH' ) || exit;

class WC_Gateway_UQPAY_Card extends WC_Payment_Gateway {

	/** @var string Test or live mode. */
	private $testmode;

	/** @var string Active Client ID (test or live based on mode). */
	private $client_id;

	/** @var string Active Client Secret. */
	private $client_secret;

	/** @var string Active Webhook Secret. */
	private $webhook_secret;

	/** @var string Whether debug logging is enabled. */
	private $logging;

	/** @var array|null Checkout display data, built once per request. */
	private $checkout_display = null;

	/**
	 * Constructor.
	 */
	public function __construct() {
		$this->id                 = UQPAY_GATEWAY_CARD_ID;
		$this->method_title       = __( 'UQPAY Payment Gateway', 'uqpay-payment-gateway-for-woocommerce' );
		$this->method_description = __( 'Accept card payments via UQPAY. Supports 3D Secure (3DS) authentication.', 'uqpay-payment-gateway-for-woocommerce' );
		// True so the payment box (redirect line, test-mode notice) always
		// renders on the classic checkout, even with an empty description.
		$this->has_fields         = true;
		$this->supports           = array( 'products', 'refunds' );
		$this->icon               = UQPAY_PLUGIN_URL . 'assets/images/uqpay-logo.svg';

		// Load settings fields and saved values.
		$this->init_form_fields();
		$this->init_settings();

		// Read settings into properties.
		$this->enabled        = $this->get_option( 'enabled' );
		$this->title          = $this->get_option( 'title', __( 'Pay with UQPAY', 'uqpay-payment-gateway-for-woocommerce' ) );
		$this->description    = $this->get_option( 'description', __( 'Pay securely with your credit card, debit card, or QR wallet.', 'uqpay-payment-gateway-for-woocommerce' ) );
		$this->testmode       = $this->get_option( 'testmode', 'yes' );
		$this->client_id      = 'yes' === $this->testmode ? $this->get_option( 'test_client_id' ) : $this->get_option( 'live_client_id' );
		$this->client_secret  = 'yes' === $this->testmode ? $this->get_option( 'test_client_secret' ) : $this->get_option( 'live_client_secret' );
		$this->webhook_secret = 'yes' === $this->testmode ? $this->get_option( 'test_webhook_secret' ) : $this->get_option( 'live_webhook_secret' );
		$this->logging        = $this->get_option( 'logging', 'no' );

		// Hooks.
		add_action( 'woocommerce_update_options_payment_gateways_' . $this->id, array( $this, 'process_admin_options' ) );
	}

	/**
	 * Whether the gateway needs initial setup.
	 *
	 * When true, WooCommerce shows a "Set up" button instead of the enable
	 * toggle on the Payments settings page. Clicking it navigates to the
	 * gateway settings page so the merchant can enter credentials.
	 *
	 * @return bool
	 */
	public function needs_setup() {
		return ! $this->has_required_credentials();
	}

	/**
	 * Check if all required credentials are present for the active mode.
	 *
	 * @return bool True if client_id, client_secret, AND webhook_secret are all filled.
	 */
	private function has_required_credentials() {
		$testmode       = 'yes' === $this->get_option( 'testmode', 'yes' );
		$client_id      = $testmode ? $this->get_option( 'test_client_id' ) : $this->get_option( 'live_client_id' );
		$client_secret  = $testmode ? $this->get_option( 'test_client_secret' ) : $this->get_option( 'live_client_secret' );
		$webhook_secret = $testmode ? $this->get_option( 'test_webhook_secret' ) : $this->get_option( 'live_webhook_secret' );

		return ! empty( $client_id ) && ! empty( $client_secret ) && ! empty( $webhook_secret );
	}

	/**
	 * Save admin settings with credential validation.
	 *
	 * Auto-enables the gateway when all credentials are present.
	 * Forces disable when credentials are missing.
	 *
	 * @return bool
	 */
	public function process_admin_options() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return false;
		}

		$result = parent::process_admin_options();

		// Re-read saved settings to check credentials.
		$this->init_settings();

		if ( $this->has_required_credentials() ) {
			// Auto-enable when all credentials are filled.
			if ( 'yes' !== $this->get_option( 'enabled' ) ) {
				$this->update_option( 'enabled', 'yes' );
				$this->enabled = 'yes';
				WC_Admin_Settings::add_message( __( 'UQPAY Payment Gateway has been enabled.', 'uqpay-payment-gateway-for-woocommerce' ) );
			}
		} else {
			// Force-disable when credentials are missing.
			if ( 'yes' === $this->get_option( 'enabled' ) ) {
				$this->update_option( 'enabled', 'no' );
				$this->enabled = 'no';
			}

			$missing = $this->get_missing_credentials();
			WC_Admin_Settings::add_error(
				sprintf(
					/* translators: %s: comma-separated list of missing credential names */
					__( 'UQPAY Payment Gateway cannot be enabled. Missing credentials: %s', 'uqpay-payment-gateway-for-woocommerce' ),
					implode( ', ', $missing )
				)
			);
		}

		// Re-check the payment products now (the merchant can wait here; buyers
		// never do). A changed client ID or mode starts a new cache record; for
		// the same account the last good result is kept if the check fails.
		if ( $this->has_required_credentials() ) {
			UQPAY_Payment_Products::refresh();
		}

		return $result;
	}

	/**
	 * Get a list of missing credential field names for the active mode.
	 *
	 * @return string[] Human-readable names of missing fields.
	 */
	private function get_missing_credentials() {
		$testmode = 'yes' === $this->get_option( 'testmode', 'yes' );
		$missing  = array();

		$client_id      = $testmode ? $this->get_option( 'test_client_id' ) : $this->get_option( 'live_client_id' );
		$client_secret  = $testmode ? $this->get_option( 'test_client_secret' ) : $this->get_option( 'live_client_secret' );
		$webhook_secret = $testmode ? $this->get_option( 'test_webhook_secret' ) : $this->get_option( 'live_webhook_secret' );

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

		return $missing;
	}

	/**
	 * Admin settings fields.
	 *
	 * Organized into sections: General, API Credentials, Advanced.
	 * Merchant sees test/live fields toggled by the admin JS.
	 */
	public function init_form_fields() {
		$this->form_fields = array(

			// ── Card Payment Settings ──
			'card_title'         => array(
				'title' => __( 'Card Payment Settings', 'uqpay-payment-gateway-for-woocommerce' ),
				'type'  => 'title',
			),
			'enabled'            => array(
				'title'   => __( 'Enable/Disable', 'uqpay-payment-gateway-for-woocommerce' ),
				'type'    => 'checkbox',
				'label'   => __( 'Enable UQPAY Card Payments', 'uqpay-payment-gateway-for-woocommerce' ),
				'default' => 'no',
			),
			'title'              => array(
				'title'       => __( 'Title', 'uqpay-payment-gateway-for-woocommerce' ),
				'type'        => 'text',
				'description' => __( 'Card payment method title displayed at checkout.', 'uqpay-payment-gateway-for-woocommerce' ),
				'default'     => __( 'Pay with UQPAY', 'uqpay-payment-gateway-for-woocommerce' ),
				'desc_tip'    => true,
			),
			'description'        => array(
				'title'       => __( 'Description', 'uqpay-payment-gateway-for-woocommerce' ),
				'type'        => 'textarea',
				'description' => __( 'Shown below the payment title at checkout.', 'uqpay-payment-gateway-for-woocommerce' ),
				'default'     => __( 'Pay securely with your credit card, debit card, or QR wallet.', 'uqpay-payment-gateway-for-woocommerce' ),
				'desc_tip'    => true,
			),


			// ── API Credentials ──
			'api_title'          => array(
				'title'       => __( 'API Credentials', 'uqpay-payment-gateway-for-woocommerce' ),
				'type'        => 'title',
				'description' => sprintf(
					/* translators: %1$s: webhook URL, %2$s: opening link tag, %3$s: closing link tag */
					__( 'Your Webhook URL (paste this in your UQPAY Dashboard when creating the webhook secret):%1$sDon\'t have credentials yet? %2$sRegister at uqpay.com%3$s to get your Client ID, API Key, and Webhook Secret.', 'uqpay-payment-gateway-for-woocommerce' ),
					'<br><code class="uqpay-webhook-url">' . esc_html( get_site_url() . '/wc-api/uqpay_webhook' ) . '</code><br><br>',
					'<a href="https://uqpay.com" target="_blank" class="button button-secondary uqpay-register-link">',
					'</a>'
				),
			),
			'testmode'           => array(
				'title'       => __( 'Test Mode', 'uqpay-payment-gateway-for-woocommerce' ),
				'type'        => 'checkbox',
				'label'       => __( 'Enable sandbox/test mode', 'uqpay-payment-gateway-for-woocommerce' ),
				'default'     => 'yes',
				'description' => __( 'Use UQPAY sandbox credentials for testing. Disable for live payments.', 'uqpay-payment-gateway-for-woocommerce' ),
			),
			'test_client_id'     => array(
				'title'       => __( 'Test Client ID', 'uqpay-payment-gateway-for-woocommerce' ),
				'type'        => 'text',
				'description' => __( 'Your UQPAY sandbox Client ID.', 'uqpay-payment-gateway-for-woocommerce' ),
				'desc_tip'    => true,
			),
			'test_client_secret' => array(
				'title'       => __( 'Test API Key', 'uqpay-payment-gateway-for-woocommerce' ),
				'type'        => 'password',
				'description' => __( 'Your UQPAY sandbox API Key.', 'uqpay-payment-gateway-for-woocommerce' ),
				'desc_tip'    => true,
			),
			'test_webhook_secret' => array(
				'title'       => __( 'Test Webhook Secret', 'uqpay-payment-gateway-for-woocommerce' ),
				'type'        => 'password',
				'description' => __( 'Your UQPAY sandbox Webhook signing secret.', 'uqpay-payment-gateway-for-woocommerce' ),
				'desc_tip'    => true,
			),
			'live_client_id'     => array(
				'title'       => __( 'Live Client ID', 'uqpay-payment-gateway-for-woocommerce' ),
				'type'        => 'text',
				'description' => __( 'Your UQPAY production Client ID.', 'uqpay-payment-gateway-for-woocommerce' ),
				'desc_tip'    => true,
			),
			'live_client_secret' => array(
				'title'       => __( 'Live API Key', 'uqpay-payment-gateway-for-woocommerce' ),
				'type'        => 'password',
				'description' => __( 'Your UQPAY production API Key.', 'uqpay-payment-gateway-for-woocommerce' ),
				'desc_tip'    => true,
			),
			'live_webhook_secret' => array(
				'title'       => __( 'Live Webhook Secret', 'uqpay-payment-gateway-for-woocommerce' ),
				'type'        => 'password',
				'description' => __( 'Your UQPAY production Webhook signing secret.', 'uqpay-payment-gateway-for-woocommerce' ),
				'desc_tip'    => true,
			),

			// ── Advanced ──
			'advanced_title'     => array(
				'title' => __( 'Advanced Settings', 'uqpay-payment-gateway-for-woocommerce' ),
				'type'  => 'title',
			),
			'logging'            => array(
				'title'   => __( 'Debug Logging', 'uqpay-payment-gateway-for-woocommerce' ),
				'type'    => 'checkbox',
				'label'   => __( 'Log UQPAY events to WooCommerce → Status → Logs', 'uqpay-payment-gateway-for-woocommerce' ),
				'default' => 'no',
			),
		);
	}

	/**
	 * Branded admin settings header.
	 * Gives the merchant a clean, professional settings page.
	 */
	public function admin_options() {
		echo '<div class="uqpay-admin-header">';
		echo '<img src="' . esc_url( UQPAY_PLUGIN_URL . 'assets/images/uqpay-logo.svg' ) . '" alt="UQPAY" class="uqpay-admin-logo" />';
		echo '<h2>' . esc_html( $this->method_title ) . '</h2>';
		echo '</div>';

		// Webhook URL info for merchant.
		echo '<p>';
		echo wp_kses_post( sprintf(
			/* translators: %s: Webhook URL */
			__( 'Webhook URL (enter this in your UQPAY Dashboard): %s', 'uqpay-payment-gateway-for-woocommerce' ),
			'<code>' . esc_html( get_site_url() . '/wc-api/uqpay_webhook' ) . '</code>'
		) );
		echo '</p>';

		echo '<p class="uqpay-products-status">' . esc_html( UQPAY_Payment_Products::get_admin_status() ) . '</p>';

		echo '<table class="form-table">';
		$this->generate_settings_html();
		echo '</table>';
	}

	/**
	 * Available as usual. UQPAY is only hidden when the
	 * uqpay_hide_gateway_without_online_products filter is on and two lookups
	 * found no online products; lookup errors never hide the gateway.
	 *
	 * @return bool
	 */
	public function is_available() {
		if ( ! parent::is_available() ) {
			return false;
		}
		return ! UQPAY_Payment_Products::is_hidden();
	}

	/**
	 * Checkout display data (title, brand icons, notices), from the cache only.
	 *
	 * @return array See UQPAY_Payment_Products::get_display().
	 */
	private function get_checkout_display() {
		if ( null === $this->checkout_display ) {
			$currency = get_woocommerce_currency();
			$order_id = absint( get_query_var( 'order-pay' ) );
			$order    = $order_id ? wc_get_order( $order_id ) : false;
			if ( $order ) {
				$currency = $order->get_currency();
			}
			$this->checkout_display = UQPAY_Payment_Products::get_display( $this->settings, $currency );
		}
		return $this->checkout_display;
	}

	/**
	 * Title stored on orders (emails, thank-you page, admin): the saved Title
	 * setting, never the dynamic checkout label.
	 *
	 * @return string
	 */
	public function get_order_title() {
		return parent::get_title();
	}

	/**
	 * Checkout label: follows the active brands while the Title setting is the
	 * default. Admin screens keep the saved title. Orders get the saved title
	 * via get_order_title() (see UQPAY_Plugin::set_order_payment_title()).
	 *
	 * @return string
	 */
	public function get_title() {
		if ( is_admin() && ! wp_doing_ajax() ) {
			return parent::get_title();
		}
		$display = $this->get_checkout_display();
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce core filter.
		return apply_filters( 'woocommerce_gateway_title', $display['title'], $this->id );
	}

	/**
	 * Checkout icons: the active payment brands (cards, then QR wallets).
	 *
	 * @return string HTML, or '' when no brand is shown.
	 */
	public function get_icon() {
		$icon = UQPAY_Payment_Products::get_icons_html( $this->get_checkout_display() );
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce core filter.
		return apply_filters( 'woocommerce_gateway_icon', $icon, $this->id );
	}

	/**
	 * Render payment description on checkout page.
	 * All payment UI is handled by the hosted checkout page.
	 */
	public function payment_fields() {
		wp_enqueue_style(
			'uqpay-checkout-css',
			UQPAY_PLUGIN_URL . 'assets/css/uqpay-checkout.css',
			array(),
			UQPAY_PLUGIN_VERSION
		);

		$display = $this->get_checkout_display();

		if ( $display['description'] ) {
			echo wp_kses_post( wpautop( $display['description'] ) );
		}

		echo '<p class="uqpay-redirect-notice">';
		echo esc_html( $display['redirect_notice'] );
		if ( $display['show_logo'] ) {
			echo ' <img src="' . esc_url( $display['logo'] ) . '" alt="UQPAY" class="uqpay-redirect-logo" width="71" height="16" style="height:16px;width:auto;max-height:16px;margin:0;vertical-align:middle;display:inline;" />';
		}
		echo esc_html( $display['redirect_suffix'] );
		echo '</p>';

		if ( 'yes' === $this->testmode ) {
			echo '<p class="uqpay-test-mode-notice">';
			esc_html_e( 'TEST MODE — no real charges will be made.', 'uqpay-payment-gateway-for-woocommerce' );
			echo '</p>';
		}
	}

	/**
	 * Process the payment — create PI and redirect to hosted checkout.
	 *
	 * Works identically for classic checkout and Blocks checkout.
	 * Both flows: create order -> create PI -> redirect to checkout.uqpay.com.
	 *
	 * @param int $order_id WooCommerce order ID.
	 * @return array {result: string, redirect: string}
	 */
	public function process_payment( $order_id ) {
		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			wc_add_notice( __( 'Order not found. Please try again.', 'uqpay-payment-gateway-for-woocommerce' ), 'error' );
			return array( 'result' => 'failure' );
		}

		// Keep the saved title on the order (also covers the order-pay page).
		$order->set_payment_method_title( $this->get_order_title() );
		$order->save();

		$api = new UQPAY_API( $this->client_id, $this->client_secret, 'yes' === $this->testmode );

		// Build the return URL — where customer comes back after paying.
		// Use a single query param with base64-encoded data.
		// UQPAY portal appends "?p=success" to the URL — the return handler
		// strips this suffix via strtok() before decoding.
		$return_token = wp_generate_password( 32, false );
		$order->update_meta_data( '_uqpay_return_token', $return_token );

		$payload    = strtr( rtrim( base64_encode( wp_json_encode( array( 'o' => $order->get_id(), 't' => $return_token ) ) ), '=' ), '+/', '-_' );
		$return_url = home_url( '/wc-api/uqpay_return' ) . '?uqpay_data=' . $payload;

		// Reuse the same idempotency key for a given order so that rapid
		// double-clicks send the same UUID and UQPAY deduplicates them.
		// Key is stored in order meta; generated once, reused on retry.
		// The key is tied to the amount and currency: if the order total
		// changed (e.g. the customer went back and edited the cart), a new key
		// is used so a stale intent for the old amount is never reused.
		$idempotency_sig = UQPAY_Helper::format_amount( $order->get_total() ) . '|' . $order->get_currency();
		$idempotency_key = $order->get_meta( '_uqpay_idempotency_key' );
		if ( empty( $idempotency_key ) || $order->get_meta( '_uqpay_idempotency_sig' ) !== $idempotency_sig ) {
			$idempotency_key = wp_generate_uuid4();
			$order->update_meta_data( '_uqpay_idempotency_key', $idempotency_key );
			$order->update_meta_data( '_uqpay_idempotency_sig', $idempotency_sig );
		}

		$pi = $api->create_payment_intent( array(
			'amount'            => UQPAY_Helper::format_amount( $order->get_total() ),
			'currency'          => $order->get_currency(),
			'merchant_order_id' => (string) $order->get_id(),
			/* translators: %s: WooCommerce order number */
			'description'       => sprintf( __( 'WooCommerce Order #%s', 'uqpay-payment-gateway-for-woocommerce' ), $order->get_id() ),
			'return_url'        => $return_url,
		), $idempotency_key );

		if ( ! $pi['success'] ) {
			$api_msg = sanitize_text_field( $pi['message'] ?? __( 'Unknown error', 'uqpay-payment-gateway-for-woocommerce' ) );
			UQPAY_Logger::log( 'PI creation failed for order #' . $order->get_id() . ': ' . $api_msg, 'error' );
			wc_add_notice( __( 'Payment could not be initiated. Please try again.', 'uqpay-payment-gateway-for-woocommerce' ), 'error' );
			return array( 'result' => 'failure' );
		}

		$pi_data       = is_array( $pi['data'] ?? null ) ? $pi['data'] : array();
		$pi_id         = sanitize_text_field( $pi_data['payment_intent_id'] ?? '' );
		$client_secret = sanitize_text_field( $pi_data['client_secret'] ?? '' );

		if ( empty( $pi_id ) || empty( $client_secret ) ) {
			UQPAY_Logger::log( 'PI creation returned empty intent_id/client_secret for order #' . $order->get_id(), 'error' );
			wc_add_notice( __( 'Payment could not be initiated. Please try again.', 'uqpay-payment-gateway-for-woocommerce' ), 'error' );
			return array( 'result' => 'failure' );
		}

		// Store PI data on the order.
		$order->update_meta_data( UQPAY_META_PI_ID, $pi_id );
		$order->update_meta_data( UQPAY_META_ENVIRONMENT, 'yes' === $this->testmode ? 'sandbox' : 'live' );
		$order->save();

		UQPAY_Logger::log( 'PI created: ' . $pi_id . ' for order #' . $order->get_id() . '. Redirecting to hosted checkout.' );

		// Build hosted checkout URL (format depends on the environment, see helper).
		$checkout_url = UQPAY_Helper::build_hosted_checkout_url(
			'yes' === $this->testmode,
			array(
				'intent_id'     => $pi_id,
				'client_secret' => $client_secret,
				'success_url'   => $return_url,
				'failure_url'   => add_query_arg( 'uqpay_result', 'failed', $return_url ),
				'back_url'      => wc_get_checkout_url(),
				'currency'      => $order->get_currency(),
			)
		);

		return array(
			'result'   => 'success',
			'redirect' => $checkout_url,
		);
	}

	/**
	 * Process a refund from WooCommerce admin.
	 *
	 * Merchant clicks "Refund" on the order page → this calls UQPAY refund API.
	 * Only payment_intent_id is required by the API; payment_attempt_id is optional.
	 * Uses a lock to prevent race conditions with incoming webhooks.
	 *
	 * @param int        $order_id WooCommerce order ID.
	 * @param float|null $amount   Refund amount.
	 * @param string     $reason   Refund reason.
	 * @return bool|WP_Error
	 */
	public function process_refund( $order_id, $amount = null, $reason = '' ) {
		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			return new WP_Error( 'uqpay_refund_error', __( 'Order not found.', 'uqpay-payment-gateway-for-woocommerce' ) );
		}

		if ( ! $amount || floatval( $amount ) <= 0 ) {
			return new WP_Error( 'uqpay_refund_error', __( 'Refund amount must be greater than zero.', 'uqpay-payment-gateway-for-woocommerce' ) );
		}

		$payment_intent_id = $order->get_meta( UQPAY_META_PI_ID );
		if ( empty( $payment_intent_id ) ) {
			return new WP_Error(
				'uqpay_refund_error',
				__( 'Missing UQPAY Payment Intent ID. Cannot process refund.', 'uqpay-payment-gateway-for-woocommerce' )
			);
		}

		// Build refund params — only payment_intent_id, amount, reason are required.
		// payment_attempt_id is optional per UQPAY API spec.
		$refund_params = array(
			'payment_intent_id' => $payment_intent_id,
			'amount'            => UQPAY_Helper::format_amount( $amount ),
			'reason'            => $reason ?: __( 'WooCommerce refund', 'uqpay-payment-gateway-for-woocommerce' ),
			'metadata'          => array(
				'wc_order_id' => (string) $order_id,
			),
		);

		$payment_attempt_id = $order->get_meta( UQPAY_META_ATTEMPT_ID );
		if ( ! empty( $payment_attempt_id ) ) {
			$refund_params['payment_attempt_id'] = $payment_attempt_id;
		}

		// Lock to prevent race conditions with webhook processing.
		if ( $this->lock_order_refund( $order ) ) {
			return new WP_Error( 'uqpay_refund_error', __( 'A refund is already being processed for this order. Please wait and try again.', 'uqpay-payment-gateway-for-woocommerce' ) );
		}

		// Use the environment stored on the order (set during payment), not the
		// current testmode setting. Ensures sandbox orders can be refunded even
		// if the merchant has since switched to live mode (or vice versa).
		$order_env = $order->get_meta( UQPAY_META_ENVIRONMENT );
		$creds     = UQPAY_Helper::get_credentials_for_environment( $order_env );
		$api       = new UQPAY_API( $creds['client_id'], $creds['client_secret'], $creds['is_sandbox'] );
		$result    = $api->create_refund( $refund_params );

		if ( ! $result['success'] ) {
			$this->unlock_order_refund( $order );
			$err_message = sanitize_text_field( $result['message'] ?? '' );
			UQPAY_Logger::log( 'Refund failed for order #' . $order_id . ': ' . $err_message, 'error' );
			return new WP_Error( 'uqpay_refund_error', $err_message ?: __( 'Refund failed.', 'uqpay-payment-gateway-for-woocommerce' ) );
		}

		$refund_data     = is_array( $result['data'] ?? null ) ? $result['data'] : array();
		$refund_id       = sanitize_text_field( $refund_data['payment_refund_id'] ?? '' );
		$refund_status   = sanitize_text_field( $refund_data['refund_status'] ?? '' );
		$refund_amount   = sanitize_text_field( $refund_data['amount'] ?? '' );
		$refund_currency = sanitize_text_field( $refund_data['currency'] ?? '' );

		// If the refund is not in a final state, verify via retrieve_refund().
		// This catches fast failures before telling WooCommerce the refund succeeded.
		if ( $refund_id && ! in_array( $refund_status, array( 'SUCCEEDED', 'FAILED' ), true ) ) {
			$verify = $api->retrieve_refund( $refund_id );
			if ( $verify['success'] && ! empty( $verify['data']['refund_status'] ) ) {
				$refund_status = sanitize_text_field( $verify['data']['refund_status'] );
				UQPAY_Logger::log( 'Refund verified for order #' . $order_id . ': ' . $refund_id . ' → ' . $refund_status );
			}
			// If retrieve_refund() fails (network error etc.), we keep the
			// original status from create_refund() — no regression.
		}

		// If the refund is confirmed FAILED, don't tell WooCommerce it succeeded.
		if ( 'FAILED' === $refund_status ) {
			$this->unlock_order_refund( $order );
			$order->add_order_note(
				sprintf(
					/* translators: 1: Refund ID 2: Amount 3: Currency */
					__( 'UQPAY refund failed. Refund ID: %1$s, Amount: %2$s %3$s', 'uqpay-payment-gateway-for-woocommerce' ),
					$refund_id,
					$refund_amount,
					$refund_currency
				)
			);
			UQPAY_Logger::log( 'Refund confirmed FAILED for order #' . $order_id . ': ' . $refund_id, 'error' );
			return new WP_Error( 'uqpay_refund_error', __( 'Refund was rejected by the payment processor. Please try again or contact UQPAY support.', 'uqpay-payment-gateway-for-woocommerce' ) );
		}

		// Store refund ID for webhook deduplication.
		// Uses add_meta_data (not update) to support multiple partial refunds —
		// each refund gets its own meta entry rather than overwriting the previous.
		if ( $refund_id ) {
			$order->add_meta_data( UQPAY_META_REFUND_ID, $refund_id, false );
			$order->save();
		}

		$this->unlock_order_refund( $order );

		$order->add_order_note(
			sprintf(
				/* translators: 1: Refund ID 2: Amount 3: Currency 4: Status */
				__( 'UQPAY refund initiated. Refund ID: %1$s, Amount: %2$s %3$s, Status: %4$s', 'uqpay-payment-gateway-for-woocommerce' ),
				$refund_id,
				$refund_amount,
				$refund_currency,
				$refund_status
			)
		);

		UQPAY_Logger::log( 'Refund initiated for order #' . $order_id . ': ' . $refund_id . ' (status: ' . $refund_status . ')' );

		return true;
	}

	/**
	 * Lock an order's refund processing.
	 *
	 * Prevents race conditions between admin refund and webhook processing.
	 * Lock expires after 5 minutes as a safety net.
	 *
	 * @param WC_Order $order The order.
	 * @return bool True if already locked (someone else holds the lock), false if newly locked.
	 */
	private function lock_order_refund( $order ) {
		$lock = $order->get_meta( UQPAY_META_REFUND_LOCK );
		if ( $lock && intval( $lock ) > time() ) {
			return true; // Already locked.
		}

		$order->update_meta_data( UQPAY_META_REFUND_LOCK, time() + 5 * MINUTE_IN_SECONDS );
		$order->save_meta_data();

		return false;
	}

	/**
	 * Unlock an order's refund processing.
	 *
	 * @param WC_Order $order The order.
	 */
	private function unlock_order_refund( $order ) {
		$order->delete_meta_data( UQPAY_META_REFUND_LOCK );
		$order->save_meta_data();
	}
}
