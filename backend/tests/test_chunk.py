import pytest

from wprag.ingest.chunk import Chunk, TooManyChunks, chunk_blocks, count_tokens
from wprag.ingest.clean import Block


def words(count: int, prefix: str = "w") -> str:
    return " ".join(f"{prefix}{i}" for i in range(count))


def test_count_tokens_counts_words_and_punctuation():
    assert count_tokens("Hello, world!") == 4


def test_short_block_is_one_chunk():
    assert chunk_blocks([Block(("A",), "one two three")]) == [Chunk(0, "A", "one two three")]


def test_long_block_splits_with_overlap():
    source = [f"w{i}" for i in range(1000)]
    chunks = chunk_blocks([Block((), " ".join(source))])
    assert all(count_tokens(c.text) <= 400 for c in chunks)
    assert chunks[0].text.split()[-60:] == chunks[1].text.split()[:60]
    assert [c.ordinal for c in chunks] == list(range(len(chunks)))
    assert set(source) == {w for c in chunks for w in c.text.split()}


def test_small_blocks_under_one_heading_are_merged():
    blocks = [Block(("A", "B"), words(50, p)) for p in "xyz"]
    assert chunk_blocks(blocks) == [Chunk(0, "A > B", " ".join(b.text for b in blocks))]


def test_blocks_under_different_headings_stay_apart():
    blocks = [Block(("A",), "one"), Block(("B",), "two"), Block(("A",), "three")]
    assert chunk_blocks(blocks) == [
        Chunk(0, "A", "one"),
        Chunk(1, "B", "two"),
        Chunk(2, "A", "three"),
    ]


def test_no_headings_at_all():
    chunks = chunk_blocks([Block((), words(900))])
    assert [(c.ordinal, c.heading_path) for c in chunks] == [(0, ""), (1, ""), (2, "")]


def test_single_unbroken_2000_character_word():
    assert chunk_blocks([Block((), "a" * 2000)]) == [Chunk(0, "", "a" * 2000)]


def test_unspaced_text_is_capped_without_loss():
    source = "".join(chr(0x4E00 + i) for i in range(5000))
    chunks = chunk_blocks([Block((), source)])
    assert len(chunks) >= 2
    assert all(len(c.text) <= 4000 for c in chunks)
    assert "".join(c.text for c in chunks) == source
    assert [c.ordinal for c in chunks] == list(range(len(chunks)))


def test_character_cap_splits_on_whitespace():
    source = " ".join(f"{i:03d}" + "a" * 96 for i in range(100))  # 100 long words
    chunks = chunk_blocks([Block((), source)])
    assert all(len(c.text) <= 4000 for c in chunks)
    assert " ".join(c.text for c in chunks) == source


def test_more_chunks_than_the_limit_is_refused():
    blocks = [Block((f"h{i}",), "x") for i in range(4)]
    assert len(chunk_blocks(blocks, max_chunks=4)) == 4
    with pytest.raises(TooManyChunks):
        chunk_blocks(blocks, max_chunks=3)


@pytest.mark.parametrize("text", [words(100), "x" * 20_000], ids=["tokens", "characters"])
def test_one_long_block_over_the_limit_is_refused(text):
    with pytest.raises(TooManyChunks):
        chunk_blocks([Block((), text)], max_tokens=10, overlap=2, max_chunks=3)


def test_default_chunk_limit_is_2000():
    blocks = [Block((f"h{i}",), "x") for i in range(2001)]
    assert len(chunk_blocks(blocks[:2000])) == 2000
    with pytest.raises(TooManyChunks):
        chunk_blocks(blocks)


def test_no_blocks():
    assert chunk_blocks([]) == []


def test_splits_at_sentence_boundary_inside_window():
    # 30 sentences of 25 tokens each: the last boundary within 400 tokens is after sentence 16.
    text = " ".join(words(24, f"s{n}x") + "." for n in range(30))
    chunks = chunk_blocks([Block((), text)])
    assert chunks[0].text.endswith("s15x23.")
    assert count_tokens(chunks[0].text) == 400
    assert all(c.text.endswith(".") for c in chunks)
    assert all(count_tokens(c.text) <= 400 for c in chunks)


def test_decimal_point_is_not_a_sentence_boundary():
    text = words(300) + " 3.5 " + words(300, "v")
    first = chunk_blocks([Block((), text)])[0]
    assert count_tokens(first.text) == 400


def test_early_sentence_boundary_does_not_make_a_tiny_chunk():
    text = words(70) + ". " + words(800, "v")
    assert count_tokens(chunk_blocks([Block((), text)])[0].text) == 400


def test_custom_sizes():
    chunks = chunk_blocks([Block((), words(25))], max_tokens=10, overlap=2)
    assert [c.text.split()[0] for c in chunks] == ["w0", "w8", "w16"]
    assert chunks[-1].text.split()[-1] == "w24"


@pytest.mark.parametrize("max_tokens, overlap", [(10, 10), (10, -1), (0, 0)])
def test_rejects_sizes_that_cannot_advance(max_tokens, overlap):
    with pytest.raises(ValueError):
        chunk_blocks([Block((), "a b c")], max_tokens=max_tokens, overlap=overlap)
