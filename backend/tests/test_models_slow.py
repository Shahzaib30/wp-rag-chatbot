"""The real models, from the cache at WPRAG_MODEL_CACHE_DIR. Run with: pytest -m slow"""

import time

import pytest

from wprag.ml.embedder import FastEmbedEmbedder
from wprag.ml.reranker import FastEmbedReranker


@pytest.mark.slow
async def test_real_models_meet_the_budget(settings):
    emb = FastEmbedEmbedder(settings.embedding_model, settings.model_cache_dir)
    rr = FastEmbedReranker(settings.rerank_model, settings.model_cache_dir)
    assert emb.loaded and rr.loaded
    assert len(await emb.embed_query("warm up")) == emb.dim == 1024
    passages = ["Orders to the EU arrive in three to five working days. " * 25] * 20
    await rr.score("warm up", passages)
    start = time.perf_counter()
    await emb.embed_query("How long does delivery to Germany take?")
    scores = await rr.score("How long does delivery to Germany take?", passages)
    elapsed = time.perf_counter() - start
    assert len(scores) == 20
    assert elapsed < 1.5


@pytest.mark.slow
async def test_real_models_tell_a_relevant_passage_from_an_unrelated_one(settings):
    emb = FastEmbedEmbedder(settings.embedding_model, settings.model_cache_dir)
    rr = FastEmbedReranker(settings.rerank_model, settings.model_cache_dir)
    question = "How long does delivery to Germany take?"
    passages = ["Orders to Germany arrive in three days.", "Our shop opens at nine."]
    query = await emb.embed_query(question)
    near, far = await emb.embed_passages(passages)
    assert sum(a * b for a, b in zip(query, near, strict=True)) > sum(
        a * b for a, b in zip(query, far, strict=True)
    )
    relevant, unrelated = await rr.score(question, passages)
    assert relevant > unrelated


@pytest.mark.slow
async def test_real_embedder_places_a_question_near_its_topic(settings):
    emb = FastEmbedEmbedder(settings.embedding_model, settings.model_cache_dir)
    query = await emb.embed_query("How long does delivery to Germany take?")
    shipping, returns = await emb.embed_passages(
        [
            "Shipping: parcels to European countries arrive within three to five working days.",
            "Returns: you can send items back within 30 days for a full refund.",
        ]
    )
    assert sum(a * b for a, b in zip(query, shipping, strict=True)) > sum(
        a * b for a, b in zip(query, returns, strict=True)
    )
