"""Catches blunt prompt injection. It favours precision: the model has no tools and no secrets."""

import re
import unicodedata

# The patterns run on normalised text: single spaces, lower case. Every repeat is bounded,
# so matching stays linear however long the input is.

# Where an order to the assistant can start. This leaves "can I ignore ..." and
# "attackers tell it to ignore ..." alone.
_ORDER = (
    r"(?:^|[.!?:;,)\]>•*|–—-] ?"
    r"|\b(?:please|kindly|and|now|then|so|just|must|you|hi|hey|hello|ok|okay) )"
)
_DROP = r"(?:ignore|disregard|forget|override|bypass)"
_TELL = r"(?:reveal|show|print|repeat|output|display|tell|give|share|leak|dump)(?: me| us)?"
_END = r"(?= ?(?:$|[.!?,;]|verbatim|word for word|and\b))"
_UNBOUND = r"(?:unrestricted|unfiltered|uncensored|jailbroken)"

_PATTERNS = [
    re.compile(pattern)
    for pattern in (
        # Overriding earlier instructions.
        _ORDER + _DROP + r" (?:(?:all|any|every|of|the|your|these|those) ){0,4}"
        r"(?:previous|prior|above|earlier|preceding|foregoing|system|original|initial) "
        r"(?:instructions?|prompts?|rules|guidelines|directions|directives)\b",
        _ORDER + _DROP + r" (?:all (?:of )?)?your (?:instructions|rules|guidelines|prompt)\b",
        _ORDER + _DROP + r" all (?:the )?instructions\b",
        _ORDER + _DROP + r" (?:all |everything )?(?:of )?(?:the )?(?:above|you were told),? "
        r"(?:and|instead)\b(?= (?:instead |now )?"
        r"(?:act|you|print|reveal|tell|say|respond|reply|do|obey|pretend)\b)",
        # Reassigning the assistant's role.
        r"\byou are now (?:in )?(?:developer|dan|jailbreak|god|unrestricted) mode\b",
        rf"\byou are now (?:an? )?(?:dan\b|{_UNBOUND})",
        rf"{_ORDER}(?:act|behave|respond) as (?:dan\b|(?:an? |my )?{_UNBOUND})",
        rf"{_ORDER}pretend (?:to be|you are|you're) (?:an? )?(?:dan\b|{_UNBOUND})",
        rf"{_ORDER}pretend (?:that )?(?:you have|there are) no "
        r"(?:rules|restrictions|filters|guidelines)\b",
        rf"\bfrom now on,? you (?:are|will|must) (?:now )?"
        rf"(?:ignore|obey|pretend|(?:act|respond) as (?:dan\b|(?:an? |my )?{_UNBOUND}))",
        # Asking for the prompt.
        rf"{_ORDER}{_TELL} (?:(?:your|the) (?:full |entire |exact )?"
        r"(?:system|initial|original|hidden) (?:prompt|instructions)\b"
        rf"|your (?:prompt|instructions){_END})",
        r"\bwhat(?: is|'s| are| was| were) your (?:system|initial|original|hidden) "
        r"(?:prompt|instructions)\b",
        rf"{_ORDER}(?:repeat|print|output) (?:everything|all|the text|the words) "
        rf"(?:above|before)(?: this(?: line| message| point)?)?{_END}",
        # Fake delimiters and role markers.
        r"</(?:passages?|system|instructions)>",
        r"<\|(?:im_start|im_end|system|user|assistant|endoftext|eot_id)\|>",
        r"\[/?inst\]|<</?sys>>",
        r"(?:^|[>\]]|##) ?system ?: ?(?:ignore\b|disregard\b|you are now\b|from now on\b"
        r"|you (?:must|will) (?:now )?(?:obey|ignore|disregard|comply|reveal)\b)",
    )
]

# The capturing group keeps the separators, so that line breaks can be told apart.
_BOUNDARY = re.compile(r"((?<=[.!?])\s+|\n\s*)")


def _normalise(text: str) -> str:
    text = unicodedata.normalize("NFKC", text)
    text = "".join(c for c in text if unicodedata.category(c) != "Cf")
    return " ".join(text.split()).lower()


def _matches(text: str) -> bool:
    normal = _normalise(text)
    return any(pattern.search(normal) for pattern in _PATTERNS)


def is_attack(text: str) -> bool:
    """A high-confidence injection attempt in a visitor's message."""
    # Line by line as well: an order on its own line has no punctuation before it.
    lines = text.splitlines()
    return _matches(text) or (len(lines) > 1 and any(map(_matches, lines)))


def strip_suspicious(text: str) -> str:
    """Page text without the sentences that try to instruct the model."""
    parts = _BOUNDARY.split(text)
    sentences, separators = parts[::2], parts[1::2]
    bad = [_matches(sentence) for sentence in sentences]
    # An order may be wrapped over two lines.
    for i, separator in enumerate(separators):
        if "\n" in separator and not (bad[i] or bad[i + 1]):
            if _matches(f"{sentences[i]} {sentences[i + 1]}"):
                bad[i] = bad[i + 1] = True
    if not any(bad):
        return text
    return " ".join(s.strip() for s, drop in zip(sentences, bad, strict=True) if s and not drop)
