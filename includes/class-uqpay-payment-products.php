<?php
/**
 * UQPAY Payment Products — which payment brands the checkout shows.
 *
 * Reads the merchant's ACTIVE payment products from UQPAY
 * (GET /v2/payment/payment_products?status=ACTIVE) and maps exact product
 * codes to local brand icons. Classic and Blocks checkout share this mapping.
 *
 * The checkout only reads the cached result. The API is called when the
 * merchant saves the settings, and in a background WP-Cron event when the
 * cache is stale, so a buyer never waits for it.
 */

defined( 'ABSPATH' ) || exit;

class UQPAY_Payment_Products {

	/** Option holding the cached lookup result (not autoloaded). */
	const OPTION = 'uqpay_payment_products';

	/** WP-Cron hook for the background refresh. */
	const CRON_HOOK = 'uqpay_refresh_payment_products';

	/** A successful result is refreshed after 6 hours. */
	const FRESH_TTL = 21600;

	/** A failed lookup is retried after 10 minutes. */
	const RETRY_TTL = 600;

	/** The last good result is used for at most 24 hours while lookups fail. */
	const MAX_STALE = 86400;

	/** Request timeout for the lookup, in seconds. */
	const TIMEOUT = 10;

	/** Default checkout title; a different saved title is the merchant's own. */
	const DEFAULT_TITLE = 'Pay with UQPAY';

	/**
	 * Brand mapping, in display order. Only exact product codes match.
	 *
	 * @return array[] product_code => {id, label, group, currency?}
	 */
	public static function get_brand_map() {
		return array(
			'ONLINE_CARD_VISA'        => array( 'id' => 'visa', 'label' => 'Visa', 'group' => 'card' ),
			'ONLINE_CARD_MASTERCARD'  => array( 'id' => 'mastercard', 'label' => 'Mastercard', 'group' => 'card' ),
			'ONLINE_CARD_AMEX'        => array( 'id' => 'amex', 'label' => 'American Express', 'group' => 'card' ),
			'ONLINE_CARD_UNIONPAY'    => array( 'id' => 'unionpay', 'label' => 'UnionPay', 'group' => 'card' ),
			'ONLINE_ALIPAYCN_QRCODE'  => array( 'id' => 'alipay', 'label' => 'Alipay', 'group' => 'qr' ),
			'ONLINE_WECHATPAY_QRCODE' => array( 'id' => 'wechatpay', 'label' => 'WeChat Pay', 'group' => 'qr' ),
			'ONLINE_PAYNOW_QRCODE'    => array( 'id' => 'paynow', 'label' => 'PayNow', 'group' => 'qr', 'currency' => 'SGD' ),
		);
	}

	/**
	 * Cache key for the active environment, client ID and sub-account.
	 *
	 * @param array $creds From UQPAY_Helper::get_credentials_for_environment().
	 * @return string
	 */
	private static function cache_key( $creds ) {
		$account = '' !== $creds['account_id'] ? '|' . strtolower( $creds['account_id'] ) : '';
		return md5( ( $creds['is_sandbox'] ? 'sandbox' : 'live' ) . '|' . $creds['client_id'] . $account );
	}

	/**
	 * Credentials for the current mode, or null if incomplete.
	 *
	 * @return array|null
	 */
	private static function get_credentials() {
		$creds = UQPAY_Helper::get_credentials_for_environment();
		if ( empty( $creds['client_id'] ) || empty( $creds['client_secret'] ) ) {
			return null;
		}
		return $creds;
	}

	/**
	 * Cached record for the current environment and client ID.
	 *
	 * @return array|null {key, ok, codes (array|null), fetched_at, checked_at, error, empty_count}
	 */
	public static function get_cache() {
		$creds = self::get_credentials();
		if ( ! $creds ) {
			return null;
		}

		$cache = get_option( self::OPTION );
		if ( ! is_array( $cache ) || ( $cache['key'] ?? '' ) !== self::cache_key( $creds ) ) {
			return null;
		}

		return array(
			'key'         => $cache['key'],
			'ok'          => ! empty( $cache['ok'] ),
			'codes'       => isset( $cache['codes'] ) && is_array( $cache['codes'] ) ? $cache['codes'] : null,
			'fetched_at'  => absint( $cache['fetched_at'] ?? 0 ),
			'checked_at'  => absint( $cache['checked_at'] ?? 0 ),
			'error'       => sanitize_key( $cache['error'] ?? '' ),
			// Consecutive successful lookups with no online products.
			'empty_count' => absint( $cache['empty_count'] ?? 0 ),
		);
	}

	/**
	 * Whether the cached record should be refreshed.
	 *
	 * @param array|null $cache From get_cache().
	 * @return bool
	 */
	private static function needs_refresh( $cache ) {
		if ( ! $cache ) {
			return true;
		}
		// A failed lookup, or a first "no online products" result that needs a
		// second check before UQPAY is hidden, is retried after 10 minutes.
		$ttl = ( $cache['ok'] && 1 !== $cache['empty_count'] ) ? self::FRESH_TTL : self::RETRY_TTL;
		return ( time() - $cache['checked_at'] ) >= $ttl;
	}

	/**
	 * Active product codes from the last good lookup, or null if unknown.
	 *
	 * Null means the lookup failed (or never ran) and there is no usable
	 * cache; the checkout then shows the generic entry.
	 *
	 * @return string[]|null
	 */
	public static function get_active_codes() {
		$cache = self::get_cache();
		if ( ! $cache || null === $cache['codes'] ) {
			return null;
		}
		if ( ( time() - $cache['fetched_at'] ) > self::MAX_STALE ) {
			return null;
		}
		return $cache['codes'];
	}

	/**
	 * Whether a list of active codes has no online product (it is empty, or
	 * holds only IN_PERSON_* products).
	 *
	 * @param string[] $codes Active product codes.
	 * @return bool
	 */
	private static function has_no_online_products( $codes ) {
		foreach ( $codes as $code ) {
			if ( 0 !== strpos( $code, 'IN_PERSON_' ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Whether two successful lookups in a row found no online products for
	 * this account (empty list, or only IN_PERSON_* products).
	 *
	 * Never true when the latest lookup failed, even if an earlier one
	 * succeeded.
	 *
	 * @return bool
	 */
	public static function has_confirmed_no_online_products() {
		$cache = self::get_cache();
		$codes = self::get_active_codes();
		if ( ! $cache || ! $cache['ok'] || null === $codes ) {
			return false;
		}
		return $cache['empty_count'] >= 2 && self::has_no_online_products( $codes );
	}

	/**
	 * Whether UQPAY may be hidden when no online products are confirmed.
	 *
	 * Off by default: the checkout then keeps the generic "Pay with UQPAY"
	 * entry. A store can opt in to hiding the gateway instead:
	 *
	 *     add_filter( 'uqpay_hide_gateway_without_online_products', '__return_true' );
	 *
	 * @return bool
	 */
	private static function hide_without_online_products() {
		/**
		 * Filters whether UQPAY is hidden at checkout when two lookups in a row
		 * found no active online payment products for the account.
		 *
		 * @since 1.1.0
		 *
		 * @param bool $hide Default false (UQPAY stays available, without brand icons).
		 */
		return (bool) apply_filters( 'uqpay_hide_gateway_without_online_products', false );
	}

	/**
	 * Whether UQPAY is hidden at checkout. Only when the
	 * uqpay_hide_gateway_without_online_products filter returns true and two
	 * successful lookups in a row found no online products. Errors never hide.
	 *
	 * @return bool
	 */
	public static function is_hidden() {
		if ( ! self::has_confirmed_no_online_products() || ! self::hide_without_online_products() ) {
			return false;
		}

		// A hidden gateway is never rendered, so schedule its re-check here
		// (cheap: reads the cache and the cron list, no API call).
		self::maybe_schedule_refresh();
		return true;
	}

	/**
	 * Matched brands for a currency, in display order.
	 *
	 * @param string[]|null $codes    Active product codes.
	 * @param string        $currency Order or cart currency; '' to ignore currency limits.
	 * @return array[] {id, label, group, src}
	 */
	private static function match_brands( $codes, $currency ) {
		if ( empty( $codes ) ) {
			return array();
		}

		$brands = array();
		foreach ( self::get_brand_map() as $code => $brand ) {
			if ( ! in_array( $code, $codes, true ) ) {
				continue;
			}
			if ( '' !== $currency && ! empty( $brand['currency'] ) && strtoupper( $currency ) !== $brand['currency'] ) {
				continue;
			}
			$brand['src'] = UQPAY_PLUGIN_URL . 'assets/images/brands/' . $brand['id'] . '.svg';
			$brands[]     = $brand;
		}
		return $brands;
	}

	/**
	 * Everything the checkout needs to render the UQPAY option.
	 *
	 * Reads the cache only, and schedules a background refresh if it is stale.
	 *
	 * @param array  $settings Gateway settings (title, description).
	 * @param string $currency Order or cart currency.
	 * @return array {title, description, cards, qr, show_logo, redirect_notice, redirect_suffix, logo}
	 */
	public static function get_display( $settings, $currency ) {
		self::maybe_schedule_refresh();

		$brands = self::match_brands( self::get_active_codes(), (string) $currency );
		$cards  = array_values( wp_list_filter( $brands, array( 'group' => 'card' ) ) );
		$qr     = array_values( wp_list_filter( $brands, array( 'group' => 'qr' ) ) );

		if ( $cards && $qr ) {
			$title = __( 'Card or QR code', 'uqpay-payment-gateway-for-woocommerce' );
		} elseif ( $cards ) {
			$title = __( 'Credit or debit card', 'uqpay-payment-gateway-for-woocommerce' );
		} elseif ( $qr ) {
			$title = __( 'Pay by QR code', 'uqpay-payment-gateway-for-woocommerce' );
		} else {
			$title = __( 'Pay with UQPAY', 'uqpay-payment-gateway-for-woocommerce' );
		}

		// A title the merchant changed from the default is kept as is.
		$saved_title = trim( (string) ( $settings['title'] ?? '' ) );
		if ( self::is_custom_title( $saved_title ) ) {
			$title = $saved_title;
		}

		// The default description is not shown; a merchant's own one is.
		$description      = trim( (string) ( $settings['description'] ?? '' ) );
		$default_descs    = array(
			'Pay securely with your credit card, debit card, or QR wallet.',
			__( 'Pay securely with your credit card, debit card, or QR wallet.', 'uqpay-payment-gateway-for-woocommerce' ),
			'Pay securely with your credit or debit card.',
		);
		if ( in_array( $description, $default_descs, true ) ) {
			$description = '';
		}

		$show_logo = ! empty( $brands );

		// With brands: text, then the UQPAY logo, then the suffix. Kept as
		// separate strings so no placeholder can leak from a translation.
		if ( $show_logo ) {
			/* translators: Start of the redirect line. The UQPAY logo follows, then a separate end-of-sentence string (usually "."). */
			$redirect_notice = __( 'Select “Place order” to continue to', 'uqpay-payment-gateway-for-woocommerce' );
			$redirect_suffix = _x( '.', 'end of the redirect line, after the UQPAY logo', 'uqpay-payment-gateway-for-woocommerce' );
		} else {
			$redirect_notice = __( 'Select “Place order” to see available payment methods.', 'uqpay-payment-gateway-for-woocommerce' );
			$redirect_suffix = '';
		}

		return array(
			'title'           => $title,
			'description'     => $description,
			'cards'           => $cards,
			'qr'              => $qr,
			'show_logo'       => $show_logo,
			'redirect_notice' => $redirect_notice,
			'redirect_suffix' => $redirect_suffix,
			'logo'            => UQPAY_PLUGIN_URL . 'assets/images/uqpay-logo.svg',
		);
	}

	/**
	 * Whether a saved Title setting differs from the default.
	 *
	 * @param string $title Saved title.
	 * @return bool
	 */
	private static function is_custom_title( $title ) {
		return '' !== $title && ! in_array( $title, array( self::DEFAULT_TITLE, __( 'Pay with UQPAY', 'uqpay-payment-gateway-for-woocommerce' ) ), true );
	}

	/**
	 * Title buyers see when no brand icons are shown: the merchant's custom
	 * Title, or "Pay with UQPAY". Plain text; escape on output.
	 *
	 * @return string
	 */
	public static function get_generic_title() {
		$settings = get_option( UQPAY_SETTINGS_KEY, array() );
		$saved    = trim( (string) ( is_array( $settings ) ? ( $settings['title'] ?? '' ) : '' ) );
		return self::is_custom_title( $saved ) ? $saved : __( 'Pay with UQPAY', 'uqpay-payment-gateway-for-woocommerce' );
	}

	/**
	 * Short advice for a failed lookup, by error code. Plain text.
	 *
	 * @param string $error Sanitized error code from the API client.
	 * @return string
	 */
	private static function get_error_advice( $error ) {
		// UQPAY answers "forbidden" for an account that is not one of this main
		// account's sub-accounts, as well as for a missing permission.
		$creds = self::get_credentials();
		if ( 'forbidden' === $error && $creds && '' !== $creds['account_id'] ) {
			return __( 'Check that the Sub-account ID belongs to an active sub-account under this main account, and that the API key has the payment:product:read permission.', 'uqpay-payment-gateway-for-woocommerce' );
		}

		switch ( $error ) {
			case 'auth_error':
				return __( 'UQPAY couldn\'t sign in with these API credentials from this server. Check the Client ID and API Key, and that this server\'s IP address is on the key\'s IP allowlist.', 'uqpay-payment-gateway-for-woocommerce' );
			case 'network_error':
				return __( 'Couldn\'t reach UQPAY (network error or timeout). It is retried automatically.', 'uqpay-payment-gateway-for-woocommerce' );
			case 'sub_account_not_found':
			case 'invalid_account_id':
				return __( 'UQPAY did not accept the Sub-account ID, so payments will fail. Check that it is the long account ID of an active sub-account under this main account.', 'uqpay-payment-gateway-for-woocommerce' );
			case 'mcc_not_configured':
				return __( 'This UQPAY account is not set up for online payments yet. Ask UQPAY to confirm its business category (MCC) and activate payment products.', 'uqpay-payment-gateway-for-woocommerce' );
			case 'bad_response':
				return __( 'UQPAY returned an unexpected response. It is retried automatically.', 'uqpay-payment-gateway-for-woocommerce' );
			default:
				return __( 'Check that the API key has the payment:product:read permission.', 'uqpay-payment-gateway-for-woocommerce' );
		}
	}

	/**
	 * Brand icon strip for the classic checkout label: cards, a separator, QR.
	 *
	 * @param array $display From get_display().
	 * @return string HTML, or '' when no brand matched.
	 */
	public static function get_icons_html( $display ) {
		if ( empty( $display['cards'] ) && empty( $display['qr'] ) ) {
			return '';
		}

		$html = '<span class="uqpay-brand-icons">';
		foreach ( $display['cards'] as $brand ) {
			$html .= self::get_icon_img( $brand );
		}
		if ( $display['cards'] && $display['qr'] ) {
			$html .= '<span class="uqpay-brand-separator" aria-hidden="true"></span>';
		}
		foreach ( $display['qr'] as $brand ) {
			$html .= self::get_icon_img( $brand );
		}
		$html .= '</span>';

		return $html;
	}

	/**
	 * One brand icon.
	 *
	 * @param array $brand {label, src}.
	 * @return string
	 */
	private static function get_icon_img( $brand ) {
		return '<img src="' . esc_url( $brand['src'] ) . '" alt="' . esc_attr( $brand['label'] ) . '" class="uqpay-brand-icon" width="38" height="24" style="width:38px;height:24px;max-height:24px;margin:0;" />';
	}

	/**
	 * Schedule a background refresh when the cache is stale.
	 */
	public static function maybe_schedule_refresh() {
		if ( ! self::get_credentials() || ! self::needs_refresh( self::get_cache() ) ) {
			return;
		}
		if ( ! wp_next_scheduled( self::CRON_HOOK ) ) {
			wp_schedule_single_event( time(), self::CRON_HOOK );
		}
	}

	/**
	 * WP-Cron callback: refresh if still stale.
	 */
	public static function cron_refresh() {
		if ( self::needs_refresh( self::get_cache() ) ) {
			self::refresh();
		}
	}

	/**
	 * Delete the cached result (e.g. when the settings change).
	 */
	public static function clear() {
		delete_option( self::OPTION );
	}

	/**
	 * Query UQPAY now and update the cache.
	 *
	 * On failure the last good result is kept and the lookup is retried later.
	 */
	public static function refresh() {
		$creds = self::get_credentials();
		if ( ! $creds ) {
			return;
		}

		$api      = new UQPAY_API( $creds['client_id'], $creds['client_secret'], $creds['is_sandbox'], $creds['account_id'] );
		$response = $api->get_payment_products( self::TIMEOUT );
		$codes    = self::parse_codes( $response );
		$now      = time();

		$cache = self::get_cache();
		if ( ! $cache ) {
			$cache = array(
				'key'         => self::cache_key( $creds ),
				'codes'       => null,
				'fetched_at'  => 0,
				'empty_count' => 0,
			);
		}

		if ( null === $codes ) {
			$error = sanitize_key( $response['error'] ?? '' );
			$cache['ok']         = false;
			$cache['checked_at'] = $now;
			$cache['error']      = $error ? $error : 'bad_response';
			UQPAY_Logger::log( 'Payment products lookup failed (' . $cache['error'] . '). Retrying in 10 minutes.', 'warning' );
		} else {
			$cache = array(
				'key'         => self::cache_key( $creds ),
				'ok'          => true,
				'codes'       => $codes,
				'fetched_at'  => $now,
				'checked_at'  => $now,
				'error'       => '',
				'empty_count' => self::has_no_online_products( $codes ) ? $cache['empty_count'] + 1 : 0,
			);
			$labels = wp_list_pluck( self::match_brands( $codes, '' ), 'label' );
			UQPAY_Logger::log( 'Payment products: ' . count( $codes ) . ' active; icons: ' . ( $labels ? implode( ', ', $labels ) : 'none' ) . '.' );
		}

		update_option( self::OPTION, $cache, false );

		if ( self::is_hidden() ) {
			UQPAY_Logger::log( 'UQPAY reports no active online payment products (confirmed by two checks); UQPAY is hidden at checkout.', 'warning' );
		} elseif ( self::has_confirmed_no_online_products() ) {
			UQPAY_Logger::log( 'UQPAY reports no active online payment products (confirmed by two checks); the checkout shows "Pay with UQPAY" without brand icons.', 'warning' );
		} elseif ( $cache['ok'] && 1 === $cache['empty_count'] ) {
			UQPAY_Logger::log( 'UQPAY reports no active online payment products; checking again in 10 minutes.', 'warning' );
		}
	}

	/**
	 * Extract the ACTIVE product codes from an API response.
	 *
	 * @param array $response UQPAY_API response {success, data}.
	 * @return string[]|null Codes, or null if the response is unusable.
	 */
	private static function parse_codes( $response ) {
		if ( ! is_array( $response ) || empty( $response['success'] ) ) {
			return null;
		}
		$products = $response['data']['data'] ?? null;
		if ( ! is_array( $products ) ) {
			return null;
		}

		$codes = array();
		foreach ( array_slice( $products, 0, 1000 ) as $product ) {
			if ( ! is_array( $product ) || 'ACTIVE' !== ( $product['status'] ?? '' ) ) {
				continue;
			}
			$code = $product['product_code'] ?? '';
			if ( is_string( $code ) && preg_match( '/^[A-Z0-9_]{1,64}$/', $code ) ) {
				$codes[] = $code;
			}
		}

		return array_values( array_unique( $codes ) );
	}

	/**
	 * One-line summary for the settings page.
	 *
	 * @return string Plain text.
	 */
	public static function get_admin_status() {
		if ( ! self::get_credentials() ) {
			return __( 'Shown at checkout: enter your API credentials and save to check which payment methods are active.', 'uqpay-payment-gateway-for-woocommerce' );
		}

		$cache = self::get_cache();
		if ( ! $cache ) {
			return __( 'Shown at checkout: not checked yet. Save the settings to check now.', 'uqpay-payment-gateway-for-woocommerce' );
		}

		$format     = get_option( 'date_format' ) . ' ' . get_option( 'time_format' );
		$codes      = self::get_active_codes();
		$checked_at = wp_date( $format, $cache['checked_at'] );
		$generic    = self::get_generic_title();

		// Latest check succeeded, but too long ago: the background refresh is not running.
		if ( null === $codes && $cache['ok'] ) {
			return sprintf(
				/* translators: 1: payment method title, 2: date and time */
				__( 'Shown at checkout: “%1$s” without brand icons · last checked %2$s. Background refresh hasn\'t run recently — save the settings to refresh now; check that WP-Cron is working.', 'uqpay-payment-gateway-for-woocommerce' ),
				$generic,
				$checked_at
			);
		}

		if ( null === $codes ) {
			return sprintf(
				/* translators: 1: payment method title, 2: error code, 3: date and time, 4: advice sentence */
				__( 'Shown at checkout: “%1$s” without brand icons. The payment products lookup failed (%2$s) · last checked %3$s. %4$s', 'uqpay-payment-gateway-for-woocommerce' ),
				$generic,
				$cache['error'] ? $cache['error'] : 'error',
				$checked_at,
				self::get_error_advice( $cache['error'] )
			);
		}

		$fetched_at = wp_date( $format, $cache['fetched_at'] );
		$no_online  = self::has_no_online_products( $codes );

		// Default: UQPAY is never hidden; the merchant is told to check with UQPAY.
		if ( $no_online && ! self::hide_without_online_products() ) {
			$text = sprintf(
				/* translators: 1: payment method title, 2: date and time */
				__( 'Shown at checkout: “%1$s” without brand icons. UQPAY found no active online payment products for this account · last checked %2$s. Buyers still see “%1$s”; contact UQPAY to check which payment products are active on your account.', 'uqpay-payment-gateway-for-woocommerce' ),
				$generic,
				$fetched_at
			);
			if ( ! $cache['ok'] ) {
				$text .= ' ' . sprintf(
					/* translators: %s: date and time */
					__( '(a newer check failed at %s; the last good result is shown)', 'uqpay-payment-gateway-for-woocommerce' ),
					$checked_at
				);
			}
			return $text;
		}

		if ( $no_online && ! $cache['ok'] ) {
			return sprintf(
				/* translators: 1: payment method title, 2: date and time of the last successful check, 3: date and time of the failed check */
				__( 'Shown at checkout: “%1$s” without brand icons. The check on %2$s found no active online payment products, but the latest check failed (%3$s), so UQPAY is shown as “%1$s” until a check succeeds.', 'uqpay-payment-gateway-for-woocommerce' ),
				$generic,
				$fetched_at,
				$checked_at
			);
		}

		if ( $no_online && self::is_hidden() ) {
			return sprintf(
				/* translators: %s: date and time */
				__( 'Shown at checkout: nothing. UQPAY is hidden because two checks in a row found no active online payment products for this account · last checked %s', 'uqpay-payment-gateway-for-woocommerce' ),
				$fetched_at
			);
		}

		if ( $no_online ) {
			return sprintf(
				/* translators: 1: payment method title, 2: date and time */
				__( 'Shown at checkout: “%1$s” without brand icons. UQPAY reports no active online payment products for this account · last checked %2$s. If the next check (in about 10 minutes, or when you save the settings) confirms this, UQPAY will be hidden at checkout.', 'uqpay-payment-gateway-for-woocommerce' ),
				$generic,
				$fetched_at
			);
		}

		$groups = array();
		foreach ( array( 'card', 'qr' ) as $group ) {
			$labels = array();
			foreach ( wp_list_filter( self::match_brands( $codes, '' ), array( 'group' => $group ) ) as $brand ) {
				$labels[] = empty( $brand['currency'] )
					? $brand['label']
					: sprintf(
						/* translators: 1: brand name, 2: currency code */
						__( '%1$s (%2$s orders only)', 'uqpay-payment-gateway-for-woocommerce' ),
						$brand['label'],
						$brand['currency']
					);
			}
			if ( $labels ) {
				$groups[] = implode( ', ', $labels );
			}
		}
		$brands = $groups
			? implode( ' | ', $groups )
			: sprintf(
				/* translators: %s: payment method title */
				__( '“%s” without brand icons (no active product has an icon yet)', 'uqpay-payment-gateway-for-woocommerce' ),
				$generic
			);
		$text   = sprintf(
			/* translators: 1: list of payment brands, 2: date and time */
			__( 'Shown at checkout: %1$s · last checked %2$s', 'uqpay-payment-gateway-for-woocommerce' ),
			$brands,
			$fetched_at
		);

		if ( ! $cache['ok'] ) {
			$text .= ' ' . sprintf(
				/* translators: %s: date and time */
				__( '(a newer check failed at %s; the last good result is shown)', 'uqpay-payment-gateway-for-woocommerce' ),
				$checked_at
			);
		}

		return $text;
	}
}
