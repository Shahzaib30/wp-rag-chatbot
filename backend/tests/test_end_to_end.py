"""A page's way from the plugin to a cited answer, and the app as production starts it."""

import subprocess
import sys

import pytest
from conftest import auth, doc, read_events
from httpx import ASGITransport, AsyncClient

from wprag.api import app as app_module
from wprag.ml.embedder import FakeEmbedder
from wprag.ml.reranker import FakeReranker


async def test_index_then_ask(chat_client, operator_headers, drain_jobs, make_pass):
    site = (
        await chat_client.post(
            "/v1/admin/sites",
            headers=operator_headers,
            json={"name": "Northwind", "allowed_origins": ["https://shop.test"]},
        )
    ).json()
    key = (
        await chat_client.post(f"/v1/admin/sites/{site['id']}/keys", headers=operator_headers)
    ).json()["key"]
    page = doc(
        1,
        title="Shipping and delivery",
        url="https://shop.test/shipping",
        html="<h1>Shipping</h1><p>Orders to the EU arrive in 3-5 working days.</p>",
    )
    await chat_client.post("/v1/ingest", headers=auth(key), json={"documents": [page]})
    await drain_jobs()
    status = await chat_client.get("/v1/index/status", headers=auth(key))
    assert status.json()["indexed"] == 1

    r = await chat_client.post(
        "/v1/chat",
        headers={"Origin": "https://shop.test"},
        json={"pass": make_pass(None, key), "message": "How long does EU shipping take?"},
    )

    ev = dict(read_events(r))
    assert ev["sources"]["sources"][0]["url"] == "https://shop.test/shipping" and "done" in ev


@pytest.fixture
def stub_models(monkeypatch):
    """Lets build_app() run without downloading models. Records what was loaded."""
    loaded = []

    def load(kind, service):
        def create(model, cache_dir):
            loaded.append((kind, model, cache_dir))
            return service()

        return create

    monkeypatch.setattr(app_module, "FastEmbedEmbedder", load("embedder", FakeEmbedder))
    monkeypatch.setattr(app_module, "FastEmbedReranker", load("reranker", FakeReranker))
    monkeypatch.delenv("WEB_CONCURRENCY", raising=False)
    return loaded


async def test_built_app_is_ready_once_started(settings, migrated_db, stub_models):
    app = app_module.build_app()
    assert stub_models == []

    async with AsyncClient(transport=ASGITransport(app=app), base_url="http://test") as client:
        assert (await client.get("/readyz")).status_code == 503
        async with app.router.lifespan_context(app):
            assert (await client.get("/readyz")).status_code == 200
            http = app.state.chat_model._client
            assert not http.is_closed
    assert http.is_closed
    assert stub_models == [
        ("embedder", settings.embedding_model, settings.model_cache_dir),
        ("reranker", settings.rerank_model, settings.model_cache_dir),
    ]


@pytest.mark.parametrize("path", ["/docs", "/redoc", "/openapi.json"])
async def test_built_app_has_no_api_docs(stub_models, path):
    app = app_module.build_app()
    async with AsyncClient(transport=ASGITransport(app=app), base_url="http://test") as client:
        assert (await client.get(path)).status_code == 404


@pytest.mark.parametrize("processes", ["2", "0", ""])
def test_build_app_refuses_more_than_one_process(stub_models, monkeypatch, processes):
    monkeypatch.setenv("WEB_CONCURRENCY", processes)
    with pytest.raises(RuntimeError, match="exactly one process"):
        app_module.build_app()


def test_build_app_accepts_one_process(stub_models, monkeypatch):
    monkeypatch.setenv("WEB_CONCURRENCY", "1")
    assert app_module.build_app().state.chat_model


@pytest.mark.parametrize(
    ("setting", "value", "variable"),
    [
        ("deepseek_api_key", "", "DEEPSEEK_API_KEY"),
        ("deepseek_api_key", "  ", "DEEPSEEK_API_KEY"),
        ("master_key", "not-a-fernet-key", "WPRAG_MASTER_KEY"),
        ("operator_token", "", "WPRAG_OPERATOR_TOKEN"),
        ("operator_token", "x" * 31, "WPRAG_OPERATOR_TOKEN"),
    ],
)
def test_build_app_refuses_unusable_settings(
    settings, stub_models, monkeypatch, setting, value, variable
):
    changed = settings.model_copy(update={setting: value})
    monkeypatch.setattr(app_module, "get_settings", lambda: changed)
    with pytest.raises(RuntimeError, match=variable) as refused:
        app_module.build_app()
    assert not value.strip() or value not in str(refused.value)


async def test_only_one_api_process_can_start(settings, migrated_db, stub_models):
    # Two apps stand in for two processes: each takes the lock on a connection of its own.
    first, second = app_module.build_app(), app_module.build_app()
    async with first.router.lifespan_context(first):
        loaded = len(stub_models)
        with pytest.raises(RuntimeError, match="Another API process"):
            async with second.router.lifespan_context(second):
                pass
        assert len(stub_models) == loaded  # refused before loading the models
    third = app_module.build_app()
    async with third.router.lifespan_context(third):
        pass


def test_importing_the_app_needs_no_environment():
    subprocess.run([sys.executable, "-c", "import wprag.api.app"], env={}, check=True)
