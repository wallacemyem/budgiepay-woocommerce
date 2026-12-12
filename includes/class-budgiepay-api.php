<?php
/**
 * A small BudgiePay API client on top of the WordPress HTTP API.
 */

defined( 'ABSPATH' ) || exit;

class BudgiePay_Api_Exception extends Exception {
	/** @var string */
	public $error_code;

	public function __construct( $message, $status = 0, $error_code = 'http_error' ) {
		parent::__construct( $message, (int) $status );
		$this->error_code = $error_code;
	}
}

class BudgiePay_Api {
	const API_BASE = 'https://api.budgiepay.online';
	const APP_BASE = 'https://budgiepay.online';

	/** @var string */
	private $api_key;

	public function __construct( $api_key ) {
		$this->api_key = (string) $api_key;
	}

	/** Every asset on the platform, cached for an hour. */
	public static function assets() {
		$cached = get_transient( 'budgiepay_assets' );
		if ( is_array( $cached ) ) {
			return $cached;
		}
		$api    = new self( '' );
		$assets = $api->request( 'GET', '/api/v1/supported-assets', null, null, false );
		set_transient( 'budgiepay_assets', $assets, HOUR_IN_SECONDS );
		return $assets;
	}

	/** Enabled assets keyed "SYMBOL:network". */
	public static function enabled_assets() {
		$out = array();
		foreach ( self::assets() as $a ) {
			if ( 'enabled' === $a['status'] ) {
				$out[ strtoupper( $a['symbol'] ) . ':' . $a['network'] ] = $a;
			}
		}
		return $out;
	}

	public function create_payment( array $body, $idempotency_key ) {
		return $this->request( 'POST', '/api/v1/payment-intents', $body, $idempotency_key );
	}

	public function get_payment( $id ) {
		return $this->request( 'GET', '/api/v1/payment-intents/' . rawurlencode( $id ) );
	}

	public static function checkout_url( array $payment ) {
		return self::APP_BASE . '/pay/' . rawurlencode( $payment['checkout_token'] );
	}

	public static function is_final( array $payment ) {
		return isset( $payment['status'] ) && in_array( $payment['status'], array( 'paid', 'overpaid' ), true );
	}

	/** "25.5" with 6 decimals -> "25500000". */
	public static function to_base_units( $amount, $decimals ) {
		$s = str_replace( ',', '.', trim( (string) $amount ) );
		if ( ! preg_match( '/^\d+(\.\d+)?$/', $s ) ) {
			throw new InvalidArgumentException( 'Invalid amount: ' . $amount );
		}
		$parts = explode( '.', $s, 2 );
		$frac  = isset( $parts[1] ) ? rtrim( $parts[1], '0' ) : '';
		if ( strlen( $frac ) > $decimals ) {
			throw new InvalidArgumentException( 'Too many decimals: ' . $amount );
		}
		$units = ltrim( $parts[0] . str_pad( $frac, $decimals, '0' ), '0' );
		return '' === $units ? '0' : $units;
	}

	/** "25500000" with 6 decimals -> "25.5". */
	public static function from_base_units( $units, $decimals ) {
		$s      = ltrim( (string) $units, '0' );
		$padded = str_pad( $s, $decimals + 1, '0', STR_PAD_LEFT );
		$whole  = substr( $padded, 0, -$decimals );
		$frac   = rtrim( substr( $padded, -$decimals ), '0' );
		return '' === $frac ? $whole : $whole . '.' . $frac;
	}

	/**
	 * Verify Budgie-Signature: t=<unix>,v1=<hex HMAC-SHA256(secret, "<t>.<raw body>")>.
	 * Every v1 signature in the header is checked against every secret (one
	 * secret, or several while rotating), and one match is enough.
	 *
	 * @param string|string[] $secret
	 * @return array the decoded event
	 */
	public static function verify_webhook( $raw_body, $header, $secret, $tolerance = 300, $now = null ) {
		if ( empty( $header ) ) {
			throw new Exception( 'Missing Budgie-Signature header' );
		}
		$secrets = array_values( array_filter( (array) $secret, 'strlen' ) );
		if ( empty( $secrets ) ) {
			throw new Exception( 'No webhook secret configured' );
		}
		$t          = null;
		$signatures = array();
		foreach ( explode( ',', $header ) as $part ) {
			$kv = explode( '=', $part, 2 );
			if ( 2 !== count( $kv ) ) {
				continue;
			}
			$key   = trim( $kv[0] );
			$value = trim( $kv[1] );
			if ( 't' === $key ) {
				$t = $value;
			} elseif ( 'v1' === $key && '' !== $value ) {
				$signatures[] = strtolower( $value );
			}
		}
		if ( null === $t || ! ctype_digit( $t ) || empty( $signatures ) ) {
			throw new Exception( 'Malformed Budgie-Signature header' );
		}
		$t = (int) $t;
		if ( abs( ( null === $now ? time() : $now ) - $t ) > $tolerance ) {
			throw new Exception( 'Webhook timestamp outside the tolerance' );
		}
		$matched = false;
		foreach ( $secrets as $key ) {
			$expected = hash_hmac( 'sha256', $t . '.' . $raw_body, $key );
			foreach ( $signatures as $v1 ) {
				$matched = hash_equals( $expected, $v1 ) || $matched;
			}
		}
		if ( ! $matched ) {
			throw new Exception( 'Webhook signature does not match' );
		}
		$event = json_decode( $raw_body, true );
		if ( ! is_array( $event ) ) {
			throw new Exception( 'Webhook body is not JSON' );
		}
		return $event;
	}

	private function request( $method, $path, $body = null, $idempotency_key = null, $auth = true ) {
		$headers = array(
			'Accept'     => 'application/json',
			'User-Agent' => 'budgiepay-woocommerce/' . BUDGIEPAY_VERSION,
		);
		if ( $auth ) {
			$headers['Authorization'] = 'Bearer ' . $this->api_key;
		}
		if ( null !== $body ) {
			$headers['Content-Type'] = 'application/json';
		}
		if ( $idempotency_key ) {
			$headers['Idempotency-Key'] = $idempotency_key;
		}
		$response = wp_remote_request(
			self::API_BASE . $path,
			array(
				'method'  => $method,
				'headers' => $headers,
				'body'    => null === $body ? null : wp_json_encode( $body ),
				'timeout' => 30,
			)
		);
		if ( is_wp_error( $response ) ) {
			throw new BudgiePay_Api_Exception( $response->get_error_message(), 0, 'network_error' );
		}
		$status = (int) wp_remote_retrieve_response_code( $response );
		$json   = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( $status < 200 || $status >= 300 ) {
			$err = is_array( $json ) && isset( $json['error'] ) ? $json['error'] : array();
			throw new BudgiePay_Api_Exception(
				isset( $err['message'] ) ? $err['message'] : 'HTTP ' . $status,
				$status,
				isset( $err['code'] ) ? $err['code'] : 'http_error'
			);
		}
		return $json;
	}
}
