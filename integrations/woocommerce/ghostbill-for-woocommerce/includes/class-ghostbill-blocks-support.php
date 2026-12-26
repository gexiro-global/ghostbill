<?php
/**
 * WooCommerce Block Checkout payment method integration for GhostBill.
 *
 * @package GhostBill_WooCommerce
 */

use Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType;

defined( 'ABSPATH' ) || exit;

final class GhostBill_Blocks_Support extends AbstractPaymentMethodType {
	/**
	 * Matches WC_Gateway_GhostBill::$id.
	 *
	 * @var string
	 */
	protected $name = 'ghostbill';

	/**
	 * @var array<string, mixed>
	 */
	protected $settings = array();

	public function initialize(): void {
		$settings       = get_option( 'woocommerce_ghostbill_settings', array() );
		$this->settings = is_array( $settings ) ? $settings : array();
	}

	public function is_active(): bool {
		$enabled  = isset( $this->settings['enabled'] ) && 'yes' === $this->settings['enabled'];
		$base_url = isset( $this->settings['api_base_url'] ) ? trim( (string) $this->settings['api_base_url'] ) : '';
		$api_key  = isset( $this->settings['api_key'] ) ? trim( (string) $this->settings['api_key'] ) : '';
		if ( ! $enabled || '' === $base_url || '' === $api_key ) {
			return false;
		}
		$currency = function_exists( 'get_woocommerce_currency' ) ? strtoupper( (string) get_woocommerce_currency() ) : '';
		return in_array( $currency, array( 'XMR', 'USD', 'EUR' ), true );
	}

	/**
	 * @return array<int, string>
	 */
	public function get_payment_method_script_handles(): array {
		$handle = 'ghostbill-wc-blocks';
		wp_register_script(
			$handle,
			GHOSTBILL_WC_PLUGIN_URL . 'assets/js/ghostbill-blocks.js',
			array(
				'wc-blocks-registry',
				'wc-settings',
				'wp-element',
				'wp-html-entities',
			),
			GHOSTBILL_WC_VERSION,
			true
		);
		return array( $handle );
	}

	/**
	 * @return array<string, mixed>
	 */
	public function get_payment_method_data(): array {
		return array(
			'title'       => (string) ( $this->settings['title'] ?? __( 'Monero (XMR)', 'ghostbill-for-woocommerce' ) ),
			'description' => (string) ( $this->settings['description'] ?? __( 'Pay privately in Monero (XMR) via GhostBill.', 'ghostbill-for-woocommerce' ) ),
			'supports'    => array( 'products' ),
		);
	}
}
