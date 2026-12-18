<?php
/**
 * On-demand GhostBill checkout launcher for WHMCS.
 *
 * Verifies the HMAC-signed launch token (and authoritative WHMCS Unpaid status/balance
 * when localAPI is present), fetches XMR conversion rate if fiat, creates a GhostBill
 * invoice with metadata.source="whmcs", and redirects 303 to the hosted /pay/{id} page.
 *
 * @package GhostBill\Whmcs
 */

require_once __DIR__ . '/../../../init.php';
require_once __DIR__ . '/../../../includes/gatewayfunctions.php';
require_once __DIR__ . '/../../../includes/invoicefunctions.php';
require_once __DIR__ . '/lib/Exceptions.php';
require_once __DIR__ . '/lib/Client.php';
require_once __DIR__ . '/lib/CheckoutSigner.php';

use GhostBill\Whmcs\ApiException;
use GhostBill\Whmcs\CheckoutException;
use GhostBill\Whmcs\CheckoutSigner;
use GhostBill\Whmcs\Client;

if ( 'POST' !== strtoupper( (string) ( $_SERVER['REQUEST_METHOD'] ?? 'GET' ) ) ) {
	http_response_code( 405 );
	header( 'Allow: POST' );
	exit( 'Method Not Allowed' );
}

$gatewayParams = getGatewayVariables( 'ghostbill' );
if ( empty( $gatewayParams['type'] ) ) {
	http_response_code( 503 );
	exit( 'GhostBill module is not activated.' );
}

$invoiceId = filter_input( INPUT_POST, 'invoice_id', FILTER_SANITIZE_NUMBER_INT );
$amount    = isset( $_POST['amount'] ) && is_string( $_POST['amount'] ) ? trim( $_POST['amount'] ) : '';
$currency  = isset( $_POST['currency'] ) && is_string( $_POST['currency'] ) ? strtoupper( trim( $_POST['currency'] ) ) : '';
$expires   = filter_input( INPUT_POST, 'expires', FILTER_VALIDATE_INT );
$token     = isset( $_POST['token'] ) && is_string( $_POST['token'] ) ? trim( $_POST['token'] ) : '';

if ( empty( $invoiceId ) || false === $expires || null === $expires ) {
	http_response_code( 400 );
	exit( 'Missing required checkout parameters.' );
}

$webhookSecret = (string) ( $gatewayParams['webhookSecret'] ?? '' );

try {
	CheckoutSigner::verify( (string) $invoiceId, $amount, $currency, (int) $expires, $token, $webhookSecret );
} catch ( CheckoutException $e ) {
	http_response_code( 400 );
	exit( 'Invalid or expired Monero checkout request.' );
}

$authoritativeAmount = $amount;
if ( function_exists( 'localAPI' ) ) {
	$invResp = localAPI( 'GetInvoice', array( 'invoiceid' => (int) $invoiceId ) );
	if ( ! is_array( $invResp ) || 'success' !== ( $invResp['result'] ?? '' ) ) {
		http_response_code( 404 );
		exit( 'Invoice not found.' );
	}
	if ( 'Unpaid' !== (string) ( $invResp['status'] ?? '' ) ) {
		http_response_code( 409 );
		exit( 'Invoice is no longer unpaid.' );
	}
	if ( isset( $invResp['balance'] ) && is_numeric( $invResp['balance'] ) && (float) $invResp['balance'] > 0.0 ) {
		$authoritativeAmount = (string) $invResp['balance'];
	}
}

$apiBaseUrl        = (string) ( $gatewayParams['apiBaseUrl'] ?? '' );
$publicCheckoutUrl = trim( (string) ( $gatewayParams['publicCheckoutUrl'] ?? '' ) );
if ( '' === $publicCheckoutUrl ) {
	$publicCheckoutUrl = $apiBaseUrl;
}
$apiKey    = (string) ( $gatewayParams['apiKey'] ?? '' );
$expiresIn = isset( $gatewayParams['expiresIn'] ) ? (int) $gatewayParams['expiresIn'] : 3600;
$company   = trim( (string) ( $gatewayParams['companyname'] ?? 'WHMCS' ) );

try {
	$client    = new Client( $apiBaseUrl, $apiKey );
	$priceData = 'XMR' === $currency ? null : $client->getPrice();
	$amountXmr = Client::convertAmountToXmr( $authoritativeAmount, $currency, $priceData );

	$description = sprintf( '%s - WHMCS Invoice #%s', '' !== $company ? $company : 'WHMCS', (string) $invoiceId );
	$metadata    = array(
		'source'           => 'whmcs',
		'whmcs_invoice_id' => (string) $invoiceId,
		'whmcs_amount'     => $authoritativeAmount,
		'whmcs_currency'   => $currency,
		'system_url'       => (string) ( $gatewayParams['systemurl'] ?? '' ),
	);

	$gbInvoice   = $client->createInvoice( $amountXmr, $description, $expiresIn, $metadata );
	$redirectUrl = Client::buildPublicCheckoutUrl( $publicCheckoutUrl, (string) $gbInvoice['id'] );
} catch ( ApiException $e ) {
	if ( function_exists( 'logTransaction' ) ) {
		logTransaction(
			'GhostBill (Monero XMR)',
			array(
				'whmcs_invoice_id' => (string) $invoiceId,
				'error'            => $e->getMessage(),
			),
			'Checkout Creation Failed'
		);
	}
	http_response_code( 502 );
	exit( 'Unable to create Monero payment invoice right now. Please try again shortly.' );
}

header( 'Location: ' . $redirectUrl, true, 303 );
exit;
