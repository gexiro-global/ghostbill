<p align="center">
  <img src="https://raw.githubusercontent.com/gexiro-global/ghostbill/main/assets/ghostbill_social_1280x640.png" alt="GhostBill - Non-Custodial Monero Payment Processor & Recurring Billing" width="100%" />
</p>

<p align="center">
  <a href="https://github.com/gexiro-global/ghostbill/releases/latest"><img src="https://img.shields.io/github/v/release/gexiro-global/ghostbill?style=flat-square&color=10B981&label=Release" alt="Latest GitHub Release"></a>
  <a href="https://pypi.org/project/ghostbill/"><img src="https://img.shields.io/pypi/v/ghostbill?style=flat-square&color=3B82F6&label=PyPI" alt="PyPI ghostbill"></a>
  <a href="https://www.npmjs.com/package/@gexiro/ghostbill"><img src="https://img.shields.io/npm/v/%40gexiro%2Fghostbill?style=flat-square&color=CB3837&label=npm" alt="npm @gexiro/ghostbill"></a>
  <a href="https://github.com/gexiro-global/ghostbill/blob/main/LICENSE"><img src="https://img.shields.io/badge/License-AGPL--3.0-00c2a8?style=flat-square" alt="License AGPL-3.0"></a>
  <img src="https://img.shields.io/badge/Custody-View--Only_Keys-12121a?style=flat-square" alt="View-Only Non-Custodial">
  <img src="https://img.shields.io/badge/Network-Tor--Native-7D4698?style=flat-square" alt="Tor-Native">
  <img src="https://img.shields.io/badge/Transaction_Fees-0%25-10B981?style=flat-square" alt="0% Fees">
  <a href="https://github.com/gexiro-global/ghostbill/actions/workflows/ci.yml"><img src="https://img.shields.io/github/actions/workflow/status/gexiro-global/ghostbill/ci.yml?branch=main&style=flat-square&label=CI" alt="CI Status"></a>
  <a href="https://github.com/gexiro-global/ghostbill/pkgs/container/ghostbill"><img src="https://img.shields.io/badge/GHCR-Multi--Arch-2496ED?style=flat-square" alt="GHCR ghcr.io/gexiro-global/ghostbill"></a>
</p>

# GhostBill

**Self-hosted, non-custodial Monero (XMR) payment processor with recurring billing.**

GhostBill lets merchants accept one-time XMR payments and recurring subscriptions directly to their own wallets. The server holds only your Monero **secret view key** to derive per-invoice subaddresses and verify incoming funds, while spend keys remain offline on merchant hardware.

Custodial gateways charge 0.5-2% per transaction and retain custody risk. General multi-coin processors treat Monero as a secondary plugin without native subscription billing. GhostBill provides a dedicated FastAPI core for Monero settlement, deterministic subscription renewals, and HMAC-signed webhooks with **0% transaction fees**.

> **Release status (General Availability):** Production-ready release (see [GitHub Releases](https://github.com/gexiro-global/ghostbill/releases/latest) and [CHANGELOG](CHANGELOG.md) for current tags). Core payment settlement, chain reorganization reversal, subscription lifecycles, official Python/Node.js SDKs, WooCommerce/WHMCS integrations, and 6/6 enforced CI/security gates are verified. Review [docs/DEPLOYMENT.md](docs/DEPLOYMENT.md) and [SECURITY.md](SECURITY.md) when operating production nodes.

---

## Why Merchants Choose GhostBill

- **Zero custody, zero transaction cut:** Funds settle directly from payer to merchant wallet with 0% protocol or platform commission.
- **View-only server boundary:** `monero-wallet-rpc` receives only the primary address and secret view key (encrypted at rest with AES-256-GCM). Even on full server compromise, attackers cannot spend funds.
- **Full subscription lifecycle:** Configurable billing intervals, trial periods (1-365 days), multi-period prepayments with discounts (1-36 periods), soft/hard grace windows, and scheduled pending plan updates.
- **Reorg-safe confirmed settlement:** Mempool transactions trigger immediate UX updates, while invoice settlement waits for 10 confirmations and automatically reverts invoices if an orphaned payment disappears during a chain reorganization.
- **Tor-native privacy:** Runs as a Tor hidden service by default, routes outbound webhooks and price lookups via SOCKS5 Tor, strips sensitive tokens from logs, and collects zero analytics.

<p align="center">
  <img src="https://raw.githubusercontent.com/gexiro-global/ghostbill/main/assets/ghostbill_dashboard_overview.png" alt="GhostBill Merchant Dashboard Overview" width="100%" />
</p>

---

## Capabilities & Protocol Footprint

| Component | Specification |
|---|---|
| Core Engine | FastAPI (Python 3.12+), PostgreSQL 16 (14 tables, 15 migrations), Redis 7, `monero-wallet-rpc` |
| REST API | 53 route endpoints across 13 modules (plus `/health` and internal renewal trigger) |
| Invoice States | 7 states: `pending`, `paid`, `expired`, `partially_paid`, `overpaid`, `late_paid`, `cancelled` |
| Subscription States | 6 states: `active`, `paused`, `past_due`, `cancelled`, `expired`, `trialing` |
| Webhooks | 22 HMAC-SHA256 signed event types, replay headers, 7 retries over 38h, Dead Letter Queue |
| Pagination & Auth | Stripe-style cursor pagination, `gb_live_`/`gb_test_` bcrypt keys, optional wallet signature auth |
| Client Tooling | CLI (`cli/ghostbill-cli.py`), Python SDK [`ghostbill`](ghostbill-python/README.md) ([PyPI](https://pypi.org/project/ghostbill/), `Apache-2.0`), Node.js/TS SDK [`@gexiro/ghostbill`](ghostbill-node/README.md) ([npm](https://www.npmjs.com/package/@gexiro/ghostbill), `Apache-2.0`), [WooCommerce Plugin](integrations/woocommerce/ghostbill-for-woocommerce/README.md) (`GPL-3.0-or-later`), [WHMCS Module](integrations/whmcs/ghostbill-whmcs/README.md) (`Apache-2.0`), and [Examples](examples/README.md) |
| Container Footprint | 4 core Docker services (`postgres`, `redis`, `backend`, `walletrpc`); pre-built [`ghcr.io/gexiro-global/ghostbill:latest`](https://github.com/gexiro-global/ghostbill/pkgs/container/ghostbill) (`linux/amd64`, `linux/arm64`, SLSA attested) |

---

## Open Core Editions

GhostBill follows an Open Core distribution model operated by **Gexiro Global Enterprises Ltd**:

| Edition | License / Price | Included |
|---|---|---|
| **Community Core** | `AGPL-3.0` / `$0` | Full payment core, 53 API endpoints, 22 webhooks, subscription engine, CLI, Python SDK |
| **Starter** | Commercial / `$99/mo` | Licensed Merchant Dashboard UI (500 invoices/month), email support |
| **Growth** | Commercial / `$249/mo` | Unlimited invoices, analytics visualizations, operator admin UI, priority support |
| **Enterprise** | Commercial / `from $999/mo` | Dedicated SLA, custom integrations ([ghostbill.org/pricing](https://ghostbill.org/pricing)) |

---

## Trust Boundaries & Security Model

| Asset / Secret | Held on GhostBill Server? | Protection Control |
|---|---|---|
| Monero Spend Key / Seed | Never | Remains offline; server cannot sign or broadcast transactions |
| Monero Secret View Key | Encrypted at rest | AES-256-GCM with per-merchant contextual AAD (`ghostbill:viewkey:{id}`) |
| Merchant API Keys | Hash only | 256-bit key material hashed with bcrypt; timing-normalized verification |
| Webhook Signing Secrets | Stored per-merchant | Outbound requests signed with HMAC-SHA256 (`X-GhostBill-Signature`, timestamp, delivery ID); SSRF-blocked |
| Background Workers | Distributed lock | Redis lease locks prevent duplicate renewal sweeps or double webhook dispatch |
| Production Schema Exposure | Disabled | `/docs`, `/redoc`, and `/openapi.json` return `404` when `DEBUG=false` |

See [docs/SECURITY.md](docs/SECURITY.md) for the complete threat model and [SECURITY.md](SECURITY.md) for coordinated vulnerability disclosure.

---

## Quick Start (Clean CI Verification)

Verify that GhostBill builds from scratch, applies all migrations on an empty PostgreSQL instance, passes static security/lint gates (`ruff` + `bandit`), and passes the service-level test suite:

```bash
git clone https://github.com/gexiro-global/ghostbill.git
cd ghostbill
cp .env.test.example .env.test
./scripts/ci-test.sh
```

No `wallet-rpc`, Tor daemon, or production secrets are required for the CI verification gate. For self-hosted production setup, follow [docs/DEPLOYMENT.md](docs/DEPLOYMENT.md).

Pre-built multi-arch backend images (`linux/amd64`, `linux/arm64`) with OCI SBOM and SLSA Build Provenance are published at `ghcr.io/gexiro-global/ghostbill:latest` (`gh attestation verify oci://ghcr.io/gexiro-global/ghostbill:latest --owner gexiro-global`).

---

## Architecture

```
Client / Checkout  -->  FastAPI Core (:8000 / .onion)
                             |-- PostgreSQL 16 (invoices, payments, subscriptions, audit log)
                             |-- Redis 7       (rate limits, sessions, analytics cache, task leases)
                             +-- monero-wallet-rpc (view-only, per-invoice subaddresses)
                                   +-- monerod (pruned or full node)
```

---

## Documentation

| Guide | Purpose |
|---|---|
| [API Reference](docs/API.md) | Endpoints, authentication, cursor pagination, curl examples |
| [Merchant Cookbook](docs/MERCHANT_COOKBOOK.md) | End-to-end payment, subscription, and reconciliation recipes |
| [Webhooks](docs/WEBHOOKS.md) | 22 events, HMAC-SHA256 verification, retries, Dead Letter Queue |
| [Webhook Debugging](docs/WEBHOOK_DEBUGGING.md) | Receiver verification in Python, Node.js, PHP, and DLQ triage |
| [Security Model](docs/SECURITY.md) | Threat model, cryptography, retention policy, hardening checklist |
| [Security Audit](docs/SECURITY-AUDIT.md) | Static analysis (`ruff`, `bandit`, `semgrep`), triage, and verified controls |
| [Deployment](docs/DEPLOYMENT.md) | Release-candidate operational notes and secret hygiene |
| [Clearnet Setup](docs/clearnet-setup.md) | Optional nginx reverse proxy, TLS, and Cloudflare configuration |
| [Upgrade Guide](docs/UPGRADE.md) | Migrations, verification, and rollback procedures |
| [Troubleshooting](docs/TROUBLESHOOTING.md) | Diagnosing node sync, wallet-rpc, webhook, and subscription issues |
| [WooCommerce Gateway Plugin](integrations/woocommerce/ghostbill-for-woocommerce/README.md) | WordPress / WooCommerce HPOS & Block Checkout Monero plugin |
| [WHMCS Gateway Module](integrations/whmcs/ghostbill-whmcs/README.md) | WHMCS 8.x Monero hosting & VPN payment gateway module |
| [Node.js / TypeScript SDK](ghostbill-node/README.md) | Zero-dependency ESM client & webhook verifier `@gexiro/ghostbill` (on [npm](https://www.npmjs.com/package/@gexiro/ghostbill)) |
| [Changelog](CHANGELOG.md) | Release history |

---

## License & Security

- Core server, CLI, and migrations: [AGPL-3.0](LICENSE)
- Python SDK (`ghostbill-python/`): [Apache-2.0](ghostbill-python/LICENSE)
- Node.js / TypeScript SDK (`ghostbill-node/`): [Apache-2.0](ghostbill-node/LICENSE)
- WooCommerce Gateway Plugin (`integrations/woocommerce/ghostbill-for-woocommerce/`): [GPL-3.0-or-later](integrations/woocommerce/ghostbill-for-woocommerce/LICENSE)
- WHMCS Gateway Module (`integrations/whmcs/ghostbill-whmcs/`): [Apache-2.0](integrations/whmcs/ghostbill-whmcs/LICENSE)
- Vulnerability reporting: see [SECURITY.md](SECURITY.md) or [https://ghostbill.org/security](https://ghostbill.org/security)

---

**Gexiro Global Enterprises Ltd** - Gibraltar - [ghostbill.org](https://ghostbill.org)
