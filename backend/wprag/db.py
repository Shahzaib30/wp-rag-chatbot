from collections.abc import AsyncIterator
from contextlib import asynccontextmanager
from functools import lru_cache
from uuid import UUID

from sqlalchemy import text
from sqlalchemy.ext.asyncio import AsyncEngine, AsyncSession, create_async_engine

from wprag.config import get_settings


@lru_cache
def _engine() -> AsyncEngine:
    return create_async_engine(get_settings().database_url, pool_pre_ping=True)


async def dispose_engine() -> None:
    if _engine.cache_info().currsize:
        await _engine().dispose()
        _engine.cache_clear()


@asynccontextmanager
async def system_session() -> AsyncIterator[AsyncSession]:
    """A transaction with no site set: only sites, api_keys and claim_ingest_job() are usable."""
    async with AsyncSession(_engine(), expire_on_commit=False) as session, session.begin():
        yield session


@asynccontextmanager
async def tenant_session(site_id: UUID) -> AsyncIterator[AsyncSession]:
    """A transaction limited to one site's rows by row-level security."""
    async with system_session() as session:
        # Local to the transaction, so a pooled connection never carries it to the next user.
        await session.execute(
            text("SELECT set_config('app.site_id', :id, true)"), {"id": str(site_id)}
        )
        yield session
