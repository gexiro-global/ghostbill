"""Rate limiter middleware.

Wraps core/rate_limit.py into Starlette middleware.
Hybrid IP-based and per-merchant rate limiting.

Flow:
1. Skip exempt paths/IPs
2. IP-based check (existing: sorted set, 6 tiers)
3. If authenticated (Bearer gb_*) -> merchant-based check (INCR+EXPIRE)
4. Merchant headers override IP headers in response
"""

import logging
import re
from ipaddress import ip_address

from starlette.middleware.base import BaseHTTPMiddleware, RequestResponseEndpoint
from starlette.requests import Request
from starlette.responses import JSONResponse, Response

from app.config import settings
from app.core.rate_limit import (
    MerchantRateLimiter,
    RateTier,
    SlidingWindowRateLimiter,
    detect_tor_request,
    get_identifier_for_key,
)

logger = logging.getLogger(__name__)

# Paths exempt from rate limiting
EXEMPT_PATHS = {"/health", "/ready", "/docs", "/openapi.json"}

# Socket peer IPs exempt from rate limiting (direct loopback only)
EXEMPT_IPS = {"127.0.0.1", "::1"}

# Proxies allowed to supply X-Forwarded-For (merged with settings.trusted_proxy_set)
TRUSTED_PROXIES = {"127.0.0.1", "::1"}

AUTH_FAIL_KEY_PREFIX = "ratelimit:auth_fail:"
AUTH_FAIL_LIMIT = 10

# Public API paths - higher rate limit, no auth required
PUBLIC_API_PATTERN = re.compile(
    r"^/v1/invoices/[0-9a-f\-]{36}/public$|^/v1/invoices/[0-9a-f\-]{36}/events$|^/pay/[0-9a-f\-]{36}$",
    re.IGNORECASE,
)

# Methods considered "write" for merchant rate limiting
WRITE_METHODS = {"POST", "PATCH", "DELETE", "PUT"}


class RateLimiterMiddleware(BaseHTTPMiddleware):
    """HTTP middleware for rate limiting API requests."""

    def __init__(self, app, redis=None):
        super().__init__(app)
        self._redis = redis
        self._limiter: SlidingWindowRateLimiter | None = None
        self._merchant_limiter: MerchantRateLimiter | None = None

    def _get_limiter(self, redis) -> SlidingWindowRateLimiter:
        if self._limiter is None:
            self._limiter = SlidingWindowRateLimiter(redis)
        return self._limiter

    def _get_merchant_limiter(self, redis) -> MerchantRateLimiter:
        if self._merchant_limiter is None:
            self._merchant_limiter = MerchantRateLimiter(redis, fail_open=False)
        return self._merchant_limiter

    async def dispatch(self, request: Request, call_next: RequestResponseEndpoint) -> Response:
        if request.url.path in EXEMPT_PATHS:
            return await call_next(request)

        peer_ip = self._get_peer_ip(request)
        client_ip = self._get_client_ip(request)
        if hasattr(request, "state"):
            request.state.client_ip = client_ip

        host = request.headers.get("host", "")
        is_onion_host = host.split(":", 1)[0].strip().rstrip(".").lower().endswith(".onion")
        # Exempt direct loopback only when neither forwarded client IP nor .onion host indicates proxied traffic
        if peer_ip in EXEMPT_IPS and client_ip in EXEMPT_IPS and not is_onion_host:
            return await call_next(request)

        redis = getattr(request.app.state, "redis", None) or self._redis
        if redis is None:
            return await call_next(request)

        # Block IPs exceeding short-window authentication failures before bcrypt work
        auth_header = request.headers.get("authorization", "")
        if auth_header.startswith(("Bearer gb_", "Bearer gbs_")):
            try:
                fail_count = await redis.get(f"{AUTH_FAIL_KEY_PREFIX}{client_ip}")
                if fail_count is not None and int(fail_count) >= AUTH_FAIL_LIMIT:
                    return JSONResponse(
                        status_code=429,
                        content={
                            "error": "rate_limit_exceeded",
                            "message": "Too many failed authentication attempts. Retry after 60 seconds.",
                            "retry_after": 60,
                        },
                        headers={"Retry-After": "60"},
                    )
            except Exception as exc:
                logger.warning("Auth failure counter check error (%s): %s", type(exc).__name__, exc)

        # Layer 1: IP-based rate limit (enforced BEFORE token-tier upgrade)
        limiter = self._get_limiter(redis)
        ip_identifier, ip_tier = self._resolve_ip_context(request, client_ip)
        ip_result = await limiter.check(ip_identifier, ip_tier)

        if not ip_result.allowed:
            return JSONResponse(
                status_code=429,
                content={
                    "error": "rate_limit_exceeded",
                    "message": f"Too many requests. Retry after {int(ip_result.retry_after or 60)} seconds.",
                    "retry_after": int(ip_result.retry_after or 60),
                },
                headers=ip_result.headers(),
            )

        # Layer 2: Token-based rate limit
        response_headers = ip_result.headers()
        if auth_header.startswith(("Bearer gb_", "Bearer gbs_")):
            api_key = auth_header[7:]
            merchant_identifier = get_identifier_for_key(api_key)
            merchant_limiter = self._get_merchant_limiter(redis)
            m_tier = "write" if request.method in WRITE_METHODS else "read"
            m_result = await merchant_limiter.check(merchant_identifier, m_tier)

            if not m_result.allowed:
                return JSONResponse(
                    status_code=429,
                    content={
                        "error": "merchant_rate_limit_exceeded",
                        "message": (
                            f"Merchant rate limit exceeded. Retry after {int(m_result.retry_after or 60)} seconds."
                        ),
                        "retry_after": int(m_result.retry_after or 60),
                    },
                    headers=m_result.headers(),
                )

            response = await call_next(request)
            for h, v in m_result.headers().items():
                response.headers[h] = v
            # Add IP headers too
            for header, value in ip_result.headers().items():
                if header not in response.headers:
                    response.headers[header] = value
            return response

        # Non-authenticated: just IP limit
        response = await call_next(request)
        for header, value in response_headers.items():
            response.headers[header] = value
        return response

    def _resolve_ip_context(self, request: Request, client_ip: str) -> tuple[str, RateTier]:
        """Determine Layer-1 IP bucket and tier before token-prefix upgrades."""
        path = request.url.path

        if PUBLIC_API_PATTERN.match(path):
            return f"pub:{client_ip}", RateTier.PUBLIC_API

        auth_header = request.headers.get("authorization", "")
        if auth_header.startswith(("Bearer gb_", "Bearer gbs_")):
            return f"ip_auth:{client_ip}", RateTier.GROWTH

        host = request.headers.get("host", "")
        if detect_tor_request(client_ip, host=host, tor_networks=settings.tor_bridge_networks):
            return "tor_shared", RateTier.TOR_UNAUTHENTICATED

        return f"ip:{client_ip}", RateTier.UNAUTHENTICATED

    def _get_peer_ip(self, request: Request) -> str:
        return request.client.host if request.client else "unknown"

    def _get_client_ip(self, request: Request) -> str:
        """Extract rightmost untrusted client IP when peer is a trusted reverse proxy."""
        peer_ip = self._get_peer_ip(request)
        trusted = TRUSTED_PROXIES | settings.trusted_proxy_set
        forwarded = request.headers.get("x-forwarded-for")
        if forwarded and peer_ip in trusted:
            hops = [part.strip() for part in forwarded.split(",") if part.strip()]
            for hop in reversed(hops):
                try:
                    ip_address(hop)
                except ValueError:
                    return peer_ip
                if hop not in trusted:
                    return hop
            if hops:
                return hops[0]
        return peer_ip
