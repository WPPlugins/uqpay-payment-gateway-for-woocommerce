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

	/** @var string[] Environments ('sandbox', 'live') whose secret signed the current event. */
	private $environments = array();

	/** @var WC_Order|null Order whose event was signed with the other environment's secret. */
	private $unverified_order = null;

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
		$secrets_to_try = array_filter(
			$testmode
				? array( 'sandbox' => $test_secret, 'live' => $live_secret )
				: array( 'live' => $live_secret, 'sandbox' => $test_secret )
		);

		if ( empty( $secrets_to_try ) ) {
			UQPAY_Logger::log( 'Webhook rejected: no webhook secret configured.', 'error' );
			status_header( 403 );
			exit( 'Webhook secret not configured' );
		}

		// Every environment whose secret matches: an event may only change orders
		// of that environment (see is_own_intent()).
		foreach ( $secrets_to_try as $environment => $secret ) {
			$expected = hash_hmac( 'sha512', $raw_payload . $timestamp, $secret );
			if ( hash_equals( $expected, $signature ) ) {
				$this->environments[] = $environment;
			}
		}

		if ( ! $this->environments ) {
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

		// UQPAY sends an event again (same event_id, up to 5 times in about 8
		// minutes) until it gets a 200. Set the error status first, so an event is
		// also sent again when another plugin's hook stops PHP.
		status_header( 503 );
		try {
			$handled = $this->process_event( $event_type, $event['data'] );
		} catch ( \Throwable $e ) {
			UQPAY_Logger::log( 'Webhook error in ' . $event_type . ' | event_id: ' . $event_id . ': ' . $e->getMessage(), 'error' );
			$handled = false;
		}

		if ( ! $handled ) {
			UQPAY_Logger::log( 'Webhook not processed yet, waiting for redelivery: ' . $event_type . ' | event_id: ' . $event_id, 'warning' );
			exit( 'Try again later' );
		}

		// Only a handled event is a duplicate when it arrives again.
		if ( $event_id ) {
			set_transient( 'uqpay_event_' . $event_id, true, 48 * HOUR_IN_SECONDS );
		}

		status_header( 200 );
		exit( 'OK' );
	}

	/**
	 * Route an event to its handler. Handlers sanitize each value they read.
	 *
	 * @param string $event_type Event type.
	 * @param array  $data       Event data.
	 * @return bool False when the event must be sent again (a handler returned
	 *              false); true when it was handled or can never be handled.
	 */
	private function process_event( $event_type, $data ) {
		$result = true;

		switch ( $event_type ) {
			case 'acquiring.payment_intent.succeeded':
				$result = $this->handle_payment_succeeded( $data );
				break;

			case 'acquiring.payment_intent.failed':
				$result = $this->handle_payment_failed( $data );
				break;

			case 'acquiring.cancel.succeeded':
			case 'acquiring.payment_intent.canceled': // Earlier name.
				$result = $this->handle_payment_canceled( $data );
				break;

			case 'acquiring.refund.created':
				$result = $this->handle_refund_created( $data );
				break;

			case 'acquiring.refund.succeeded':
				$result = $this->handle_refund_succeeded( $data );
				break;

			case 'acquiring.refund.failed':
				$result = $this->handle_refund_failed( $data );
				break;

			default:
				UQPAY_Logger::log( 'Unhandled webhook event type: ' . $event_type );
				break;
		}

		return false !== $result;
	}

	/**
	 * Handle payment succeeded event.
	 * Completes the WooCommerce order if not already done. The payment may be for
	 * an intent that was replaced by a later attempt.
	 *
	 * @param array $data Event data.
	 * @return bool|void False to have the event sent again.
	 */
	private function handle_payment_succeeded( $data ) {
		$order = $this->get_order_from_data( $data );
		if ( ! $order && $this->unverified_order ) {
			// Don't trust the event, but don't lose the payment either: ask UQPAY.
			return 'unknown' !== UQPAY_Helper::sync_order_from_uqpay( $this->unverified_order, 'UQPAY status check' );
		}
		if ( ! $order ) {
			UQPAY_Logger::log( 'Webhook succeeded: order not found for merchant_order_id: ' . sanitize_text_field( $data['merchant_order_id'] ?? '' ), 'warning' );
			return;
		}

		$pm     = UQPAY_Helper::extract_payment_method( $data['payment_method'] ?? null );
		$result = UQPAY_Helper::complete_order( $order, array(
			'pi_id'      => sanitize_text_field( $data['payment_intent_id'] ?? '' ),
			'method'     => $pm['type'],
			'attempt_id' => sanitize_text_field( (string) ( $data['payment_attempt_id'] ?? ( $data['attempt_id'] ?? '' ) ) ),
			'card_brand' => $pm['brand'],
			'card_last4' => $pm['last4'],
			'source'     => 'UQPAY webhook',
			'amount'     => $data['amount'] ?? null,
			'currency'   => $data['currency'] ?? null,
		) );

		UQPAY_Logger::log( 'Webhook: order #' . $order->get_id() . ' succeeded event processed, result: ' . $result . '.' );
		return 'error' !== $result;
	}

	/**
	 * Handle payment failed event.
	 *
	 * @param array $data Event data.
	 * @return bool|void False to have the event sent again.
	 */
	private function handle_payment_failed( $data ) {
		$order = $this->get_order_from_data( $data );
		if ( ! $order ) {
			return;
		}

		$pi_id = sanitize_text_field( $data['payment_intent_id'] ?? '' );
		return UQPAY_Helper::close_unpaid_order(
			$order,
			$pi_id,
			'failed',
			sprintf(
				/* translators: %s: Payment Intent ID */
				__( 'UQPAY webhook: Payment failed. PI: %s', 'uqpay-payment-gateway-for-woocommerce' ),
				$pi_id
			)
		);
	}

	/**
	 * Handle payment canceled event. The order is set to Failed, not Cancelled, so
	 * the customer can still pay it.
	 *
	 * @param array $data Event data.
	 * @return bool|void False to have the event sent again.
	 */
	private function handle_payment_canceled( $data ) {
		$order = $this->get_order_from_data( $data );
		if ( ! $order ) {
			return;
		}

		$pi_id = sanitize_text_field( $data['payment_intent_id'] ?? '' );
		if ( UQPAY_Helper::get_paid_intent_id( $order ) === $pi_id ) {
			return UQPAY_Helper::note_cancelled_payment( $order, $pi_id );
		}
		return UQPAY_Helper::close_unpaid_order(
			$order,
			$pi_id,
			'failed',
			sprintf(
				/* translators: %s: Payment Intent ID */
				__( 'UQPAY webhook: Payment canceled. PI: %s', 'uqpay-payment-gateway-for-woocommerce' ),
				$pi_id
			)
		);
	}

	/**
	 * Whether a payment intent was created by this site for this order, in the
	 * environment whose secret signed the event.
	 *
	 * Several sites can share a UQPAY account and receive each other's signed
	 * events, with the same order numbers. Order IDs in an event prove nothing.
	 *
	 * @param WC_Order $order The order.
	 * @param string   $pi_id Payment Intent ID from the event.
	 * @return bool
	 */
	private function is_own_intent( $order, $pi_id ) {
		$intent = UQPAY_Helper::get_intents( $order )[ $pi_id ] ?? null;
		if ( null === $intent ) {
			UQPAY_Logger::log( 'Webhook ignored: PI ' . $pi_id . ' was not created for order #' . $order->get_id() . '.', 'warning' );
			return false;
		}
		if ( '' !== $intent['env'] && ! in_array( $intent['env'], $this->environments, true ) ) {
			UQPAY_Logger::log( 'Webhook not trusted: signed with the ' . implode( '/', $this->environments ) . ' webhook secret, but PI ' . $pi_id . ' of order #' . $order->get_id() . ' is a ' . $intent['env'] . ' payment. Check that the Test and Live Webhook Secret are saved in the right fields.', 'error' );
			$this->unverified_order = $order;
			return false;
		}
		return true;
	}

	/**
	 * Find the WooCommerce order from webhook data.
	 *
	 * @param array $data Webhook event data: payment_intent_id, and
	 *                    merchant_order_id except in cancel events.
	 * @return WC_Order|null
	 */
	private function get_order_from_data( $data ) {
		return $this->get_order_for_intent( $data['merchant_order_id'] ?? 0, $data );
	}

	/**
	 * Find the WooCommerce order from refund webhook data.
	 *
	 * Refund webhooks don't include merchant_order_id. metadata.wc_order_id is
	 * set by us for refunds from WC admin, but not for dashboard refunds.
	 *
	 * @param array $data Refund webhook event data.
	 * @return WC_Order|null
	 */
	private function get_order_from_refund_data( $data ) {
		return $this->get_order_for_intent( $data['metadata']['wc_order_id'] ?? 0, $data );
	}

	/**
	 * Get the order an event is about: always one that has the event's intent.
	 *
	 * @param mixed $order_id Order ID in the event, only a hint; may be empty.
	 * @param array $data     Event data.
	 * @return WC_Order|null
	 */
	private function get_order_for_intent( $order_id, $data ) {
		$pi_id = is_string( $data['payment_intent_id'] ?? null ) ? sanitize_text_field( $data['payment_intent_id'] ) : '';
		if ( '' === $pi_id ) {
			return null;
		}

		$order_id = is_scalar( $order_id ) ? absint( $order_id ) : 0;
		$order    = $order_id ? wc_get_order( $order_id ) : null;
		if ( ! $order instanceof WC_Order || ! $this->is_own_intent( $order, $pi_id ) ) {
			$order = UQPAY_Helper::find_order_by_intent( $pi_id );
		}

		return $order && $this->is_own_intent( $order, $pi_id ) ? $order : null;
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
	 * Takes the same lock as a refund from WC admin, so the two never work on an
	 * order at the same time. If the lock is taken, UQPAY sends the event again.
	 *
	 * @param array $data Event data.
	 * @return bool|void False to have the event sent again.
	 */
	private function handle_refund_succeeded( $data ) {
		$order = $this->get_order_from_refund_data( $data );
		if ( ! $order ) {
			UQPAY_Logger::log( 'Webhook refund.succeeded: order not found for PI: ' . sanitize_text_field( $data['payment_intent_id'] ?? '' ), 'warning' );
			return;
		}

		$order_id = $order->get_id();
		if ( ! UQPAY_Helper::lock( 'refund', $order_id, 5 ) ) {
			return false;
		}

		try {
			// The other request may have changed the order while this one waited.
			$order = UQPAY_Helper::get_fresh_order( $order_id );
			// The stored lock only counts without database locks: it stays behind
			// when PHP stops during a refund.
			if ( ! $order || ( ! UQPAY_Helper::$has_db_locks && intval( $order->get_meta( UQPAY_META_REFUND_LOCK ) ) > time() ) ) {
				return false;
			}
			return $this->record_refund( $order, $data );
		} finally {
			UQPAY_Helper::unlock( 'refund', $order_id );
		}
	}

	/**
	 * Record a completed refund, once.
	 *
	 * Two cases:
	 * 1. WC-initiated: refund ID is stored → add confirmation note.
	 * 2. Dashboard-initiated: no match → create WC refund record via wc_create_refund().
	 *
	 * @param WC_Order $order Fresh copy of the order, refund-locked.
	 * @param array    $data  Event data.
	 * @return bool|void False to have the event sent again.
	 */
	private function record_refund( $order, $data ) {
		$refund_id    = sanitize_text_field( $data['payment_refund_id'] ?? '' );
		$amount_float = floatval( $data['amount'] ?? 0 );
		$currency     = sanitize_text_field( $data['currency'] ?? '' );
		$reason       = sanitize_text_field( $data['reason'] ?? '' );
		$pi_id        = sanitize_text_field( $data['payment_intent_id'] );

		if ( $amount_float <= 0 ) {
			UQPAY_Logger::log( 'Webhook refund.succeeded: invalid amount for order #' . $order->get_id() . ', refund: ' . $refund_id, 'error' );
			return;
		}

		// Refund of a second payment: the order itself is still paid in full.
		if ( UQPAY_Helper::get_refund_intent_id( $order ) !== $pi_id ) {
			$order->add_order_note(
				sprintf(
					/* translators: 1: Refund ID 2: Amount 3: Currency 4: Payment Intent ID */
					__( 'UQPAY webhook: Refund succeeded for a payment that was not applied to this order. Refund ID: %1$s, Amount: %2$s %3$s, PI: %4$s. No WooCommerce refund was recorded.', 'uqpay-payment-gateway-for-woocommerce' ),
					$refund_id,
					UQPAY_Helper::format_amount( $amount_float ),
					$currency,
					$pi_id
				)
			);
			return;
		}

		// Dedup: check if this refund is already recorded. Checks ALL stored
		// refund IDs to support multiple partial refunds.
		$is_stored = in_array( $refund_id, UQPAY_Helper::get_stored_refund_ids( $order ), true );

		// A refund from WC admin that ended without an answer. If PHP stopped, its
		// WooCommerce refund record is still there without the refund ID.
		$pending = $order->get_meta( UQPAY_META_PENDING_REFUND );
		if ( ! $is_stored && is_array( $pending ) && ! empty( $pending['key'] ) && isset( $pending['amount'] )
			&& ( $data['metadata']['wc_refund_key'] ?? '' ) === $pending['key'] ) {
			$record = UQPAY_Helper::get_unsent_refund_record( $order, $pending );
			if ( $record && ! $order->get_meta( UQPAY_META_REFUND_LOCK ) && time() - (int) ( $pending['time'] ?? 0 ) < 2 * MINUTE_IN_SECONDS ) {
				return false; // WooCommerce is about to delete this record.
			}
			if ( $record ) {
				$record->set_refunded_payment( true );
				$record->save();
				$order->add_meta_data( UQPAY_META_REFUND_ID, $refund_id, false );
				$order->delete_meta_data( UQPAY_META_PENDING_REFUND );
				$order->delete_meta_data( UQPAY_META_REFUND_LOCK );
				$order->save_meta_data();
				$is_stored = true;
			}
		}

		if ( $is_stored ) {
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
		// The refund ID is saved together with the record: if PHP stops right after,
		// the event that is sent again finds it. The paid flag keeps the record from
		// being mistaken for one that was never sent (see get_unsent_refund_record()).
		$mark_refund = function ( $refund ) use ( $refund_id ) {
			$refund->set_refunded_payment( true );
			$refund->update_meta_data( UQPAY_META_REFUND_ID, $refund_id );
		};
		add_action( 'woocommerce_create_refund', $mark_refund );
		$refund = wc_create_refund( array(
			'order_id'       => $order->get_id(),
			'amount'         => $amount_float,
			'reason'         => $reason ?: __( 'Refund via UQPAY dashboard', 'uqpay-payment-gateway-for-woocommerce' ),
			'refund_payment' => false,
		) );
		remove_action( 'woocommerce_create_refund', $mark_refund );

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
	 * Adds an order note alerting the merchant that the refund failed. When
	 * WooCommerce already shows the refund as made, the store admin also gets an
	 * e-mail, once per refund. The refund record is left for the merchant.
	 *
	 * Takes the refund lock, so a refund that is still being saved is recognised.
	 *
	 * @param array $data Event data.
	 * @return bool|void False to have the event sent again.
	 */
	private function handle_refund_failed( $data ) {
		$order = $this->get_order_from_refund_data( $data );
		if ( ! $order ) {
			UQPAY_Logger::log( 'Webhook refund.failed: order not found for PI: ' . sanitize_text_field( $data['payment_intent_id'] ?? '' ), 'warning' );
			return;
		}

		$order_id = $order->get_id();
		if ( ! UQPAY_Helper::lock( 'refund', $order_id, 5 ) ) {
			return false;
		}

		try {
			$order = UQPAY_Helper::get_fresh_order( $order_id );
			if ( ! $order || ( ! UQPAY_Helper::$has_db_locks && intval( $order->get_meta( UQPAY_META_REFUND_LOCK ) ) > time() ) ) {
				return false;
			}
			$message = $this->record_failed_refund( $order, $data );
		} finally {
			UQPAY_Helper::unlock( 'refund', $order_id );
		}

		// Without the lock: a slow mail server must not block refunds.
		if ( $message ) {
			$this->email_failed_refund( $order, $message );
		}
		return false !== $message;
	}

	/**
	 * Add the note for a failed refund.
	 *
	 * @param WC_Order $order Fresh copy of the order, refund-locked.
	 * @param array    $data  Event data.
	 * @return string|bool Message to e-mail to the store admin, '' for none, or
	 *                     false to have the event sent again.
	 */
	private function record_failed_refund( $order, $data ) {
		$refund_id = sanitize_text_field( $data['payment_refund_id'] ?? '' );
		$amount    = sanitize_text_field( $data['amount'] ?? '' );
		$currency  = sanitize_text_field( $data['currency'] ?? '' );
		$reason    = sanitize_text_field( $data['reason'] ?? '' );

		$is_shown = in_array( $refund_id, UQPAY_Helper::get_stored_refund_ids( $order ), true );

		// PHP stopped during a refund from WC admin: its record has no refund ID.
		$pending = $order->get_meta( UQPAY_META_PENDING_REFUND );
		if ( ! $is_shown && is_array( $pending ) && ! empty( $pending['key'] ) && isset( $pending['amount'] )
			&& ( $data['metadata']['wc_refund_key'] ?? '' ) === $pending['key'] && UQPAY_Helper::get_unsent_refund_record( $order, $pending ) ) {
			if ( ! $order->get_meta( UQPAY_META_REFUND_LOCK ) && time() - (int) ( $pending['time'] ?? 0 ) < 2 * MINUTE_IN_SECONDS ) {
				return false; // WooCommerce is about to delete this record.
			}
			$is_shown = true;
		}

		if ( $is_shown ) {
			return $this->report_failed_refund( $order, $refund_id, $amount . ' ' . $currency );
		}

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
		return '';
	}

	/**
	 * Tell the merchant about a refund that UQPAY accepted and WooCommerce shows
	 * as made, but that failed later.
	 *
	 * @param WC_Order $order     The order.
	 * @param string   $refund_id UQPAY refund ID.
	 * @param string   $money     Amount and currency.
	 * @return string Message to e-mail, or '' when this refund was reported before.
	 */
	private function report_failed_refund( $order, $refund_id, $money ) {
		if ( $this->has_refund_id( $order, UQPAY_META_FAILED_REFUND_ID, $refund_id ) ) {
			return '';
		}
		$order->add_meta_data( UQPAY_META_FAILED_REFUND_ID, $refund_id, false );
		$order->save_meta_data();

		$message = sprintf(
			/* translators: 1: amount and currency 2: UQPAY refund ID */
			__( 'ACTION NEEDED: the refund of %1$s FAILED at UQPAY and the customer did NOT get the money back. Refund ID: %2$s. WooCommerce still shows this refund as made. Check the refund in the UQPAY dashboard, delete it from this order, then refund again or pay the customer back in another way.', 'uqpay-payment-gateway-for-woocommerce' ),
			$money,
			$refund_id
		);
		$order->add_order_note( $message );
		UQPAY_Logger::log( 'Webhook: accepted refund FAILED later for order #' . $order->get_id() . ', refund: ' . $refund_id, 'error' );
		return $message;
	}

	/**
	 * E-mail the store admin about a failed refund. A problem with sending mail
	 * must not fail the webhook: the order note is saved.
	 *
	 * @param WC_Order $order   The order.
	 * @param string   $message Text of the order note.
	 */
	private function email_failed_refund( $order, $message ) {
		try {
			$mailer  = WC()->mailer();
			$subject = sprintf(
				/* translators: 1: site name 2: order number */
				__( '[%1$s] UQPAY refund failed for order #%2$s', 'uqpay-payment-gateway-for-woocommerce' ),
				wp_specialchars_decode( get_option( 'blogname' ), ENT_QUOTES ),
				$order->get_order_number()
			);
			$heading = sprintf(
				/* translators: %s: order number */
				__( 'Refund failed for order #%s', 'uqpay-payment-gateway-for-woocommerce' ),
				$order->get_order_number()
			);
			$body    = esc_html( $message ) . "\n\n"
				. '<a href="' . esc_url( $order->get_edit_order_url() ) . '">' . esc_html__( 'Open the order', 'uqpay-payment-gateway-for-woocommerce' ) . '</a>';
			$sent    = $mailer->send( get_option( 'admin_email' ), $subject, $mailer->wrap_message( $heading, $body ) );
		} catch ( \Throwable $e ) {
			$sent = false;
		}
		if ( ! $sent ) {
			UQPAY_Logger::log( 'E-mail about a failed refund of order #' . $order->get_id() . ' could not be sent.', 'error' );
		}
	}

	/**
	 * Whether an order has a refund ID stored under a meta key.
	 *
	 * @param WC_Order $order     The order.
	 * @param string   $meta_key  Meta key with one row per refund.
	 * @param string   $refund_id UQPAY refund ID.
	 * @return bool
	 */
	private function has_refund_id( $order, $meta_key, $refund_id ) {
		foreach ( $order->get_meta_data() as $meta ) {
			if ( $meta_key === $meta->key && $refund_id === $meta->value ) {
				return true;
			}
		}
		return false;
	}
}
