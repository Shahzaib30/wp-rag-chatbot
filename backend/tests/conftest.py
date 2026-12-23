import asyncio
import os
from pathlib import Path

import pytest
from alembic import command
from alembic.config import Config
from cryptography.fernet import Fernet
from httpx import ASGITransport, AsyncClient
from sqlalchemy import text
from sqlalchemy.ext.asyncio import create_async_engine

from wprag.api.admin import issue_key
from wprag.api.app import create_app
from wprag.config import Settings, get_settings
from wprag.db import dispose_engine, system_session
from wprag.models import Base, Site

BACKEND = Path(__file__).resolve().parents[1]
DB_AT = "127.0.0.1:54329/wprag_test"

# Assigned, not defaulted: the tests drop the schema, so they must never follow the caller's
# environment to another database.
os.environ.update(
    WPRAG_DATABASE_URL=f"postgresql+asyncpg://wprag_app:wprag_app_local@{DB_AT}",
    WPRAG_OWNER_DATABASE_URL=f"postgresql+asyncpg://wprag_owner:wprag_owner_local@{DB_AT}",
    WPRAG_APP_DB_PASSWORD="wprag_app_local",
    WPRAG_MASTER_KEY=Fernet.generate_key().decode(),
    WPRAG_OPERATOR_TOKEN="test-operator-token",
    DEEPSEEK_API_KEY="",
)


async def _run_as_owner(*statements: str) -> None:
    engine = create_async_engine(get_settings().owner_database_url)
    async with engine.begin() as conn:
        for statement in statements:
            await conn.execute(text(statement))
    await engine.dispose()


@pytest.fixture(scope="session")
def settings() -> Settings:
    get_settings.cache_clear()
    return get_settings()


@pytest.fixture(scope="session")
def migrated_db(settings):
    asyncio.run(_run_as_owner("DROP SCHEMA public CASCADE", "CREATE SCHEMA public"))
    command.upgrade(Config(BACKEND / "alembic.ini"), "head")


@pytest.fixture(scope="session")
async def _app_engine(migrated_db):
    yield
    await dispose_engine()


@pytest.fixture
async def clean_db(_app_engine):
    tables = ", ".join(table.name for table in Base.metadata.sorted_tables)
    await _run_as_owner(f"TRUNCATE {tables} RESTART IDENTITY CASCADE")


@pytest.fixture
def make_site(clean_db):
    async def _make_site(**overrides) -> Site:
        site = Site(**{"name": "Test site", "allowed_origins": ["https://a.test"], **overrides})
        async with system_session() as s:
            s.add(site)
        return site

    return _make_site


class LoadedService:
    """Stands in for the embedder, reranker and chat model until they exist."""

    loaded = True


def auth(key: str) -> dict[str, str]:
    return {"Authorization": f"Bearer {key}"}


@pytest.fixture
def app(settings, clean_db):
    return create_app(settings, LoadedService(), LoadedService(), LoadedService())


@pytest.fixture
async def client(app):
    async with AsyncClient(transport=ASGITransport(app=app), base_url="http://test") as client:
        yield client


@pytest.fixture
async def site_with_key(make_site) -> tuple[Site, str]:
    site = await make_site(allowed_origins=["https://shop.test"])
    return site, await issue_key(site.id)


@pytest.fixture
def operator_headers(settings) -> dict[str, str]:
    return auth(settings.operator_token)
