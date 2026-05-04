<?php
/**
 * UQPAY Card — WooCommerce Blocks payment method integration.
 *
 * Registers the card payment method with the Blocks checkout so it appears
 * in the modern React-based WooCommerce checkout.
 */

defined( 'ABSPATH' ) || exit;

final class UQPAY_Blocks_Card extends UQPAY_Blocks_Base {

	/** @var string Payment method name — must match the gateway ID. */
	protected $name = UQPAY_GATEWAY_CARD_ID;

	protected function get_enabled_setting_key() {
		return 'enabled';
	}

	protected function get_method_type() {
		return 'card';
	}

	protected function get_method_specific_data( $testmode ) {
		return array(
			'title'           => $this->settings['title'] ?? __( 'Credit/Debit Card (UQPAY)', 'uqpay-payment-gateway-for-woocommerce' ),
			'description'     => $this->settings['description'] ?? __( 'Pay securely with your credit or debit card.', 'uqpay-payment-gateway-for-woocommerce' ),
			'supports'        => array( 'products', 'refunds' ),
			'icon'            => UQPAY_PLUGIN_URL . 'assets/images/card-brands.svg',
			'redirect_notice' => __( 'You will be redirected to a secure payment page to complete your purchase using credit card, debit card, or QR wallet.', 'uqpay-payment-gateway-for-woocommerce' ),
			'testmode_notice' => __( 'TEST MODE — no real charges will be made.', 'uqpay-payment-gateway-for-woocommerce' ),
		);
	}
}
