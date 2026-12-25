from importlib.metadata import PackageNotFoundError
from importlib.metadata import version as package_version
from ipaddress import ip_network
from pathlib import Path

from pydantic import Field, model_validator
from pydantic_settings import BaseSettings


def _default_app_version() -> str:
    """Resolve app version from installed package metadata, repo VERSION file, or dev fallback."""
    try:
        return package_version("ghostbill-backend")
    except PackageNotFoundError:
        version_file = Path(__file__).resolve().parents[2] / "VERSION"
        if version_file.is_file():
            text = version_file.read_text(encoding="utf-8").strip()
            if text:
                return text
        return "0.0.0-dev"


class Settings(BaseSettings):
    # App
    app_name: str = "GhostBill"
    app_version: str = Field(default_factory=_default_app_version)
    app_env: str = "production"
    debug: bool = False
    secret_key: str = ""
    api_prefix: str = "/v1"
    internal_secret: str = ""

    # Admin (operator of this GhostBill instance)
    admin_merchant_id: str = ""  # Set in .env to enable operator admin panel

    # PostgreSQL
    postgres_user: str = "ghostbill"
    postgres_password: str = ""
    postgres_host: str = "ghostbill_postgres"
    postgres_port: int = 5432
    postgres_db: str = "ghostbill"
    database_echo: bool = False

    # Redis
    redis_host: str = "ghostbill_redis"
    redis_port: int = 6379
    redis_password: str = ""
    redis_url: str = ""

    # monerod RPC
    monerod_rpc_host: str = "127.0.0.1"
    monerod_rpc_port: int = 31208
    monerod_rpc_user: str = ""
    monerod_rpc_pass: str = ""

    # wallet-rpc
    wallet_rpc_host: str = "127.0.0.1"
    wallet_rpc_port: int = 18083
    wallet_rpc_user: str = "ghostbill"
    wallet_rpc_pass: str = ""
    wallet_password: str = ""

    # Encryption
    master_encryption_key: str = ""

    # Webhooks
    webhook_signing_key: str = ""

    # Tor
    tor_proxy: str = "socks5h://127.0.0.1:9050"
    use_tor_proxy: bool = True
    tor_only: bool = False

    # Onion addresses (set after Tor generates them)
    onion_api: str = ""
    onion_dashboard: str = ""

    # Network & retention policy
    trusted_proxies: str = "127.0.0.1,::1"
    tor_bridge_cidrs: str = ""
    invoice_retention_hours: int = Field(default=720, ge=1)

    @model_validator(mode="after")
    def validate_production_secrets(self) -> "Settings":
        if self.app_env.lower() == "production" and (not self.secret_key or not self.master_encryption_key):
            raise RuntimeError("Production requires SECRET_KEY and MASTER_ENCRYPTION_KEY.")
        return self

    @property
    def database_url(self) -> str:
        return (
            f"postgresql+asyncpg://{self.postgres_user}:{self.postgres_password}"
            f"@{self.postgres_host}:{self.postgres_port}/{self.postgres_db}"
        )

    @property
    def trusted_proxy_set(self) -> frozenset[str]:
        return frozenset(part.strip() for part in self.trusted_proxies.split(",") if part.strip())

    @property
    def tor_bridge_networks(self) -> tuple:
        nets = []
        for raw in self.tor_bridge_cidrs.split(","):
            item = raw.strip()
            if item:
                nets.append(ip_network(item, strict=False))
        return tuple(nets)

    @property
    def redis_dsn(self) -> str:
        if self.redis_url:
            return self.redis_url
        if self.redis_password:
            return f"redis://:{self.redis_password}@{self.redis_host}:{self.redis_port}/0"
        return f"redis://{self.redis_host}:{self.redis_port}/0"

    model_config = {"env_file": ".env", "case_sensitive": False}


settings = Settings()
