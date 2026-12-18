"""Asynchronous HTTP client and resource bindings for the GhostBill API."""

from __future__ import annotations

import asyncio
from collections.abc import Awaitable, Callable, Mapping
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

__all__ = ["AsyncGhostBill"]


class _AsyncResource:
    def __init__(self, execute: Callable[[ep.RequestSpec], Awaitable[Any]]) -> None:
        self._execute = execute

    async def _dict(self, spec: ep.RequestSpec) -> dict[str, Any]:
        return cast(dict[str, Any], await self._execute(spec))


class AsyncMerchantsResource(_AsyncResource):
    """Async merchant registration, profile, and webhook secret rotation."""

    async def register(
        self,
        primary_address: str,
        view_key: str,
        *,
        name: str = "My Store",
        email: str | None = None,
        webhook_url: str | None = None,
    ) -> dict[str, Any]:
        return await self._dict(
            ep.merchant_register_spec(primary_address, view_key, name=name, email=email, webhook_url=webhook_url)
        )

    async def me(self) -> dict[str, Any]:
        return await self._dict(ep.merchant_me_spec())

    async def update(
        self,
        *,
        name: str | None = None,
        email: str | None = None,
        webhook_url: str | None = None,
        prepay_plans: list[dict[str, Any]] | None = None,
    ) -> dict[str, Any]:
        return await self._dict(
            ep.merchant_update_spec(name=name, email=email, webhook_url=webhook_url, prepay_plans=prepay_plans)
        )

    async def regenerate_webhook_secret(self) -> dict[str, Any]:
        return await self._dict(ep.merchant_regenerate_webhook_secret_spec())


class AsyncInvoicesResource(_AsyncResource):
    """Async Monero invoice lifecycle operations."""

    async def create(
        self,
        amount_xmr: str,
        *,
        description: str | None = None,
        expires_in: int | None = None,
        metadata: Mapping[str, Any] | None = None,
    ) -> dict[str, Any]:
        return await self._dict(
            ep.invoice_create_spec(amount_xmr, description=description, expires_in=expires_in, metadata=metadata)
        )

    async def list(
        self,
        *,
        status: str | None = None,
        limit: int = 50,
        starting_after: str | None = None,
        ending_before: str | None = None,
    ) -> dict[str, Any]:
        return await self._dict(
            ep.invoice_list_spec(status=status, limit=limit, starting_after=starting_after, ending_before=ending_before)
        )

    async def get(self, invoice_id: str) -> dict[str, Any]:
        return await self._dict(ep.invoice_get_spec(invoice_id))

    async def cancel(self, invoice_id: str) -> dict[str, Any]:
        return await self._dict(ep.invoice_cancel_spec(invoice_id))


class AsyncPaymentsResource(_AsyncResource):
    """Async on-chain and mempool payment read operations."""

    async def list(
        self,
        *,
        invoice_id: str | None = None,
        status: str | None = None,
        limit: int = 50,
        starting_after: str | None = None,
        ending_before: str | None = None,
    ) -> dict[str, Any]:
        return await self._dict(
            ep.payment_list_spec(
                invoice_id=invoice_id,
                status=status,
                limit=limit,
                starting_after=starting_after,
                ending_before=ending_before,
            )
        )

    async def get(self, payment_id: str) -> dict[str, Any]:
        return await self._dict(ep.payment_get_spec(payment_id))


class AsyncCustomersResource(_AsyncResource):
    """Async customer record management."""

    async def create(
        self,
        *,
        external_id: str | None = None,
        email: str | None = None,
        metadata: Mapping[str, Any] | None = None,
    ) -> dict[str, Any]:
        return await self._dict(ep.customer_create_spec(external_id=external_id, email=email, metadata=metadata))

    async def list(
        self,
        *,
        limit: int = 50,
        starting_after: str | None = None,
        ending_before: str | None = None,
    ) -> dict[str, Any]:
        return await self._dict(
            ep.customer_list_spec(limit=limit, starting_after=starting_after, ending_before=ending_before)
        )

    async def get(self, customer_id: str) -> dict[str, Any]:
        return await self._dict(ep.customer_get_spec(customer_id))

    async def update(
        self,
        customer_id: str,
        *,
        external_id: str | None = None,
        email: str | None = None,
        metadata: Mapping[str, Any] | None = None,
    ) -> dict[str, Any]:
        return await self._dict(
            ep.customer_update_spec(customer_id, external_id=external_id, email=email, metadata=metadata)
        )


class AsyncSubscriptionsResource(_AsyncResource):
    """Async recurring billing, prepay, pause/resume, and renewal logs."""

    async def create(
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
        return await self._dict(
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

    async def list(
        self,
        *,
        status: str | None = None,
        customer_id: str | None = None,
        limit: int = 50,
        starting_after: str | None = None,
        ending_before: str | None = None,
    ) -> dict[str, Any]:
        return await self._dict(
            ep.subscription_list_spec(
                status=status,
                customer_id=customer_id,
                limit=limit,
                starting_after=starting_after,
                ending_before=ending_before,
            )
        )

    async def get(self, subscription_id: str) -> dict[str, Any]:
        return await self._dict(ep.subscription_get_spec(subscription_id))

    async def update(
        self,
        subscription_id: str,
        *,
        amount_xmr: str | None = None,
        interval_days: int | None = None,
        grace_days_soft: int | None = None,
        grace_days_hard: int | None = None,
        metadata: Mapping[str, Any] | None = None,
    ) -> dict[str, Any]:
        return await self._dict(
            ep.subscription_update_spec(
                subscription_id,
                amount_xmr=amount_xmr,
                interval_days=interval_days,
                grace_days_soft=grace_days_soft,
                grace_days_hard=grace_days_hard,
                metadata=metadata,
            )
        )

    async def pause(self, subscription_id: str) -> dict[str, Any]:
        return await self._dict(ep.subscription_action_spec(subscription_id, "pause"))

    async def resume(self, subscription_id: str) -> dict[str, Any]:
        return await self._dict(ep.subscription_action_spec(subscription_id, "resume"))

    async def cancel(self, subscription_id: str) -> dict[str, Any]:
        return await self._dict(ep.subscription_action_spec(subscription_id, "cancel"))

    async def prepay(self, subscription_id: str, periods: int) -> dict[str, Any]:
        return await self._dict(ep.subscription_prepay_spec(subscription_id, periods))

    async def renewal_log(
        self,
        subscription_id: str,
        *,
        limit: int = 50,
        starting_after: str | None = None,
        ending_before: str | None = None,
    ) -> dict[str, Any]:
        return await self._dict(
            ep.subscription_renewal_log_spec(
                subscription_id,
                limit=limit,
                starting_after=starting_after,
                ending_before=ending_before,
            )
        )


class AsyncWebhooksResource(_AsyncResource):
    """Async webhook delivery history and dead-letter queue management."""

    async def list(
        self,
        *,
        invoice_id: str | None = None,
        status: str | None = None,
        limit: int = 50,
        starting_after: str | None = None,
        ending_before: str | None = None,
    ) -> dict[str, Any]:
        return await self._dict(
            ep.webhook_list_spec(
                invoice_id=invoice_id,
                status=status,
                limit=limit,
                starting_after=starting_after,
                ending_before=ending_before,
            )
        )

    async def get(self, delivery_id: str) -> dict[str, Any]:
        return await self._dict(ep.webhook_get_spec(delivery_id))

    async def retry(self, delivery_id: str) -> dict[str, Any]:
        return await self._dict(ep.webhook_retry_spec(delivery_id))

    async def list_dead_letters(
        self,
        *,
        resolved: bool | None = None,
        limit: int = 50,
        starting_after: str | None = None,
        ending_before: str | None = None,
    ) -> dict[str, Any]:
        return await self._dict(
            ep.webhook_dead_letters_spec(
                resolved=resolved,
                limit=limit,
                starting_after=starting_after,
                ending_before=ending_before,
            )
        )

    async def retry_dead_letter(self, dlq_id: str) -> dict[str, Any]:
        return await self._dict(ep.webhook_retry_dead_letter_spec(dlq_id))


class AsyncApiKeysResource(_AsyncResource):
    """Async API key creation, listing, and revocation."""

    async def create(self, *, label: str | None = None, environment: str = "live") -> dict[str, Any]:
        return await self._dict(ep.api_key_create_spec(label=label, environment=environment))

    async def list(
        self,
        *,
        limit: int = 50,
        starting_after: str | None = None,
        ending_before: str | None = None,
    ) -> dict[str, Any]:
        return await self._dict(
            ep.api_key_list_spec(limit=limit, starting_after=starting_after, ending_before=ending_before)
        )

    async def revoke(self, key_id: str) -> dict[str, Any]:
        return await self._dict(ep.api_key_revoke_spec(key_id))


class AsyncAnalyticsResource(_AsyncResource):
    """Async revenue, invoice, and subscription analytics endpoints."""

    async def revenue(self, *, period: str = "30d") -> dict[str, Any]:
        return await self._dict(ep.analytics_revenue_spec(period=period))

    async def invoices(self, *, period_days: int = 30) -> dict[str, Any]:
        return await self._dict(ep.analytics_invoices_spec(period_days=period_days))

    async def subscriptions(self) -> dict[str, Any]:
        return await self._dict(ep.analytics_subscriptions_spec())


class AsyncPriceResource(_AsyncResource):
    """Async public cached XMR fiat reference price endpoint."""

    async def get(self) -> dict[str, Any]:
        return await self._dict(ep.price_get_spec())


class AsyncGhostBill:
    """Asynchronous client for the GhostBill REST API."""

    def __init__(
        self,
        api_key: str | None = None,
        *,
        base_url: str | None = None,
        timeout: float = 30.0,
        max_retries: int = 3,
        proxy: str | None = None,
        retry_backoff: float = 0.5,
        transport: httpx.AsyncBaseTransport | None = None,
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
        self._client = httpx.AsyncClient(**client_kwargs)

        self.merchants = AsyncMerchantsResource(self._execute)
        self.invoices = AsyncInvoicesResource(self._execute)
        self.payments = AsyncPaymentsResource(self._execute)
        self.customers = AsyncCustomersResource(self._execute)
        self.subscriptions = AsyncSubscriptionsResource(self._execute)
        self.webhooks = AsyncWebhooksResource(self._execute)
        self.api_keys = AsyncApiKeysResource(self._execute)
        self.analytics = AsyncAnalyticsResource(self._execute)
        self.price = AsyncPriceResource(self._execute)

    async def _execute(self, spec: ep.RequestSpec) -> Any:
        return await self.request(spec.method, spec.path, params=spec.params, json=spec.json_body)

    async def request(
        self,
        method: str,
        path: str,
        *,
        params: Mapping[str, Any] | None = None,
        json: Any = None,
    ) -> Any:
        """Send an async HTTP request with retry/backoff and typed error mapping."""
        max_retries = self._config.max_retries
        for attempt in range(max_retries + 1):
            try:
                response = await self._client.request(method, path, params=params, json=json)
            except httpx.TimeoutException as exc:
                if should_retry_network_error(method, attempt, max_retries):
                    await asyncio.sleep(compute_retry_delay(attempt, self._retry_backoff))
                    continue
                raise RequestTimeoutError(f"Request timed out calling {method.upper()} {path}: {exc}") from exc
            except httpx.TransportError as exc:
                if should_retry_network_error(method, attempt, max_retries):
                    await asyncio.sleep(compute_retry_delay(attempt, self._retry_backoff))
                    continue
                raise NetworkError(f"Network error calling {method.upper()} {path}: {exc}") from exc

            if response.status_code < 400:
                return parse_success_response(response)

            if should_retry_response(method, response.status_code, attempt, max_retries):
                retry_after = parse_retry_after(response.headers) if response.status_code == 429 else None
                await asyncio.sleep(compute_retry_delay(attempt, self._retry_backoff, retry_after))
                continue

            raise parse_error_response(response)

        raise NetworkError(f"Exhausted retries calling {method.upper()} {path}.")

    async def health(self) -> dict[str, Any]:
        """Return backend health and block detection telemetry."""
        return cast(dict[str, Any], await self._execute(ep.health_spec()))

    async def aclose(self) -> None:
        """Close the underlying asynchronous HTTP connection pool."""
        await self._client.aclose()

    async def __aenter__(self) -> AsyncGhostBill:
        return self

    async def __aexit__(self, *_: object) -> None:
        await self.aclose()

    def __repr__(self) -> str:
        return f"AsyncGhostBill(api_key={self._config.masked_key()!r}, base_url={self._config.base_url!r})"
