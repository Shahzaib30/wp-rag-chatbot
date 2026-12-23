import threading
from datetime import UTC, datetime, timedelta
from uuid import uuid4

import pytest
from conftest import auth, doc
from sqlalchemy import event, func, select, text, update
from sqlalchemy.exc import DBAPIError
from sqlalchemy.ext.asyncio import create_async_engine

from wprag import worker
from wprag.db import _engine, system_session, tenant_session
from wprag.ingest import worker as ingest_worker
from wprag.ingest.clean import CleanError
from wprag.ingest.worker import passage_text, run_one_job, ts_config
from wprag.models import Chunk, Conversation, Document, IngestJob, Message, UsedPass
from wprag.worker import purge_expired


async def ingest(client, key, *documents):
    r = await client.post("/v1/ingest", headers=auth(key), json={"documents": documents})
    assert r.status_code == 202 and not r.json()["rejected"]


async def finish(client, key, valid_ids):
    body = {"valid_ids": valid_ids}
    return await client.post("/v1/ingest/finish", headers=auth(key), json=body)


async def index_status(client, key):
    return (await client.get("/v1/index/status", headers=auth(key))).json()


async def rows(site, model, order_by):
    async with tenant_session(site.id) as s:
        query = select(model).where(model.site_id == site.id).order_by(order_by)
        return list(await s.scalars(query))


def documents(site):
    return rows(site, Document, Document.external_id)


def chunks(site):
    return rows(site, Chunk, Chunk.ordinal)


def jobs(site):
    return rows(site, IngestJob, IngestJob.id)


async def set_jobs(site, **values):
    async with tenant_session(site.id) as s:
        await s.execute(update(IngestJob).where(IngestJob.site_id == site.id).values(**values))


async def claim():
    async with system_session() as s:
        return (await s.execute(text("SELECT id FROM claim_ingest_job()"))).scalar_one_or_none()


def long_html(paragraphs=10):
    """A page of several chunks under one heading."""
    return "".join(f"<p>{f'word{i} ' * 300}.</p>" for i in range(paragraphs))


async def test_upsert_creates_document_and_chunks(client, site_with_key, drain_jobs):
    site, key = site_with_key
    html = "<h1>Shipping</h1><p>We ship to the EU.</p>"
    await ingest(client, key, doc(1, html=html))
    await drain_jobs()
    [d], [c] = await documents(site), await chunks(site)
    assert d.status == "indexed" and c.heading_path == "Shipping" and len(c.embedding) == 1024
    assert c.embedding_model == "fake" and c.tsv is not None
    assert (d.title, d.url, d.type, d.language) == ("T1", "https://shop.test/p1", "page", "en")
    assert d.modified_at == datetime(2026, 12, 1, 10, tzinfo=UTC)
    assert d.indexed_at is not None and d.error is None and c.document_id == d.id
    assert [j.status for j in await jobs(site)] == ["done"]
    # The title is searchable, though it is not part of the chunk's text.
    assert "'t1'" in c.tsv


async def test_embedded_text_holds_title_heading_and_chunk(
    client, site_with_key, drain_jobs, fake_embedder
):
    site, key = site_with_key
    await ingest(client, key, doc(1, html="<h2>Returns</h2><p>Within 30 days.</p>"))
    await drain_jobs()
    [c] = await chunks(site)
    expected = await fake_embedder.embed_query("T1\nReturns\nWithin 30 days.")
    assert list(c.embedding) == pytest.approx(expected)


@pytest.mark.parametrize(
    ("language", "site_language", "stem"),
    [("de-DE", "en", "'haus'"), (None, "de", "'haus'"), ("xx", "de", "'häuser'")],
)
async def test_text_search_follows_the_page_then_the_site_language(
    client, make_site, drain_jobs, language, site_language, stem
):
    from wprag.api.admin import issue_key

    site = await make_site(allowed_origins=["https://shop.test"], language=site_language)
    page = doc(1, html="<p>Häuser</p>", language=language)
    if language is None:
        del page["language"], page["type"], page["modified"]
    await ingest(client, await issue_key(site.id), page)
    await drain_jobs()
    [d], [c] = await documents(site), await chunks(site)
    assert stem in c.tsv
    assert d.language == (language or site_language)


async def test_unchanged_content_is_skipped(client, site_with_key, drain_jobs, fake_embedder):
    site, key = site_with_key
    await ingest(client, key, doc(1))
    await drain_jobs()
    calls, [before] = fake_embedder.calls, await chunks(site)
    await ingest(client, key, doc(1))
    await drain_jobs()
    assert fake_embedder.calls == calls
    assert [c.id for c in await chunks(site)] == [before.id]
    assert [j.status for j in await jobs(site)] == ["done", "done"]


@pytest.mark.parametrize("change", ["language", "model"])
async def test_same_content_is_reindexed_when_it_would_be_stored_differently(
    client, site_with_key, drain_jobs, fake_embedder, change
):
    site, key = site_with_key
    await ingest(client, key, doc(1))
    await drain_jobs()
    [before] = await chunks(site)
    if change == "model":
        fake_embedder.name = "another"
    await ingest(client, key, doc(1, language="de" if change == "language" else "en"))
    await drain_jobs()
    [after] = await chunks(site)
    assert after.id != before.id and after.embedding_model == fake_embedder.name


async def test_changed_content_replaces_chunks(client, site_with_key, drain_jobs):
    site, key = site_with_key
    await ingest(client, key, doc(1, html=long_html()))
    await drain_jobs()
    assert len(await chunks(site)) > 1
    await ingest(client, key, doc(1, html="<p>Short now.</p>"))
    await drain_jobs()
    assert [c.text for c in await chunks(site)] == ["Short now."]


@pytest.mark.parametrize("change", [{"title": "New title"}, {"url": "https://shop.test/new"}])
async def test_title_change_alone_reindexes(
    client, site_with_key, drain_jobs, fake_embedder, change
):
    site, key = site_with_key
    await ingest(client, key, doc(1))
    await drain_jobs()
    calls = fake_embedder.calls
    await ingest(client, key, doc(1, **change))
    await drain_jobs()
    [d] = await documents(site)
    assert fake_embedder.calls > calls
    assert (d.title, d.url) == (doc(1, **change)["title"], doc(1, **change)["url"])


async def test_two_saves_before_the_worker_runs(client, site_with_key, drain_jobs):
    site, key = site_with_key
    await ingest(client, key, doc(1, html="<p>version one</p>"))
    await ingest(client, key, doc(1, html="<p>version two</p>"))
    await drain_jobs()
    assert len(await documents(site)) == 1
    assert [c.text for c in await chunks(site)] == ["version two"]


async def test_delete_removes_document_and_chunks(client, site_with_key, drain_jobs):
    site, key = site_with_key
    await ingest(client, key, doc(1), doc(2))
    await drain_jobs()
    await ingest(client, key, {"id": "1", "action": "delete"})
    await drain_jobs()
    [kept] = await documents(site)
    assert kept.external_id == "2"
    assert [c.document_id for c in await chunks(site)] == [kept.id]


async def test_delete_of_unknown_document_succeeds(client, site_with_key, drain_jobs):
    site, key = site_with_key
    await ingest(client, key, {"id": "404", "action": "delete"})
    await drain_jobs()
    [job] = await jobs(site)
    assert (job.status, job.error) == ("done", None)


async def test_page_with_nothing_left_is_indexed_empty(
    client, site_with_key, drain_jobs, fake_embedder
):
    site, key = site_with_key
    await ingest(client, key, doc(1, html="<script>x</script>"))
    await drain_jobs()
    [d] = await documents(site)
    assert d.status == "indexed" and await chunks(site) == [] and fake_embedder.calls == 0


async def test_failure_retries_then_marks_failed(
    client, site_with_key, drain_jobs, failing_embedder, caplog
):
    site, key = site_with_key
    await ingest(client, key, doc(1, html="<p>secret words</p>"))
    for attempt, delay in ((1, timedelta(seconds=30)), (2, timedelta(minutes=5))):
        before = datetime.now(UTC)
        await drain_jobs(failing_embedder)
        [job] = await jobs(site)
        assert (job.status, job.attempts) == ("queued", attempt)
        assert delay - timedelta(seconds=5) < job.run_after - before < delay + timedelta(seconds=5)
        assert await documents(site) == []
        await set_jobs(site, run_after=func.now())

    await drain_jobs(failing_embedder)
    [job], [d] = await jobs(site), await documents(site)
    assert (job.status, job.attempts) == ("failed", 3)
    assert d.status == "failed" and d.error == job.error == "embedding failed (RuntimeError)"
    assert (d.title, d.content_hash, d.indexed_at) == ("T1", None, None)
    status = await index_status(client, key)
    assert status["failed"] == 1 and status["waiting"] == 0
    assert status["errors"] == [{"id": "1", "title": "T1", "error": d.error}]
    # The embedder's error quoted the page, which belongs in neither the row nor the log.
    assert "secret words" not in caplog.text and "RuntimeError" in caplog.text


async def test_page_that_cannot_be_cleaned_fails_off_the_event_loop(
    client, site_with_key, drain_jobs, fake_embedder, monkeypatch
):
    site, key = site_with_key
    threads = []

    def refuse(html):
        threads.append(threading.current_thread())
        raise CleanError("timed out")

    monkeypatch.setattr(ingest_worker, "clean_html", refuse)
    await ingest(client, key, doc("1"))
    for _ in range(3):
        await set_jobs(site, run_after=func.now())
        await drain_jobs()
    [job], [d] = await jobs(site), await documents(site)
    assert (job.status, job.attempts, d.status) == ("failed", 3, "failed")
    assert d.error == job.error == "cleaning failed (CleanError)"
    assert threading.main_thread() not in threads and len(threads) == 3
    assert fake_embedder.calls == 0


async def test_page_with_too_many_chunks_fails(client, site_with_key, drain_jobs, fake_embedder):
    site, key = site_with_key
    html = "".join(f"<h2>{i}</h2>x" for i in range(2001))
    await ingest(client, key, doc("1", html=html))
    for _ in range(3):
        await set_jobs(site, run_after=func.now())
        await drain_jobs()
    [job], [d] = await jobs(site), await documents(site)
    assert (job.status, d.status) == ("failed", "failed")
    assert d.error == job.error == "cleaning failed (too_many_chunks)"
    assert fake_embedder.calls == 0 and await chunks(site) == []


async def test_failed_reindex_keeps_old_chunks(
    client, site_with_key, drain_jobs, failing_embedder, fake_embedder
):
    site, key = site_with_key
    await ingest(client, key, doc(1, html="<p>version one</p>"))
    await drain_jobs()
    await ingest(client, key, doc(1, html="<p>version two</p>", title="Two"))
    for _ in range(3):
        await drain_jobs(failing_embedder)
        await set_jobs(site, run_after=func.now())
    [d] = await documents(site)
    assert (d.status, d.title) == ("failed", "T1")
    assert [c.text for c in await chunks(site)] == ["version one"]

    # Going back to what is indexed clears the failure without embedding again.
    calls = fake_embedder.calls
    await ingest(client, key, doc(1, html="<p>version one</p>"))
    await drain_jobs()
    [d] = await documents(site)
    assert (d.status, d.error) == ("indexed", None) and fake_embedder.calls == calls


async def test_a_newer_job_waits_for_an_older_one(client, site_with_key):
    site, key = site_with_key
    await ingest(client, key, doc(1, title="old"), doc(1, title="new"), doc(2))
    old, new, other = [j.id for j in await jobs(site)]
    assert await claim() == old
    assert await claim() == other  # the newer save of page 1 is left alone
    assert await claim() is None
    # Nor does it overtake a retry that is waiting out its delay.
    await set_jobs(site, status="queued", run_after=func.now() + timedelta(minutes=5))
    async with tenant_session(site.id) as s:
        await s.execute(update(IngestJob).where(IngestJob.id == new).values(run_after=func.now()))
    assert await claim() is None


async def test_a_delete_goes_before_the_upserts_of_other_pages(
    client, site_with_key, other_site_with_key
):
    # One site's bulk index must not keep another site's unpublished page answerable.
    (a, key), (b, other_key) = site_with_key, other_site_with_key
    for start in (0, 15):
        await ingest(client, key, *(doc(i) for i in range(start, start + 15)))
    await ingest(client, other_key, {"id": "1", "action": "delete"})
    [delete] = await jobs(b)
    assert await claim() == delete.id
    assert await claim() == (await jobs(a))[0].id


async def test_a_delete_waits_for_the_older_upsert_of_its_page(client, site_with_key):
    site, key = site_with_key
    await ingest(client, key, doc(1), doc(2), {"id": "2", "action": "delete"})
    first, upsert, delete = [j.id for j in await jobs(site)]
    # Overtaking it would leave the page indexed.
    assert [await claim(), await claim(), await claim()] == [first, upsert, None]
    await set_jobs(site, status="done")
    async with tenant_session(site.id) as s:
        await s.execute(update(IngestJob).where(IngestJob.id == delete).values(status="queued"))
    assert await claim() == delete


async def test_sites_with_the_same_page_id_do_not_touch_each_other(
    client, site_with_key, other_site_with_key, drain_jobs
):
    (a, key), (b, other_key) = site_with_key, other_site_with_key
    theirs = {"url": "https://other.test/p1", "title": "Theirs"}
    await ingest(client, key, doc(1, html="<p>ours</p>"))
    await ingest(client, other_key, doc(1, html="<p>theirs</p>", **theirs))
    await drain_jobs()

    async def indexed(site):
        titles = [d.title for d in await documents(site)]
        return titles, [c.text for c in await chunks(site)]

    assert await indexed(a) == (["T1"], ["ours"])
    assert await indexed(b) == (["Theirs"], ["theirs"])
    await ingest(client, key, doc(1, html="<p>ours, changed</p>"))
    await drain_jobs()
    assert await indexed(a) == (["T1"], ["ours, changed"])
    assert await indexed(b) == (["Theirs"], ["theirs"])
    await ingest(client, key, {"id": "1", "action": "delete"})
    await drain_jobs()
    assert await indexed(a) == ([], [])
    assert await indexed(b) == (["Theirs"], ["theirs"])


async def test_stale_running_job_is_reclaimed(client, site_with_key, drain_jobs):
    site, key = site_with_key
    await ingest(client, key, doc(1))
    await set_jobs(site, status="running", attempts=1, updated_at=func.now() - timedelta(minutes=9))
    await drain_jobs()
    assert [j.status for j in await jobs(site)] == ["running"]
    await set_jobs(site, updated_at=func.now() - timedelta(minutes=11))
    await drain_jobs()
    [job] = await jobs(site)
    assert (job.status, job.attempts) == ("done", 2)
    assert len(await documents(site)) == 1


async def test_job_that_keeps_killing_the_worker_is_given_up(
    client, site_with_key, drain_jobs, fake_embedder
):
    site, key = site_with_key
    await ingest(client, key, doc(1))
    await set_jobs(
        site, status="running", attempts=3, updated_at=func.now() - timedelta(minutes=11)
    )
    await drain_jobs()
    [job], [d] = await jobs(site), await documents(site)
    assert job.status == "failed" and fake_embedder.calls == 0
    assert d.status == "failed" and d.error == "the worker stopped while indexing"


class Interrupted:
    """Wraps the fake embedder to do something while a page is being embedded."""

    def __init__(self, embedder, during):
        self.embedder, self.during = embedder, during
        self.name, self.dim = embedder.name, embedder.dim
        self.batches = []

    async def embed_passages(self, texts):
        await self.during(len(self.batches))
        self.batches.append(len(texts))
        return await self.embedder.embed_passages(texts)


async def test_long_page_stays_claimed_between_batches(client, site_with_key, fake_embedder):
    site, key = site_with_key
    await ingest(client, key, doc(1, html=long_html()))
    seen = []

    async def during(batch):
        [job] = await jobs(site)
        seen.append(datetime.now(UTC) - job.updated_at)
        # As if this batch had taken twenty minutes.
        await set_jobs(site, updated_at=func.now() - timedelta(minutes=20))

    embedder = Interrupted(fake_embedder, during)
    assert await run_one_job(embedder)
    assert len(embedder.batches) > 1 and max(embedder.batches) <= 4
    assert all(age < timedelta(minutes=1) for age in seen)
    assert len(await chunks(site)) == sum(embedder.batches)


@pytest.mark.parametrize("when", [0, 1])
async def test_page_removed_while_embedding_is_not_recreated(
    client, site_with_key, fake_embedder, when
):
    site, key = site_with_key
    await ingest(client, key, doc(1, html=long_html(3 if when == 0 else 10)))

    async def during(batch):
        if batch == when:
            assert (await finish(client, key, [])).status_code == 200

    embedder = Interrupted(fake_embedder, during)
    assert await run_one_job(embedder)
    assert await documents(site) == [] and await chunks(site) == []
    assert [j.status for j in await jobs(site)] == ["done"]
    assert len(embedder.batches) == when + 1  # no more work once the job is withdrawn


async def test_job_taken_over_by_another_worker_is_not_written(
    client, site_with_key, fake_embedder
):
    site, key = site_with_key
    await ingest(client, key, doc(1))

    async def during(batch):
        await set_jobs(site, attempts=2)  # what a second claim does

    await run_one_job(Interrupted(fake_embedder, during))
    assert await documents(site) == []
    assert [j.status for j in await jobs(site)] == ["running"]


async def test_withdrawn_job_that_then_fails_leaves_no_trace(client, site_with_key, fake_embedder):
    site, key = site_with_key
    await ingest(client, key, doc(1))
    await set_jobs(site, attempts=2)

    async def during(batch):
        await finish(client, key, [])
        raise RuntimeError("late failure")

    await run_one_job(Interrupted(fake_embedder, during))
    assert await documents(site) == []
    assert [(j.status, j.error) for j in await jobs(site)] == [("done", None)]


async def test_empty_queue(clean_db, fake_embedder):
    assert await run_one_job(fake_embedder) is False


async def test_claim_refuses_an_owner_that_row_level_security_applies_to(settings, clean_db):
    engine = create_async_engine(settings.owner_database_url)
    async with engine.connect() as conn:
        # Never committed, so the function keeps its owner.
        await conn.execute(text("ALTER FUNCTION claim_ingest_job() OWNER TO wprag_app"))
        with pytest.raises(DBAPIError, match="neither a superuser nor has BYPASSRLS"):
            await conn.execute(text("SELECT * FROM claim_ingest_job()"))
    await engine.dispose()


def test_passage_text_leaves_out_empty_parts():
    assert passage_text("Title", "A > B", "Body") == "Title\nA > B\nBody"
    assert passage_text("", "", "Body") == "Body"


@pytest.mark.parametrize(
    ("language", "config"),
    [
        ("en_US", "english"),
        ("DE", "german"),
        ("nb-NO", "norwegian"),
        ("ja", "simple"),
        ("", "simple"),
    ],
)
def test_ts_config(language, config):
    assert ts_config(language) == config


def conversation(site, age_days):
    return Conversation(
        id=uuid4(),
        site_id=site.id,
        external_id=uuid4(),
        visitor_id=uuid4(),
        last_message_at=datetime.now(UTC) - timedelta(days=age_days),
    )


async def add(site, *items):
    async with tenant_session(site.id) as s:
        s.add_all(items)


async def test_retention_purge(make_site):
    site, short = await make_site(), await make_site(retention_days=7)
    old, recent = conversation(site, 91), conversation(site, 89)
    expired, kept = conversation(short, 8), conversation(short, 6)
    await add(site, old, recent)
    await add(short, expired, kept)
    await add(site, Message(site_id=site.id, conversation_id=old.id, role="user", content="hi"))
    await purge_expired()
    assert [c.id for c in await rows(site, Conversation, Conversation.id)] == [recent.id]
    assert [c.id for c in await rows(short, Conversation, Conversation.id)] == [kept.id]
    assert await rows(site, Message, Message.id) == []


async def test_expired_passes_purged(make_site):
    a, b = await make_site(), await make_site()
    now = datetime.now(UTC)
    for site in (a, b):
        await add(
            site,
            UsedPass(site_id=site.id, jti=uuid4(), expires_at=now - timedelta(minutes=6)),
            # Kept for a while, as the clocks of the API and the database can differ.
            UsedPass(site_id=site.id, jti=uuid4(), expires_at=now - timedelta(minutes=4)),
        )
    await purge_expired()
    for site in (a, b):
        [left] = await rows(site, UsedPass, UsedPass.jti)
        assert left.expires_at == now - timedelta(minutes=4)


async def test_claimed_job_is_read_for_its_own_site_only(client, site_with_key, fake_embedder):
    _, key = site_with_key
    await ingest(client, key, doc(1))
    statements = []

    def record(conn, cursor, statement, *args):
        statements.append(statement)

    engine = _engine().sync_engine
    event.listen(engine, "before_cursor_execute", record)
    try:
        await run_one_job(fake_embedder)
    finally:
        event.remove(engine, "before_cursor_execute", record)
    reads = [q for q in statements if q.startswith("SELECT") and "FROM ingest_jobs" in q]
    assert reads and all("ingest_jobs.site_id =" in q for q in reads)


async def test_finished_jobs_are_purged_after_a_day(make_site):
    site = await make_site()

    def job(external_id, status, hours):
        return IngestJob(
            site_id=site.id,
            external_id=external_id,
            action="upsert",
            payload={},
            status=status,
            updated_at=datetime.now(UTC) - timedelta(hours=hours),
        )

    await add(
        site,
        job("old done", "done", 25),
        job("old failed", "failed", 25),
        job("new done", "done", 23),
        job("new failed", "failed", 23),
        job("queued", "queued", 1000),
        job("running", "running", 1000),
    )
    await purge_expired()
    assert [j.external_id for j in await jobs(site)] == [
        "new done",
        "new failed",
        "queued",
        "running",
    ]


async def test_one_sites_purge_error_does_not_stop_the_others(make_site, monkeypatch, caplog):
    sites = [await make_site(), await make_site()]
    for site in sites:
        await add(site, conversation(site, 91))
    failed = []

    def first_fails(site_id):
        if not failed:
            failed.append(site_id)
            raise RuntimeError("visitor words")
        return tenant_session(site_id)

    monkeypatch.setattr(worker, "tenant_session", first_fails)
    await purge_expired()
    for site in sites:
        left = await rows(site, Conversation, Conversation.id)
        assert len(left) == (1 if site.id in failed else 0)
    assert "RuntimeError" in caplog.text and str(failed[0]) in caplog.text
    assert "visitor words" not in caplog.text
