# GhostBill Security Audit & Verification Summary

**Baseline:** `v1.3.1` (`main` + `ghostbill 0.2.2` (`PyPI`) + `@gexiro/ghostbill 0.1.2` (`npm`, Sigstore SLSA Provenance) + `woocommerce-v0.1.0` + `whmcs-v0.1.0`)
**Repository:** [https://github.com/gexiro-global/ghostbill](https://github.com/gexiro-global/ghostbill)
**Audit Date:** 2026-12-21

---

## 1. Audit Scope

This report summarizes source-level static analysis, dependency/secret scanning, cryptographic control inspection, and automated test verification across:

- **Backend API & Workers (`backend/app/`)** - FastAPI application, SQLAlchemy models, authentication/session logic, rate limiter, settlement engine, chain reorg reversal, and webhook dispatcher
- **Operator CLI (`cli/`)** - Administrative and merchant tooling
- **Python SDK (`ghostbill-python/src/`)** - Synchronous (`GhostBill`), asynchronous (`AsyncGhostBill`), and HMAC-SHA256 webhook verification module (`ghostbill.webhooks`)
- **WooCommerce Plugin (`integrations/woocommerce/ghostbill-for-woocommerce/`, `0.1.0`, `GPL-3.0-or-later`)** - Classic & Block Checkout, HPOS CRUD, WP REST webhook verifier, redirect-blocked HTTP client
- **WHMCS Module (`integrations/whmcs/ghostbill-whmcs/`, `0.1.0`, `Apache-2.0`)** - HMAC-signed checkout launcher, `GET /v1/invoices/{id}` authoritative callback processor, cURL redirect isolation
- **Node.js / TypeScript SDK (`ghostbill-node/`, `0.1.0`, `Apache-2.0`)** - Zero-dep ESM client, strict `redirect: 'manual'` 3xx protection, TypeScript `.d.ts` definitions, `webhooks.constructEvent()` `v2`/`v1` verifier, and `examples/node_webhook_receiver.mjs`
- **Production Runtime Controls** - Container isolation, Redis authentication, network egress proxy, and disabled OpenAPI exposure (`DEBUG=false`)

Out of scope for this report: upstream Monero `monerod`/`monero-wallet-rpc` binaries, third-party hosting environments, and static website marketing pages (`ghostbill.org`).

---

## 2. Automated Static Analysis & Test Results

Post-hardening verification across PR #24 (`be6adaa`) and release `v1.3.1` (`2026-12-21`):

| Check | Tool / Command | Result | Scope & Notes |
|---|---|---|---|
| Linting (Backend & CLI) | `ruff check --config backend/pyproject.toml backend/app/ cli/` | PASS (`0` issues) | `ruff 0.15.12`, strict `E/F/W/I/B/UP` + Unicode checks |
| Formatting (Backend & CLI) | `ruff format --check --config backend/pyproject.toml backend/app/ cli/` | PASS (`68` files) | Deterministic formatting across backend & CLI |
| Linting (Python SDK) | `ruff check --config ghostbill-python/pyproject.toml ghostbill-python/src/ ghostbill-python/tests/` | PASS (`0` issues) | Covers `ghostbill 0.2.2` (`PyPI`) and full SDK test suite |
| Formatting (Python SDK) | `ruff format --check --config ghostbill-python/pyproject.toml ghostbill-python/src/ ghostbill-python/tests/` | PASS (`19` files) | Clean formatting and ASCII hygiene (`RUF001-003`) |
| SAST Security Scan | `bandit -q -ll -r backend/app cli ghostbill-python/src` | PASS (`0` findings) | `bandit 1.9.4`, medium/high severity filter (`-ll`) |
| AST / Secret Rule Scan | `semgrep scan --config p/python --config p/security-audit --config p/secrets` | PASS (`0` true positives) | `semgrep 1.182.1`, `0` errors; `2` triaged false positives (see Section 3) |
| Python SDK Tests | `pytest ghostbill-python/tests -v` | PASS (`55` passed) | Zero-network `httpx.MockTransport` + webhook `v2`/`v1` verification |
| Backend Behavioral Tests | `PYTHONPATH=backend pytest tests/wave2 tests/wave3a tests/wave3b tests/wave4 --noconftest -q` | PASS (`70` passed) | Behavioral domain logic, exception redaction, state transitions, and SSRF/XFF guards |
| WooCommerce AST & Secrets Scan | `semgrep scan --no-git-ignore --config p/php --config p/javascript --config p/security-audit --config p/secrets integrations/woocommerce` | PASS (`0` findings) | `142` rules across `10` PHP & JS files |
| WooCommerce Unit & E2E Lab | `php integrations/woocommerce/tests/run_tests.php` + Docker `WordPress 7.1.3` / `WooCommerce 11.4.1` HPOS lab | PASS (`32` unit + live E2E) | Real checkout conversion, Block registry, Apache REST `v2` webhook state machine & reorg hold |
| WHMCS AST & Secrets Scan | `semgrep scan --no-git-ignore --config p/php --config p/security-audit --config p/secrets integrations/whmcs` | PASS (`0` findings) | All gateway, signer, cURL client, callback & test PHP files |
| WHMCS Unit & E2E Lab | `php integrations/whmcs/tests/run_tests.php` + Docker Apache/PHP `8.3` WHMCS harness + `ghostbill-backend` | PASS (`32` unit + live E2E) | Tamper check, `checkout.php` `303`, authoritative status guard, `addInvoicePayment`, duplicate & reorg handling |
| Node.js/TS AST & Secrets Scan | `semgrep scan --no-git-ignore --config p/javascript --config p/typescript --config p/security-audit --config p/secrets ghostbill-node examples/node_webhook_receiver.mjs` | PASS (`0` findings) | `126` rules across `12` JS/TS/JSON files |
| Node.js/TS SDK Tests & E2E | `npm --prefix ghostbill-node test` + `tsc --noEmit` + Docker live E2E | PASS (`13` unit tests + live E2E) | Covers 34 endpoints, `redirect: 'manual'`, idempotent retries, TypeScript types & webhook receiver |
| Full Container E2E CI | `.github/workflows/ci.yml` (`Build, Migrate & Test`) | PASS (`69` passed in `wave5`, `9/9` CI green incl. CodeQL) | Clean PostgreSQL 16 + Redis 7 + Alembic migration + live task lease/security tests |

---

## 3. Semgrep Findings Triage

Running `p/python`, `p/security-audit`, and `p/secrets` across `backend/app`, `cli`, and `ghostbill-python/src` surfaced `2` matches, both verified as benign false positives in source:

1. **`backend/app/api/auth.py:33` (`detected-bcrypt-hash`)**
   - **Finding:** Literal bcrypt string detected (`DUMMY_API_KEY_HASH`).
   - **Verification:** Intentional non-secret constant used strictly on cache/prefix misses (`if not api_keys: verify_api_key(token, DUMMY_API_KEY_HASH)`) to normalize response timing and mitigate API key prefix enumeration.
2. **`backend/app/api/routes/merchants.py:347` (`python-logger-credential-disclosure`)**
   - **Finding:** Logging call inside webhook-secret rotation endpoint (`regenerate_webhook_secret`).
   - **Verification:** `logger.info("Webhook secret regenerated: %s", merchant.id)` logs only the non-sensitive UUID `merchant.id`; `new_secret` is never passed to any logger.

---

## 4. Key Security Controls Verified (`Source-confirmed`)

- **Non-Custodial Fund Isolation:** GhostBill only stores encrypted Monero view keys (AES-256-GCM with contextual AAD). Spend keys never touch backend configuration, database tables, or containers.
- **API Key & Session Authentication:** Merchant API keys use prefix indexing backed by bcrypt verification hashes (`cost >= 12`) with timing normalization on unknown prefixes; internal routes use constant-time `hmac.compare_digest` over bearer secrets.
- **Webhook Authenticity & Replay Protection:** Server deliveries sign `{timestamp}.{delivery_id}.{payload_bytes}` (`X-GhostBill-Signature-Version: v2`) with HMAC-SHA256. The Python SDK enforces `v2` header presence, validates timestamp freshness within `tolerance_seconds` (default `300s`), rejects unparseable timestamps or mismatched event types, and verifies signatures with `hmac.compare_digest`.
- **Merchant Integration Hardening (WooCommerce & WHMCS):** Both PHP gateways validate base URLs (`http`/`https` only), sanitize path parameters via `safe_path_segment`, disable HTTP redirect credential forwarding (`redirection => 0` / `CURLOPT_FOLLOWLOCATION = false`), enforce constant-time `hash_equals` on `HMAC-SHA256 v2` signatures with replay windows, fail closed on stale `/v1/price` feeds, and halt fulfillment (`on-hold` / `REORG ALERT`) on `invoice.reverted` / `payment.orphaned`. WHMCS additionally verifies authoritative `GET /v1/invoices/{id}` status (`paid`/`overpaid`) before calling `addInvoicePayment`.
- **SSRF, Path Safety & Egress Isolation:** Webhook URLs pass SSRF validation against loopback/private targets, outbound traffic routes through Tor SOCKS5 when configured, `ghostbill-python` escapes path parameters via `safe_path_segment` (blocking `/`, `\`, `.`, `..`, and blank identifiers before issuing HTTP requests), and `follow_redirects=False` prevents credential forwarding on redirects.
- **Payment Settlement & Reorg Resilience:** Invoices settle only after `10` Monero confirmations (`confirmations >= 10`), enforce atomic piconero validation, and automatically handle chain reorganization reversals (`invoice.reverted`).
- **Production Perimeter Hardening:** Backend containers run unprivileged (`uid 1001`), Redis enforces `requirepass`, OpenAPI/Swagger endpoints (`/openapi.json`, `/docs`) return `404` when `DEBUG=false`, and GitHub Private Vulnerability Reporting, Secret Scanning, Push Protection, and Dependabot security updates are active.

---

## 5. Coordinated Vulnerability Disclosure

- Disclosure policy and PGP/contact channel: [https://ghostbill.org/security](https://ghostbill.org/security) and [/.well-known/security.txt](https://ghostbill.org/.well-known/security.txt)
- Repository reporting rules: [SECURITY.md](../SECURITY.md) (or GitHub Private Vulnerability Reporting on `gexiro-global/ghostbill`)
- Technical threat model: [docs/SECURITY.md](SECURITY.md)
