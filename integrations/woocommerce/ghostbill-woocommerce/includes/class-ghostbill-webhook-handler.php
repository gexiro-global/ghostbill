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
				'permission_callback' => '__return_true',
			)
		);
	}

	/**
	 * Handle incoming REST POST from GhostBill webhook worker.
	 */
	public static function handle_rest_request( WP_REST_Request $request ): WP_REST_Response {
		$settings        = get_option( 'woocommerce_ghostbill_settings', array() );
		$secret          = isset( $settings['webhook_secret'] ) ? (string) $settings['webhook_secret'] : '';
		$tolerance       = isset( $settings['webhook_tolerance'] ) ? (int) $settings['webhook_tolerance'] : 300;
		$allow_legacy_v1 = isset( $settings['allow_legacy_v1'] ) && 'yes' === $settings['allow_legacy_v1'];
		$debug_log       = isset( $settings['debug_log'] ) && 'yes' === $settings['debug_log'];

		$raw_body = $request->get_body();
		$headers  = $request->get_headers();

		try {
			$verified = GhostBill_Webhook_Verifier::verify(
				$raw_body,
				$headers,
				$secret,
				max( 0, $tolerance ),
				$allow_legacy_v1
			);
		} catch ( GhostBill_Webhook_Exception $e ) {
			self::log( $debug_log, 'warning', 'Webhook rejected: ' . $e->getMessage() );
			return new WP_REST_Response( array( 'error' => $e->getMessage() ), 400 );
		}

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

		$order = self::find_order_by_invoice_id( $invoice_id );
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

		$result = self::process_verified_event( $order, $verified );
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
	 * @param array<string, mixed> $verified Output from GhostBill_Webhook_Verifier::verify().
	 * @return array<string, mixed>
	 */
	public static function process_verified_event( object $order, array $verified ): array {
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
	 * Find the unique WooCommerce order tied to a GhostBill invoice ID using HPOS-safe CRUD.
	 */
	private static function find_order_by_invoice_id( string $invoice_id ): ?WC_Order {
		if ( ! function_exists( 'wc_get_orders' ) ) {
			return null;
		}

		$orders = wc_get_orders(
			array(
				'limit'      => 1,
				'return'     => 'objects',
				'meta_query' => array(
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
