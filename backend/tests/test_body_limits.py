"""No route reads a body before it knows the caller, or more of one than it allows."""

from uuid import uuid4

import pytest
from conftest import auth

SITES = "/v1/admin/sites"
SITE = f"{SITES}/{uuid4()}"
SETTINGS = "/v1/site/settings"
SMALL = [("PUT", SETTINGS), ("POST", SITES), ("PATCH", SITE)]


class Body:
    """A request body without a length, that notes how much of it was read."""

    def __init__(self, pieces: int = 100):
        self.pieces = pieces
        self.read = 0

    async def __aiter__(self):
        for _ in range(self.pieces):
            self.read += 1
            yield b"x" * 10_000


@pytest.mark.parametrize(("method", "path"), SMALL)
async def test_body_of_an_unknown_caller_is_not_read(client, method, path):
    body = Body()
    r = await client.request(method, path, content=body)
    assert r.status_code == 401 and r.json()["error"]["code"] == "invalid_key"
    assert body.read == 0


@pytest.mark.parametrize(("method", "path"), SMALL)
async def test_small_routes_read_at_most_64_kilobytes(
    client, site_with_key, operator_headers, method, path
):
    headers = auth(site_with_key[1]) if path == SETTINGS else operator_headers
    body = Body()
    r = await client.request(method, path, headers=headers, content=body)
    assert r.status_code == 413 and r.json()["error"]["code"] == "too_large"
    assert body.read == 7


@pytest.mark.parametrize(("method", "path"), SMALL)
async def test_unreadable_body_is_refused(client, site_with_key, operator_headers, method, path):
    headers = auth(site_with_key[1]) if path == SETTINGS else operator_headers
    r = await client.request(method, path, headers=headers, content=b"{")
    assert r.status_code == 422 and r.json()["error"]["code"] == "invalid_request"


@pytest.mark.parametrize("path", ["/v1/ping", "/nope", SETTINGS, "/v1/chat"])
async def test_declared_length_over_the_limit_is_refused_before_routing(app, client, path):
    body = Body()
    headers = {"Content-Length": str(app.state.settings.max_ingest_bytes + 1)}
    r = await client.post(path, headers=headers, content=body)
    assert r.status_code == 413 and r.json()["error"]["code"] == "too_large"
    assert body.read == 0


async def test_declared_length_at_the_limit_is_let_through(app, client):
    headers = {"Content-Length": str(app.state.settings.max_ingest_bytes)}
    r = await client.post("/nope", headers=headers, content=Body())
    assert r.status_code == 404
