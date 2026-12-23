from uuid import uuid4

from sqlalchemy import func, select, update

from wprag.chat import retrieve
from wprag.chat.retrieve import Passage, rerank, rrf, search
from wprag.db import tenant_session
from wprag.ml.embedder import FakeEmbedder
from wprag.ml.reranker import FakeReranker
from wprag.models import Chunk, Document


class OffTopicEmbedder(FakeEmbedder):
    """Embeds every question as if it asked about opening hours."""

    async def embed_query(self, text):
        return await super().embed_query("The store is open Monday to Friday")


class RecordingReranker(FakeReranker):
    def __init__(self):
        self.calls = []

    async def score(self, query, passages):
        self.calls.append((query, passages))
        return await super().score(query, passages)


async def find(site, question, embedder, **kwargs):
    async with tenant_session(site.id) as s:
        return await search(s, site, question, embedder, **kwargs)


def passage(text, title="", heading_path=""):
    return Passage(
        chunk_id=uuid4(),
        document_id=uuid4(),
        title=title,
        url="https://shop.test/p",
        heading_path=heading_path,
        text=text,
        score=0.0,
    )


def test_rrf_rewards_agreement():
    a, b, c = uuid4(), uuid4(), uuid4()
    assert rrf([[a, b], [c, b]])[0] == b
    assert set(rrf([[a, b, c], [b, a]])[:2]) == {a, b}
    assert rrf([[], []]) == []


def test_rrf_lists_each_id_once_and_breaks_ties_by_first_appearance():
    a, b, c, d = uuid4(), uuid4(), uuid4(), uuid4()
    assert rrf([[a, b], [c, d]]) == [a, c, b, d]
    assert rrf([[b, a], [a, b]]) == [b, a]


async def test_keyword_only_match_is_found(indexed_site):
    # The embedder points the vector search elsewhere, so only the keywords can put returns first.
    hits = await find(indexed_site, "RMA-7731", OffTopicEmbedder())
    assert "RMA-7731" in hits[0].text


async def test_passages_carry_their_page_and_no_score(indexed_site, fake_embedder):
    hits = await find(indexed_site, "RMA-7731", fake_embedder)
    assert len(hits) == len({h.chunk_id for h in hits}) == 6
    top = hits[0]
    assert (top.title, top.url, top.score) == ("Returns", "https://shop.test/returns", 0.0)
    async with tenant_session(indexed_site.id) as s:
        chunk = await s.get(Chunk, top.chunk_id)
    assert (top.document_id, top.heading_path, top.text) == (
        chunk.document_id,
        chunk.heading_path,
        chunk.text,
    )


async def test_keywords_are_stemmed_in_the_sites_language(indexed_site):
    # "returning" shares no word with the page; only the English stemmer connects them.
    hits = await find(indexed_site, "returning", OffTopicEmbedder())
    assert hits[0].url == "https://shop.test/returns"


async def test_each_method_is_limited(indexed_site):
    hits = await find(indexed_site, "RMA-7731", OffTopicEmbedder(), per_method=1)
    assert {h.url for h in hits} == {"https://shop.test/hours", "https://shop.test/returns"}


async def test_page_whose_reindex_failed_is_still_found(indexed_site, fake_embedder):
    # The worker marks such a page failed and keeps its chunks, so that it stays answerable.
    async with tenant_session(indexed_site.id) as s:
        await s.execute(
            update(Document).where(Document.external_id == "returns").values(status="failed")
        )
    hits = await find(indexed_site, "RMA-7731", fake_embedder)
    assert hits[0].url == "https://shop.test/returns"


async def test_vector_search_skips_chunks_of_another_model(indexed_site, fake_embedder):
    async with tenant_session(indexed_site.id) as s:
        returns = select(Document.id).where(Document.external_id == "returns")
        await s.execute(
            update(Chunk)
            .where(Chunk.document_id.in_(returns))
            .values(embedding_model="another-model")
        )
    hits = await find(indexed_site, "opening hours", fake_embedder)
    assert len(hits) == 5 and all(h.url != "https://shop.test/returns" for h in hits)
    # Words do not depend on the model.
    hits = await find(indexed_site, "RMA-7731", fake_embedder)
    assert "https://shop.test/returns" in [h.url for h in hits]


async def test_given_query_embedding_is_used_without_calling_the_embedder(indexed_site):
    vector = await FakeEmbedder().embed_query("The store is open Monday to Friday")
    embedder = FakeEmbedder()
    hits = await find(indexed_site, "zzz", embedder, query_embedding=vector)
    assert hits[0].url == "https://shop.test/hours"
    assert embedder.calls == 0


async def test_given_query_embedding_is_filtered_by_the_embedders_model(indexed_site):
    embedder = FakeEmbedder()
    embedder.name = "another-model"
    vector = await embedder.embed_query("opening hours")
    assert await find(indexed_site, "zzz", embedder, query_embedding=vector) == []


async def test_search_never_crosses_sites(two_indexed_sites, fake_embedder):
    a, b = two_indexed_sites
    hits = await find(a, "shipping", fake_embedder)
    assert hits and all(h.url.startswith("https://a.test") for h in hits)


async def test_each_ranking_filters_on_the_site_as_well_as_the_session(
    two_indexed_sites, fake_embedder, monkeypatch
):
    a, b = two_indexed_sites
    seen = []

    def record(rankings):
        seen.append(rankings)
        return rrf(rankings)

    monkeypatch.setattr(retrieve, "rrf", record)
    # Row-level security alone would let both queries rank b's pages for a.
    async with tenant_session(b.id) as s:
        assert await search(s, b, "shipping", fake_embedder)
        assert await search(s, a, "shipping", fake_embedder) == []
    by_vector, by_keyword = seen[0]
    assert by_vector and by_keyword
    assert seen[1] == [[], []]


async def test_question_with_tsquery_syntax_does_not_error(indexed_site, fake_embedder):
    questions = ["a & | ! ( ) : *", "'; drop table chunks; --", "???", "the", "🙂", "", "a\x00b"]
    async with tenant_session(indexed_site.id) as s:
        for question in questions:
            await search(s, indexed_site, question, fake_embedder)
        assert await s.scalar(select(func.count()).select_from(Chunk)) == 6


async def test_empty_index_returns_nothing(make_site, fake_embedder):
    site = await make_site()
    assert await find(site, "shipping", fake_embedder) == []


async def test_rerank_keeps_best_six_in_order():
    words = [f"w{i}" for i in range(20)]
    # Passage i shares i words with the question, so the last is the best.
    passages = [passage(" ".join(words[:i])) for i in range(20)]
    kept = await rerank(" ".join(words), passages, FakeReranker(), 20, 6, 0.0)
    assert [p.chunk_id for p in kept] == [p.chunk_id for p in passages[:13:-1]]
    assert [p.score for p in kept] == [19.0, 18.0, 17.0, 16.0, 15.0, 14.0]


async def test_rerank_scores_only_the_first_20():
    passages = [passage(f"text {i}", title="Title", heading_path="Heading") for i in range(30)]
    reranker = RecordingReranker()
    await rerank("question", passages, reranker, 20, 6, 0.0)
    assert reranker.calls == [("question", [f"Title\nHeading\ntext {i}" for i in range(20)])]


async def test_rerank_threshold_can_reject_everything():
    passages = [passage("shipping"), passage("returns")]
    assert await rerank("shipping", passages, FakeReranker(), 20, 6, 2.0) == []


async def test_rerank_threshold_keeps_a_score_that_equals_it():
    passages = [passage("returns"), passage("shipping")]
    kept = await rerank("shipping", passages, FakeReranker(), 20, 6, 1.0)
    assert [p.text for p in kept] == ["shipping"]


async def test_rerank_of_nothing_does_not_call_the_reranker():
    reranker = RecordingReranker()
    assert await rerank("question", [], reranker, 20, 6, 0.0) == []
    assert reranker.calls == []
