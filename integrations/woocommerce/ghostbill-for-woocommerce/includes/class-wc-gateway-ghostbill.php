<?php
/**
 * WooCommerce Payment Gateway implementation for GhostBill.
 *
 * @package GhostBill_WooCommerce
 */

defined( 'ABSPATH' ) || exit;

class WC_Gateway_GhostBill extends WC_Payment_Gateway {
	private const SUPPORTED_CURRENCIES = array( 'XMR', 'USD', 'EUR' );

	private string $api_base_url;
	private string $public_checkout_url;
	private string $api_key;
	private string $webhook_secret;
	private string $checkout_mode;
	private int $expires_in;
	private bool $debug_log;

	public function __construct() {
		$this->id                 = 'ghostbill';
		$this->method_title       = __( 'GhostBill (Monero XMR)', 'ghostbill-for-woocommerce' );
		$this->method_description = __( 'Accept non-custodial Monero (XMR) payments directly into your own wallet with 0% transaction fees.', 'ghostbill-for-woocommerce' );
		$this->has_fields         = false;
		$this->supports           = array( 'products' );

		$this->init_form_fields();
		$this->init_settings();

		$this->title               = (string) $this->get_option( 'title', 'Monero (XMR) via GhostBill' );
		$this->description         = (string) $this->get_option( 'description', 'Pay privately in Monero (XMR). Zero intermediaries, instant verification.' );
		$this->api_base_url        = (string) $this->get_option( 'api_base_url', '' );
		$this->public_checkout_url = (string) $this->get_option( 'public_checkout_url', '' );
		$this->api_key             = (string) $this->get_option( 'api_key', '' );
		$this->webhook_secret      = (string) $this->get_option( 'webhook_secret', '' );
		$this->checkout_mode       = (string) $this->get_option( 'checkout_mode', 'hosted' );
		$this->expires_in          = (int) $this->get_option( 'expires_in', 3600 );
		$this->debug_log           = 'yes' === $this->get_option( 'debug_log', 'no' );

		add_action( 'woocommerce_update_options_payment_gateways_' . $this->id, array( $this, 'process_admin_options' ) );
		add_action( 'woocommerce_thankyou_' . $this->id, array( $this, 'thankyou_page' ) );
	}

	/**
	 * Define WooCommerce Payments settings fields.
	 */
	public function init_form_fields(): void {
		$this->form_fields = array(
			'enabled'             => array(
				'title'   => __( 'Enable/Disable', 'ghostbill-for-woocommerce' ),
				'type'    => 'checkbox',
				'label'   => __( 'Enable GhostBill Monero (XMR) payments', 'ghostbill-for-woocommerce' ),
				'default' => 'no',
			),
			'title'               => array(
				'title'       => __( 'Checkout Title', 'ghostbill-for-woocommerce' ),
				'type'        => 'text',
				'description' => __( 'Payment method title shown to customers during checkout.', 'ghostbill-for-woocommerce' ),
				'default'     => __( 'Monero (XMR)', 'ghostbill-for-woocommerce' ),
				'desc_tip'    => true,
			),
			'description'         => array(
				'title'       => __( 'Checkout Description', 'ghostbill-for-woocommerce' ),
				'type'        => 'textarea',
				'description' => __( 'Shown beneath the payment method radio option at checkout.', 'ghostbill-for-woocommerce' ),
				'default'     => __( 'Pay privately in Monero (XMR) directly to merchant subaddress. Zero custody, 0% gateway fees.', 'ghostbill-for-woocommerce' ),
				'desc_tip'    => true,
			),
			'api_base_url'        => array(
				'title'       => __( 'GhostBill API Base URL', 'ghostbill-for-woocommerce' ),
				'type'        => 'text',
				'description' => __( 'Server-to-server GhostBill URL (https://..., internal Docker URL, or local Tor proxy endpoint) used by PHP to fetch rates and create invoices.', 'ghostbill-for-woocommerce' ),
				'placeholder' => 'https://pay.example.com',
				'desc_tip'    => true,
			),
			'public_checkout_url' => array(
				'title'       => __( 'Public Checkout Base URL', 'ghostbill-for-woocommerce' ),
				'type'        => 'text',
				'description' => __( 'Optional browser-facing GhostBill base URL for Hosted Checkout /pay/{id}. Defaults to API Base URL when left blank.', 'ghostbill-for-woocommerce' ),
				'placeholder' => 'https://pay.example.com',
				'desc_tip'    => true,
			),
			'api_key'             => array(
				'title'       => __( 'Merchant API Key', 'ghostbill-for-woocommerce' ),
				'type'        => 'password',
				'description' => __( 'Your GhostBill API key (gb_live_... or gb_test_...). Stored in WordPress options (wp_options) and readable by site administrators or database access; restrict access to production credentials.', 'ghostbill-for-woocommerce' ),
				'desc_tip'    => true,
			),
			'webhook_secret'      => array(
				'title'       => __( 'Webhook Signing Secret', 'ghostbill-for-woocommerce' ),
				'type'        => 'password',
				'description' => __( 'Merchant webhook_secret from POST /v1/merchants or dashboard, used to verify X-GhostBill-Signature (HMAC-SHA256).', 'ghostbill-for-woocommerce' ),
				'desc_tip'    => true,
			),
			'checkout_mode'       => array(
				'title'       => __( 'Checkout Presentation', 'ghostbill-for-woocommerce' ),
				'type'        => 'select',
				'default'     => 'hosted',
				'options'     => array(
					'hosted' => __( 'Redirect to GhostBill Hosted Pay Page (/pay/{id}) with live SSE QR', 'ghostbill-for-woocommerce' ),
					'inline' => __( 'Inline Monero subaddress panel on WooCommerce Order Received page', 'ghostbill-for-woocommerce' ),
				),
				'desc_tip'    => true,
			),
			'expires_in'          => array(
				'title'       => __( 'Invoice Expiry (Seconds)', 'ghostbill-for-woocommerce' ),
				'type'        => 'number',
				'default'     => '3600',
				'custom_attributes' => array(
					'min' => GhostBill_API_Client::MIN_EXPIRES_IN,
					'max' => GhostBill_API_Client::MAX_EXPIRES_IN,
				),
				'description' => __( 'Allowed range: 600 to 86400 seconds (default 3600 = 1 hour).', 'ghostbill-for-woocommerce' ),
				'desc_tip'    => true,
			),
			'webhook_tolerance'   => array(
				'title'       => __( 'Webhook Replay Window (Seconds)', 'ghostbill-for-woocommerce' ),
				'type'        => 'number',
				'default'     => '300',
				'custom_attributes' => array(
					'min' => 30,
					'max' => 3600,
				),
				'description' => __( 'Maximum allowed clock/delivery age on v2 webhook timestamps (default 300s).', 'ghostbill-for-woocommerce' ),
				'desc_tip'    => true,
			),
			'allow_legacy_v1'     => array(
				'title'   => __( 'Legacy Webhook v1', 'ghostbill-for-woocommerce' ),
				'type'    => 'checkbox',
				'label'   => __( 'Accept legacy v1 HMAC signatures (only needed for old GhostBill nodes; keep disabled in production)', 'ghostbill-for-woocommerce' ),
				'default' => 'no',
			),
			'debug_log'           => array(
				'title'   => __( 'Debug Logging', 'ghostbill-for-woocommerce' ),
				'type'    => 'checkbox',
				'label'   => __( 'Write sanitized GhostBill gateway diagnostics to WooCommerce Status Logs', 'ghostbill-for-woocommerce' ),
				'default' => 'no',
			),
		);
	}

	/**
	 * Render admin settings page along with computed REST webhook endpoint URL.
	 */
	public function admin_options(): void {
		$webhook_url = function_exists( 'rest_url' )
			? rest_url( 'ghostbill/v1/webhook' )
			: home_url( '/?rest_route=/ghostbill/v1/webhook' );

		echo '<div class="notice notice-info inline" style="margin:12px 0;padding:12px;">';
		echo '<p><strong>' . esc_html__( 'GhostBill Webhook URL:', 'ghostbill-for-woocommerce' ) . '</strong> ';
		echo '<code>' . esc_html( $webhook_url ) . '</code></p>';
		echo '<p>' . esc_html__( 'Set this URL in your GhostBill merchant configuration (PATCH /v1/merchants/me or Merchant Dashboard). Store currency must be XMR, USD, or EUR.', 'ghostbill-for-woocommerce' ) . '</p>';
		echo '</div>';

		parent::admin_options();
	}

	/**
	 * Ensure gateway is shown only when properly configured and store currency is supported.
	 */
	public function is_available(): bool {
		if ( ! parent::is_available() ) {
			return false;
		}
		if ( '' === trim( $this->api_base_url ) || '' === trim( $this->api_key ) ) {
			return false;
		}
		$currency = function_exists( 'get_woocommerce_currency' ) ? strtoupper( (string) get_woocommerce_currency() ) : '';
		return in_array( $currency, self::SUPPORTED_CURRENCIES, true );
	}

	/**
	 * Return true only if an existing active GhostBill invoice matches the order's current total and currency.
	 */
	public static function can_reuse_existing_invoice( object $order, ?int $now = null ): bool {
		$existing_id       = (string) $order->get_meta( '_ghostbill_invoice_id' );
		$existing_expires  = (string) $order->get_meta( '_ghostbill_expires_at' );
		$existing_total    = (string) $order->get_meta( '_ghostbill_order_total' );
		$existing_currency = strtoupper( (string) $order->get_meta( '_ghostbill_order_currency' ) );
		if ( '' === $existing_id || '' === $existing_expires || '' === $existing_total || '' === $existing_currency ) {
			return false;
		}
		$exp_ts = strtotime( $existing_expires );
		if ( false === $exp_ts || $exp_ts <= ( ( $now ?? time() ) + 60 ) ) {
			return false;
		}
		$current_currency = strtoupper( (string) $order->get_currency() );
		$current_total    = (string) $order->get_total();
		return $existing_total === $current_total && $existing_currency === $current_currency;
	}

	/**
	 * Create a GhostBill invoice for the order (reusing existing active invoice only when total/currency match).
	 *
	 * @param int $order_id
	 * @return array{result: string, redirect?: string}
	 */
	public function process_payment( $order_id ): array {
		$order = wc_get_order( $order_id );
		if ( ! $order instanceof WC_Order ) {
			if ( function_exists( 'wc_add_notice' ) ) {
				wc_add_notice( __( 'Unable to locate order for Monero payment.', 'ghostbill-for-woocommerce' ), 'error' );
			}
			return array( 'result' => 'failure' );
		}

		// Reuse existing active GhostBill invoice only if expiration, total, and currency all still match.
		$existing_url = (string) $order->get_meta( '_ghostbill_checkout_url' );
		if ( self::can_reuse_existing_invoice( $order ) ) {
			$redirect = 'inline' === $this->checkout_mode ? $this->get_return_url( $order ) : $existing_url;
			if ( '' !== $redirect ) {
				return array(
					'result'   => 'success',
					'redirect' => $redirect,
				);
			}
		}

		try {
			$client   = new GhostBill_API_Client( $this->api_base_url, $this->api_key );
			$currency = strtoupper( (string) $order->get_currency() );
			$total    = (string) $order->get_total();

			$price_data = null;
			if ( 'XMR' !== $currency ) {
				$price_data = $client->get_price();
			}

			$amount_xmr = GhostBill_API_Client::convert_amount_to_xmr( $total, $currency, $price_data );

			$site_name   = function_exists( 'get_bloginfo' ) ? (string) get_bloginfo( 'name' ) : 'WooCommerce';
			$description = sprintf( '%s - Order #%s', $site_name, $order->get_order_number() );
			$metadata    = array(
				'source'         => 'woocommerce',
				'order_id'       => (string) $order->get_id(),
				'order_number'   => (string) $order->get_order_number(),
				'order_currency' => $currency,
				'order_total'    => $total,
				'site_url'       => function_exists( 'home_url' ) ? (string) home_url() : '',
			);

			$invoice    = $client->create_invoice( $amount_xmr, $description, $this->expires_in, $metadata );
			$invoice_id = (string) $invoice['id'];

			$public_base  = '' !== trim( $this->public_checkout_url ) ? $this->public_checkout_url : $this->api_base_url;
			$checkout_url = GhostBill_API_Client::build_public_checkout_url( $public_base, $invoice_id );

			$order->update_meta_data( '_ghostbill_invoice_id', $invoice_id );
			$order->update_meta_data( '_ghostbill_address', (string) $invoice['address'] );
			$order->update_meta_data( '_ghostbill_amount_xmr', (string) ( $invoice['amount_xmr'] ?? $amount_xmr ) );
			$order->update_meta_data( '_ghostbill_amount_atomic', (string) ( $invoice['amount_atomic'] ?? '' ) );
			$order->update_meta_data( '_ghostbill_order_total', $total );
			$order->update_meta_data( '_ghostbill_order_currency', $currency );
			$order->update_meta_data( '_ghostbill_expires_at', (string) ( $invoice['expires_at'] ?? '' ) );
			$order->update_meta_data( '_ghostbill_checkout_url', $checkout_url );

			if ( 'pending' !== (string) $order->get_status() ) {
				$order->update_status(
					'pending',
					sprintf(
						'GhostBill: Created Monero invoice %s for %s XMR (subaddress %s).',
						$invoice_id,
						(string) ( $invoice['amount_xmr'] ?? $amount_xmr ),
						(string) $invoice['address']
					)
				);
			} else {
				$order->add_order_note(
					sprintf(
						'GhostBill: Created Monero invoice %s for %s XMR (subaddress %s).',
						$invoice_id,
						(string) ( $invoice['amount_xmr'] ?? $amount_xmr ),
						(string) $invoice['address']
					)
				);
			}
			$order->save();

			if ( function_exists( 'WC' ) && WC()->cart ) {
				WC()->cart->empty_cart();
			}

			$redirect = 'inline' === $this->checkout_mode ? $this->get_return_url( $order ) : $checkout_url;

			return array(
				'result'   => 'success',
				'redirect' => $redirect,
			);
		} catch ( GhostBill_API_Exception $e ) {
			if ( $this->debug_log && function_exists( 'wc_get_logger' ) ) {
				wc_get_logger()->error(
					'GhostBill checkout failure for order #' . $order->get_id() . ': ' . $e->getMessage(),
					array( 'source' => 'ghostbill' )
				);
			}
			if ( function_exists( 'wc_add_notice' ) ) {
				wc_add_notice(
					__( 'Unable to initiate Monero payment at this moment. Please verify store currency or try again shortly.', 'ghostbill-for-woocommerce' ),
					'error'
				);
			}
			return array( 'result' => 'failure' );
		}
	}

	/**
	 * Render Monero payment instructions safely on the Order Received page.
	 *
	 * @param int $order_id
	 */
	public function thankyou_page( int $order_id ): void {
		$order = wc_get_order( $order_id );
		if ( ! $order instanceof WC_Order ) {
			return;
		}

		$invoice_id   = (string) $order->get_meta( '_ghostbill_invoice_id' );
		$address      = (string) $order->get_meta( '_ghostbill_address' );
		$amount_xmr   = (string) $order->get_meta( '_ghostbill_amount_xmr' );
		$expires_at   = (string) $order->get_meta( '_ghostbill_expires_at' );
		$checkout_url = (string) $order->get_meta( '_ghostbill_checkout_url' );

		if ( '' === $invoice_id || '' === $address ) {
			return;
		}

		$is_paid = $order->is_paid();
		?>
		<section class="woocommerce-ghostbill-instructions" style="margin:24px 0;padding:20px;border:1px solid #dcdcde;border-radius:6px;background:#f9f9fb;">
			<h2 style="margin-top:0;"><?php echo esc_html__( 'Monero (XMR) Payment Details', 'ghostbill-for-woocommerce' ); ?></h2>
			<?php if ( $is_paid ) : ?>
				<p><strong><?php echo esc_html__( 'Status:', 'ghostbill-for-woocommerce' ); ?></strong> <?php echo esc_html__( 'Confirmed & Paid', 'ghostbill-for-woocommerce' ); ?></p>
			<?php else : ?>
				<p><?php echo esc_html__( 'Send the exact XMR amount below to the dedicated Monero subaddress for this order.', 'ghostbill-for-woocommerce' ); ?></p>
				<table class="shop_table" style="margin:12px 0;">
					<tbody>
						<tr>
							<th><?php echo esc_html__( 'Exact Amount', 'ghostbill-for-woocommerce' ); ?></th>
							<td><code><?php echo esc_html( $amount_xmr ); ?> XMR</code></td>
						</tr>
						<tr>
							<th><?php echo esc_html__( 'Monero Subaddress', 'ghostbill-for-woocommerce' ); ?></th>
							<td><code style="word-break:break-all;"><?php echo esc_html( $address ); ?></code></td>
						</tr>
						<tr>
							<th><?php echo esc_html__( 'Invoice ID', 'ghostbill-for-woocommerce' ); ?></th>
							<td><code><?php echo esc_html( $invoice_id ); ?></code></td>
						</tr>
						<?php if ( '' !== $expires_at ) : ?>
						<tr>
							<th><?php echo esc_html__( 'Expires At', 'ghostbill-for-woocommerce' ); ?></th>
							<td><?php echo esc_html( $expires_at ); ?></td>
						</tr>
						<?php endif; ?>
					</tbody>
				</table>
				<?php if ( '' !== $checkout_url ) : ?>
					<p style="margin-bottom:0;">
						<a class="button alt" href="<?php echo esc_url( $checkout_url ); ?>">
							<?php echo esc_html__( 'Open Live GhostBill Payment Page (QR)', 'ghostbill-for-woocommerce' ); ?>
						</a>
					</p>
				<?php endif; ?>
			<?php endif; ?>
		</section>
		<?php
	}
}
