import asyncio
import uuid
from datetime import datetime

import pytest
from conftest import auth
from sqlalchemy import text

from wprag.db import system_session, tenant_session
from wprag.models import ApiKey, Chunk, Document, Site
from wprag.security.keys import decrypt, derive_pass_key, hash_secret, parse_api_key


async def create(client, headers, **body):
    body = {"name": "x", "allowed_origins": ["https://x.test"], **body}
    return await client.post("/v1/admin/sites", headers=headers, json=body)


async def stored_site(site_id) -> Site | None:
    async with system_session() as s:
        return await s.get(Site, site_id)


async def add_site() -> uuid.UUID:
    """A second site; make_site would empty the tables first."""
    site = Site(name="Other", allowed_origins=["https://other.test"])
    async with system_session() as s:
        s.add(site)
    return site.id


async def test_create_site(client, operator_headers):
    r = await create(client, operator_headers, monthly_message_cap=10, language="ur")
    assert r.status_code == 201
    site = await stored_site(r.json()["id"])
    assert (site.name, site.allowed_origins) == ("x", ["https://x.test"])
    assert (site.monthly_message_cap, site.language) == (10, "ur")
    assert (site.max_concurrent_chats, site.retention_days) == (5, 90)


async def test_two_active_keys_allowed_third_refused(client, site_with_key, operator_headers):
    site, first = site_with_key
    url = f"/v1/admin/sites/{site.id}/keys"
    second = await client.post(url, headers=operator_headers)
    assert second.status_code == 201
    assert parse_api_key(second.json()["key"])[0] == second.json()["kid"]
    r = await client.post(url, headers=operator_headers)
    assert r.status_code == 409 and r.json()["error"]["code"] == "key_limit"

    # Revoking one makes room again, which is how a key is rotated.
    await client.delete(f"{url}/{parse_api_key(first)[0]}", headers=operator_headers)
    assert (await client.post(url, headers=operator_headers)).status_code == 201


async def test_concurrent_issues_cannot_exceed_the_key_limit(
    client, site_with_key, operator_headers
):
    site, _ = site_with_key
    url = f"/v1/admin/sites/{site.id}/keys"
    replies = await asyncio.gather(*(client.post(url, headers=operator_headers) for _ in range(4)))
    assert sorted(r.status_code for r in replies) == [201, 409, 409, 409]


async def test_only_hash_and_encrypted_pass_key_stored(client, operator_headers, settings):
    site = (await create(client, operator_headers)).json()
    url = f"/v1/admin/sites/{site['id']}/keys"
    key = (await client.post(url, headers=operator_headers)).json()["key"]
    kid, secret = parse_api_key(key)
    async with system_session() as s:
        row = await s.get(ApiKey, kid)
        stored = await s.scalar(text("SELECT api_keys::text FROM api_keys"))
    assert row.secret_hash == hash_secret(secret)
    assert decrypt(row.pass_key_encrypted, settings.master_key) == derive_pass_key(secret)
    assert secret not in stored


async def test_revoke_is_repeatable_and_limited_to_the_site(
    client, site_with_key, operator_headers
):
    site, key = site_with_key
    other = await add_site()
    kid = parse_api_key(key)[0]

    r = await client.delete(f"/v1/admin/sites/{other}/keys/{kid}", headers=operator_headers)
    assert r.status_code == 404 and r.json()["error"]["code"] == "not_found"
    assert (await client.get("/v1/ping", headers=auth(key))).status_code == 200

    url = f"/v1/admin/sites/{site.id}/keys/{kid}"
    assert (await client.delete(url, headers=operator_headers)).status_code == 204
    assert (await client.delete(url, headers=operator_headers)).status_code == 204


@pytest.mark.parametrize(
    ("method", "path", "body"),
    [
        ("POST", "/keys", None),
        ("DELETE", "/keys/0123456789ab", None),
        ("DELETE", "", None),
        ("PATCH", "", {"name": "x"}),
    ],
)
async def test_unknown_site_is_not_found(client, operator_headers, method, path, body):
    url = f"/v1/admin/sites/{uuid.uuid4()}{path}"
    r = await client.request(method, url, headers=operator_headers, json=body)
    assert r.status_code == 404 and r.json()["error"]["code"] == "not_found"


CHANGES = {
    "name": "Renamed",
    "allowed_origins": ["https://new.test", "https://www.new.test"],
    "language": "de",
    "dont_know_text": "Keine Ahnung.",
    "monthly_message_cap": 7,
    "max_concurrent_chats": 2,
    "retention_days": 30,
}


async def test_update_every_field_of_a_site(client, site_with_key, operator_headers):
    site, _ = site_with_key
    url = f"/v1/admin/sites/{site.id}"
    r = await client.patch(url, headers=operator_headers, json=CHANGES)
    assert r.status_code == 200 and r.json() == {"id": str(site.id), **CHANGES}
    saved = await stored_site(site.id)
    assert {field: getattr(saved, field) for field in CHANGES} == CHANGES


@pytest.mark.parametrize("field", CHANGES)
async def test_update_leaves_the_other_fields_and_sites_alone(
    client, site_with_key, operator_headers, field
):
    site, _ = site_with_key
    other = await add_site()
    before = {name: getattr(site, name) for name in CHANGES}
    url = f"/v1/admin/sites/{site.id}"
    r = await client.patch(url, headers=operator_headers, json={field: CHANGES[field]})
    assert r.json() == {"id": str(site.id), **before, field: CHANGES[field]}
    assert (await stored_site(other)).name == "Other"


@pytest.mark.parametrize(
    "body",
    [
        {},
        {"name": None},
        {"name": " "},
        {"allowed_origins": []},
        {"allowed_origins": ["https://x.test/path"]},
        {"language": "e"},
        {"dont_know_text": "x" * 501},
        {"monthly_message_cap": -1},
        {"max_concurrent_chats": 0},
        {"retention_days": 0},
        {"id": "x", "name": "x"},
    ],
)
async def test_update_rejects_bad_values(client, site_with_key, operator_headers, body):
    site, _ = site_with_key
    r = await client.patch(f"/v1/admin/sites/{site.id}", headers=operator_headers, json=body)
    assert r.status_code == 422 and r.json()["error"]["code"] == "invalid_request"
    saved = await stored_site(site.id)
    assert all(getattr(saved, name) == getattr(site, name) for name in CHANGES)


async def test_list_sites_with_their_active_keys(client, site_with_key, operator_headers):
    site, key = site_with_key
    other = await add_site()
    kid = parse_api_key(key)[0]
    url = f"/v1/admin/sites/{site.id}/keys"
    second = (await client.post(url, headers=operator_headers)).json()["kid"]
    r = await client.get("/v1/admin/sites", headers=operator_headers)
    assert r.status_code == 200
    first, last = r.json()["sites"]
    assert datetime.fromisoformat(first.pop("created_at")) == site.created_at
    assert first == {
        "id": str(site.id),
        "name": site.name,
        "allowed_origins": ["https://shop.test"],
        "active_keys": [kid, second],
    }
    assert (last["id"], last["active_keys"]) == (str(other), [])

    await client.delete(f"{url}/{kid}", headers=operator_headers)
    r = await client.get("/v1/admin/sites", headers=operator_headers)
    assert r.json()["sites"][0]["active_keys"] == [second]


async def test_no_sites_to_list(client, operator_headers):
    r = await client.get("/v1/admin/sites", headers=operator_headers)
    assert r.json() == {"sites": []}


@pytest.mark.parametrize("method", ["GET", "PATCH"])
async def test_a_site_key_cannot_list_or_update_sites(client, site_with_key, method):
    site, key = site_with_key
    url = "/v1/admin/sites" + (f"/{site.id}" if method == "PATCH" else "")
    body = {"monthly_message_cap": 1_000_000}
    for headers in (auth(key), {}):
        r = await client.request(method, url, headers=headers, json=body)
        assert r.status_code == 401 and r.json()["error"]["code"] == "invalid_key"
    assert (await stored_site(site.id)).monthly_message_cap == site.monthly_message_cap


async def add_content(site_id):
    async with tenant_session(site_id) as s:
        document = Document(site_id=site_id, external_id="1", title="A", url="https://a.test/1")
        s.add(document)
        await s.flush()
        s.add(
            Chunk(
                site_id=site_id,
                document_id=document.id,
                ordinal=0,
                text="hello",
                embedding=[0.0] * 1024,
                embedding_model="test",
            )
        )


async def rows(site_id) -> tuple[int, int]:
    async with tenant_session(site_id) as s:
        return (
            await s.scalar(text("SELECT count(*) FROM documents")),
            await s.scalar(text("SELECT count(*) FROM chunks")),
        )


async def test_delete_site_removes_its_rows_only(client, site_with_key, operator_headers):
    site, key = site_with_key
    other = await add_site()
    await add_content(site.id)
    await add_content(other)

    r = await client.delete(f"/v1/admin/sites/{site.id}", headers=operator_headers)

    assert r.status_code == 204
    assert await stored_site(site.id) is None
    assert await rows(site.id) == (0, 0)
    assert await rows(other) == (1, 1)
    assert (await client.get("/v1/ping", headers=auth(key))).status_code == 401


async def test_site_settings_update(client, site_with_key):
    site, key = site_with_key
    body = {"dont_know_text": "Maloom nahi.", "language": "ur"}
    r = await client.put("/v1/site/settings", headers=auth(key), json=body)
    assert r.status_code == 200 and r.json() == body
    saved = await stored_site(site.id)
    assert (saved.dont_know_text, saved.language) == ("Maloom nahi.", "ur")

    # One field alone leaves the other as it was.
    r = await client.put("/v1/site/settings", headers=auth(key), json={"language": "en-GB"})
    assert r.json() == {"dont_know_text": "Maloom nahi.", "language": "en-GB"}


@pytest.mark.parametrize(
    "body",
    [
        {},
        {"dont_know_text": ""},
        {"dont_know_text": "   "},
        {"dont_know_text": "x" * 501},
        {"dont_know_text": "a\x00b"},
        {"dont_know_text": None},
        {"language": "e"},
        {"language": "x" * 11},
        {"monthly_message_cap": 1000000, "language": "en"},
    ],
)
async def test_site_settings_limits(client, site_with_key, body):
    site, key = site_with_key
    r = await client.put("/v1/site/settings", headers=auth(key), json=body)
    assert r.status_code == 422 and r.json()["error"]["code"] == "invalid_request"
    saved = await stored_site(site.id)
    assert (saved.dont_know_text, saved.language) == (site.dont_know_text, site.language)


async def test_error_about_the_whole_body_reads_well(client, site_with_key):
    r = await client.put("/v1/site/settings", headers=auth(site_with_key[1]), json={})
    assert r.json()["error"]["message"] == "Value error, send dont_know_text, language or both"


async def test_site_settings_accepts_the_longest_text(client, site_with_key):
    _, key = site_with_key
    body = {"dont_know_text": "x" * 500}
    assert (await client.put("/v1/site/settings", headers=auth(key), json=body)).status_code == 200


async def test_key_is_checked_before_the_body(client):
    r = await client.put("/v1/site/settings", json={"language": "e"})
    assert r.status_code == 401


@pytest.mark.parametrize(
    "origin",
    [
        "https://x.test/path",
        "https://x.test/",
        "x.test",
        "ftp://x.test",
        "https://*.x.test",
        "https://user@x.test",
        "https://x.test?q=1",
        "https://x.test:99999",
        "https://x.test\n",
        "null",
    ],
)
async def test_origin_must_be_scheme_and_host(client, operator_headers, origin):
    r = await create(client, operator_headers, allowed_origins=[origin])
    assert r.status_code == 422 and r.json()["error"]["code"] == "invalid_request"


@pytest.mark.parametrize(
    ("given", "stored"),
    [
        ("HTTPS://Shop.Test", "https://shop.test"),
        ("https://x.test:443", "https://x.test"),
        ("http://x.test:80", "http://x.test"),
        ("http://localhost:8080", "http://localhost:8080"),
        ("http://[::1]:8080", "http://[::1]:8080"),
    ],
)
async def test_origin_is_stored_as_a_browser_sends_it(client, operator_headers, given, stored):
    r = await create(client, operator_headers, allowed_origins=[given])
    assert r.status_code == 201 and r.json()["allowed_origins"] == [stored]


@pytest.mark.parametrize(
    "body", [{"allowed_origins": []}, {"name": ""}, {"retention_days": 0}, {"surprise": 1}]
)
async def test_create_site_rejects_bad_values(client, operator_headers, body):
    r = await create(client, operator_headers, **body)
    assert r.status_code == 422 and r.json()["error"]["code"] == "invalid_request"
