from __future__ import annotations

import json
from typing import Any

import httpx
import pytest

from ghostbill import GhostBill, __version__
from ghostbill.errors import (
    APIError,
    AuthenticationError,
    AuthorizationError,
    ConfigurationError,
    ConflictError,
    NetworkError,
    NotFoundError,
    RateLimitError,
    RequestTimeoutError,
    ServerError,
    ValidationError,
)

API_KEY = "gb_test_secret_1234567890"
BASE_URL = "https://ghostbill.example"


def _make_client(handler: Any, *, max_retries: int = 2) -> GhostBill:
    return GhostBill(
        API_KEY,
        base_url=BASE_URL,
        max_retries=max_retries,
        retry_backoff=0.0,
        transport=httpx.MockTransport(handler),
    )


def test_all_sync_resource_routes() -> None:
    recorded: list[tuple[str, str, str, Any]] = []

    def handler(request: httpx.Request) -> httpx.Response:
        assert request.headers["Authorization"] == f"Bearer {API_KEY}"
        assert request.headers["User-Agent"].startswith(f"ghostbill-python/{__version__}")
        body = json.loads(request.content.decode("utf-8")) if request.content else None
        recorded.append((request.method, request.url.path, request.url.query.decode("utf-8"), body))
        return httpx.Response(200, json={"ok": True, "path": request.url.path})

    with _make_client(handler) as client:
        assert client.health()["path"] == "/health"
        assert client.price.get()["path"] == "/v1/price"
        client.merchants.register("4" + "A" * 94, "a" * 64, name="Acme")
        client.merchants.me()
        client.merchants.update(webhook_url="https://hook.example/gb")
        client.merchants.regenerate_webhook_secret()

        client.invoices.create("0.25", description="Test", expires_in=1800, metadata={"k": "v"})
        client.invoices.list(status="pending", limit=10, starting_after="inv_0")
        client.invoices.get("inv_1")
        client.invoices.cancel("inv_1")

        client.payments.list(invoice_id="inv_1", status="confirmed", limit=25)
        client.payments.get("pay_1")

        client.customers.create(external_id="u1", email="u1@example.com")
        client.customers.list(limit=20)
        client.customers.get("cust_1")
        client.customers.update("cust_1", email="u2@example.com")

        client.subscriptions.create("cust_1", "0.5", 30, trial_days=7)
        client.subscriptions.list(status="active", customer_id="cust_1")
        client.subscriptions.get("sub_1")
        client.subscriptions.update("sub_1", amount_xmr="0.6")
        client.subscriptions.pause("sub_1")
        client.subscriptions.resume("sub_1")
        client.subscriptions.cancel("sub_1")
        client.subscriptions.prepay("sub_1", 3)
        client.subscriptions.renewal_log("sub_1", limit=15)

        client.webhooks.list(status="failed", limit=5)
        client.webhooks.get("del_1")
        client.webhooks.retry("del_1")
        client.webhooks.list_dead_letters(resolved=False, limit=10)
        client.webhooks.retry_dead_letter("dlq_1")

        client.api_keys.create(label="CI", environment="test")
        client.api_keys.list(limit=10)
        client.api_keys.revoke("key_1")

        client.analytics.revenue(period="90d")
        client.analytics.invoices(period_days=14)
        client.analytics.subscriptions()

    methods_paths = [(m, p) for m, p, _, _ in recorded]
    assert methods_paths == [
        ("GET", "/health"),
        ("GET", "/v1/price"),
        ("POST", "/v1/merchants"),
        ("GET", "/v1/merchants/me"),
        ("PATCH", "/v1/merchants/me"),
        ("POST", "/v1/merchants/me/webhook-secret"),
        ("POST", "/v1/invoices"),
        ("GET", "/v1/invoices"),
        ("GET", "/v1/invoices/inv_1"),
        ("POST", "/v1/invoices/inv_1/cancel"),
        ("GET", "/v1/payments"),
        ("GET", "/v1/payments/pay_1"),
        ("POST", "/v1/customers"),
        ("GET", "/v1/customers"),
        ("GET", "/v1/customers/cust_1"),
        ("PATCH", "/v1/customers/cust_1"),
        ("POST", "/v1/subscriptions"),
        ("GET", "/v1/subscriptions"),
        ("GET", "/v1/subscriptions/sub_1"),
        ("PATCH", "/v1/subscriptions/sub_1"),
        ("POST", "/v1/subscriptions/sub_1/pause"),
        ("POST", "/v1/subscriptions/sub_1/resume"),
        ("POST", "/v1/subscriptions/sub_1/cancel"),
        ("POST", "/v1/subscriptions/sub_1/prepay"),
        ("GET", "/v1/subscriptions/sub_1/renewal-log"),
        ("GET", "/v1/webhooks"),
        ("GET", "/v1/webhooks/del_1"),
        ("POST", "/v1/webhooks/del_1/retry"),
        ("GET", "/v1/webhooks/dead-letters"),
        ("POST", "/v1/webhooks/dead-letters/dlq_1/retry"),
        ("POST", "/v1/api-keys"),
        ("GET", "/v1/api-keys"),
        ("DELETE", "/v1/api-keys/key_1"),
        ("GET", "/v1/analytics/revenue"),
        ("GET", "/v1/analytics/invoices"),
        ("GET", "/v1/analytics/subscriptions"),
    ]
    assert recorded[7][2] == "status=pending&limit=10&starting_after=inv_0"
    assert recorded[28][2] == "resolved=false&limit=10"
    assert recorded[23][3] == {"periods": 3}


@pytest.mark.parametrize(
    ("status_code", "payload", "expected_cls"),
    [
        (400, {"detail": "Bad input"}, ValidationError),
        (401, {"detail": "Invalid API key."}, AuthenticationError),
        (403, {"detail": "Forbidden"}, AuthorizationError),
        (404, {"detail": "Invoice not found"}, NotFoundError),
        (409, {"detail": "Already cancelled"}, ConflictError),
        (
            422,
            {"detail": [{"loc": ["body", "amount_xmr"], "msg": "must be positive", "type": "value_error"}]},
            ValidationError,
        ),
        (429, {"detail": "Slow down"}, RateLimitError),
        (500, {"detail": "Internal failure"}, ServerError),
        (418, {"detail": "Teapot"}, APIError),
    ],
)
def test_http_status_error_mapping(status_code: int, payload: dict[str, Any], expected_cls: type[APIError]) -> None:
    def handler(_: httpx.Request) -> httpx.Response:
        headers = {"X-Request-Id": "req_999"}
        if status_code == 429:
            headers["Retry-After"] = "7"
        return httpx.Response(status_code, json=payload, headers=headers)

    with _make_client(handler, max_retries=0) as client:
        with pytest.raises(expected_cls) as exc_info:
            client.invoices.get("inv_x")

    err = exc_info.value
    assert err.status_code == status_code
    assert err.request_id == "req_999"
    if isinstance(err, RateLimitError):
        assert err.retry_after == 7.0
    if status_code == 422:
        assert isinstance(err, ValidationError)
        assert err.errors == [{"field": "body.amount_xmr", "message": "must be positive", "code": "value_error"}]


def test_retry_policy_get_503_and_post_429_no_post_503() -> None:
    calls = 0

    def get_flaky_handler(_: httpx.Request) -> httpx.Response:
        nonlocal calls
        calls += 1
        if calls < 3:
            return httpx.Response(503, json={"detail": "Busy"})
        return httpx.Response(200, json={"status": "healthy"})

    with _make_client(get_flaky_handler, max_retries=2) as client:
        assert client.health() == {"status": "healthy"}
    assert calls == 3

    post_calls = 0

    def post_429_then_ok(_: httpx.Request) -> httpx.Response:
        nonlocal post_calls
        post_calls += 1
        if post_calls == 1:
            return httpx.Response(429, json={"detail": "Rate limit"}, headers={"Retry-After": "0"})
        return httpx.Response(201, json={"id": "inv_new"})

    with _make_client(post_429_then_ok, max_retries=1) as client:
        assert client.invoices.create("1.0") == {"id": "inv_new"}
    assert post_calls == 2

    post_503_calls = 0

    def post_503(_: httpx.Request) -> httpx.Response:
        nonlocal post_503_calls
        post_503_calls += 1
        return httpx.Response(503, json={"detail": "Gateway busy"})

    with _make_client(post_503, max_retries=3) as client:
        with pytest.raises(ServerError):
            client.invoices.create("1.0")
    assert post_503_calls == 1


def test_timeout_network_and_path_traversal_guards() -> None:
    def timeout_handler(request: httpx.Request) -> httpx.Response:
        raise httpx.ReadTimeout("timed out", request=request)

    with _make_client(timeout_handler, max_retries=1) as client:
        with pytest.raises(RequestTimeoutError):
            client.health()

    def connect_handler(request: httpx.Request) -> httpx.Response:
        raise httpx.ConnectError("refused", request=request)

    with _make_client(connect_handler, max_retries=1) as client:
        with pytest.raises(NetworkError):
            client.health()

    called = False

    def should_not_run(_: httpx.Request) -> httpx.Response:
        nonlocal called
        called = True
        return httpx.Response(200, json={})

    with _make_client(should_not_run) as client:
        for bad_id in ("", "  ", "../admin", "a/b", "a\\b"):
            with pytest.raises(ValidationError):
                client.invoices.get(bad_id)
    assert not called


def test_transport_option_validation() -> None:
    with pytest.raises(ConfigurationError):
        GhostBill(API_KEY, base_url=BASE_URL, retry_backoff=-0.1)
    with pytest.raises(ConfigurationError):
        GhostBill(API_KEY, base_url=BASE_URL, proxy="   ")
