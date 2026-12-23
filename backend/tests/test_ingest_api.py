import json
from datetime import datetime

import pytest
from conftest import auth, doc
from sqlalchemy import func, select

from wprag.db import tenant_session
from wprag.models import Chunk, Document, IngestJob


async def ingest(client, key, *documents):
    return await client.post("/v1/ingest", headers=auth(key), json={"documents": documents})


async def finish(client, key, valid_ids):
    body = {"valid_ids": valid_ids}
    return await client.post("/v1/ingest/finish", headers=auth(key), json=body)


async def status(client, key):
    return (await client.get("/v1/index/status", headers=auth(key))).json()


async def jobs(site):
    async with tenant_session(site.id) as s:
        query = select(IngestJob).where(IngestJob.site_id == site.id).order_by(IngestJob.id)
        return list(await s.scalars(query))


async def add(site, *rows):
    async with tenant_session(site.id) as s:
        s.add_all(rows)


def job(site, external_id, **fields):
    fields = {"action": "upsert", "payload": {}, **fields}
    return IngestJob(site_id=site.id, external_id=external_id, **fields)


def failed_document(site, external_id):
    return Document(
        site_id=site.id,
        external_id=external_id,
        title="Broken",
        url="https://shop.test/broken",
        status="failed",
        error="boom",
    )


def assert_error(r, code, status_code):
    assert r.status_code == status_code and r.json()["error"]["code"] == code


async def test_ingest_queues_jobs(client, site_with_key):
    site, key = site_with_key
    r = await ingest(client, key, doc(1), doc(2))
    assert r.status_code == 202 and r.json() == {"queued": ["1", "2"], "rejected": []}
    assert (await status(client, key))["waiting"] == 2
    queued = await jobs(site)
    assert [(j.external_id, j.action, j.status) for j in queued] == [
        ("1", "upsert", "queued"),
        ("2", "upsert", "queued"),
    ]
    assert queued[0].payload == doc(1)


async def test_repeated_id_is_queued_twice_in_order(client, site_with_key):
    site, key = site_with_key
    r = await ingest(client, key, doc(1, title="old"), doc(1, title="new"))
    assert r.json()["queued"] == ["1", "1"]
    assert [j.payload["title"] for j in await jobs(site)] == ["old", "new"]


async def test_foreign_url_rejected_per_document(client, site_with_key):
    _, key = site_with_key
    r = await ingest(client, key, doc(1), doc(2, url="https://evil.test/x"))
    assert r.json() == {"queued": ["1"], "rejected": [{"id": "2", "reason": "url_not_allowed"}]}


@pytest.mark.parametrize(
    "url",
    [
        "https://shop.test.evil.test/x",
        "http://shop.test/x",
        "https://shop.test:8443/x",
        "https://shop.test@evil.test/x",
        # Credentials would be stored, and shown to visitors in a source link.
        "https://user:pw@shop.test/x",
        "https://user@shop.test/x",
        "https://@shop.test/x",
        # A browser reads the backslash as a slash and goes to evil.test.
        "https://evil.test\\@shop.test/x",
        "https://shop.test:port/x",
        "https://[shop.test/x",
        "//shop.test/x",
        "javascript:alert(1)",
        "",
    ],
)
async def test_origin_match_is_exact(client, site_with_key, url):
    site, key = site_with_key
    r = await ingest(client, key, doc(1, url=url))
    assert r.json() == {"queued": [], "rejected": [{"id": "1", "reason": "url_not_allowed"}]}
    assert await jobs(site) == []


@pytest.mark.parametrize("url", ["HTTPS://Shop.Test/x", "https://shop.test:443/x"])
async def test_same_origin_written_differently_is_allowed(client, site_with_key, url):
    _, key = site_with_key
    assert (await ingest(client, key, doc(1, url=url))).json()["queued"] == ["1"]


@pytest.mark.parametrize("field", ["title", "url", "html"])
async def test_upsert_without_a_needed_field_is_rejected(client, site_with_key, field):
    _, key = site_with_key
    partial = doc(2)
    del partial[field]
    r = await ingest(client, key, doc(1), partial)
    assert r.status_code == 202
    assert r.json() == {"queued": ["1"], "rejected": [{"id": "2", "reason": "missing_fields"}]}


@pytest.mark.parametrize(
    "bad",
    [
        {"action": "purge"},
        {"id": ""},
        {"id": "x" * 65},
        {"id": 1},
        {"id": "1\x00"},
        {"modified": "yesterday"},
        {"extra": "x"},
    ],
)
async def test_malformed_document_refuses_the_request(client, site_with_key, bad):
    site, key = site_with_key
    r = await ingest(client, key, doc(1), {**doc(2), **bad})
    assert_error(r, "invalid_request", 422)
    assert await jobs(site) == []


async def test_nul_characters_are_dropped(client, site_with_key):
    # PostgreSQL cannot store them, and one in a page must not fail the batch.
    site, key = site_with_key
    r = await ingest(client, key, doc(1, title="a\x00b", html="<p>c\x00d</p>"))
    assert r.status_code == 202
    payload = (await jobs(site))[0].payload
    assert (payload["title"], payload["html"]) == ("ab", "<p>cd</p>")


@pytest.mark.parametrize(
    "body",
    [
        "",
        "{",
        "[]",
        # Half a surrogate pair, which PostgreSQL cannot store either.
        json.dumps({"documents": [doc(1, title=chr(0xD800))]}),
    ],
)
async def test_unreadable_body_refused(client, site_with_key, body):
    _, key = site_with_key
    r = await client.post("/v1/ingest", headers=auth(key), content=body)
    assert_error(r, "invalid_request", 422)


async def test_validation_error_does_not_echo_the_value(client, site_with_key):
    _, key = site_with_key
    r = await ingest(client, key, doc(1, action="visitor@example.com"))
    assert_error(r, "invalid_request", 422)
    assert "visitor@example.com" not in r.text


async def test_more_than_20_documents_refused(client, site_with_key):
    _, key = site_with_key
    assert (await ingest(client, key, *(doc(i) for i in range(20)))).status_code == 202
    r = await ingest(client, key, *(doc(i) for i in range(21)))
    assert_error(r, "invalid_request", 422)


async def test_empty_batch_refused(client, site_with_key):
    _, key = site_with_key
    assert_error(await ingest(client, key), "invalid_request", 422)


@pytest.mark.parametrize("path", ["/v1/ingest", "/v1/ingest/finish"])
async def test_oversized_body_refused(app, client, site_with_key, path):
    _, key = site_with_key
    body = b"x" * (app.state.settings.max_ingest_bytes + 1)
    r = await client.post(path, headers=auth(key), content=body)
    assert_error(r, "too_large", 413)


async def test_oversized_body_without_length_refused_while_reading(app, client, site_with_key):
    _, key = site_with_key
    sent = []

    async def long_body():
        while len(sent) < 100:
            sent.append(None)
            yield b"x" * 1_000_000

    r = await client.post("/v1/ingest", headers=auth(key), content=long_body())
    assert_error(r, "too_large", 413)
    # Reading stopped at the first piece past the limit.
    assert len(sent) == app.state.settings.max_ingest_bytes // 1_000_000 + 1


async def test_oversized_length_refused_before_reading(app, client, site_with_key):
    _, key = site_with_key
    sent = []

    async def body():
        sent.append(None)
        yield b"{}"

    length = str(app.state.settings.max_ingest_bytes + 1)
    headers = {**auth(key), "Content-Length": length}
    r = await client.post("/v1/ingest", headers=headers, content=body())
    assert_error(r, "too_large", 413)
    assert sent == []


@pytest.mark.parametrize(
    "method,path",
    [("POST", "/v1/ingest"), ("POST", "/v1/ingest/finish"), ("GET", "/v1/index/status")],
)
async def test_key_required(client, method, path):
    r = await client.request(method, path, content="{}")
    assert_error(r, "invalid_key", 401)


async def test_delete_needs_only_id(client, site_with_key):
    site, key = site_with_key
    r = await ingest(client, key, {"id": "1", "action": "delete"})
    assert r.status_code == 202 and r.json() == {"queued": ["1"], "rejected": []}
    [queued] = await jobs(site)
    assert (queued.action, queued.payload) == ("delete", {"id": "1", "action": "delete"})


async def test_finish_removes_unlisted_documents(client, site_with_key, indexed_document):
    site, key = site_with_key
    await indexed_document(site, "1")
    await indexed_document(site, "2")
    r = await finish(client, key, ["1"])
    assert r.status_code == 200 and r.json() == {"removed": 1}
    async with tenant_session(site.id) as s:
        assert list(await s.scalars(select(Document.external_id))) == ["1"]
        assert await s.scalar(select(func.count()).select_from(Chunk)) == 1


async def test_finish_marks_unlisted_upserts_done(client, site_with_key):
    site, key = site_with_key
    await add(site, job(site, "1"))
    await add(site, job(site, "2"))  # no document yet: it must not be indexed afterwards
    await add(site, job(site, "3", action="delete"))
    await add(site, job(site, "4", status="running"))  # the worker must not write it either
    await add(site, job(site, "1", status="running"))
    await add(site, job(site, "5", action="delete", status="running"))
    await add(site, job(site, "6", status="failed"))
    assert (await finish(client, key, ["1"])).json() == {"removed": 0}
    assert [(j.external_id, j.status) for j in await jobs(site)] == [
        ("1", "queued"),
        ("2", "done"),
        ("3", "queued"),
        ("4", "done"),
        ("1", "running"),
        ("5", "running"),
        ("6", "failed"),
    ]


async def test_finish_takes_50000_ids(client, site_with_key, indexed_document):
    site, key = site_with_key
    await indexed_document(site, "49999")
    await indexed_document(site, "gone")
    r = await finish(client, key, [str(i) for i in range(50_000)])
    assert r.json() == {"removed": 1}
    r = await finish(client, key, [str(i) for i in range(50_001)])
    assert_error(r, "invalid_request", 422)


async def test_finish_with_no_valid_ids_removes_everything(client, site_with_key, indexed_document):
    site, key = site_with_key
    await indexed_document(site, "1")
    assert (await finish(client, key, [])).json() == {"removed": 1}


async def test_finish_is_per_site(client, site_with_key, other_site_with_key, indexed_document):
    _, key = site_with_key
    other, other_key = other_site_with_key
    await indexed_document(other, "1")
    await add(other, job(other, "2"))
    assert (await finish(client, key, [])).json() == {"removed": 0}
    theirs = await status(client, other_key)
    assert (theirs["indexed"], theirs["waiting"]) == (1, 1)


async def test_status_of_an_empty_site(client, site_with_key):
    _, key = site_with_key
    assert await status(client, key) == {
        "indexed": 0,
        "waiting": 0,
        "failed": 0,
        "last_sync": None,
        "errors": [],
    }


async def test_status_counts_and_errors(client, site_with_key, indexed_document):
    site, key = site_with_key
    await indexed_document(site, "1")
    latest = await indexed_document(site, "2")
    for state in ("queued", "running", "done", "failed"):
        await add(site, job(site, state, status=state))
    await add(site, failed_document(site, "3"))
    result = await status(client, key)
    assert datetime.fromisoformat(result.pop("last_sync")) == latest.indexed_at
    assert result == {
        "indexed": 2,
        "waiting": 2,
        "failed": 1,
        "errors": [{"id": "3", "title": "Broken", "error": "boom"}],
    }


async def test_status_lists_at_most_50_errors(client, site_with_key):
    site, key = site_with_key
    await add(site, *(failed_document(site, str(i)) for i in range(51)))
    result = await status(client, key)
    assert result["failed"] == 51 and len(result["errors"]) == 50


async def test_status_is_per_site(client, site_with_key, other_site_with_key, indexed_document):
    site, key = site_with_key
    _, other_key = other_site_with_key
    await indexed_document(site, "1")
    await ingest(client, key, doc(2))
    theirs = await status(client, other_key)
    assert (theirs["indexed"], theirs["waiting"], theirs["last_sync"]) == (0, 0, None)
