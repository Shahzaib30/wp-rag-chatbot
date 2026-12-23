"""Turn a page's rendered HTML into plain text grouped under its headings.

The HTML comes from customer sites and is untrusted. Anything a visitor would not see (hidden
elements, comments, invisible characters) is dropped, so it cannot carry instructions to the
answering model.

It is parsed in a child process with a time and a memory limit. Some small pages make any browser
grade parser build gigabytes of nodes or run for minutes, and this way only that page fails.
"""

import json
import re
import resource
import subprocess
import sys
import unicodedata
from dataclasses import dataclass

from selectolax.lexbor import LexborHTMLParser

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
_NON_ASCII = re.compile(r"[^\x00-\x7f]")
_MAX_HEADING = 200  # characters; every block and chunk under a heading carries a copy of it
_MAX_DEPTH = 512  # levels, counting <html>; what is nested deeper is dropped
_TIMEOUT = 20  # seconds for one page
_MEMORY = 1024**3  # bytes of address space for one page


@dataclass
class Block:
    heading_path: tuple[str, ...]
    text: str


class CleanError(Exception):
    """The page could not be cleaned. The message is a short category and never quotes the page."""


def clean_html(html: str) -> list[Block]:
    """Return the visible text of each heading section, in document order.

    Blocks while the child process runs, so async callers use a thread.
    """
    try:
        child = subprocess.run(
            # -I, and no environment: the parser has no use for the application's secrets.
            [sys.executable, "-I", __file__, str(_MEMORY)],
            # Lone surrogates can arrive through JSON and have no UTF-8 form.
            input=html.encode("utf-8", "ignore"),
            capture_output=True,
            timeout=_TIMEOUT,
            env={},
            check=True,
        )
        result = json.loads(child.stdout)
    except subprocess.TimeoutExpired:
        raise CleanError("timed out") from None
    except Exception as error:
        raise CleanError(f"parser process failed ({type(error).__name__})") from None
    if "error" in result:
        raise CleanError(f"parsing failed ({result['error']})")
    return [Block(tuple(path), text) for path, text in result["blocks"]]


def _child(memory: int) -> None:
    """Read a page from stdin and write its blocks to stdout."""
    resource.setrlimit(resource.RLIMIT_AS, (memory, memory))
    try:
        result = {"blocks": _blocks(sys.stdin.buffer.read().decode())}
        output = json.dumps(result)
    except Exception as error:
        output = json.dumps({"error": type(error).__name__})
    sys.stdout.write(output)


def _blocks(html: str) -> list[tuple[list[str], str]]:
    # Lexbor builds the same tree as a browser, so content stays inside the hidden element that
    # wraps it.
    root = LexborHTMLParser(html).root
    blocks: list[tuple[list[str], str]] = []
    headings: list[tuple[int, str]] = []
    body: list[str] = []
    title: list[str] | None = None  # collects text while inside a heading
    title_level = title_depth = 0

    def flush() -> None:
        text = _normalize("".join(body))
        if text:
            blocks.append(([name for _, name in headings], text))
        body.clear()

    # An explicit stack of (node, depth, closing), so nesting cannot overflow Python's.
    stack = [(root, 1, False)] if root else []
    while stack:
        node, depth, closing = stack.pop()
        parts = body if title is None else title
        tag = node.tag
        if closing:
            if title is not None and depth == title_depth:
                text = _normalize("".join(title))[:_MAX_HEADING]
                while headings and headings[-1][0] >= title_level:
                    headings.pop()
                if text:
                    headings.append((title_level, text))
                title = None
            elif tag in _BREAKING:
                parts.append(" ")
        elif tag == "-text":
            parts.append(node.text_content)
        elif not tag.startswith(("-", "!")):  # comments, doctype
            if tag in _BREAKING:
                parts.append(" ")
            if depth > _MAX_DEPTH or tag in _REMOVED or _is_hidden(node.attributes):
                continue
            if title is None and tag in _HEADINGS:
                flush()
                title, title_level, title_depth = [], _HEADINGS[tag], depth
            stack.append((node, depth, True))
            children = []
            child = node.child
            while child is not None:
                children.append((child, depth + 1, False))
                child = child.next
            stack.extend(reversed(children))
    flush()
    return blocks


def _is_hidden(attributes: dict[str, str | None]) -> bool:
    # An attribute written without a value, such as "hidden", reads as None.
    if "hidden" in attributes or (attributes.get("aria-hidden") or "").strip().lower() == "true":
        return True
    style = _CSS_TOKEN.sub(_simplify_css, attributes.get("style") or "").lower()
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


if __name__ == "__main__":
    _child(int(sys.argv[1]))
