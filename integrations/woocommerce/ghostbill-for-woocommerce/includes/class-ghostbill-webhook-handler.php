<?php
/**
 * WordPress REST webhook receiver and idempotent WooCommerce order state machine.
 *
 * Route: POST /wp-json/ghostbill/v1/webhook (or /?rest_route=/ghostbill/v1/webhook)
 *
 * @package GhostBill_WooCommerce
 */

defined( 'ABSPATH' ) || exit;

class GhostBill_Webhook_Handler {
	private const MAX_DELIVERY_HISTORY = 50;

	/**
	 * Register REST route on rest_api_init.
	 */
	public static function register_routes(): void {
		register_rest_route(
			'ghostbill/v1',
			'/webhook',
			array(
				'methods'             => 'POST',
				'callback'            => array( self::class, 'handle_rest_request' ),
				'permission_callback' => array( self::class, 'verify_rest_permission' ),
			)
		);
	}

	/**
	 * Verify HMAC signature and replay window on an incoming REST webhook request.
	 *
	 * @param WP_REST_Request $request Incoming REST request.
	 * @return array{settings: array<string, mixed>, verified: array<string, mixed>}
	 * @throws GhostBill_Webhook_Exception When signature verification fails.
	 */
	private static function verify_incoming_rest_request( WP_REST_Request $request ): array {
		$settings        = get_option( 'woocommerce_ghostbill_settings', array() );
		if ( ! is_array( $settings ) ) {
			$settings = array();
		}
		$secret          = isset( $settings['webhook_secret'] ) ? (string) $settings['webhook_secret'] : '';
		$tolerance       = isset( $settings['webhook_tolerance'] ) ? (int) $settings['webhook_tolerance'] : 300;
		$allow_legacy_v1 = isset( $settings['allow_legacy_v1'] ) && 'yes' === $settings['allow_legacy_v1'];

		$verified = GhostBill_Webhook_Verifier::verify(
			$request->get_body(),
			$request->get_headers(),
			$secret,
			max( 0, $tolerance ),
			$allow_legacy_v1
		);

		return array(
			'settings' => $settings,
			'verified' => $verified,
		);
	}

	/**
	 * REST API permission_callback enforcing HMAC-SHA256 webhook authentication.
	 *
	 * @param WP_REST_Request $request Incoming REST request.
	 * @return bool|WP_Error True if signature passes; WP_Error(401) otherwise.
	 */
	public static function verify_rest_permission( WP_REST_Request $request ) {
		try {
			self::verify_incoming_rest_request( $request );
			return true;
		} catch ( GhostBill_Webhook_Exception $e ) {
			$settings  = get_option( 'woocommerce_ghostbill_settings', array() );
			$debug_log = is_array( $settings ) && isset( $settings['debug_log'] ) && 'yes' === $settings['debug_log'];
			self::log( $debug_log, 'warning', 'Webhook auth rejected: ' . $e->getMessage() );
			return new WP_Error( 'ghostbill_invalid_signature', 'Invalid webhook signature.', array( 'status' => 401 ) );
		}
	}

	/**
	 * Handle incoming REST POST from GhostBill webhook worker.
	 */
	public static function handle_rest_request( WP_REST_Request $request ): WP_REST_Response {
		try {
			$checked = self::verify_incoming_rest_request( $request );
		} catch ( GhostBill_Webhook_Exception $e ) {
			$settings  = get_option( 'woocommerce_ghostbill_settings', array() );
			$debug_log = is_array( $settings ) && isset( $settings['debug_log'] ) && 'yes' === $settings['debug_log'];
			self::log( $debug_log, 'warning', 'Webhook rejected: ' . $e->getMessage() );
			return new WP_REST_Response( array( 'error' => $e->getMessage() ), 400 );
		}

		$settings  = $checked['settings'];
		$verified  = $checked['verified'];
		$debug_log = isset( $settings['debug_log'] ) && 'yes' === $settings['debug_log'];

		$payload    = $verified['payload'];
		$invoice_id = self::extract_invoice_id( $payload );
		if ( '' === $invoice_id ) {
			return new WP_REST_Response(
				array(
					'status' => 'ignored',
					'reason' => 'no_invoice_id',
				),
				200
			);
		}

		try {
			GhostBill_API_Client::safe_path_segment( $invoice_id );
		} catch ( GhostBill_API_Exception $e ) {
			return new WP_REST_Response( array( 'error' => 'Invalid invoice identifier in webhook.' ), 400 );
		}

		$order = self::find_order_by_invoice_id( $invoice_id, $payload );
		if ( null === $order ) {
			return new WP_REST_Response(
				array(
					'status'     => 'ignored',
					'reason'     => 'order_not_found',
					'invoice_id' => $invoice_id,
				),
				200
			);
		}

		$invoice_verifier = null;
		$api_base_url     = isset( $settings['api_base_url'] ) ? trim( (string) $settings['api_base_url'] ) : '';
		$api_key          = isset( $settings['api_key'] ) ? trim( (string) $settings['api_key'] ) : '';
		if ( '' !== $api_base_url && '' !== $api_key ) {
			$client           = new GhostBill_API_Client( $api_base_url, $api_key );
			$invoice_verifier = static fn( string $id ): array => $client->get_invoice( $id );
		}

		try {
			$result = self::process_verified_event( $order, $verified, $invoice_verifier );
		} catch ( GhostBill_API_Exception $e ) {
			self::log( $debug_log, 'warning', 'Authoritative invoice verification failed: ' . $e->getMessage() );
			$status_code = $e->get_http_status() >= 400 && $e->get_http_status() < 500 ? 409 : 502;
			return new WP_REST_Response( array( 'error' => 'Authoritative invoice verification failed.' ), $status_code );
		}
		self::log(
			$debug_log,
			'info',
			sprintf(
				'Webhook %s (%s) -> order #%s [%s]',
				$verified['event'],
				$invoice_id,
				(string) $order->get_id(),
				$result['status']
			)
		);

		return new WP_REST_Response( $result, 200 );
	}

	/**
	 * Apply a signature-verified GhostBill webhook event to a WooCommerce order (or test double).
	 *
	 * @param object               $order
	 * @param array<string, mixed> $verified         Output from GhostBill_Webhook_Verifier::verify().
	 * @param callable|null        $invoice_verifier Optional authoritative invoice fetcher fn(string $invoice_id): array.
	 * @return array<string, mixed>
	 */
	public static function process_verified_event(
		object $order,
		array $verified,
		?callable $invoice_verifier = null
	): array {
		$event       = (string) ( $verified['event'] ?? '' );
		$delivery_id = (string) ( $verified['delivery_id'] ?? '' );
		$payload     = is_array( $verified['payload'] ?? null ) ? $verified['payload'] : array();

		$processed = $order->get_meta( '_ghostbill_processed_deliveries' );
		if ( ! is_array( $processed ) ) {
			$processed = array();
		}

		if ( '' !== $delivery_id && in_array( $delivery_id, $processed, true ) ) {
			return array(
				'status'      => 'duplicate',
				'event'       => $event,
				'delivery_id' => $delivery_id,
				'order_id'    => $order->get_id(),
			);
		}

		$payment    = is_array( $payload['payment'] ?? null ) ? $payload['payment'] : array();
		$invoice    = is_array( $payload['invoice'] ?? null ) ? $payload['invoice'] : array();
		$tx_hash    = isset( $payment['tx_hash'] ) && is_string( $payment['tx_hash'] ) ? $payment['tx_hash'] : '';
		$confs      = isset( $payment['confirmations'] ) ? (int) $payment['confirmations'] : 0;
		$invoice_id = (string) ( $invoice['id'] ?? $payment['invoice_id'] ?? $payload['invoice_id'] ?? '' );

		if ( '' !== $tx_hash ) {
			$order->update_meta_data( '_ghostbill_tx_hash', $tx_hash );
		}

		$outcome = 'processed';

		switch ( $event ) {
			case 'payment.detected':
				$order->add_order_note(
					sprintf(
						'GhostBill: Monero transaction detected in mempool (%s). Awaiting blockchain confirmations before fulfillment.',
						'' !== $tx_hash ? $tx_hash : 'pending'
					)
				);
				break;

			case 'payment.confirmed':
				$order->add_order_note(
					sprintf(
						'GhostBill: Monero payment reached %d confirmations (tx: %s).',
						$confs,
						'' !== $tx_hash ? $tx_hash : 'n/a'
					)
				);
				break;

			case 'invoice.paid':
				if ( null !== $invoice_verifier ) {
					self::assert_authoritative_paid_invoice( $order, $invoice_id, $invoice_verifier );
				}
				if ( ! $order->is_paid() ) {
					$order->payment_complete( '' !== $tx_hash ? $tx_hash : $invoice_id );
				}
				$order->add_order_note(
					sprintf(
						'GhostBill: Invoice %s paid in full (tx: %s).',
						$invoice_id,
						'' !== $tx_hash ? $tx_hash : 'recorded'
					)
				);
				break;

			case 'invoice.overpaid':
				if ( null !== $invoice_verifier ) {
					self::assert_authoritative_paid_invoice( $order, $invoice_id, $invoice_verifier );
				}
				if ( ! $order->is_paid() ) {
					$order->payment_complete( '' !== $tx_hash ? $tx_hash : $invoice_id );
				}
				$order->add_order_note(
					sprintf(
						'GhostBill: Invoice %s was overpaid (tx: %s). Verify surplus refund policy if applicable.',
						$invoice_id,
						'' !== $tx_hash ? $tx_hash : 'recorded'
					)
				);
				break;

			case 'invoice.partially_paid':
				if ( ! $order->is_paid() ) {
					$order->update_status(
						'on-hold',
						sprintf( 'GhostBill: Partial payment received on invoice %s. Manual review required before fulfillment.', $invoice_id )
					);
				} else {
					$order->add_order_note( sprintf( 'GhostBill: Received partially_paid webhook for already-paid invoice %s.', $invoice_id ) );
				}
				break;

			case 'invoice.late_paid':
				if ( ! $order->is_paid() ) {
					$order->update_status(
						'on-hold',
						sprintf( 'GhostBill: Late payment received after invoice %s expiration. Review rate/stock before fulfilling.', $invoice_id )
					);
				} else {
					$order->add_order_note( sprintf( 'GhostBill: Late payment event logged on invoice %s.', $invoice_id ) );
				}
				break;

			case 'invoice.exception_payment':
				$order->update_status(
					'on-hold',
					sprintf( 'GhostBill EXCEPTION: Payment received for cancelled invoice %s (tx: %s).', $invoice_id, '' !== $tx_hash ? $tx_hash : 'n/a' )
				);
				break;

			case 'invoice.expired':
				if ( 'pending' === (string) $order->get_status() ) {
					$order->update_status(
						'cancelled',
						sprintf( 'GhostBill: Monero invoice %s expired without payment.', $invoice_id )
					);
				} else {
					$order->add_order_note(
						sprintf(
							'GhostBill: Invoice %s expired notice ignored because order status is %s.',
							$invoice_id,
							(string) $order->get_status()
						)
					);
				}
				break;

			case 'invoice.reverted':
			case 'payment.orphaned':
				$order->update_status(
					'on-hold',
					sprintf(
						'GhostBill REORG ALERT (%s): Chain reorganization or orphaned transaction on invoice %s (tx: %s). Halt fulfillment until re-confirmed.',
						$event,
						$invoice_id,
						'' !== $tx_hash ? $tx_hash : 'n/a'
					)
				);
				break;

			default:
				$outcome = 'ignored';
				break;
		}

		if ( '' !== $delivery_id ) {
			$processed[] = $delivery_id;
			if ( count( $processed ) > self::MAX_DELIVERY_HISTORY ) {
				$processed = array_slice( $processed, -self::MAX_DELIVERY_HISTORY );
			}
			$order->update_meta_data( '_ghostbill_processed_deliveries', array_values( $processed ) );
		}

		$order->update_meta_data( '_ghostbill_last_event', $event );
		$order->save();

		return array(
			'status'      => $outcome,
			'event'       => $event,
			'delivery_id' => $delivery_id,
			'order_id'    => $order->get_id(),
			'order_state' => $order->get_status(),
		);
	}

	/**
	 * Verify remote GhostBill invoice state and atomic amount before order fulfillment.
	 */
	private static function assert_authoritative_paid_invoice(
		object $order,
		string $invoice_id,
		callable $invoice_verifier
	): void {
		if ( '' === $invoice_id ) {
			throw new GhostBill_API_Exception( 'Missing invoice identifier for authoritative check.', 400 );
		}
		$remote = $invoice_verifier( $invoice_id );
		if ( ! is_array( $remote ) || (string) ( $remote['id'] ?? $invoice_id ) !== $invoice_id ) {
			throw new GhostBill_API_Exception( 'Authoritative invoice identifier mismatch.', 409 );
		}
		$remote_status = (string) ( $remote['status'] ?? '' );
		if ( ! in_array( $remote_status, array( 'paid', 'overpaid' ), true ) ) {
			throw new GhostBill_API_Exception( 'Authoritative invoice status is not settled: ' . esc_html( $remote_status ), 409 );
		}
		$expected_atomic = (string) $order->get_meta( '_ghostbill_amount_atomic' );
		if ( '' !== $expected_atomic && isset( $remote['amount_atomic'] ) && (int) $remote['amount_atomic'] < (int) $expected_atomic ) {
			throw new GhostBill_API_Exception( 'Authoritative invoice atomic amount is lower than order expectation.', 409 );
		}
	}

	/**
	 * Find the unique WooCommerce order tied to a GhostBill invoice ID using HPOS-safe CRUD.
	 *
	 * @param string               $invoice_id GhostBill invoice identifier.
	 * @param array<string, mixed> $payload    Verified webhook payload for O(1) order_id lookup when present.
	 */
	private static function find_order_by_invoice_id( string $invoice_id, array $payload = array() ): ?WC_Order {
		$meta_order_id = '';
		if ( isset( $payload['invoice']['metadata']['order_id'] ) && is_scalar( $payload['invoice']['metadata']['order_id'] ) ) {
			$meta_order_id = trim( (string) $payload['invoice']['metadata']['order_id'] );
		} elseif ( isset( $payload['metadata']['order_id'] ) && is_scalar( $payload['metadata']['order_id'] ) ) {
			$meta_order_id = trim( (string) $payload['metadata']['order_id'] );
		}

		if ( '' !== $meta_order_id && ctype_digit( $meta_order_id ) && function_exists( 'wc_get_order' ) ) {
			$candidate = wc_get_order( absint( $meta_order_id ) );
			if ( $candidate instanceof WC_Order && (string) $candidate->get_meta( '_ghostbill_invoice_id' ) === $invoice_id ) {
				return $candidate;
			}
		}

		if ( ! function_exists( 'wc_get_orders' ) ) {
			return null;
		}

		$orders = wc_get_orders(
			array(
				'limit'      => 1,
				'return'     => 'objects',
				'meta_query' => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Fallback HPOS-safe lookup when webhook metadata omits order_id; bounded to limit=1.
					array(
						'key'     => '_ghostbill_invoice_id',
						'value'   => $invoice_id,
						'compare' => '=',
					),
				),
			)
		);

		if ( empty( $orders ) || ! $orders[0] instanceof WC_Order ) {
			return null;
		}

		$order = $orders[0];
		if ( (string) $order->get_meta( '_ghostbill_invoice_id' ) !== $invoice_id ) {
			return null;
		}

		return $order;
	}

	/**
	 * @param array<string, mixed> $payload
	 */
	private static function extract_invoice_id( array $payload ): string {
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

	private static function log( bool $enabled, string $level, string $message ): void {
		if ( ! $enabled || ! function_exists( 'wc_get_logger' ) ) {
			return;
		}
		wc_get_logger()->log( $level, $message, array( 'source' => 'ghostbill' ) );
	}
}
