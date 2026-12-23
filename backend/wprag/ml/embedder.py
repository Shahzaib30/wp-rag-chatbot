"""Turns text into vectors: the real model, and a stand-in for tests."""

import asyncio
import hashlib
import math
import re
from typing import Protocol

from fastembed import TextEmbedding

from wprag.ml.threads import run_alone
from wprag.models import EMBEDDING_DIMENSIONS

# Qwen3 embedding models expect a question to say what it is for, and a passage to be bare.
# fastembed's query_embed adds nothing, so it is added here.
QWEN3_QUERY = (
    "Instruct: Given a web search query, retrieve relevant passages that answer the query\nQuery:"
)


class Embedder(Protocol):
    name: str
    dim: int
    loaded: bool

    async def embed_query(self, text: str) -> list[float]: ...

    async def embed_passages(self, texts: list[str]) -> list[list[float]]: ...


class FastEmbedEmbedder:
    """A fastembed model, loaded on creation and run off the event loop, one call at a time."""

    def __init__(self, model: str, cache_dir: str, threads: int = 4):
        self.name = model
        self._model = TextEmbedding(model, cache_dir=cache_dir, threads=threads)
        self.dim = self._model.embedding_size
        self.loaded = True
        self._lock = asyncio.Lock()

    async def _run(self, embed) -> list[list[float]]:
        # The vectors come from a generator, so it is read in the thread too.
        return await run_alone(self._lock, lambda: [vector.tolist() for vector in embed()])

    async def embed_query(self, text: str) -> list[float]:
        if self.name.startswith("Qwen/Qwen3-Embedding"):
            [vector] = await self.embed_passages([QWEN3_QUERY + text])
        else:
            [vector] = await self._run(lambda: self._model.query_embed(text))
        return vector

    async def embed_passages(self, texts: list[str]) -> list[list[float]]:
        return await self._run(lambda: self._model.embed(texts, batch_size=4))


class FakeEmbedder:
    """Counts each word into a dimension chosen by its hash, so shared words mean close vectors."""

    name = "fake"
    loaded = True

    def __init__(self, dim: int = EMBEDDING_DIMENSIONS):
        self.dim = dim
        self.calls = 0

    async def embed_query(self, text: str) -> list[float]:
        self.calls += 1
        return self._vector(text)

    async def embed_passages(self, texts: list[str]) -> list[list[float]]:
        self.calls += 1
        return [self._vector(text) for text in texts]

    def _vector(self, text: str) -> list[float]:
        vector = [0.0] * self.dim
        # A text without words still needs a direction.
        for word in re.findall(r"\w+", text.lower()) or [""]:
            digest = hashlib.sha256(word.encode()).digest()
            vector[int.from_bytes(digest[:8]) % self.dim] += 1
        length = math.hypot(*vector)
        return [value / length for value in vector]
