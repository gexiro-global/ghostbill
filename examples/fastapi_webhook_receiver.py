"""Production-style FastAPI merchant webhook receiver with v2 HMAC verification and idempotency."""

from __future__ import annotations

import os
from typing import Any

from fastapi import FastAPI, HTTPException, Request, status

from ghostbill import WebhookError, webhooks

app = FastAPI(title="GhostBill Merchant Webhook Receiver")

# Track processed delivery IDs in durable storage (PostgreSQL/Redis) in production.
PROCESSED_DELIVERIES: set[str] = set()


def get_webhook_secret() -> str:
    secret = os.environ.get("GHOSTBILL_WEBHOOK_SECRET", "").strip()
    if not secret:
        raise RuntimeError("GHOSTBILL_WEBHOOK_SECRET environment variable must be set.")
    return secret


def fulfill_order(invoice: dict[str, Any]) -> None:
    """Replace with your database transaction marking the order paid/provisioned."""
    _ = invoice


def revoke_order_on_reorg(invoice: dict[str, Any]) -> None:
    """Replace with your rollback logic if a chain reorg reverts an invoice."""
    _ = invoice


@app.post("/webhooks/ghostbill", status_code=status.HTTP_200_OK)
async def handle_ghostbill_webhook(request: Request) -> dict[str, str]:
    raw_body = await request.body()
    try:
        secret = get_webhook_secret()
    except RuntimeError as exc:
        raise HTTPException(status_code=500, detail=str(exc)) from exc

    try:
        event = webhooks.construct_event(
            payload=raw_body,
            headers=request.headers,
            secret=secret,
            tolerance_seconds=300,
        )
    except WebhookError as exc:
        raise HTTPException(status_code=400, detail=f"Invalid webhook: {exc}") from exc

    delivery_id = request.headers.get("x-ghostbill-delivery-id") or ""
    if delivery_id and delivery_id in PROCESSED_DELIVERIES:
        return {"status": "duplicate", "delivery_id": delivery_id}

    event_type = str(event.get("event") or event.get("event_type") or request.headers.get("x-ghostbill-event-type") or "")
    invoice = event.get("invoice") if isinstance(event.get("invoice"), dict) else {}

    if event_type in {"invoice.paid", "invoice.overpaid"}:
        fulfill_order(invoice)
    elif event_type in {"invoice.reverted", "payment.orphaned"}:
        revoke_order_on_reorg(invoice)

    if delivery_id:
        PROCESSED_DELIVERIES.add(delivery_id)

    return {"status": "processed", "event_type": event_type}
