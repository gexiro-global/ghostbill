import uuid
from datetime import datetime, timedelta, timezone

import pytest
from sqlalchemy import select, update

from app.db.models import Invoice, InvoiceAddress, InvoiceStatus, WebhookDelivery, WebhookStatus
from app.services.invoice_service import WalletUnavailableError, invoice_service
from app.services.monero_rpc import MoneroRPCConnectionError
from app.tasks.data_retention import _cleanup_expired_invoices, run_retention_cleanup

from .conftest import _test_session_factory, auth_headers, create_test_invoice, create_test_subscription

pytestmark = pytest.mark.integration


async def test_sse_endpoint_streams(client, db_session, service_merchant):
    invoice = await create_test_invoice(db_session, service_merchant["merchant_id"])
    async with client.stream("GET", f"/v1/invoices/{invoice.id}/events") as resp:
        assert resp.status_code == 200
        assert resp.headers["content-type"].startswith("text/event-stream")


async def test_invoice_creation_wallet_failure(monkeypatch, db_session, service_merchant):
    class FailingRPC:
        async def create_address(self, account_index=0, label=None):
            raise MoneroRPCConnectionError("wallet unavailable")

    monkeypatch.setattr("app.services.invoice_service.get_monero_rpc", lambda: FailingRPC())
    merchant = service_merchant["merchant"]
    with pytest.raises(WalletUnavailableError):
        await invoice_service.create_invoice(db_session, merchant, "1", expires_in=600)


async def test_cursor_pagination_returns_correct_page(client, db_session, service_merchant):
    await create_test_invoice(db_session, service_merchant["merchant_id"])
    await create_test_invoice(db_session, service_merchant["merchant_id"])
    await create_test_invoice(db_session, service_merchant["merchant_id"])

    resp = await client.get("/v1/invoices?limit=1", headers=auth_headers(service_merchant["api_key"]))
    assert resp.status_code == 200
    page = resp.json()
    assert len(page["data"]) == 1

    cursor = page["data"][0]["id"]
    resp2 = await client.get(
        f"/v1/invoices?limit=10&starting_after={cursor}",
        headers=auth_headers(service_merchant["api_key"]),
    )
    assert resp2.status_code == 200
    ids2 = [row["id"] for row in resp2.json()["data"]]
    assert cursor not in ids2


async def test_invalid_amount_rejected(client, service_merchant):
    for amount in ("0", "-1"):
        resp = await client.post(
            "/v1/invoices",
            json={"amount_xmr": amount, "expires_in": 600},
            headers=auth_headers(service_merchant["api_key"]),
        )
        assert resp.status_code in (400, 422)


async def test_invalid_interval_rejected(client, db_session, service_merchant):
    customer, _ = await create_test_subscription(db_session, service_merchant["merchant_id"])
    payload = {"customer_id": str(customer.id), "amount_xmr": "1", "interval_days": 0}
    resp = await client.post("/v1/subscriptions", json=payload, headers=auth_headers(service_merchant["api_key"]))
    assert resp.status_code in (400, 422)


async def test_list_endpoint_shows_created(client, db_session, service_merchant):
    invoice = await create_test_invoice(db_session, service_merchant["merchant_id"])
    resp = await client.get("/v1/invoices", headers=auth_headers(service_merchant["api_key"]))
    assert resp.status_code == 200
    assert str(invoice.id) in {row["id"] for row in resp.json()["data"]}


async def test_admin_key_empty_rejected(client):
    resp = await client.get("/v1/admin/stats")
    assert resp.status_code in (401, 403)


async def test_openapi_and_docs_disabled_in_prod(client):
    for path in ("/openapi.json", "/docs", "/redoc"):
        resp = await client.get(path)
        assert resp.status_code == 404


async def test_retention_skips_expired_invoice_referenced_by_webhook_delivery(db_session, service_merchant):
    now = datetime.now(timezone.utc)
    old_ts = now - timedelta(hours=72)
    inv_with_wh = await create_test_invoice(db_session, service_merchant["merchant_id"], status=InvoiceStatus.expired)
    inv_orphan = await create_test_invoice(db_session, service_merchant["merchant_id"], status=InvoiceStatus.expired)
    await db_session.execute(
        update(Invoice).where(Invoice.id.in_([inv_with_wh.id, inv_orphan.id])).values(updated_at=old_ts)
    )
    db_session.add(
        WebhookDelivery(
            id=uuid.uuid4(),
            merchant_id=service_merchant["merchant_id"],
            invoice_id=inv_with_wh.id,
            event_type="invoice.expired",
            payload={"event": "invoice.expired"},
            url="https://example.com/webhook",
            status=WebhookStatus.delivered,
            created_at=now,
        )
    )
    await db_session.commit()

    await _cleanup_expired_invoices(db_session)
    await db_session.commit()

    remaining = set(
        (await db_session.execute(select(Invoice.id).where(Invoice.id.in_([inv_with_wh.id, inv_orphan.id])))).scalars()
    )
    assert inv_with_wh.id in remaining
    assert inv_orphan.id not in remaining
    orphan_addrs = list(
        (
            await db_session.execute(
                select(InvoiceAddress.invoice_id).where(InvoiceAddress.invoice_id == inv_orphan.id)
            )
        ).scalars()
    )
    assert orphan_addrs == []


async def test_retention_cycle_purges_expired_webhook_before_invoice(monkeypatch, db_session, service_merchant):
    monkeypatch.setattr("app.tasks.data_retention.async_session", _test_session_factory)
    old_ts = datetime.now(timezone.utc) - timedelta(days=35)
    inv_old = await create_test_invoice(db_session, service_merchant["merchant_id"], status=InvoiceStatus.expired)
    inv_id = inv_old.id
    await db_session.execute(update(Invoice).where(Invoice.id == inv_id).values(updated_at=old_ts))
    wh_id = uuid.uuid4()
    db_session.add(
        WebhookDelivery(
            id=wh_id,
            merchant_id=service_merchant["merchant_id"],
            invoice_id=inv_id,
            event_type="invoice.expired",
            payload={"event": "invoice.expired"},
            url="https://example.com/webhook",
            status=WebhookStatus.delivered,
            created_at=old_ts,
        )
    )
    await db_session.commit()

    await run_retention_cleanup()
    db_session.expire_all()

    wh_row = (
        await db_session.execute(select(WebhookDelivery.id).where(WebhookDelivery.id == wh_id))
    ).scalar_one_or_none()
    inv_row = (await db_session.execute(select(Invoice.id).where(Invoice.id == inv_id))).scalar_one_or_none()
    assert wh_row is None
    assert inv_row is None
