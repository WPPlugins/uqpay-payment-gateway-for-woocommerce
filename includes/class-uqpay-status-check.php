<?php
/**
 * UQPAY Status Check.
 *
 * Asks UQPAY whether an order was paid when neither the customer's browser nor
 * a webhook told the store: once about 35 minutes after the payment started, and
 * again before WooCommerce cancels the unpaid order.
 */

defined( 'ABSPATH' ) || exit;

class UQPAY_Status_Check {

	/** Action Scheduler hook. Also used in uqpay_deactivate() and uninstall.php. */
	const HOOK = 'uqpay_check_payment_status';

	/** Order meta: {pi, since} — cancellation is on hold because UQPAY gave no answer. */
	const META_CANCEL_HOLD = '_uqpay_cancel_hold';

	/**
	 * Seconds to wait before each try. UQPAY closes an unpaid payment after 30
	 * minutes; the later tries only run when UQPAY gave no clear answer.
	 */
	const DELAYS = array( 35 * MINUTE_IN_SECONDS, 15 * MINUTE_IN_SECONDS, 2 * HOUR_IN_SECONDS );

	/** Longest time an order is kept from being cancelled without an answer. */
	const MAX_CANCEL_HOLD = 6 * HOUR_IN_SECONDS;

	/** Seconds one run of WooCommerce's cancel job may spend on asking UQPAY. */
	const CANCEL_TIME_BUDGET = 20;

	/** @var float Seconds spent on asking UQPAY in the current cancel job. */
	private static $time_spent = 0.0;

	/**
	 * Register hooks.
	 */
	public static function init() {
		add_action( self::HOOK, array( __CLASS__, 'run' ), 10, 2 );
		// Before WooCommerce's own callback (priority 10): one budget per run.
		add_action( 'woocommerce_cancel_unpaid_orders', array( __CLASS__, 'reset_time_budget' ), 1 );
		// Late, so orders that other code already keeps are not looked up.
		add_filter( 'woocommerce_cancel_unpaid_order', array( __CLASS__, 'filter_cancel_unpaid_order' ), 99, 2 );
	}

	/**
	 * Schedule the check for a payment that was just started. Replaces the check
	 * of an earlier attempt on the same order.
	 *
	 * @param int $order_id Order ID.
	 */
	public static function schedule( $order_id ) {
		if ( ! function_exists( 'as_schedule_single_action' ) ) {
			return;
		}

		// A problem with the scheduler must never stop the payment.
		try {
			foreach ( array_keys( self::DELAYS ) as $try ) {
				as_unschedule_all_actions( self::HOOK, array( (int) $order_id, $try ) );
			}
			self::schedule_try( (int) $order_id, 0 );
		} catch ( \Throwable $e ) {
			UQPAY_Logger::log( 'Status check for order #' . $order_id . ' could not be scheduled: ' . $e->getMessage(), 'error' );
		}
	}

	/**
	 * Schedule one try.
	 *
	 * @param int $order_id Order ID.
	 * @param int $try      Index in DELAYS.
	 */
	private static function schedule_try( $order_id, $try ) {
		as_schedule_single_action( time() + self::DELAYS[ $try ], self::HOOK, array( $order_id, $try ), 'uqpay' );
	}

	/**
	 * Scheduled check of one order.
	 *
	 * @param int $order_id Order ID.
	 * @param int $try      Index in DELAYS.
	 */
	public static function run( $order_id, $try = 0 ) {
		$order = wc_get_order( $order_id );
		if ( ! self::needs_check( $order ) ) {
			return;
		}

		$result = UQPAY_Helper::sync_order_from_uqpay( $order, 'UQPAY status check' );
		UQPAY_Logger::log( 'Status check: order #' . $order_id . ' is ' . $result . '.' );
		if ( 'unknown' !== $result ) {
			return;
		}

		if ( isset( self::DELAYS[ $try + 1 ] ) ) {
			self::schedule_try( (int) $order_id, $try + 1 );
			return;
		}

		// On hold: the merchant already has a note about this payment.
		$order = wc_get_order( $order_id );
		if ( self::needs_check( $order ) && ! $order->has_status( 'on-hold' ) ) {
			self::add_unconfirmed_note( $order );
		}
	}

	/**
	 * Start a new time budget for a run of WooCommerce's cancel job.
	 */
	public static function reset_time_budget() {
		self::$time_spent = 0.0;
	}

	/**
	 * Ask UQPAY before WooCommerce cancels an unpaid order.
	 *
	 * Without a clear answer the order is kept for the next run, for at most
	 * MAX_CANCEL_HOLD. The same applies once the time budget is used up, so a
	 * slow UQPAY API and many unpaid orders cannot block the job.
	 *
	 * @param bool     $cancel Whether WooCommerce is about to cancel the order.
	 * @param WC_Order $order  The unpaid order.
	 * @return bool
	 */
	public static function filter_cancel_unpaid_order( $cancel, $order ) {
		if ( ! $cancel || ! self::needs_check( $order ) ) {
			return $cancel;
		}

		$result = 'unknown';
		if ( self::$time_spent < self::CANCEL_TIME_BUDGET ) {
			$started = microtime( true );
			try {
				$result = UQPAY_Helper::sync_order_from_uqpay( $order, 'UQPAY status check' );
			} catch ( \Throwable $e ) { // Must not stop WooCommerce's job.
				UQPAY_Logger::log( 'Status check of order #' . $order->get_id() . ' failed: ' . $e->getMessage(), 'error' );
			}
			self::$time_spent += microtime( true ) - $started;
		}

		if ( 'paid' === $result ) {
			return false;
		}

		// The order may have changed while UQPAY was asked (webhook, returning customer).
		$order = wc_get_order( $order->get_id() );
		if ( ! $order || ! $order->has_status( 'pending' ) ) {
			return false;
		}

		return 'unpaid' === $result ? $cancel : self::is_cancel_hold_over( $order );
	}

	/**
	 * Whether an order without an answer from UQPAY was kept long enough. Starts
	 * the hold on the first call for a payment.
	 *
	 * @param WC_Order $order The order.
	 * @return bool
	 */
	private static function is_cancel_hold_over( $order ) {
		$pi_id = (string) $order->get_meta( UQPAY_META_PI_ID );
		$hold  = $order->get_meta( self::META_CANCEL_HOLD );

		if ( ! is_array( $hold ) || ( $hold['pi'] ?? '' ) !== $pi_id ) {
			$order->update_meta_data( self::META_CANCEL_HOLD, array( 'pi' => $pi_id, 'since' => time() ) );
			$order->save_meta_data();
			UQPAY_Logger::log( 'Order #' . $order->get_id() . ' not cancelled yet: UQPAY gave no clear answer about the payment.', 'warning' );
			return false;
		}

		if ( time() - (int) ( $hold['since'] ?? 0 ) < self::MAX_CANCEL_HOLD ) {
			return false;
		}

		self::add_unconfirmed_note( $order );
		return true;
	}

	/**
	 * Whether the order is an unpaid order with a UQPAY payment.
	 *
	 * @param mixed $order Order, or false when it does not exist.
	 * @return bool
	 */
	private static function needs_check( $order ) {
		return $order instanceof WC_Order
			&& UQPAY_GATEWAY_CARD_ID === $order->get_payment_method()
			&& '' !== (string) $order->get_meta( UQPAY_META_PI_ID )
			&& ! UQPAY_Helper::is_paid_status( $order );
	}

	/**
	 * Tell the merchant that the payment could not be checked.
	 *
	 * @param WC_Order $order The order.
	 */
	private static function add_unconfirmed_note( $order ) {
		$order->add_order_note(
			sprintf(
				/* translators: %s: Payment Intent ID */
				__( 'UQPAY did not give a clear answer whether this order was paid. Please check the payment in the UQPAY dashboard. PI: %s', 'uqpay-payment-gateway-for-woocommerce' ),
				$order->get_meta( UQPAY_META_PI_ID )
			)
		);
	}
}
