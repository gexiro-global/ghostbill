# Changelog

All notable changes to GhostBill are documented in this file.

## [Unreleased]

## [1.3.1] - 2026-12-21

### Security & Hardening

- Prevented `webhook_deliveries` foreign-key violations during expired-invoice cleanup in `data_retention.py` (#23)
- Fixed shared Docker/Tor gateway IP `172.23.0.1` bypass across `EXEMPT_IPS` and `TRUSTED_PROXIES`, enabled `GROWTH` / `ENTERPRISE` rate tiers, enforced DNS-resolved SSRF checks on webhook URLs, hashed stored license/webhook secrets, bound view-key AES-256-GCM AAD to `merchant_id`, and moved wallet-auth nonces to atomic operations (#24)
- Released Redis task leases immediately via shared connection pool in `detection_helpers.py`, fixed CLI Tor proxy scheme (`socks5h://`) and duplicate `Server` headers, configured CodeQL workflow, pinned CI toolchain actions, upgraded `tests/wave2..4` source assertions to behavioral checks, and documented non-CASP EU AMLR/CRA regulatory scope (#24, #25)

## [sdk-v0.2.2] - 2026-12-21

### Fixed

- Fixed webhook payload `event` field verification in `ghostbill.webhooks` alongside explicit `allow_legacy_v1` downgrade protection and exception/reorg event parity tests (`ghostbill-python 0.2.2`)

## [node-sdk-v0.1.2] - 2026-12-21

### Fixed

- Refined `errors.js` / `errors.d.ts` declaration parity under strict TypeScript checking (`@gexiro/ghostbill 0.1.2`)

## [node-sdk-v0.1.1] - 2026-12-18

### Changed

- Prepared `@gexiro/ghostbill` `0.1.1` for live npm OIDC Trusted Publishing (`publishConfig.access = "public"`, `bugs` URL, `VERSION = "0.1.1"`, and primary `npm install @gexiro/ghostbill` documentation)
- Hardened `.github/workflows/publish-node-sdk.yml` for native npm OIDC Trusted Publishing (`node-version: "24"`, removed `registry-url` `.npmrc` placeholder token injection, logged upgraded `npm --version`)

## [sdk-v0.2.1] - 2026-12-18

### Changed

- Published `ghostbill` `0.2.1` (`Development Status :: 5 - Production/Stable`) live on PyPI (`https://pypi.org/project/ghostbill/0.2.1/`) via OIDC Trusted Publishing (`.github/workflows/publish-sdk.yml` + `pypi` GitHub environment, tag `sdk-v0.2.1`)

## [1.3.0] - 2026-12-18

### Changed

- Promoted GhostBill core, CLI, configuration templates, and public documentation to General Availability (`1.3.0`)
- Consolidated audited GA baseline across `ghostbill-python 0.2.0`, `@gexiro/ghostbill 0.1.0`, `woocommerce-v0.1.0`, `whmcs-v0.1.0`, and `6/6` enforced CI gates

### Added

- Added official zero-dependency Node.js / TypeScript SDK under `ghostbill-node/` (`@gexiro/ghostbill` `0.1.0`, tag `node-sdk-v0.1.0`, `Apache-2.0`) covering all GhostBill API namespaces, cursor pagination, idempotent retries, `redirect: 'manual'` 3xx protection, TypeScript declarations (`.d.ts`), constant-time `webhooks.constructEvent()` (`v2`/`v1`), runnable `examples/node_webhook_receiver.mjs`, and 13 `node --test` suites
- Added `Node.js SDK Tests` CI job in `.github/workflows/ci.yml` (`npm --prefix ghostbill-node test`)
- Updated `docs/SECURITY-AUDIT.md` with `@gexiro/ghostbill 0.1.0` static analysis, TypeScript declaration verification, and live E2E evidence

## [whmcs-v0.1.0] - 2026-12-18

### Added

- Added official WHMCS Monero Gateway module (`integrations/whmcs/ghostbill-whmcs/`, tag `whmcs-v0.1.0`, `Apache-2.0`) featuring HMAC-signed checkout launch (`checkout.php`), authoritative invoice verification (`callback/ghostbill.php`), fail-closed `USD`/`EUR`/`XMR` price conversion, cURL redirect isolation (`CURLOPT_FOLLOWLOCATION = false`), chain reorg alerts, and 32 PHP CLI unit tests
- Added `WHMCS Module Tests` CI job in `.github/workflows/ci.yml` (`php -l` and PHP unit suite)
- Updated `docs/SECURITY-AUDIT.md` with Etap B7 (WooCommerce `0.1.0`) and Etap B8 (WHMCS `0.1.0`) SAST, unit, and Docker E2E verification coverage

## [woocommerce-v0.1.0] - 2026-12-18

### Added

- Added official WooCommerce Monero Gateway plugin (`integrations/woocommerce/ghostbill-woocommerce/`, tag `woocommerce-v0.1.0`, `GPL-3.0-or-later`) supporting WooCommerce HPOS, Block Checkout, Classic Checkout, USD/EUR/XMR conversion with stale-price guard, hosted/inline payment modes, HMAC-SHA256 `v2` webhook verification (`POST /wp-json/ghostbill/v1/webhook`), and 32 zero-dependency PHP unit tests
- Added `WooCommerce Plugin Tests` CI job in `.github/workflows/ci.yml` (`php -l` and PHP unit suite)

## [sdk-v0.2.0] - 2026-12-18

### Added

- Implemented complete `ghostbill-python` `0.2.0` SDK (`GhostBill` sync client, `AsyncGhostBill` async client, 9 resource namespaces, retry/backoff, Tor SOCKS5 `proxy` option, path-traversal guards, `ghostbill.webhooks` HMAC-SHA256 `v2`/`v1` verification, and 54 `httpx.MockTransport` unit tests)
- Added `docs/SECURITY-AUDIT.md` summarizing clean static analysis (`ruff`, `bandit`, `semgrep`) and automated test verification
- Added runnable merchant integration examples under `examples/` (`merchant_quickstart.py`, `fastapi_webhook_receiver.py`)

### Changed

- Upgraded `ghostbill-python` classifier to Beta (`0.2.0`) and bumped GitHub Actions workflow dependencies (`actions/checkout` `7.0.1`, `actions/setup-python` `7.1.0`)
- Added `.github/workflows/publish-sdk.yml` for tag-triggered PyPI OIDC Trusted Publishing (`sdk-v*`) with SHA-pinned GitHub Actions

## [1.3-rc4] - 2026-12-18

### Security

- Disabled `/openapi.json` alongside `/docs` and `/redoc` when `DEBUG=false`, preventing schema and internal endpoint metadata exposure in production
- Refactored `data_retention.py` cleanup queries to static SQL statements (zero Bandit static security findings across backend, CLI, and SDK)
- Expanded CI security and quality gates with Ruff Unicode checks (`RUF001-003`), `bandit`, and automated `ghostbill-python` SDK tests

### Changed

- Version bumped across core, config, environment templates, and documentation to `1.3-rc4`
- Standardized codebase comments, CLI output, checkout template (`pay.html`), and public documentation (`README.md`, `CONTRIBUTING.md`, `SECURITY.md`, `docs/*.md`)
- Added repository social banner (`assets/ghostbill_social_1280x640.png`) and Open Core edition overview

## [1.3-rc3] - 2026-05-24

### Security

- Bound `wallet-rpc` to the Docker bridge gateway interface (`172.23.0.1`) instead of public interfaces
- Enforced strict AAD validation in AES-GCM decryption without silent unauthenticated fallback
- Added Redis password authentication (`requirepass`) across compose and task helpers
- Switched backend container runtime to non-root user (`uid 1001`)

### Fixed

- Aligned version numbers across configuration files and templates
- Updated API key `updated_at` timestamp tracking and SSH hardening script distro portability

## [1.3-rc2] - 2026-05-24

### Changed

- Updated public release-candidate documentation and corporate attribution (`Gexiro Global Enterprises Ltd`)
- Separated landing site source from core repository and replaced direct email references with `ghostbill.org`

## [1.3-rc1] - 2026-05-24

### Added

- GitHub Actions CI pipeline and local runner (`scripts/ci-test.sh`) with isolated `docker-compose.test.yml`
- Baseline raw-SQL Alembic migration covering core DDL for clean installations from an empty database
- `.env.test.example` with non-production test configuration

## [1.3-beta] - 2026-05-24

### Security & Hardening

- **Schema integrity:** Added unique constraints on `(invoice_id, tx_hash)` and subaddress coordinates, foreign-key indexes, check constraints, and explicit `ON DELETE` rules
- **Auth & middleware:** Added trusted-proxy XFF handling, internal bearer verification, handler-level log redaction, timing-equalized API key lookup, and tenant-scoped cursor pagination
- **Settlement correctness:** Enforced 10-confirmation settlement, automatic chain-reorg reversal for paid invoices, full-amount requirement on `late_paid`, cancelled-invoice exception logging, and atomic XMR validation
- **Subscriptions & public checkout:** Synchronized grace deadlines with invoice expiry, centralized state transition guards, cached QR SVGs in Redis, and stripped sensitive metadata from public invoice responses by default
- **Background workers & crypto:** Added Redis distributed leases on all 6 background loops, atomic `SKIP LOCKED` webhook claiming, SSRF blocking, HMAC replay headers, 256-bit key material, and child-first data retention deletes
- **Service-level test suite:** Rebuilt integration tests (`tests/wave5/`) exercising real service boundaries, concurrency, reorg flows, and cross-merchant authorization isolation

## [1.2.0-beta] - 2026-05-01

### Added

- License system across 4 tiers (Community, Starter, Growth, Enterprise), key generation, admin CRUD, and public verification endpoint
- Dashboard license gating support

## [1.1.0-beta] - 2026-04-27

### Added

- Pre-payment model (1-36 periods upfront with configurable discounts) and trial periods (1-365 days)
- Subscription pending updates, deterministic billing anchors, analytics endpoints, and SSE payment page streaming
- Stripe-compatible cursor pagination, Monero signature dashboard auth, operator admin endpoints, and webhook Dead Letter Queue (22 event types)

## [1.0.0-beta] - 2026-02-12

### Added

- Core Monero payment processor: invoice creation, per-invoice subaddresses, payment detection, 7 invoice statuses, basic recurring subscriptions, HMAC-SHA256 webhooks, API keys, Docker Compose stack, and Tor support
