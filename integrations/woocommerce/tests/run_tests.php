<?php
/**
 * Zero-dependency PHP CLI test suite for GhostBill WooCommerce plugin components.
 *
 * Covers:
 * - Webhook HMAC-SHA256 v2/v1 signature verification & replay protection
 * - API client URL/path-segment sanitization & redirect blocking
 * - XMR/USD/EUR amount conversion, rounding, stale-feed rejection & dust floor
 * - Order state machine transitions, idempotency, expiration & reorg handling
 */

declare(strict_types=1);

define( 'ABSPATH', __DIR__ . '/../ghostbill-for-woocommerce/' );
define( 'GHOSTBILL_WC_VERSION', '0.1.0' );

if ( ! class_exists( 'WC_Payment_Gateway' ) ) {
	class WC_Payment_Gateway {}
}
if ( ! class_exists( 'WP_Error' ) ) {
	class WP_Error {
		public string $code;
		public string $message;
		/** @var array<string, mixed> */
		public array $data;
		/** @param array<string, mixed> $data */
		public function __construct( string $code = '', string $message = '', array $data = array() ) {
			$this->code    = $code;
			$this->message = $message;
			$this->data    = $data;
		}
		public function get_error_code(): string {
			return $this->code;
		}
		/** @return array<string, mixed> */
		public function get_error_data(): array {
			return $this->data;
		}
	}
}
if ( ! class_exists( 'WP_REST_Request' ) ) {
	class WP_REST_Request {
		private string $body;
		/** @var array<string, mixed> */
		private array $headers;
		/** @param array<string, mixed> $headers */
		public function __construct( string $body = '', array $headers = array() ) {
			$this->body    = $body;
			$this->headers = $headers;
		}
		public function get_body(): string {
			return $this->body;
		}
		/** @return array<string, mixed> */
		public function get_headers(): array {
			return $this->headers;
		}
	}
}
$gb_test_options = array();
if ( ! function_exists( 'get_option' ) ) {
	/** @param mixed $default */
	function get_option( string $option, $default = false ) {
		global $gb_test_options;
		return $gb_test_options[ $option ] ?? $default;
	}
}
$gb_registered_routes = array();
if ( ! function_exists( 'register_rest_route' ) ) {
	/** @param array<string, mixed> $args */
	function register_rest_route( string $namespace, string $route, array $args ): void {
		global $gb_registered_routes;
		$gb_registered_routes[] = array(
			'namespace' => $namespace,
			'route'     => $route,
			'args'      => $args,
		);
	}
}
if ( ! function_exists( 'wp_parse_url' ) ) {
	function wp_parse_url( string $url, int $component = -1 ) {
		return parse_url( $url, $component );
	}
}
if ( ! function_exists( 'esc_html' ) ) {
	function esc_html( string $text ): string {
		return htmlspecialchars( $text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8' );
	}
}
if ( ! function_exists( 'absint' ) ) {
	/** @param mixed $maybeint */
	function absint( $maybeint ): int {
		return abs( (int) $maybeint );
	}
}

require_once ABSPATH . 'includes/class-ghostbill-api-client.php';
require_once ABSPATH . 'includes/class-ghostbill-webhook-verifier.php';
require_once ABSPATH . 'includes/class-ghostbill-webhook-handler.php';
require_once ABSPATH . 'includes/class-wc-gateway-ghostbill.php';

final class MockOrder {
	private int $id;
	private string $status = 'pending';
	private bool $paid = false;
	private ?string $transaction_id = null;
	private string $total = '50.00';
	private string $currency = 'USD';

	/** @var array<string, mixed> */
	private array $meta = array();

	/** @var array<int, string> */
	public array $notes = array();

	public function __construct( int $id = 101, string $total = '50.00', string $currency = 'USD' ) {
		$this->id       = $id;
		$this->total    = $total;
		$this->currency = $currency;
	}

	public function get_total(): string {
		return $this->total;
	}

	public function get_currency(): string {
		return $this->currency;
	}

	public function set_total_and_currency( string $total, string $currency ): void {
		$this->total    = $total;
		$this->currency = $currency;
	}

	public function get_id(): int {
		return $this->id;
	}

	public function get_status(): string {
		return $this->status;
	}

	public function is_paid(): bool {
		return $this->paid;
	}

	public function get_transaction_id(): ?string {
		return $this->transaction_id;
	}

	/** @return mixed */
	public function get_meta( string $key ) {
		return $this->meta[ $key ] ?? '';
	}

	/** @param mixed $value */
	public function update_meta_data( string $key, $value ): void {
		$this->meta[ $key ] = $value;
	}

	public function add_order_note( string $note ): void {
		$this->notes[] = $note;
	}

	public function payment_complete( string $transaction_id = '' ): void {
		$this->paid           = true;
		$this->transaction_id = $transaction_id;
		$this->status         = 'processing';
	}

	public function update_status( string $new_status, string $note = '' ): void {
		$this->status = $new_status;
		if ( '' !== $note ) {
			$this->notes[] = $note;
		}
	}

	public function save(): void {}
}

$passed = 0;
$failed = 0;

function gb_assert( bool $condition, string $label ): void {
	global $passed, $failed;
	if ( $condition ) {
		$passed++;
		echo "PASS: {$label}\n";
	} else {
		$failed++;
		fwrite( STDERR, "FAIL: {$label}\n" );
	}
}

function gb_assert_throws( string $exception_class, callable $fn, string $label ): void {
	try {
		$fn();
		gb_assert( false, "{$label} (expected {$exception_class})" );
	} catch ( Throwable $e ) {
		gb_assert( $e instanceof $exception_class, "{$label} (caught " . get_class( $e ) . ')' );
	}
}

// --- 1. Webhook verifier tests ---
$secret      = 'whsec_test_secret_material';
$now         = 1797600000;
$timestamp   = gmdate( 'c', $now - 20 );
$delivery_id = '11111111-2222-4333-8444-555555555555';
$raw_payload = '{"event":"invoice.paid","invoice":{"id":"inv_abc123","status":"paid"}}';
$sig_v2      = hash_hmac( 'sha256', "{$timestamp}.{$delivery_id}.{$raw_payload}", $secret );

$verified = GhostBill_Webhook_Verifier::verify(
	$raw_payload,
	array(
		'X-GhostBill-Signature'         => strtoupper( $sig_v2 ),
		'X-GhostBill-Signature-Version' => 'v2',
		'X-GhostBill-Timestamp'         => $timestamp,
		'X-GhostBill-Delivery-Id'       => $delivery_id,
		'X-GhostBill-Event-Type'        => 'invoice.paid',
	),
	$secret,
	300,
	false,
	$now
);
gb_assert( 'invoice.paid' === $verified['event'] && 'v2' === $verified['version'], 'v2 HMAC verification passes (case-insensitive hex)' );

// WordPress REST header shape (lowercase underscores + single-element array values).
$wp_verified = GhostBill_Webhook_Verifier::verify(
	$raw_payload,
	array(
		'x_ghostbill_signature'         => array( $sig_v2 ),
		'x_ghostbill_signature_version' => array( 'v2' ),
		'x_ghostbill_timestamp'         => array( $timestamp ),
		'x_ghostbill_delivery_id'       => array( $delivery_id ),
		'x_ghostbill_event_type'        => array( 'invoice.paid' ),
	),
	$secret,
	300,
	false,
	$now
);
gb_assert( $delivery_id === $wp_verified['delivery_id'], 'WP_REST_Request header normalization works' );

// Tampered body rejection.
gb_assert_throws(
	GhostBill_Webhook_Exception::class,
	static function () use ( $sig_v2, $timestamp, $delivery_id, $secret, $now ) {
		GhostBill_Webhook_Verifier::verify(
			'{"event":"invoice.paid","invoice":{"id":"inv_evil"}}',
			array(
				'X-GhostBill-Signature'         => $sig_v2,
				'X-GhostBill-Signature-Version' => 'v2',
				'X-GhostBill-Timestamp'         => $timestamp,
				'X-GhostBill-Delivery-Id'       => $delivery_id,
			),
			$secret,
			300,
			false,
			$now
		);
	},
	'Tampered payload fails v2 HMAC verification'
);

// Replay window expired rejection.
gb_assert_throws(
	GhostBill_Webhook_Exception::class,
	static function () use ( $raw_payload, $delivery_id, $secret, $now ) {
		$stale_ts  = gmdate( 'c', $now - 600 );
		$stale_sig = hash_hmac( 'sha256', "{$stale_ts}.{$delivery_id}.{$raw_payload}", $secret );
		GhostBill_Webhook_Verifier::verify(
			$raw_payload,
			array(
				'X-GhostBill-Signature'         => $stale_sig,
				'X-GhostBill-Signature-Version' => 'v2',
				'X-GhostBill-Timestamp'         => $stale_ts,
				'X-GhostBill-Delivery-Id'       => $delivery_id,
			),
			$secret,
			300,
			false,
			$now
		);
	},
	'Stale timestamp rejected by replay window'
);

// Future timestamp beyond tolerance rejected.
gb_assert_throws(
	GhostBill_Webhook_Exception::class,
	static function () use ( $raw_payload, $delivery_id, $secret, $now ) {
		$future_ts  = gmdate( 'c', $now + 900 );
		$future_sig = hash_hmac( 'sha256', "{$future_ts}.{$delivery_id}.{$raw_payload}", $secret );
		GhostBill_Webhook_Verifier::verify(
			$raw_payload,
			array(
				'X-GhostBill-Signature'         => $future_sig,
				'X-GhostBill-Signature-Version' => 'v2',
				'X-GhostBill-Timestamp'         => $future_ts,
				'X-GhostBill-Delivery-Id'       => $delivery_id,
			),
			$secret,
			300,
			false,
			$now
		);
	},
	'Future clock skew beyond tolerance rejected'
);

// Missing v2 headers rejected.
gb_assert_throws(
	GhostBill_Webhook_Exception::class,
	static function () use ( $raw_payload, $sig_v2, $secret, $now ) {
		GhostBill_Webhook_Verifier::verify(
			$raw_payload,
			array( 'X-GhostBill-Signature' => $sig_v2 ),
			$secret,
			300,
			false,
			$now
		);
	},
	'Missing timestamp/delivery_id rejected in v2 mode'
);

// Legacy v1 opt-in behavior.
$sig_v1 = hash_hmac( 'sha256', $raw_payload, $secret );
gb_assert_throws(
	GhostBill_Webhook_Exception::class,
	static function () use ( $raw_payload, $sig_v1, $secret, $now ) {
		GhostBill_Webhook_Verifier::verify(
			$raw_payload,
			array(
				'X-GhostBill-Signature'         => $sig_v1,
				'X-GhostBill-Signature-Version' => 'v1',
			),
			$secret,
			300,
			false,
			$now
		);
	},
	'Legacy v1 rejected when disabled'
);

$v1_ok = GhostBill_Webhook_Verifier::verify(
	$raw_payload,
	array(
		'X-GhostBill-Signature'         => $sig_v1,
		'X-GhostBill-Signature-Version' => 'v1',
	),
	$secret,
	300,
	true,
	$now
);
gb_assert( 'v1' === $v1_ok['version'] && 'invoice.paid' === $v1_ok['event'], 'Legacy v1 accepted only when explicitly enabled' );

// Header vs body event mismatch rejected.
gb_assert_throws(
	GhostBill_Webhook_Exception::class,
	static function () use ( $raw_payload, $sig_v2, $timestamp, $delivery_id, $secret, $now ) {
		GhostBill_Webhook_Verifier::verify(
			$raw_payload,
			array(
				'X-GhostBill-Signature'         => $sig_v2,
				'X-GhostBill-Signature-Version' => 'v2',
				'X-GhostBill-Timestamp'         => $timestamp,
				'X-GhostBill-Delivery-Id'       => $delivery_id,
				'X-GhostBill-Event-Type'        => 'payment.detected',
			),
			$secret,
			300,
			false,
			$now
		);
	},
	'Mismatched X-GhostBill-Event-Type header rejected'
);

// --- 2. API client, currency conversion & security tests ---
gb_assert( '0.25' === GhostBill_API_Client::convert_amount_to_xmr( '50.00', 'USD', array( 'usd' => 200.0, 'stale' => false ) ), 'USD to XMR conversion exact' );
gb_assert( '0.5' === GhostBill_API_Client::convert_amount_to_xmr( '100', 'EUR', array( 'eur' => 200.0, 'stale' => false ) ), 'EUR to XMR conversion exact' );
gb_assert( '1.25' === GhostBill_API_Client::convert_amount_to_xmr( '1.25000000', 'XMR', null ), 'Native XMR trimming works' );

gb_assert_throws(
	GhostBill_API_Exception::class,
	static function () {
		GhostBill_API_Client::convert_amount_to_xmr( '50.00', 'USD', array( 'usd' => 200.0, 'stale' => true ) );
	},
	'Stale price feed fails closed'
);

gb_assert_throws(
	GhostBill_API_Exception::class,
	static function () {
		GhostBill_API_Client::convert_amount_to_xmr( '50.00', 'GBP', array( 'usd' => 200.0, 'stale' => false ) );
	},
	'Unsupported currency fails cleanly'
);

gb_assert_throws(
	GhostBill_API_Exception::class,
	static function () {
		GhostBill_API_Client::convert_amount_to_xmr( '0.00001', 'XMR', null );
	},
	'Sub-dust XMR amount rejected'
);

gb_assert_throws(
	GhostBill_API_Exception::class,
	static function () {
		new GhostBill_API_Client( 'ftp://ghostbill.internal', 'gb_test_abc' );
	},
	'Non-HTTP URL scheme rejected'
);

gb_assert_throws(
	GhostBill_API_Exception::class,
	static function () {
		$c = new GhostBill_API_Client(
			'https://ghostbill.example',
			'gb_test_abc',
			10,
			static fn() => array( 'status' => 200, 'body' => '{}' )
		);
		$c->get_invoice( '../merchants/me' );
	},
	'Path traversal in invoice ID rejected'
);

$captured = array();
$mock_client = new GhostBill_API_Client(
	'https://ghostbill.example/',
	'gb_live_secret_token',
	12,
	static function ( string $method, string $url, array $headers, ?string $body ) use ( &$captured ) {
		$captured = compact( 'method', 'url', 'headers', 'body' );
		if ( '/v1/invoices' === parse_url( $url, PHP_URL_PATH ) ) {
			return array(
				'status' => 201,
				'body'   => '{"id":"inv-100","address":"8' . str_repeat( '1', 94 ) . '","amount_xmr":"0.25","amount_atomic":250000000000,"expires_at":"2026-12-19T00:00:00Z","status":"pending"}',
			);
		}
		return array( 'status' => 404, 'body' => '{}' );
	}
);
$created = $mock_client->create_invoice( '0.25', 'WooCommerce #101', 3600, array( 'order_id' => '101' ) );
gb_assert( 'inv-100' === $created['id'] && 'POST' === $captured['method'], 'create_invoice sends POST with parsed response' );
gb_assert( 'Bearer gb_live_secret_token' === ( $captured['headers']['Authorization'] ?? '' ), 'Authorization Bearer header included' );
gb_assert(
	'https://pay.example.org/pay/inv-100' === GhostBill_API_Client::build_public_checkout_url( 'https://pay.example.org/', 'inv-100' ),
	'Public checkout URL builder normalizes slash'
);

$redirect_client = new GhostBill_API_Client(
	'https://ghostbill.example',
	'gb_live_secret_token',
	10,
	static fn() => array( 'status' => 302, 'body' => '' )
);
gb_assert_throws(
	GhostBill_API_Exception::class,
	static function () use ( $redirect_client ) {
		$redirect_client->get_invoice( 'inv-100' );
	},
	'HTTP 3xx redirects are blocked explicitly'
);

// --- 3. Webhook handler order state machine tests ---
$order = new MockOrder( 501 );

// Mempool detected -> note only, remains pending & unpaid.
$res_det = GhostBill_Webhook_Handler::process_verified_event(
	$order,
	array(
		'event'       => 'payment.detected',
		'delivery_id' => 'deliv-1',
		'payload'     => array(
			'event'   => 'payment.detected',
			'invoice' => array( 'id' => 'inv-100' ),
			'payment' => array( 'tx_hash' => 'tx_abc123', 'confirmations' => 0 ),
		),
	)
);
gb_assert( 'processed' === $res_det['status'] && ! $order->is_paid() && 'pending' === $order->get_status(), 'payment.detected keeps order pending' );
gb_assert( 'tx_abc123' === $order->get_meta( '_ghostbill_tx_hash' ), 'payment.detected persists tx_hash' );

// Invoice paid -> payment_complete() & processing.
$res_paid = GhostBill_Webhook_Handler::process_verified_event(
	$order,
	array(
		'event'       => 'invoice.paid',
		'delivery_id' => 'deliv-2',
		'payload'     => array(
			'event'   => 'invoice.paid',
			'invoice' => array( 'id' => 'inv-100' ),
			'payment' => array( 'tx_hash' => 'tx_abc123', 'confirmations' => 10 ),
		),
	)
);
gb_assert( 'processed' === $res_paid['status'] && $order->is_paid() && 'processing' === $order->get_status(), 'invoice.paid marks order paid' );

// Duplicate delivery -> ignored with zero new notes.
$note_count_before = count( $order->notes );
$res_dup = GhostBill_Webhook_Handler::process_verified_event(
	$order,
	array(
		'event'       => 'invoice.paid',
		'delivery_id' => 'deliv-2',
		'payload'     => array(
			'event'   => 'invoice.paid',
			'invoice' => array( 'id' => 'inv-100' ),
		),
	)
);
gb_assert( 'duplicate' === $res_dup['status'] && count( $order->notes ) === $note_count_before, 'Duplicate delivery ID is idempotent' );

// Late invoice.expired on paid order must NOT cancel paid order.
$res_exp_paid = GhostBill_Webhook_Handler::process_verified_event(
	$order,
	array(
		'event'       => 'invoice.expired',
		'delivery_id' => 'deliv-3',
		'payload'     => array(
			'event'   => 'invoice.expired',
			'invoice' => array( 'id' => 'inv-100' ),
		),
	)
);
gb_assert( 'processing' === $order->get_status(), 'invoice.expired does not cancel an already-paid order' );

// Chain reorg -> places order on-hold with alert.
$res_reorg = GhostBill_Webhook_Handler::process_verified_event(
	$order,
	array(
		'event'       => 'invoice.reverted',
		'delivery_id' => 'deliv-4',
		'payload'     => array(
			'event'   => 'invoice.reverted',
			'invoice' => array( 'id' => 'inv-100' ),
		),
	)
);
gb_assert( 'on-hold' === $order->get_status() && str_contains( end( $order->notes ), 'REORG ALERT' ), 'invoice.reverted moves order to on-hold' );

// Pending order expiration -> cancelled.
$pending_order = new MockOrder( 502 );
GhostBill_Webhook_Handler::process_verified_event(
	$pending_order,
	array(
		'event'       => 'invoice.expired',
		'delivery_id' => 'deliv-5',
		'payload'     => array(
			'event'   => 'invoice.expired',
			'invoice' => array( 'id' => 'inv-200' ),
		),
	)
);
gb_assert( 'cancelled' === $pending_order->get_status(), 'invoice.expired cancels unpaid pending order' );

// Partial payment -> on-hold.
$partial_order = new MockOrder( 503 );
GhostBill_Webhook_Handler::process_verified_event(
	$partial_order,
	array(
		'event'       => 'invoice.partially_paid',
		'delivery_id' => 'deliv-6',
		'payload'     => array(
			'event'   => 'invoice.partially_paid',
			'invoice' => array( 'id' => 'inv-300' ),
		),
	)
);
gb_assert( 'on-hold' === $partial_order->get_status() && ! $partial_order->is_paid(), 'invoice.partially_paid sets order on-hold' );

// Overpaid -> paid + surplus note; orphaned -> on-hold reorg alert; Unix timestamp v2.
$over_order = new MockOrder( 504 );
GhostBill_Webhook_Handler::process_verified_event(
	$over_order,
	array(
		'event'       => 'invoice.overpaid',
		'delivery_id' => 'deliv-7',
		'payload'     => array(
			'event'   => 'invoice.overpaid',
			'invoice' => array( 'id' => 'inv-400' ),
			'payment' => array( 'tx_hash' => 'tx_over_1' ),
		),
	)
);
gb_assert( $over_order->is_paid() && str_contains( end( $over_order->notes ), 'overpaid' ), 'invoice.overpaid marks order paid with note' );

$orphan_order = new MockOrder( 505 );
$orphan_order->payment_complete( 'tx_orig' );
GhostBill_Webhook_Handler::process_verified_event(
	$orphan_order,
	array(
		'event'       => 'payment.orphaned',
		'delivery_id' => 'deliv-8',
		'payload'     => array(
			'event'   => 'payment.orphaned',
			'invoice' => array( 'id' => 'inv-500' ),
		),
	)
);
gb_assert( 'on-hold' === $orphan_order->get_status() && str_contains( end( $orphan_order->notes ), 'REORG ALERT' ), 'payment.orphaned halts paid order on-hold' );

$epoch_ts  = (string) ( $now - 5 );
$epoch_sig = hash_hmac( 'sha256', "{$epoch_ts}.{$delivery_id}.{$raw_payload}", $secret );
$epoch_ok  = GhostBill_Webhook_Verifier::verify(
	$raw_payload,
	array(
		'X-GhostBill-Signature'         => $epoch_sig,
		'X-GhostBill-Signature-Version' => 'v2',
		'X-GhostBill-Timestamp'         => $epoch_ts,
		'X-GhostBill-Delivery-Id'       => $delivery_id,
	),
	$secret,
	300,
	false,
	$now
);
gb_assert( 'v2' === $epoch_ok['version'], 'v2 accepts integer Unix epoch timestamps' );

// --- 4. M3 invoice reuse guard & authoritative paid verification tests ---
$reuse_order = new MockOrder( 601, '100.00', 'USD' );
$reuse_order->update_meta_data( '_ghostbill_invoice_id', 'inv-601' );
$reuse_order->update_meta_data( '_ghostbill_expires_at', gmdate( 'c', $now + 600 ) );
$reuse_order->update_meta_data( '_ghostbill_order_total', '100.00' );
$reuse_order->update_meta_data( '_ghostbill_order_currency', 'USD' );
gb_assert( WC_Gateway_GhostBill::can_reuse_existing_invoice( $reuse_order, $now ), 'Unchanged total/currency reuses active invoice' );

$reuse_order->set_total_and_currency( '125.00', 'USD' );
gb_assert( ! WC_Gateway_GhostBill::can_reuse_existing_invoice( $reuse_order, $now ), 'Changed order total invalidates cached invoice reuse' );

$reuse_order->set_total_and_currency( '100.00', 'EUR' );
gb_assert( ! WC_Gateway_GhostBill::can_reuse_existing_invoice( $reuse_order, $now ), 'Changed order currency invalidates cached invoice reuse' );

$verify_fail_order = new MockOrder( 602, '100.00', 'USD' );
$verify_fail_order->update_meta_data( '_ghostbill_amount_atomic', '500000000000' );
gb_assert_throws(
	GhostBill_API_Exception::class,
	static function () use ( $verify_fail_order ) {
		GhostBill_Webhook_Handler::process_verified_event(
			$verify_fail_order,
			array(
				'event'       => 'invoice.paid',
				'delivery_id' => 'deliv-auth-fail',
				'payload'     => array(
					'event'   => 'invoice.paid',
					'invoice' => array( 'id' => 'inv-602' ),
				),
			),
			static fn( string $id ): array => array( 'id' => $id, 'status' => 'pending', 'amount_atomic' => 500000000000 )
		);
	},
	'Authoritative invoice status mismatch rejects invoice.paid before payment_complete'
);
gb_assert( ! $verify_fail_order->is_paid(), 'Order stays unpaid when authoritative verification fails' );

$verify_ok_order = new MockOrder( 603, '100.00', 'USD' );
$verify_ok_order->update_meta_data( '_ghostbill_amount_atomic', '500000000000' );
$verify_res = GhostBill_Webhook_Handler::process_verified_event(
	$verify_ok_order,
	array(
		'event'       => 'invoice.paid',
		'delivery_id' => 'deliv-auth-ok',
		'payload'     => array(
			'event'   => 'invoice.paid',
			'invoice' => array( 'id' => 'inv-603' ),
			'payment' => array( 'tx_hash' => 'tx_auth_603', 'confirmations' => 10 ),
		),
	),
	static fn( string $id ): array => array( 'id' => $id, 'status' => 'paid', 'amount_atomic' => 500000000000 )
);
gb_assert( 'processed' === $verify_res['status'] && $verify_ok_order->is_paid(), 'Authoritative paid invoice fulfills order' );

// --- 5. REST permission_callback HMAC authentication tests ---
GhostBill_Webhook_Handler::register_routes();
gb_assert(
	1 === count( $gb_registered_routes )
	&& array( GhostBill_Webhook_Handler::class, 'verify_rest_permission' ) === ( $gb_registered_routes[0]['args']['permission_callback'] ?? null ),
	'REST webhook route binds verify_rest_permission instead of __return_true'
);

$live_ts  = gmdate( 'c', time() - 10 );
$live_did = '99999999-8888-4777-8666-555555555555';
$live_sig = hash_hmac( 'sha256', "{$live_ts}.{$live_did}.{$raw_payload}", $secret );
$gb_test_options['woocommerce_ghostbill_settings'] = array(
	'webhook_secret'    => $secret,
	'webhook_tolerance' => 300,
	'allow_legacy_v1'   => 'no',
	'debug_log'         => 'no',
);

$perm_ok = GhostBill_Webhook_Handler::verify_rest_permission(
	new WP_REST_Request(
		$raw_payload,
		array(
			'X-GhostBill-Signature'         => $live_sig,
			'X-GhostBill-Signature-Version' => 'v2',
			'X-GhostBill-Timestamp'         => $live_ts,
			'X-GhostBill-Delivery-Id'       => $live_did,
		)
	)
);
gb_assert( true === $perm_ok, 'verify_rest_permission accepts valid v2 HMAC webhook' );

$perm_bad = GhostBill_Webhook_Handler::verify_rest_permission(
	new WP_REST_Request(
		$raw_payload,
		array(
			'X-GhostBill-Signature'         => str_repeat( '0', 64 ),
			'X-GhostBill-Signature-Version' => 'v2',
			'X-GhostBill-Timestamp'         => $live_ts,
			'X-GhostBill-Delivery-Id'       => $live_did,
		)
	)
);
gb_assert( $perm_bad instanceof WP_Error && 401 === ( $perm_bad->get_error_data()['status'] ?? 0 ), 'verify_rest_permission rejects invalid signature with 401' );

$old_ts  = gmdate( 'c', time() - 900 );
$old_sig = hash_hmac( 'sha256', "{$old_ts}.{$live_did}.{$raw_payload}", $secret );
$perm_expired = GhostBill_Webhook_Handler::verify_rest_permission(
	new WP_REST_Request(
		$raw_payload,
		array(
			'X-GhostBill-Signature'         => $old_sig,
			'X-GhostBill-Signature-Version' => 'v2',
			'X-GhostBill-Timestamp'         => $old_ts,
			'X-GhostBill-Delivery-Id'       => $live_did,
		)
	)
);
gb_assert( $perm_expired instanceof WP_Error && 401 === ( $perm_expired->get_error_data()['status'] ?? 0 ), 'verify_rest_permission rejects expired replay timestamp with 401' );

$caught_redirect_status = 0;
try {
	$redirect_client->get_invoice( 'inv-100' );
} catch ( GhostBill_API_Exception $e ) {
	$caught_redirect_status = $e->get_http_status();
}
gb_assert( 302 === $caught_redirect_status, 'Redirect exception preserves integer HTTP 302 status via absint()' );

$err_client = new GhostBill_API_Client(
	'https://ghostbill.example',
	'gb_live_secret_token',
	10,
	static fn() => array( 'status' => 400, 'body' => '{"detail":"<script>bad</script>"}' )
);
$caught_err_status  = 0;
$caught_err_message = '';
try {
	$err_client->get_invoice( 'inv-100' );
} catch ( GhostBill_API_Exception $e ) {
	$caught_err_status  = $e->get_http_status();
	$caught_err_message = $e->getMessage();
}
gb_assert(
	400 === $caught_err_status && false === strpos( $caught_err_message, '<script>' ) && false !== strpos( $caught_err_message, '&lt;script&gt;' ),
	'HTTP 400 API exception escapes detail HTML cleanly'
);

$gb_test_options['woocommerce_ghostbill_settings']['webhook_secret'] = '';
$perm_empty = GhostBill_Webhook_Handler::verify_rest_permission(
	new WP_REST_Request(
		$raw_payload,
		array(
			'X-GhostBill-Signature'         => $live_sig,
			'X-GhostBill-Signature-Version' => 'v2',
			'X-GhostBill-Timestamp'         => $live_ts,
			'X-GhostBill-Delivery-Id'       => $live_did,
		)
	)
);
gb_assert( $perm_empty instanceof WP_Error && 401 === ( $perm_empty->get_error_data()['status'] ?? 0 ), 'verify_rest_permission fails closed with empty webhook_secret' );

echo "\nSummary: {$passed} passed, {$failed} failed.\n";
exit( $failed > 0 ? 1 : 0 );
