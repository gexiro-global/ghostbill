"""Payment detection engine helpers: Redis checkpoint, health metrics, task lease, DB loaders."""

import logging
import secrets
from typing import Any

import redis.asyncio as aioredis
from sqlalchemy import select
from sqlalchemy.ext.asyncio import AsyncSession
from sqlalchemy.orm import selectinload

from app.db.models import Invoice, Merchant
from app.dependencies import get_redis

logger = logging.getLogger(__name__)

SCAN_INTERVAL: int = 30
DEEP_SCAN_INTERVAL: int = 3600
DEEP_SCAN_BLOCKS: int = 100
REORG_BUFFER: int = 10

REDIS_HEIGHT_KEY: str = "ghostbill:detection:last_scanned_height"
REDIS_LAST_SWEEP_KEY: str = "ghostbill:detection:last_sweep_at"
REDIS_BLOCKS_BEHIND_KEY: str = "ghostbill:detection:blocks_behind"
LEASE_KEY_PREFIX: str = "ghostbill:lease:"

_RELEASE_LEASE_LUA = "if redis.call('GET', KEYS[1]) == ARGV[1] then return redis.call('DEL', KEYS[1]) end return 0"


async def _get_redis() -> aioredis.Redis:
    """Return the shared Redis client for the running event loop."""
    return await get_redis()


async def get_last_scanned_height() -> int:
    """Read last scanned height from Redis."""
    try:
        r = await _get_redis()
        val = await r.get(REDIS_HEIGHT_KEY)
        return int(val) if val else 0
    except Exception:
        logger.warning("Failed to read last_scanned_height from Redis, starting from 0")
        return 0


async def save_last_scanned_height(height: int) -> None:
    """Save last scanned height to Redis."""
    try:
        r = await _get_redis()
        await r.set(REDIS_HEIGHT_KEY, str(height))
    except Exception:
        logger.warning("Failed to save last_scanned_height to Redis")


async def save_health_metrics(current_height: int, last_scanned: int) -> None:
    """Save detection health metrics to Redis."""
    from datetime import datetime, timezone

    try:
        r = await _get_redis()
        now_iso = datetime.now(timezone.utc).isoformat()
        blocks_behind = max(0, current_height - last_scanned)
        await r.set(REDIS_LAST_SWEEP_KEY, now_iso)
        await r.set(REDIS_BLOCKS_BEHIND_KEY, str(blocks_behind))
    except Exception:
        logger.warning("Failed to save detection health metrics")


async def acquire_task_lease(task_name: str, ttl_seconds: int, redis_client: Any | None = None) -> str | None:
    """Acquire a tokenized Redis lease for one background task iteration.

    Uses SET NX EX with a random ownership token so only the owner can
    release the lease in its finally block before the next interval.
    """
    r = redis_client or await _get_redis()
    token = secrets.token_hex(16)
    try:
        acquired = await r.set(f"{LEASE_KEY_PREFIX}{task_name}", token, ex=ttl_seconds, nx=True)
        return token if acquired else None
    except Exception:
        logger.warning("Failed to acquire Redis lease for %s", task_name)
        return None


async def release_task_lease(task_name: str, token: str | None, redis_client: Any | None = None) -> bool:
    """Release a Redis task lease only if the stored value matches token."""
    if not token:
        return False
    r = redis_client or await _get_redis()
    key = f"{LEASE_KEY_PREFIX}{task_name}"
    try:
        if callable(getattr(r, "eval", None)):
            deleted = await r.eval(_RELEASE_LEASE_LUA, 1, key, token)
            return bool(deleted)
        if await r.get(key) == token:
            await r.delete(key)
            return True
        return False
    except Exception:
        logger.warning("Failed to release Redis lease for %s", task_name)
        return False


async def get_health_metrics() -> dict:
    """Read detection health metrics and sweep age from Redis (for /health and /ready)."""
    from datetime import datetime, timezone

    try:
        r = await _get_redis()
        height = await r.get(REDIS_HEIGHT_KEY)
        last_sweep = await r.get(REDIS_LAST_SWEEP_KEY)
        blocks_behind = await r.get(REDIS_BLOCKS_BEHIND_KEY)
        sweep_age_seconds: int | None = None
        if last_sweep:
            try:
                parsed = datetime.fromisoformat(str(last_sweep))
                if parsed.tzinfo is None:
                    parsed = parsed.replace(tzinfo=timezone.utc)
                sweep_age_seconds = max(0, int((datetime.now(timezone.utc) - parsed).total_seconds()))
            except ValueError:
                sweep_age_seconds = None
        return {
            "redis_ok": True,
            "last_scanned_height": int(height) if height else None,
            "last_sweep_at": last_sweep,
            "sweep_age_seconds": sweep_age_seconds,
            "blocks_behind": int(blocks_behind) if blocks_behind else None,
        }
    except Exception as exc:
        logger.warning("Failed to read detection health metrics (%s): %s", type(exc).__name__, exc)
        return {
            "redis_ok": False,
            "last_scanned_height": None,
            "last_sweep_at": None,
            "sweep_age_seconds": None,
            "blocks_behind": None,
        }


async def load_merchant(db: AsyncSession, merchant_id) -> Merchant | None:
    """Load merchant by ID."""
    stmt = select(Merchant).where(Merchant.id == merchant_id)
    result = await db.execute(stmt)
    return result.scalar_one_or_none()


async def load_invoice_with_payments(db: AsyncSession, invoice_id) -> Invoice | None:
    """Load invoice with payments eagerly loaded."""
    stmt = select(Invoice).where(Invoice.id == invoice_id).options(selectinload(Invoice.payments))
    result = await db.execute(stmt)
    return result.scalar_one_or_none()
