<?php
/**
 * Signed checkout launch token helper preventing client-side parameter tampering
 * on viewinvoice.php -> checkout.php submission.
 *
 * @package GhostBill\Whmcs
 */

namespace GhostBill\Whmcs;

class CheckoutSigner {
	private const MAX_TTL_SECONDS = 3600;

	public static function sign(
		string $invoiceId,
		string $amount,
		string $currency,
		int $expires,
		string $secret
	): string {
		if ( '' === $secret ) {
			throw new CheckoutException( 'Gateway secret is not configured for checkout signing.' );
		}
		$message = self::canonicalMessage( $invoiceId, $amount, $currency, $expires );
		return strtolower( hash_hmac( 'sha256', $message, $secret ) );
	}

	public static function verify(
		string $invoiceId,
		string $amount,
		string $currency,
		int $expires,
		string $token,
		string $secret,
		?int $now = null
	): void {
		if ( '' === $secret ) {
			throw new CheckoutException( 'Gateway secret is not configured.' );
		}
		$cleanId = trim( $invoiceId );
		if ( ! preg_match( '/^\d+$/', $cleanId ) || (int) $cleanId <= 0 ) {
			throw new CheckoutException( 'Invalid WHMCS invoice ID.' );
		}
		$cleanAmount = trim( $amount );
		if ( ! preg_match( '/^\d+(?:\.\d{1,8})?$/', $cleanAmount ) || (float) $cleanAmount <= 0.0 ) {
			throw new CheckoutException( 'Invalid checkout amount.' );
		}
		$cleanCurrency = strtoupper( trim( $currency ) );
		if ( ! in_array( $cleanCurrency, array( 'XMR', 'USD', 'EUR' ), true ) ) {
			throw new CheckoutException( 'Unsupported checkout currency.' );
		}

		$current = null !== $now ? $now : time();
		if ( $expires < $current || $expires > ( $current + self::MAX_TTL_SECONDS ) ) {
			throw new CheckoutException( 'Checkout launch token has expired.' );
		}

		$cleanToken = strtolower( trim( $token ) );
		if ( ! preg_match( '/^[0-9a-f]{64}$/', $cleanToken ) ) {
			throw new CheckoutException( 'Malformed checkout launch token.' );
		}

		$expected = self::sign( $cleanId, $cleanAmount, $cleanCurrency, $expires, $secret );
		if ( ! hash_equals( $expected, $cleanToken ) ) {
			throw new CheckoutException( 'Invalid checkout launch token signature.' );
		}
	}

	private static function canonicalMessage(
		string $invoiceId,
		string $amount,
		string $currency,
		int $expires
	): string {
		return implode(
			':',
			array(
				'whmcs-checkout',
				trim( $invoiceId ),
				trim( $amount ),
				strtoupper( trim( $currency ) ),
				(string) $expires,
			)
		);
	}
}
