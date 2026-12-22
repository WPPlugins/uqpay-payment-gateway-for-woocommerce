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

	/**
	 * Constructor.
	 *
	 * @param string $client_id     UQPAY Client ID.
	 * @param string $client_secret UQPAY Client Secret.
	 * @param bool   $is_sandbox    Whether to use sandbox endpoints.
	 */
	public function __construct( $client_id, $client_secret, $is_sandbox = true ) {
		$this->client_id     = $client_id;
		$this->client_secret = $client_secret;
		$this->base_url      = $is_sandbox ? UQPAY_API_SANDBOX_URL : UQPAY_API_LIVE_URL;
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
	 * @return array
	 */
	public function retrieve_payment_intent( $payment_intent_id ) {
		if ( ! preg_match( '/^[a-zA-Z0-9_-]+$/', $payment_intent_id ) ) {
			return array( 'success' => false, 'error' => 'invalid_id', 'message' => 'Invalid payment intent ID format' );
		}

		return $this->request( 'GET', '/v2/payment_intents/' . $payment_intent_id );
	}

	/**
	 * Create a refund.
	 * POST /v2/payment/refunds
	 *
	 * @param array $params {payment_intent_id, payment_attempt_id, amount, reason, metadata}.
	 * @return array
	 */
	public function create_refund( $params ) {
		return $this->request( 'POST', '/v2/payment/refunds', $params );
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
			$err_code    = sanitize_key( $response_body['error'] ?? 'api_error' );
			UQPAY_Logger::log( 'API Error [' . $method . ' ' . $endpoint . '] HTTP ' . absint( $status_code ) . ': ' . $err_message, 'error' );
			return array(
				'success' => false,
				'error'   => $err_code,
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
