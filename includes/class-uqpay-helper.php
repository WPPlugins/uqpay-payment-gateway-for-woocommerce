<?php
/**
 * UQPAY Helper — shared utility functions.
 */

defined( 'ABSPATH' ) || exit;

class UQPAY_Helper {

	/**
	 * Format order total as string decimal for UQPAY API.
	 * UQPAY uses "100.00" (string), NOT integer cents.
	 *
	 * @param float|string $amount The amount to format.
	 * @return string Formatted amount like "100.00".
	 */
	public static function format_amount( $amount ) {
		return number_format( (float) $amount, 2, '.', '' );
	}

	/**
	 * Get the active API base URL based on test mode.
	 *
	 * @param bool $is_sandbox Whether sandbox mode is active.
	 * @return string API base URL.
	 */
	public static function get_api_base_url( $is_sandbox ) {
		return $is_sandbox ? UQPAY_API_SANDBOX_URL : UQPAY_API_LIVE_URL;
	}

	/**
	 * Get the hosted checkout portal URL based on test mode.
	 *
	 * @param bool $is_sandbox Whether sandbox mode is active.
	 * @return string Checkout portal base URL.
	 */
	public static function get_checkout_url( $is_sandbox ) {
		return $is_sandbox ? UQPAY_CHECKOUT_SANDBOX_URL : UQPAY_CHECKOUT_LIVE_URL;
	}

	/**
	 * Get API credentials for the given environment.
	 *
	 * Reads the card gateway settings and returns the credential set
	 * matching the specified environment. This ensures that orders created
	 * in sandbox are always verified against sandbox, even if the merchant
	 * has since switched to live (or vice versa).
	 *
	 * @param string $environment 'sandbox' or 'live'. If empty, falls back to current testmode setting.
	 * @return array { is_sandbox: bool, client_id: string, client_secret: string, webhook_secret: string }
	 */
	public static function get_credentials_for_environment( $environment = '' ) {
		$settings = get_option( UQPAY_SETTINGS_KEY, array() );

		if ( '' === $environment ) {
			$is_sandbox = ( $settings['testmode'] ?? 'yes' ) === 'yes';
		} else {
			$is_sandbox = 'sandbox' === $environment;
		}

		return array(
			'is_sandbox'     => $is_sandbox,
			'client_id'      => $is_sandbox ? ( $settings['test_client_id'] ?? '' ) : ( $settings['live_client_id'] ?? '' ),
			'client_secret'  => $is_sandbox ? ( $settings['test_client_secret'] ?? '' ) : ( $settings['live_client_secret'] ?? '' ),
			'webhook_secret' => $is_sandbox ? ( $settings['test_webhook_secret'] ?? '' ) : ( $settings['live_webhook_secret'] ?? '' ),
		);
	}

	/**
	 * Check if the current site is using HTTPS.
	 *
	 * @return bool
	 */
	public static function is_https() {
		if ( is_ssl() ) {
			return true;
		}

		if ( ! isset( $_SERVER['HTTP_X_FORWARDED_PROTO'] ) ) {
			return false;
		}

		$forwarded_proto = sanitize_text_field( wp_unslash( $_SERVER['HTTP_X_FORWARDED_PROTO'] ) );
		return 'https' === $forwarded_proto;
	}

	/**
	 * Complete an order after successful payment — shared by return handler and webhook.
	 *
	 * Stores all available payment metadata consistently regardless of which path
	 * completes the order first.
	 *
	 * Uses a MySQL row-level lock (SELECT FOR UPDATE) to serialize concurrent
	 * completion attempts from the return handler and webhook. This prevents
	 * duplicate order notes, duplicate emails, and double-fired
	 * woocommerce_payment_complete actions. MySQL automatically releases the
	 * lock on COMMIT, ROLLBACK, or connection close (PHP crash), so there is
	 * no stale-lock risk.
	 *
	 * @param WC_Order $order  The WooCommerce order.
	 * @param array    $args   {
	 *     @type string $pi_id      Payment Intent ID.
	 *     @type string $method     Payment method type (e.g. 'card', 'hosted_checkout').
	 *     @type string $attempt_id Payment attempt ID (optional).
	 *     @type string $card_brand Card brand (optional).
	 *     @type string $card_last4 Card last 4 digits (optional).
	 *     @type string $source     Human-readable source label for the order note.
	 * }
	 * @return bool True if order was completed, false if already completed.
	 */
	public static function complete_order( $order, $args ) {
		// Fast-path: skip lock acquisition when clearly already completed.
		if ( in_array( $order->get_status(), array( 'processing', 'completed' ), true ) ) {
			return false;
		}

		global $wpdb;
		$order_id = $order->get_id();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Intentional row-level lock for concurrent completion protection.
		$wpdb->query( 'START TRANSACTION' );

		try {
			// Lock the order row and read its current DB status atomically.
			// The second concurrent caller blocks here until the first commits.
			if ( class_exists( \Automattic\WooCommerce\Utilities\OrderUtil::class )
				&& \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled() ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- SELECT FOR UPDATE requires direct query.
				$db_status = $wpdb->get_var( $wpdb->prepare(
					"SELECT status FROM {$wpdb->prefix}wc_orders WHERE id = %d FOR UPDATE",
					$order_id
				) );
			} else {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- SELECT FOR UPDATE requires direct query.
				$db_status = $wpdb->get_var( $wpdb->prepare(
					"SELECT post_status FROM {$wpdb->posts} WHERE ID = %d FOR UPDATE",
					$order_id
				) );
			}

			// Status check under row lock — no TOCTOU race possible.
			if ( in_array( $db_status, array( 'wc-processing', 'wc-completed' ), true ) ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
				$wpdb->query( 'COMMIT' );
				return false;
			}

			$pi_id = $args['pi_id'] ?? '';

			$order->update_meta_data( UQPAY_META_PI_ID, $pi_id );
			$order->update_meta_data( UQPAY_META_METHOD, $args['method'] ?? 'hosted_checkout' );

			if ( ! empty( $args['attempt_id'] ) ) {
				$order->update_meta_data( UQPAY_META_ATTEMPT_ID, $args['attempt_id'] );
			}

			if ( ! empty( $args['card_brand'] ) ) {
				$order->update_meta_data( '_uqpay_card_brand', $args['card_brand'] );
			}

			if ( ! empty( $args['card_last4'] ) ) {
				$order->update_meta_data( '_uqpay_card_last4', $args['card_last4'] );
			}

			$order->payment_complete( $pi_id );

			$source = $args['source'] ?? 'UQPAY';
			$order->add_order_note(
				sprintf(
					/* translators: 1: Source label 2: Payment Intent ID */
					__( '%1$s: Payment succeeded. PI: %2$s', 'uqpay-payment-gateway-for-woocommerce' ),
					$source,
					$pi_id
				)
			);

			$order->save();

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->query( 'COMMIT' );

			return true;

		} catch ( \Exception $e ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->query( 'ROLLBACK' );
			UQPAY_Logger::log( 'complete_order transaction failed for order #' . $order_id . ': ' . $e->getMessage(), 'error' );
			return false;
		}
	}
}
