from __future__ import annotations

import json
from typing import Any

import httpx
import pytest

from ghostbill import AsyncGhostBill
from ghostbill.errors import NetworkError, RateLimitError, RequestTimeoutError, ServerError, ValidationError

API_KEY = "gb_test_async_1234567890"
BASE_URL = "https://ghostbill.example"


def _make_async_client(handler: Any, *, max_retries: int = 2) -> AsyncGhostBill:
    return AsyncGhostBill(
        API_KEY,
        base_url=BASE_URL,
        max_retries=max_retries,
        retry_backoff=0.0,
        transport=httpx.MockTransport(handler),
    )


@pytest.mark.asyncio
async def test_async_client_end_to_end_routes() -> None:
    calls: list[tuple[str, str, Any]] = []

    async def handler(request: httpx.Request) -> httpx.Response:
        assert request.headers["Authorization"] == f"Bearer {API_KEY}"
        body = json.loads(request.content.decode("utf-8")) if request.content else None
        calls.append((request.method, request.url.path, body))
        if request.url.path == "/v1/api-keys/key_1" and request.method == "DELETE":
            return httpx.Response(204)
        return httpx.Response(200, json={"ok": True, "path": request.url.path})

    async with _make_async_client(handler) as client:
        assert (await client.health())["path"] == "/health"
        assert (await client.price.get())["path"] == "/v1/price"
        await client.merchants.me()
        await client.invoices.create("0.75", description="Async invoice")
        await client.invoices.list(status="paid")
        await client.invoices.get("inv_async")
        await client.invoices.cancel("inv_async")
        await client.payments.list(invoice_id="inv_async")
        await client.customers.create(email="async@example.com")
        await client.subscriptions.create("cust_1", "0.2", 30)
        await client.subscriptions.prepay("sub_1", 2)
        await client.subscriptions.renewal_log("sub_1")
        await client.webhooks.list_dead_letters(resolved=True)
        await client.webhooks.retry_dead_letter("dlq_1")
        assert await client.api_keys.revoke("key_1") is None
        await client.analytics.revenue(period="7d")

    assert ("POST", "/v1/invoices", {"amount_xmr": "0.75", "description": "Async invoice"}) in calls
    assert ("POST", "/v1/subscriptions/sub_1/prepay", {"periods": 2}) in calls
    assert ("DELETE", "/v1/api-keys/key_1", None) in calls


@pytest.mark.asyncio
async def test_async_retry_and_error_handling() -> None:
    attempts = 0

    async def rate_limited(_: httpx.Request) -> httpx.Response:
        nonlocal attempts
        attempts += 1
        return httpx.Response(429, json={"detail": "Limit reached"}, headers={"Retry-After": "0"})

    async with _make_async_client(rate_limited, max_retries=1) as client:
        with pytest.raises(RateLimitError) as exc_info:
            await client.analytics.subscriptions()
    assert attempts == 2
    assert exc_info.value.retry_after == 0.0

    async def timeout_handler(request: httpx.Request) -> httpx.Response:
        raise httpx.ConnectTimeout("timeout", request=request)

    async with _make_async_client(timeout_handler, max_retries=0) as client:
        with pytest.raises(RequestTimeoutError):
            await client.health()

    async def transport_err(request: httpx.Request) -> httpx.Response:
        raise httpx.ConnectError("down", request=request)

    async with _make_async_client(transport_err, max_retries=0) as client:
        with pytest.raises(NetworkError):
            await client.health()

    async def server_502(_: httpx.Request) -> httpx.Response:
        return httpx.Response(502, json={"detail": "Bad gateway"})

    async with _make_async_client(server_502, max_retries=0) as client:
        with pytest.raises(ServerError):
            await client.invoices.list()

    async with _make_async_client(server_502, max_retries=0) as client:
        with pytest.raises(ValidationError):
            await client.subscriptions.get("../secret")
