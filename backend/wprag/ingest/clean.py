"""Turn a page's rendered HTML into plain text grouped under its headings.

The HTML comes from customer sites and is untrusted. Anything a visitor would not see (hidden
elements, comments, invisible characters) is dropped, so it cannot carry instructions to the
answering model.
"""

import io
import re
import unicodedata
import warnings
from dataclasses import dataclass

from bs4 import BeautifulSoup, XMLParsedAsHTMLWarning
from bs4.element import PreformattedString, Tag

# A page that starts like XML is still just a page to us.
warnings.filterwarnings("ignore", category=XMLParsedAsHTMLWarning)

_REMOVED = frozenset(
    "aside button footer form header iframe nav noscript "
    "script select style svg template title".split()
)
_HEADINGS = {f"h{level}": level for level in range(1, 7)}
# Tags whose edges separate words. All other tags are inline: "un<b>do</b>" stays one word.
_BREAKING = (
    _REMOVED
    | _HEADINGS.keys()
    | frozenset(
        "address article blockquote body br caption dd details dialog div dl dt fieldset "
        "figcaption figure hr html img li main ol p pre section summary table tbody td tfoot "
        "th thead tr ul".split()
    )
)
# Comments, strings and url(...) are read in one pass, as a browser reads them, so "/*" inside a
# string or URL does not start a comment. Unterminated ones run to where CSS would end them, and
# the possessive quantifiers keep the scan linear.
_CSS_TOKEN = re.compile(
    r"""(?P<comment>/\*.*?(?:\*/|$))
    |(?P<escape>\\.)
    |(?P<quoted>"(?:\\.|[^"\\\n])*+"?|'(?:\\.|[^'\\\n])*+'?|url\(\s*+(?!["'\s])(?:\\.|[^)\\])*+\)?)""",
    re.IGNORECASE | re.DOTALL | re.VERBOSE,
)
_CSS_ZERO = re.compile(r"[+-]?(?:0+(?:\.0*)?|\.0+)(?:[a-z%]+)?")
_SURROGATE = re.compile(f"[{chr(0xD800)}-{chr(0xDFFF)}]")
_NON_ASCII = re.compile(r"[^\x00-\x7f]")
_MAX_HEADING = 200  # characters; every block and chunk under a heading carries a copy of it


@dataclass
class Block:
    heading_path: tuple[str, ...]
    text: str


@dataclass
class _End:
    name: str


def clean_html(html: str) -> list[Block]:
    """Return the visible text of each heading section, in document order."""
    # Lone surrogates can arrive through JSON and would crash the parser.
    # html5lib builds the same tree as a browser, so content stays inside the hidden element that
    # wraps it. Passing a stream stops BeautifulSoup warning that a bare URL "looks like a locator".
    soup = BeautifulSoup(io.StringIO(_SURROGATE.sub("", html)), "html5lib")
    blocks: list[Block] = []
    headings: list[tuple[int, str]] = []
    body: list[str] = []
    title: list[str] | None = None  # collects text while inside a heading
    title_level = 0

    def flush() -> None:
        text = _normalize("".join(body))
        if text:
            blocks.append(Block(tuple(name for _, name in headings), text))
        body.clear()

    # An explicit stack, because untrusted markup can nest deeper than Python can recurse.
    stack: list = [soup]
    while stack:
        node = stack.pop()
        parts = body if title is None else title
        if isinstance(node, _End):
            if title is not None and _HEADINGS.get(node.name) == title_level:
                text = _normalize("".join(title))[:_MAX_HEADING]
                while headings and headings[-1][0] >= title_level:
                    headings.pop()
                if text:
                    headings.append((title_level, text))
                title = None
            elif node.name in _BREAKING:
                parts.append(" ")
        elif isinstance(node, Tag):
            if node.name in _BREAKING:
                parts.append(" ")
            if node.name in _REMOVED or _is_hidden(node):
                continue
            if title is None and node.name in _HEADINGS:
                flush()
                title, title_level = [], _HEADINGS[node.name]
            stack.append(_End(node.name))
            stack.extend(reversed(node.contents))
        elif not isinstance(node, PreformattedString):  # comments, doctype, CDATA
            parts.append(str(node))
    flush()
    return blocks


def _is_hidden(tag: Tag) -> bool:
    if tag.has_attr("hidden") or str(tag.get("aria-hidden", "")).strip().lower() == "true":
        return True
    style = _CSS_TOKEN.sub(_simplify_css, str(tag.get("style", ""))).lower()
    for declaration in style.split(";"):
        name, _, value = declaration.partition(":")
        name, value = name.strip(), value.partition("!")[0].strip()
        if (name, value) in (("display", "none"), ("visibility", "hidden")):
            return True
        if name in ("font-size", "opacity") and _CSS_ZERO.fullmatch(value):
            return True
    return False


def _simplify_css(match: re.Match) -> str:
    """Drop comments and blank out strings, so their contents cannot read as declarations."""
    if match["comment"] is not None:
        return ""
    return "_" if match["quoted"] is not None else match[0]


def _normalize(text: str) -> str:
    """Drop invisible (format and private-use) characters and collapse whitespace."""
    visible = _NON_ASCII.sub(
        lambda m: "" if unicodedata.category(m[0]) in ("Cf", "Co") else m[0], text
    )
    return " ".join(visible.split())
