<?php
/**
 * UQPAY Blocks Base — shared logic for WooCommerce Blocks payment methods.
 *
 * Provides common initialize(), is_active(), script registration,
 * and base settings data for blocks payment method classes.
 */

defined( 'ABSPATH' ) || exit;

use Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType;

abstract class UQPAY_Blocks_Base extends AbstractPaymentMethodType {

	/** @var array Settings from wp_options. */
	protected $settings = array();

	/**
	 * Get the settings key that controls whether this method is enabled.
	 *
	 * @return string
	 */
	abstract protected function get_enabled_setting_key();

	/**
	 * Get the method type identifier (e.g. 'card').
	 *
	 * @return string
	 */
	abstract protected function get_method_type();

	/**
	 * Get method-specific data to merge into the base payment method data.
	 *
	 * @param bool $testmode Whether test mode is active.
	 * @return array
	 */
	abstract protected function get_method_specific_data( $testmode );

	/**
	 * Initialize — load settings from the main UQPAY gateway.
	 */
	public function initialize() {
		$this->settings = get_option( UQPAY_SETTINGS_KEY, array() );
	}

	/**
	 * Is the gateway active and properly configured?
	 *
	 * @return bool
	 */
	public function is_active() {
		if ( ( $this->settings[ $this->get_enabled_setting_key() ] ?? 'no' ) !== 'yes' ) {
			return false;
		}

		$testmode       = ( $this->settings['testmode'] ?? 'yes' ) === 'yes';
		$client_id      = $testmode ? ( $this->settings['test_client_id'] ?? '' ) : ( $this->settings['live_client_id'] ?? '' );
		$client_secret  = $testmode ? ( $this->settings['test_client_secret'] ?? '' ) : ( $this->settings['live_client_secret'] ?? '' );
		$webhook_secret = $testmode ? ( $this->settings['test_webhook_secret'] ?? '' ) : ( $this->settings['live_webhook_secret'] ?? '' );

		if ( empty( $client_id ) || empty( $client_secret ) || empty( $webhook_secret ) ) {
			return false;
		}

		// Hidden only when the uqpay_hide_gateway_without_online_products filter
		// is on and two lookups found no online products (off by default).
		return ! ( class_exists( 'UQPAY_Payment_Products' ) && UQPAY_Payment_Products::is_hidden() );
	}

	/**
	 * Register and return script handles for the frontend.
	 *
	 * With hosted checkout redirect, we only need a minimal JS file
	 * to register the payment method with WC Blocks registry.
	 *
	 * @return string[]
	 */
	public function get_payment_method_script_handles() {
		$handle = 'uqpay-blocks-' . $this->get_method_type();
		wp_register_script(
			$handle,
			UQPAY_PLUGIN_URL . 'assets/js/uqpay-blocks-' . $this->get_method_type() . '.js',
			array( 'wp-element', 'wp-html-entities', 'wc-blocks-registry', 'wc-settings' ),
			UQPAY_PLUGIN_VERSION,
			true
		);

		return array( $handle );
	}

	/**
	 * Data passed to the frontend JS via wc.wcSettings.getSetting().
	 *
	 * @return array
	 */
	public function get_payment_method_data() {
		$testmode = ( $this->settings['testmode'] ?? 'yes' ) === 'yes';

		$base = array(
			'testmode' => $testmode,
		);

		return array_merge( $base, $this->get_method_specific_data( $testmode ) );
	}
}
