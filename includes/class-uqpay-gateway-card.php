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

	/** @var string Active sub-account ID; '' = the main account. */
	private $account_id;

	/** @var string Whether debug logging is enabled. */
	private $logging;

	/** @var array Sub-account ID fields rejected during the current settings save (field key => true). */
	private $rejected_account_ids = array();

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
		$this->account_id     = trim( (string) ( 'yes' === $this->testmode ? $this->get_option( 'test_account_id' ) : $this->get_option( 'live_account_id' ) ) );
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

		$was_enabled                = 'yes' === $this->get_option( 'enabled' );
		$old_testmode               = $this->get_option( 'testmode', 'yes' );
		$this->rejected_account_ids = array();

		$result = parent::process_admin_options();

		// Re-read saved settings to check credentials.
		$this->init_settings();

		// The merchant entered a sub-account ID that was not accepted, and none
		// was saved before: do not start taking payments (or live payments) with
		// the main account.
		$account_key = 'yes' === $this->get_option( 'testmode', 'yes' ) ? 'test_account_id' : 'live_account_id';
		$is_starting = ! $was_enabled || $old_testmode !== $this->get_option( 'testmode', 'yes' );
		$hold_enable = $is_starting && isset( $this->rejected_account_ids[ $account_key ] ) && '' === $this->get_option( $account_key );

		if ( $hold_enable && $this->has_required_credentials() ) {
			$this->update_option( 'enabled', 'no' );
			$this->enabled = 'no';
			WC_Admin_Settings::add_error( __( 'UQPAY Payment Gateway is switched off. Correct the Sub-account ID, or leave it empty to use your main account, then save again.', 'uqpay-payment-gateway-for-woocommerce' ) );
		} elseif ( $this->has_required_credentials() ) {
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
	 * Validate the Test Sub-account ID field (called by WC_Settings_API).
	 *
	 * @param string $key   Field key.
	 * @param mixed  $value Posted value.
	 * @return string
	 */
	public function validate_test_account_id_field( $key, $value ) {
		return $this->validate_account_id( $key, $value, __( 'Test Sub-account ID', 'uqpay-payment-gateway-for-woocommerce' ) );
	}

	/**
	 * Validate the Live Sub-account ID field (called by WC_Settings_API).
	 *
	 * @param string $key   Field key.
	 * @param mixed  $value Posted value.
	 * @return string
	 */
	public function validate_live_account_id_field( $key, $value ) {
		return $this->validate_account_id( $key, $value, __( 'Live Sub-account ID', 'uqpay-payment-gateway-for-woocommerce' ) );
	}

	/**
	 * Accept an empty value or a UUID; otherwise show an error and keep the
	 * value that was saved before.
	 *
	 * @param string $key   Field key.
	 * @param mixed  $value Posted value.
	 * @param string $label Field name for the error message.
	 * @return string
	 */
	private function validate_account_id( $key, $value, $label ) {
		// Only '' or a UUID is accepted, so nothing else is stored or displayed.
		// Do not strip characters first: malformed input must not become "empty".
		$value = null === $value ? '' : $value;
		$value = is_string( $value ) ? strtolower( trim( wp_unslash( $value ) ) ) : 'invalid';
		if ( '' === $value || UQPAY_Helper::is_valid_account_id( $value ) ) {
			return $value;
		}

		$this->rejected_account_ids[ $key ] = true;

		$saved = trim( (string) $this->get_option( $key ) );
		if ( '' === $saved ) {
			$effect = __( 'Until you correct it, no sub-account is used and payments go to your main account.', 'uqpay-payment-gateway-for-woocommerce' );
		} elseif ( UQPAY_Helper::is_valid_account_id( $saved ) ) {
			$effect = __( 'The sub-account that was saved before is still used.', 'uqpay-payment-gateway-for-woocommerce' );
		} else {
			$effect = __( 'The ID that was saved before is not valid either, so payments fail until you correct or clear it.', 'uqpay-payment-gateway-for-woocommerce' );
		}

		WC_Admin_Settings::add_error(
			sprintf(
				/* translators: 1: field name, 2: sentence saying which account is used now */
				__( '%1$s was not saved: enter the long account ID (for example 18523f72-f4de-4f9c-bb8e-ec7d1c4f32be), not the short ID that starts with “CB”. %2$s', 'uqpay-payment-gateway-for-woocommerce' ),
				$label,
				$effect
			)
		);
		return $saved;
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
			'test_account_id'    => array(
				'title'       => __( 'Test Sub-account ID (optional)', 'uqpay-payment-gateway-for-woocommerce' ),
				'type'        => 'text',
				'placeholder' => 'xxxxxxxx-xxxx-xxxx-xxxx-xxxxxxxxxxxx',
				'description' => __( 'Leave empty to take payments with your main account. To take payments for a sub-account, enter its long account ID, not the short ID that starts with “CB”. Keep using the main account\'s Client ID, API Key and Webhook Secret. The sub-account needs active payment products and a payment balance in your store currency.', 'uqpay-payment-gateway-for-woocommerce' ),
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
			'live_account_id'    => array(
				'title'       => __( 'Live Sub-account ID (optional)', 'uqpay-payment-gateway-for-woocommerce' ),
				'type'        => 'text',
				'placeholder' => 'xxxxxxxx-xxxx-xxxx-xxxx-xxxxxxxxxxxx',
				'description' => __( 'Leave empty to take payments with your main account. To take payments for a sub-account, enter its long account ID, not the short ID that starts with “CB”. Keep using the main account\'s Client ID, API Key and Webhook Secret. The sub-account needs active payment products and a payment balance in your store currency.', 'uqpay-payment-gateway-for-woocommerce' ),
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

		$account_status = $this->get_account_status();
		if ( '' !== $account_status ) {
			echo '<p class="uqpay-account-status">' . esc_html( $account_status ) . '</p>';
		}

		echo '<table class="form-table">';
		$this->generate_settings_html();
		echo '</table>';
	}

	/**
	 * Which account receives payments, for the settings page. Empty when no
	 * sub-account is configured for test or live.
	 *
	 * @return string Plain text.
	 */
	private function get_account_status() {
		$testmode = 'yes' === $this->get_option( 'testmode', 'yes' );
		$active   = trim( (string) $this->get_option( $testmode ? 'test_account_id' : 'live_account_id' ) );

		if ( '' !== $active ) {
			return UQPAY_Helper::is_valid_account_id( $active )
				/* translators: %s: sub-account ID */
				? sprintf( __( 'Payments go to: sub-account %s', 'uqpay-payment-gateway-for-woocommerce' ), $active )
				: __( 'Payments are blocked: the saved Sub-account ID is not valid. Correct or clear it.', 'uqpay-payment-gateway-for-woocommerce' );
		}

		if ( ! $testmode && '' !== trim( (string) $this->get_option( 'test_account_id' ) ) ) {
			return __( 'Live payments go to: your main account. You set a sub-account for test mode only; enter the Live Sub-account ID if live payments should go to a sub-account.', 'uqpay-payment-gateway-for-woocommerce' );
		}

		return '';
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

		$api = new UQPAY_API( $this->client_id, $this->client_secret, 'yes' === $this->testmode, $this->account_id );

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
		// is used so a stale intent for the old amount is never reused. The same
		// applies when the sub-account setting changed before the retry.
		$idempotency_sig = UQPAY_Helper::format_amount( $order->get_total() ) . '|' . $order->get_currency();
		if ( '' !== $this->account_id ) {
			$idempotency_sig .= '|' . $this->account_id;
		}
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
		// Refunds and status checks must use the account that owns this payment.
		if ( '' !== $this->account_id ) {
			$order->update_meta_data( UQPAY_META_ACCOUNT_ID, $this->account_id );
		} else {
			$order->delete_meta_data( UQPAY_META_ACCOUNT_ID );
		}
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
		// if the merchant has since switched to live mode (or vice versa). The
		// sub-account also comes from the order.
		$creds  = UQPAY_Helper::get_credentials_for_order( $order );
		$api    = new UQPAY_API( $creds['client_id'], $creds['client_secret'], $creds['is_sandbox'], $creds['account_id'] );
		$result = $this->send_refund_once( $order, $api, $refund_params );

		if ( is_wp_error( $result ) ) {
			$this->unlock_order_refund( $order );
			UQPAY_Logger::log( 'Refund failed for order #' . $order_id . ': ' . $result->get_error_message(), 'error' );
			return $result;
		}

		$refund_data     = $result;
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
			$order->delete_meta_data( UQPAY_META_PENDING_REFUND );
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
			$order->delete_meta_data( UQPAY_META_PENDING_REFUND );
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
	 * Send a refund to UQPAY without ever refunding the same request twice.
	 *
	 * A reference is stored on the order before the request is sent and is
	 * removed once the result is known. If it is still there, an earlier
	 * attempt ended without a clear answer (e.g. a timeout): UQPAY is asked
	 * whether that refund exists before any money is sent again.
	 *
	 * @param WC_Order  $order  The order (refund-locked).
	 * @param UQPAY_API $api    API client for the order's account.
	 * @param array     $params Refund parameters.
	 * @return array|WP_Error Refund data from UQPAY, with a refund ID.
	 */
	private function send_refund_once( $order, $api, $params ) {
		$pending = $order->get_meta( UQPAY_META_PENDING_REFUND );
		$pending = is_array( $pending ) && ! empty( $pending['key'] ) && isset( $pending['amount'] ) ? $pending : null;

		if ( $pending ) {
			$found = $api->find_refund( $params['payment_intent_id'], $pending['key'] );
			if ( ! $found['success'] ) {
				if ( in_array( (int) ( $found['status'] ?? 0 ), array( 401, 403, 404 ), true ) ) {
					return new WP_Error( 'uqpay_refund_error', __( 'An earlier refund was not confirmed, and UQPAY did not allow the plugin to check it. Make sure the API key has the payment:refund:read permission, or check the refund in the UQPAY dashboard. No new refund was made.', 'uqpay-payment-gateway-for-woocommerce' ) );
				}
				return $this->get_unconfirmed_refund_error( $order, $pending['amount'] );
			}

			$refund    = $found['data'];
			$made      = $refund && 'FAILED' !== ( $refund['refund_status'] ?? '' );
			$refund_id = $refund ? sanitize_text_field( $refund['payment_refund_id'] ?? '' ) : '';
			$is_recent = time() - (int) ( $pending['time'] ?? 0 ) < 5 * MINUTE_IN_SECONDS;
			$money     = $pending['amount'] . ' ' . $order->get_currency();

			if ( $made && '' === $refund_id ) {
				return $this->get_unconfirmed_refund_error( $order, $pending['amount'] );
			}

			// WooCommerce may already show this refund: recorded by the webhook, left
			// behind when PHP stopped during the refund, or added manually.
			$is_stored = $made && in_array( $refund_id, $this->get_stored_refund_ids( $order ), true );
			$record    = $is_stored ? null : $this->get_unsent_refund_record( $order, $pending );

			if ( $made && ( $is_stored || $record ) ) {
				if ( ! $is_stored ) {
					$record->set_refunded_payment( true ); // Do not match this record again.
					$record->save();
					$order->add_meta_data( UQPAY_META_REFUND_ID, $refund_id, false );
				}
				$order->delete_meta_data( UQPAY_META_PENDING_REFUND );
				$order->save_meta_data();
				return new WP_Error(
					'uqpay_refund_error',
					sprintf(
						/* translators: 1: amount and currency, 2: UQPAY refund ID */
						__( 'The earlier refund of %1$s was completed by UQPAY (%2$s) and is already recorded in this order. No new refund was made. Reload the page; if you want to make another refund, enter it again.', 'uqpay-payment-gateway-for-woocommerce' ),
						$money,
						$refund_id
					)
				);
			}

			if ( $made ) {
				if ( $pending['amount'] === $params['amount'] ) {
					return $refund;
				}
				return new WP_Error(
					'uqpay_refund_error',
					sprintf(
						/* translators: %s: amount and currency */
						__( 'An earlier refund of %s did reach UQPAY but is not recorded here yet. Refund exactly that amount to record it (the customer is not refunded again), then make the new refund.', 'uqpay-payment-gateway-for-woocommerce' ),
						$money
					)
				);
			}

			// UQPAY has no such refund, or it failed. A request sent a moment ago may
			// still show up, so wait before a different refund is sent.
			if ( ! $refund && $is_recent && ( $record || $pending['amount'] !== $params['amount'] ) ) {
				return $this->get_unconfirmed_refund_error( $order, $pending['amount'] );
			}

			if ( $record ) {
				$order->delete_meta_data( UQPAY_META_PENDING_REFUND );
				$order->save_meta_data();
				return new WP_Error(
					'uqpay_refund_error',
					sprintf(
						/* translators: 1: WooCommerce refund number, 2: amount and currency */
						__( 'This order shows refund #%1$s of %2$s, but UQPAY did not make that refund. If the customer was not paid back in another way, delete it from the order first. Then refund again. No new refund was made.', 'uqpay-payment-gateway-for-woocommerce' ),
						$record->get_id(),
						$money
					)
				);
			}

			if ( $refund || ! $is_recent ) {
				$pending = null; // The earlier refund was not made: start a new one.
			}
		}

		// Stored before sending, so the result can be checked even if PHP stops.
		$pending = array(
			'key'    => $pending ? $pending['key'] : wp_generate_uuid4(),
			'amount' => $params['amount'],
			'time'   => time(),
		);
		$order->update_meta_data( UQPAY_META_PENDING_REFUND, $pending );
		$order->save_meta_data();

		$params['metadata']['wc_refund_key'] = $pending['key'];
		$result                              = $api->create_refund( $params, $pending['key'] );

		if ( $result['success'] && is_array( $result['data'] ?? null ) && ! empty( $result['data']['payment_refund_id'] ) ) {
			return $result['data'];
		}

		if ( ! $result['success'] && UQPAY_API::is_definite_failure( $result ) ) {
			$order->delete_meta_data( UQPAY_META_PENDING_REFUND );
			$order->save_meta_data();
			$message = sanitize_text_field( $result['message'] ?? '' );
			return new WP_Error( 'uqpay_refund_error', $message ? $message : __( 'Refund failed.', 'uqpay-payment-gateway-for-woocommerce' ) );
		}

		UQPAY_Logger::log( 'Refund result unclear for order #' . $order->get_id() . ': HTTP ' . (int) ( $result['status'] ?? 0 ) . ' ' . sanitize_text_field( ( $result['error'] ?? '' ) . ' ' . ( $result['message'] ?? '' ) ), 'error' );
		return $this->get_unconfirmed_refund_error( $order, $pending['amount'] );
	}

	/**
	 * UQPAY refund IDs stored on an order.
	 *
	 * @param WC_Order $order The order.
	 * @return string[]
	 */
	private function get_stored_refund_ids( $order ) {
		$ids = array();
		foreach ( $order->get_meta_data() as $meta ) {
			if ( UQPAY_META_REFUND_ID === $meta->key ) {
				$ids[] = $meta->value;
			}
		}
		return $ids;
	}

	/**
	 * A WooCommerce refund record that matches an unconfirmed refund but was
	 * never confirmed as paid through the gateway. The record WooCommerce just
	 * created for the current request is ignored.
	 *
	 * @param WC_Order $order   The order.
	 * @param array    $pending {key, amount, time}.
	 * @return WC_Order_Refund|null
	 */
	private function get_unsent_refund_record( $order, $pending ) {
		$current = UQPAY_Helper::$current_refund ? UQPAY_Helper::$current_refund->get_id() : 0;
		$records = wc_get_orders(
			array(
				'type'   => 'shop_order_refund',
				'parent' => $order->get_id(),
				'limit'  => -1,
			)
		);
		foreach ( $records as $record ) {
			$created = $record->get_date_created();
			if ( $record->get_id() !== $current
				&& ! $record->get_refunded_payment()
				&& UQPAY_Helper::format_amount( $record->get_amount() ) === $pending['amount']
				&& $created && $created->getTimestamp() >= (int) ( $pending['time'] ?? 0 ) - 2 * MINUTE_IN_SECONDS ) {
				return $record;
			}
		}
		return null;
	}

	/**
	 * Error for a refund whose result is not known.
	 *
	 * @param WC_Order $order  The order.
	 * @param string   $amount Amount of the unconfirmed refund.
	 * @return WP_Error
	 */
	private function get_unconfirmed_refund_error( $order, $amount ) {
		return new WP_Error(
			'uqpay_refund_error',
			sprintf(
				/* translators: %s: amount and currency */
				__( 'UQPAY has not confirmed the refund of %s yet. It may still go through. Wait a few minutes, then refund the same amount again: the plugin first checks with UQPAY, so the customer is not refunded twice.', 'uqpay-payment-gateway-for-woocommerce' ),
				$amount . ' ' . $order->get_currency()
			)
		);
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
		global $wpdb;

		// Two requests at the same moment: only one gets the database lock. It is
		// released with the order lock, or by MySQL when PHP stops.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Named lock; no table is read.
		if ( '0' === $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK( %s, 0 )', $this->get_refund_lock_name( $order ) ) ) ) {
			return true;
		}
		$order->read_meta_data( true );

		$lock = $order->get_meta( UQPAY_META_REFUND_LOCK );
		if ( $lock && intval( $lock ) > time() ) {
			$this->release_refund_db_lock( $order );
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
		$this->release_refund_db_lock( $order );
	}

	/**
	 * Name of the database lock for an order's refunds (max. 64 characters).
	 *
	 * @param WC_Order $order The order.
	 * @return string
	 */
	private function get_refund_lock_name( $order ) {
		global $wpdb;
		return 'uqpay_refund_' . md5( DB_NAME . $wpdb->prefix . $order->get_id() );
	}

	/**
	 * Release the database lock taken in lock_order_refund().
	 *
	 * @param WC_Order $order The order.
	 */
	private function release_refund_db_lock( $order ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Named lock; no table is read.
		$wpdb->query( $wpdb->prepare( 'DO RELEASE_LOCK( %s )', $this->get_refund_lock_name( $order ) ) );
	}
}
