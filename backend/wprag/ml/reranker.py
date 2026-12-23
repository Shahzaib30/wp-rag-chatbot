"""Scores how well passages answer a question: the real model, and a stand-in for tests."""

import asyncio
import re
from typing import Protocol

from fastembed.rerank.cross_encoder import TextCrossEncoder

from wprag.ml.threads import run_alone


class Reranker(Protocol):
    loaded: bool

    async def score(self, query: str, passages: list[str]) -> list[float]:
        """One score per passage, in the order given. Higher is more relevant."""
        ...


class FastEmbedReranker:
    """A fastembed cross-encoder, loaded on creation, run off the event loop one call at a time."""

    def __init__(self, model: str, cache_dir: str, threads: int = 4):
        self._model = TextCrossEncoder(model, cache_dir=cache_dir, threads=threads)
        self.loaded = True
        self._lock = asyncio.Lock()

    async def score(self, query: str, passages: list[str]) -> list[float]:
        return await run_alone(self._lock, lambda: list(self._model.rerank(query, passages)))


class FakeReranker:
    """Scores a passage by the number of words it shares with the question."""

    loaded = True

    async def score(self, query: str, passages: list[str]) -> list[float]:
        words = set(re.findall(r"\w+", query.lower()))
        return [float(len(words & set(re.findall(r"\w+", p.lower())))) for p in passages]
