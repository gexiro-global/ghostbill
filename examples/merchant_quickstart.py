"""Minimal end-to-end merchant quickstart using the official ghostbill Python SDK."""

from __future__ import annotations

import json
import os
from datetime import datetime, timezone

from ghostbill import GhostBill, GhostBillError, webhooks


def main() -> None:
    base_url = os.environ.get("GHOSTBILL_BASE_URL", "http://127.0.0.1:8013")
    api_key = os.environ["GHOSTBILL_API_KEY"]

    with GhostBill(api_key=api_key, base_url=base_url, timeout=15.0) as client:
        health = client.health()
        print(
            "Backend status:",
            health.get("status"),
            "blocks behind:",
            health.get("detection", {}).get("blocks_behind"),
        )

        invoice = client.invoices.create(
            amount_xmr="0.25",
            description="Order #1001 - VPN Pro",
            expires_in=1800,
            metadata={"order_id": "1001"},
        )
        print("Created invoice:", invoice["id"], "pay address:", invoice.get("address"))

        customer = client.customers.create(external_id="cust_1001")
        subscription = client.subscriptions.create(
            customer_id=customer["id"],
            amount_xmr="0.10",
            interval_days=30,
        )
        print(
            "Created subscription:",
            subscription["id"],
            "status:",
            subscription["status"],
        )

    # Local v2 webhook verification check
    demo_secret = os.environ.get("GHOSTBILL_WEBHOOK_SECRET", "whsec_example_secret")
    sample_body = json.dumps(
        {"event_type": "invoice.paid", "invoice": {"id": "inv_1001", "status": "paid"}},
        separators=(",", ":"),
        sort_keys=True,
    ).encode()
    timestamp = datetime.now(timezone.utc).isoformat()
    delivery_id = "deliv_quickstart_01"
    sig = webhooks.sign_payload(
        sample_body, demo_secret, timestamp=timestamp, delivery_id=delivery_id
    )
    verified = webhooks.construct_event(
        sample_body,
        {
            "X-GhostBill-Signature": sig,
            "X-GhostBill-Signature-Version": "v2",
            "X-GhostBill-Timestamp": timestamp,
            "X-GhostBill-Delivery-Id": delivery_id,
            "X-GhostBill-Event-Type": "invoice.paid",
        },
        demo_secret,
    )
    print("Verified webhook event:", verified["event_type"])


if __name__ == "__main__":
    try:
        main()
    except GhostBillError as exc:
        raise SystemExit(f"GhostBill API error: {exc}") from exc
