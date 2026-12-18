"""Shared HTTP request, retry, path-safety, and error-mapping helpers."""

from __future__ import annotations

import email.utils
from collections.abc import Mapping
from datetime import datetime, timezone
from typing import Any
from urllib.parse import quote

import httpx

from ._version import __version__
from .errors import (
    APIError,
    AuthenticationError,
    AuthorizationError,
    ConfigurationError,
    ConflictError,
    NotFoundError,
    RateLimitError,
    ServerError,
    ValidationError,
)

RETRYABLE_STATUS_CODES: frozenset[int] = frozenset({429, 502, 503, 504})
IDEMPOTENT_METHODS: frozenset[str] = frozenset({"GET", "HEAD", "OPTIONS", "PUT", "DELETE"})

_STATUS_ERROR_MAP: dict[int, type[APIError]] = {
    401: AuthenticationError,
    403: AuthorizationError,
    404: NotFoundError,
    409: ConflictError,
}


def validate_transport_options(proxy: str | None, retry_backoff: float) -> tuple[str | None, float]:
    """Validate optional transport parameters at client construction time."""
    if isinstance(retry_backoff, bool) or not isinstance(retry_backoff, (int, float)) or retry_backoff < 0:
        raise ConfigurationError("retry_backoff must be a non-negative number.")
    if proxy is not None:
        if not isinstance(proxy, str) or not proxy.strip():
            raise ConfigurationError("proxy must be a non-empty URL string when provided.")
        proxy = proxy.strip()
    return proxy, float(retry_backoff)


def build_default_headers(api_key: str) -> dict[str, str]:
    """Build standard GhostBill HTTP headers for API requests."""
    return {
        "Authorization": f"Bearer {api_key}",
        "Accept": "application/json",
        "User-Agent": f"ghostbill-python/{__version__}",
    }


def safe_path_segment(value: str, name: str = "resource_id") -> str:
    """Validate and percent-encode a single URL path segment against path traversal."""
    if not isinstance(value, str) or not value.strip():
        raise ValidationError(f"{name} must be a non-empty string.", status_code=400)
    cleaned = value.strip()
    if cleaned in {".", ".."} or "/" in cleaned or "\\" in cleaned:
        raise ValidationError(f"{name} contains invalid path characters.", status_code=400)
    return quote(cleaned, safe="")


def clean_mapping(data: Mapping[str, Any] | None) -> dict[str, Any] | None:
    """Return a dict excluding keys with None values, or None if nothing remains."""
    if data is None:
        return None
    cleaned = {k: v for k, v in data.items() if v is not None}
    return cleaned or None


def normalize_query_params(params: Mapping[str, Any] | None) -> dict[str, Any] | None:
    """Normalize query parameters by dropping None and encoding bools as lowercase strings."""
    if params is None:
        return None
    normalized: dict[str, Any] = {}
    for key, value in params.items():
        if value is None:
            continue
        if isinstance(value, bool):
            normalized[key] = "true" if value else "false"
        else:
            normalized[key] = str(value) if not isinstance(value, (int, float, str)) else value
    return normalized or None


def parse_retry_after(headers: httpx.Headers | Mapping[str, str]) -> float | None:
    """Parse HTTP Retry-After header as seconds (numeric or HTTP-date)."""
    raw: str | None = None
    for key, val in headers.items():
        if key.lower() == "retry-after":
            raw = val.strip()
            break
    if not raw:
        return None
    try:
        seconds = float(raw)
        return max(0.0, seconds)
    except ValueError:
        pass
    try:
        target = email.utils.parsedate_to_datetime(raw)
        if target.tzinfo is None:
            target = target.replace(tzinfo=timezone.utc)
        delta = (target - datetime.now(timezone.utc)).total_seconds()
        return max(0.0, delta)
    except (TypeError, ValueError):
        return None


def compute_retry_delay(attempt: int, retry_backoff: float, retry_after: float | None = None) -> float:
    """Compute delay in seconds before the next retry attempt."""
    if retry_after is not None:
        return max(0.0, retry_after)
    return float(retry_backoff * (2**attempt))


def should_retry_response(method: str, status_code: int, attempt: int, max_retries: int) -> bool:
    """Decide whether an HTTP response should be retried."""
    if attempt >= max_retries or status_code not in RETRYABLE_STATUS_CODES:
        return False
    if status_code == 429:
        return True
    return method.upper() in IDEMPOTENT_METHODS


def should_retry_network_error(method: str, attempt: int, max_retries: int) -> bool:
    """Decide whether a transport failure or timeout should be retried."""
    return attempt < max_retries and method.upper() in IDEMPOTENT_METHODS


def _extract_validation_errors(body: Any) -> list[dict[str, Any]]:
    if not isinstance(body, dict):
        return []
    errors = body.get("errors")
    if isinstance(errors, list):
        return [item for item in errors if isinstance(item, dict)]
    detail = body.get("detail")
    if isinstance(detail, list):
        extracted: list[dict[str, Any]] = []
        for item in detail:
            if isinstance(item, dict):
                loc = item.get("loc")
                field = ".".join(str(part) for part in loc) if isinstance(loc, (list, tuple)) else str(loc or "")
                extracted.append(
                    {
                        "field": field,
                        "message": str(item.get("msg", "")),
                        "code": str(item.get("type", "")),
                    }
                )
        return extracted
    return []


def _extract_error_message_and_code(body: Any, status_code: int) -> tuple[str, str | None]:
    code: str | None = None
    if isinstance(body, dict):
        raw_code = body.get("code")
        if isinstance(raw_code, str) and raw_code:
            code = raw_code
        error_obj = body.get("error")
        if isinstance(error_obj, dict):
            if code is None and isinstance(error_obj.get("code"), str):
                code = error_obj["code"]
            if isinstance(error_obj.get("message"), str) and error_obj["message"]:
                return error_obj["message"], code
        detail = body.get("detail")
        if isinstance(detail, str) and detail:
            return detail, code
        if isinstance(detail, list) and detail:
            parts = [str(item.get("msg", item)) if isinstance(item, dict) else str(item) for item in detail]
            return "; ".join(parts), code
        if isinstance(body.get("message"), str) and body["message"]:
            return body["message"], code
    if isinstance(body, str) and body.strip():
        return body.strip()[:300], code
    return f"GhostBill API request failed with status {status_code}.", code


def parse_error_response(response: httpx.Response) -> APIError:
    """Convert an HTTP 4xx/5xx httpx.Response into the typed GhostBill APIError subclass."""
    headers = dict(response.headers.items())
    request_id = response.headers.get("x-request-id") or response.headers.get("request-id")
    body: Any
    try:
        body = response.json()
    except ValueError:
        body = response.text

    message, code = _extract_error_message_and_code(body, response.status_code)
    status_code = response.status_code
    common = {
        "status_code": status_code,
        "code": code,
        "request_id": request_id,
        "response_body": body,
        "response_headers": headers,
    }

    if status_code in (400, 422):
        return ValidationError(message, errors=_extract_validation_errors(body), **common)
    if status_code == 429:
        return RateLimitError(message, retry_after=parse_retry_after(response.headers), **common)
    if status_code >= 500:
        return ServerError(message, **common)
    exc_cls = _STATUS_ERROR_MAP.get(status_code, APIError)
    return exc_cls(message, **common)


def parse_success_response(response: httpx.Response) -> Any:
    """Decode a 2xx response body into Python objects."""
    if response.status_code == 204 or not response.content:
        return None
    try:
        return response.json()
    except ValueError as exc:
        request_id = response.headers.get("x-request-id") or response.headers.get("request-id")
        raise APIError(
            "Invalid JSON payload returned by GhostBill API.",
            status_code=response.status_code,
            request_id=request_id,
            response_body=response.text,
            response_headers=dict(response.headers.items()),
        ) from exc
