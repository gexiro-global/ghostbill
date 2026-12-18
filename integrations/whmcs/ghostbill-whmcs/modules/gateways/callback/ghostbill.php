<?php
/**
 * WHMCS callback endpoint receiving HMAC-SHA256 signed webhooks from GhostBill.
 *
 * URL: https://billing.example.com/modules/gateways/callback/ghostbill.php
 *
 * @package GhostBill\Whmcs
 */

require_once __DIR__ . '/../../../init.php';
require_once __DIR__ . '/../../../includes/gatewayfunctions.php';
require_once __DIR__ . '/../../../includes/invoicefunctions.php';
require_once __DIR__ . '/../ghostbill/lib/Exceptions.php';
require_once __DIR__ . '/../ghostbill/lib/Client.php';
require_once __DIR__ . '/../ghostbill/lib/WebhookVerifier.php';
require_once __DIR__ . '/../ghostbill/lib/WhmcsAdapterInterface.php';
require_once __DIR__ . '/../ghostbill/lib/LiveWhmcsAdapter.php';
require_once __DIR__ . '/../ghostbill/lib/CallbackProcessor.php';

use GhostBill\Whmcs\ApiException;
use GhostBill\Whmcs\CallbackProcessor;
use GhostBill\Whmcs\Client;
use GhostBill\Whmcs\LiveWhmcsAdapter;
use GhostBill\Whmcs\WebhookVerifier;

header( 'Content-Type: application/json; charset=utf-8' );

if ( 'POST' !== strtoupper( (string) ( $_SERVER['REQUEST_METHOD'] ?? 'GET' ) ) ) {
	http_response_code( 405 );
	header( 'Allow: POST' );
	echo json_encode( array( 'error' => 'Method Not Allowed' ) );
	exit;
}

$gatewayParams = getGatewayVariables( 'ghostbill' );
if ( empty( $gatewayParams['type'] ) ) {
	http_response_code( 503 );
	echo json_encode( array( 'error' => 'GhostBill gateway module is inactive.' ) );
	exit;
}

$rawBody = file_get_contents( 'php://input' );
if ( false === $rawBody ) {
	$rawBody = '';
}

$headers = WebhookVerifier::collectServerHeaders( $_SERVER );
if ( function_exists( 'getallheaders' ) ) {
	$all = getallheaders();
	if ( is_array( $all ) ) {
		$headers = array_merge( $headers, $all );
	}
}

try {
	$client = new Client(
		(string) ( $gatewayParams['apiBaseUrl'] ?? '' ),
		(string) ( $gatewayParams['apiKey'] ?? '' )
	);
} catch ( ApiException $e ) {
	http_response_code( 500 );
	echo json_encode( array( 'error' => 'Gateway client configuration error.' ) );
	exit;
}

$adapter = new LiveWhmcsAdapter( 'ghostbill' );
$result  = CallbackProcessor::handle( $rawBody, $headers, $gatewayParams, $client, $adapter );
$code    = (int) ( $result['http_status'] ?? 200 );
unset( $result['http_status'] );

http_response_code( $code );
echo json_encode( $result );
