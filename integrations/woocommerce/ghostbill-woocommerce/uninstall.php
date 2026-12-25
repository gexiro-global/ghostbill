<?php
/**
 * Uninstall handler for GhostBill Monero Gateway for WooCommerce.
 *
 * @package GhostBill_WooCommerce
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

delete_option( 'woocommerce_ghostbill_settings' );
