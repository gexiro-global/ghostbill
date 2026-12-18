# GhostBill Monero Gateway Module for WHMCS (`0.1.0`)

Official non-custodial Monero (`XMR`) payment gateway module for WHMCS (`8.x+`, PHP `8.1+` with `ext-curl`), built for VPN providers, VPS hosts, and subscription billing businesses.

**License:** `Apache-2.0` | **Dependencies:** None (zero Composer runtime packages) | **Fees:** `0%`

---

## Security & Architecture Highlights

- **On-demand invoice creation (`checkout.php`):** Viewing a WHMCS invoice (`viewinvoice.php`) renders an HMAC-signed launch form without calling GhostBill, preventing subaddress exhaustion from crawlers or page refreshes.
- **Tamper-resistant launch & authoritative verification:** `checkout.php` validates the signed launch token and queries WHMCS `GetInvoice` (`Unpaid` + authoritative balance) before creating the GhostBill invoice with `metadata.source = "whmcs"`. On webhook delivery, `callback/ghostbill.php` verifies the `X-GhostBill-Signature` (`HMAC-SHA256 v2`), enforces replay tolerance, re-queries `GET /v1/invoices/{id}` from GhostBill with Bearer auth, and only calls `addInvoicePayment` when GhostBill confirms authoritative status `paid` or `overpaid`.
- **No redirect credential forwarding:** PHP cURL runs with `CURLOPT_FOLLOWLOCATION = false` (`CURLOPT_MAXREDIRS = 0`) and strict TLS verification enabled.
- **Dual API / Public Checkout URL:** Run `apiBaseUrl` over Tor / private Docker or WireGuard links while sending customers to your clearnet or `.onion` `/pay/{id}` checkout URL.

---

## Installation

1. Download `ghostbill-whmcs-0.1.0.zip` from [GitHub Releases](https://github.com/gexiro-global/ghostbill/releases) (or copy the `modules/` folder inside `integrations/whmcs/ghostbill-whmcs/`).
2. Upload `modules/` to your WHMCS installation root directory so you have:
   - `modules/gateways/ghostbill.php`
   - `modules/gateways/ghostbill/checkout.php`
   - `modules/gateways/ghostbill/lib/*.php`
   - `modules/gateways/callback/ghostbill.php`
3. In WHMCS Admin go to **Configuration -> System Settings -> Payment Gateways -> All Payment Gateways** and activate **GhostBill (Monero XMR)**.
4. Fill in **GhostBill API Base URL**, **Public Checkout Base URL** (optional), **Merchant API Key** (`gb_live_...` or `gb_test_...`), and **Webhook Signing Secret** (`whsec_...`).
5. Set your GhostBill merchant `webhook_url` (`PATCH /v1/merchants/me` or Merchant Dashboard) to:
   `https://billing.example.com/modules/gateways/callback/ghostbill.php`

---

## Webhook Event Mapping

| GhostBill Event | WHMCS Action |
|---|---|
| `payment.detected` | Logs `Mempool Detected (Awaiting Confirmations)` in Gateway Log (never credits balance) |
| `payment.confirmed` | Logs `Confirmed` in Gateway Log |
| `invoice.paid` | Verifies authoritative `paid` status on GhostBill, deduplicates `tx_hash`, calls `addInvoicePayment()` with `0.00` fee |
| `invoice.overpaid` | Verifies authoritative `overpaid` status, calls `addInvoicePayment()` for invoice amount and logs surplus notice |
| `invoice.partially_paid`, `invoice.late_paid`, `invoice.exception_payment` | Flags manual review in Gateway Log and appends invoice note |
| `invoice.expired` | Logs `Expired` in Gateway Log |
| `invoice.reverted`, `payment.orphaned` | Logs `REORG ALERT` and appends urgent hold notice to WHMCS invoice |

---

## Running Unit Tests (Maintainers)

```bash
find integrations/whmcs -name '*.php' -exec php -l {} +
php integrations/whmcs/tests/run_tests.php
```
