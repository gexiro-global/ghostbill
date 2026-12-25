"""Behavioral regression tests for Milestone M3 hardening (GB-020..GB-027)."""

from __future__ import annotations

import asyncio
import types
import uuid
from datetime import datetime, timedelta, timezone
from decimal import Decimal
from unittest.mock import patch

import httpx
import pytest
from fastapi.responses import PlainTextResponse
from sqlalchemy import select, update

from app.api.routes.admin import retry_dlq_entry
from app.config import Settings, settings
from app.core.rate_limit import TIER_LIMITS, RateTier
from app.core.tor_proxy import TorProxy
from app.db.models import (
    Invoice,
    InvoiceAddress,
    InvoiceStatus,
    Payment,
    PaymentStatus,
    Subscription,
    SubscriptionPayment,
    SubscriptionStatus,
    WebhookDeadLetter,
    WebhookDelivery,
    WebhookStatus,
)
from app.dependencies import get_redis
from app.middleware.rate_limiter import AUTH_FAIL_KEY_PREFIX, RateLimiterMiddleware
from app.services.expiration_service import expiration_service
from app.services.invoice_service import EXPIRES_IN_MAX, InvoiceService, InvoiceValidationError
from app.services.monero_rpc import MoneroRPC, MoneroRPCConnectionError
from app.services.payment_service import CONFIRMATION_THRESHOLD
from app.services.price_feed import CACHE_TTL_SECONDS, COINGECKO_COOLDOWN_KEY, PriceFeedService
from app.services.subscription_exceptions import SkipRenewalError, SubscriptionValidationError
from app.services.subscription_grace import handle_subscription_payment
from app.services.subscription_prepay import create_prepay_invoice, handle_prepay_payment
from app.services.subscription_renewal import create_renewal_invoice
from app.services.webhook_service import webhook_service
from app.tasks.data_retention import _cleanup_expired_invoices
from app.tasks.detection_engine import _scan_transfers
from app.tasks.detection_helpers import REDIS_LAST_SWEEP_KEY
from app.tasks.subscription_renewer import run_sweep

from .conftest import (
    PICONERO,
    _test_session_factory,
    attach_subscription_payment,
    auth_headers,
    cleanup_merchant,
    create_test_invoice,
    create_test_merchant,
    create_test_subscription,
    fake_tx_hash,
    handle_reorg_and_dispatch,
    process_transfer_and_dispatch,
    set_invoice_status,
    webhook_events,
)

pytestmark = pytest.mark.integration


async def test_reserved_prepay_metadata_rejected_and_cross_tenant_blocked(client, db_session, service_merchant):
    resp = await client.post(
        "/v1/invoices",
        headers=auth_headers(service_merchant["api_key"]),
        json={"amount_xmr": "0.1", "metadata": {"prepay": True, "periods": 12}},
    )
    assert resp.status_code == 422

    other = await create_test_merchant(db_session)
    try:
        _, victim_sub = await create_test_subscription(db_session, other["merchant_id"])
        orig_due = victim_sub.next_due_at

        forged_inv = await create_test_invoice(
            db_session,
            service_merchant["merchant_id"],
            amount_atomic=PICONERO // 10,
            metadata={"prepay": True, "subscription_id": str(victim_sub.id), "periods": 24, "discount_pct": 0},
        )
        await set_invoice_status(db_session, forged_inv.id, InvoiceStatus.paid)
        await handle_subscription_payment(db_session, forged_inv.id)
        await db_session.commit()
        await db_session.refresh(victim_sub)

        assert victim_sub.next_due_at == orig_due
        assert (await webhook_events(db_session, forged_inv.id)) == []
    finally:
        await cleanup_merchant(db_session, other["merchant_id"])


async def test_prepay_periods_bounded_and_real_prepay_succeeds_once(db_session, service_merchant, monkeypatch):
    service_merchant["merchant"].prepay_plans = [{"periods": 2, "discount_pct": 10}]
    await db_session.commit()
    _, sub = await create_test_subscription(db_session, service_merchant["merchant_id"])
    orig_due = sub.next_due_at

    with pytest.raises(SubscriptionValidationError):
        await create_prepay_invoice(db_session, service_merchant["merchant"], sub.id, periods=37)
    with pytest.raises(SubscriptionValidationError):
        await create_prepay_invoice(db_session, service_merchant["merchant"], sub.id, periods=True)

    oversized_inv = await create_test_invoice(
        db_session,
        service_merchant["merchant_id"],
        metadata={"prepay": True, "subscription_id": str(sub.id), "periods": 1_000_000, "discount_pct": 0},
    )
    assert await handle_prepay_payment(db_session, oversized_inv, sub) is False

    class DummyRPC:
        async def create_address(self, account_index=0, label=""):
            return {"address": "8" + uuid.uuid4().hex + uuid.uuid4().hex + uuid.uuid4().hex[:30], "address_index": 9991}

    monkeypatch.setattr("app.services.invoice_service.get_monero_rpc", lambda: DummyRPC())
    prepay_inv = await create_prepay_invoice(db_session, service_merchant["merchant"], sub.id, periods=2)
    await set_invoice_status(db_session, prepay_inv.id, InvoiceStatus.paid)

    await handle_subscription_payment(db_session, prepay_inv.id)
    await handle_subscription_payment(db_session, prepay_inv.id)
    await db_session.commit()
    await db_session.refresh(sub)

    rows = (
        (await db_session.execute(select(SubscriptionPayment).where(SubscriptionPayment.invoice_id == prepay_inv.id)))
        .scalars()
        .all()
    )
    assert len(rows) == 2
    assert sub.next_due_at > orig_due
    assert sub.prepay_invoice_id is None


async def test_nan_and_infinity_amounts_return_client_422(client, service_merchant):
    with pytest.raises(InvoiceValidationError):
        InvoiceService._parse_amount_xmr(Decimal("NaN"))
    with pytest.raises(InvoiceValidationError):
        InvoiceService._parse_amount_xmr("Infinity")

    for bad_amount in ("NaN", "Infinity", "-Infinity"):
        resp = await client.post(
            "/v1/invoices",
            headers=auth_headers(service_merchant["api_key"]),
            json={"amount_xmr": bad_amount, "expires_in": 600},
        )
        assert resp.status_code == 422


async def test_detection_scan_returns_none_on_rpc_error_and_revives_orphaned_payment(
    db_session, service_merchant, monkeypatch
):
    class BrokenRPC:
        async def get_transfers(self, **_kwargs):
            raise MoneroRPCConnectionError("wallet-rpc offline")

    monkeypatch.setattr("app.tasks.detection_engine.get_monero_rpc", lambda: BrokenRPC())
    assert await _scan_transfers(db_session, min_height=100, max_height=120) is None

    invoice = await create_test_invoice(db_session, service_merchant["merchant_id"])
    tx_hash = fake_tx_hash()
    payment = await process_transfer_and_dispatch(
        db_session,
        account_index=0,
        address_index=invoice._test_addr_idx,
        tx_hash=tx_hash,
        amount_atomic=invoice.amount_atomic,
        confirmations=CONFIRMATION_THRESHOLD,
        block_height=500,
    )
    await db_session.commit()

    await handle_reorg_and_dispatch(db_session, payment)
    await db_session.commit()
    await db_session.refresh(payment)
    await db_session.refresh(invoice)
    assert payment.status == PaymentStatus.orphaned
    assert invoice.status == InvoiceStatus.pending

    await process_transfer_and_dispatch(
        db_session,
        account_index=0,
        address_index=invoice._test_addr_idx,
        tx_hash=tx_hash,
        amount_atomic=invoice.amount_atomic,
        confirmations=CONFIRMATION_THRESHOLD,
        block_height=502,
    )
    await process_transfer_and_dispatch(
        db_session,
        account_index=0,
        address_index=invoice._test_addr_idx,
        tx_hash=tx_hash,
        amount_atomic=invoice.amount_atomic,
        confirmations=CONFIRMATION_THRESHOLD,
        block_height=502,
    )
    await db_session.commit()
    await db_session.refresh(payment)
    await db_session.refresh(invoice)

    assert payment.status == PaymentStatus.confirmed
    assert invoice.status == InvoiceStatus.paid
    events = await webhook_events(db_session, invoice.id)
    assert events.count("invoice.paid") == 2  # initial confirm + revival from pending
    assert "payment.confirmed" in events


async def test_monero_rpc_retries_without_closing_shared_client():
    rpc = MoneroRPC()
    calls = 0

    class FlakyClient:
        is_closed = False
        closed = False

        async def post(self, _url, json):
            nonlocal calls
            calls += 1
            if calls == 1:
                raise httpx.ConnectError("transient failure")
            return httpx.Response(
                200,
                json={"jsonrpc": "2.0", "id": json["id"], "result": {"height": 42}},
                request=httpx.Request("POST", "http://127.0.0.1:18083/json_rpc"),
            )

        async def aclose(self):
            self.closed = True
            self.is_closed = True

    shared = FlakyClient()
    rpc._client = shared
    with patch("app.services.monero_rpc.asyncio.sleep", return_value=None):
        height = await rpc.get_height()

    assert height == 42
    assert calls == 2
    assert shared.closed is False


async def test_retention_default_720h_and_single_statement_cascade(db_session, service_merchant, monkeypatch):
    assert Settings.model_fields["invoice_retention_hours"].default == 720
    monkeypatch.setattr(settings, "invoice_retention_hours", 720)

    now = datetime.now(timezone.utc)
    inv_72h = await create_test_invoice(db_session, service_merchant["merchant_id"], status=InvoiceStatus.expired)
    inv_800h = await create_test_invoice(db_session, service_merchant["merchant_id"], status=InvoiceStatus.expired)
    await db_session.execute(
        update(Invoice).where(Invoice.id == inv_72h.id).values(updated_at=now - timedelta(hours=72))
    )
    await db_session.execute(
        update(Invoice).where(Invoice.id == inv_800h.id).values(updated_at=now - timedelta(hours=800))
    )
    await db_session.commit()

    await _cleanup_expired_invoices(db_session)
    await db_session.commit()

    remaining = set(
        (await db_session.execute(select(Invoice.id).where(Invoice.id.in_([inv_72h.id, inv_800h.id])))).scalars()
    )
    assert inv_72h.id in remaining
    assert inv_800h.id not in remaining
    addrs_left = (
        (await db_session.execute(select(InvoiceAddress).where(InvoiceAddress.invoice_id == inv_800h.id)))
        .scalars()
        .all()
    )
    assert addrs_left == []


async def test_subscription_renewer_terminates_on_unpaid_and_expires_partial(db_session, service_merchant, monkeypatch):
    monkeypatch.setattr("app.tasks.subscription_renewer.async_session", _test_session_factory)
    _, sub_unpaid = await create_test_subscription(
        db_session,
        service_merchant["merchant_id"],
        status=SubscriptionStatus.active,
        next_due_at=datetime.now(timezone.utc) - timedelta(hours=2),
    )
    unpaid_inv = await create_test_invoice(
        db_session,
        service_merchant["merchant_id"],
        status=InvoiceStatus.partially_paid,
        expires_at=datetime.now(timezone.utc) + timedelta(hours=1),
    )
    await attach_subscription_payment(
        db_session, sub_unpaid, unpaid_inv, period_start=datetime.now(timezone.utc) - timedelta(days=5)
    )

    # Past-due subscription whose expired invoice triggers hard grace even after invoice expiry
    _, sub_grace = await create_test_subscription(
        db_session,
        service_merchant["merchant_id"],
        status=SubscriptionStatus.past_due,
        next_due_at=datetime.now(timezone.utc) + timedelta(days=20),
    )
    grace_inv = await create_test_invoice(
        db_session,
        service_merchant["merchant_id"],
        status=InvoiceStatus.expired,
        expires_at=datetime.now(timezone.utc) - timedelta(hours=1),
    )
    await attach_subscription_payment(
        db_session, sub_grace, grace_inv, period_start=datetime.now(timezone.utc) - timedelta(days=10)
    )

    summary = await asyncio.wait_for(run_sweep(), timeout=5.0)
    await db_session.refresh(sub_unpaid)
    await db_session.refresh(sub_grace)
    assert summary["skipped"] >= 1
    assert sub_grace.status == SubscriptionStatus.expired

    # Overdue partially_paid without mempool tx expires cleanly via ExpirationService
    overdue_partial = await create_test_invoice(
        db_session,
        service_merchant["merchant_id"],
        status=InvoiceStatus.partially_paid,
        expires_at=datetime.now(timezone.utc) - timedelta(minutes=5),
    )
    db_session.add(
        Payment(
            invoice_id=overdue_partial.id,
            tx_hash=fake_tx_hash(),
            amount_atomic=PICONERO // 4,
            amount_xmr=Decimal("0.25"),
            confirmations=CONFIRMATION_THRESHOLD,
            status=PaymentStatus.confirmed,
        )
    )
    await db_session.commit()

    expired_ids = await expiration_service.expire_pending_invoices(db_session)
    await db_session.commit()
    await db_session.refresh(overdue_partial)
    assert str(overdue_partial.id) in expired_ids
    assert overdue_partial.status == InvoiceStatus.expired


async def test_renewal_missing_merchant_raises_and_clamps_expiry(db_session, service_merchant, monkeypatch):
    _, sub = await create_test_subscription(
        db_session,
        service_merchant["merchant_id"],
        next_due_at=datetime.now(timezone.utc) - timedelta(minutes=5),
    )
    sub.grace_days_soft = 20
    sub.grace_days_hard = 25
    await db_session.commit()

    captured: dict[str, int] = {}

    class CaptureRPC:
        async def create_address(self, account_index=0, label=""):
            return {"address": "8" + uuid.uuid4().hex + uuid.uuid4().hex + uuid.uuid4().hex[:30], "address_index": 8881}

    orig_create = InvoiceService.create_invoice

    async def spy_create(self, *args, **kwargs):
        captured["expires_in"] = kwargs.get("expires_in", 0)
        return await orig_create(self, *args, **kwargs)

    monkeypatch.setattr("app.services.invoice_service.get_monero_rpc", lambda: CaptureRPC())
    monkeypatch.setattr(InvoiceService, "create_invoice", spy_create)
    await create_renewal_invoice(db_session, sub)
    assert captured["expires_in"] == EXPIRES_IN_MAX

    ghost_sub = Subscription(
        id=uuid.uuid4(),
        merchant_id=uuid.uuid4(),
        customer_id=sub.customer_id,
        amount_atomic=PICONERO,
        amount_xmr=Decimal("1"),
        interval_days=30,
        status=SubscriptionStatus.active,
        next_due_at=datetime.now(timezone.utc),
    )
    with pytest.raises(SkipRenewalError) as exc_info:
        await create_renewal_invoice(db_session, ghost_sub)
    assert exc_info.value.result_type == "failed_missing_merchant"


async def test_rate_limiter_xff_auth_fail_throttle_and_ssrf_dlq_gates(client, db_session, service_merchant):
    redis = await get_redis()
    middleware = RateLimiterMiddleware(app=None, redis=redis)
    untrusted_ip = "203.0.113.55"
    fail_key = f"{AUTH_FAIL_KEY_PREFIX}{untrusted_ip}"
    ip_key = f"ratelimit:unauthenticated:ip:{untrusted_ip}"
    await redis.delete(
        fail_key, ip_key, "ratelimit:unauthenticated:ip:203.0.113.77", "ratelimit:tor_unauthenticated:tor_shared"
    )
    try:

        async def ok_next(_req):
            return PlainTextResponse("ok")

        # Spoofed X-Forwarded-For from untrusted peer cannot claim 127.0.0.1 exemption
        req = types.SimpleNamespace(
            url=types.SimpleNamespace(path="/v1/price"),
            method="GET",
            headers={"x-forwarded-for": "127.0.0.1"},
            client=types.SimpleNamespace(host=untrusted_ip),
            app=types.SimpleNamespace(state=types.SimpleNamespace(redis=redis)),
            state=types.SimpleNamespace(),
        )
        resp = await middleware.dispatch(req, ok_next)
        assert resp.status_code == 200
        assert resp.headers["X-RateLimit-Limit"] == str(TIER_LIMITS[RateTier.UNAUTHENTICATED])

        # Trusted loopback reverse proxy uses rightmost untrusted hop and is rate-limited (NOT exempted)
        proxy_req = types.SimpleNamespace(
            url=types.SimpleNamespace(path="/v1/price"),
            method="GET",
            headers={"x-forwarded-for": "198.51.100.1, 203.0.113.77, 127.0.0.1"},
            client=types.SimpleNamespace(host="127.0.0.1"),
            app=types.SimpleNamespace(state=types.SimpleNamespace(redis=redis)),
            state=types.SimpleNamespace(),
        )
        assert middleware._get_client_ip(proxy_req) == "203.0.113.77"
        proxy_resp = await middleware.dispatch(proxy_req, ok_next)
        assert proxy_resp.status_code == 200
        assert proxy_resp.headers["X-RateLimit-Limit"] == str(TIER_LIMITS[RateTier.UNAUTHENTICATED])

        # Local Tor hidden-service proxy via 127.0.0.1 with .onion Host is rate-limited (NOT exempted)
        onion_loopback_req = types.SimpleNamespace(
            url=types.SimpleNamespace(path="/v1/price"),
            method="GET",
            headers={"host": "ghostbilltest.onion"},
            client=types.SimpleNamespace(host="127.0.0.1"),
            app=types.SimpleNamespace(state=types.SimpleNamespace(redis=redis)),
            state=types.SimpleNamespace(),
        )
        onion_resp = await middleware.dispatch(onion_loopback_req, ok_next)
        assert onion_resp.status_code == 200
        assert onion_resp.headers["X-RateLimit-Limit"] == str(TIER_LIMITS[RateTier.TOR_UNAUTHENTICATED])

        # Direct loopback without XFF or .onion remains exempt
        direct_req = types.SimpleNamespace(
            url=types.SimpleNamespace(path="/v1/price"),
            method="GET",
            headers={},
            client=types.SimpleNamespace(host="127.0.0.1"),
            app=types.SimpleNamespace(state=types.SimpleNamespace(redis=redis)),
            state=types.SimpleNamespace(),
        )
        direct_resp = await middleware.dispatch(direct_req, ok_next)
        assert direct_resp.status_code == 200
        assert "X-RateLimit-Limit" not in direct_resp.headers

        # Exceeded auth failures return 429 before hitting handler/bcrypt
        await redis.setex(fail_key, 60, "10")
        auth_req = types.SimpleNamespace(
            url=types.SimpleNamespace(path="/v1/invoices"),
            method="GET",
            headers={"authorization": "Bearer gb_live_fakefakefake"},
            client=types.SimpleNamespace(host=untrusted_ip),
            app=types.SimpleNamespace(state=types.SimpleNamespace(redis=redis)),
            state=types.SimpleNamespace(),
        )
        blocked = await middleware.dispatch(auth_req, ok_next)
        assert blocked.status_code == 429
    finally:
        await redis.delete(
            fail_key, ip_key, "ratelimit:unauthenticated:ip:203.0.113.77", "ratelimit:tor_unauthenticated:tor_shared"
        )

    # SSRF validation blocks private URL during webhook delivery
    delivery = WebhookDelivery(
        id=uuid.uuid4(),
        merchant_id=service_merchant["merchant_id"],
        event_type="invoice.paid",
        payload={"event": "invoice.paid"},
        url="http://127.0.0.1:8000/internal",
        status=WebhookStatus.pending,
    )
    ok = await webhook_service.attempt_delivery(delivery, service_merchant["webhook_secret"])
    assert ok is False
    assert "private" in (delivery.response_body or "").lower() or "loopback" in (delivery.response_body or "").lower()
    assert TorProxy()._get_client_kwargs()["follow_redirects"] is False

    # DLQ admin retry must reject merchant whose webhook_url points to localhost/private network
    from fastapi import HTTPException

    bad_merchant_obj = service_merchant["merchant"]
    orig_url = bad_merchant_obj.webhook_url
    bad_merchant_obj.webhook_url = "http://127.0.0.1:9000/hook"
    dlq_deliv = WebhookDelivery(
        id=uuid.uuid4(),
        merchant_id=bad_merchant_obj.id,
        event_type="invoice.paid",
        payload={"event": "invoice.paid"},
        url="https://example.com/hook",
        status=WebhookStatus.dead_lettered,
    )
    dlq_row = WebhookDeadLetter(
        id=uuid.uuid4(),
        delivery_id=dlq_deliv.id,
        merchant_id=bad_merchant_obj.id,
        event_type="invoice.paid",
        payload={"event": "invoice.paid"},
        original_created_at=datetime.now(timezone.utc),
        resolved=False,
    )
    db_session.add(dlq_deliv)
    await db_session.flush()
    db_session.add(dlq_row)
    await db_session.commit()
    try:
        with pytest.raises(HTTPException) as dlq_exc:
            await retry_dlq_entry(dlq_id=dlq_row.id, merchant=bad_merchant_obj, db=db_session)
        assert dlq_exc.value.status_code == 400
    finally:
        bad_merchant_obj.webhook_url = orig_url
        await db_session.commit()


async def test_ready_endpoint_and_price_feed_cooldown(client, monkeypatch):
    redis = await get_redis()
    orig_sweep = await redis.get(REDIS_LAST_SWEEP_KEY)
    try:
        ready = await client.get("/ready")
        assert ready.status_code == 200
        assert ready.json()["status"] == "ready"

        stale_ts = (datetime.now(timezone.utc) - timedelta(seconds=600)).isoformat()
        await redis.set(REDIS_LAST_SWEEP_KEY, stale_ts)
        stale_ready = await client.get("/ready")
        assert stale_ready.status_code == 503
        assert "detection_sweep_stale" in stale_ready.json()["reasons"]
    finally:
        if orig_sweep is not None:
            await redis.set(REDIS_LAST_SWEEP_KEY, orig_sweep)
        else:
            await redis.delete(REDIS_LAST_SWEEP_KEY)

    assert CACHE_TTL_SECONDS == 3600
    feed = PriceFeedService(redis)
    await redis.delete(COINGECKO_COOLDOWN_KEY)
    cg_calls = 0

    async def fake_tor_get(url, params=None, timeout=10.0, **kwargs):
        nonlocal cg_calls
        req = httpx.Request("GET", url)
        if "coingecko" in url:
            cg_calls += 1
            return httpx.Response(429, headers={"Retry-After": "120"}, request=req)
        return httpx.Response(
            200,
            json={"error": [], "result": {"XXMRZUSD": {"c": ["390.50", "1"]}, "XXMRZEUR": {"c": []}}},
            request=req,
        )

    try:
        monkeypatch.setattr("app.services.price_feed.tor_proxy.get", fake_tor_get)
        first = await feed.update_price()
        second = await feed.update_price()
        assert first["source"] == "kraken"
        assert second["source"] == "kraken"
        assert first["eur"] is None
        assert cg_calls == 1  # Cooldown skips CoinGecko on second call
    finally:
        await redis.delete(COINGECKO_COOLDOWN_KEY)


async def test_payments_cursor_tenant_isolation(client, db_session, service_merchant):
    other = await create_test_merchant(db_session)
    try:
        other_inv = await create_test_invoice(db_session, other["merchant_id"])
        other_pay = await process_transfer_and_dispatch(
            db_session,
            account_index=0,
            address_index=other_inv._test_addr_idx,
            amount_atomic=other_inv.amount_atomic,
            confirmations=CONFIRMATION_THRESHOLD,
        )
        await db_session.commit()

        resp = await client.get(
            f"/v1/payments?starting_after={other_pay.id}",
            headers=auth_headers(service_merchant["api_key"]),
        )
        assert resp.status_code == 400
    finally:
        await cleanup_merchant(db_session, other["merchant_id"])
