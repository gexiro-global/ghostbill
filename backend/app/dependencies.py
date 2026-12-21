"""FastAPI dependencies."""

import asyncio

from redis.asyncio import Redis

from app.config import settings
from app.db.session import get_db as _get_db

get_db = _get_db

__all__ = ["close_redis", "get_db", "get_redis"]

_redis_client: Redis | None = None
_redis_loop: asyncio.AbstractEventLoop | None = None


async def get_redis() -> Redis:
    global _redis_client, _redis_loop
    loop = asyncio.get_running_loop()
    if _redis_client is None or _redis_loop is not loop:
        _redis_client = Redis.from_url(
            settings.redis_dsn,
            decode_responses=True,
        )
        _redis_loop = loop
    return _redis_client


async def close_redis() -> None:
    global _redis_client, _redis_loop
    if _redis_client is not None:
        await _redis_client.close()
        _redis_client = None
        _redis_loop = None
