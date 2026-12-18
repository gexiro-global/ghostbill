<?php
/**
 * GhostBill Non-Custodial Monero (XMR) Payment Gateway Module for WHMCS.
 *
 * @package GhostBill\Whmcs
 * @license Apache-2.0
 */

if ( ! defined( 'WHMCS' ) ) {
	die( 'This file cannot be accessed directly' );
}

require_once __DIR__ . '/ghostbill/lib/Exceptions.php';
require_once __DIR__ . '/ghostbill/lib/Client.php';
require_once __DIR__ . '/ghostbill/lib/WebhookVerifier.php';
require_once __DIR__ . '/ghostbill/lib/CheckoutSigner.php';

use GhostBill\Whmcs\ApiException;
use GhostBill\Whmcs\CheckoutException;
use GhostBill\Whmcs\CheckoutSigner;
use GhostBill\Whmcs\Client;

/**
 * Define gateway metadata per WHMCS 8.x specification.
 *
 * @return array<string, mixed>
 */
function ghostbill_MetaData(): array {
	return array(
		'DisplayName'                => 'GhostBill (Monero XMR)',
		'APIVersion'                 => '1.1',
		'DisableLocalCreditCardInput' => true,
		'TokenisedStorage'           => false,
	);
}

/**
 * Define admin gateway configuration fields.
 *
 * @return array<string, array<string, mixed>>
 */
function ghostbill_config(): array {
	return array(
		'FriendlyName'      => array(
			'Type'  => 'System',
			'Value' => 'GhostBill (Monero XMR)',
		),
		'apiBaseUrl'        => array(
			'FriendlyName' => 'GhostBill API Base URL',
			'Type'         => 'text',
			'Size'         => '60',
			'Default'      => '',
			'Description'  => 'Server-to-server GhostBill URL (https://..., internal network URL, or local Tor SOCKS gateway proxy). Callback endpoint: {SystemURL}/modules/gateways/callback/ghostbill.php',
		),
		'publicCheckoutUrl' => array(
			'FriendlyName' => 'Public Checkout Base URL',
			'Type'         => 'text',
			'Size'         => '60',
			'Default'      => '',
			'Description'  => 'Optional browser-facing URL for Hosted Checkout (/pay/{id}). Defaults to API Base URL if blank.',
		),
		'apiKey'            => array(
			'FriendlyName' => 'Merchant API Key',
			'Type'         => 'password',
			'Size'         => '60',
			'Default'      => '',
			'Description'  => 'GhostBill API key (gb_live_... or gb_test_...).',
		),
		'webhookSecret'     => array(
			'FriendlyName' => 'Webhook Signing Secret',
			'Type'         => 'password',
			'Size'         => '60',
			'Default'      => '',
			'Description'  => 'Merchant webhook_secret used to sign checkout launch tokens and verify X-GhostBill-Signature (HMAC-SHA256).',
		),
		'expiresIn'         => array(
			'FriendlyName' => 'Invoice Expiry (Seconds)',
			'Type'         => 'text',
			'Size'         => '10',
			'Default'      => '3600',
			'Description'  => 'Invoice expiration window in seconds (600-86400).',
		),
		'webhookTolerance'  => array(
			'FriendlyName' => 'Webhook Replay Window (Seconds)',
			'Type'         => 'text',
			'Size'         => '10',
			'Default'      => '300',
			'Description'  => 'Maximum allowed age on v2 webhook timestamps (default 300s).',
		),
		'allowLegacyV1'     => array(
			'FriendlyName' => 'Legacy Webhook v1',
			'Type'         => 'yesno',
			'Description'  => 'Accept legacy v1 HMAC signatures without replay headers (keep disabled unless migrating an old server).',
		),
		'buttonText'        => array(
			'FriendlyName' => 'Checkout Button Label',
			'Type'         => 'text',
			'Size'         => '40',
			'Default'      => 'Pay with Monero (XMR)',
		),
	);
}

/**
 * Render a signed payment launch button on viewinvoice.php.
 * Intentionally makes zero GhostBill API requests on page load so invoice views never exhaust subaddresses.
 *
 * @param array<string, mixed> $params
 */
function ghostbill_link( array $params ): string {
	$invoiceId     = trim( (string) ( $params['invoiceid'] ?? '' ) );
	$amount        = trim( (string) ( $params['amount'] ?? '' ) );
	$currency      = strtoupper( trim( (string) ( $params['currency'] ?? '' ) ) );
	$systemUrl     = rtrim( trim( (string) ( $params['systemurl'] ?? '' ) ), '/' );
	$apiBaseUrl    = trim( (string) ( $params['apiBaseUrl'] ?? '' ) );
	$apiKey        = trim( (string) ( $params['apiKey'] ?? '' ) );
	$webhookSecret = trim( (string) ( $params['webhookSecret'] ?? '' ) );
	$buttonText    = trim( (string) ( $params['buttonText'] ?? '' ) );
	if ( '' === $buttonText ) {
		$buttonText = 'Pay with Monero (XMR)';
	}

	if ( '' === $apiBaseUrl || '' === $apiKey || '' === $webhookSecret ) {
		return '<div class="alert alert-warning">GhostBill Monero gateway is not completely configured.</div>';
	}

	try {
		Client::validateBaseUrl( $apiBaseUrl );
		Client::validateBaseUrl( $systemUrl );
	} catch ( ApiException $e ) {
		return '<div class="alert alert-danger">Invalid GhostBill gateway URL configuration.</div>';
	}

	if ( ! in_array( $currency, array( 'XMR', 'USD', 'EUR' ), true ) ) {
		return '<div class="alert alert-warning">GhostBill supports XMR, USD, or EUR invoices.</div>';
	}

	if ( ! preg_match( '/^\d+$/', $invoiceId ) || (int) $invoiceId <= 0 || ! is_numeric( $amount ) || (float) $amount <= 0.0 ) {
		return '<div class="alert alert-danger">Invalid invoice parameters for Monero payment.</div>';
	}

	$normalizedAmount = number_format( (float) $amount, 8, '.', '' );
	$normalizedAmount = strpos( $normalizedAmount, '.' ) !== false ? rtrim( rtrim( $normalizedAmount, '0' ), '.' ) : $normalizedAmount;
	if ( 'XMR' !== $currency ) {
		$normalizedAmount = number_format( (float) $amount, 2, '.', '' );
	}

	$expires = time() + 900;
	try {
		$token = CheckoutSigner::sign( $invoiceId, $normalizedAmount, $currency, $expires, $webhookSecret );
	} catch ( CheckoutException $e ) {
		return '<div class="alert alert-danger">Unable to initialize Monero checkout token.</div>';
	}

	$actionUrl = $systemUrl . '/modules/gateways/ghostbill/checkout.php';
	$esc       = static fn( string $v ): string => htmlspecialchars( $v, ENT_QUOTES, 'UTF-8' );

	return sprintf(
		'<form method="post" action="%s">' .
		'<input type="hidden" name="invoice_id" value="%s" />' .
		'<input type="hidden" name="amount" value="%s" />' .
		'<input type="hidden" name="currency" value="%s" />' .
		'<input type="hidden" name="expires" value="%s" />' .
		'<input type="hidden" name="token" value="%s" />' .
		'<button type="submit" class="btn btn-primary">%s</button>' .
		'</form>',
		$esc( $actionUrl ),
		$esc( $invoiceId ),
		$esc( $normalizedAmount ),
		$esc( $currency ),
		$esc( (string) $expires ),
		$esc( $token ),
		$esc( $buttonText )
	);
}
