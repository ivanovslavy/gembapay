<?php
/**
 * GembaPay API Handler
 *
 * @package GembaPay
 */

defined( 'ABSPATH' ) || exit;

/**
 * GembaPay API Class
 */
class GembaPay_API {

	/**
	 * Allowed clock difference for Signature-V2 timestamps (seconds).
	 */
	const SIGNATURE_TOLERANCE = 300;

	/**
	 * API Key
	 *
	 * @var string
	 */
	private $api_key;

	/**
	 * API Base URL
	 *
	 * @var string
	 */
	private $api_url;

	/**
	 * Constructor
	 *
	 * @param string $api_key API Key.
	 */
	public function __construct( $api_key ) {
		$this->api_key = $api_key;
		$this->api_url = GEMBAPAY_API_URL;
	}

	/**
	 * Create a payment request: POST /api/merchant/payment-request. The backend reads exactly
	 * orderId, amount, currency, description, expiresInMinutes and metadata; it answers 201 with paymentUrl, amountUsd,
	 * amountOriginal, currencyOriginal, exchangeRate, allowedMethods, expiresAt (24 hours by default) and metadata.
	 * Test or live is decided by the key prefix (gembapay_test_ / gembapay_live_).
	 *
	 * @param string $order_id    Order ID.
	 * @param float  $amount      Amount.
	 * @param string $currency    Currency code.
	 * @param string $description Description.
	 * @param int    $expires_in_minutes Minutes the request can be paid (5-1440); 0 = GembaPay default (24 hours).
	 * @param array  $metadata    Key/value data for the payment (see self::clean_metadata()); empty = none.
	 * @return array|WP_Error
	 */
	public function create_payment( $order_id, $amount, $currency = 'USD', $description = '', $expires_in_minutes = 0, $metadata = array() ) {
		$payload = array(
			'orderId'     => $order_id,
			'amount'      => floatval( $amount ),
			'currency'    => strtoupper( (string) $currency ),
			'description' => $description,
		);
		if ( $expires_in_minutes >= 5 && $expires_in_minutes <= 1440 ) {
			$payload['expiresInMinutes'] = (int) $expires_in_minutes;
		}
		$metadata = self::clean_metadata( $metadata );
		if ( ! empty( $metadata ) ) {
			$payload['metadata'] = $metadata;
		}

		return $this->request( 'POST', '/api/merchant/payment-request', $payload );
	}

	/**
	 * Keep only what the GembaPay API accepts as metadata, so a filter can never make the payment fail:
	 * at most 20 keys of 1-40 characters A-Z a-z 0-9 _, scalar values as strings of at most 500 characters without
	 * control characters, GembaPay's reserved keys left out, the whole object at most 4 KB.
	 *
	 * @param mixed $metadata Metadata from the gembapay_payment_metadata filter.
	 * @return array
	 */
	public static function clean_metadata( $metadata ) {
		if ( ! is_array( $metadata ) ) {
			return array();
		}
		$reserved = array( 'orderId', 'merchantId', 'merchantEmail', 'feeRate', 'fixedFeeEur', 'feeInEur', 'feeInPaymentCurrency', 'paymentCurrency', 'paymentAmount', 'gembapayRefundId', 'constructor', 'prototype' );
		$clean    = array();
		foreach ( $metadata as $key => $value ) {
			$key = (string) $key;
			if ( count( $clean ) >= 20 || ! preg_match( '/^[A-Za-z0-9_]{1,40}$/', $key ) || in_array( $key, $reserved, true ) ) {
				continue;
			}
			if ( is_bool( $value ) ) {
				$value = $value ? 'true' : 'false';
			} elseif ( is_int( $value ) || ( is_float( $value ) && is_finite( $value ) ) || is_string( $value ) ) {
				$value = (string) $value;
			} else {
				continue;
			}
			$length = preg_match_all( '/./su', $value );
			if ( false === $length || $length > 500 || preg_match( '/[\x00-\x1F\x7F]/', $value ) ) {
				continue;
			}
			$clean[ $key ] = $value;
			if ( strlen( (string) wp_json_encode( $clean ) ) > 4096 ) {
				unset( $clean[ $key ] );
				break;
			}
		}
		return $clean;
	}

	/**
	 * Refund a payment fully or partly (API key needs the "refunds:write" permission).
	 *
	 * The amount is in the currency the customer was CHARGED in (the payment currency), which can differ from the order
	 * currency: PayPal charges a currency it does not take (e.g. RON) in EUR. Since 1.6.7 that currency is sent with the
	 * refund, and GembaPay refuses the refund (currency_mismatch) instead of reading the amount in another currency.
	 *
	 * @param string      $order_id        GembaPay order ID.
	 * @param string|null $amount          Amount in $currency (at most 2 decimals); null refunds everything still refundable.
	 * @param string      $reason          Reason shown to the customer where supported.
	 * @param string      $idempotency_key Same key on a retry → the refund cannot happen twice.
	 * @param string|null $currency        ISO code of the charge currency the amount is in (since 1.6.7).
	 * @return array|WP_Error The refund object.
	 */
	public function create_refund( $order_id, $amount, $reason, $idempotency_key, $currency = null ) {
		$payload = array( 'orderId' => $order_id );
		if ( null !== $amount && '' !== (string) $amount ) {
			$payload['amount'] = (string) $amount;
		}
		if ( is_string( $currency ) && preg_match( '/^[A-Za-z]{3}$/', $currency ) ) {
			$payload['currency'] = strtoupper( $currency );
		}
		if ( '' !== (string) $reason ) {
			$payload['reason'] = substr( (string) $reason, 0, 500 );
		}

		$response = $this->request( 'POST', '/api/v1/refunds', $payload, array( 'Idempotency-Key' => $idempotency_key ) );
		if ( is_wp_error( $response ) ) {
			return $response;
		}
		return isset( $response['refund'] ) ? $response['refund'] : new WP_Error( 'gembapay_api_error', 'Unexpected refund response' );
	}

	/**
	 * Get payment status
	 *
	 * @param string $order_id Order ID.
	 * @return array|WP_Error
	 */
	public function get_payment_status( $order_id ) {
		return $this->request( 'GET', '/api/merchant/payment-status/' . rawurlencode( $order_id ) );
	}

	/**
	 * Get payment details
	 *
	 * @param string $order_id Order ID.
	 * @return array|WP_Error
	 */
	public function get_payment( $order_id ) {
		return $this->request( 'GET', '/api/merchant/payment/' . rawurlencode( $order_id ) );
	}

	/**
	 * Make API request
	 *
	 * @param string $method        HTTP method.
	 * @param string $endpoint      API endpoint.
	 * @param array  $data          Request data.
	 * @param array  $extra_headers Additional headers.
	 * @return array|WP_Error
	 */
	private function request( $method, $endpoint, $data = array(), $extra_headers = array() ) {
		$url = $this->api_url . $endpoint;

		$args = array(
			'method'  => $method,
			'timeout' => 30,
			'headers' => array_merge(
				array(
					'Authorization' => 'Bearer ' . $this->api_key,
					'Content-Type'  => 'application/json',
					'Accept'        => 'application/json',
					'User-Agent'    => 'GembaPay-WooCommerce/' . GEMBAPAY_VERSION,
				),
				$extra_headers
			),
		);

		if ( in_array( $method, array( 'POST', 'PATCH' ), true ) && ! empty( $data ) ) {
			$args['body'] = wp_json_encode( $data );
		}

		$response = wp_remote_request( $url, $args );

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$status_code = wp_remote_retrieve_response_code( $response );
		$body        = wp_remote_retrieve_body( $response );
		$decoded     = json_decode( $body, true );

		if ( $status_code < 200 || $status_code >= 300 ) {
			// The backend answers errors as { error, code?, message?, details? }.
			$message = isset( $decoded['message'] ) ? $decoded['message'] : 'HTTP ' . $status_code;
			$message = isset( $decoded['error'] ) ? $decoded['error'] : $message;

			return new WP_Error(
				'gembapay_api_error',
				$message,
				array(
					'status'   => $status_code,
					'code'     => isset( $decoded['code'] ) ? $decoded['code'] : null,
					'response' => $decoded,
				)
			);
		}

		return $decoded;
	}

	/**
	 * Verify the X-GembaPay-Signature-V2 header: "t=<unix>,v1=<hex>[,v1=<hex>]",
	 * v1 = HMAC-SHA256(secret, "<t>.<raw body>"). The timestamp is signed and must be within
	 * 5 minutes, so a captured webhook cannot be replayed. Any v1 may match (secret rotation).
	 *
	 * @param string $payload Raw request body.
	 * @param string $header  Header value.
	 * @param string $secret  Webhook secret.
	 * @return bool
	 */
	public static function verify_webhook_signature_v2( $payload, $header, $secret ) {
		if ( empty( $header ) || empty( $secret ) ) {
			return false;
		}
		$timestamp  = 0;
		$signatures = array();
		foreach ( array_map( 'trim', explode( ',', (string) $header ) ) as $part ) {
			if ( 0 === strpos( $part, 't=' ) ) {
				$t         = substr( $part, 2 );
				$timestamp = ctype_digit( $t ) ? (int) $t : 0;
			} elseif ( 0 === strpos( $part, 'v1=' ) ) {
				$signatures[] = substr( $part, 3 );
			}
		}
		if ( $timestamp <= 0 || empty( $signatures ) || abs( time() - $timestamp ) > self::SIGNATURE_TOLERANCE ) {
			return false;
		}
		$expected = hash_hmac( 'sha256', $timestamp . '.' . $payload, $secret );
		foreach ( $signatures as $signature ) {
			if ( hash_equals( $expected, $signature ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Verify the legacy X-GembaPay-Signature header (bare hex HMAC-SHA256 over the raw body, no
	 * timestamp, so no replay protection). GembaPay still sends it next to V2; the webhook handler
	 * does not accept it on its own (see GembaPay_Webhook::handle).
	 *
	 * @param string $payload   Raw payload.
	 * @param string $signature Signature from header.
	 * @param string $secret    Webhook secret.
	 * @return bool
	 */
	public static function verify_webhook_signature( $payload, $signature, $secret ) {
		if ( empty( $signature ) || empty( $secret ) ) {
			return false;
		}

		$expected = hash_hmac( 'sha256', $payload, $secret );

		return hash_equals( $expected, (string) $signature );
	}

	/**
	 * Generate a unique GembaPay order ID for one payment attempt: WC-<order id>-<unix time>-<random>.
	 *
	 * @param int $wc_order_id WooCommerce order ID.
	 * @return string
	 */
	public static function generate_order_id( $wc_order_id ) {
		// A random suffix (since 1.6.7): two attempts in the same second (a double click) got the same id and GembaPay
		// refused the second one (409). The "WC-<id>-<time>" start is kept — the webhook handler and GembaPay read it.
		return 'WC-' . $wc_order_id . '-' . time() . '-' . strtolower( wp_generate_password( 6, false, false ) );
	}
}
