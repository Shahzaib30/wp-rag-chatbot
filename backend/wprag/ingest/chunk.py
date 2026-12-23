"""Cut cleaned blocks into overlapping chunks small enough to embed."""

import re
from dataclasses import dataclass
from itertools import groupby

from wprag.ingest.clean import Block

_TOKEN = re.compile(r"\w+|[^\w\s]")
# The lookbehind and possessive quantifiers keep a long run of dots from going quadratic.
_SENTENCE_END = re.compile(r"""(?<![.!?…])[.!?…]++["'”’)\]]*+(?=\s)|[。！？]""")


@dataclass
class Chunk:
    ordinal: int
    heading_path: str
    text: str


def count_tokens(text: str) -> int:
    return len(_TOKEN.findall(text))


def chunk_blocks(blocks: list[Block], max_tokens: int = 400, overlap: int = 60) -> list[Chunk]:
    """Merge neighbouring blocks under the same heading, then split what is too long."""
    if not 0 <= overlap < max_tokens:
        raise ValueError("overlap must be at least 0 and smaller than max_tokens")
    chunks: list[Chunk] = []
    for path, group in groupby(blocks, key=lambda block: block.heading_path):
        for text in _split(" ".join(block.text for block in group), max_tokens, overlap):
            chunks.append(Chunk(len(chunks), " > ".join(path), text))
    return chunks


def _split(text: str, max_tokens: int, overlap: int) -> list[str]:
    spans = [match.span() for match in _TOKEN.finditer(text)]
    sentence_ends = {match.end() for match in _SENTENCE_END.finditer(text)}
    # A sentence break is only used in the later half of a window, so chunks do not get tiny.
    shortest = max(overlap, max_tokens // 2)
    pieces = []
    start = 0
    while start < len(spans):
        end = min(start + max_tokens, len(spans))
        if end < len(spans):
            end = next(
                (i for i in range(end, start + shortest, -1) if spans[i - 1][1] in sentence_ends),
                end,
            )
        pieces.append(text[spans[start][0] : spans[end - 1][1]])
        if end == len(spans):
            break
        start = end - overlap
    return pieces
