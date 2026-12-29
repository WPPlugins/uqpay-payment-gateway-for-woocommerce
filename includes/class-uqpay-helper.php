<?php
/**
 * UQPAY Helper — shared utility functions.
 */

defined( 'ABSPATH' ) || exit;

class UQPAY_Helper {

	/** @var WC_Order_Refund|null Refund record WooCommerce is creating in this request. */
	public static $current_refund = null;

	/** @var bool Whether the database supports the locks taken with lock(). */
	public static $has_db_locks = true;

	/** @var string[] Intents the last sync_order_from_uqpay() got no clear answer about. */
	public static $unclear_intents = array();

	/** @var string[] Intents UQPAY did not let the last sync_order_from_uqpay() see. */
	public static $refused_intents = array();

	/** Most payment intents remembered per order. */
	const MAX_INTENTS = 10;

	/** Payment intent statuses after which it can no longer be paid. */
	const FINAL_UNPAID_STATUSES = array( 'FAILED', 'CANCELLED', 'CANCELED', 'EXPIRED' );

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
	 * - 'hosted' (default): /standalone/checkout/#o=<base64url JSON>, as built by
	 *   UQPAY's official @uqpay/embedded-sdk. The intent ID and client secret
	 *   travel in the URL fragment, which browsers never send to a server.
	 *   Used by both the sandbox and the production checkout.
	 * - 'legacy': /standalone?intent_id=...&client_secret=... query string.
	 *   Both checkouts now answer it with a 404 (production checked 2026-12-29).
	 *   Only reachable through the `uqpay_hosted_checkout_format` filter.
	 *
	 * @param bool  $is_sandbox Whether sandbox mode is active.
	 * @param array $args {intent_id, client_secret, success_url, failure_url, back_url, currency}.
	 * @return string
	 */
	public static function build_hosted_checkout_url( $is_sandbox, $args ) {
		$base   = self::get_checkout_url( $is_sandbox );
		$format = apply_filters( 'uqpay_hosted_checkout_format', 'hosted', $is_sandbox );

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
	 * URL of one of the plugin's endpoints (WooCommerce API).
	 *
	 * Works for WordPress in a subfolder and with plain permalinks, where it is
	 * /?wc-api=<endpoint>. Without the trailing slash WooCommerce adds: merchants
	 * registered the webhook URL at UQPAY without it, and both forms work.
	 *
	 * @param string $endpoint 'uqpay_webhook' or 'uqpay_return'.
	 * @return string
	 */
	public static function get_endpoint_url( $endpoint ) {
		return untrailingslashit( WC()->api_request_url( $endpoint ) );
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
	 * @param string   $pi_id Optional payment intent of the order; default: the current one.
	 * @return array See get_credentials_for_environment().
	 */
	public static function get_credentials_for_order( $order, $pi_id = '' ) {
		$intents             = self::get_intents( $order );
		$intent              = $intents[ $pi_id ] ?? self::get_current_intent_data( $order );
		$creds               = self::get_credentials_for_environment( $intent['env'] );
		$creds['account_id'] = $intent['account'];
		return $creds;
	}

	/**
	 * Environment and sub-account of the order's current payment intent.
	 *
	 * @param WC_Order $order The order.
	 * @return array {env: string, account: string}
	 */
	private static function get_current_intent_data( $order ) {
		return array(
			'env'     => (string) $order->get_meta( UQPAY_META_ENVIRONMENT ),
			'account' => (string) $order->get_meta( UQPAY_META_ACCOUNT_ID ),
		);
	}

	/**
	 * Payment intents this plugin created for an order, oldest first: the
	 * current one and the ones it replaced. A customer can still pay a replaced
	 * intent in an old browser tab.
	 *
	 * Orders from before 1.2.1 only have the current one. A sandbox intent is
	 * left out once the order has a live one: test money never pays a live order.
	 *
	 * @param WC_Order $order The order.
	 * @return array Intent ID => {env, account, created?, final?, noted?}.
	 */
	public static function get_intents( $order ) {
		$intents = $order->get_meta( UQPAY_META_INTENTS );
		$intents = is_array( $intents ) ? $intents : array();
		$pi_id   = (string) $order->get_meta( UQPAY_META_PI_ID );
		$current = self::get_current_intent_data( $order );

		if ( '' !== $pi_id && ! isset( $intents[ $pi_id ] ) ) {
			$intents[ $pi_id ] = $current;
		}

		foreach ( $intents as $id => $intent ) {
			if ( 'sandbox' === $intent['env'] && 'sandbox' !== $current['env'] ) {
				unset( $intents[ $id ] );
			}
		}
		return $intents;
	}

	/**
	 * Add or update a payment intent in the order's history. The caller saves
	 * the order and holds the 'pay' lock.
	 *
	 * @param WC_Order $order The order.
	 * @param string   $pi_id Payment Intent ID.
	 * @param array    $data  Values to set (see get_intents()).
	 */
	public static function remember_intent( $order, $pi_id, $data = array() ) {
		$intents = $order->get_meta( UQPAY_META_INTENTS );
		$intents = is_array( $intents ) ? $intents : array();

		$intents[ $pi_id ] = array_merge( self::get_current_intent_data( $order ), $intents[ $pi_id ] ?? array(), $data );

		// Forget intents that can no longer be paid first, then the oldest.
		while ( count( $intents ) > self::MAX_INTENTS ) {
			$drop = array_key_first( $intents );
			foreach ( $intents as $id => $intent ) {
				if ( ! empty( $intent['final'] ) ) {
					$drop = $id;
					break;
				}
			}
			unset( $intents[ $drop ] );
		}
		$order->update_meta_data( UQPAY_META_INTENTS, $intents );
	}

	/**
	 * The payment intent that paid the order, or '' when none did.
	 *
	 * @param WC_Order $order The order.
	 * @return string
	 */
	public static function get_paid_intent_id( $order ) {
		$transaction_id = (string) $order->get_transaction_id();
		return $order->get_date_paid() && isset( self::get_intents( $order )[ $transaction_id ] ) ? $transaction_id : '';
	}

	/**
	 * The payment intent that refunds of this order belong to.
	 *
	 * @param WC_Order $order The order.
	 * @return string
	 */
	public static function get_refund_intent_id( $order ) {
		$paid = self::get_paid_intent_id( $order );
		return '' !== $paid ? $paid : (string) $order->get_meta( UQPAY_META_PI_ID );
	}

	/**
	 * Find the order a payment intent was created for.
	 *
	 * @param string $pi_id Payment Intent ID.
	 * @return WC_Order|null
	 */
	public static function find_order_by_intent( $pi_id ) {
		if ( ! preg_match( '/^[a-zA-Z0-9_-]+$/', $pi_id ) ) {
			return null;
		}

		$searches = array(
			array( UQPAY_META_PI_ID, $pi_id, '=' ),
			array( UQPAY_META_INTENTS, '"' . $pi_id . '"', 'LIKE' ), // Key in the serialized history.
		);
		foreach ( $searches as list( $key, $value, $compare ) ) {
			// Legacy order storage ignores meta_query, but passes meta_key etc. on to WP_Query.
			// phpcs:disable WordPress.DB.SlowDBQuery -- Required: refund and cancel events have no order ID.
			$query = self::is_hpos_enabled()
				? array( 'meta_query' => array( compact( 'key', 'value', 'compare' ) ) )
				: array(
					'meta_key'     => $key,
					'meta_value'   => $value,
					'meta_compare' => $compare,
				);
			// phpcs:enable WordPress.DB.SlowDBQuery
			$orders = wc_get_orders( $query + array( 'type' => 'shop_order', 'limit' => 1 ) );

			// Never trust the query alone.
			if ( $orders && isset( self::get_intents( $orders[0] )[ $pi_id ] ) ) {
				return $orders[0];
			}
		}
		return null;
	}

	/**
	 * Whether WooCommerce stores orders in its own tables (HPOS).
	 *
	 * @return bool
	 */
	private static function is_hpos_enabled() {
		return class_exists( \Automattic\WooCommerce\Utilities\OrderUtil::class )
			&& \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled();
	}

	/**
	 * Read an order from the database, past all caches. Used under a lock, where
	 * another request may just have changed the order.
	 *
	 * @param int $order_id Order ID.
	 * @return WC_Order|null
	 */
	public static function get_fresh_order( $order_id ) {
		if ( self::is_hpos_enabled() ) {
			// WooCommerce internals: a change there must not stop a payment.
			try {
				if ( class_exists( \Automattic\WooCommerce\Caches\OrderCache::class ) ) {
					wc_get_container()->get( \Automattic\WooCommerce\Caches\OrderCache::class )->remove( $order_id );
				}
				WC_Data_Store::load( 'order' )->clear_cached_data( array( $order_id ) );
			} catch ( \Throwable $e ) {
				UQPAY_Logger::log( 'Order cache could not be cleared: ' . $e->getMessage(), 'warning' );
			}
		} else {
			clean_post_cache( $order_id );
		}

		$order = wc_get_order( $order_id );
		if ( ! $order instanceof WC_Order ) {
			return null;
		}
		$order->read_meta_data( true );
		return $order;
	}

	/**
	 * Take a database lock for an order. It is released by unlock(), or by MySQL
	 * when PHP stops, so it can never stay behind.
	 *
	 * @param string $type     'pay' or 'refund'.
	 * @param int    $order_id Order ID.
	 * @param int    $wait     Seconds to wait for another request.
	 * @return bool False when another request holds the lock.
	 */
	public static function lock( $type, $order_id, $wait ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Named lock; no table is read.
		$result             = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK( %s, %d )', self::get_lock_name( $type, $order_id ), $wait ) );
		self::$has_db_locks = null !== $result;
		return '0' !== (string) $result;
	}

	/**
	 * Release a lock taken with lock().
	 *
	 * @param string $type     'pay' or 'refund'.
	 * @param int    $order_id Order ID.
	 */
	public static function unlock( $type, $order_id ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Named lock; no table is read.
		$wpdb->query( $wpdb->prepare( 'DO RELEASE_LOCK( %s )', self::get_lock_name( $type, $order_id ) ) );
	}

	/**
	 * Name of a database lock (max. 64 characters).
	 *
	 * @param string $type     'pay' or 'refund'.
	 * @param int    $order_id Order ID.
	 * @return string
	 */
	private static function get_lock_name( $type, $order_id ) {
		global $wpdb;
		return 'uqpay_' . $type . '_' . md5( DB_NAME . $wpdb->prefix . $order_id );
	}

	/**
	 * UQPAY refund IDs recorded for an order, on the order or on its refunds.
	 *
	 * @param WC_Order $order The order.
	 * @return string[]
	 */
	public static function get_stored_refund_ids( $order ) {
		$ids = array();
		foreach ( array_merge( array( $order ), self::get_refund_records( $order ) ) as $object ) {
			foreach ( $object->get_meta_data() as $meta ) {
				if ( UQPAY_META_REFUND_ID === $meta->key ) {
					$ids[] = $meta->value;
				}
			}
		}
		return $ids;
	}

	/**
	 * All WooCommerce refund records of an order.
	 *
	 * @param WC_Order $order The order.
	 * @return WC_Order_Refund[]
	 */
	private static function get_refund_records( $order ) {
		return wc_get_orders(
			array(
				'type'   => 'shop_order_refund',
				'parent' => $order->get_id(),
				'limit'  => -1,
			)
		);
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
	public static function get_unsent_refund_record( $order, $pending ) {
		$current = self::$current_refund ? self::$current_refund->get_id() : 0;
		foreach ( self::get_refund_records( $order ) as $record ) {
			$created = $record->get_date_created();
			if ( $record->get_id() !== $current
				&& ! $record->get_refunded_payment()
				&& self::format_amount( $record->get_amount() ) === $pending['amount']
				&& $created && $created->getTimestamp() >= (int) ( $pending['time'] ?? 0 ) - 2 * MINUTE_IN_SECONDS ) {
				return $record;
			}
		}
		return null;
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
	 * Ask UQPAY about every payment intent of an order that is still open, and
	 * record a payment if one was paid.
	 *
	 * Each intent is looked up with the environment and sub-account it was
	 * created under. The order is changed on a fresh copy: read it again after
	 * this call.
	 *
	 * @param WC_Order $order  The order.
	 * @param string   $source Human-readable source label for the order note.
	 * @return string 'paid'    the order is paid;
	 *                'unpaid'  UQPAY answered, and nothing was paid, or it does not
	 *                          let this API key see the payment (HTTP 401/403/404);
	 *                'unknown' UQPAY could not be reached, a payment is still being
	 *                          processed, or a payment needs the merchant's review.
	 */
	public static function sync_order_from_uqpay( $order, $source ) {
		$order_id = $order->get_id();
		$order    = self::get_fresh_order( $order_id );
		if ( ! $order ) {
			return 'unknown';
		}

		$paid_id = self::get_paid_intent_id( $order );
		$unclear = false;
		$final   = array();

		self::$unclear_intents = array();
		self::$refused_intents = array();

		// Newest first: it matches the current order total.
		foreach ( array_reverse( self::get_intents( $order ), true ) as $pi_id => $intent ) {
			$pi_id = (string) $pi_id;
			if ( $pi_id === $paid_id || ! empty( $intent['final'] ) || ! empty( $intent['noted'] ) ) {
				continue;
			}

			$creds  = self::get_credentials_for_order( $order, $pi_id );
			$api    = new UQPAY_API( $creds['client_id'], $creds['client_secret'], $creds['is_sandbox'], $creds['account_id'] );
			$result = $api->retrieve_payment_intent( $pi_id, 10 );
			$data   = $result['success'] && is_array( $result['data'] ?? null ) ? $result['data'] : array();
			$status = ( $data['payment_intent_id'] ?? '' ) === $pi_id ? (string) ( $data['intent_status'] ?? '' ) : '';

			if ( UQPAY_STATUS_SUCCEEDED === $status ) {
				if ( 'error' === self::complete_order( $order, self::get_payment_args( $data, $source ) ) ) {
					$unclear = true;
				}
			} elseif ( in_array( $status, self::FINAL_UNPAID_STATUSES, true ) ) {
				$final[ $pi_id ] = $status;
			} elseif ( ! in_array( $status, array( 'REQUIRES_PAYMENT_METHOD', 'REQUIRES_CUSTOMER_ACTION' ), true ) ) {
				$refused = in_array( (int) ( $result['status'] ?? 0 ), array( 401, 403, 404 ), true );
				UQPAY_Logger::log( 'Status check: no clear answer for order #' . $order_id . ', PI ' . $pi_id . ': ' . sanitize_text_field( '' !== $status ? $status : ( $result['message'] ?? 'unexpected response' ) ), 'warning' );
				if ( $refused ) {
					self::$refused_intents[] = $pi_id;
					continue; // Asking again would not help, so nobody has to wait for it.
				}
				$unclear                 = true;
				self::$unclear_intents[] = $pi_id;
				if ( ! $result['success'] ) {
					break; // Do not wait for the same timeout again.
				}
			}
		}

		if ( $final && self::lock( 'pay', $order_id, 5 ) ) {
			try {
				$order = self::get_fresh_order( $order_id );
				foreach ( $order ? $final : array() as $pi_id => $status ) {
					self::remember_intent( $order, $pi_id, array( 'final' => $status ) );
				}
				if ( $order ) {
					$order->save_meta_data();
				}
			} finally {
				self::unlock( 'pay', $order_id );
			}
		}

		$order = self::get_fresh_order( $order_id );
		if ( $order && self::is_paid_status( $order ) ) {
			return 'paid';
		}
		return ! $order || $unclear || self::is_held_for_review( $order ) ? 'unknown' : 'unpaid';
	}

	/**
	 * Whether the order is on hold because a payment did not match it.
	 *
	 * @param WC_Order $order The order.
	 * @return bool
	 */
	private static function is_held_for_review( $order ) {
		return $order->has_status( 'on-hold' ) && array_filter( array_column( self::get_intents( $order ), 'noted' ) );
	}

	/**
	 * Build the complete_order() arguments from a payment intent (API response).
	 *
	 * @param array  $intent Payment intent data from the API.
	 * @param string $source Human-readable source label for the order note.
	 * @return array
	 */
	private static function get_payment_args( $intent, $source ) {
		$attempt = is_array( $intent['latest_payment_attempt'] ?? null ) ? $intent['latest_payment_attempt'] : array();
		$pm      = self::extract_payment_method( $attempt['payment_method'] ?? null, $attempt['payment_method_details'] ?? null );

		return array(
			'pi_id'      => sanitize_text_field( $intent['payment_intent_id'] ?? '' ),
			'method'     => '' !== $pm['type'] ? $pm['type'] : 'hosted_checkout',
			'attempt_id' => sanitize_text_field( (string) ( $attempt['attempt_id'] ?? ( $attempt['payment_attempt_id'] ?? '' ) ) ),
			'card_brand' => $pm['brand'],
			'card_last4' => $pm['last4'],
			'source'     => $source,
			'amount'     => $intent['amount'] ?? null,
			'currency'   => $intent['currency'] ?? null,
		);
	}

	/**
	 * Mark an order failed or cancelled because its current payment intent was
	 * closed unpaid. Paid orders, orders held for review, orders that switched to
	 * another payment method and events for a replaced intent are left alone.
	 *
	 * @param WC_Order $order  The order.
	 * @param string   $pi_id  Payment Intent ID that was closed.
	 * @param string   $status 'failed' or 'cancelled'.
	 * @param string   $note   Order note.
	 * @return bool False when another request holds the order: try again later.
	 */
	public static function close_unpaid_order( $order, $pi_id, $status, $note ) {
		$order_id = $order->get_id();
		if ( ! self::lock( 'pay', $order_id, 5 ) ) {
			return false;
		}

		try {
			$order = self::get_fresh_order( $order_id );
			if ( ! $order || $order->has_status( $status ) ) {
				return true;
			}
			if ( '' === $pi_id || $order->get_meta( UQPAY_META_PI_ID ) !== $pi_id || UQPAY_GATEWAY_CARD_ID !== $order->get_payment_method()
				|| self::is_paid_status( $order ) || self::get_paid_intent_id( $order ) === $pi_id || self::is_held_for_review( $order ) ) {
				UQPAY_Logger::log( 'Order #' . $order_id . ' (' . $order->get_status() . ') not changed to ' . $status . ' for PI ' . $pi_id . '.' );
				return true;
			}
			$order->update_status( $status, $note );
			UQPAY_Logger::log( 'Order #' . $order_id . ' marked as ' . $status . '.' );
			return true;
		} finally {
			self::unlock( 'pay', $order_id );
		}
	}

	/**
	 * Tell the merchant that the payment of a paid order was cancelled at UQPAY,
	 * which is possible on the same day for some payment methods.
	 *
	 * @param WC_Order $order The order.
	 * @param string   $pi_id Payment Intent ID.
	 * @return bool False when another request holds the order: try again later.
	 */
	public static function note_cancelled_payment( $order, $pi_id ) {
		$order_id = $order->get_id();
		if ( ! self::lock( 'pay', $order_id, 5 ) ) {
			return false;
		}
		try {
			$order = self::get_fresh_order( $order_id );
			if ( ! $order ) {
				return true; // Deleted: nothing left to do.
			}
			self::note_unapplied_payment(
				$order,
				$pi_id,
				sprintf(
					/* translators: %s: Payment Intent ID */
					__( 'ACTION NEEDED: the payment of this order was cancelled at UQPAY after it had succeeded (PI: %s). The order status was not changed: please check the order before you deliver.', 'uqpay-payment-gateway-for-woocommerce' ),
					$pi_id
				)
			);
			return true;
		} finally {
			self::unlock( 'pay', $order_id );
		}
	}

	/**
	 * Complete an order after successful payment — shared by return handler,
	 * webhook and status checks.
	 *
	 * Stores all available payment metadata consistently regardless of which path
	 * completes the order first.
	 *
	 * A database lock serializes concurrent attempts, which prevents duplicate
	 * notes, e-mails and woocommerce_payment_complete actions. There is no
	 * database transaction around payment_complete(): it would undo the paid
	 * status when another plugin's hook stops PHP.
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
	 * @return string 'completed', 'already' (this payment was recorded before),
	 *                'review' (not applied; the merchant was told in an order note),
	 *                'rejected' (the intent does not belong to the order) or
	 *                'error' (not recorded: try again later).
	 */
	public static function complete_order( $order, $args ) {
		$order_id = $order->get_id();
		if ( ! self::lock( 'pay', $order_id, 5 ) ) {
			UQPAY_Logger::log( 'complete_order: order #' . $order_id . ' is busy.', 'warning' );
			return 'error';
		}

		try {
			$order = self::get_fresh_order( $order_id );
			return $order ? self::record_payment( $order, $args ) : 'error';
		} finally {
			self::unlock( 'pay', $order_id );
		}
	}

	/**
	 * Record a successful payment. See complete_order(), which holds the lock.
	 *
	 * @param WC_Order $order Fresh copy of the order.
	 * @param array    $args  See complete_order().
	 * @return string
	 */
	private static function record_payment( $order, $args ) {
		$order_id = $order->get_id();
		$pi_id    = (string) ( $args['pi_id'] ?? '' );
		$intents  = self::get_intents( $order );
		$current  = (string) $order->get_meta( UQPAY_META_PI_ID );
		$paid_id  = self::get_paid_intent_id( $order );

		if ( ! isset( $intents[ $pi_id ] ) ) {
			UQPAY_Logger::log( 'complete_order: PI ' . $pi_id . ' was not created for order #' . $order_id . '.', 'error' );
			return 'rejected';
		}
		if ( $pi_id === $paid_id ) {
			return 'already';
		}

		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce core filter.
		$payable = $order->has_status( apply_filters( 'woocommerce_valid_order_statuses_for_payment_complete', array( 'on-hold', 'pending', 'failed', 'cancelled' ), $order ) );

		// Marked paid by hand, or by an older version.
		if ( ! $payable && '' === $paid_id && $pi_id === $current && $order->get_date_paid() && UQPAY_GATEWAY_CARD_ID === $order->get_payment_method() ) {
			self::note_unapplied_payment(
				$order,
				$pi_id,
				sprintf(
					/* translators: 1: Payment Intent ID 2: amount and currency */
					__( 'UQPAY received the payment for this order (PI: %1$s, %2$s). The order was already marked as paid. If the customer had also paid in another way, refund one of the payments.', 'uqpay-payment-gateway-for-woocommerce' ),
					$pi_id,
					sanitize_text_field( ( $args['amount'] ?? '?' ) . ' ' . ( $args['currency'] ?? '' ) )
				)
			);
			return 'already';
		}

		$money = sanitize_text_field( ( $args['amount'] ?? '?' ) . ' ' . ( $args['currency'] ?? '' ) );

		// The order was paid before with another intent or payment method.
		if ( ! $payable || ( '' !== $paid_id && $pi_id !== $current ) ) {
			self::note_unapplied_payment(
				$order,
				$pi_id,
				sprintf(
					/* translators: 1: Payment Intent ID 2: amount and currency */
					__( 'ACTION NEEDED: UQPAY received another payment for this order (PI: %1$s, %2$s), but the order was already paid or closed. This payment was not applied to the order. If the customer paid twice, refund this payment in the UQPAY dashboard.', 'uqpay-payment-gateway-for-woocommerce' ),
					$pi_id,
					$money
				)
			);
			return 'review';
		}

		// Never mark an order paid when UQPAY reports a different amount or
		// currency (e.g. the cart changed after the payment intent was created).
		// The order is put on hold for the merchant to review instead.
		$mismatch = self::get_amount_mismatch( $order, $args['amount'] ?? null, $args['currency'] ?? null );
		if ( '' === $mismatch && $pi_id !== $current && ( empty( $args['amount'] ) || empty( $args['currency'] ) ) ) {
			$mismatch = 'amount or currency not reported';
		}
		if ( '' !== $mismatch ) {
			UQPAY_Logger::log( 'complete_order: amount/currency mismatch for order #' . $order_id . ': ' . $mismatch, 'error' );
			self::note_unapplied_payment(
				$order,
				$pi_id,
				sprintf(
					/* translators: 1: Payment Intent ID 2: mismatch description */
					__( 'UQPAY reported a successful payment (PI: %1$s) that does not match this order: %2$s. The order was not marked as paid. Please review it in the UQPAY dashboard.', 'uqpay-payment-gateway-for-woocommerce' ),
					$pi_id,
					$mismatch
				),
				'on-hold'
			);
			return 'review';
		}

		// From here on this is the order's payment: refunds and status checks use
		// it, with the environment and sub-account it was created under.
		if ( $pi_id !== $current ) {
			self::remember_intent( $order, $current );
			self::remember_intent( $order, $pi_id );
			$order->update_meta_data( UQPAY_META_PI_ID, $pi_id );
			$order->update_meta_data( UQPAY_META_ENVIRONMENT, $intents[ $pi_id ]['env'] );
			if ( '' !== $intents[ $pi_id ]['account'] ) {
				$order->update_meta_data( UQPAY_META_ACCOUNT_ID, $intents[ $pi_id ]['account'] );
			} else {
				$order->delete_meta_data( UQPAY_META_ACCOUNT_ID );
			}
		}

		$order->update_meta_data( UQPAY_META_METHOD, $args['method'] ?? 'hosted_checkout' );
		$details = array(
			UQPAY_META_ATTEMPT_ID => $args['attempt_id'] ?? '',
			'_uqpay_card_brand'   => $args['card_brand'] ?? '',
			'_uqpay_card_last4'   => $args['card_last4'] ?? '',
		);
		foreach ( $details as $key => $value ) {
			if ( ! empty( $value ) ) {
				$order->update_meta_data( $key, $value );
			} else {
				$order->delete_meta_data( $key ); // Could belong to another intent.
			}
		}

		// Saves the metadata and the paid status together, then runs the hooks of
		// other plugins and sends the e-mails.
		$hook_failed = false;
		try {
			$order->payment_complete( $pi_id );
		} catch ( \Throwable $e ) {
			$hook_failed = true;
			UQPAY_Logger::log( 'complete_order: another plugin failed during payment of order #' . $order_id . ': ' . $e->getMessage(), 'error' );
		}

		$saved = self::get_fresh_order( $order_id );
		if ( ! $saved || self::get_paid_intent_id( $saved ) !== $pi_id ) {
			UQPAY_Logger::log( 'complete_order: payment of order #' . $order_id . ' could not be saved.', 'error' );
			return 'error';
		}

		$note = sprintf(
			/* translators: 1: Source label 2: Payment Intent ID */
			__( '%1$s: Payment succeeded. PI: %2$s', 'uqpay-payment-gateway-for-woocommerce' ),
			$args['source'] ?? 'UQPAY',
			$pi_id
		);
		if ( $hook_failed ) {
			$note .= ' ' . __( 'Another plugin stopped with an error while the order was completed. Please check the stock and the customer e-mails.', 'uqpay-payment-gateway-for-woocommerce' );
		}
		$saved->add_order_note( $note );

		// Earlier payments that did not match the order are now surplus.
		foreach ( $intents as $id => $intent ) {
			if ( ! empty( $intent['noted'] ) && ! in_array( (string) $id, array( $pi_id, $paid_id ), true ) ) {
				$saved->add_order_note(
					sprintf(
						/* translators: %s: Payment Intent ID */
						__( 'ACTION NEEDED: UQPAY also received an earlier payment for this order (PI: %s), which was not applied. If the customer paid twice, refund that payment in the UQPAY dashboard.', 'uqpay-payment-gateway-for-woocommerce' ),
						$id
					)
				);
			}
		}

		return 'completed';
	}

	/**
	 * Tell the merchant, once per intent, about a payment that needs attention.
	 *
	 * @param WC_Order $order  The order.
	 * @param string   $pi_id  Payment Intent ID.
	 * @param string   $note   Order note.
	 * @param string   $status Optional new order status.
	 */
	private static function note_unapplied_payment( $order, $pi_id, $note, $status = '' ) {
		$intents = self::get_intents( $order );
		if ( ! empty( $intents[ $pi_id ]['noted'] ) ) {
			return;
		}
		// The note first: a repeated note is better than a lost one.
		if ( '' !== $status && ! $order->has_status( $status ) ) {
			self::remember_intent( $order, $pi_id, array( 'noted' => 1 ) );
			$order->update_status( $status, $note );
			return;
		}
		$order->add_order_note( $note );
		self::remember_intent( $order, $pi_id, array( 'noted' => 1 ) );
		$order->save_meta_data();
	}
}
