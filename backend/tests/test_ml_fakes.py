import math

from wprag.ml.embedder import FakeEmbedder
from wprag.ml.reranker import FakeReranker


def cosine(a, b):
    return sum(x * y for x, y in zip(a, b, strict=True))


async def test_fake_embedder_puts_texts_that_share_words_close():
    embedder = FakeEmbedder()
    query = await embedder.embed_query("delivery to Germany")
    near, far = await embedder.embed_passages(
        ["Germany delivery takes a week", "Our opening hours"]
    )
    assert len(query) == embedder.dim == 1024
    assert math.isclose(cosine(query, query), 1.0)
    assert cosine(query, near) > cosine(query, far)
    assert (embedder.name, embedder.loaded, embedder.calls) == ("fake", True, 2)


async def test_fake_embedder_gives_a_text_without_words_a_unit_vector():
    # pgvector has no cosine distance for a zero vector.
    vector = await FakeEmbedder(dim=8).embed_query("!!!")
    assert math.isclose(cosine(vector, vector), 1.0)


async def test_fake_reranker_counts_shared_words():
    reranker = FakeReranker()
    scores = await reranker.score("Ship to the EU", ["we ship to the eu", "the EU", "hours", ""])
    assert scores == [4, 2, 0, 0]
    assert reranker.loaded
