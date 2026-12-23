"""The fastembed wrappers, with a stub in place of the model."""

import asyncio
import threading

import pytest

from wprag.ml import embedder, reranker

TASK = "Given a web search query, retrieve relevant passages that answer the query"


class Vector(list):
    def tolist(self):
        return list(self)


class StubModel:
    """Records what it is asked. A call runs until `release` is set."""

    embedding_size = 2

    def __init__(self, *args, **kwargs):
        self.embedded = []
        self.queried = []
        self.entered = []
        self.release = threading.Event()
        self.release.set()

    def _run(self, what):
        self.entered.append(what)
        assert self.release.wait(5)

    def embed(self, texts, batch_size):
        texts = [texts] if isinstance(texts, str) else list(texts)
        self.embedded.append(texts)
        self._run(texts)
        return (Vector([1.0, 0.0]) for _ in texts)

    def query_embed(self, query):
        self.queried.append(query)
        self._run(query)
        return iter([Vector([0.0, 1.0])])

    def rerank(self, query, documents):
        self._run(query)
        return iter([0.0 for _ in documents])


@pytest.fixture
def stubbed(monkeypatch):
    monkeypatch.setattr(embedder, "TextEmbedding", StubModel)
    monkeypatch.setattr(reranker, "TextCrossEncoder", StubModel)


@pytest.mark.parametrize("name", ["Qwen/Qwen3-Embedding-0.6B-Q", "Qwen/Qwen3-Embedding-0.6B"])
async def test_qwen3_questions_get_the_instruction_and_passages_do_not(stubbed, name):
    emb = embedder.FastEmbedEmbedder(name, "/nowhere")
    await emb.embed_query("Where is it?")
    await emb.embed_passages(["It is here."])
    assert emb._model.embedded == [[f"Instruct: {TASK}\nQuery:Where is it?"], ["It is here."]]
    assert emb._model.queried == []


async def test_other_models_questions_are_left_to_fastembed(stubbed):
    emb = embedder.FastEmbedEmbedder("BAAI/bge-small-en-v1.5", "/nowhere")
    await emb.embed_query("Where is it?")
    assert emb._model.queried == ["Where is it?"] and emb._model.embedded == []


async def until(condition):
    async with asyncio.timeout(5):
        while not condition():  # noqa: ASYNC110 - set by another thread
            await asyncio.sleep(0.005)


@pytest.mark.parametrize("kind", ["embedder", "reranker"])
async def test_cancelled_call_holds_the_model_until_its_thread_ends(stubbed, kind):
    if kind == "embedder":
        wrapper = embedder.FastEmbedEmbedder("any", "/nowhere")
        call = lambda: wrapper.embed_query("q")  # noqa: E731
    else:
        wrapper = reranker.FastEmbedReranker("any", "/nowhere")
        call = lambda: wrapper.score("q", ["p"])  # noqa: E731
    model = wrapper._model
    model.release.clear()

    first = asyncio.create_task(call())
    await until(lambda: model.entered)
    first.cancel()
    with pytest.raises(asyncio.CancelledError):
        await first
    second = asyncio.create_task(call())
    await asyncio.sleep(0.1)
    assert len(model.entered) == 1

    model.release.set()
    async with asyncio.timeout(5):
        await second
    assert len(model.entered) == 2
