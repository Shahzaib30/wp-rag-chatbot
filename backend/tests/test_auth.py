import logging
import re
import time

import pytest
from conftest import LoadedService, auth
from httpx import ASGITransport, AsyncClient

from wprag.api.app import _configure_logging, create_app
from wprag.security.keys import generate_api_key


async def test_ping_with_valid_key(client, site_with_key):
    site, key = site_with_key
    r = await client.get("/v1/ping", headers=auth(key))
    assert r.status_code == 200 and r.json() == {"site": site.name}


@pytest.mark.parametrize(
    "header",
    [
        {},
        {"Authorization": "Bearer nope"},
        {"Authorization": "Basic x"},
        {"Authorization": "Bearer "},
        {"Authorization": b"Bearer \xe9"},
        {"Authorization": f"Bearer {generate_api_key()[0]}"},
    ],
)
async def test_ping_rejects_bad_credentials(client, header):
    r = await client.get("/v1/ping", headers=header)
    assert r.status_code == 401 and r.json()["error"]["code"] == "invalid_key"


async def test_right_kid_wrong_secret_rejected(client, site_with_key):
    _, key = site_with_key
    wrong = key[:-1] + ("0" if key[-1] != "0" else "1")
    r = await client.get("/v1/ping", headers=auth(wrong))
    unknown = await client.get("/v1/ping", headers=auth(generate_api_key()[0]))
    assert r.status_code == 401
    assert r.json() == unknown.json()


async def test_revoked_key_rejected(client, site_with_key, operator_headers):
    site, key = site_with_key
    kid = key.split("_")[1]
    url = f"/v1/admin/sites/{site.id}/keys/{kid}"
    assert (await client.delete(url, headers=operator_headers)).status_code == 204
    assert (await client.get("/v1/ping", headers=auth(key))).status_code == 401


@pytest.mark.parametrize("change", [lambda t: "", lambda t: t[:-1], lambda t: t + "2"])
async def test_operator_token_must_match_exactly(client, settings, change):
    token = change(settings.operator_token)
    r = await client.post("/v1/admin/sites", headers=auth(token), json={})
    assert r.status_code == 401 and r.json()["error"]["code"] == "invalid_key"


async def test_admin_requires_operator_token(client, site_with_key):
    _, key = site_with_key
    body = {"name": "x", "allowed_origins": ["https://x.test"]}
    r = await client.post("/v1/admin/sites", headers=auth(key), json=body)
    assert r.status_code == 401


async def test_health(client):
    assert (await client.get("/healthz")).status_code == 200


async def test_ready(client):
    assert (await client.get("/readyz")).status_code == 200


@pytest.mark.parametrize("missing", ["embedder", "reranker"])
async def test_not_ready_until_models_are_loaded(app, client, missing):
    for service in (None, type("Loading", (), {"loaded": False})()):
        setattr(app.state, missing, service)
        r = await client.get("/readyz")
        assert r.status_code == 503 and r.json()["error"]["code"] == "not_ready"


async def test_not_ready_without_database(client, monkeypatch):
    def broken():
        raise OSError("database is down")

    monkeypatch.setattr("wprag.api.health.system_session", broken)
    assert (await client.get("/readyz")).status_code == 503


@pytest.mark.parametrize(
    ("method", "path", "status", "code"),
    [("GET", "/nope", 404, "not_found"), ("POST", "/v1/ping", 405, "invalid_request")],
)
async def test_framework_errors_use_the_error_shape(client, method, path, status, code):
    r = await client.request(method, path)
    assert r.status_code == status and r.json()["error"]["code"] == code


def access_lines(caplog):
    return [r.getMessage() for r in caplog.records if r.name == "wprag.api"]


async def test_access_log_has_method_path_status_and_site_only(client, site_with_key, caplog):
    site, key = site_with_key
    await client.get("/v1/ping?q=private-words", headers=auth(key))
    assert access_lines(caplog) == [f"GET /v1/ping 200 site={site.id}"]


async def test_access_log_cannot_be_forged_through_the_path(client, caplog):
    await client.get("/a%0AGET%20/forged%20200/a@b.com")
    assert access_lines(caplog) == ["GET /a\\nGET /forged 200/[email] 404 site=-"]


async def test_long_path_is_cut_and_cannot_stall_the_log(app, caplog):
    # Straight to the app: httpx refuses a path this long, uvicorn does not.
    sent = []

    async def send(message):
        sent.append(message)

    scope = {"type": "http", "method": "GET", "path": "/" + "a'" * 32_000, "headers": []}
    scope |= {"query_string": b"", "root_path": "", "http_version": "1.1", "scheme": "http"}
    start = time.perf_counter()
    await app(scope, None, send)
    assert time.perf_counter() - start < 0.2
    assert sent[0]["status"] == 404
    assert access_lines(caplog) == ["GET /... 404 site=-"]


async def test_cut_path_never_ends_in_half_an_address(client, caplog):
    await client.get("/" + "a" * 180 + "/visitor@example.com")
    [line] = access_lines(caplog)
    assert line == f"GET /{'a' * 180}/... 404 site=-"


async def test_unhandled_error_is_reported_without_its_message(settings, caplog):
    app = create_app(settings, LoadedService(), LoadedService(), LoadedService())

    typed = " ".join(["what", "the", "visitor", "typed"])

    @app.get("/boom")
    async def boom():
        raise RuntimeError(typed)

    async with AsyncClient(transport=ASGITransport(app=app), base_url="http://test") as client:
        r = await client.get("/boom")
    assert r.status_code == 500 and r.json()["error"]["code"] == "internal_error"
    assert "RuntimeError" in caplog.text and "GET /boom 500" in caplog.text
    assert typed not in caplog.text


@pytest.mark.parametrize("name", ["wprag.api", "some.library"])
def test_records_from_child_loggers_are_masked(app, caplog, name):
    key = generate_api_key()[0]
    logging.getLogger(name).warning("key %s from a@b.com", key)
    assert caplog.messages == ["key [key] from [email]"]
    assert key not in caplog.text


def test_masking_reaches_handlers_added_later(app):
    seen = []

    class Collect(logging.Handler):
        def emit(self, record):
            seen.append(record.getMessage())

    logger = logging.getLogger("wprag.later")
    handler = Collect()
    logger.addHandler(handler)
    try:
        logger.warning("from %s", "a@b.com")
    finally:
        logger.removeHandler(handler)
    assert seen == ["from [email]"]


def test_log_lines_start_with_the_time(monkeypatch):
    monkeypatch.setattr(logging.root, "handlers", [])
    _configure_logging()
    [handler] = logging.root.handlers
    record = logging.makeLogRecord({"name": "wprag.api", "levelname": "INFO", "msg": "hi"})
    line = handler.format(record)
    assert re.fullmatch(r"\d{4}-\d\d-\d\d \d\d:\d\d:\d\d,\d{3} INFO wprag\.api hi", line)


def test_uvicorn_access_log_is_off_and_its_records_are_left_alone(app):
    logger = logging.getLogger("uvicorn.access")
    assert logger.disabled
    # Its formatter unpacks these five arguments, so masking must not fold them into the message.
    args = ("127.0.0.1:1", "GET", "/", "1.1", 200)
    record = logger.makeRecord(logger.name, logging.INFO, "f", 1, "%s %s %s %s %d", args, None)
    assert record.args == args
