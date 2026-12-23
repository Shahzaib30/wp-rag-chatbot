"""Finds the passages of one site's pages that may answer a question."""

from dataclasses import dataclass, replace
from uuid import UUID

from sqlalchemy import text
from sqlalchemy.ext.asyncio import AsyncSession

from wprag.ingest.worker import passage_text, ts_config
from wprag.ml.embedder import Embedder
from wprag.ml.reranker import Reranker
from wprag.models import Site

# Every chunk of the site is compared, so the order is exact. Vectors from another model cannot be
# compared with the question's.
_BY_VECTOR = text("""
    SELECT c.id FROM chunks c
    WHERE c.site_id = :site AND c.embedding_model = :model
    ORDER BY c.embedding <=> CAST(:embedding AS vector(1024)), c.id
    LIMIT :limit
""")

# Any word of the question may match. The database builds the query from the question's lexemes,
# so nothing typed by the visitor is read as tsquery syntax.
_BY_KEYWORD = text("""
    WITH q AS (
        SELECT nullif(
            replace(plainto_tsquery(CAST(:cfg AS regconfig), :question)::text, '&', '|'), ''
        )::tsquery AS tsq
    )
    SELECT c.id FROM chunks c, q
    WHERE c.site_id = :site AND q.tsq IS NOT NULL AND c.tsv @@ q.tsq
    ORDER BY ts_rank_cd(c.tsv, q.tsq) DESC, c.id
    LIMIT :limit
""")

_PASSAGES = text("""
    SELECT c.id AS chunk_id, c.document_id, d.title, d.url, c.heading_path, c.text
    FROM chunks c
    JOIN documents d ON d.id = c.document_id AND d.site_id = c.site_id
    WHERE c.site_id = :site AND c.id = ANY(:ids)
""")


@dataclass
class Passage:
    chunk_id: UUID
    document_id: UUID
    title: str
    url: str
    heading_path: str
    text: str
    score: float


def rrf(rankings: list[list[UUID]], k: int = 60) -> list[UUID]:
    """Reciprocal rank fusion: every id once, best first. Ties go to the first seen."""
    scores: dict[UUID, float] = {}
    for ranking in rankings:
        for rank, item in enumerate(ranking, start=1):
            scores[item] = scores.get(item, 0.0) + 1 / (k + rank)
    return sorted(scores, key=scores.__getitem__, reverse=True)


async def search(
    session: AsyncSession,
    site: Site,
    question: str,
    embedder: Embedder,
    per_method: int = 30,
    *,
    query_embedding: list[float] | None = None,
) -> list[Passage]:
    """The site's passages nearest the question in meaning or sharing its words, fused, unscored.

    A caller can pass the question's embedding, made by `embedder`, so that no database session is
    held while the model runs.
    """
    # PostgreSQL cannot take a NUL.
    question = question.replace("\x00", "")
    if query_embedding is None:
        query_embedding = await embedder.embed_query(question)
    by_vector = await session.scalars(
        _BY_VECTOR,
        {
            "site": site.id,
            "model": embedder.name,
            "embedding": str(query_embedding),
            "limit": per_method,
        },
    )
    by_keyword = await session.scalars(
        _BY_KEYWORD,
        {
            "site": site.id,
            "cfg": ts_config(site.language),
            "question": question,
            "limit": per_method,
        },
    )
    ids = rrf([list(by_vector), list(by_keyword)])
    rows = await session.execute(_PASSAGES, {"site": site.id, "ids": ids})
    found = {row.chunk_id: Passage(**row._mapping, score=0.0) for row in rows}
    # A page can be re-indexed between the statements, taking its old chunks with it.
    return [found[chunk_id] for chunk_id in ids if chunk_id in found]


async def rerank(
    question: str,
    passages: list[Passage],
    reranker: Reranker,
    candidates: int,
    keep: int,
    threshold: float,
) -> list[Passage]:
    """The best `keep` of the first `candidates` passages that score at least `threshold`."""
    first = passages[:candidates]
    if not first:
        return []
    scores = await reranker.score(
        question, [passage_text(p.title, p.heading_path, p.text) for p in first]
    )
    scored = [replace(p, score=score) for p, score in zip(first, scores, strict=True)]
    passing = [p for p in scored if p.score >= threshold]
    return sorted(passing, key=lambda p: p.score, reverse=True)[:keep]
