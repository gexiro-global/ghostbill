"""Behavioral regression tests for P0/P1 audit hardening."""

from __future__ import annotations

import asyncio
import time
import types
import uuid
from decimal import Decimal

import pytest
from fastapi.responses import PlainTextResponse
from sqlalchemy import select

from app.core.encryption import DecryptionError, decrypt_view_key
from app.core.monero_auth import NONCE_PREFIX, generate_nonce, validate_nonce, validate_signature_format
from app.core.rate_limit import TIER_LIMITS, RateTier
from app.db.models import Merchant, Payment, PaymentStatus, WebhookDelivery
from app.dependencies import get_redis
from app.middleware.rate_limiter import RateLimiterMiddleware
from app.services.customer_service import CustomerService, CustomerValidationError
from app.services.price_feed import PriceFeedService
from app.services.webhook_service import webhook_service
from app.tasks.detection_helpers import acquire_task_lease, release_task_lease

from .conftest import (
    PICONERO,
    auth_headers,
    cleanup_merchant,
    create_test_invoice,
    fake_tx_hash,
    internal_headers,
)

pytestmark = pytest.mark.integration


async def test_task_lease_releases_immediately_and_rejects_wrong_token():
    redis = await get_redis()
    task_name = f"audit_lease_{uuid.uuid4().hex[:12]}"
    try:
        token1 = await acquire_task_lease(task_name, 120, redis_client=redis)
        assert token1 is not None
        assert await acquire_task_lease(task_name, 120, redis_client=redis) is None
        assert await release_task_lease(task_name, "wrong-token", redis_client=redis) is False
        assert await release_task_lease(task_name, token1, redis_client=redis) is True
        token2 = await acquire_task_lease(task_name, 120, redis_client=redis)
        assert token2 is not None and token2 != token1
        assert await release_task_lease(task_name, token2, redis_client=redis) is True
    finally:
        await redis.delete(f"ghostbill:lease:{task_name}")


async def test_bridge_ip_172_23_is_rate_limited_and_cannot_spoof_xff():
    redis = await get_redis()
    middleware = RateLimiterMiddleware(app=None, redis=redis)

    async def ok_next(_request):
        return PlainTextResponse("ok")

    ip_key = "ratelimit:unauthenticated:ip:172.23.0.1"
    tor_key = "ratelimit:tor_unauthenticated:tor_shared"
    ip_auth_key = "ratelimit:growth:ip_auth:172.23.0.1"
    session_token = f"gbs_{uuid.uuid4().hex}{uuid.uuid4().hex}"
    await redis.delete(ip_key, tor_key, ip_auth_key, "ratelimit:auth_fail:172.23.0.1")
    try:
        limit = TIER_LIMITS[RateTier.UNAUTHENTICATED]
        for idx in range(limit):
            req = types.SimpleNamespace(
                url=types.SimpleNamespace(path="/v1/price"),
                method="GET",
                headers={"x-forwarded-for": f"127.0.0.1, 10.0.0.{idx % 200}"},
                client=types.SimpleNamespace(host="172.23.0.1"),
                app=types.SimpleNamespace(state=types.SimpleNamespace(redis=redis)),
                state=types.SimpleNamespace(),
            )
            resp = await middleware.dispatch(req, ok_next)
            assert resp.status_code == 200
            assert resp.headers["X-RateLimit-Limit"] == str(limit)

        blocked_req = types.SimpleNamespace(
            url=types.SimpleNamespace(path="/v1/price"),
            method="GET",
            headers={"x-forwarded-for": "127.0.0.1"},
            client=types.SimpleNamespace(host="172.23.0.1"),
            app=types.SimpleNamespace(state=types.SimpleNamespace(redis=redis)),
            state=types.SimpleNamespace(),
        )
        blocked = await middleware.dispatch(blocked_req, ok_next)
        assert blocked.status_code == 429

        onion_req = types.SimpleNamespace(
            url=types.SimpleNamespace(path="/v1/price"),
            method="GET",
            headers={"host": "exampleonionservice.onion"},
            client=types.SimpleNamespace(host="172.23.0.2"),
            app=types.SimpleNamespace(state=types.SimpleNamespace(redis=redis)),
            state=types.SimpleNamespace(),
        )
        onion_resp = await middleware.dispatch(onion_req, ok_next)
        assert onion_resp.status_code == 200
        assert onion_resp.headers["X-RateLimit-Limit"] == str(TIER_LIMITS[RateTier.TOR_UNAUTHENTICATED])

        session_req = types.SimpleNamespace(
            url=types.SimpleNamespace(path="/v1/merchants/me"),
            method="GET",
            headers={"authorization": f"Bearer {session_token}"},
            client=types.SimpleNamespace(host="172.23.0.1"),
            app=types.SimpleNamespace(state=types.SimpleNamespace(redis=redis)),
            state=types.SimpleNamespace(),
        )
        session_resp = await middleware.dispatch(session_req, ok_next)
        assert session_resp.status_code == 200
    finally:
        await redis.delete(ip_key, tor_key, ip_auth_key, "ratelimit:auth_fail:172.23.0.1")
        await redis.delete(f"rate:merchant:{session_token[:16]}:read")


async def test_atomic_nonce_allows_at_most_one_consumer():
    redis = await get_redis()
    address = "4" + "9" * 94
    nonce = await generate_nonce(redis, address)
    try:
        results = await asyncio.gather(*(validate_nonce(redis, nonce, address) for _ in range(5)))
        successes = [ok for ok, _ in results if ok]
        assert len(successes) == 1
    finally:
        await redis.delete(f"{NONCE_PREFIX}{nonce}")


async def test_merchant_viewkey_aad_and_ssrf_url_validation(client, db_session, service_merchant):
    view_key = uuid.uuid4().hex + uuid.uuid4().hex
    address = "4" + uuid.uuid4().hex + uuid.uuid4().hex + uuid.uuid4().hex[:30]
    created_id: uuid.UUID | None = None
    try:
        bad_reg = await client.post(
            "/v1/merchants",
            json={
                "primary_address": address,
                "view_key": view_key,
                "webhook_url": "http://127.0.0.1:8000/internal",
            },
        )
        assert bad_reg.status_code == 400

        good_reg = await client.post(
            "/v1/merchants",
            json={
                "primary_address": address,
                "view_key": view_key,
                "name": "Audit AAD Store",
                "webhook_url": "https://example.com/hook",
            },
        )
        assert good_reg.status_code == 201
        created_id = uuid.UUID(good_reg.json()["merchant_id"])

        merchant_row = (await db_session.execute(select(Merchant).where(Merchant.id == created_id))).scalar_one()
        assert decrypt_view_key(merchant_row.view_key_encrypted, merchant_id=str(created_id)) == view_key
        with pytest.raises(DecryptionError):
            decrypt_view_key(merchant_row.view_key_encrypted, merchant_id=str(uuid.uuid4()))
    finally:
        if created_id is not None:
            await cleanup_merchant(db_session, created_id)

    bad_patch = await client.patch(
        "/v1/merchants/me",
        headers=auth_headers(service_merchant["api_key"]),
        json={"webhook_url": "http://localhost:9000/hook"},
    )
    assert bad_patch.status_code == 400


async def test_webhook_exception_and_reverted_payload_builders(db_session, service_merchant):
    invoice = await create_test_invoice(db_session, service_merchant["merchant_id"])
    payment = Payment(
        id=uuid.uuid4(),
        invoice_id=invoice.id,
        tx_hash=fake_tx_hash(),
        amount_atomic=PICONERO,
        amount_xmr=Decimal("1"),
        confirmations=10,
        block_height=101,
        status=PaymentStatus.confirmed,
    )
    db_session.add(payment)
    await db_session.flush()

    await webhook_service.dispatch_events(
        db_session,
        ["invoice.exception_payment", "invoice.reverted"],
        service_merchant["merchant"],
        invoice,
        payment,
    )
    await db_session.commit()

    deliveries = (
        (await db_session.execute(select(WebhookDelivery).where(WebhookDelivery.invoice_id == invoice.id)))
        .scalars()
        .all()
    )
    by_event = {d.event_type: d.payload for d in deliveries}
    assert by_event["invoice.exception_payment"]["exception"] == "cancelled_invoice_payment"
    assert by_event["invoice.exception_payment"]["payment"]["id"] == str(payment.id)
    assert by_event["invoice.reverted"]["reverted"] is True


async def test_invoice_metadata_depth_and_key_limits_rejected(client, service_merchant):
    too_many = await client.post(
        "/v1/invoices",
        headers=auth_headers(service_merchant["api_key"]),
        json={"amount_xmr": "0.5", "metadata": {f"k{i}": i for i in range(21)}},
    )
    assert too_many.status_code == 422

    too_deep = await client.post(
        "/v1/invoices",
        headers=auth_headers(service_merchant["api_key"]),
        json={"amount_xmr": "0.5", "metadata": {"a": {"b": {"c": "too_deep"}}}},
    )
    assert too_deep.status_code == 422


async def test_invalid_uuid_on_internal_trigger_returns_400(client):
    resp = await client.post(
        "/v1/internal/trigger-renewal?subscription_id=not-a-uuid",
        headers=internal_headers(),
    )
    assert resp.status_code == 400


async def test_auth_verify_and_email_validators_resist_redos(client, service_merchant):
    t0 = time.perf_counter()
    assert validate_signature_format("SigV" + ("0" * 50000) + "!") is False
    assert (time.perf_counter() - t0) < 0.05
    assert validate_signature_format("SigV1" + ("A" * 88)) is True

    resp = await client.post(
        "/v1/auth/verify",
        json={
            "address": service_merchant["merchant"].monero_address,
            "nonce": "test_nonce",
            "signature": "SigV" + ("0" * 600),
        },
    )
    assert resp.status_code == 422

    t1 = time.perf_counter()
    with pytest.raises(CustomerValidationError):
        CustomerService._validate_email("a@" + ("a." * 10000) + " ")
    assert (time.perf_counter() - t1) < 0.05
    CustomerService._validate_email("user@sub.example.com")


async def test_price_feed_falls_back_to_kraken_on_coingecko_failure():
    redis = await get_redis()
    service = PriceFeedService(redis)

    async def _fail_coingecko():
        return None

    async def _fake_kraken():
        return {
            "usd": 387.5,
            "eur": 361.2,
            "timestamp": "2026-12-25T09:00:00+00:00",
            "timestamp_unix": int(time.time()),
            "source": "kraken",
        }

    service._fetch_coingecko = _fail_coingecko
    service._fetch_kraken = _fake_kraken
    result = await service.update_price()
    assert result["source"] == "kraken"
    assert result["stale"] is False
    assert result["usd"] == 387.5
