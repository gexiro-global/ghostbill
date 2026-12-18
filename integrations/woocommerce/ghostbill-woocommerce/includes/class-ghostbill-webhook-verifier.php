<?php
/**
 * Constant-time HMAC-SHA256 webhook signature and replay-window verifier.
 *
 * Matches GhostBill backend signing protocol:
 * - v2 (default): HMAC-SHA256(secret, "{timestamp}.{delivery_id}.{raw_body}")
 * - v1 (legacy opt-in): HMAC-SHA256(secret, "{raw_body}")
 *
 * @package GhostBill_WooCommerce
 */

defined( 'ABSPATH' ) || exit;

class GhostBill_Webhook_Exception extends RuntimeException {}

class GhostBill_Webhook_Verifier {
	/**
	 * Verify raw webhook request bytes, headers, signature, timestamp window, and JSON payload.
	 *
	 * @param string               $raw_body          Exact unparsed HTTP request body bytes.
	 * @param array<string, mixed> $headers           Request headers (supports WP REST array-valued & underscore keys).
	 * @param string               $secret            Merchant webhook secret.
	 * @param int                  $tolerance_seconds Replay window in seconds (0 disables age check).
	 * @param bool                 $allow_legacy_v1   Whether explicit v1 signatures are accepted.
	 * @param int|null             $now               Optional Unix timestamp override for deterministic testing.
	 * @return array{event: string, delivery_id: string, timestamp: string, version: string, payload: array<string, mixed>}
	 */
	public static function verify(
		string $raw_body,
		array $headers,
		string $secret,
		int $tolerance_seconds = 300,
		bool $allow_legacy_v1 = false,
		?int $now = null
	): array {
		if ( '' === $secret ) {
			throw new GhostBill_Webhook_Exception( 'Webhook secret is not configured.' );
		}

		if ( '' === $raw_body ) {
			throw new GhostBill_Webhook_Exception( 'Empty webhook request body.' );
		}

		$normalized  = self::normalize_headers( $headers );
		$signature   = strtolower( trim( $normalized['x-ghostbill-signature'] ?? '' ) );
		$version     = strtolower( trim( $normalized['x-ghostbill-signature-version'] ?? '' ) );
		$timestamp   = trim( $normalized['x-ghostbill-timestamp'] ?? '' );
		$delivery_id = trim( $normalized['x-ghostbill-delivery-id'] ?? '' );
		$event_hdr   = trim( $normalized['x-ghostbill-event-type'] ?? '' );

		if ( '' === $signature || ! preg_match( '/^[0-9a-f]{64}$/', $signature ) ) {
			throw new GhostBill_Webhook_Exception( 'Missing or malformed X-GhostBill-Signature header.' );
		}

		if ( 'v1' === $version ) {
			if ( ! $allow_legacy_v1 ) {
				throw new GhostBill_Webhook_Exception( 'Legacy v1 webhook signatures are disabled.' );
			}
			$expected = strtolower( hash_hmac( 'sha256', $raw_body, $secret ) );
			if ( ! hash_equals( $expected, $signature ) ) {
				throw new GhostBill_Webhook_Exception( 'Invalid v1 webhook signature.' );
			}
			$effective_version = 'v1';
		} else {
			if ( '' !== $version && 'v2' !== $version ) {
				throw new GhostBill_Webhook_Exception( 'Unsupported webhook signature version.' );
			}
			if ( '' === $timestamp || '' === $delivery_id ) {
				throw new GhostBill_Webhook_Exception( 'Missing required v2 webhook timestamp or delivery ID header.' );
			}

			$ts_unix = self::parse_timestamp( $timestamp );
			if ( $tolerance_seconds > 0 ) {
				$current = null !== $now ? $now : time();
				if ( abs( $current - $ts_unix ) > $tolerance_seconds ) {
					throw new GhostBill_Webhook_Exception( 'Webhook timestamp outside allowed replay window.' );
				}
			}

			$signed_message = $timestamp . '.' . $delivery_id . '.' . $raw_body;
			$expected       = strtolower( hash_hmac( 'sha256', $signed_message, $secret ) );
			if ( ! hash_equals( $expected, $signature ) ) {
				throw new GhostBill_Webhook_Exception( 'Invalid v2 webhook signature.' );
			}
			$effective_version = 'v2';
		}

		try {
			$payload = json_decode( $raw_body, true, 512, JSON_THROW_ON_ERROR );
		} catch ( JsonException $e ) {
			throw new GhostBill_Webhook_Exception( 'Invalid JSON webhook payload.', 0, $e );
		}

		if ( ! is_array( $payload ) ) {
			throw new GhostBill_Webhook_Exception( 'Webhook JSON payload must be an object.' );
		}

		$payload_event = isset( $payload['event'] ) && is_string( $payload['event'] ) ? trim( $payload['event'] ) : '';
		if ( '' !== $event_hdr && '' !== $payload_event && $event_hdr !== $payload_event ) {
			throw new GhostBill_Webhook_Exception( 'Webhook header event type does not match JSON payload event.' );
		}

		$event = '' !== $event_hdr ? $event_hdr : $payload_event;
		if ( '' === $event ) {
			throw new GhostBill_Webhook_Exception( 'Missing webhook event type.' );
		}

		if ( '' === $delivery_id && '' !== ( $normalized['x-ghostbill-event-id'] ?? '' ) ) {
			$delivery_id = trim( $normalized['x-ghostbill-event-id'] );
		}

		return array(
			'event'       => $event,
			'delivery_id' => $delivery_id,
			'timestamp'   => $timestamp,
			'version'     => $effective_version,
			'payload'     => $payload,
		);
	}

	/**
	 * Normalize headers cleanly across PHP SAPIs and WP_REST_Request::get_headers().
	 *
	 * @param array<string, mixed> $headers
	 * @return array<string, string>
	 */
	public static function normalize_headers( array $headers ): array {
		$out = array();
		foreach ( $headers as $name => $value ) {
			$key = str_replace( '_', '-', strtolower( trim( (string) $name ) ) );
			if ( is_array( $value ) ) {
				$first = reset( $value );
				$out[ $key ] = false !== $first ? (string) $first : '';
			} else {
				$out[ $key ] = (string) $value;
			}
		}
		return $out;
	}

	/**
	 * Parse ISO-8601 UTC or Unix epoch string timestamp to integer seconds.
	 */
	private static function parse_timestamp( string $timestamp ): int {
		if ( preg_match( '/^\d+$/', $timestamp ) ) {
			return (int) $timestamp;
		}
		try {
			$dt = new DateTimeImmutable( $timestamp );
			return $dt->getTimestamp();
		} catch ( Exception $e ) {
			throw new GhostBill_Webhook_Exception( 'Invalid X-GhostBill-Timestamp format.', 0, $e );
		}
	}
}
