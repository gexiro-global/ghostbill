# GhostBill Security Audit & Verification Summary

**Baseline:** `v1.3-rc4` (`main` + `ghostbill-python 0.2.0`)
**Repository:** [https://github.com/gexiro-global/ghostbill](https://github.com/gexiro-global/ghostbill)
**Audit Date:** 2026-12-18

---

## 1. Audit Scope

This report summarizes source-level static analysis, dependency/secret scanning, cryptographic control inspection, and automated test verification across:

- **Backend API & Workers (`backend/app/`)** - FastAPI application, SQLAlchemy models, authentication/session logic, rate limiter, settlement engine, chain reorg reversal, and webhook dispatcher
- **Operator CLI (`cli/`)** - Administrative and merchant tooling
- **Python SDK (`ghostbill-python/src/`)** - Synchronous (`GhostBill`), asynchronous (`AsyncGhostBill`), and HMAC-SHA256 webhook verification module (`ghostbill.webhooks`)
- **Production Runtime Controls** - Container isolation, Redis authentication, network egress proxy, and disabled OpenAPI exposure (`DEBUG=false`)

Out of scope for this report: upstream Monero `monerod`/`monero-wallet-rpc` binaries, third-party hosting environments, and static website marketing pages (`ghostbill.org`).

---

## 2. Automated Static Analysis & Test Results

All checks below ran cleanly after the `ghostbill-python 0.2.0` upgrade on 2026-12-18:

| Check | Tool / Command | Result | Scope & Notes |
|---|---|---|---|
| Linting (Backend & CLI) | `ruff check --config backend/pyproject.toml backend/app/ cli/` | PASS (`0` issues) | `ruff 0.15.12`, strict `E/F/W/I/B/UP` + Unicode checks |
| Formatting (Backend & CLI) | `ruff format --check --config backend/pyproject.toml backend/app/ cli/` | PASS (`68` files) | Deterministic formatting across backend & CLI |
| Linting (Python SDK) | `ruff check --config ghostbill-python/pyproject.toml ghostbill-python/src/ ghostbill-python/tests/` | PASS (`0` issues) | Covers `ghostbill-python 0.2.0` and full SDK test suite |
| Formatting (Python SDK) | `ruff format --check --config ghostbill-python/pyproject.toml ghostbill-python/src/ ghostbill-python/tests/` | PASS (`19` files) | Clean formatting and ASCII hygiene (`RUF001-003`) |
| SAST Security Scan | `bandit -q -ll -r backend/app cli ghostbill-python/src` | PASS (`0` findings) | `bandit 1.9.4`, medium/high severity filter (`-ll`) |
| AST / Secret Rule Scan | `semgrep scan --config p/python --config p/security-audit --config p/secrets` | PASS (`0` true positives) | `semgrep 1.182.1`, `0` errors; `2` triaged false positives (see Section 3) |
| Python SDK Tests | `pytest ghostbill-python/tests -v` | PASS (`54` passed) | Zero-network `httpx.MockTransport` + webhook `v2`/`v1` verification |
| Backend Domain Tests | `PYTHONPATH=backend pytest tests/wave3a tests/wave3b tests/wave4 -q` | PASS (`48` passed) | Pure service/domain logic, state transitions, and guards |
| Full Container E2E CI | `.github/workflows/ci.yml` (`Build, Migrate & Test`) | Automated on PR/main | Clean PostgreSQL 16 + Redis 7 + Alembic migration + `tests/wave5` |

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
- **SSRF, Path Safety & Egress Isolation:** Webhook URLs pass SSRF validation against loopback/private targets, outbound traffic routes through Tor SOCKS5 when configured, `ghostbill-python` escapes path parameters via `safe_path_segment` (blocking `/`, `\`, `.`, `..`, and blank identifiers before issuing HTTP requests), and `follow_redirects=False` prevents credential forwarding on redirects.
- **Payment Settlement & Reorg Resilience:** Invoices settle only after `10` Monero confirmations (`confirmations >= 10`), enforce atomic piconero validation, and automatically handle chain reorganization reversals (`invoice.reverted`).
- **Production Perimeter Hardening:** Backend containers run unprivileged (`uid 1001`), Redis enforces `requirepass`, OpenAPI/Swagger endpoints (`/openapi.json`, `/docs`) return `404` when `DEBUG=false`, and GitHub Private Vulnerability Reporting, Secret Scanning, Push Protection, and Dependabot security updates are active.

---

## 5. Coordinated Vulnerability Disclosure

- Disclosure policy and PGP/contact channel: [https://ghostbill.org/security](https://ghostbill.org/security) and [/.well-known/security.txt](https://ghostbill.org/.well-known/security.txt)
- Repository reporting rules: [SECURITY.md](../SECURITY.md) (or GitHub Private Vulnerability Reporting on `gexiro-global/ghostbill`)
- Technical threat model: [docs/SECURITY.md](SECURITY.md)
