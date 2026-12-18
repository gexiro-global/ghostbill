# Contributing to GhostBill

Thank you for contributing to GhostBill. This guide covers local setup, code standards, pull request workflow, and security disclosure rules.

---

## Getting Started

1. Fork `https://github.com/gexiro-global/ghostbill`
2. Clone your fork: `git clone https://github.com/YOUR_USERNAME/ghostbill.git`
3. Create a feature branch: `git checkout -b feature/your-feature-name`
4. Verify the clean baseline test stack before making changes:

```bash
cp .env.test.example .env.test
./scripts/ci-test.sh
```

---

## Verification & Quality Gates

CI enforces all of the following checks on every pull request:

```bash
# Backend and CLI lint, formatting, and Unicode hygiene (RUF001-003)
ruff check --config backend/pyproject.toml backend/app/ cli/
ruff format --check --config backend/pyproject.toml backend/app/ cli/

# Python SDK lint, formatting, and tests
ruff check --config ghostbill-python/pyproject.toml ghostbill-python/src/ ghostbill-python/tests/
ruff format --check --config ghostbill-python/pyproject.toml ghostbill-python/src/ ghostbill-python/tests/
PYTHONPATH=ghostbill-python/src pytest ghostbill-python/tests -v

# Static security check
bandit -q -ll -r backend/app cli ghostbill-python/src

# Full Docker build, empty-DB migration, and service-level suite
./scripts/ci-test.sh
```

---

## Code Style

**Python (Backend, CLI, SDK):**
- Python `3.12+` for backend (`3.10+` for `ghostbill-python` SDK)
- Type hints on public function signatures and concise docstrings on modules/classes/public functions
- `async`/`await` for I/O in backend services and routes
- Represent all Monero amounts internally in atomic units (piconero integers)
- Keep code ASCII-clean (`RUF001-003` enabled) and avoid `print()` debugging in server code (use structured logging)
- Never commit secrets, wallet files, or `.env` files

---

## Pull Request Process

1. Keep one focused feature or fix per PR.
2. Add or update tests covering the changed behavior.
3. Update `docs/API.md` or `docs/WEBHOOKS.md` if endpoints, payloads, or event types change.
4. Confirm all CI gates pass cleanly.

**PR title convention:** `[area] Short imperative summary` (e.g. `[backend] Add invoice expiry grace check`, `[sdk] Expose invoice list pagination`, `[docs] Clarify wallet-rpc bind configuration`).

---

## Reporting Security Issues

Do **not** open a public GitHub issue for security vulnerabilities.

Follow the coordinated disclosure instructions in [SECURITY.md](SECURITY.md) or visit [https://ghostbill.org/security](https://ghostbill.org/security).

---

## License

By contributing to GhostBill, you agree that contributions to the core repository are licensed under [AGPL-3.0](LICENSE) (and contributions under `ghostbill-python/` under [Apache-2.0](ghostbill-python/LICENSE)).
