# GhostBill Monero Gateway for WooCommerce (`0.1.0`)

Official non-custodial Monero (`XMR`) payment gateway plugin for WordPress (`6.4+`), WooCommerce (`8.0+` / tested `11.4`), WooCommerce HPOS, and Block Checkout.

**License:** `GPL-3.0-or-later` | **PHP:** `8.1+` | **Fees:** `0%`

---

## Capabilities

- **Non-custodial checkout:** Derives fresh per-order Monero subaddresses via `POST /v1/invoices` without spend keys on WordPress or GhostBill.
- **Currency support:** Supports stores denominated in `XMR`, `USD`, or `EUR`. Converts fiat totals via `GET /v1/price` and fails closed when GhostBill reports `stale: true` or zero rate.
- **Classic + Block Checkout + HPOS:** Compatible with both legacy WooCommerce shortcode checkout and `wc/checkout` Blocks, plus High-Performance Order Storage (`custom_order_tables`). Zero raw `$wpdb` SQL queries.
- **Hosted or Inline Checkout:**
  - `hosted`: redirects buyers to `{public_checkout_url}/pay/{invoice_id}` with live SVG QR and SSE updates.
  - `inline`: renders Monero payment details directly on WooCommerce's Order Received page (`thankyou_page`).
- **Dual URL architecture:** Configure an internal/Tor `api_base_url` (e.g. `http://ghostbill-backend:8000` or `.onion` proxy URL) alongside a public browser-facing `public_checkout_url`.
- **HMAC-SHA256 v2 Webhooks (`/wp-json/ghostbill/v1/webhook`):**
  - Verifies `X-GhostBill-Signature` = `HMAC-SHA256(secret, "{timestamp}.{delivery_id}.{raw_body}")` using `hash_equals`.
  - Rejects stale timestamps outside `webhook_tolerance` (default `300s`).
  - Deduplicates repeated `X-GhostBill-Delivery-Id` deliveries cleanly.
  - Halts HTTP redirect credential leakage (`redirection => 0` on API requests).

---

## Webhook Event Mapping

| GhostBill Event | WooCommerce Order Action |
|---|---|
| `payment.detected` | Saves `_ghostbill_tx_hash` and adds mempool detection note (does NOT mark paid) |
| `payment.confirmed` | Records confirmation count note |
| `invoice.paid` | Calls `$order->payment_complete()` (`processing` / `completed`) |
| `invoice.overpaid` | Calls `$order->payment_complete()` and adds overpayment review note |
| `invoice.partially_paid`, `invoice.late_paid`, `invoice.exception_payment` | Transitions order to `on-hold` with merchant review note |
| `invoice.expired` | Cancels order ONLY if currently `pending` |
| `invoice.reverted`, `payment.orphaned` | Transitions order to `on-hold` with explicit `REORG ALERT` note |

---

## Installation

1. Download `ghostbill-for-woocommerce-0.1.0.zip` from [GitHub Releases](https://github.com/gexiro-global/ghostbill/releases) (or zip the `integrations/woocommerce/ghostbill-for-woocommerce/` directory).
2. In WordPress Admin go to **Plugins -> Add New Plugin -> Upload Plugin** and upload `ghostbill-for-woocommerce-0.1.0.zip`.
3. Activate the plugin, then configure **WooCommerce -> Settings -> Payments -> GhostBill (Monero XMR)**.
4. Copy the displayed Webhook URL (`https://your-store.example/wp-json/ghostbill/v1/webhook`) into your GhostBill merchant `webhook_url` (`PATCH /v1/merchants/me` or Merchant Dashboard).

---

## Running Unit Tests (Maintainers)

```bash
find integrations/woocommerce -name '*.php' -exec php -l {} +
php integrations/woocommerce/tests/run_tests.php
```
