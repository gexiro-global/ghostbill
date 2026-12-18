<?php
/**
 * Constant-time HMAC-SHA256 webhook signature and replay verifier.
 *
 * @package GhostBill\Whmcs
 */

namespace GhostBill\Whmcs;

use DateTimeImmutable;
use Exception;
use JsonException;

class WebhookVerifier {
	/**
	 * Verify raw webhook bytes, headers, signature, timestamp tolerance, and JSON body.
	 *
	 * @param array<string, mixed> $headers
	 * @return array{event: string, delivery_id: string, timestamp: string, version: string, payload: array<string, mixed>}
	 */
	public static function verify(
		string $rawBody,
		array $headers,
		string $secret,
		int $toleranceSeconds = 300,
		bool $allowLegacyV1 = false,
		?int $now = null
	): array {
		if ( '' === $secret ) {
			throw new WebhookException( 'Webhook secret is not configured.' );
		}

		if ( '' === $rawBody ) {
			throw new WebhookException( 'Empty webhook request body.' );
		}

		$normalized = self::normalizeHeaders( $headers );
		$signature  = strtolower( trim( $normalized['x-ghostbill-signature'] ?? '' ) );
		$version    = strtolower( trim( $normalized['x-ghostbill-signature-version'] ?? '' ) );
		$timestamp  = trim( $normalized['x-ghostbill-timestamp'] ?? '' );
		$deliveryId = trim( $normalized['x-ghostbill-delivery-id'] ?? '' );
		$eventHdr   = trim( $normalized['x-ghostbill-event-type'] ?? '' );

		if ( '' === $signature || ! preg_match( '/^[0-9a-f]{64}$/', $signature ) ) {
			throw new WebhookException( 'Missing or malformed X-GhostBill-Signature header.' );
		}

		if ( 'v1' === $version ) {
			if ( ! $allowLegacyV1 ) {
				throw new WebhookException( 'Legacy v1 webhook signatures are disabled.' );
			}
			$expected = strtolower( hash_hmac( 'sha256', $rawBody, $secret ) );
			if ( ! hash_equals( $expected, $signature ) ) {
				throw new WebhookException( 'Invalid v1 webhook signature.' );
			}
			$effectiveVersion = 'v1';
		} else {
			if ( '' !== $version && 'v2' !== $version ) {
				throw new WebhookException( 'Unsupported webhook signature version.' );
			}
			if ( '' === $timestamp || '' === $deliveryId ) {
				throw new WebhookException( 'Missing required v2 webhook timestamp or delivery ID header.' );
			}

			$tsUnix = self::parseTimestamp( $timestamp );
			if ( $toleranceSeconds > 0 ) {
				$current = null !== $now ? $now : time();
				if ( abs( $current - $tsUnix ) > $toleranceSeconds ) {
					throw new WebhookException( 'Webhook timestamp outside allowed replay window.' );
				}
			}

			$signedMessage = $timestamp . '.' . $deliveryId . '.' . $rawBody;
			$expected      = strtolower( hash_hmac( 'sha256', $signedMessage, $secret ) );
			if ( ! hash_equals( $expected, $signature ) ) {
				throw new WebhookException( 'Invalid v2 webhook signature.' );
			}
			$effectiveVersion = 'v2';
		}

		try {
			$payload = json_decode( $rawBody, true, 512, JSON_THROW_ON_ERROR );
		} catch ( JsonException $e ) {
			throw new WebhookException( 'Invalid JSON webhook payload.', 0, $e );
		}

		if ( ! is_array( $payload ) ) {
			throw new WebhookException( 'Webhook JSON payload must be an object.' );
		}

		$payloadEvent = isset( $payload['event'] ) && is_string( $payload['event'] ) ? trim( $payload['event'] ) : '';
		if ( '' !== $eventHdr && '' !== $payloadEvent && $eventHdr !== $payloadEvent ) {
			throw new WebhookException( 'Webhook header event type does not match JSON payload event.' );
		}

		$event = '' !== $eventHdr ? $eventHdr : $payloadEvent;
		if ( '' === $event ) {
			throw new WebhookException( 'Missing webhook event type.' );
		}

		if ( '' === $deliveryId && '' !== ( $normalized['x-ghostbill-event-id'] ?? '' ) ) {
			$deliveryId = trim( $normalized['x-ghostbill-event-id'] );
		}

		return array(
			'event'       => $event,
			'delivery_id' => $deliveryId,
			'timestamp'   => $timestamp,
			'version'     => $effectiveVersion,
			'payload'     => $payload,
		);
	}

	/**
	 * Normalize headers from Apache, Nginx, FastCGI, or $_SERVER['HTTP_*'].
	 *
	 * @param array<string, mixed> $headers
	 * @return array<string, string>
	 */
	public static function normalizeHeaders( array $headers ): array {
		$out = array();
		foreach ( $headers as $name => $value ) {
			$key = str_replace( '_', '-', strtolower( trim( (string) $name ) ) );
			if ( str_starts_with( $key, 'http-' ) ) {
				$key = substr( $key, 5 );
			}
			if ( is_array( $value ) ) {
				$first       = reset( $value );
				$out[ $key ] = false !== $first ? (string) $first : '';
			} else {
				$out[ $key ] = (string) $value;
			}
		}
		return $out;
	}

	/**
	 * Extract HTTP_* headers cleanly from $_SERVER when getallheaders() is unavailable.
	 *
	 * @param array<string, mixed> $server
	 * @return array<string, string>
	 */
	public static function collectServerHeaders( array $server ): array {
		$headers = array();
		foreach ( $server as $k => $v ) {
			if ( ! is_string( $k ) || ! is_scalar( $v ) ) {
				continue;
			}
			if ( str_starts_with( $k, 'HTTP_' ) ) {
				$headers[ substr( $k, 5 ) ] = (string) $v;
			}
		}
		return $headers;
	}

	private static function parseTimestamp( string $timestamp ): int {
		if ( preg_match( '/^\d+$/', $timestamp ) ) {
			return (int) $timestamp;
		}
		try {
			$dt = new DateTimeImmutable( $timestamp );
			return $dt->getTimestamp();
		} catch ( Exception $e ) {
			throw new WebhookException( 'Invalid X-GhostBill-Timestamp format.', 0, $e );
		}
	}
}
