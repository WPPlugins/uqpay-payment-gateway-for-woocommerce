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
		$fallback = array(
			'title'           => __( 'Pay with UQPAY', 'uqpay-payment-gateway-for-woocommerce' ),
			'description'     => '',
			'cards'           => array(),
			'qr'              => array(),
			'show_logo'       => false,
			'redirect_notice' => __( 'Select “Place order” to see available payment methods.', 'uqpay-payment-gateway-for-woocommerce' ),
			'redirect_suffix' => '',
			'logo'            => UQPAY_PLUGIN_URL . 'assets/images/uqpay-logo.svg',
		);
		$display  = class_exists( 'UQPAY_Payment_Products' )
			? UQPAY_Payment_Products::get_display( $this->settings, get_woocommerce_currency() )
			: $fallback;

		// Only local labels and icon URLs reach the browser, never API data.
		$brand_data = function ( $brands ) {
			return array_map(
				function ( $brand ) {
					return array(
						'id'    => $brand['id'],
						'label' => $brand['label'],
						'src'   => $brand['src'],
					);
				},
				$brands
			);
		};

		return array(
			'title'           => $display['title'],
			'description'     => $display['description'],
			'supports'        => array( 'products', 'refunds' ),
			'cards'           => $brand_data( $display['cards'] ),
			'qr'              => $brand_data( $display['qr'] ),
			'show_logo'       => $display['show_logo'],
			'logo'            => $display['logo'],
			'redirect_notice' => $display['redirect_notice'],
			'redirect_suffix' => $display['redirect_suffix'],
			'testmode_notice' => __( 'TEST MODE — no real charges will be made.', 'uqpay-payment-gateway-for-woocommerce' ),
		);
	}
}
