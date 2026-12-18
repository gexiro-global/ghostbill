<?php
/**
 * Zero-dependency GhostBill REST API client for WHMCS.
 *
 * Uses PHP cURL with redirect forwarding disabled (CURLOPT_FOLLOWLOCATION = false)
 * so Authorization: Bearer credentials are never forwarded on HTTP 3xx responses.
 *
 * @package GhostBill\Whmcs
 */

namespace GhostBill\Whmcs;

class Client {
	public const MIN_EXPIRES_IN = 600;
	public const MAX_EXPIRES_IN = 86400;
	public const MIN_XMR_DUST   = 0.0001;
	public const VERSION        = '0.1.0';

	private string $apiBaseUrl;
	private string $apiKey;
	private int $timeout;

	/**
	 * Optional transport callback for deterministic testing.
	 * Signature: fn(string $method, string $url, array $headers, ?string $body, int $timeout): array{status: int, body: string}
	 *
	 * @var callable|null
	 */
	private $httpTransport;

	public function __construct(
		string $apiBaseUrl,
		string $apiKey,
		int $timeout = 15,
		?callable $httpTransport = null
	) {
		$this->apiBaseUrl    = self::validateBaseUrl( $apiBaseUrl );
		$this->apiKey        = trim( $apiKey );
		$this->timeout       = max( 3, min( 60, $timeout ) );
		$this->httpTransport = $httpTransport;
	}

	public static function validateBaseUrl( string $url ): string {
		$trimmed = rtrim( trim( $url ), '/' );
		if ( '' === $trimmed ) {
			throw new ApiException( 'GhostBill base URL cannot be empty.' );
		}

		$parts = parse_url( $trimmed );
		if ( false === $parts || empty( $parts['scheme'] ) || empty( $parts['host'] ) ) {
			throw new ApiException( 'Invalid GhostBill base URL format.' );
		}

		$scheme = strtolower( (string) $parts['scheme'] );
		if ( 'http' !== $scheme && 'https' !== $scheme ) {
			throw new ApiException( 'GhostBill base URL must use http or https scheme.' );
		}

		return $trimmed;
	}

	public static function safePathSegment( string $value ): string {
		$trimmed = trim( $value );
		if ( ! preg_match( '/^[A-Za-z0-9_-]{1,128}$/', $trimmed ) ) {
			throw new ApiException( 'Invalid GhostBill resource identifier.' );
		}
		return $trimmed;
	}

	public static function buildPublicCheckoutUrl( string $publicBaseUrl, string $invoiceId ): string {
		$base = self::validateBaseUrl( $publicBaseUrl );
		$id   = self::safePathSegment( $invoiceId );
		return str_replace( array( "\r", "\n" ), '', $base . '/pay/' . rawurlencode( $id ) );
	}

	/**
	 * Fetch cached XMR/USD and XMR/EUR price data from GET /v1/price.
	 *
	 * @return array<string, mixed>
	 */
	public function getPrice(): array {
		return $this->requestJson( 'GET', '/v1/price', null, false );
	}

	/**
	 * Convert a WHMCS invoice amount (XMR, USD, or EUR) to a canonical XMR decimal string.
	 * Fails closed when price feed is missing, stale, non-positive, or sub-dust.
	 *
	 * @param array<string, mixed>|null $priceData
	 */
	public static function convertAmountToXmr(
		string $amount,
		string $currency,
		?array $priceData = null
	): string {
		$cleanAmount = trim( $amount );
		if ( ! preg_match( '/^\d+(?:\.\d{1,12})?$/', $cleanAmount ) ) {
			throw new ApiException( 'Invalid numeric invoice amount.' );
		}

		$amountFloat = (float) $cleanAmount;
		if ( $amountFloat <= 0.0 ) {
			throw new ApiException( 'Invoice amount must be greater than zero.' );
		}

		$code = strtoupper( trim( $currency ) );
		if ( 'XMR' === $code ) {
			$normalized = self::trimDecimalString( $cleanAmount );
			if ( (float) $normalized < self::MIN_XMR_DUST ) {
				throw new ApiException( 'Invoice amount is below GhostBill minimum (0.0001 XMR).' );
			}
			return $normalized;
		}

		if ( 'USD' !== $code && 'EUR' !== $code ) {
			throw new ApiException( 'Unsupported invoice currency for GhostBill (supported: XMR, USD, EUR).' );
		}

		if ( null === $priceData ) {
			throw new ApiException( 'Missing GhostBill price feed data.' );
		}

		if ( ! empty( $priceData['stale'] ) ) {
			throw new ApiException( 'GhostBill XMR price feed is stale; checkout paused for rate safety.' );
		}

		$key = strtolower( $code );
		if ( ! isset( $priceData[ $key ] ) || ! is_numeric( $priceData[ $key ] ) ) {
			throw new ApiException( 'GhostBill price feed does not contain a rate for ' . $code . '.' );
		}

		$rateStr   = trim( (string) $priceData[ $key ] );
		$rateFloat = (float) $rateStr;
		if ( $rateFloat <= 0.0 ) {
			throw new ApiException( 'GhostBill XMR rate must be positive.' );
		}

		if ( function_exists( 'bcdiv' ) && preg_match( '/^\d+(?:\.\d+)?$/', $rateStr ) ) {
			$rawXmr = bcdiv( $cleanAmount, $rateStr, 8 );
		} else {
			$rawXmr = sprintf( '%.8F', $amountFloat / $rateFloat );
		}

		$xmr = self::trimDecimalString( $rawXmr );
		if ( (float) $xmr < self::MIN_XMR_DUST ) {
			throw new ApiException( 'Converted XMR amount is below GhostBill minimum (0.0001 XMR).' );
		}

		return $xmr;
	}

	/**
	 * Create a non-custodial GhostBill invoice with a dedicated Monero subaddress.
	 *
	 * @param array<string, mixed> $metadata
	 * @return array<string, mixed>
	 */
	public function createInvoice(
		string $amountXmr,
		string $description,
		int $expiresIn = 3600,
		array $metadata = array()
	): array {
		if ( '' === $this->apiKey ) {
			throw new ApiException( 'GhostBill API key is not configured.' );
		}

		$boundedExpiry = max( self::MIN_EXPIRES_IN, min( self::MAX_EXPIRES_IN, $expiresIn ) );
		$safeDesc      = substr( trim( $description ), 0, 1024 );

		$payload = array(
			'amount_xmr'  => $amountXmr,
			'description' => $safeDesc,
			'expires_in'  => $boundedExpiry,
			'metadata'    => $metadata,
		);

		$result = $this->requestJson( 'POST', '/v1/invoices', $payload, true );
		if ( empty( $result['id'] ) || empty( $result['address'] ) ) {
			throw new ApiException( 'GhostBill API returned an incomplete invoice response.' );
		}

		self::safePathSegment( (string) $result['id'] );
		return $result;
	}

	/**
	 * Fetch authoritative invoice details by ID.
	 *
	 * @return array<string, mixed>
	 */
	public function getInvoice( string $invoiceId ): array {
		if ( '' === $this->apiKey ) {
			throw new ApiException( 'GhostBill API key is not configured.' );
		}

		$safeId = self::safePathSegment( $invoiceId );
		return $this->requestJson( 'GET', '/v1/invoices/' . rawurlencode( $safeId ), null, true );
	}

	/**
	 * @param array<string, mixed>|null $payload
	 * @return array<string, mixed>
	 */
	private function requestJson( string $method, string $path, ?array $payload, bool $auth ): array {
		$url     = $this->apiBaseUrl . $path;
		$headers = array(
			'Accept'     => 'application/json',
			'User-Agent' => 'GhostBill-WHMCS/' . self::VERSION,
		);

		if ( $auth ) {
			$headers['Authorization'] = 'Bearer ' . $this->apiKey;
		}

		$body = null;
		if ( null !== $payload ) {
			$encoded = json_encode( $payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
			if ( false === $encoded ) {
				throw new ApiException( 'Failed to encode GhostBill JSON request body.' );
			}
			$body                    = $encoded;
			$headers['Content-Type'] = 'application/json';
		}

		$response = $this->dispatchHttp( $method, $url, $headers, $body );
		$status   = (int) ( $response['status'] ?? 0 );
		$rawBody  = (string) ( $response['body'] ?? '' );

		if ( $status >= 300 && $status < 400 ) {
			throw new ApiException(
				'GhostBill API returned an unexpected redirect; redirects are disabled to protect credentials.',
				$status
			);
		}

		if ( $status < 200 || $status >= 300 ) {
			$detail  = '';
			$decoded = json_decode( $rawBody, true );
			if ( is_array( $decoded ) && isset( $decoded['detail'] ) && is_string( $decoded['detail'] ) ) {
				$detail = ': ' . substr( trim( $decoded['detail'] ), 0, 200 );
			}
			throw new ApiException(
				'GhostBill API request failed with HTTP ' . $status . $detail,
				$status
			);
		}

		$decoded = json_decode( $rawBody, true );
		if ( ! is_array( $decoded ) ) {
			throw new ApiException( 'GhostBill API returned invalid JSON.', $status );
		}

		return $decoded;
	}

	/**
	 * @param array<string, string> $headers
	 * @return array{status: int, body: string}
	 */
	private function dispatchHttp( string $method, string $url, array $headers, ?string $body ): array {
		if ( null !== $this->httpTransport ) {
			$res = ( $this->httpTransport )( $method, $url, $headers, $body, $this->timeout );
			if ( ! is_array( $res ) || ! isset( $res['status'] ) ) {
				throw new ApiException( 'HTTP transport returned an invalid response.' );
			}
			return array(
				'status' => (int) $res['status'],
				'body'   => (string) ( $res['body'] ?? '' ),
			);
		}

		if ( ! function_exists( 'curl_init' ) ) {
			throw new ApiException( 'PHP cURL extension is required for GhostBill API calls.' );
		}

		$ch = curl_init();
		if ( false === $ch ) {
			throw new ApiException( 'Failed to initialize cURL handle.' );
		}

		$headerLines = array();
		foreach ( $headers as $k => $v ) {
			$headerLines[] = $k . ': ' . $v;
		}

		curl_setopt_array(
			$ch,
			array(
				CURLOPT_URL            => $url,
				CURLOPT_CUSTOMREQUEST  => $method,
				CURLOPT_HTTPHEADER     => $headerLines,
				CURLOPT_RETURNTRANSFER => true,
				CURLOPT_FOLLOWLOCATION => false,
				CURLOPT_MAXREDIRS      => 0,
				CURLOPT_CONNECTTIMEOUT => min( 10, $this->timeout ),
				CURLOPT_TIMEOUT        => $this->timeout,
				CURLOPT_SSL_VERIFYPEER => true,
				CURLOPT_SSL_VERIFYHOST => 2,
			)
		);

		if ( null !== $body ) {
			curl_setopt( $ch, CURLOPT_POSTFIELDS, $body );
		}

		$respBody = curl_exec( $ch );
		if ( false === $respBody ) {
			$err = curl_error( $ch );
			curl_close( $ch );
			throw new ApiException( 'GhostBill network error: ' . $err );
		}

		$httpCode = (int) curl_getinfo( $ch, CURLINFO_HTTP_CODE );
		curl_close( $ch );

		return array(
			'status' => $httpCode,
			'body'   => (string) $respBody,
		);
	}

	private static function trimDecimalString( string $decimal ): string {
		if ( false !== strpos( $decimal, '.' ) ) {
			$decimal = rtrim( $decimal, '0' );
			$decimal = rtrim( $decimal, '.' );
		}
		return '' === $decimal ? '0' : $decimal;
	}
}
