"""Synchronous HTTP client and resource bindings for the GhostBill API."""

from __future__ import annotations

import time
from collections.abc import Callable, Mapping
from typing import Any, cast

import httpx

from . import _endpoints as ep
from ._config import _ClientConfig
from ._transport import (
    build_default_headers,
    compute_retry_delay,
    parse_error_response,
    parse_retry_after,
    parse_success_response,
    should_retry_network_error,
    should_retry_response,
    validate_transport_options,
)
from .errors import NetworkError, RequestTimeoutError

__all__ = ["GhostBill"]


class _SyncResource:
    def __init__(self, execute: Callable[[ep.RequestSpec], Any]) -> None:
        self._execute = execute

    def _dict(self, spec: ep.RequestSpec) -> dict[str, Any]:
        return cast(dict[str, Any], self._execute(spec))


class MerchantsResource(_SyncResource):
    """Merchant registration, profile, and webhook secret rotation."""

    def register(
        self,
        primary_address: str,
        view_key: str,
        *,
        name: str = "My Store",
        email: str | None = None,
        webhook_url: str | None = None,
    ) -> dict[str, Any]:
        return self._dict(
            ep.merchant_register_spec(primary_address, view_key, name=name, email=email, webhook_url=webhook_url)
        )

    def me(self) -> dict[str, Any]:
        return self._dict(ep.merchant_me_spec())

    def update(
        self,
        *,
        name: str | None = None,
        email: str | None = None,
        webhook_url: str | None = None,
        prepay_plans: list[dict[str, Any]] | None = None,
    ) -> dict[str, Any]:
        return self._dict(
            ep.merchant_update_spec(name=name, email=email, webhook_url=webhook_url, prepay_plans=prepay_plans)
        )

    def regenerate_webhook_secret(self) -> dict[str, Any]:
        return self._dict(ep.merchant_regenerate_webhook_secret_spec())


class InvoicesResource(_SyncResource):
    """Monero invoice lifecycle operations."""

    def create(
        self,
        amount_xmr: str,
        *,
        description: str | None = None,
        expires_in: int | None = None,
        metadata: Mapping[str, Any] | None = None,
    ) -> dict[str, Any]:
        return self._dict(
            ep.invoice_create_spec(amount_xmr, description=description, expires_in=expires_in, metadata=metadata)
        )

    def list(
        self,
        *,
        status: str | None = None,
        limit: int = 50,
        starting_after: str | None = None,
        ending_before: str | None = None,
    ) -> dict[str, Any]:
        return self._dict(
            ep.invoice_list_spec(status=status, limit=limit, starting_after=starting_after, ending_before=ending_before)
        )

    def get(self, invoice_id: str) -> dict[str, Any]:
        return self._dict(ep.invoice_get_spec(invoice_id))

    def cancel(self, invoice_id: str) -> dict[str, Any]:
        return self._dict(ep.invoice_cancel_spec(invoice_id))


class PaymentsResource(_SyncResource):
    """On-chain and mempool payment read operations."""

    def list(
        self,
        *,
        invoice_id: str | None = None,
        status: str | None = None,
        limit: int = 50,
        starting_after: str | None = None,
        ending_before: str | None = None,
    ) -> dict[str, Any]:
        return self._dict(
            ep.payment_list_spec(
                invoice_id=invoice_id,
                status=status,
                limit=limit,
                starting_after=starting_after,
                ending_before=ending_before,
            )
        )

    def get(self, payment_id: str) -> dict[str, Any]:
        return self._dict(ep.payment_get_spec(payment_id))


class CustomersResource(_SyncResource):
    """Customer record management."""

    def create(
        self,
        *,
        external_id: str | None = None,
        email: str | None = None,
        metadata: Mapping[str, Any] | None = None,
    ) -> dict[str, Any]:
        return self._dict(ep.customer_create_spec(external_id=external_id, email=email, metadata=metadata))

    def list(
        self,
        *,
        limit: int = 50,
        starting_after: str | None = None,
        ending_before: str | None = None,
    ) -> dict[str, Any]:
        return self._dict(
            ep.customer_list_spec(limit=limit, starting_after=starting_after, ending_before=ending_before)
        )

    def get(self, customer_id: str) -> dict[str, Any]:
        return self._dict(ep.customer_get_spec(customer_id))

    def update(
        self,
        customer_id: str,
        *,
        external_id: str | None = None,
        email: str | None = None,
        metadata: Mapping[str, Any] | None = None,
    ) -> dict[str, Any]:
        return self._dict(ep.customer_update_spec(customer_id, external_id=external_id, email=email, metadata=metadata))


class SubscriptionsResource(_SyncResource):
    """Recurring billing, prepay, pause/resume, and renewal logs."""

    def create(
        self,
        customer_id: str,
        amount_xmr: str,
        interval_days: int,
        *,
        grace_days_soft: int = 3,
        grace_days_hard: int = 7,
        start_at: str | None = None,
        trial_days: int | None = None,
        metadata: Mapping[str, Any] | None = None,
    ) -> dict[str, Any]:
        return self._dict(
            ep.subscription_create_spec(
                customer_id,
                amount_xmr,
                interval_days,
                grace_days_soft=grace_days_soft,
                grace_days_hard=grace_days_hard,
                start_at=start_at,
                trial_days=trial_days,
                metadata=metadata,
            )
        )

    def list(
        self,
        *,
        status: str | None = None,
        customer_id: str | None = None,
        limit: int = 50,
        starting_after: str | None = None,
        ending_before: str | None = None,
    ) -> dict[str, Any]:
        return self._dict(
            ep.subscription_list_spec(
                status=status,
                customer_id=customer_id,
                limit=limit,
                starting_after=starting_after,
                ending_before=ending_before,
            )
        )

    def get(self, subscription_id: str) -> dict[str, Any]:
        return self._dict(ep.subscription_get_spec(subscription_id))

    def update(
        self,
        subscription_id: str,
        *,
        amount_xmr: str | None = None,
        interval_days: int | None = None,
        grace_days_soft: int | None = None,
        grace_days_hard: int | None = None,
        metadata: Mapping[str, Any] | None = None,
    ) -> dict[str, Any]:
        return self._dict(
            ep.subscription_update_spec(
                subscription_id,
                amount_xmr=amount_xmr,
                interval_days=interval_days,
                grace_days_soft=grace_days_soft,
                grace_days_hard=grace_days_hard,
                metadata=metadata,
            )
        )

    def pause(self, subscription_id: str) -> dict[str, Any]:
        return self._dict(ep.subscription_action_spec(subscription_id, "pause"))

    def resume(self, subscription_id: str) -> dict[str, Any]:
        return self._dict(ep.subscription_action_spec(subscription_id, "resume"))

    def cancel(self, subscription_id: str) -> dict[str, Any]:
        return self._dict(ep.subscription_action_spec(subscription_id, "cancel"))

    def prepay(self, subscription_id: str, periods: int) -> dict[str, Any]:
        return self._dict(ep.subscription_prepay_spec(subscription_id, periods))

    def renewal_log(
        self,
        subscription_id: str,
        *,
        limit: int = 50,
        starting_after: str | None = None,
        ending_before: str | None = None,
    ) -> dict[str, Any]:
        return self._dict(
            ep.subscription_renewal_log_spec(
                subscription_id,
                limit=limit,
                starting_after=starting_after,
                ending_before=ending_before,
            )
        )


class WebhooksResource(_SyncResource):
    """Webhook delivery history and dead-letter queue management."""

    def list(
        self,
        *,
        invoice_id: str | None = None,
        status: str | None = None,
        limit: int = 50,
        starting_after: str | None = None,
        ending_before: str | None = None,
    ) -> dict[str, Any]:
        return self._dict(
            ep.webhook_list_spec(
                invoice_id=invoice_id,
                status=status,
                limit=limit,
                starting_after=starting_after,
                ending_before=ending_before,
            )
        )

    def get(self, delivery_id: str) -> dict[str, Any]:
        return self._dict(ep.webhook_get_spec(delivery_id))

    def retry(self, delivery_id: str) -> dict[str, Any]:
        return self._dict(ep.webhook_retry_spec(delivery_id))

    def list_dead_letters(
        self,
        *,
        resolved: bool | None = None,
        limit: int = 50,
        starting_after: str | None = None,
        ending_before: str | None = None,
    ) -> dict[str, Any]:
        return self._dict(
            ep.webhook_dead_letters_spec(
                resolved=resolved,
                limit=limit,
                starting_after=starting_after,
                ending_before=ending_before,
            )
        )

    def retry_dead_letter(self, dlq_id: str) -> dict[str, Any]:
        return self._dict(ep.webhook_retry_dead_letter_spec(dlq_id))


class ApiKeysResource(_SyncResource):
    """API key creation, listing, and revocation."""

    def create(self, *, label: str | None = None, environment: str = "live") -> dict[str, Any]:
        return self._dict(ep.api_key_create_spec(label=label, environment=environment))

    def list(
        self,
        *,
        limit: int = 50,
        starting_after: str | None = None,
        ending_before: str | None = None,
    ) -> dict[str, Any]:
        return self._dict(ep.api_key_list_spec(limit=limit, starting_after=starting_after, ending_before=ending_before))

    def revoke(self, key_id: str) -> dict[str, Any]:
        return self._dict(ep.api_key_revoke_spec(key_id))


class AnalyticsResource(_SyncResource):
    """Revenue, invoice, and subscription analytics endpoints."""

    def revenue(self, *, period: str = "30d") -> dict[str, Any]:
        return self._dict(ep.analytics_revenue_spec(period=period))

    def invoices(self, *, period_days: int = 30) -> dict[str, Any]:
        return self._dict(ep.analytics_invoices_spec(period_days=period_days))

    def subscriptions(self) -> dict[str, Any]:
        return self._dict(ep.analytics_subscriptions_spec())


class PriceResource(_SyncResource):
    """Public cached XMR fiat reference price endpoint."""

    def get(self) -> dict[str, Any]:
        return self._dict(ep.price_get_spec())


class GhostBill:
    """Synchronous client for the GhostBill REST API."""

    def __init__(
        self,
        api_key: str | None = None,
        *,
        base_url: str | None = None,
        timeout: float = 30.0,
        max_retries: int = 3,
        proxy: str | None = None,
        retry_backoff: float = 0.5,
        transport: httpx.BaseTransport | None = None,
    ) -> None:
        self._config = _ClientConfig(api_key, base_url, timeout, max_retries)
        self._proxy, self._retry_backoff = validate_transport_options(proxy, retry_backoff)
        client_kwargs: dict[str, Any] = {
            "base_url": self._config.base_url,
            "headers": build_default_headers(self._config.api_key),
            "timeout": self._config.timeout,
            "follow_redirects": False,
        }
        if self._proxy is not None:
            client_kwargs["proxy"] = self._proxy
        if transport is not None:
            client_kwargs["transport"] = transport
        self._client = httpx.Client(**client_kwargs)

        self.merchants = MerchantsResource(self._execute)
        self.invoices = InvoicesResource(self._execute)
        self.payments = PaymentsResource(self._execute)
        self.customers = CustomersResource(self._execute)
        self.subscriptions = SubscriptionsResource(self._execute)
        self.webhooks = WebhooksResource(self._execute)
        self.api_keys = ApiKeysResource(self._execute)
        self.analytics = AnalyticsResource(self._execute)
        self.price = PriceResource(self._execute)

    def _execute(self, spec: ep.RequestSpec) -> Any:
        return self.request(spec.method, spec.path, params=spec.params, json=spec.json_body)

    def request(
        self,
        method: str,
        path: str,
        *,
        params: Mapping[str, Any] | None = None,
        json: Any = None,
    ) -> Any:
        """Send an HTTP request with retry/backoff and typed error mapping."""
        max_retries = self._config.max_retries
        for attempt in range(max_retries + 1):
            try:
                response = self._client.request(method, path, params=params, json=json)
            except httpx.TimeoutException as exc:
                if should_retry_network_error(method, attempt, max_retries):
                    time.sleep(compute_retry_delay(attempt, self._retry_backoff))
                    continue
                raise RequestTimeoutError(f"Request timed out calling {method.upper()} {path}: {exc}") from exc
            except httpx.TransportError as exc:
                if should_retry_network_error(method, attempt, max_retries):
                    time.sleep(compute_retry_delay(attempt, self._retry_backoff))
                    continue
                raise NetworkError(f"Network error calling {method.upper()} {path}: {exc}") from exc

            if response.status_code < 400:
                return parse_success_response(response)

            if should_retry_response(method, response.status_code, attempt, max_retries):
                retry_after = parse_retry_after(response.headers) if response.status_code == 429 else None
                time.sleep(compute_retry_delay(attempt, self._retry_backoff, retry_after))
                continue

            raise parse_error_response(response)

        raise NetworkError(f"Exhausted retries calling {method.upper()} {path}.")

    def health(self) -> dict[str, Any]:
        """Return backend health and block detection telemetry."""
        return cast(dict[str, Any], self._execute(ep.health_spec()))

    def close(self) -> None:
        """Close the underlying synchronous HTTP connection pool."""
        self._client.close()

    def __enter__(self) -> GhostBill:
        return self

    def __exit__(self, *_: object) -> None:
        self.close()

    def __repr__(self) -> str:
        return f"GhostBill(api_key={self._config.masked_key()!r}, base_url={self._config.base_url!r})"
