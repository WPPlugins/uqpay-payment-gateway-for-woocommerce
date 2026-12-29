<?php
/**
 * UQPAY API Client.
 *
 * Handles all server-side communication with the UQPAY API:
 * - Auth token (POST /v1/connect/token)
 * - Create Payment Intent (POST /v2/payment_intents/create)
 * - Retrieve Payment Intent (GET /v2/payment_intents/{id})
 * - Create Refund (POST /v2/payment/refunds)
 * - Retrieve Refund (GET /v2/payment/refunds/{id})
 * - List Refunds of a payment (GET /v2/payment/refunds?payment_intent_id=)
 * - List Payment Products (GET /v2/payment/payment_products)
 */

defined( 'ABSPATH' ) || exit;

class UQPAY_API {

	/** @var string */
	private $client_id;

	/** @var string */
	private $client_secret;

	/** @var string */
	private $base_url;

	/** @var string|null */
	private $auth_token = null;

	/** @var string Sub-account (UUID) the requests are made for; '' = the main account. */
	private $account_id;

	/**
	 * Constructor.
	 *
	 * @param string $client_id     UQPAY Client ID.
	 * @param string $client_secret UQPAY Client Secret.
	 * @param bool   $is_sandbox    Whether to use sandbox endpoints.
	 * @param string $account_id    Optional sub-account ID, sent as x-on-behalf-of.
	 */
	public function __construct( $client_id, $client_secret, $is_sandbox = true, $account_id = '' ) {
		$this->client_id     = $client_id;
		$this->client_secret = $client_secret;
		$this->base_url      = $is_sandbox ? UQPAY_API_SANDBOX_URL : UQPAY_API_LIVE_URL;
		$this->account_id    = (string) $account_id;
	}

	/**
	 * Get auth token from UQPAY.
	 * POST /v1/connect/token
	 *
	 * Caches the token in a WordPress transient for 25 minutes (token valid for 30 min).
	 *
	 * @param int $timeout Request timeout in seconds.
	 * @return array {success: bool, data?: array, error?: string, message?: string}
	 */
	public function get_auth_token( $timeout = 30 ) {
		// Check cached token first.
		$transient_key = 'uqpay_auth_token_' . md5( $this->client_id . $this->client_secret );
		$cached        = get_transient( $transient_key );

		if ( $cached ) {
			$this->auth_token = $cached;
			return array(
				'success' => true,
				'data'    => array( 'auth_token' => $cached ),
			);
		}

		$url = $this->base_url . '/v1/connect/token';

		add_action( 'http_api_curl', array( $this, 'force_ipv4' ) );
		$response = wp_remote_post(
			$url,
			array(
				'timeout' => $timeout,
				'headers' => array(
					'Content-Type'    => 'application/json',
					'Accept'          => 'application/json',
					'x-client-id'     => $this->client_id,
					'x-api-key'       => $this->client_secret,
				),
			)
		);
		remove_action( 'http_api_curl', array( $this, 'force_ipv4' ) );

		if ( is_wp_error( $response ) ) {
			UQPAY_Logger::log( 'Auth token request failed: ' . $response->get_error_message(), 'error' );
			return array(
				'success' => false,
				'error'   => 'network_error',
				'message' => $response->get_error_message(),
			);
		}

		$raw_body = wp_remote_retrieve_body( $response );
		$body     = json_decode( $raw_body, true );
		if ( ! is_array( $body ) ) {
			$body = array();
		}
		$status = wp_remote_retrieve_response_code( $response );

		// Never log the raw body: on success it contains the auth token.
		UQPAY_Logger::log( 'Auth request to: ' . esc_url_raw( $url ) . ' | HTTP ' . absint( $status ) );

		if ( $status >= 400 || empty( $body['auth_token'] ) ) {
			$err_message = sanitize_text_field( $body['message'] ?? 'Unknown error' );
			UQPAY_Logger::log( 'Auth token failed. HTTP ' . absint( $status ) . ': ' . $err_message, 'error' );
			return array(
				'success' => false,
				'error'   => 'auth_error',
				'message' => $err_message ?: 'Authentication failed',
			);
		}

		$this->auth_token = sanitize_text_field( $body['auth_token'] );

		// Cache for 25 minutes (5 min buffer before 30 min expiry).
		set_transient( $transient_key, $this->auth_token, 25 * MINUTE_IN_SECONDS );

		UQPAY_Logger::log( 'Auth token obtained successfully.' );

		return array(
			'success' => true,
			'data'    => $body,
		);
	}

	/**
	 * Create a Payment Intent.
	 * POST /v2/payment_intents/create
	 *
	 * @param array  $params          {amount, currency, merchant_order_id, description, return_url}.
	 * @param string $idempotency_key Optional caller-supplied idempotency key.
	 * @return array
	 */
	public function create_payment_intent( $params, $idempotency_key = '' ) {
		return $this->request( 'POST', '/v2/payment_intents/create', $params, $idempotency_key );
	}

	/**
	 * Retrieve a Payment Intent (server-side verification).
	 * GET /v2/payment_intents/{id}
	 *
	 * @param string $payment_intent_id Payment Intent ID.
	 * @param int    $timeout           Request timeout in seconds.
	 * @return array
	 */
	public function retrieve_payment_intent( $payment_intent_id, $timeout = 30 ) {
		if ( ! preg_match( '/^[a-zA-Z0-9_-]+$/', $payment_intent_id ) ) {
			return array( 'success' => false, 'error' => 'invalid_id', 'message' => 'Invalid payment intent ID format' );
		}

		return $this->request( 'GET', '/v2/payment_intents/' . $payment_intent_id, array(), '', $timeout );
	}

	/**
	 * Create a refund.
	 * POST /v2/payment/refunds
	 *
	 * UQPAY returns the original refund when an idempotency key is sent again,
	 * even with a different amount: never reuse a key for another amount.
	 *
	 * @param array  $params          {payment_intent_id, payment_attempt_id, amount, reason, metadata}.
	 * @param string $idempotency_key Optional idempotency key (UUID).
	 * @return array
	 */
	public function create_refund( $params, $idempotency_key = '' ) {
		return $this->request( 'POST', '/v2/payment/refunds', $params, $idempotency_key );
	}

	/**
	 * Find the refund of a payment that was sent with the given reference
	 * (metadata.wc_refund_key).
	 *
	 * @param string $payment_intent_id Payment Intent ID.
	 * @param string $refund_key        Reference stored in the refund metadata.
	 * @return array {success: bool, data?: array|null} data is null when UQPAY has no such refund.
	 */
	public function find_refund( $payment_intent_id, $refund_key ) {
		$page_size = 50;
		// A payment has few refunds; the page limit only prevents an endless loop.
		for ( $page = 1; $page <= 10; $page++ ) {
			$result = $this->request( 'GET', '/v2/payment/refunds?payment_intent_id=' . rawurlencode( $payment_intent_id ) . '&page_size=' . $page_size . '&page_number=' . $page );
			if ( ! $result['success'] ) {
				return $result;
			}
			$refunds = $result['data']['data'] ?? null;
			if ( ! is_array( $refunds ) ) {
				break;
			}
			foreach ( $refunds as $refund ) {
				if ( is_array( $refund ) && ( $refund['metadata']['wc_refund_key'] ?? '' ) === $refund_key ) {
					return array(
						'success' => true,
						'data'    => $refund,
					);
				}
			}
			if ( count( $refunds ) < $page_size ) {
				return array(
					'success' => true,
					'data'    => null,
				);
			}
		}

		return array(
			'success' => false,
			'error'   => 'bad_response',
			'message' => 'Refund list could not be read',
		);
	}

	/**
	 * Whether a failed request was certainly not carried out by UQPAY.
	 *
	 * Timeouts, server errors, unreadable responses and "still processing"
	 * answers (HTTP 400 with a numeric code) are not certain.
	 *
	 * @param array $result Failed result from this class.
	 * @return bool
	 */
	public static function is_definite_failure( $result ) {
		$error = (string) ( $result['error'] ?? '' );
		if ( in_array( $error, array( 'auth_error', 'invalid_account_id' ), true ) ) {
			return true; // The request was never sent.
		}
		$status = (int) ( $result['status'] ?? 0 );
		return $status >= 400 && $status < 500
			&& ! in_array( $status, array( 408, 409, 425, 429 ), true )
			&& 'api_error' !== $error
			&& 0 !== strpos( $error, 'idempotency' )
			&& 1 === preg_match( '/^[a-z][a-z0-9_]*$/', $error );
	}

	/**
	 * Retrieve a refund.
	 * GET /v2/payment/refunds/{id}
	 *
	 * @param string $refund_id Refund ID.
	 * @return array
	 */
	public function retrieve_refund( $refund_id ) {
		if ( ! preg_match( '/^[a-zA-Z0-9_-]+$/', $refund_id ) ) {
			return array( 'success' => false, 'error' => 'invalid_id', 'message' => 'Invalid refund ID format' );
		}

		return $this->request( 'GET', '/v2/payment/refunds/' . $refund_id );
	}

	/**
	 * List the merchant's ACTIVE payment products.
	 * GET /v2/payment/payment_products?status=ACTIVE
	 *
	 * Requires the API key scope payment:product:read.
	 *
	 * @param int $timeout Request timeout in seconds.
	 * @return array
	 */
	public function get_payment_products( $timeout = 10 ) {
		return $this->request( 'GET', '/v2/payment/payment_products?status=ACTIVE', array(), '', $timeout );
	}

	/**
	 * Make an authenticated API request.
	 *
	 * @param string $method   HTTP method (GET, POST).
	 * @param string $endpoint API endpoint path.
	 * @param array  $body     Request body for POST requests.
	 * @param string $idempotency_key Optional idempotency key for POST requests.
	 * @param int    $timeout  Request timeout in seconds.
	 * @return array {success: bool, data?: array, error?: string, message?: string}
	 */
	private function request( $method, $endpoint, $body = array(), $idempotency_key = '', $timeout = 30 ) {
		return $this->do_request( $method, $endpoint, $body, $idempotency_key, true, $timeout );
	}

	/**
	 * Execute the API request, with optional single retry on 401.
	 */
	private function do_request( $method, $endpoint, $body, $idempotency_key, $retry_on_401, $timeout = 30 ) {
		// Never fall back to the main account: a malformed sub-account ID stops
		// the request, so a payment cannot reach the wrong account.
		if ( '' !== $this->account_id && ! UQPAY_Helper::is_valid_account_id( $this->account_id ) ) {
			UQPAY_Logger::log( 'API request blocked [' . $method . ' ' . $endpoint . ']: the sub-account ID is not a valid account ID.', 'error' );
			return array(
				'success' => false,
				'error'   => 'invalid_account_id',
				'message' => 'The UQPAY sub-account ID is not valid.',
			);
		}

		// Auto-authenticate if no token is available.
		if ( ! $this->auth_token ) {
			$auth = $this->get_auth_token( $timeout );
			if ( ! $auth['success'] ) {
				return $auth;
			}
		}

		$args = array(
			'method'  => $method,
			'timeout' => $timeout,
			'headers' => array(
				'Content-Type' => 'application/json',
				'Accept'       => 'application/json',
				'x-auth-token' => 'Bearer ' . $this->auth_token,
				'x-client-id'  => $this->client_id,
			),
		);

		// Act for the sub-account. Not sent on the token request, which always
		// belongs to the main account.
		if ( '' !== $this->account_id ) {
			$args['headers']['x-on-behalf-of'] = $this->account_id;
		}

		// Add idempotency key for POST requests.
		if ( 'POST' === $method ) {
			$args['headers']['x-idempotency-key'] = $idempotency_key ?: wp_generate_uuid4();
		}

		if ( 'POST' === $method && ! empty( $body ) ) {
			$args['body'] = wp_json_encode( $body );
		}

		$url = $this->base_url . $endpoint;
		add_action( 'http_api_curl', array( $this, 'force_ipv4' ) );
		$response = wp_remote_request( $url, $args );
		remove_action( 'http_api_curl', array( $this, 'force_ipv4' ) );

		if ( is_wp_error( $response ) ) {
			UQPAY_Logger::log( 'API Error [' . $endpoint . ']: ' . $response->get_error_message(), 'error' );
			return array(
				'success' => false,
				'error'   => 'network_error',
				'message' => $response->get_error_message(),
			);
		}

		$status_code   = wp_remote_retrieve_response_code( $response );
		$response_body = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( ! is_array( $response_body ) ) {
			$response_body = array();
		}

		UQPAY_Logger::log( 'API [' . $method . ' ' . $endpoint . '] HTTP ' . absint( $status_code ) );

		// Retry once with a fresh token on 401 (expired token race window).
		if ( 401 === $status_code && $retry_on_401 ) {
			UQPAY_Logger::log( 'Auth token expired, refreshing and retrying [' . $method . ' ' . $endpoint . ']' );
			$this->auth_token = null;
			delete_transient( 'uqpay_auth_token_' . md5( $this->client_id . $this->client_secret ) );
			$auth = $this->get_auth_token( $timeout );
			if ( ! $auth['success'] ) {
				return $auth;
			}
			return $this->do_request( $method, $endpoint, $body, $idempotency_key, false, $timeout );
		}

		if ( $status_code >= 400 ) {
			$err_message = sanitize_text_field( $response_body['message'] ?? 'Unknown error' );
			$err_code    = sanitize_key( $response_body['error'] ?? ( $response_body['code'] ?? 'api_error' ) );
			UQPAY_Logger::log( 'API Error [' . $method . ' ' . $endpoint . '] HTTP ' . absint( $status_code ) . ': ' . $err_message, 'error' );
			return array(
				'success' => false,
				'error'   => $err_code,
				'status'  => (int) $status_code,
				'message' => $err_message ?: ( 'API request failed (HTTP ' . absint( $status_code ) . ')' ),
			);
		}

		return array(
			'success' => true,
			'data'    => $response_body,
		);
	}

	/**
	 * Force cURL to use IPv4 for UQPAY API requests.
	 *
	 * @param resource $handle cURL handle.
	 */
	public function force_ipv4( $handle ) {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_setopt -- Called via http_api_curl hook; direct cURL access is required.
		curl_setopt( $handle, CURLOPT_IPRESOLVE, CURL_IPRESOLVE_V4 );
	}
}
