import uuid
from datetime import UTC, date, datetime

import pytest
from sqlalchemy import delete, func, select, text, update
from sqlalchemy.exc import DBAPIError

from wprag.db import system_session, tenant_session
from wprag.models import (
    Chunk,
    Conversation,
    Document,
    IngestJob,
    Message,
    UsageDaily,
    UsedPass,
)

TENANT_MODELS = [Document, Chunk, IngestJob, Conversation, Message, UsageDaily, UsedPass]
TENANT_TABLES = [model.__tablename__ for model in TENANT_MODELS]


def document(site_id, external_id="1"):
    return Document(
        site_id=site_id, external_id=external_id, title="A", url=f"https://a.test/{external_id}"
    )


def conversation(site_id):
    return Conversation(site_id=site_id, external_id=uuid.uuid4(), visitor_id=uuid.uuid4())


def chunk(site_id, document_id):
    return Chunk(
        site_id=site_id,
        document_id=document_id,
        ordinal=0,
        text="hello",
        embedding=[0.0] * 1024,
        embedding_model="test",
    )


def message(site_id, conversation_id):
    return Message(site_id=site_id, conversation_id=conversation_id, role="user", content="hi")


async def add_parent(model, site_id):
    """Commits the row a chunk or message hangs from, and returns its id."""
    factory = {Chunk: document, Message: conversation}.get(model)
    if factory is None:
        return None
    parent = factory(site_id)
    async with tenant_session(site_id) as s:
        s.add(parent)
    return parent.id


def row(model, site_id, parent_id=None):
    match model.__tablename__:
        case "documents":
            return document(site_id)
        case "chunks":
            return chunk(site_id, parent_id)
        case "ingest_jobs":
            return IngestJob(site_id=site_id, external_id="1", action="upsert", payload={})
        case "conversations":
            return conversation(site_id)
        case "messages":
            return message(site_id, parent_id)
        case "usage_daily":
            return UsageDaily(site_id=site_id, day=date(2026, 1, 1))
        case "used_passes":
            return UsedPass(site_id=site_id, jti=uuid.uuid4(), expires_at=datetime.now(UTC))


async def add_row(model, site_id):
    parent_id = await add_parent(model, site_id)
    async with tenant_session(site_id) as s:
        s.add(row(model, site_id, parent_id))


async def count(session, model):
    return await session.scalar(select(func.count()).select_from(model))


@pytest.mark.parametrize("model", TENANT_MODELS, ids=TENANT_TABLES)
async def test_tenant_sees_only_its_rows(make_site, model):
    a, b = await make_site(), await make_site()
    await add_row(model, a.id)
    async with tenant_session(a.id) as s:
        assert await count(s, model) == 1
    async with tenant_session(b.id) as s:
        assert (await s.scalars(select(model))).all() == []


@pytest.mark.parametrize("model", TENANT_MODELS, ids=TENANT_TABLES)
async def test_no_site_set_sees_nothing(make_site, model):
    a = await make_site()
    await add_row(model, a.id)
    async with system_session() as s:
        assert (await s.scalars(select(model))).all() == []


@pytest.mark.parametrize("model", TENANT_MODELS, ids=TENANT_TABLES)
async def test_cannot_write_into_another_site(make_site, model):
    a, b = await make_site(), await make_site()
    parent_id = await add_parent(model, b.id)
    with pytest.raises(DBAPIError, match="row-level security"):
        async with tenant_session(a.id) as s:
            s.add(row(model, b.id, parent_id))


async def test_cannot_change_or_delete_another_sites_rows(make_site):
    a, b = await make_site(), await make_site()
    await add_row(Document, a.id)
    async with tenant_session(b.id) as s:
        assert (await s.execute(update(Document).values(title="stolen"))).rowcount == 0
        assert (await s.execute(delete(Document))).rowcount == 0
    async with tenant_session(a.id) as s:
        assert (await s.scalars(select(Document.title))).all() == ["A"]


@pytest.mark.parametrize("model", [Chunk, Message], ids=["chunks", "messages"])
async def test_child_row_cannot_hang_from_another_sites_parent(make_site, model):
    # Foreign key checks bypass row-level security, so the key itself has to include site_id.
    a, b = await make_site(), await make_site()
    parent_id = await add_parent(model, b.id)
    with pytest.raises(DBAPIError, match="foreign key"):
        async with tenant_session(a.id) as s:
            s.add(row(model, a.id, parent_id))


async def test_error_rolls_the_transaction_back(make_site):
    a = await make_site()
    with pytest.raises(RuntimeError):
        async with tenant_session(a.id) as s:
            s.add(document(a.id))
            await s.flush()
            raise RuntimeError("boom")
    async with tenant_session(a.id) as s:
        assert await count(s, Document) == 0


async def test_app_role_is_not_table_owner(clean_db):
    async with system_session() as s:
        owner = await s.scalar(text("select tableowner from pg_tables where tablename='chunks'"))
        assert owner != await s.scalar(text("select current_user"))


async def test_app_role_cannot_bypass_row_level_security(clean_db):
    async with system_session() as s:
        role = await s.execute(
            text(
                "select rolname, rolsuper, rolbypassrls from pg_roles where rolname = current_user"
            )
        )
        assert role.one() == ("wprag_app", False, False)
        secured = await s.scalars(
            text(
                "select relname from pg_class"
                " where relkind = 'r' and relrowsecurity and relforcerowsecurity"
            )
        )
        assert sorted(secured) == sorted(TENANT_TABLES)


async def claim():
    async with system_session() as s:
        return (await s.execute(text("select * from claim_ingest_job()"))).one_or_none()


async def test_claim_ingest_job_takes_the_oldest_due_job_once(make_site):
    a, b = await make_site(), await make_site()
    later = IngestJob(
        site_id=a.id,
        external_id="later",
        action="upsert",
        payload={},
        run_after=datetime(2999, 1, 1, tzinfo=UTC),
    )
    first = IngestJob(site_id=b.id, external_id="1", action="upsert", payload={})
    second = IngestJob(site_id=a.id, external_id="2", action="upsert", payload={})
    for job in (later, first, second):
        async with tenant_session(job.site_id) as s:
            s.add(job)

    assert tuple(await claim()) == (first.id, b.id)
    assert tuple(await claim()) == (second.id, a.id)
    assert await claim() is None

    async with tenant_session(b.id) as s:
        claimed = await s.get(IngestJob, first.id)
        assert (claimed.status, claimed.attempts) == ("running", 1)


async def test_claim_ingest_job_skips_a_job_another_worker_holds(make_site):
    a = await make_site()
    for external_id in ("1", "2"):
        async with tenant_session(a.id) as s:
            s.add(IngestJob(site_id=a.id, external_id=external_id, action="upsert", payload={}))
    async with system_session() as first_worker:
        held = (await first_worker.execute(text("select * from claim_ingest_job()"))).one()
        other = await claim()
    assert other is not None and other.id != held.id
