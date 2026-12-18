<?php
/**
 * Plugin Name:       GhostBill Monero Gateway for WooCommerce
 * Plugin URI:        https://ghostbill.org
 * Description:       Accept non-custodial Monero (XMR) payments directly to your own wallet via GhostBill with 0% transaction fees, HPOS support, Block Checkout support, and HMAC-SHA256 webhooks.
 * Version:           0.1.0
 * Requires at least: 6.4
 * Requires PHP:      8.1
 * Author:            Gexiro Global Enterprises Ltd
 * Author URI:        https://ghostbill.org
 * License:           GPL-3.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-3.0.html
 * Text Domain:       ghostbill-woocommerce
 * Domain Path:       /languages
 * Requires Plugins:  woocommerce
 * WC requires at least: 8.0
 * WC tested up to:   11.4
 */

defined( 'ABSPATH' ) || exit;

define( 'GHOSTBILL_WC_VERSION', '0.1.0' );
define( 'GHOSTBILL_WC_PLUGIN_FILE', __FILE__ );
define( 'GHOSTBILL_WC_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'GHOSTBILL_WC_PLUGIN_URL', plugin_dir_url( __FILE__ ) );

require_once GHOSTBILL_WC_PLUGIN_DIR . 'includes/class-ghostbill-api-client.php';
require_once GHOSTBILL_WC_PLUGIN_DIR . 'includes/class-ghostbill-webhook-verifier.php';
require_once GHOSTBILL_WC_PLUGIN_DIR . 'includes/class-ghostbill-webhook-handler.php';

/**
 * Declare WooCommerce High-Performance Order Storage (HPOS) compatibility.
 */
add_action(
	'before_woocommerce_init',
	static function () {
		if ( class_exists( '\Automattic\WooCommerce\Utilities\FeaturesUtil' ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility(
				'custom_order_tables',
				GHOSTBILL_WC_PLUGIN_FILE,
				true
			);
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility(
				'cart_checkout_blocks',
				GHOSTBILL_WC_PLUGIN_FILE,
				true
			);
		}
	}
);

/**
 * Initialize classic WooCommerce gateway once plugins are loaded.
 */
add_action(
	'plugins_loaded',
	static function () {
		if ( ! class_exists( 'WC_Payment_Gateway' ) ) {
			return;
		}

		require_once GHOSTBILL_WC_PLUGIN_DIR . 'includes/class-wc-gateway-ghostbill.php';

		add_filter(
			'woocommerce_payment_gateways',
			static function ( array $gateways ): array {
				$gateways[] = 'WC_Gateway_GhostBill';
				return $gateways;
			}
		);
	}
);

/**
 * Register WP REST API webhook endpoint: POST /wp-json/ghostbill/v1/webhook
 */
add_action( 'rest_api_init', array( 'GhostBill_Webhook_Handler', 'register_routes' ) );

/**
 * Register WooCommerce Block Checkout payment method integration.
 */
add_action(
	'woocommerce_blocks_loaded',
	static function () {
		if ( ! class_exists( '\Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType' ) ) {
			return;
		}

		require_once GHOSTBILL_WC_PLUGIN_DIR . 'includes/class-ghostbill-blocks-support.php';

		add_action(
			'woocommerce_blocks_payment_method_type_registration',
			static function ( \Automattic\WooCommerce\Blocks\Payments\PaymentMethodRegistry $payment_method_registry ) {
				$payment_method_registry->register( new GhostBill_Blocks_Support() );
			}
		);
	}
);

/**
 * Add direct Settings link on the Plugins admin table.
 */
add_filter(
	'plugin_action_links_' . plugin_basename( __FILE__ ),
	static function ( array $links ): array {
		$settings_url  = admin_url( 'admin.php?page=wc-settings&tab=checkout&section=ghostbill' );
		$settings_link = '<a href="' . esc_url( $settings_url ) . '">' . esc_html__( 'Settings', 'ghostbill-woocommerce' ) . '</a>';
		array_unshift( $links, $settings_link );
		return $links;
	}
);
