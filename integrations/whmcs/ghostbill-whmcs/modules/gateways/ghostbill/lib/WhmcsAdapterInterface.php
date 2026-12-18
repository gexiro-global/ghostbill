<?php
/**
 * Abstraction over WHMCS billing functions so callback processing can be verified
 * both in isolated unit tests and against live WHMCS / SQLite harnesses.
 *
 * @package GhostBill\Whmcs
 */

namespace GhostBill\Whmcs;

interface WhmcsAdapterInterface {
	public function invoiceExists( int $invoiceId ): bool;

	public function transactionExists( string $transactionId ): bool;

	public function addInvoicePayment(
		int $invoiceId,
		string $transactionId,
		float $amount,
		float $fee,
		string $gatewayModule
	): void;

	/**
	 * @param array<string, mixed> $payload
	 */
	public function logTransaction( string $gatewayDisplayName, array $payload, string $statusLabel ): void;

	public function appendInvoiceNote( int $invoiceId, string $note ): void;
}
