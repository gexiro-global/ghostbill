## Summary

<!-- Describe what this change does and why. -->

## Security & Trust Boundaries

- [ ] No spend keys, `.env` secrets, view keys, or credentials included
- [ ] Non-custodial boundaries, AAD encryption, SSRF protections, and fail-closed rate limits preserved
- [ ] Production `/openapi.json`, `/docs`, and `/redoc` remain disabled when `DEBUG=false`

## Verification

- [ ] `ruff check` & `ruff format --check` pass (`backend`, `tests`, `cli`, `scripts`, `ghostbill-python`)
- [ ] `bandit -q -ll -r backend/app cli ghostbill-python/src` reports 0 findings
- [ ] `pytest` passes on affected suites (and `docker compose -f docker-compose.test.yml` for integration changes)
