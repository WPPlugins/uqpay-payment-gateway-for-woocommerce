<?php
/**
 * UQPAY Helper — shared utility functions.
 */

defined( 'ABSPATH' ) || exit;

class UQPAY_Helper {

	/** @var WC_Order_Refund|null Refund record WooCommerce is creating in this request. */
	public static $current_refund = null;

	/**
	 * Remember the refund record WooCommerce creates before it calls the
	 * gateway's process_refund(), which does not receive it.
	 *
	 * @param WC_Order_Refund $refund The refund record.
	 */
	public static function set_current_refund( $refund ) {
		self::$current_refund = $refund instanceof WC_Order_Refund ? $refund : null;
	}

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
	 * Build the URL that sends the customer to UQPAY's hosted checkout.
	 *
	 * Two formats exist:
	 * - 'hosted' (current): /standalone/checkout/#o=<base64url JSON>, as built by
	 *   UQPAY's official @uqpay/embedded-sdk. The intent ID and client secret
	 *   travel in the URL fragment, which browsers never send to a server.
	 *   Required by the current sandbox checkout, which no longer serves the
	 *   legacy path.
	 * - 'legacy': /standalone?intent_id=...&client_secret=... query string,
	 *   still required by the production checkout at the time of writing.
	 *
	 * The default is 'hosted' for sandbox and 'legacy' for live. Use the
	 * `uqpay_hosted_checkout_format` filter to switch once UQPAY moves the
	 * production checkout to the new format.
	 *
	 * @param bool  $is_sandbox Whether sandbox mode is active.
	 * @param array $args {intent_id, client_secret, success_url, failure_url, back_url, currency}.
	 * @return string
	 */
	public static function build_hosted_checkout_url( $is_sandbox, $args ) {
		$base   = self::get_checkout_url( $is_sandbox );
		$format = apply_filters( 'uqpay_hosted_checkout_format', $is_sandbox ? 'hosted' : 'legacy', $is_sandbox );

		if ( 'hosted' === $format ) {
			$options = array(
				'intentId'     => (string) $args['intent_id'],
				'clientSecret' => (string) $args['client_secret'],
				'successUrl'   => (string) $args['success_url'],
				'failureUrl'   => (string) $args['failure_url'],
				'cancelUrl'    => (string) $args['back_url'],
				'from'         => (string) $args['back_url'],
			);
			$json    = wp_json_encode( $options, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
			$encoded = rtrim( strtr( base64_encode( $json ), '+/', '-_' ), '=' );

			return $base . '/standalone/checkout/#o=' . $encoded;
		}

		// Legacy format: the portal appends "?p=success" to success_url.
		return $base . '/standalone?' . http_build_query( array(
			'intent_id'     => $args['intent_id'],
			'client_secret' => $args['client_secret'],
			'success_url'   => $args['success_url'],
			'failure_url'   => $args['failure_url'],
			'from'          => home_url(),
			'currency'      => $args['currency'],
		) );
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
	 * @return array { is_sandbox: bool, client_id: string, client_secret: string, webhook_secret: string, account_id: string }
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
			// Optional sub-account the requests are made for; '' = the main account.
			'account_id'     => trim( (string) ( $is_sandbox ? ( $settings['test_account_id'] ?? '' ) : ( $settings['live_account_id'] ?? '' ) ) ),
		);
	}

	/**
	 * Get API credentials for an order that already has a payment intent.
	 *
	 * Uses the environment and sub-account the payment was created with, not
	 * the current settings: UQPAY only finds a payment (or its refunds) under
	 * the account that owns it. Orders without a stored sub-account, including
	 * all orders from before 1.2.0, belong to the main account.
	 *
	 * @param WC_Order $order The order.
	 * @return array See get_credentials_for_environment().
	 */
	public static function get_credentials_for_order( $order ) {
		$creds               = self::get_credentials_for_environment( $order->get_meta( UQPAY_META_ENVIRONMENT ) );
		$creds['account_id'] = (string) $order->get_meta( UQPAY_META_ACCOUNT_ID );
		return $creds;
	}

	/**
	 * Whether a value is a UQPAY account ID (UUID), e.g.
	 * 18523f72-f4de-4f9c-bb8e-ec7d1c4f32be. The short "CB..." reference shown
	 * in the UQPAY dashboard is not accepted by the API.
	 *
	 * @param mixed $account_id Value to check.
	 * @return bool
	 */
	public static function is_valid_account_id( $account_id ) {
		return is_string( $account_id ) && 1 === preg_match( '/\A[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}\z/i', $account_id );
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
	 * Extract payment type and card brand/last4 from a UQPAY payment method.
	 *
	 * Handles the current API shape (payment_method: {type, card: {brand, last4}}),
	 * the webhook shape (card: {network, card_number "541333******4047"}) and
	 * the older payment_method_details shape.
	 *
	 * @param mixed $payment_method `payment_method` value (array or string).
	 * @param mixed $legacy_details Optional `payment_method_details` value.
	 * @return array {type: string, brand: string, last4: string}
	 */
	public static function extract_payment_method( $payment_method, $legacy_details = null ) {
		$pm   = is_array( $payment_method ) ? $payment_method : ( is_array( $legacy_details ) ? $legacy_details : array() );
		$card = is_array( $pm['card'] ?? null ) ? $pm['card'] : array();

		$type = is_array( $payment_method ) ? ( $payment_method['type'] ?? '' ) : (string) ( $payment_method ?? '' );

		$brand = $card['brand'] ?? ( $card['network'] ?? '' );
		$last4 = $card['last4'] ?? '';
		if ( '' === $last4 && ! empty( $card['card_number'] ) && is_string( $card['card_number'] ) ) {
			$digits = preg_replace( '/\D/', '', $card['card_number'] );
			$last4  = strlen( $digits ) >= 4 ? substr( $digits, -4 ) : '';
		}

		return array(
			'type'  => sanitize_text_field( is_string( $type ) ? $type : '' ),
			'brand' => sanitize_text_field( is_string( $brand ) ? $brand : '' ),
			'last4' => preg_match( '/^[0-9]{4}$/', (string) $last4 ) ? (string) $last4 : '',
		);
	}

	/**
	 * Whether the order is already paid (or paid and refunded).
	 *
	 * Used to stop late or out-of-order "failed"/"canceled" events from
	 * downgrading an order that has already been paid.
	 *
	 * @param WC_Order $order The order.
	 * @return bool
	 */
	public static function is_paid_status( $order ) {
		return $order->has_status( array( 'processing', 'completed', 'refunded' ) );
	}

	/**
	 * Compare the amount/currency reported by UQPAY with the order.
	 *
	 * Fields that UQPAY did not report are skipped, so this never blocks a
	 * payment just because a field is missing from a response.
	 *
	 * @param WC_Order $order    The order.
	 * @param mixed    $amount   Amount reported by UQPAY (decimal, e.g. "100.00"), or null.
	 * @param mixed    $currency Currency reported by UQPAY, or null.
	 * @return string Empty string when they match; otherwise a description of the mismatch.
	 */
	public static function get_amount_mismatch( $order, $amount, $currency ) {
		$problems = array();

		if ( null !== $amount && '' !== $amount ) {
			$expected = self::format_amount( $order->get_total() );
			$reported = is_numeric( $amount ) ? self::format_amount( $amount ) : sanitize_text_field( (string) $amount );
			if ( $reported !== $expected ) {
				$problems[] = 'amount ' . $reported . ' (expected ' . $expected . ')';
			}
		}

		if ( null !== $currency && '' !== $currency ) {
			$reported_currency = strtoupper( sanitize_text_field( (string) $currency ) );
			if ( strtoupper( $order->get_currency() ) !== $reported_currency ) {
				$problems[] = 'currency ' . $reported_currency . ' (expected ' . strtoupper( $order->get_currency() ) . ')';
			}
		}

		return implode( ', ', $problems );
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
	 *     @type mixed  $amount     Amount reported by UQPAY (optional; verified against the order).
	 *     @type mixed  $currency   Currency reported by UQPAY (optional; verified against the order).
	 * }
	 * @return bool True if order was completed, false if already completed.
	 */
	public static function complete_order( $order, $args ) {
		// Fast-path: skip lock acquisition when clearly already completed.
		if ( in_array( $order->get_status(), array( 'processing', 'completed' ), true ) ) {
			return false;
		}

		// Never mark an order paid when UQPAY reports a different amount or
		// currency (e.g. the cart changed after the payment intent was created).
		// The order is put on hold for the merchant to review instead.
		$mismatch = self::get_amount_mismatch( $order, $args['amount'] ?? null, $args['currency'] ?? null );
		if ( '' !== $mismatch ) {
			UQPAY_Logger::log( 'complete_order: amount/currency mismatch for order #' . $order->get_id() . ': ' . $mismatch, 'error' );
			if ( ! $order->has_status( 'on-hold' ) ) {
				$order->update_status(
					'on-hold',
					sprintf(
						/* translators: 1: Payment Intent ID 2: mismatch description */
						__( 'UQPAY reported a successful payment (PI: %1$s) that does not match this order: %2$s. The order was not marked as paid. Please review it in the UQPAY dashboard.', 'uqpay-payment-gateway-for-woocommerce' ),
						sanitize_text_field( $args['pi_id'] ?? '' ),
						$mismatch
					)
				);
			}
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
