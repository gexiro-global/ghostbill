"""Webhook HMAC-SHA256 verification and event parsing for GhostBill."""

from __future__ import annotations

import hashlib
import hmac
import json
import time
from collections.abc import Mapping
from datetime import datetime, timezone
from typing import Any

from .errors import (
    WebhookHeaderError,
    WebhookPayloadError,
    WebhookSignatureError,
    WebhookTimestampError,
)

__all__ = [
    "DEFAULT_TOLERANCE_SECONDS",
    "DELIVERY_ID_HEADER",
    "EVENT_ID_HEADER",
    "EVENT_TYPE_HEADER",
    "SIGNATURE_HEADER",
    "SIGNATURE_VERSION_HEADER",
    "TIMESTAMP_HEADER",
    "construct_event",
    "sign_payload",
    "verify_signature",
]

SIGNATURE_HEADER = "X-GhostBill-Signature"
SIGNATURE_VERSION_HEADER = "X-GhostBill-Signature-Version"
TIMESTAMP_HEADER = "X-GhostBill-Timestamp"
DELIVERY_ID_HEADER = "X-GhostBill-Delivery-Id"
EVENT_ID_HEADER = "X-GhostBill-Event-ID"
EVENT_TYPE_HEADER = "X-GhostBill-Event-Type"
DEFAULT_TOLERANCE_SECONDS = 300


def _to_bytes(payload: bytes | str) -> bytes:
    if isinstance(payload, bytes):
        return payload
    if isinstance(payload, str):
        return payload.encode("utf-8")
    raise WebhookPayloadError("Webhook payload must be bytes or str.")


def _parse_timestamp(raw_timestamp: str) -> float:
    cleaned = raw_timestamp.strip()
    if not cleaned:
        raise WebhookTimestampError("Webhook timestamp header is empty.")
    try:
        return float(cleaned)
    except ValueError:
        pass
    try:
        iso_value = cleaned[:-1] + "+00:00" if cleaned.endswith("Z") else cleaned
        parsed = datetime.fromisoformat(iso_value)
        if parsed.tzinfo is None:
            parsed = parsed.replace(tzinfo=timezone.utc)
        return parsed.timestamp()
    except ValueError as exc:
        raise WebhookTimestampError(f"Unparseable webhook timestamp: {raw_timestamp!r}") from exc


def sign_payload(
    payload: bytes | str,
    secret: str,
    *,
    timestamp: str | None = None,
    delivery_id: str | None = None,
) -> str:
    """Compute lowercase hex HMAC-SHA256 signature matching GhostBill server deliveries.

    When both ``timestamp`` and ``delivery_id`` are supplied (v2), signs
    ``f"{timestamp}.{delivery_id}.".encode() + payload_bytes``. Otherwise signs raw
    ``payload_bytes`` (v1 legacy mode).
    """
    if not isinstance(secret, str) or not secret:
        raise WebhookSignatureError("Webhook secret must be a non-empty string.")
    if (timestamp is None) != (delivery_id is None):
        raise WebhookHeaderError("Both timestamp and delivery_id must be provided together for v2 signing.")
    payload_bytes = _to_bytes(payload)
    if timestamp is not None and delivery_id is not None:
        message = f"{timestamp}.{delivery_id}.".encode() + payload_bytes
    else:
        message = payload_bytes
    return hmac.new(secret.encode("utf-8"), message, hashlib.sha256).hexdigest()


def verify_signature(
    payload: bytes | str,
    secret: str,
    signature: str,
    *,
    timestamp: str | None = None,
    delivery_id: str | None = None,
) -> bool:
    """Verify a GhostBill HMAC-SHA256 webhook signature in constant time."""
    if not isinstance(secret, str) or not secret:
        return False
    if not isinstance(signature, str) or not signature.strip():
        return False
    if (timestamp is None) != (delivery_id is None):
        return False
    normalized = signature.strip().lower()
    if normalized.startswith("sha256="):
        normalized = normalized[7:]
    expected = sign_payload(payload, secret, timestamp=timestamp, delivery_id=delivery_id).lower()
    return hmac.compare_digest(expected, normalized)


def construct_event(
    payload: bytes | str,
    headers: Mapping[str, str],
    secret: str,
    *,
    tolerance_seconds: int | None = DEFAULT_TOLERANCE_SECONDS,
    allow_legacy_v1: bool = False,
    now: float | None = None,
) -> dict[str, Any]:
    """Verify GhostBill webhook headers, replay window, and HMAC signature, then parse JSON.

    Enforces GhostBill v2 signed headers (``X-GhostBill-Signature``,
    ``X-GhostBill-Timestamp``, ``X-GhostBill-Delivery-Id``) by default; pass
    ``allow_legacy_v1=True`` only to opt into explicit ``v1`` deliveries.
    """
    if not isinstance(secret, str) or not secret:
        raise WebhookSignatureError("Webhook secret must be a non-empty string.")

    lowered = {str(k).lower(): str(v).strip() for k, v in headers.items()}
    signature = lowered.get(SIGNATURE_HEADER.lower(), "")
    if not signature:
        raise WebhookHeaderError(f"Missing required webhook header: {SIGNATURE_HEADER}")

    version = lowered.get(SIGNATURE_VERSION_HEADER.lower(), "").lower()
    timestamp_raw = lowered.get(TIMESTAMP_HEADER.lower(), "")
    delivery_id = lowered.get(DELIVERY_ID_HEADER.lower()) or lowered.get(EVENT_ID_HEADER.lower(), "")

    use_v1 = version == "v1"
    if version and version not in {"v1", "v2"}:
        raise WebhookHeaderError(f"Unsupported webhook signature version: {version!r}")
    if use_v1 and not allow_legacy_v1:
        raise WebhookHeaderError("Legacy v1 webhook signatures require allow_legacy_v1=True.")

    if not use_v1:
        if not timestamp_raw:
            raise WebhookHeaderError(f"Missing required webhook header: {TIMESTAMP_HEADER}")
        if not delivery_id:
            raise WebhookHeaderError(f"Missing required webhook header: {DELIVERY_ID_HEADER}")
        event_ts = _parse_timestamp(timestamp_raw)
        if tolerance_seconds is not None:
            if tolerance_seconds < 0:
                raise WebhookTimestampError("tolerance_seconds must be non-negative.")
            current_ts = time.time() if now is None else float(now)
            if abs(current_ts - event_ts) > tolerance_seconds:
                raise WebhookTimestampError("Webhook timestamp is outside the allowed replay tolerance window.")
        valid = verify_signature(payload, secret, signature, timestamp=timestamp_raw, delivery_id=delivery_id)
    else:
        if timestamp_raw and tolerance_seconds is not None:
            if tolerance_seconds < 0:
                raise WebhookTimestampError("tolerance_seconds must be non-negative.")
            event_ts = _parse_timestamp(timestamp_raw)
            current_ts = time.time() if now is None else float(now)
            if abs(current_ts - event_ts) > tolerance_seconds:
                raise WebhookTimestampError("Webhook timestamp is outside the allowed replay tolerance window.")
        valid = verify_signature(payload, secret, signature)

    if not valid:
        raise WebhookSignatureError("Webhook HMAC-SHA256 signature verification failed.")

    payload_bytes = _to_bytes(payload)
    try:
        parsed = json.loads(payload_bytes.decode("utf-8"))
    except (UnicodeDecodeError, json.JSONDecodeError) as exc:
        raise WebhookPayloadError("Webhook payload is not valid UTF-8 JSON.") from exc
    if not isinstance(parsed, dict):
        raise WebhookPayloadError("Webhook payload JSON root must be an object.")

    header_event_type = lowered.get(EVENT_TYPE_HEADER.lower())
    body_event_type = parsed.get("event") or parsed.get("event_type") or parsed.get("type")
    if header_event_type and isinstance(body_event_type, str) and body_event_type != header_event_type:
        raise WebhookPayloadError("Webhook payload event type disagrees with X-GhostBill-Event-Type header.")

    return parsed
