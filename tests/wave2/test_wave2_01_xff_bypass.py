import types

from app.middleware.rate_limiter import EXEMPT_IPS, RateLimiterMiddleware


def _request(peer: str, xff: str | None = None):
    headers = {"x-forwarded-for": xff} if xff else {}
    return types.SimpleNamespace(headers=headers, client=types.SimpleNamespace(host=peer))


def test_spoofed_xff_from_untrusted_peer_is_not_exempt():
    middleware = RateLimiterMiddleware(app=None)
    client_ip = middleware._get_client_ip(_request("203.0.113.9", "127.0.0.1"))
    assert client_ip == "203.0.113.9"
    assert client_ip not in EXEMPT_IPS


def test_xff_from_trusted_proxy_is_used():
    middleware = RateLimiterMiddleware(app=None)
    assert middleware._get_client_ip(_request("127.0.0.1", "198.51.100.7")) == "198.51.100.7"


def test_docker_bridge_gateway_is_not_exempt_and_cannot_spoof_xff():
    middleware = RateLimiterMiddleware(app=None)
    for bridge_ip in ("172.17.0.1", "172.23.0.1"):
        assert bridge_ip not in EXEMPT_IPS
        assert middleware._get_client_ip(_request(bridge_ip, "127.0.0.1")) == bridge_ip
