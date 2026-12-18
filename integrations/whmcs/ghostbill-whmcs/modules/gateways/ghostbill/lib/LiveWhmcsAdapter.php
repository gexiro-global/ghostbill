<?php
/**
 * Production WHMCS runtime adapter bridging CallbackProcessor to WHMCS core APIs.
 *
 * @package GhostBill\Whmcs
 */

namespace GhostBill\Whmcs;

class LiveWhmcsAdapter implements WhmcsAdapterInterface {
	private string $gatewayModule;

	public function __construct( string $gatewayModule = 'ghostbill' ) {
		$this->gatewayModule = $gatewayModule;
	}

	public function invoiceExists( int $invoiceId ): bool {
		if ( $invoiceId <= 0 ) {
			return false;
		}
		if ( function_exists( 'localAPI' ) ) {
			$res = localAPI( 'GetInvoice', array( 'invoiceid' => $invoiceId ) );
			return is_array( $res ) && ( ( $res['result'] ?? '' ) === 'success' );
		}
		return false;
	}

	public function transactionExists( string $transactionId ): bool {
		if ( '' === $transactionId ) {
			return false;
		}
		if ( class_exists( '\WHMCS\Database\Capsule' ) ) {
			return (bool) \WHMCS\Database\Capsule::table( 'tblaccounts' )
				->where( 'transid', $transactionId )
				->exists();
		}
		if ( function_exists( 'select_query' ) && function_exists( 'mysql_fetch_array' ) ) {
			$res = select_query( 'tblaccounts', 'id', array( 'transid' => $transactionId ) );
			return false !== $res && false !== mysql_fetch_array( $res );
		}
		return false;
	}

	public function addInvoicePayment(
		int $invoiceId,
		string $transactionId,
		float $amount,
		float $fee,
		string $gatewayModule
	): void {
		if ( function_exists( 'addInvoicePayment' ) ) {
			addInvoicePayment( $invoiceId, $transactionId, $amount, $fee, $gatewayModule );
		}
	}

	public function logTransaction( string $gatewayDisplayName, array $payload, string $statusLabel ): void {
		if ( function_exists( 'logTransaction' ) ) {
			logTransaction( $gatewayDisplayName, $payload, $statusLabel );
		}
	}

	public function appendInvoiceNote( int $invoiceId, string $note ): void {
		if ( ! function_exists( 'localAPI' ) ) {
			return;
		}
		$current  = localAPI( 'GetInvoice', array( 'invoiceid' => $invoiceId ) );
		$existing = is_array( $current ) && isset( $current['notes'] ) ? trim( (string) $current['notes'] ) : '';
		$updated  = '' !== $existing ? ( $existing . "\n" . $note ) : $note;
		localAPI(
			'UpdateInvoice',
			array(
				'invoiceid' => $invoiceId,
				'notes'     => $updated,
			)
		);
	}
}
