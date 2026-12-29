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
		// which cannot embed a WordPress nonce. Instead, a cryptographic per-order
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

		// Where to try again. The payment page URL contains the order key: only
		// use it here, after the token check.
		$retry_url = wc_get_checkout_url();
		if ( ! empty( $decoded['p'] ) ) {
			$retry_url = $order->get_checkout_payment_url();
			// Guests who came from a payment link have no session yet, and the
			// error message would be lost.
			if ( WC()->session && ! WC()->session->has_session() ) {
				WC()->session->set_customer_session_cookie( true );
			}
		}

		// Link this order to the WC session so the Blocks order confirmation page
		// shows full order details without requiring email verification.
		// Without this, guest orders that exceed the 10-minute grace period
		// would show an email verification form instead.
		if ( WC()->session ) {
			WC()->session->set( 'store_api_draft_order', $order->get_id() );
		}

		if ( empty( UQPAY_Helper::get_intents( $order ) ) ) {
			if ( UQPAY_Helper::is_paid_status( $order ) ) {
				wp_safe_redirect( $this->get_return_url( $order ) );
				exit;
			}
			UQPAY_Logger::log( 'Return handler: no PI stored for order #' . $order_id, 'error' );
			wc_add_notice( __( 'Payment verification failed. Please contact support.', 'uqpay-payment-gateway-for-woocommerce' ), 'error' );
			wp_safe_redirect( wc_get_checkout_url() );
			exit;
		}

		// Verify payment status via API. This checks every payment intent of the
		// order that is still open: the customer may have paid in an old tab. An
		// order that is already paid is checked too, to find a second payment.
		$state = UQPAY_Helper::sync_order_from_uqpay( $order, 'UQPAY payment (hosted checkout)' );
		$order = UQPAY_Helper::get_fresh_order( $order_id );
		if ( ! $order ) {
			wp_safe_redirect( wc_get_checkout_url() );
			exit;
		}

		if ( 'paid' === $state ) {
			// Cart may not have been emptied if the webhook completed the order
			// before the customer's browser returned from hosted checkout.
			if ( WC()->cart ) {
				WC()->cart->empty_cart();
			}
			wp_safe_redirect( $this->get_return_url( $order ) );
			exit;
		}

		// Only the current intent says whether the order can still be paid.
		$pi_id  = (string) $order->get_meta( UQPAY_META_PI_ID );
		$status = UQPAY_Helper::get_intents( $order )[ $pi_id ]['final'] ?? '';

		if ( 'unpaid' === $state && '' !== $status ) {
			UQPAY_Helper::close_unpaid_order( $order, $pi_id, 'failed', sprintf(
				/* translators: %s: Payment status from UQPAY */
				__( 'UQPAY payment not completed. Status: %s', 'uqpay-payment-gateway-for-woocommerce' ),
				$status
			) );
			wc_add_notice( __( 'Payment was not completed. Please try again.', 'uqpay-payment-gateway-for-woocommerce' ), 'error' );
			wp_safe_redirect( $retry_url );
			exit;
		}

		// The hosted checkout sent the customer to the failure URL and the payment
		// has not succeeded: send them back to checkout to try again instead of
		// showing an "order received" page. The order stays pending.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Return from third-party hosted checkout; request already authenticated by the return token.
		$result_flag = isset( $_GET['uqpay_result'] ) ? sanitize_key( wp_unslash( $_GET['uqpay_result'] ) ) : '';
		if ( 'failed' === $result_flag && ! $order->has_status( 'on-hold' ) ) {
			UQPAY_Logger::log( 'Return handler: order #' . $order_id . ' returned via failure URL, state ' . $state . '.' );
			wc_add_notice( __( 'Payment was not completed. Please try again.', 'uqpay-payment-gateway-for-woocommerce' ), 'error' );
			wp_safe_redirect( $retry_url );
			exit;
		}

		// Status is still pending/processing on UQPAY side, or UQPAY could not be
		// reached — redirect to thank-you. Webhook will complete the order when
		// payment finalizes.
		UQPAY_Logger::log( 'Return handler: order #' . $order_id . ' state ' . $state . ', redirecting to thank-you (webhook will finalize).' );
		wp_safe_redirect( $this->get_return_url( $order ) );
		exit;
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
