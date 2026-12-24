<?php
/**
 * UQPAY Webhook Handler.
 *
 * Receives webhook events from UQPAY at: /wc-api/uqpay_webhook
 * Verifies HMAC-SHA512 signature, deduplicates events, updates order status.
 *
 * This is the safety net: even if the customer's browser closes or JS fails,
 * the webhook ensures the order status is updated correctly.
 */

defined( 'ABSPATH' ) || exit;

class UQPAY_Webhook {

	/**
	 * Handle incoming webhook request.
	 */
	public function handle() {
		$raw_payload = file_get_contents( 'php://input' );
		$timestamp   = isset( $_SERVER['HTTP_X_WK_TIMESTAMP'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_X_WK_TIMESTAMP'] ) ) : '';
		$signature   = isset( $_SERVER['HTTP_X_WK_SIGNATURE'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_X_WK_SIGNATURE'] ) ) : '';

		// Reject stale timestamps (5-minute tolerance).
		// UQPAY sends x-wk-timestamp in milliseconds (13 digits); accept seconds
		// too, matching UQPAY's official SDK. The raw header string is still used
		// for the signature below.
		$timestamp_seconds = preg_match( '/^[0-9]{1,16}$/', $timestamp ) ? (int) $timestamp : 0;
		if ( $timestamp_seconds >= 1000000000000 ) {
			$timestamp_seconds = intdiv( $timestamp_seconds, 1000 );
		}
		if ( ! $timestamp_seconds || abs( time() - $timestamp_seconds ) > 300 ) {
			UQPAY_Logger::log( 'Webhook rejected: missing or stale timestamp.', 'error' );
			status_header( 401 );
			exit( 'Invalid timestamp' );
		}

		// Verify HMAC-SHA512 signature.
		// Try the current environment's secret first, then fall back to the other.
		// This handles the case where a webhook arrives from an environment that
		// no longer matches the current testmode setting (e.g. merchant toggled
		// from sandbox to live, but a sandbox webhook is still in flight).
		$card_settings  = get_option( UQPAY_SETTINGS_KEY, array() );
		$test_secret    = $card_settings['test_webhook_secret'] ?? '';
		$live_secret    = $card_settings['live_webhook_secret'] ?? '';
		$testmode       = ( $card_settings['testmode'] ?? 'yes' ) === 'yes';
		$primary_secret = $testmode ? $test_secret : $live_secret;
		$fallback_secret = $testmode ? $live_secret : $test_secret;

		$secrets_to_try = array_filter( array( $primary_secret, $fallback_secret ) );

		if ( empty( $secrets_to_try ) ) {
			UQPAY_Logger::log( 'Webhook rejected: no webhook secret configured.', 'error' );
			status_header( 403 );
			exit( 'Webhook secret not configured' );
		}

		$signature_valid = false;
		foreach ( $secrets_to_try as $secret ) {
			$expected = hash_hmac( 'sha512', $raw_payload . $timestamp, $secret );
			if ( hash_equals( $expected, $signature ) ) {
				$signature_valid = true;
				break;
			}
		}

		if ( ! $signature_valid ) {
			UQPAY_Logger::log( 'Webhook signature verification failed.', 'error' );
			status_header( 401 );
			exit( 'Invalid signature' );
		}

		$event = json_decode( $raw_payload, true );

		if ( ! is_array( $event ) || empty( $event['event_type'] ) || empty( $event['data'] ) || ! is_array( $event['data'] ) ) {
			UQPAY_Logger::log( 'Webhook received invalid payload.', 'error' );
			status_header( 400 );
			exit( 'Invalid payload' );
		}

		// Sanitize the values we'll route on / log immediately after decode.
		// json_decode does not sanitize — values from php://input are still untrusted
		// from the parser's perspective even though the HMAC signature has been verified.
		$event_type = sanitize_text_field( $event['event_type'] );
		$event_id   = sanitize_text_field( $event['event_id'] ?? '' );

		UQPAY_Logger::log( 'Webhook received: ' . $event_type . ' | event_id: ' . $event_id );

		// Deduplicate by event_id — ignore events we've already processed.
		if ( $event_id && get_transient( 'uqpay_event_' . $event_id ) ) {
			UQPAY_Logger::log( 'Webhook duplicate event ignored: ' . $event_id );
			status_header( 200 );
			exit( 'Duplicate event' );
		}
		if ( $event_id ) {
			set_transient( 'uqpay_event_' . $event_id, true, 48 * HOUR_IN_SECONDS );
		}

		// Route by event type. Handlers sanitize each value they read from $data.
		$data = $event['data'];

		switch ( $event_type ) {
			case 'acquiring.payment_intent.succeeded':
				$this->handle_payment_succeeded( $data );
				break;

			case 'acquiring.payment_intent.failed':
				$this->handle_payment_failed( $data );
				break;

			case 'acquiring.payment_intent.canceled':
				$this->handle_payment_canceled( $data );
				break;

			case 'acquiring.refund.created':
				$this->handle_refund_created( $data );
				break;

			case 'acquiring.refund.succeeded':
				$this->handle_refund_succeeded( $data );
				break;

			case 'acquiring.refund.failed':
				$this->handle_refund_failed( $data );
				break;

			default:
				UQPAY_Logger::log( 'Unhandled webhook event type: ' . $event_type );
				break;
		}

		status_header( 200 );
		exit( 'OK' );
	}

	/**
	 * Handle payment succeeded event.
	 * Completes the WooCommerce order if not already done.
	 *
	 * @param array $data Event data.
	 */
	private function handle_payment_succeeded( $data ) {
		$order = $this->get_order_from_data( $data );
		if ( ! $order ) {
			UQPAY_Logger::log( 'Webhook succeeded: order not found for merchant_order_id: ' . sanitize_text_field( $data['merchant_order_id'] ?? '' ), 'warning' );
			return;
		}

		// Don't re-process if already completed by the return handler.
		if ( in_array( $order->get_status(), array( 'processing', 'completed' ), true ) ) {
			UQPAY_Logger::log( 'Webhook succeeded: order #' . $order->get_id() . ' already ' . $order->get_status() );
			return;
		}

		$pi_id = sanitize_text_field( $data['payment_intent_id'] ?? '' );

		// Cross-verify: PI in webhook must match the PI stored on the order.
		$stored_pi = $order->get_meta( UQPAY_META_PI_ID );
		if ( empty( $stored_pi ) ) {
			UQPAY_Logger::log( 'Webhook rejected: no stored PI on order #' . $order->get_id() . '. Webhook PI: ' . $pi_id, 'error' );
			return;
		}
		if ( $stored_pi !== $pi_id ) {
			UQPAY_Logger::log( 'Webhook rejected: PI mismatch on order #' . $order->get_id() . '. Stored: ' . $stored_pi . ', Webhook: ' . $pi_id, 'error' );
			return;
		}

		$pm = UQPAY_Helper::extract_payment_method( $data['payment_method'] ?? null );

		UQPAY_Helper::complete_order( $order, array(
			'pi_id'      => $pi_id,
			'method'     => $pm['type'],
			'attempt_id' => sanitize_text_field( (string) ( $data['payment_attempt_id'] ?? ( $data['attempt_id'] ?? '' ) ) ),
			'card_brand' => $pm['brand'],
			'card_last4' => $pm['last4'],
			'source'     => 'UQPAY webhook',
			'amount'     => $data['amount'] ?? null,
			'currency'   => $data['currency'] ?? null,
		) );

		UQPAY_Logger::log( 'Webhook: order #' . $order->get_id() . ' succeeded event processed, status now ' . $order->get_status() . '.' );
	}

	/**
	 * Handle payment failed event.
	 *
	 * @param array $data Event data.
	 */
	private function handle_payment_failed( $data ) {
		$order = $this->get_order_from_data( $data );
		if ( ! $order || 'failed' === $order->get_status() ) {
			return;
		}

		// A late or out-of-order "failed" event must never downgrade a paid order.
		if ( UQPAY_Helper::is_paid_status( $order ) ) {
			UQPAY_Logger::log( 'Webhook failed: order #' . $order->get_id() . ' is already ' . $order->get_status() . ', ignoring.' );
			return;
		}

		// Cross-verify PI matches.
		$pi_id     = sanitize_text_field( $data['payment_intent_id'] ?? '' );
		$stored_pi = $order->get_meta( UQPAY_META_PI_ID );
		if ( ! empty( $stored_pi ) && $stored_pi !== $pi_id ) {
			UQPAY_Logger::log( 'Webhook failed: PI mismatch on order #' . $order->get_id(), 'error' );
			return;
		}

		$order->update_status(
			'failed',
			sprintf(
				/* translators: %s: Payment Intent ID */
				__( 'UQPAY webhook: Payment failed. PI: %s', 'uqpay-payment-gateway-for-woocommerce' ),
				$pi_id
			)
		);

		UQPAY_Logger::log( 'Webhook: order #' . $order->get_id() . ' marked as failed.' );
	}

	/**
	 * Handle payment canceled event.
	 *
	 * @param array $data Event data.
	 */
	private function handle_payment_canceled( $data ) {
		$order = $this->get_order_from_data( $data );
		if ( ! $order || 'cancelled' === $order->get_status() ) {
			return;
		}

		// A late or out-of-order "canceled" event must never downgrade a paid order.
		if ( UQPAY_Helper::is_paid_status( $order ) ) {
			UQPAY_Logger::log( 'Webhook canceled: order #' . $order->get_id() . ' is already ' . $order->get_status() . ', ignoring.' );
			return;
		}

		// Cross-verify PI matches.
		$pi_id     = sanitize_text_field( $data['payment_intent_id'] ?? '' );
		$stored_pi = $order->get_meta( UQPAY_META_PI_ID );
		if ( ! empty( $stored_pi ) && $stored_pi !== $pi_id ) {
			UQPAY_Logger::log( 'Webhook canceled: PI mismatch on order #' . $order->get_id(), 'error' );
			return;
		}

		$reason = sanitize_text_field( $data['cancellation_reason'] ?? '' );
		$order->update_status(
			'cancelled',
			sprintf(
				/* translators: %s: Cancellation reason */
				__( 'UQPAY webhook: Payment canceled. Reason: %s', 'uqpay-payment-gateway-for-woocommerce' ),
				$reason ?: 'N/A'
			)
		);

		UQPAY_Logger::log( 'Webhook: order #' . $order->get_id() . ' marked as cancelled.' );
	}

	/**
	 * Find the WooCommerce order from webhook data.
	 *
	 * @param array $data Webhook event data containing merchant_order_id.
	 * @return WC_Order|null
	 */
	private function get_order_from_data( $data ) {
		$merchant_order_id = absint( $data['merchant_order_id'] ?? 0 );
		if ( empty( $merchant_order_id ) ) {
			return null;
		}

		$order = wc_get_order( $merchant_order_id );
		return $order ? $order : null;
	}

	/**
	 * Find the WooCommerce order from refund webhook data.
	 *
	 * Refund webhooks don't include merchant_order_id. We look up the order by:
	 * 1. metadata.wc_order_id (set by us when creating the refund from WC admin)
	 * 2. payment_intent_id stored in order meta (handles dashboard-initiated refunds)
	 *
	 * @param array $data Refund webhook event data.
	 * @return WC_Order|null
	 */
	private function get_order_from_refund_data( $data ) {
		// Try metadata.wc_order_id first (refunds initiated from WooCommerce).
		$metadata = is_array( $data['metadata'] ?? null ) ? $data['metadata'] : array();
		if ( ! empty( $metadata['wc_order_id'] ) ) {
			$order = wc_get_order( absint( $metadata['wc_order_id'] ) );
			if ( $order ) {
				return $order;
			}
		}

		// Fall back to searching by payment_intent_id (dashboard-initiated refunds).
		$pi_id_clean = sanitize_text_field( $data['payment_intent_id'] ?? '' );
		if ( empty( $pi_id_clean ) ) {
			return null;
		}
		// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Required: looking up order by payment intent ID for dashboard-initiated refunds.
		$orders      = wc_get_orders( array(
			'meta_query' => array(
				array(
					'key'   => UQPAY_META_PI_ID,
					'value' => $pi_id_clean,
				),
			),
			'limit'      => 1,
		) );

		if ( empty( $orders ) ) {
			return null;
		}

		// Cross-verify: ensure the found order's PI matches the webhook PI.
		$order = $orders[0];
		if ( $order->get_meta( UQPAY_META_PI_ID ) !== $pi_id_clean ) {
			UQPAY_Logger::log( 'Webhook refund: PI mismatch on order #' . $order->get_id() . '. Expected: ' . $pi_id_clean, 'error' );
			return null;
		}

		return $order;
	}

	/**
	 * Check if an order's refund processing is currently locked.
	 *
	 * @param WC_Order $order The order.
	 * @return bool True if locked.
	 */
	private function is_order_refund_locked( $order ) {
		$lock = $order->get_meta( UQPAY_META_REFUND_LOCK );
		return $lock && intval( $lock ) > time();
	}

	/**
	 * Handle refund created event.
	 *
	 * Adds an order note for audit trail. No action needed — the refund is
	 * still processing and will be confirmed by a succeeded/failed event.
	 *
	 * @param array $data Event data.
	 */
	private function handle_refund_created( $data ) {
		$order = $this->get_order_from_refund_data( $data );
		if ( ! $order ) {
			UQPAY_Logger::log( 'Webhook refund.created: order not found for PI: ' . sanitize_text_field( $data['payment_intent_id'] ?? '' ), 'warning' );
			return;
		}

		$refund_id = sanitize_text_field( $data['payment_refund_id'] ?? '' );
		$amount    = sanitize_text_field( $data['amount'] ?? '' );
		$currency  = sanitize_text_field( $data['currency'] ?? '' );

		$order->add_order_note(
			sprintf(
				/* translators: 1: Refund ID 2: Amount 3: Currency */
				__( 'UQPAY webhook: Refund created. Refund ID: %1$s, Amount: %2$s %3$s', 'uqpay-payment-gateway-for-woocommerce' ),
				$refund_id,
				$amount,
				$currency
			)
		);

		UQPAY_Logger::log( 'Webhook: refund created for order #' . $order->get_id() . ', refund: ' . $refund_id );
	}

	/**
	 * Handle refund succeeded event.
	 *
	 * Two cases:
	 * 1. WC-initiated: refund ID matches stored meta → add confirmation note.
	 * 2. Dashboard-initiated: no match → create WC refund record via wc_create_refund().
	 *
	 * @param array $data Event data.
	 */
	private function handle_refund_succeeded( $data ) {
		$order = $this->get_order_from_refund_data( $data );
		if ( ! $order ) {
			UQPAY_Logger::log( 'Webhook refund.succeeded: order not found for PI: ' . sanitize_text_field( $data['payment_intent_id'] ?? '' ), 'warning' );
			return;
		}

		// If the order is refund-locked, the admin flow is still processing. Skip.
		if ( $this->is_order_refund_locked( $order ) ) {
			UQPAY_Logger::log( 'Webhook refund.succeeded: order #' . $order->get_id() . ' is refund-locked, skipping.' );
			return;
		}

		$refund_id    = sanitize_text_field( $data['payment_refund_id'] ?? '' );
		$amount_float = floatval( $data['amount'] ?? 0 );
		$currency     = sanitize_text_field( $data['currency'] ?? '' );
		$reason       = sanitize_text_field( $data['reason'] ?? '' );

		if ( $amount_float <= 0 ) {
			UQPAY_Logger::log( 'Webhook refund.succeeded: invalid amount for order #' . $order->get_id() . ', refund: ' . $refund_id, 'error' );
			return;
		}

		// Dedup: check if this refund was initiated from WooCommerce admin.
		// Retrieves ALL stored refund IDs to support multiple partial refunds.
		$all_refund_ids = array();
		foreach ( $order->get_meta_data() as $meta ) {
			if ( $meta->key === UQPAY_META_REFUND_ID ) {
				$all_refund_ids[] = $meta->value;
			}
		}

		if ( in_array( $refund_id, $all_refund_ids, true ) ) {
			// WC-initiated — refund record already exists. Just confirm.
			$order->add_order_note(
				sprintf(
					/* translators: 1: Refund ID 2: Amount 3: Currency */
					__( 'UQPAY webhook: Refund confirmed. Refund ID: %1$s, Amount: %2$s %3$s', 'uqpay-payment-gateway-for-woocommerce' ),
					$refund_id,
					UQPAY_Helper::format_amount( $amount_float ),
					$currency
				)
			);

			UQPAY_Logger::log( 'Webhook: refund confirmed for order #' . $order->get_id() . ', refund: ' . $refund_id );
			return;
		}

		// Dashboard-initiated — create WC refund record to keep totals in sync.
		// refund_payment => false prevents calling process_refund() again.
		// line_items is intentionally omitted — external refunds cannot be mapped
		// to specific order items. WooCommerce handles this as an amount-only refund.
		$refund = wc_create_refund( array(
			'order_id'       => $order->get_id(),
			'amount'         => $amount_float,
			'reason'         => $reason ?: __( 'Refund via UQPAY dashboard', 'uqpay-payment-gateway-for-woocommerce' ),
			'refund_payment' => false,
		) );

		if ( is_wp_error( $refund ) ) {
			UQPAY_Logger::log(
				'Webhook refund.succeeded: failed to create WC refund for order #' . $order->get_id() . ': ' . $refund->get_error_message(),
				'error'
			);
			$order->add_order_note(
				sprintf(
					/* translators: 1: Refund ID 2: Amount 3: Currency 4: Error */
					__( 'UQPAY webhook: Refund succeeded (ID: %1$s, %2$s %3$s) but WooCommerce refund record could not be created: %4$s', 'uqpay-payment-gateway-for-woocommerce' ),
					$refund_id,
					UQPAY_Helper::format_amount( $amount_float ),
					$currency,
					$refund->get_error_message()
				)
			);
			return;
		}

		// UQPAY paid this refund. Without the flag it could be mistaken for a
		// refund record that was never sent (see get_unsent_refund_record()).
		$refund->set_refunded_payment( true );
		$refund->save();

		// Store refund ID using add_meta_data to support multiple partial refunds.
		$order->add_meta_data( UQPAY_META_REFUND_ID, $refund_id, false );
		$order->save();

		$order->add_order_note(
			sprintf(
				/* translators: 1: Refund ID 2: Amount 3: Currency */
				__( 'UQPAY webhook: Refund from UQPAY dashboard succeeded. Refund ID: %1$s, Amount: %2$s %3$s. WooCommerce refund record created.', 'uqpay-payment-gateway-for-woocommerce' ),
				$refund_id,
				UQPAY_Helper::format_amount( $amount_float ),
				$currency
			)
		);

		UQPAY_Logger::log( 'Webhook: dashboard refund synced for order #' . $order->get_id() . ', refund: ' . $refund_id );
	}

	/**
	 * Handle refund failed event.
	 *
	 * Adds an order note alerting the merchant that the refund failed.
	 *
	 * @param array $data Event data.
	 */
	private function handle_refund_failed( $data ) {
		$order = $this->get_order_from_refund_data( $data );
		if ( ! $order ) {
			UQPAY_Logger::log( 'Webhook refund.failed: order not found for PI: ' . sanitize_text_field( $data['payment_intent_id'] ?? '' ), 'warning' );
			return;
		}

		$refund_id = sanitize_text_field( $data['payment_refund_id'] ?? '' );
		$amount    = sanitize_text_field( $data['amount'] ?? '' );
		$currency  = sanitize_text_field( $data['currency'] ?? '' );
		$reason    = sanitize_text_field( $data['reason'] ?? '' );

		$order->add_order_note(
			sprintf(
				/* translators: 1: Refund ID 2: Amount 3: Currency 4: Reason */
				__( 'UQPAY webhook: Refund FAILED. Refund ID: %1$s, Amount: %2$s %3$s, Reason: %4$s. Please retry or contact UQPAY support.', 'uqpay-payment-gateway-for-woocommerce' ),
				$refund_id,
				$amount,
				$currency,
				$reason ?: 'N/A'
			)
		);

		UQPAY_Logger::log( 'Webhook: refund FAILED for order #' . $order->get_id() . ', refund: ' . $refund_id, 'error' );
	}
}
