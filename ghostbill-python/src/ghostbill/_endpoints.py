"""Pure request-specification builders shared by sync and async GhostBill clients."""

from __future__ import annotations

from collections.abc import Mapping
from dataclasses import dataclass
from typing import Any

from ._transport import clean_mapping, normalize_query_params, safe_path_segment


@dataclass(frozen=True, slots=True)
class RequestSpec:
    """Immutable HTTP request description resolved against the GhostBill base URL."""

    method: str
    path: str
    params: dict[str, Any] | None = None
    json_body: dict[str, Any] | None = None


def health_spec() -> RequestSpec:
    return RequestSpec("GET", "/health")


def price_get_spec() -> RequestSpec:
    return RequestSpec("GET", "/v1/price")


def merchant_register_spec(
    primary_address: str,
    view_key: str,
    *,
    name: str = "My Store",
    email: str | None = None,
    webhook_url: str | None = None,
) -> RequestSpec:
    body = clean_mapping(
        {
            "primary_address": primary_address,
            "view_key": view_key,
            "name": name,
            "email": email,
            "webhook_url": webhook_url,
        }
    )
    return RequestSpec("POST", "/v1/merchants", json_body=body)


def merchant_me_spec() -> RequestSpec:
    return RequestSpec("GET", "/v1/merchants/me")


def merchant_update_spec(
    *,
    name: str | None = None,
    email: str | None = None,
    webhook_url: str | None = None,
    prepay_plans: list[dict[str, Any]] | None = None,
) -> RequestSpec:
    body = clean_mapping(
        {
            "name": name,
            "email": email,
            "webhook_url": webhook_url,
            "prepay_plans": prepay_plans,
        }
    )
    return RequestSpec("PATCH", "/v1/merchants/me", json_body=body or {})


def merchant_regenerate_webhook_secret_spec() -> RequestSpec:
    return RequestSpec("POST", "/v1/merchants/me/webhook-secret")


def invoice_create_spec(
    amount_xmr: str,
    *,
    description: str | None = None,
    expires_in: int | None = None,
    metadata: Mapping[str, Any] | None = None,
) -> RequestSpec:
    body = clean_mapping(
        {
            "amount_xmr": amount_xmr,
            "description": description,
            "expires_in": expires_in,
            "metadata": dict(metadata) if metadata is not None else None,
        }
    )
    return RequestSpec("POST", "/v1/invoices", json_body=body)


def invoice_list_spec(
    *,
    status: str | None = None,
    limit: int = 50,
    starting_after: str | None = None,
    ending_before: str | None = None,
) -> RequestSpec:
    params = normalize_query_params(
        {
            "status": status,
            "limit": limit,
            "starting_after": starting_after,
            "ending_before": ending_before,
        }
    )
    return RequestSpec("GET", "/v1/invoices", params=params)


def invoice_get_spec(invoice_id: str) -> RequestSpec:
    return RequestSpec("GET", f"/v1/invoices/{safe_path_segment(invoice_id, 'invoice_id')}")


def invoice_cancel_spec(invoice_id: str) -> RequestSpec:
    return RequestSpec("POST", f"/v1/invoices/{safe_path_segment(invoice_id, 'invoice_id')}/cancel")


def payment_list_spec(
    *,
    invoice_id: str | None = None,
    status: str | None = None,
    limit: int = 50,
    starting_after: str | None = None,
    ending_before: str | None = None,
) -> RequestSpec:
    params = normalize_query_params(
        {
            "invoice_id": invoice_id,
            "status": status,
            "limit": limit,
            "starting_after": starting_after,
            "ending_before": ending_before,
        }
    )
    return RequestSpec("GET", "/v1/payments", params=params)


def payment_get_spec(payment_id: str) -> RequestSpec:
    return RequestSpec("GET", f"/v1/payments/{safe_path_segment(payment_id, 'payment_id')}")


def customer_create_spec(
    *,
    external_id: str | None = None,
    email: str | None = None,
    metadata: Mapping[str, Any] | None = None,
) -> RequestSpec:
    body = clean_mapping(
        {
            "external_id": external_id,
            "email": email,
            "metadata": dict(metadata) if metadata is not None else None,
        }
    )
    return RequestSpec("POST", "/v1/customers", json_body=body or {})


def customer_list_spec(
    *,
    limit: int = 50,
    starting_after: str | None = None,
    ending_before: str | None = None,
) -> RequestSpec:
    params = normalize_query_params(
        {
            "limit": limit,
            "starting_after": starting_after,
            "ending_before": ending_before,
        }
    )
    return RequestSpec("GET", "/v1/customers", params=params)


def customer_get_spec(customer_id: str) -> RequestSpec:
    return RequestSpec("GET", f"/v1/customers/{safe_path_segment(customer_id, 'customer_id')}")


def customer_update_spec(
    customer_id: str,
    *,
    external_id: str | None = None,
    email: str | None = None,
    metadata: Mapping[str, Any] | None = None,
) -> RequestSpec:
    body = clean_mapping(
        {
            "external_id": external_id,
            "email": email,
            "metadata": dict(metadata) if metadata is not None else None,
        }
    )
    return RequestSpec("PATCH", f"/v1/customers/{safe_path_segment(customer_id, 'customer_id')}", json_body=body or {})


def subscription_create_spec(
    customer_id: str,
    amount_xmr: str,
    interval_days: int,
    *,
    grace_days_soft: int = 3,
    grace_days_hard: int = 7,
    start_at: str | None = None,
    trial_days: int | None = None,
    metadata: Mapping[str, Any] | None = None,
) -> RequestSpec:
    body = clean_mapping(
        {
            "customer_id": customer_id,
            "amount_xmr": amount_xmr,
            "interval_days": interval_days,
            "grace_days_soft": grace_days_soft,
            "grace_days_hard": grace_days_hard,
            "start_at": start_at,
            "trial_days": trial_days,
            "metadata": dict(metadata) if metadata is not None else None,
        }
    )
    return RequestSpec("POST", "/v1/subscriptions", json_body=body)


def subscription_list_spec(
    *,
    status: str | None = None,
    customer_id: str | None = None,
    limit: int = 50,
    starting_after: str | None = None,
    ending_before: str | None = None,
) -> RequestSpec:
    params = normalize_query_params(
        {
            "status": status,
            "customer_id": customer_id,
            "limit": limit,
            "starting_after": starting_after,
            "ending_before": ending_before,
        }
    )
    return RequestSpec("GET", "/v1/subscriptions", params=params)


def subscription_get_spec(subscription_id: str) -> RequestSpec:
    return RequestSpec("GET", f"/v1/subscriptions/{safe_path_segment(subscription_id, 'subscription_id')}")


def subscription_update_spec(
    subscription_id: str,
    *,
    amount_xmr: str | None = None,
    interval_days: int | None = None,
    grace_days_soft: int | None = None,
    grace_days_hard: int | None = None,
    metadata: Mapping[str, Any] | None = None,
) -> RequestSpec:
    body = clean_mapping(
        {
            "amount_xmr": amount_xmr,
            "interval_days": interval_days,
            "grace_days_soft": grace_days_soft,
            "grace_days_hard": grace_days_hard,
            "metadata": dict(metadata) if metadata is not None else None,
        }
    )
    return RequestSpec(
        "PATCH",
        f"/v1/subscriptions/{safe_path_segment(subscription_id, 'subscription_id')}",
        json_body=body or {},
    )


def subscription_action_spec(subscription_id: str, action: str) -> RequestSpec:
    seg = safe_path_segment(subscription_id, "subscription_id")
    return RequestSpec("POST", f"/v1/subscriptions/{seg}/{action}")


def subscription_prepay_spec(subscription_id: str, periods: int) -> RequestSpec:
    seg = safe_path_segment(subscription_id, "subscription_id")
    return RequestSpec("POST", f"/v1/subscriptions/{seg}/prepay", json_body={"periods": periods})


def subscription_renewal_log_spec(
    subscription_id: str,
    *,
    limit: int = 50,
    starting_after: str | None = None,
    ending_before: str | None = None,
) -> RequestSpec:
    seg = safe_path_segment(subscription_id, "subscription_id")
    params = normalize_query_params(
        {
            "limit": limit,
            "starting_after": starting_after,
            "ending_before": ending_before,
        }
    )
    return RequestSpec("GET", f"/v1/subscriptions/{seg}/renewal-log", params=params)


def webhook_list_spec(
    *,
    invoice_id: str | None = None,
    status: str | None = None,
    limit: int = 50,
    starting_after: str | None = None,
    ending_before: str | None = None,
) -> RequestSpec:
    params = normalize_query_params(
        {
            "invoice_id": invoice_id,
            "status": status,
            "limit": limit,
            "starting_after": starting_after,
            "ending_before": ending_before,
        }
    )
    return RequestSpec("GET", "/v1/webhooks", params=params)


def webhook_get_spec(delivery_id: str) -> RequestSpec:
    return RequestSpec("GET", f"/v1/webhooks/{safe_path_segment(delivery_id, 'delivery_id')}")


def webhook_retry_spec(delivery_id: str) -> RequestSpec:
    return RequestSpec("POST", f"/v1/webhooks/{safe_path_segment(delivery_id, 'delivery_id')}/retry")


def webhook_dead_letters_spec(
    *,
    resolved: bool | None = None,
    limit: int = 50,
    starting_after: str | None = None,
    ending_before: str | None = None,
) -> RequestSpec:
    params = normalize_query_params(
        {
            "resolved": resolved,
            "limit": limit,
            "starting_after": starting_after,
            "ending_before": ending_before,
        }
    )
    return RequestSpec("GET", "/v1/webhooks/dead-letters", params=params)


def webhook_retry_dead_letter_spec(dlq_id: str) -> RequestSpec:
    return RequestSpec("POST", f"/v1/webhooks/dead-letters/{safe_path_segment(dlq_id, 'dlq_id')}/retry")


def api_key_create_spec(*, label: str | None = None, environment: str = "live") -> RequestSpec:
    body = clean_mapping({"label": label, "environment": environment})
    return RequestSpec("POST", "/v1/api-keys", json_body=body)


def api_key_list_spec(
    *,
    limit: int = 50,
    starting_after: str | None = None,
    ending_before: str | None = None,
) -> RequestSpec:
    params = normalize_query_params(
        {
            "limit": limit,
            "starting_after": starting_after,
            "ending_before": ending_before,
        }
    )
    return RequestSpec("GET", "/v1/api-keys", params=params)


def api_key_revoke_spec(key_id: str) -> RequestSpec:
    return RequestSpec("DELETE", f"/v1/api-keys/{safe_path_segment(key_id, 'key_id')}")


def analytics_revenue_spec(*, period: str = "30d") -> RequestSpec:
    return RequestSpec("GET", "/v1/analytics/revenue", params={"period": period})


def analytics_invoices_spec(*, period_days: int = 30) -> RequestSpec:
    return RequestSpec("GET", "/v1/analytics/invoices", params={"period_days": period_days})


def analytics_subscriptions_spec() -> RequestSpec:
    return RequestSpec("GET", "/v1/analytics/subscriptions")
