import asyncio
import json
import os
import time
from datetime import UTC, datetime, timedelta
from pathlib import Path
from uuid import UUID, uuid4

import pytest
from alembic import command
from alembic.config import Config
from cryptography.fernet import Fernet
from httpx import ASGITransport, AsyncClient
from sqlalchemy import func, text
from sqlalchemy.ext.asyncio import create_async_engine

from wprag.api.admin import issue_key
from wprag.api.app import create_app
from wprag.config import Settings, get_settings
from wprag.db import dispose_engine, system_session, tenant_session
from wprag.ingest.worker import run_one_job
from wprag.llm.provider import FakeChatModel
from wprag.ml.embedder import FakeEmbedder
from wprag.ml.reranker import FakeReranker
from wprag.models import (
    EMBEDDING_DIMENSIONS,
    Base,
    Chunk,
    Conversation,
    Document,
    Message,
    Site,
)
from wprag.security.keys import derive_pass_key, parse_api_key
from wprag.security.passes import PassClaims, sign_pass

BACKEND = Path(__file__).resolve().parents[1]
SOURCE = {"n": 1, "title": "Shipping", "url": "https://shop.test/shipping"}
DB_AT = "127.0.0.1:54329/wprag_test"

# Assigned, not defaulted: the tests drop the schema, so they must never follow the caller's
# environment to another database.
os.environ.update(
    WPRAG_DATABASE_URL=f"postgresql+asyncpg://wprag_app:wprag_app_local@{DB_AT}",
    WPRAG_OWNER_DATABASE_URL=f"postgresql+asyncpg://wprag_owner:wprag_owner_local@{DB_AT}",
    WPRAG_APP_DB_PASSWORD="wprag_app_local",
    WPRAG_MASTER_KEY=Fernet.generate_key().decode(),
    WPRAG_OPERATOR_TOKEN="test-operator-token-0123456789abcdef",
    DEEPSEEK_API_KEY="not-a-real-key",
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
    """Stands in for the chat model until it exists."""

    loaded = True


def auth(key: str) -> dict[str, str]:
    return {"Authorization": f"Bearer {key}"}


def doc(i, **overrides) -> dict:
    """A document as the plugin sends it."""
    return {
        "id": str(i),
        "action": "upsert",
        "title": f"T{i}",
        "url": f"https://shop.test/p{i}",
        "type": "page",
        "language": "en",
        "modified": "2026-12-01T10:00:00Z",
        "html": "<p>hi</p>",
        **overrides,
    }


@pytest.fixture
def fake_embedder() -> FakeEmbedder:
    return FakeEmbedder()


@pytest.fixture
def fake_reranker() -> FakeReranker:
    return FakeReranker()


class FailingEmbedder(FakeEmbedder):
    async def embed_passages(self, texts):
        # A real error can quote the text it choked on.
        raise RuntimeError(f"cannot embed {texts}")


@pytest.fixture
def failing_embedder() -> FakeEmbedder:
    return FailingEmbedder()


@pytest.fixture
def drain_jobs(fake_embedder):
    """Runs the worker until no job is due, with another embedder if one is given."""

    async def _drain_jobs(embedder=fake_embedder) -> None:
        while await run_one_job(embedder):
            pass

    return _drain_jobs


@pytest.fixture
def app(settings, clean_db, fake_embedder, fake_reranker):
    return create_app(settings, fake_embedder, fake_reranker, LoadedService())


@pytest.fixture
async def client(app):
    async with AsyncClient(transport=ASGITransport(app=app), base_url="http://test") as client:
        yield client


@pytest.fixture
async def site_with_key(make_site) -> tuple[Site, str]:
    site = await make_site(allowed_origins=["https://shop.test"])
    return site, await issue_key(site.id)


@pytest.fixture
async def other_site_with_key(make_site) -> tuple[Site, str]:
    site = await make_site(name="Other site", allowed_origins=["https://other.test"])
    return site, await issue_key(site.id)


SHIPPING = (
    "<h2>Shipping and delivery</h2><p>Orders to the EU arrive in 3-5 working days. "
    "Delivery is free above 50 euros.</p>"
)

SHOP_PAGES = {
    "shipping": ("Shipping and delivery", SHIPPING),
    "returns": (
        "Returns",
        "<p>You can return unworn items within 30 days. Write the code RMA-7731 on the parcel.</p>",
    ),
    "sizing": ("Sizing", "<p>Our shirts run small, so choose one size up.</p>"),
    "hours": ("Opening hours", "<p>The store is open Monday to Friday from 9 to 17.</p>"),
    "contact": ("Contact", "<p>Email hello at shop dot test or visit us in Lahore.</p>"),
    "payment": ("Payment", "<p>We accept cards and bank transfer. No cash on delivery.</p>"),
}


@pytest.fixture
def index_pages(client, drain_jobs):
    """Queues pages of {slug: (title, html)} under a site's origin and has the worker index them."""

    async def _index_pages(site: Site, pages: dict[str, tuple[str, str]]) -> None:
        documents = [
            doc(slug, title=title, url=f"{site.allowed_origins[0]}/{slug}", html=html)
            for slug, (title, html) in pages.items()
        ]
        r = await client.post(
            "/v1/ingest", headers=auth(await issue_key(site.id)), json={"documents": documents}
        )
        assert r.status_code == 202 and not r.json()["rejected"]
        await drain_jobs()

    return _index_pages


@pytest.fixture
async def indexed_site(make_site, index_pages) -> Site:
    site = await make_site(allowed_origins=["https://shop.test"])
    await index_pages(site, SHOP_PAGES)
    return site


@pytest.fixture
async def two_indexed_sites(make_site, index_pages) -> tuple[Site, Site]:
    sites = []
    for name in ("a", "b"):
        site = await make_site(name=f"Site {name}", allowed_origins=[f"https://{name}.test"])
        await index_pages(site, {"shipping": SHOP_PAGES["shipping"]})
        sites.append(site)
    return tuple(sites)


@pytest.fixture
def indexed_document(clean_db):
    """Inserts a document and its chunk directly, as the worker would leave them."""

    async def _indexed_document(site: Site, external_id: str, html: str = "<p>hi</p>") -> Document:
        document = Document(
            site_id=site.id,
            external_id=external_id,
            title=f"T{external_id}",
            url=f"{site.allowed_origins[0]}/p{external_id}",
            status="indexed",
            indexed_at=func.now(),
        )
        async with tenant_session(site.id) as s:
            s.add(document)
            await s.flush()
            await s.refresh(document)  # indexed_at was computed by the database
            s.add(
                Chunk(
                    site_id=site.id,
                    document_id=document.id,
                    ordinal=0,
                    text=html,
                    # Equal components that make a unit vector.
                    embedding=[EMBEDDING_DIMENSIONS**-0.5] * EMBEDDING_DIMENSIONS,
                    embedding_model="fake",
                )
            )
        return document

    return _indexed_document


@pytest.fixture
async def indexed_site_with_key(indexed_site) -> tuple[Site, str]:
    return indexed_site, await issue_key(indexed_site.id)


@pytest.fixture
def fake_model() -> FakeChatModel:
    """Answers from the shipping page. Tests may replace its script and delay."""
    return FakeChatModel(["Orders to the EU ", "arrive in 3-5 days [1]."])


@pytest.fixture
def chat_client(app, client, fake_model) -> AsyncClient:
    app.state.chat_model = fake_model
    return client


@pytest.fixture
def make_pass():
    """Signs a pass as WordPress does, for a new visitor and conversation unless given."""

    def _make_pass(site: Site, key: str, **claim_overrides) -> str:
        kid, secret = parse_api_key(key)
        now = int(time.time())
        claims = {"kid": kid, "jti": uuid4(), "vid": uuid4(), "cid": uuid4()}
        claims |= {"iat": now, "exp": now + 60, **claim_overrides}
        return sign_pass(PassClaims(**claims), derive_pass_key(secret))

    return _make_pass


def read_events(response) -> list[tuple[str, dict]]:
    """The events of a finished stream, without heartbeats."""
    events = []
    for block in response.text.split("\n\n"):
        if block.startswith("event: "):
            name, data = block.split("\n")
            events.append((name.removeprefix("event: "), json.loads(data.removeprefix("data: "))))
    return events


@pytest.fixture
def operator_headers(settings) -> dict[str, str]:
    return auth(settings.operator_token)


@pytest.fixture
def two_sites_with_keys(site_with_key, other_site_with_key):
    return site_with_key, other_site_with_key


@pytest.fixture
def conversation_on(clean_db):
    """Inserts a conversation of alternating user and assistant messages, one second apart.

    Returns its external id, the one WordPress knows. A later `at` makes a newer conversation.
    """

    async def _conversation_on(site: Site, messages: int = 2, at: datetime | None = None) -> UUID:
        at = at or datetime.now(UTC) - timedelta(minutes=1)
        times = [at + timedelta(seconds=i) for i in range(messages)]
        conversation = Conversation(
            site_id=site.id,
            external_id=uuid4(),
            visitor_id=uuid4(),
            created_at=at,
            last_message_at=times[-1] if times else at,
        )
        async with tenant_session(site.id) as s:
            s.add(conversation)
            await s.flush()
            for i, created_at in enumerate(times):
                reply = i % 2 == 1
                s.add(
                    Message(
                        site_id=site.id,
                        conversation_id=conversation.id,
                        role="assistant" if reply else "user",
                        content=f"{'answer' if reply else 'question'} {i // 2}",
                        sources=[SOURCE] if reply else [],
                        created_at=created_at,
                    )
                )
        return conversation.external_id

    return _conversation_on
