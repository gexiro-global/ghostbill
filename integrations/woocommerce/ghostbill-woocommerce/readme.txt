=== GhostBill Monero Gateway for WooCommerce ===
Contributors: gexiro
Tags: monero, xmr, crypto, woocommerce, non-custodial
Requires at least: 6.5
Tested up to: 6.9
Requires PHP: 8.1
Stable tag: 0.1.0
License: GPL-3.0-or-later
License URI: https://www.gnu.org/licenses/gpl-3.0.html

Accept non-custodial Monero (XMR) payments directly into your own wallet via GhostBill with 0% gateway fees, HPOS, Block Checkout, and HMAC-SHA256 webhooks.

== Description ==

GhostBill connects your WooCommerce store to your self-hosted or managed GhostBill server. Customer payments settle directly to single-use Monero subaddresses derived from your view-only wallet without ever exposing your spend key or paying percentage-based intermediary cuts.

Key features:
* Non-custodial architecture (GhostBill server holds view-only keys only).
* Real-time XMR conversion for XMR, USD, and EUR store currencies with fail-closed stale price protection.
* Supports both WooCommerce Block Checkout and Classic Shortcode Checkout.
* Full High-Performance Order Storage (HPOS) compatibility via WooCommerce CRUD APIs.
* Constant-time HMAC-SHA256 v2 webhook signature verification (`X-GhostBill-Signature`, replay tolerance window, duplicate delivery ID deduplication).
* Automated chain reorganization (`invoice.reverted` / `payment.orphaned`) hold alerts.
* Dual API / Public Checkout URL setting for private Docker networks or Tor hidden-service backends.

== Installation ==

1. Download `ghostbill-woocommerce-0.1.0.zip` from the GhostBill GitHub Releases page.
2. In WordPress Admin, navigate to Plugins -> Add New -> Upload Plugin and upload the ZIP file.
3. Activate **GhostBill Monero Gateway for WooCommerce**.
4. Open WooCommerce -> Settings -> Payments -> GhostBill (Monero XMR).
5. Enter your GhostBill API Base URL, API Key (`gb_live_...` or `gb_test_...`), and Webhook Secret (`whsec_...`).
6. Copy the displayed Webhook URL (`/wp-json/ghostbill/v1/webhook`) into your GhostBill merchant settings.

== Frequently Asked Questions ==

= Does GhostBill ever hold my Monero spend keys or funds? =
No. GhostBill uses your primary Monero address and secret view key solely to derive invoice subaddresses and monitor incoming payments. Your spend keys and funds stay in your own offline or hardware wallet, and payments settle directly to you with 0% gateway fees.

= Can I use this plugin without running my own GhostBill server? =
You need access to a self-hosted or merchant-operated GhostBill API instance (`AGPL-3.0`) connected to a synced Monero node and `monero-wallet-rpc`. Detailed setup instructions are available in the GitHub repository documentation.

= Does this plugin support WooCommerce HPOS and Block Checkout? =
Yes. Orders are accessed exclusively through native WooCommerce CRUD APIs (no raw SQL queries), declared compatible with High-Performance Order Storage (`custom_order_tables`), and integrated with both Classic Checkout and WooCommerce Block Checkout (`WC_Blocks`).

= What happens if a Monero block reorganization occurs after payment detection? =
If GhostBill dispatches `invoice.reverted` or `payment.orphaned`, the plugin webhook endpoint verifies the HMAC-SHA256 `v2` signature and replay window, automatically moves affected orders to `on-hold`, and adds an internal alert note for manual verification.

= What happens when I delete the plugin? =
Deleting the plugin from WordPress Admin triggers `uninstall.php`, which removes `woocommerce_ghostbill_settings` from `wp_options` while preserving `_ghostbill_*` order metadata on WooCommerce orders for merchant accounting and audit records.

== External Services ==

This plugin connects your WooCommerce store only to the self-hosted or merchant-operated GhostBill API instance configured in WooCommerce -> Settings -> Payments -> GhostBill (Monero XMR). No requests or telemetry are sent to Gexiro Global Enterprises Ltd servers by default unless you configure an endpoint operated by Gexiro or your hosting provider.

When a customer places an order using Monero (XMR), the plugin sends the order total, store currency (`XMR`, `USD`, or `EUR`), WooCommerce order ID/number metadata, and configured invoice expiry duration to your configured GhostBill API URL to derive a single-use Monero subaddress invoice. When inbound payment webhooks arrive, the plugin verifies `X-GhostBill-Signature` (`HMAC-SHA256`) and queries `GET /v1/invoices/{id}` on your configured GhostBill instance to confirm payment status.

* Source repository and self-hosting docs: https://github.com/gexiro-global/ghostbill
* Security architecture and privacy notes: https://ghostbill.org/en/security

== Screenshots ==

1. WooCommerce Payments settings showing GhostBill API Base URL, Public Checkout URL override, and HMAC Webhook URL configuration.
2. Block Checkout and Classic Checkout payment method selection displaying real-time USD/EUR-to-XMR conversion.
3. Hosted GhostBill subaddress payment view and automatic order confirmation status after Monero network confirmations.

== Changelog ==

= 0.1.0 =
* Initial release with Classic & Block Checkout support, HPOS CRUD, USD/EUR/XMR conversion, hosted/inline checkout modes, and HMAC-SHA256 v2 webhook verification.
