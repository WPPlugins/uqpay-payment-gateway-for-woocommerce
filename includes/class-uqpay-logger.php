<?php
/**
 * UQPAY Logger — thin wrapper around WC_Logger.
 *
 * Logs only when debug logging is enabled in plugin settings.
 * View logs at: WooCommerce → Status → Logs → uqpay-payment-gateway-*
 */

defined( 'ABSPATH' ) || exit;

class UQPAY_Logger {

	/** @var WC_Logger|null */
	private static $logger = null;

	/** @var bool|null Cached logging enabled state — read once per request. */
	private static $enabled = null;

	/** @var string */
	private static $source = 'uqpay-payment-gateway';

	/**
	 * Log a message if logging is enabled.
	 *
	 * @param string $message Log message.
	 * @param string $level   Log level: emergency|alert|critical|error|warning|notice|info|debug
	 */
	public static function log( $message, $level = 'info' ) {
		if ( is_null( self::$enabled ) ) {
			$settings      = get_option( UQPAY_SETTINGS_KEY, array() );
			self::$enabled = ( $settings['logging'] ?? 'no' ) === 'yes';
		}

		if ( ! self::$enabled ) {
			return;
		}

		if ( is_null( self::$logger ) ) {
			self::$logger = wc_get_logger();
		}

		self::$logger->log( $level, $message, array( 'source' => self::$source ) );
	}
}
