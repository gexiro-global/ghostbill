<?php
/**
 * Zero-dependency PHP CLI test suite for GhostBill WHMCS payment gateway module.
 */

declare(strict_types=1);

define( 'WHMCS', true );

$modBase = __DIR__ . '/../ghostbill-whmcs/modules/gateways';
require_once $modBase . '/ghostbill.php';
require_once $modBase . '/ghostbill/lib/WhmcsAdapterInterface.php';
require_once $modBase . '/ghostbill/lib/CallbackProcessor.php';

use GhostBill\Whmcs\ApiException;
use GhostBill\Whmcs\CallbackProcessor;
use GhostBill\Whmcs\CheckoutException;
use GhostBill\Whmcs\CheckoutSigner;
use GhostBill\Whmcs\Client;
use GhostBill\Whmcs\WebhookException;
use GhostBill\Whmcs\WebhookVerifier;
use GhostBill\Whmcs\WhmcsAdapterInterface;

final class MockWhmcsAdapter implements WhmcsAdapterInterface {
	/** @var array<int, bool> */
	public array $existingInvoices = array();

	/** @var array<string, bool> */
	public array $existingTxs = array();

	/** @var array<int, array<string, mixed>> */
	public array $paymentsAdded = array();

	/** @var array<int, array<string, mixed>> */
	public array $gatewayLogs = array();

	/** @var array<int, array{invoice_id: int, note: string}> */
	public array $notes = array();

	public function invoiceExists( int $invoiceId ): bool {
		return ! empty( $this->existingInvoices[ $invoiceId ] );
	}

	public function transactionExists( string $transactionId ): bool {
		return ! empty( $this->existingTxs[ $transactionId ] );
	}

	public function addInvoicePayment(
		int $invoiceId,
		string $transactionId,
		float $amount,
		float $fee,
		string $gatewayModule
	): void {
		$this->existingTxs[ $transactionId ] = true;
		$this->paymentsAdded[]               = compact( 'invoiceId', 'transactionId', 'amount', 'fee', 'gatewayModule' );
	}

	public function logTransaction( string $gatewayDisplayName, array $payload, string $statusLabel ): void {
		$this->gatewayLogs[] = compact( 'gatewayDisplayName', 'payload', 'statusLabel' );
	}

	public function appendInvoiceNote( int $invoiceId, string $note ): void {
		$this->notes[] = array( 'invoice_id' => $invoiceId, 'note' => $note );
	}
}

$passed = 0;
$failed = 0;

function whmcs_assert( bool $condition, string $label ): void {
	global $passed, $failed;
	if ( $condition ) {
		$passed++;
		echo "PASS: {$label}\n";
	} else {
		$failed++;
		fwrite( STDERR, "FAIL: {$label}\n" );
	}
}

function whmcs_assert_throws( string $exceptionClass, callable $fn, string $label ): void {
	try {
		$fn();
		whmcs_assert( false, "{$label} (expected {$exceptionClass})" );
	} catch ( Throwable $e ) {
		whmcs_assert( $e instanceof $exceptionClass, "{$label} (caught " . get_class( $e ) . ')' );
	}
}

// --- 1. Metadata, Config & Link Form Rendering ---
$meta = ghostbill_MetaData();
whmcs_assert( '1.1' === ( $meta['APIVersion'] ?? '' ) && true === ( $meta['DisableLocalCreditCardInput'] ?? false ), 'ghostbill_MetaData matches WHMCS 8.x spec' );

$cfg = ghostbill_config();
whmcs_assert( isset( $cfg['apiBaseUrl'], $cfg['apiKey'], $cfg['webhookSecret'], $cfg['webhookTolerance'] ), 'ghostbill_config exposes required fields' );

$formHtml = ghostbill_link(
	array(
		'invoiceid'     => '1001',
		'amount'        => '49.99',
		'currency'      => 'USD',
		'systemurl'     => 'https://billing.example.com/',
		'apiBaseUrl'    => 'https://pay.example.com',
		'apiKey'        => 'gb_test_abc',
		'webhookSecret' => 'whsec_test_123',
		'buttonText'    => 'Pay with <XMR>',
	)
);
whmcs_assert(
	str_contains( $formHtml, 'action="https://billing.example.com/modules/gateways/ghostbill/checkout.php"' )
	&& str_contains( $formHtml, 'Pay with &lt;XMR&gt;' )
	&& str_contains( $formHtml, 'name="token"' ),
	'ghostbill_link renders HTML-escaped signed POST launch form'
);

$badCurrHtml = ghostbill_link(
	array(
		'invoiceid'     => '1001',
		'amount'        => '49.99',
		'currency'      => 'GBP',
		'systemurl'     => 'https://billing.example.com',
		'apiBaseUrl'    => 'https://pay.example.com',
		'apiKey'        => 'gb_test_abc',
		'webhookSecret' => 'whsec_test_123',
	)
);
whmcs_assert( str_contains( $badCurrHtml, 'supports XMR, USD, or EUR' ), 'ghostbill_link blocks unsupported currency cleanly' );

// --- 2. CheckoutSigner Tests ---
$now = 1797605000;
$tok = CheckoutSigner::sign( '1001', '49.99', 'USD', $now + 300, 'whsec_test_123' );
CheckoutSigner::verify( '1001', '49.99', 'USD', $now + 300, $tok, 'whsec_test_123', $now );
whmcs_assert( true, 'CheckoutSigner verifies valid launch token' );

whmcs_assert_throws(
	CheckoutException::class,
	static function () use ( $tok, $now ) {
		CheckoutSigner::verify( '1001', '0.01', 'USD', $now + 300, $tok, 'whsec_test_123', $now );
	},
	'CheckoutSigner rejects tampered amount'
);

whmcs_assert_throws(
	CheckoutException::class,
	static function () use ( $tok, $now ) {
		CheckoutSigner::verify( '1002', '49.99', 'USD', $now + 300, $tok, 'whsec_test_123', $now );
	},
	'CheckoutSigner rejects tampered invoice ID'
);

whmcs_assert_throws(
	CheckoutException::class,
	static function () use ( $now ) {
		$expTok = CheckoutSigner::sign( '1001', '49.99', 'USD', $now - 5, 'whsec_test_123' );
		CheckoutSigner::verify( '1001', '49.99', 'USD', $now - 5, $expTok, 'whsec_test_123', $now );
	},
	'CheckoutSigner rejects expired token'
);

// --- 3. Client URL, Conversion & Redirect Blocking ---
whmcs_assert( '0.25' === Client::convertAmountToXmr( '50.00', 'USD', array( 'usd' => 200.0, 'stale' => false ) ), 'USD conversion exact' );
whmcs_assert( '0.5' === Client::convertAmountToXmr( '100.00', 'EUR', array( 'eur' => 200.0, 'stale' => false ) ), 'EUR conversion exact' );
whmcs_assert( '1.5' === Client::convertAmountToXmr( '1.50000000', 'XMR', null ), 'Native XMR trimming works' );

whmcs_assert_throws(
	ApiException::class,
	static fn() => Client::convertAmountToXmr( '50.00', 'USD', array( 'usd' => 200.0, 'stale' => true ) ),
	'Stale feed fails closed'
);

whmcs_assert_throws(
	ApiException::class,
	static fn() => Client::convertAmountToXmr( '0.00001', 'XMR', null ),
	'Sub-dust XMR amount rejected'
);

whmcs_assert_throws(
	ApiException::class,
	static fn() => new Client( 'javascript:alert(1)', 'gb_test_abc' ),
	'Non-HTTP URL scheme rejected'
);

whmcs_assert_throws(
	ApiException::class,
	static function () {
		$c = new Client( 'https://pay.example.com', 'gb_test_abc', 10, static fn() => array( 'status' => 302, 'body' => '' ) );
		$c->getInvoice( 'inv_123' );
	},
	'HTTP 3xx redirects blocked explicitly'
);

whmcs_assert_throws(
	ApiException::class,
	static function () {
		$c = new Client( 'https://pay.example.com', 'gb_test_abc', 10, static fn() => array( 'status' => 200, 'body' => '{}' ) );
		$c->getInvoice( '../admin' );
	},
	'Path traversal in invoice ID rejected'
);

// --- 4. WebhookVerifier & CallbackProcessor State Machine ---
$secret      = 'whsec_whmcs_test';
$deliveryId  = 'aaaa1111-2222-4333-8444-555566667777';
$ts          = gmdate( 'c', $now - 10 );
$invId       = 'inv-whmcs-100';

$makeHeaders = static function ( string $body, string $event ) use ( $secret, $deliveryId, $ts ): array {
	$sig = hash_hmac( 'sha256', "{$ts}.{$deliveryId}.{$body}", $secret );
	return WebhookVerifier::collectServerHeaders(
		array(
			'HTTP_X_GHOSTBILL_SIGNATURE'         => $sig,
			'HTTP_X_GHOSTBILL_SIGNATURE_VERSION' => 'v2',
			'HTTP_X_GHOSTBILL_TIMESTAMP'         => $ts,
			'HTTP_X_GHOSTBILL_DELIVERY_ID'       => $deliveryId,
			'HTTP_X_GHOSTBILL_EVENT_TYPE'        => $event,
		)
	);
};

$authStatus = 'pending';
$authSource = 'whmcs';
$mockClient = new Client(
	'https://pay.example.com',
	'gb_live_secret',
	10,
	static function ( string $method, string $url ) use ( &$authStatus, &$authSource, $invId ) {
		if ( 'GET' === $method && "/v1/invoices/{$invId}" === parse_url( $url, PHP_URL_PATH ) ) {
			return array(
				'status' => 200,
				'body'   => json_encode(
					array(
						'id'         => $invId,
						'status'     => $authStatus,
						'amount_xmr' => '0.25',
						'metadata'   => array(
							'source'           => $authSource,
							'whmcs_invoice_id' => '1001',
							'whmcs_amount'     => '49.99',
							'whmcs_currency'   => 'USD',
						),
					)
				),
			);
		}
		return array( 'status' => 404, 'body' => '{}' );
	}
);

$adapter                           = new MockWhmcsAdapter();
$adapter->existingInvoices[1001]   = true;
$gwParams                          = array(
	'webhookSecret'    => $secret,
	'webhookTolerance' => 300,
	'allowLegacyV1'    => '',
);

// 4a. Bad HMAC -> 400
$badBody = json_encode( array( 'event' => 'invoice.paid', 'invoice' => array( 'id' => $invId ) ) );
$resBad  = CallbackProcessor::handle(
	$badBody,
	array(
		'X-GhostBill-Signature'         => str_repeat( '0', 64 ),
		'X-GhostBill-Signature-Version' => 'v2',
		'X-GhostBill-Timestamp'         => $ts,
		'X-GhostBill-Delivery-Id'       => $deliveryId,
	),
	$gwParams,
	$mockClient,
	$adapter,
	$now
);
whmcs_assert( 400 === $resBad['http_status'] && empty( $adapter->paymentsAdded ), 'Bad HMAC rejected with 400 and no payment' );

// 4b. Stale timestamp -> 400
$staleTs   = gmdate( 'c', $now - 600 );
$staleSig  = hash_hmac( 'sha256', "{$staleTs}.{$deliveryId}.{$badBody}", $secret );
$resStale  = CallbackProcessor::handle(
	$badBody,
	array(
		'X-GhostBill-Signature'         => $staleSig,
		'X-GhostBill-Signature-Version' => 'v2',
		'X-GhostBill-Timestamp'         => $staleTs,
		'X-GhostBill-Delivery-Id'       => $deliveryId,
	),
	$gwParams,
	$mockClient,
	$adapter,
	$now
);
whmcs_assert( 400 === $resStale['http_status'], 'Stale webhook timestamp rejected with 400' );

// 4c. payment.detected -> logged, never credits invoice
$detBody = json_encode(
	array(
		'event'   => 'payment.detected',
		'invoice' => array( 'id' => $invId ),
		'payment' => array( 'tx_hash' => 'tx_whmcs_1' ),
	)
);
$resDet  = CallbackProcessor::handle( $detBody, $makeHeaders( $detBody, 'payment.detected' ), $gwParams, $mockClient, $adapter, $now );
whmcs_assert( 200 === $resDet['http_status'] && 'mempool_noted' === $resDet['action'] && empty( $adapter->paymentsAdded ), 'payment.detected never credits balance' );

// 4d. Spoofed invoice.paid while authoritative invoice status is still pending -> ignored
$paidBody  = json_encode(
	array(
		'event'   => 'invoice.paid',
		'invoice' => array( 'id' => $invId ),
		'payment' => array( 'tx_hash' => 'tx_whmcs_1' ),
	)
);
$resSpoof  = CallbackProcessor::handle( $paidBody, $makeHeaders( $paidBody, 'invoice.paid' ), $gwParams, $mockClient, $adapter, $now );
whmcs_assert( 200 === $resSpoof['http_status'] && 'status_mismatch' === ( $resSpoof['reason'] ?? '' ) && empty( $adapter->paymentsAdded ), 'Authoritative status guard blocks spoofed paid callback' );

// 4e. Authoritative paid -> invoice.paid credits exact amount with 0 fee
$authStatus = 'paid';
$resPaid    = CallbackProcessor::handle( $paidBody, $makeHeaders( $paidBody, 'invoice.paid' ), $gwParams, $mockClient, $adapter, $now );
whmcs_assert(
	200 === $resPaid['http_status']
	&& 'payment_credited' === ( $resPaid['action'] ?? '' )
	&& 1 === count( $adapter->paymentsAdded )
	&& 49.99 === $adapter->paymentsAdded[0]['amount']
	&& 0.0 === $adapter->paymentsAdded[0]['fee'],
	'Authoritative invoice.paid calls addInvoicePayment with 0 fee'
);

// 4f. Duplicate tx_hash -> idempotent
$resDup = CallbackProcessor::handle( $paidBody, $makeHeaders( $paidBody, 'invoice.paid' ), $gwParams, $mockClient, $adapter, $now );
whmcs_assert( 200 === $resDup['http_status'] && 'duplicate' === $resDup['status'] && 1 === count( $adapter->paymentsAdded ), 'Duplicate transaction ID is idempotent' );

// 4g. Reorg -> REORG ALERT note added
$reorgBody = json_encode(
	array(
		'event'   => 'invoice.reverted',
		'invoice' => array( 'id' => $invId ),
	)
);
$resReorg  = CallbackProcessor::handle( $reorgBody, $makeHeaders( $reorgBody, 'invoice.reverted' ), $gwParams, $mockClient, $adapter, $now );
whmcs_assert(
	200 === $resReorg['http_status']
	&& 'reorg_alert_logged' === ( $resReorg['action'] ?? '' )
	&& ! empty( $adapter->notes )
	&& str_contains( end( $adapter->notes )['note'], 'REORG ALERT' ),
	'invoice.reverted records urgent REORG ALERT note'
);

// 4h. Non-WHMCS invoice (e.g. shared merchant with WooCommerce) -> ignored cleanly
$authSource = 'woocommerce';
$resOther   = CallbackProcessor::handle( $paidBody, $makeHeaders( $paidBody, 'invoice.paid' ), $gwParams, $mockClient, $adapter, $now );
whmcs_assert( 200 === $resOther['http_status'] && 'non_whmcs_invoice' === ( $resOther['reason'] ?? '' ), 'Shared-merchant non-WHMCS invoice ignored cleanly' );

// 4i. Legacy v1 opt-in verification
$authSource = 'whmcs';
$v1Sig      = hash_hmac( 'sha256', $detBody, $secret );
$resV1Off   = CallbackProcessor::handle(
	$detBody,
	array( 'X-GhostBill-Signature' => $v1Sig, 'X-GhostBill-Signature-Version' => 'v1' ),
	$gwParams,
	$mockClient,
	$adapter,
	$now
);
whmcs_assert( 400 === $resV1Off['http_status'], 'Legacy v1 rejected when disabled' );

$gwParams['allowLegacyV1'] = 'on';
$resV1On                   = CallbackProcessor::handle(
	$detBody,
	array( 'X-GhostBill-Signature' => $v1Sig, 'X-GhostBill-Signature-Version' => 'v1' ),
	$gwParams,
	$mockClient,
	$adapter,
	$now
);
whmcs_assert( 200 === $resV1On['http_status'] && 'processed' === $resV1On['status'], 'Legacy v1 accepted only when explicitly enabled' );

// --- 5. Additional Settlement & Edge Cases ---
$confBody = json_encode(
	array(
		'event'   => 'payment.confirmed',
		'invoice' => array( 'id' => $invId ),
		'payment' => array( 'tx_hash' => 'tx_whmcs_conf', 'confirmations' => 10 ),
	)
);
$resConf = CallbackProcessor::handle( $confBody, $makeHeaders( $confBody, 'payment.confirmed' ), $gwParams, $mockClient, $adapter, $now );
whmcs_assert( 200 === $resConf['http_status'] && 'confirmation_logged' === ( $resConf['action'] ?? '' ), 'payment.confirmed logs confirmation' );

$authStatus = 'overpaid';
$overBody   = json_encode(
	array(
		'event'   => 'invoice.overpaid',
		'invoice' => array( 'id' => $invId ),
		'payment' => array( 'tx_hash' => 'tx_whmcs_over_2' ),
	)
);
$resOver = CallbackProcessor::handle( $overBody, $makeHeaders( $overBody, 'invoice.overpaid' ), $gwParams, $mockClient, $adapter, $now );
whmcs_assert( 200 === $resOver['http_status'] && 'payment_credited' === ( $resOver['action'] ?? '' ), 'invoice.overpaid credits authoritative invoice amount' );

$partBody = json_encode( array( 'event' => 'invoice.partially_paid', 'invoice' => array( 'id' => $invId ) ) );
$resPart  = CallbackProcessor::handle( $partBody, $makeHeaders( $partBody, 'invoice.partially_paid' ), $gwParams, $mockClient, $adapter, $now );
whmcs_assert( 200 === $resPart['http_status'] && 'review_flagged' === ( $resPart['action'] ?? '' ), 'invoice.partially_paid flags manual billing review' );

$lateBody = json_encode( array( 'event' => 'invoice.late_paid', 'invoice' => array( 'id' => $invId ) ) );
$resLate  = CallbackProcessor::handle( $lateBody, $makeHeaders( $lateBody, 'invoice.late_paid' ), $gwParams, $mockClient, $adapter, $now );
whmcs_assert( 200 === $resLate['http_status'] && 'review_flagged' === ( $resLate['action'] ?? '' ), 'invoice.late_paid flags manual billing review' );

$orphBody = json_encode( array( 'event' => 'payment.orphaned', 'invoice' => array( 'id' => $invId ), 'payment' => array( 'tx_hash' => 'tx_orph_1' ) ) );
$resOrph  = CallbackProcessor::handle( $orphBody, $makeHeaders( $orphBody, 'payment.orphaned' ), $gwParams, $mockClient, $adapter, $now );
whmcs_assert( 200 === $resOrph['http_status'] && 'reorg_alert_logged' === ( $resOrph['action'] ?? '' ), 'payment.orphaned records REORG ALERT note' );

$epochTs  = (string) ( $now - 3 );
$epochSig = hash_hmac( 'sha256', "{$epochTs}.{$deliveryId}.{$detBody}", $secret );
$resEpoch = CallbackProcessor::handle(
	$detBody,
	array(
		'X-GhostBill-Signature'         => strtoupper( $epochSig ),
		'X-GhostBill-Signature-Version' => 'v2',
		'X-GhostBill-Timestamp'         => $epochTs,
		'X-GhostBill-Delivery-Id'       => $deliveryId,
		'X-GhostBill-Event-Type'        => 'payment.detected',
	),
	$gwParams,
	$mockClient,
	$adapter,
	$now
);
whmcs_assert( 200 === $resEpoch['http_status'] && 'mempool_noted' === ( $resEpoch['action'] ?? '' ), 'v2 accepts integer Unix timestamps and uppercase hex signatures' );

echo "\nSummary: {$passed} passed, {$failed} failed.\n";
exit( $failed > 0 ? 1 : 0 );
