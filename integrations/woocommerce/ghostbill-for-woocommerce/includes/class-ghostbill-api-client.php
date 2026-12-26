<?php
/**
 * GhostBill HTTP API Client for WooCommerce.
 *
 * Designed to work both inside WordPress (via wp_remote_request with redirect
 * forwarding disabled) and standalone under CLI unit tests via an injected
 * callable transport.
 *
 * @package GhostBill_WooCommerce
 */

defined( 'ABSPATH' ) || exit;

class GhostBill_API_Exception extends RuntimeException {
	/**
	 * Optional HTTP status code returned by GhostBill.
	 *
	 * @var int
	 */
	private int $http_status;

	public function __construct( string $message, int $http_status = 0, ?Throwable $previous = null ) {
		parent::__construct( $message, $http_status, $previous );
		$this->http_status = $http_status;
	}

	public function get_http_status(): int {
		return $this->http_status;
	}
}

class GhostBill_API_Client {
	public const MIN_EXPIRES_IN = 600;
	public const MAX_EXPIRES_IN = 86400;
	public const MIN_XMR_DUST   = 0.0001;

	private string $api_base_url;
	private string $api_key;
	private int $timeout;

	/**
	 * Optional transport callback for isolated unit testing.
	 * Signature: fn(string $method, string $url, array $headers, ?string $body, int $timeout): array{status: int, body: string}
	 *
	 * @var callable|null
	 */
	private $http_transport;

	public function __construct(
		string $api_base_url,
		string $api_key,
		int $timeout = 15,
		?callable $http_transport = null
	) {
		$this->api_base_url   = self::validate_base_url( $api_base_url );
		$this->api_key        = trim( $api_key );
		$this->timeout        = max( 3, min( 60, $timeout ) );
		$this->http_transport = $http_transport;
	}

	/**
	 * Validate an HTTP or HTTPS base URL and strip any trailing slash.
	 */
	public static function validate_base_url( string $url ): string {
		$trimmed = rtrim( trim( $url ), '/' );
		if ( '' === $trimmed ) {
			throw new GhostBill_API_Exception( 'GhostBill base URL cannot be empty.' );
		}

		$parts = wp_parse_url( $trimmed );
		if ( false === $parts || empty( $parts['scheme'] ) || empty( $parts['host'] ) ) {
			throw new GhostBill_API_Exception( 'Invalid GhostBill base URL format.' );
		}

		$scheme = strtolower( (string) $parts['scheme'] );
		if ( 'http' !== $scheme && 'https' !== $scheme ) {
			throw new GhostBill_API_Exception( 'GhostBill base URL must use http or https scheme.' );
		}

		return $trimmed;
	}

	/**
	 * Validate path identifiers to block traversal, CRLF, or query injection.
	 */
	public static function safe_path_segment( string $value ): string {
		$trimmed = trim( $value );
		if ( ! preg_match( '/^[A-Za-z0-9_-]{1,128}$/', $trimmed ) ) {
			throw new GhostBill_API_Exception( 'Invalid GhostBill resource identifier.' );
		}
		return $trimmed;
	}

	/**
	 * Build a validated browser-facing checkout URL ({public_base_url}/pay/{invoice_id}).
	 */
	public static function build_public_checkout_url( string $public_base_url, string $invoice_id ): string {
		$base = self::validate_base_url( $public_base_url );
		$id   = self::safe_path_segment( $invoice_id );
		return $base . '/pay/' . rawurlencode( $id );
	}

	/**
	 * Fetch cached XMR/USD and XMR/EUR prices from GhostBill.
	 *
	 * @return array<string, mixed>
	 */
	public function get_price(): array {
		return $this->request_json( 'GET', '/v1/price', null, false );
	}

	/**
	 * Convert a store order total (XMR, USD, or EUR) to a canonical decimal XMR string.
	 * Fails closed if the GhostBill price feed is stale, missing, or non-positive, or if
	 * the resulting XMR amount is below the 0.0001 XMR dust floor.
	 *
	 * @param string                    $amount     Positive decimal order total.
	 * @param string                    $currency   WooCommerce store currency code.
	 * @param array<string, mixed>|null $price_data Optional pre-fetched /v1/price payload.
	 */
	public static function convert_amount_to_xmr(
		string $amount,
		string $currency,
		?array $price_data = null
	): string {
		$clean_amount = trim( $amount );
		if ( ! preg_match( '/^\d+(?:\.\d{1,12})?$/', $clean_amount ) ) {
			throw new GhostBill_API_Exception( 'Invalid numeric order amount.' );
		}

		$amount_float = (float) $clean_amount;
		if ( $amount_float <= 0.0 ) {
			throw new GhostBill_API_Exception( 'Order total must be greater than zero.' );
		}

		$code = strtoupper( trim( $currency ) );
		if ( 'XMR' === $code ) {
			$normalized = self::trim_decimal_string( $clean_amount );
			if ( (float) $normalized < self::MIN_XMR_DUST ) {
				throw new GhostBill_API_Exception( 'Order amount is below GhostBill minimum (0.0001 XMR).' );
			}
			return $normalized;
		}

		if ( 'USD' !== $code && 'EUR' !== $code ) {
			throw new GhostBill_API_Exception( 'Unsupported store currency for GhostBill (supported: XMR, USD, EUR).' );
		}

		if ( null === $price_data ) {
			throw new GhostBill_API_Exception( 'Missing GhostBill price feed data.' );
		}

		if ( ! empty( $price_data['stale'] ) ) {
			throw new GhostBill_API_Exception( 'GhostBill XMR price feed is stale; checkout paused for rate safety.' );
		}

		$key = strtolower( $code );
		if ( ! isset( $price_data[ $key ] ) || ! is_numeric( $price_data[ $key ] ) ) {
			throw new GhostBill_API_Exception( 'GhostBill XMR price feed does not contain a rate for ' . esc_html( $code ) . '.' );
		}

		$rate_str   = trim( (string) $price_data[ $key ] );
		$rate_float = (float) $rate_str;
		if ( $rate_float <= 0.0 ) {
			throw new GhostBill_API_Exception( 'GhostBill XMR price rate must be positive.' );
		}

		if ( function_exists( 'bcdiv' ) && preg_match( '/^\d+(?:\.\d+)?$/', $rate_str ) ) {
			$raw_xmr = bcdiv( $clean_amount, $rate_str, 8 );
		} else {
			$raw_xmr = sprintf( '%.8F', $amount_float / $rate_float );
		}

		$xmr = self::trim_decimal_string( $raw_xmr );
		if ( (float) $xmr < self::MIN_XMR_DUST ) {
			throw new GhostBill_API_Exception( 'Converted XMR amount is below GhostBill minimum (0.0001 XMR).' );
		}

		return $xmr;
	}

	/**
	 * Create a GhostBill invoice with a fresh Monero subaddress.
	 *
	 * @param array<string, mixed> $metadata
	 * @return array<string, mixed>
	 */
	public function create_invoice(
		string $amount_xmr,
		string $description,
		int $expires_in = 3600,
		array $metadata = array()
	): array {
		if ( '' === $this->api_key ) {
			throw new GhostBill_API_Exception( 'GhostBill API key is not configured.' );
		}

		$bounded_expiry = max( self::MIN_EXPIRES_IN, min( self::MAX_EXPIRES_IN, $expires_in ) );
		$safe_desc      = substr( trim( $description ), 0, 1024 );

		$payload = array(
			'amount_xmr'  => $amount_xmr,
			'description' => $safe_desc,
			'expires_in'  => $bounded_expiry,
			'metadata'    => $metadata,
		);

		$result = $this->request_json( 'POST', '/v1/invoices', $payload, true );
		if ( empty( $result['id'] ) || empty( $result['address'] ) ) {
			throw new GhostBill_API_Exception( 'GhostBill API returned an incomplete invoice response.' );
		}

		self::safe_path_segment( (string) $result['id'] );
		return $result;
	}

	/**
	 * Retrieve an existing invoice by ID.
	 *
	 * @return array<string, mixed>
	 */
	public function get_invoice( string $invoice_id ): array {
		if ( '' === $this->api_key ) {
			throw new GhostBill_API_Exception( 'GhostBill API key is not configured.' );
		}

		$safe_id = self::safe_path_segment( $invoice_id );
		return $this->request_json( 'GET', '/v1/invoices/' . rawurlencode( $safe_id ), null, true );
	}

	/**
	 * Execute a JSON API request without following HTTP redirects.
	 *
	 * @param array<string, mixed>|null $payload
	 * @return array<string, mixed>
	 */
	private function request_json( string $method, string $path, ?array $payload, bool $auth ): array {
		$url     = $this->api_base_url . $path;
		$headers = array(
			'Accept'     => 'application/json',
			'User-Agent' => 'GhostBill-WooCommerce/' . ( defined( 'GHOSTBILL_WC_VERSION' ) ? GHOSTBILL_WC_VERSION : '0.1.0' ),
		);

		if ( $auth ) {
			$headers['Authorization'] = 'Bearer ' . $this->api_key;
		}

		$body = null;
		if ( null !== $payload ) {
			$encoded = json_encode( $payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
			if ( false === $encoded ) {
				throw new GhostBill_API_Exception( 'Failed to encode GhostBill request payload.' );
			}
			$body                    = $encoded;
			$headers['Content-Type'] = 'application/json';
		}

		$response = $this->dispatch_http( $method, $url, $headers, $body );
		$status   = (int) ( $response['status'] ?? 0 );
		$raw_body = (string) ( $response['body'] ?? '' );

		if ( $status >= 300 && $status < 400 ) {
			throw new GhostBill_API_Exception(
				'GhostBill API returned an unexpected HTTP redirect; redirects are disabled to protect credentials.',
				absint( $status )
			);
		}

		if ( $status < 200 || $status >= 300 ) {
			$detail  = '';
			$decoded = json_decode( $raw_body, true );
			if ( is_array( $decoded ) && isset( $decoded['detail'] ) && is_string( $decoded['detail'] ) ) {
				$detail = ': ' . substr( trim( $decoded['detail'] ), 0, 200 );
			}
			throw new GhostBill_API_Exception(
				'GhostBill API request failed with HTTP ' . absint( $status ) . esc_html( $detail ),
				absint( $status )
			);
		}

		$decoded = json_decode( $raw_body, true );
		if ( ! is_array( $decoded ) ) {
			throw new GhostBill_API_Exception( 'GhostBill API returned invalid JSON.', absint( $status ) );
		}

		return $decoded;
	}

	/**
	 * Dispatch HTTP call via injected transport or WordPress wp_remote_request.
	 *
	 * @param array<string, string> $headers
	 * @return array{status: int, body: string}
	 */
	private function dispatch_http( string $method, string $url, array $headers, ?string $body ): array {
		if ( null !== $this->http_transport ) {
			$result = ( $this->http_transport )( $method, $url, $headers, $body, $this->timeout );
			if ( ! is_array( $result ) || ! isset( $result['status'] ) ) {
				throw new GhostBill_API_Exception( 'HTTP transport returned an invalid response.' );
			}
			return array(
				'status' => (int) $result['status'],
				'body'   => (string) ( $result['body'] ?? '' ),
			);
		}

		if ( ! function_exists( 'wp_remote_request' ) ) {
			throw new GhostBill_API_Exception( 'WordPress HTTP API (wp_remote_request) is not available.' );
		}

		$args = array(
			'method'      => $method,
			'timeout'     => $this->timeout,
			'redirection' => 0,
			'headers'     => $headers,
		);
		if ( null !== $body ) {
			$args['body'] = $body;
		}

		$response = wp_remote_request( $url, $args );
		if ( function_exists( 'is_wp_error' ) && is_wp_error( $response ) ) {
			throw new GhostBill_API_Exception(
				'GhostBill network error: ' . esc_html( $response->get_error_message() )
			);
		}

		return array(
			'status' => (int) wp_remote_retrieve_response_code( $response ),
			'body'   => (string) wp_remote_retrieve_body( $response ),
		);
	}

	private static function trim_decimal_string( string $decimal ): string {
		if ( false !== strpos( $decimal, '.' ) ) {
			$decimal = rtrim( $decimal, '0' );
			$decimal = rtrim( $decimal, '.' );
		}
		return '' === $decimal ? '0' : $decimal;
	}
}
