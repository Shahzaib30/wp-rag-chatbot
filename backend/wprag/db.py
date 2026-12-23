from collections.abc import AsyncIterator
from contextlib import asynccontextmanager
from functools import lru_cache
from uuid import UUID

from sqlalchemy import text
from sqlalchemy.ext.asyncio import AsyncEngine, AsyncSession, create_async_engine
from sqlalchemy.pool import NullPool

from wprag.config import get_settings

# Names the lock that the running API process holds. Any number will do, if it never changes.
_API_PROCESS_LOCK = 0x7770726167  # "wprag"


def _new_engine(**options) -> AsyncEngine:
    # An error would otherwise print a statement's parameters, such as what a visitor typed.
    return create_async_engine(get_settings().database_url, hide_parameters=True, **options)


@lru_cache
def _engine() -> AsyncEngine:
    return _new_engine(pool_pre_ping=True)


@asynccontextmanager
async def only_api_process() -> AsyncIterator[None]:
    """Refuses to go on while another API process uses this database.

    PostgreSQL holds the lock for as long as the connection is open, so it also ends with a
    process that is killed.
    """
    # NullPool closes the connection rather than keeping it, and autocommit leaves no transaction
    # open meanwhile.
    engine = _new_engine(poolclass=NullPool, isolation_level="AUTOCOMMIT")
    async with engine.connect() as connection:
        if not await connection.scalar(
            text("SELECT pg_try_advisory_lock(:key)"), {"key": _API_PROCESS_LOCK}
        ):
            raise RuntimeError(
                "Another API process is running on this database, and there must be exactly one"
            )
        yield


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
