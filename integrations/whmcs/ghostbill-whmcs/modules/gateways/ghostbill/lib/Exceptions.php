<?php
/**
 * Domain exceptions for GhostBill WHMCS payment gateway module.
 *
 * @package GhostBill\Whmcs
 */

namespace GhostBill\Whmcs;

use RuntimeException;
use Throwable;

class ApiException extends RuntimeException {
	private int $httpStatus;

	public function __construct( string $message, int $httpStatus = 0, ?Throwable $previous = null ) {
		parent::__construct( $message, $httpStatus, $previous );
		$this->httpStatus = $httpStatus;
	}

	public function getHttpStatus(): int {
		return $this->httpStatus;
	}
}

class WebhookException extends RuntimeException {}

class CheckoutException extends RuntimeException {}
