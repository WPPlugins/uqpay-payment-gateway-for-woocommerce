<?php
/**
 * UQPAY Return Handler.
 *
 * Handles the customer redirect back from checkout.uqpay.com after payment.
 * Verifies payment status via API, updates order, and redirects to appropriate page.
 *
 * Registered at: /wc-api/uqpay_return
 */

defined( 'ABSPATH' ) || exit;

class UQPAY_Return_Handler {

	/**
	 * Handle the return from hosted checkout.
	 *
	 * URL: /wc-api/uqpay_return?order_id=X&key=wc_order_xxx&pi_id=pi_xxx
	 */
	public function handle() {
		// Security note: This endpoint does not use wp_verify_nonce() because the
		// redirect originates from UQPAY's hosted checkout (a third-party domain)
		// which cannot embed a WordPress nonce. Instead, a cryptographic single-use
		// return token (32-char random string verified via hash_equals) is used to
		// authenticate the request. See the token validation below.

		// All verification data is packed into a single 'uqpay_data' param.
		// UQPAY portal appends "?p=success" to the success_url, which gets
		// tacked onto the end of our base64 value (e.g. "eyJ...In0=?p=success").
		// Strip everything from the first '?' onwards BEFORE sanitizing,
		// because the base64 allowlist would remove '?' and leave 'psuccess'
		// glued to the payload, corrupting the base64 decode.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Return from third-party hosted checkout; uses cryptographic token instead of nonce.
		$raw_param  = sanitize_text_field( wp_unslash( $_GET['uqpay_data'] ?? '' ) );
		$clean_data = strtok( $raw_param, '?' );

		// Now apply base64url allowlist to the isolated payload.
		$clean_data = preg_replace( '/[^A-Za-z0-9\-_=]/', '', $clean_data );

		$decoded = json_decode( base64_decode( strtr( $clean_data, '-_', '+/' ) ), true );

		if ( ! is_array( $decoded ) ) {
			UQPAY_Logger::log( 'Return handler: invalid uqpay_data payload', 'error' );
			wp_safe_redirect( wc_get_checkout_url() );
			exit;
		}

		// Sanitize values from the decoded JSON before use — json_decode does
		// not sanitize, and the payload originates from a query string.
		$order_id = absint( $decoded['o'] ?? 0 );
		$token    = sanitize_text_field( $decoded['t'] ?? '' );

		UQPAY_Logger::log( 'Return handler: order_id=' . $order_id );

		// Validate order exists.
		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			UQPAY_Logger::log( 'Return handler: invalid order_id ' . $order_id, 'error' );
			wp_safe_redirect( wc_get_checkout_url() );
			exit;
		}

		// Defence-in-depth: if both the order owner and the current visitor are
		// authenticated users, make sure they match.  This blocks a logged-in
		// attacker from using a leaked return URL that belongs to a different
		// customer.  We intentionally skip this check when either side is 0
		// (guest) so that:
		//   - Guest orders are unaffected (customer_id = 0).
		//   - Logged-in users whose WP session expired during a slow payment
		//     still pass through (current_user = 0).
		// In both cases the cryptographic return-token check below remains the
		// primary gate.
		$order_customer_id = $order->get_customer_id();
		$current_user_id   = get_current_user_id();
		if ( $order_customer_id && $current_user_id && $order_customer_id !== $current_user_id ) {
			UQPAY_Logger::log( 'Return handler: user mismatch for order #' . $order_id . ' (expected ' . $order_customer_id . ', got ' . $current_user_id . ')', 'error' );
			wp_safe_redirect( wc_get_checkout_url() );
			exit;
		}

		// Verify ownership via the return token stored in order meta.
		$stored_token = $order->get_meta( '_uqpay_return_token' );

		if ( empty( $token ) || empty( $stored_token ) || ! hash_equals( $stored_token, $token ) ) {
			UQPAY_Logger::log( 'Return handler: invalid return token for order #' . $order_id, 'error' );
			wp_safe_redirect( wc_get_checkout_url() );
			exit;
		}

		// Link this order to the WC session so the Blocks order confirmation page
		// shows full order details without requiring email verification.
		// Without this, guest orders that exceed the 10-minute grace period
		// would show an email verification form instead.
		if ( WC()->session ) {
			WC()->session->set( 'store_api_draft_order', $order->get_id() );
		}

		// If order is already completed (e.g. by webhook), go straight to thank-you.
		if ( in_array( $order->get_status(), array( 'processing', 'completed' ), true ) ) {
			UQPAY_Logger::log( 'Return handler: order #' . $order_id . ' already completed, redirecting to thank-you.' );
			// Cart may not have been emptied if the webhook completed the order
			// before the customer's browser returned from hosted checkout.
			if ( WC()->cart ) {
				WC()->cart->empty_cart();
			}
			wp_safe_redirect( $this->get_return_url( $order ) );
			exit;
		}

		// Verify payment status via API.
		$stored_pi = $order->get_meta( UQPAY_META_PI_ID );
		if ( empty( $stored_pi ) ) {
			UQPAY_Logger::log( 'Return handler: no PI stored for order #' . $order_id, 'error' );
			wc_add_notice( __( 'Payment verification failed. Please contact support.', 'uqpay-payment-gateway-for-woocommerce' ), 'error' );
			wp_safe_redirect( wc_get_checkout_url() );
			exit;
		}

		// Use the environment stored on the order (set during process_payment),
		// not the current global testmode setting. This ensures we verify against
		// the same API environment that created the PI, even if the merchant
		// has since toggled testmode.
		$order_env = $order->get_meta( UQPAY_META_ENVIRONMENT );
		$creds     = UQPAY_Helper::get_credentials_for_environment( $order_env );

		$api = new UQPAY_API( $creds['client_id'], $creds['client_secret'], $creds['is_sandbox'] );
		$result = $api->retrieve_payment_intent( $stored_pi );

		if ( ! $result['success'] ) {
			UQPAY_Logger::log( 'Return handler: API verification failed for order #' . $order_id . ': ' . sanitize_text_field( $result['message'] ?? '' ), 'error' );
			// Don't fail the order here — webhook may still arrive.
			// Redirect to order-received page which shows pending status.
			wp_safe_redirect( $this->get_return_url( $order ) );
			exit;
		}

		$intent = is_array( $result['data'] ?? null ) ? $result['data'] : array();
		$status = sanitize_text_field( $intent['intent_status'] ?? '' );

		if ( UQPAY_STATUS_SUCCEEDED === $status ) {
			$this->complete_order( $order, $intent );
			wp_safe_redirect( $this->get_return_url( $order ) );
			exit;
		}

		if ( in_array( $status, array( 'FAILED', 'CANCELLED', 'CANCELED', 'EXPIRED' ), true ) ) {
			$order->update_status( 'failed', sprintf(
				/* translators: %s: Payment status from UQPAY */
				__( 'UQPAY payment not completed. Status: %s', 'uqpay-payment-gateway-for-woocommerce' ),
				$status
			) );
			wc_add_notice( __( 'Payment was not completed. Please try again.', 'uqpay-payment-gateway-for-woocommerce' ), 'error' );
			wp_safe_redirect( wc_get_checkout_url() );
			exit;
		}

		// The hosted checkout sent the customer to the failure URL and the payment
		// has not succeeded: send them back to checkout to try again instead of
		// showing an "order received" page. The order stays pending.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Return from third-party hosted checkout; request already authenticated by the return token.
		$result_flag = isset( $_GET['uqpay_result'] ) ? sanitize_key( wp_unslash( $_GET['uqpay_result'] ) ) : '';
		if ( 'failed' === $result_flag ) {
			UQPAY_Logger::log( 'Return handler: order #' . $order_id . ' returned via failure URL, status ' . $status . '.' );
			wc_add_notice( __( 'Payment was not completed. Please try again.', 'uqpay-payment-gateway-for-woocommerce' ), 'error' );
			wp_safe_redirect( wc_get_checkout_url() );
			exit;
		}

		// Status is still pending/processing on UQPAY side — redirect to thank-you.
		// Webhook will complete the order when payment finalizes.
		UQPAY_Logger::log( 'Return handler: order #' . $order_id . ' status still ' . $status . ', redirecting to thank-you (webhook will finalize).' );
		wp_safe_redirect( $this->get_return_url( $order ) );
		exit;
	}

	/**
	 * Complete order after successful payment verification.
	 *
	 * @param WC_Order $order  The WooCommerce order.
	 * @param array    $intent Payment intent data from API.
	 */
	private function complete_order( $order, $intent ) {
		$attempt = is_array( $intent['latest_payment_attempt'] ?? null ) ? $intent['latest_payment_attempt'] : array();
		$pm      = UQPAY_Helper::extract_payment_method( $attempt['payment_method'] ?? null, $attempt['payment_method_details'] ?? null );

		$completed = UQPAY_Helper::complete_order( $order, array(
			'pi_id'      => sanitize_text_field( $intent['payment_intent_id'] ?? '' ),
			'method'     => '' !== $pm['type'] ? $pm['type'] : 'hosted_checkout',
			'attempt_id' => sanitize_text_field( (string) ( $attempt['attempt_id'] ?? ( $attempt['payment_attempt_id'] ?? '' ) ) ),
			'card_brand' => $pm['brand'],
			'card_last4' => $pm['last4'],
			'source'     => 'UQPAY payment (hosted checkout)',
			'amount'     => $intent['amount'] ?? null,
			'currency'   => $intent['currency'] ?? null,
		) );

		if ( $completed && WC()->cart ) {
			WC()->cart->empty_cart();
		}
	}

	/**
	 * Get the WooCommerce thank-you page URL for an order.
	 *
	 * @param WC_Order $order The order.
	 * @return string
	 */
	private function get_return_url( $order ) {
		return $order->get_checkout_order_received_url();
	}
}
