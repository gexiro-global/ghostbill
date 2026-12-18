# Security Policy

## Reporting a Vulnerability

Please do not open public GitHub issues for security vulnerabilities.

Current disclosure instructions and security contact details are published at:

https://ghostbill.org/security

Never include private spend keys, wallet seeds, production `.env` secrets, customer records, or live exploit payloads against third-party deployments.

## Scope

**In scope:**
- GhostBill backend API (`backend/app/`)
- Database schema and Alembic migrations (`backend/migrations/`)
- Authentication, session, and API key verification logic
- Webhook signing, SSRF filtering, and delivery queue logic
- Payment detection, confirmation threshold, settlement, and chain reorg reversal
- Subscription lifecycle and state transitions
- `ghostbill-python` SDK (`ghostbill-python/`)

**Out of scope:**
- Public marketing website (`ghostbill.org` static content)
- Upstream Monero protocol or `monero-wallet-rpc` bugs
- Third-party upstream dependency advisories without a reachable GhostBill vector
- Denial-of-service or social engineering tests

## Security Architecture & Verification

GhostBill's codebase is hardened around deterministic state transitions and defense-in-depth controls:

| Control Domain | Implemented Safeguards |
|---|---|
| Schema Integrity | Explicit foreign-key `ON DELETE` rules, check constraints, and unique invoice/subaddress indexes |
| Auth & Perimeter | Trusted-proxy-aware rate limiting, timing-normalized API key checks, internal bearer auth, log redaction |
| Payment Settlement | Confirmed-only settlement (10 confirmations), automatic reorg reversal, atomic piconero validation |
| Subscription Lifecycle | Strict transition guards, synchronized grace/expiry bounds, idempotent prepay fulfillment |
| Background & Crypto | Redis distributed leases, `FOR UPDATE SKIP LOCKED` webhook claiming, SSRF filter, AES-GCM contextual AAD |
| Production Hardening | Non-root container (`uid 1001`), Redis `requirepass`, `/openapi.json` & `/docs` disabled when `DEBUG=false` |

See [docs/SECURITY.md](docs/SECURITY.md) for the complete technical threat model and [docs/SECURITY-AUDIT.md](docs/SECURITY-AUDIT.md) for verified static analysis and test results.

## Disclosure

We follow coordinated vulnerability disclosure for good-faith reports.
