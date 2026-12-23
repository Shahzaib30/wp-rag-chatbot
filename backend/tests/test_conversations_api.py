from datetime import UTC, datetime, timedelta
from uuid import uuid4

import pytest
from conftest import SOURCE, auth, doc
from sqlalchemy import func, select

from wprag.db import tenant_session
from wprag.models import (
    Chunk,
    Conversation,
    Document,
    IngestJob,
    Message,
    UsageDaily,
    UsedPass,
)

CONTENT = (Document, Chunk, IngestJob, Conversation, Message)


async def count(site, model) -> int:
    async with tenant_session(site.id) as s:
        return await s.scalar(
            select(func.count()).select_from(model).where(model.site_id == site.id)
        )


async def fill(client, site, key, indexed_document, conversation_on) -> None:
    """Gives a site a row in every table it has."""
    await indexed_document(site, "1")
    url = f"{site.allowed_origins[0]}/p2"
    r = await client.post("/v1/ingest", headers=auth(key), json={"documents": [doc(2, url=url)]})
    assert r.json()["queued"] == ["2"]
    await conversation_on(site)
    async with tenant_session(site.id) as s:
        s.add(UsedPass(site_id=site.id, jti=uuid4(), expires_at=datetime.now(UTC)))
        s.add(UsageDaily(site_id=site.id, day=datetime.now(UTC).date(), messages=1))


async def test_export_own_conversation(client, site_with_key, conversation_on):
    site, key = site_with_key
    started = datetime(2026, 12, 1, 10, tzinfo=UTC)
    cid = await conversation_on(site, messages=4, at=started)

    r = await client.get(f"/v1/conversations/{cid}", headers=auth(key))

    assert r.status_code == 200
    body = r.json()
    assert set(body) == {"id", "visitor_id", "created_at", "messages"}
    assert body["id"] == str(cid)
    async with tenant_session(site.id) as s:
        visitor = await s.scalar(
            select(Conversation.visitor_id).where(Conversation.external_id == cid)
        )
    assert body["visitor_id"] == str(visitor)
    assert datetime.fromisoformat(body["created_at"]) == started
    messages = body["messages"]
    assert [(m["role"], m["content"], m["sources"]) for m in messages] == [
        ("user", "question 0", []),
        ("assistant", "answer 0", [SOURCE]),
        ("user", "question 1", []),
        ("assistant", "answer 1", [SOURCE]),
    ]
    assert [datetime.fromisoformat(m["created_at"]) for m in messages] == [
        started + timedelta(seconds=i) for i in range(4)
    ]


async def test_cannot_read_another_sites_conversation(client, two_sites_with_keys, conversation_on):
    (a, key_a), (b, key_b) = two_sites_with_keys
    cid = await conversation_on(a)
    r = await client.get(f"/v1/conversations/{cid}", headers=auth(key_b))
    assert r.status_code == 404 and r.json()["error"]["code"] == "not_found"


async def test_cannot_delete_another_sites_conversation(
    client, two_sites_with_keys, conversation_on
):
    (a, key_a), (b, key_b) = two_sites_with_keys
    cid = await conversation_on(a)
    r = await client.delete(f"/v1/conversations/{cid}", headers=auth(key_b))
    assert r.status_code == 204
    r = await client.get(f"/v1/conversations/{cid}", headers=auth(key_a))
    assert r.status_code == 200 and len(r.json()["messages"]) == 2


async def test_delete_is_idempotent(client, site_with_key, conversation_on):
    site, key = site_with_key
    cid = await conversation_on(site)
    for path in (cid, cid, uuid4()):
        r = await client.delete(f"/v1/conversations/{path}", headers=auth(key))
        assert r.status_code == 204 and not r.content
    r = await client.get(f"/v1/conversations/{cid}", headers=auth(key))
    assert r.status_code == 404


async def test_delete_removes_messages(client, site_with_key, conversation_on):
    site, key = site_with_key
    cid = await conversation_on(site)
    kept = await conversation_on(site, messages=4)

    await client.delete(f"/v1/conversations/{cid}", headers=auth(key))

    assert (await count(site, Conversation), await count(site, Message)) == (1, 4)
    assert (await client.get(f"/v1/conversations/{kept}", headers=auth(key))).status_code == 200


@pytest.mark.parametrize("method", ["GET", "DELETE"])
async def test_malformed_conversation_id(client, site_with_key, method):
    _, key = site_with_key
    r = await client.request(method, "/v1/conversations/abc", headers=auth(key))
    assert r.status_code == 404 and r.json()["error"]["code"] == "not_found"


@pytest.mark.parametrize(
    ("method", "path"),
    [("GET", "conversations/abc"), ("DELETE", "conversations/abc"), ("DELETE", "site-data")],
)
async def test_site_routes_need_an_api_key(client, operator_headers, method, path):
    for headers in ({}, operator_headers):
        r = await client.request(method, f"/v1/{path}", headers=headers)
        assert r.status_code == 401 and r.json()["error"]["code"] == "invalid_key"


async def test_site_data_delete_scope(
    client, two_sites_with_keys, indexed_document, conversation_on
):
    (a, key_a), (b, key_b) = two_sites_with_keys
    await fill(client, a, key_a, indexed_document, conversation_on)
    await fill(client, b, key_b, indexed_document, conversation_on)
    kept = (*CONTENT, UsedPass)
    before = [await count(b, model) for model in kept]
    assert all(before)

    r = await client.delete("/v1/site-data", headers=auth(key_a))

    assert r.status_code == 204 and not r.content
    assert [await count(a, model) for model in CONTENT] == [0] * len(CONTENT)
    assert [await count(b, model) for model in kept] == before
    # Kept until they expire: a pass spent just before the delete must stay spent.
    assert await count(a, UsedPass) == 1
    assert await count(a, UsageDaily) == 1
    assert (await client.get("/v1/ping", headers=auth(key_a))).status_code == 200


async def test_a_used_pass_stays_used_after_site_data_delete(
    chat_client, indexed_site_with_key, make_pass
):
    site, key = indexed_site_with_key
    body = {"pass": make_pass(site, key), "message": "Do you ship to the EU?"}
    headers = {"Origin": site.allowed_origins[0]}
    assert (await chat_client.post("/v1/chat", headers=headers, json=body)).status_code == 200

    assert (await chat_client.delete("/v1/site-data", headers=auth(key))).status_code == 204

    r = await chat_client.post("/v1/chat", headers=headers, json=body)
    assert r.status_code == 409 and r.json()["error"]["code"] == "pass_used"
    assert await count(site, Conversation) == 0


async def test_site_data_delete_stops_a_running_job(
    client, app, site_with_key, fake_embedder, drain_jobs
):
    """A page being indexed while the site's data is deleted must not appear afterwards."""
    site, key = site_with_key
    await client.post("/v1/ingest", headers=auth(key), json={"documents": [doc(1)]})
    deleted = []

    class DeletesMidway(type(fake_embedder)):
        async def embed_passages(self, texts):
            r = await client.delete("/v1/site-data", headers=auth(key))
            deleted.append(r.status_code)
            return await super().embed_passages(texts)

    await drain_jobs(DeletesMidway())

    assert deleted == [204]
    assert [await count(site, model) for model in (Document, Chunk, IngestJob)] == [0, 0, 0]
