"""
Tor SOCKS5 proxy for outgoing HTTP requests.

Routes all outgoing traffic (webhooks, price feed) through Tor.
Benefits:
    - Merchant webhook endpoints don't see server IP
    - Price feed APIs don't see server IP
    - All outgoing traffic anonymized

Config (.env):
    TOR_PROXY=socks5h://127.0.0.1:9050
    GHOSTBILL_USE_TOR_PROXY=true
    GHOSTBILL_TOR_ONLY=false

If GHOSTBILL_TOR_ONLY=true:
    - Reject non-.onion webhook URLs (400)
    - All outgoing via Tor only
"""

import asyncio
import logging
import socket
from ipaddress import ip_address
from typing import Any
from urllib.parse import urlparse

import httpx

from app.config import settings

logger = logging.getLogger(__name__)


class TorProxy:
    """HTTP client that routes requests through Tor SOCKS5 proxy."""

    def __init__(self) -> None:
        self._proxy_url: str = settings.tor_proxy  # socks5h://127.0.0.1:9050
        self._enabled: bool = settings.use_tor_proxy
        self._tor_only: bool = settings.tor_only

    @property
    def enabled(self) -> bool:
        return self._enabled

    @property
    def tor_only(self) -> bool:
        return self._tor_only

    def is_onion_url(self, url: str) -> bool:
        """Check if URL is a .onion address."""
        try:
            parsed = urlparse(url)
            return parsed.hostname is not None and parsed.hostname.endswith(".onion")
        except Exception:
            return False

    @staticmethod
    def _is_disallowed_ip(addr: Any) -> bool:
        return bool(
            addr.is_private
            or addr.is_loopback
            or addr.is_link_local
            or addr.is_multicast
            or addr.is_reserved
            or addr.is_unspecified
        )

    def _validate_url_syntax(self, url: str) -> tuple[bool, str | None, str | None, Any]:
        try:
            parsed = urlparse(url)
        except Exception as exc:
            return False, f"Invalid webhook URL: {exc}", None, None

        if parsed.scheme not in ("http", "https"):
            return False, "Webhook URL scheme must be http or https", None, None
        if parsed.username or parsed.password:
            return False, "Webhook URL must not include credentials", None, None
        if not parsed.hostname:
            return False, "Webhook URL host is required", None, None

        is_onion = parsed.hostname.endswith(".onion")
        if self._tor_only and not is_onion:
            return False, "TOR_ONLY mode: only .onion webhook URLs accepted", None, None
        if is_onion:
            return True, None, None, None

        hostname = parsed.hostname.rstrip(".").lower()
        if hostname in {"localhost"} or hostname.endswith((".localhost", ".local", ".internal")):
            return False, "Webhook URL must not target local or internal hostnames", None, None
        try:
            host_ip = ip_address(hostname)
        except ValueError:
            host_ip = None
        if host_ip is not None:
            if self._is_disallowed_ip(host_ip):
                return False, "Webhook URL must not target private, loopback, or reserved IP addresses", None, None
            return True, None, hostname, host_ip
        return True, None, hostname, None

    def _validate_resolved_infos(self, infos: list) -> tuple[bool, str | None]:
        for _family, _type, _proto, _canon, sockaddr in infos:
            raw_ip = sockaddr[0].split("%", 1)[0]
            try:
                resolved_ip = ip_address(raw_ip)
            except ValueError:
                continue
            if self._is_disallowed_ip(resolved_ip):
                return False, "Webhook URL hostname resolved to a private or reserved IP address"
        return True, None

    def validate_webhook_url(self, url: str) -> tuple[bool, str | None]:
        """Validate webhook URL against TOR_ONLY and SSRF IP policies."""
        ok, err, hostname, host_ip = self._validate_url_syntax(url)
        if not ok or hostname is None or host_ip is not None:
            return ok, err
        try:
            infos = socket.getaddrinfo(hostname, None)
        except socket.gaierror:
            infos = []
        return self._validate_resolved_infos(infos)

    async def validate_webhook_url_async(self, url: str) -> tuple[bool, str | None]:
        """Async variant of validate_webhook_url using non-blocking DNS resolution."""
        ok, err, hostname, host_ip = self._validate_url_syntax(url)
        if not ok or hostname is None or host_ip is not None:
            return ok, err
        try:
            infos = await asyncio.get_running_loop().getaddrinfo(hostname, None)
        except socket.gaierror:
            infos = []
        return self._validate_resolved_infos(infos)

    def _get_client_kwargs(self, timeout: float = 15.0) -> dict[str, Any]:
        """Build httpx.AsyncClient kwargs with optional proxy and redirects disabled."""
        kwargs: dict[str, Any] = {"timeout": timeout, "follow_redirects": False}
        if self._enabled:
            kwargs["proxy"] = self._proxy_url
        return kwargs

    async def post(
        self,
        url: str,
        content: bytes | None = None,
        headers: dict[str, str] | None = None,
        timeout: float = 15.0,
        **kwargs: Any,
    ) -> httpx.Response:
        """Send POST request, optionally via Tor SOCKS5."""
        client_kwargs = self._get_client_kwargs(timeout)
        async with httpx.AsyncClient(**client_kwargs) as client:
            response = await client.post(url, content=content, headers=headers, **kwargs)
        if self._enabled:
            logger.debug("POST via Tor: %s -> %d", url, response.status_code)
        return response

    async def post_bounded(
        self,
        url: str,
        content: bytes | None = None,
        headers: dict[str, str] | None = None,
        timeout: float = 15.0,
        max_response_bytes: int = 65536,
    ) -> tuple[int, str]:
        """Send POST request while capping streamed response body size."""
        client_kwargs = self._get_client_kwargs(timeout)
        chunks: list[bytes] = []
        total = 0
        async with httpx.AsyncClient(**client_kwargs) as client:
            async with client.stream("POST", url, content=content, headers=headers) as response:
                status_code = response.status_code
                async for chunk in response.aiter_bytes():
                    remaining = max_response_bytes - total
                    if remaining <= 0:
                        break
                    piece = chunk[:remaining]
                    chunks.append(piece)
                    total += len(piece)
                    if total >= max_response_bytes:
                        break
        body_text = b"".join(chunks).decode("utf-8", errors="replace")
        if self._enabled:
            logger.debug("POST via Tor: %s -> %d", url, status_code)
        return status_code, body_text

    async def get(
        self,
        url: str,
        params: dict[str, Any] | None = None,
        timeout: float = 15.0,
        **kwargs: Any,
    ) -> httpx.Response:
        """Send GET request, optionally via Tor SOCKS5.

        Args:
            url: Target URL.
            params: Query parameters.
            timeout: Request timeout in seconds.

        Returns:
            httpx.Response object.
        """
        client_kwargs = self._get_client_kwargs(timeout)
        async with httpx.AsyncClient(**client_kwargs) as client:
            response = await client.get(url, params=params, **kwargs)
        if self._enabled:
            logger.debug("GET via Tor: %s -> %d", url, response.status_code)
        return response


# Module-level instance

tor_proxy = TorProxy()
