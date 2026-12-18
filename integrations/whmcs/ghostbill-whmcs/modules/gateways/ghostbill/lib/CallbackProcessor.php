<?php
/**
 * Signature-verified, authoritative GhostBill webhook processor for WHMCS.
 *
 * Security invariants:
 * - Verifies HMAC-SHA256 v2/v1 signatures & replay tolerance window first.
 * - Fetches the authoritative GhostBill invoice via Bearer-authenticated GET /v1/invoices/{id}
 *   so credit amount, source marker (whmcs), WHMCS invoice ID, and settlement status cannot be
 *   spoofed even if webhook JSON is replayed or tampered within an old event window.
 * - Never credits WHMCS balances on mempool detection (payment.detected) or unconfirmed states.
 * - Deduplicates repeated deliveries via GhostBill transaction ID / invoice ID.
 * - Logs explicit REORG ALERT notes on invoice.reverted and payment.orphaned.
 *
 * @package GhostBill\Whmcs
 */

namespace GhostBill\Whmcs;

class CallbackProcessor {
	private const GATEWAY_NAME         = 'GhostBill (Monero XMR)';
	private const GATEWAY_MODULE       = 'ghostbill';
	private const PAID_AUTH_STATUSES   = array( 'paid', 'overpaid' );
	private const REVIEW_EVENT_STATUS  = array(
		'invoice.partially_paid',
		'invoice.late_paid',
		'invoice.exception_payment',
	);
	private const REORG_EVENT_STATUS   = array(
		'invoice.reverted',
		'payment.orphaned',
	);

	/**
	 * @param array<string, mixed> $headers
	 * @param array<string, mixed> $gatewayParams
	 * @return array<string, mixed>
	 */
	public static function handle(
		string $rawBody,
		array $headers,
		array $gatewayParams,
		Client $client,
		WhmcsAdapterInterface $adapter,
		?int $now = null
	): array {
		$secret        = (string) ( $gatewayParams['webhookSecret'] ?? '' );
		$tolerance     = isset( $gatewayParams['webhookTolerance'] ) ? max( 0, (int) $gatewayParams['webhookTolerance'] ) : 300;
		$allowLegacyV1 = self::isTruthy( $gatewayParams['allowLegacyV1'] ?? false );

		try {
			$verified = WebhookVerifier::verify(
				$rawBody,
				$headers,
				$secret,
				$tolerance,
				$allowLegacyV1,
				$now
			);
		} catch ( WebhookException $e ) {
			return array(
				'http_status' => 400,
				'status'      => 'rejected',
				'error'       => $e->getMessage(),
			);
		}

		$payload            = $verified['payload'];
		$event              = $verified['event'];
		$ghostbillInvoiceId = self::extractGhostBillInvoiceId( $payload );

		if ( '' === $ghostbillInvoiceId ) {
			return array(
				'http_status' => 200,
				'status'      => 'ignored',
				'reason'      => 'no_invoice_id',
				'event'       => $event,
			);
		}

		try {
			Client::safePathSegment( $ghostbillInvoiceId );
			$authInvoice = $client->getInvoice( $ghostbillInvoiceId );
		} catch ( ApiException $e ) {
			return array(
				'http_status' => 400,
				'status'      => 'rejected',
				'error'       => $e->getMessage(),
			);
		}

		$metadata = is_array( $authInvoice['metadata'] ?? null ) ? $authInvoice['metadata'] : array();
		if ( 'whmcs' !== (string) ( $metadata['source'] ?? '' ) ) {
			return array(
				'http_status' => 200,
				'status'      => 'ignored',
				'reason'      => 'non_whmcs_invoice',
				'event'       => $event,
				'invoice_id'  => $ghostbillInvoiceId,
			);
		}

		$whmcsInvoiceId = isset( $metadata['whmcs_invoice_id'] ) ? (int) $metadata['whmcs_invoice_id'] : 0;
		if ( $whmcsInvoiceId <= 0 || ! $adapter->invoiceExists( $whmcsInvoiceId ) ) {
			return array(
				'http_status' => 200,
				'status'      => 'ignored',
				'reason'      => 'whmcs_invoice_not_found',
				'event'       => $event,
				'invoice_id'  => $ghostbillInvoiceId,
			);
		}

		$payment      = is_array( $payload['payment'] ?? null ) ? $payload['payment'] : array();
		$txHash       = isset( $payment['tx_hash'] ) && is_string( $payment['tx_hash'] ) ? trim( $payment['tx_hash'] ) : '';
		$txId         = '' !== $txHash ? $txHash : $ghostbillInvoiceId;
		$authStatus   = strtolower( (string) ( $authInvoice['status'] ?? '' ) );
		$creditAmount = isset( $metadata['whmcs_amount'] ) && is_numeric( $metadata['whmcs_amount'] )
			? (float) $metadata['whmcs_amount']
			: 0.0;

		$logPayload = array(
			'event'                => $event,
			'delivery_id'          => $verified['delivery_id'],
			'ghostbill_invoice_id' => $ghostbillInvoiceId,
			'whmcs_invoice_id'     => $whmcsInvoiceId,
			'tx_hash'              => $txHash,
			'amount_xmr'           => (string) ( $authInvoice['amount_xmr'] ?? '' ),
			'authoritative_status' => $authStatus,
		);

		if ( 'payment.detected' === $event ) {
			$adapter->logTransaction( self::GATEWAY_NAME, $logPayload, 'Mempool Detected (Awaiting Confirmations)' );
			return array(
				'http_status'      => 200,
				'status'           => 'processed',
				'action'           => 'mempool_noted',
				'event'            => $event,
				'whmcs_invoice_id' => $whmcsInvoiceId,
			);
		}

		if ( 'payment.confirmed' === $event ) {
			$adapter->logTransaction( self::GATEWAY_NAME, $logPayload, 'Confirmed' );
			return array(
				'http_status'      => 200,
				'status'           => 'processed',
				'action'           => 'confirmation_logged',
				'event'            => $event,
				'whmcs_invoice_id' => $whmcsInvoiceId,
			);
		}

		if ( 'invoice.paid' === $event || 'invoice.overpaid' === $event ) {
			if ( ! in_array( $authStatus, self::PAID_AUTH_STATUSES, true ) ) {
				$adapter->logTransaction( self::GATEWAY_NAME, $logPayload, 'Ignored (Unpaid Authoritative Status)' );
				return array(
					'http_status'      => 200,
					'status'           => 'ignored',
					'reason'           => 'status_mismatch',
					'event'            => $event,
					'whmcs_invoice_id' => $whmcsInvoiceId,
				);
			}

			if ( $adapter->transactionExists( $txId ) ) {
				return array(
					'http_status'      => 200,
					'status'           => 'duplicate',
					'event'            => $event,
					'transaction_id'   => $txId,
					'whmcs_invoice_id' => $whmcsInvoiceId,
				);
			}

			if ( $creditAmount <= 0.0 ) {
				return array(
					'http_status' => 400,
					'status'      => 'rejected',
					'error'       => 'Missing positive authoritative WHMCS invoice amount in metadata.',
				);
			}

			$adapter->addInvoicePayment(
				$whmcsInvoiceId,
				$txId,
				$creditAmount,
				0.0,
				self::GATEWAY_MODULE
			);

			$label = 'invoice.overpaid' === $event ? 'Overpaid (Verify Surplus)' : 'Paid';
			$adapter->logTransaction( self::GATEWAY_NAME, $logPayload, $label );

			return array(
				'http_status'      => 200,
				'status'           => 'processed',
				'action'           => 'payment_credited',
				'event'            => $event,
				'transaction_id'   => $txId,
				'credited_amount'  => $creditAmount,
				'whmcs_invoice_id' => $whmcsInvoiceId,
			);
		}

		if ( in_array( $event, self::REVIEW_EVENT_STATUS, true ) ) {
			$adapter->logTransaction( self::GATEWAY_NAME, $logPayload, 'Manual Review Required (' . $event . ')' );
			$adapter->appendInvoiceNote(
				$whmcsInvoiceId,
				sprintf( 'GhostBill notice (%s): Invoice %s requires manual billing review.', $event, $ghostbillInvoiceId )
			);
			return array(
				'http_status'      => 200,
				'status'           => 'processed',
				'action'           => 'review_flagged',
				'event'            => $event,
				'whmcs_invoice_id' => $whmcsInvoiceId,
			);
		}

		if ( 'invoice.expired' === $event ) {
			$adapter->logTransaction( self::GATEWAY_NAME, $logPayload, 'Expired' );
			return array(
				'http_status'      => 200,
				'status'           => 'processed',
				'action'           => 'expiry_logged',
				'event'            => $event,
				'whmcs_invoice_id' => $whmcsInvoiceId,
			);
		}

		if ( in_array( $event, self::REORG_EVENT_STATUS, true ) ) {
			$adapter->logTransaction( self::GATEWAY_NAME, $logPayload, 'REORG ALERT (' . $event . ')' );
			$adapter->appendInvoiceNote(
				$whmcsInvoiceId,
				sprintf(
					'GhostBill REORG ALERT (%s): Chain reorganization or orphaned tx on invoice %s (tx: %s). Halt service provisioning immediately.',
					$event,
					$ghostbillInvoiceId,
					'' !== $txHash ? $txHash : 'n/a'
				)
			);
			return array(
				'http_status'      => 200,
				'status'           => 'processed',
				'action'           => 'reorg_alert_logged',
				'event'            => $event,
				'whmcs_invoice_id' => $whmcsInvoiceId,
			);
		}

		return array(
			'http_status' => 200,
			'status'      => 'ignored',
			'reason'      => 'unhandled_event',
			'event'       => $event,
		);
	}

	/**
	 * @param array<string, mixed> $payload
	 */
	private static function extractGhostBillInvoiceId( array $payload ): string {
		if ( isset( $payload['invoice']['id'] ) && is_string( $payload['invoice']['id'] ) ) {
			return trim( $payload['invoice']['id'] );
		}
		if ( isset( $payload['payment']['invoice_id'] ) && is_string( $payload['payment']['invoice_id'] ) ) {
			return trim( $payload['payment']['invoice_id'] );
		}
		if ( isset( $payload['invoice_id'] ) && is_string( $payload['invoice_id'] ) ) {
			return trim( $payload['invoice_id'] );
		}
		return '';
	}

	/**
	 * @param mixed $val
	 */
	private static function isTruthy( $val ): bool {
		if ( is_bool( $val ) ) {
			return $val;
		}
		$norm = strtolower( trim( (string) $val ) );
		return in_array( $norm, array( 'on', 'yes', 'true', '1' ), true );
	}
}
