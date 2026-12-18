# ghostbill

Official Python SDK (`0.2.1`) for the self-hosted [GhostBill](https://ghostbill.org) Monero billing engine.

- Synchronous (`GhostBill`) and asynchronous (`AsyncGhostBill`) HTTP clients over `httpx`
- Automatic retry/backoff on `429` (`Retry-After`) and idempotent `502`/`503`/`504` / transport failures
- Constant-time HMAC-SHA256 `v2` & `v1` webhook verification with replay-window enforcement (`ghostbill.webhooks`)
- Full coverage of GhostBill API resources: `merchants`, `invoices`, `payments`, `customers`, `subscriptions`, `webhooks`, `api_keys`, `analytics`, `price`, and `health()`
- Tor / SOCKS5 proxy support (`proxy="socks5://127.0.0.1:9050"`)

## Installation

Install from [GitHub Releases](https://github.com/gexiro-global/ghostbill/releases) (or PyPI `pip install ghostbill` once the `sdk-v0.2.1` release tag publishes via PyPI OIDC), or from a local checkout:

```bash
pip install -e ./ghostbill-python
# Or install a tagged release wheel from GitHub Releases (see releases page for exact tag asset URL)
```

Tagged `sdk-v*` releases also support zero-secret PyPI OIDC Trusted Publishing via `.github/workflows/publish-sdk.yml`.

## Quickstart (Sync)

```python
from ghostbill import GhostBill

with GhostBill(
    api_key="gb_live_...",
    base_url="https://your-ghostbill.example",
) as client:
    invoice = client.invoices.create(
        amount_xmr="0.25",
        description="VPN Pro - Monthly",
        expires_in=1800,
        metadata={"order_id": "ord_123"},
    )
    print(invoice["id"], invoice["address"])
```

Environment variables `GHOSTBILL_API_KEY` and `GHOSTBILL_BASE_URL` are used automatically when constructor arguments are omitted.

## Async Client

```python
import asyncio
from ghostbill import AsyncGhostBill


async def main() -> None:
    async with AsyncGhostBill(
        api_key="gb_live_...",
        base_url="https://your-ghostbill.example",
    ) as client:
        sub = await client.subscriptions.create(
            customer_id="cust_uuid",
            amount_xmr="0.1",
            interval_days=30,
        )
        print(sub["id"], sub["status"])


asyncio.run(main())
```

## Webhook Verification (`v2` & `v1`)

GhostBill signs deliveries with `X-GhostBill-Signature-Version: v2`, signing `{timestamp}.{delivery_id}.{raw_body}` with HMAC-SHA256.

```python
from ghostbill import WebhookError, webhooks

try:
    event = webhooks.construct_event(
        payload=raw_request_bytes,
        headers=request.headers,
        secret="whsec_...",
        tolerance_seconds=300,
    )
except WebhookError as exc:
    raise RuntimeError(f"Rejected webhook: {exc}") from exc
```

## Error Hierarchy

All errors inherit from `GhostBillError`:

- `ConfigurationError`
- `APIError` -> `AuthenticationError` (`401`), `AuthorizationError` (`403`), `ValidationError` (`400`/`422`), `NotFoundError` (`404`), `ConflictError` (`409`), `RateLimitError` (`429`, exposes `.retry_after`), `ServerError` (`5xx`)
- `RequestTimeoutError`, `NetworkError`
- `WebhookError` -> `WebhookHeaderError`, `WebhookTimestampError`, `WebhookSignatureError`, `WebhookPayloadError`

## Development

```bash
pytest ghostbill-python/tests -v
```
