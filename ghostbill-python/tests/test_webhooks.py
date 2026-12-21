from __future__ import annotations

import json

import pytest

from ghostbill import events, webhooks
from ghostbill.errors import (
    WebhookHeaderError,
    WebhookPayloadError,
    WebhookSignatureError,
    WebhookTimestampError,
)

SECRET = "whsec_super_secret_test_key"
TIMESTAMP_ISO = "2026-12-18T12:00:00+00:00"
TIMESTAMP_UNIX = 1797595200.0
DELIVERY_ID = "deliv_019abc123"


def _sample_payload(event_type: str = "invoice.paid") -> bytes:
    body = {"event_type": event_type, "invoice": {"id": "inv_123", "amount_xmr": "0.5"}}
    return json.dumps(body, separators=(",", ":"), sort_keys=True).encode("utf-8")


def _v2_headers(
    payload: bytes,
    *,
    timestamp: str = TIMESTAMP_ISO,
    delivery_id: str = DELIVERY_ID,
    event_type: str = "invoice.paid",
    secret: str = SECRET,
) -> dict[str, str]:
    sig = webhooks.sign_payload(payload, secret, timestamp=timestamp, delivery_id=delivery_id)
    return {
        "Content-Type": "application/json",
        "X-GhostBill-Signature": sig,
        "X-GhostBill-Signature-Version": "v2",
        "X-GhostBill-Timestamp": timestamp,
        "X-GhostBill-Delivery-Id": delivery_id,
        "X-GhostBill-Event-ID": delivery_id,
        "X-GhostBill-Event-Type": event_type,
    }


def test_sign_and_verify_v2_roundtrip() -> None:
    payload = _sample_payload()
    sig = webhooks.sign_payload(payload, SECRET, timestamp=TIMESTAMP_ISO, delivery_id=DELIVERY_ID)

    assert webhooks.verify_signature(payload, SECRET, sig, timestamp=TIMESTAMP_ISO, delivery_id=DELIVERY_ID)
    assert webhooks.verify_signature(
        payload.decode("utf-8"), SECRET, f"sha256={sig.upper()}", timestamp=TIMESTAMP_ISO, delivery_id=DELIVERY_ID
    )
    assert not webhooks.verify_signature(payload, "wrong", sig, timestamp=TIMESTAMP_ISO, delivery_id=DELIVERY_ID)
    assert not webhooks.verify_signature(b"{}", SECRET, sig, timestamp=TIMESTAMP_ISO, delivery_id=DELIVERY_ID)


def test_sign_and_verify_v1_roundtrip() -> None:
    payload = _sample_payload()
    sig = webhooks.sign_payload(payload, SECRET)

    assert webhooks.verify_signature(payload, SECRET, sig)
    assert not webhooks.verify_signature(payload, SECRET, sig, timestamp=TIMESTAMP_ISO)


def test_construct_event_v2_accepts_case_insensitive_headers() -> None:
    payload = _sample_payload()
    headers = {k.lower(): v for k, v in _v2_headers(payload).items()}

    parsed = webhooks.construct_event(payload, headers, SECRET, tolerance_seconds=300, now=TIMESTAMP_UNIX + 10)

    assert parsed["event_type"] == "invoice.paid"
    assert parsed["invoice"]["id"] == "inv_123"


def test_construct_event_supports_z_suffix_and_unix_timestamp() -> None:
    payload = _sample_payload()
    z_headers = _v2_headers(payload, timestamp="2026-12-18T12:00:00Z")
    unix_headers = _v2_headers(payload, timestamp=str(int(TIMESTAMP_UNIX)))

    assert webhooks.construct_event(payload, z_headers, SECRET, now=TIMESTAMP_UNIX)["event_type"] == "invoice.paid"
    assert webhooks.construct_event(payload, unix_headers, SECRET, now=TIMESTAMP_UNIX)["event_type"] == "invoice.paid"


def test_construct_event_v1_explicit() -> None:
    payload = _sample_payload()
    headers = {
        "X-GhostBill-Signature": webhooks.sign_payload(payload, SECRET),
        "X-GhostBill-Signature-Version": "v1",
        "X-GhostBill-Event-Type": "invoice.paid",
    }

    with pytest.raises(WebhookHeaderError):
        webhooks.construct_event(payload, headers, SECRET)

    parsed = webhooks.construct_event(payload, headers, SECRET, allow_legacy_v1=True)

    assert parsed["invoice"]["amount_xmr"] == "0.5"


def test_construct_event_checks_server_event_key() -> None:
    server_body = json.dumps({"event": "invoice.paid", "invoice": {"id": "inv_1"}}).encode("utf-8")
    ok_headers = _v2_headers(server_body, event_type="invoice.paid")
    bad_headers = _v2_headers(server_body, event_type="payment.confirmed")

    parsed = webhooks.construct_event(server_body, ok_headers, SECRET, now=TIMESTAMP_UNIX)
    assert parsed["event"] == "invoice.paid"
    with pytest.raises(WebhookPayloadError):
        webhooks.construct_event(server_body, bad_headers, SECRET, now=TIMESTAMP_UNIX)


def test_construct_event_rejects_missing_headers() -> None:
    payload = _sample_payload()
    headers = _v2_headers(payload)

    no_sig = {k: v for k, v in headers.items() if k != "X-GhostBill-Signature"}
    no_ts = {k: v for k, v in headers.items() if k != "X-GhostBill-Timestamp"}
    no_id = {k: v for k, v in headers.items() if k not in {"X-GhostBill-Delivery-Id", "X-GhostBill-Event-ID"}}

    with pytest.raises(WebhookHeaderError):
        webhooks.construct_event(payload, no_sig, SECRET, now=TIMESTAMP_UNIX)
    with pytest.raises(WebhookHeaderError):
        webhooks.construct_event(payload, no_ts, SECRET, now=TIMESTAMP_UNIX)
    with pytest.raises(WebhookHeaderError):
        webhooks.construct_event(payload, no_id, SECRET, now=TIMESTAMP_UNIX)


def test_construct_event_rejects_replay_and_bad_timestamp() -> None:
    payload = _sample_payload()
    headers = _v2_headers(payload)

    with pytest.raises(WebhookTimestampError):
        webhooks.construct_event(payload, headers, SECRET, tolerance_seconds=60, now=TIMESTAMP_UNIX + 61)

    bad_ts_headers = _v2_headers(payload, timestamp="not-a-timestamp")
    with pytest.raises(WebhookTimestampError):
        webhooks.construct_event(payload, bad_ts_headers, SECRET, now=TIMESTAMP_UNIX)

    assert (
        webhooks.construct_event(payload, headers, SECRET, tolerance_seconds=None, now=TIMESTAMP_UNIX + 999999)[
            "event_type"
        ]
        == "invoice.paid"
    )


def test_construct_event_rejects_bad_signature_and_payload() -> None:
    payload = _sample_payload()
    headers = _v2_headers(payload)

    with pytest.raises(WebhookSignatureError):
        webhooks.construct_event(b'{"tampered":true}', headers, SECRET, now=TIMESTAMP_UNIX)

    bad_json = b"not json"
    with pytest.raises(WebhookPayloadError):
        webhooks.construct_event(bad_json, _v2_headers(bad_json), SECRET, now=TIMESTAMP_UNIX)

    non_dict = b"[1,2,3]"
    with pytest.raises(WebhookPayloadError):
        webhooks.construct_event(non_dict, _v2_headers(non_dict), SECRET, now=TIMESTAMP_UNIX)

    mismatched_headers = _v2_headers(payload, event_type="payment.confirmed")
    with pytest.raises(WebhookPayloadError):
        webhooks.construct_event(payload, mismatched_headers, SECRET, now=TIMESTAMP_UNIX)


def test_all_22_events_verify_cleanly() -> None:
    for event_name in events.ALL_EVENTS:
        payload = _sample_payload(event_name)
        headers = _v2_headers(payload, event_type=event_name)
        parsed = webhooks.construct_event(payload, headers, SECRET, now=TIMESTAMP_UNIX)
        assert parsed["event_type"] == event_name
