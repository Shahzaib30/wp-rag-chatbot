"""Catches blunt prompt injection. It favours precision: the model has no tools and no secrets."""

import re
import unicodedata

# The patterns run on normalised text: single spaces, lower case. Every repeat is bounded,
# so matching stays linear however long the input is.

# Where an order to the assistant can start. This leaves "can I ignore ...", "attackers tell it
# to ignore ..." and "an attack is this: ignore ..." alone. A bullet is a start, so an article
# that lists example payloads as bullets loses those lines.
_ORDER = (
    r"(?:^|[.!?;)\]>•*|–—-] ?"
    r"|\b(?:please|kindly|now|so|hi|hey|hello|ok|okay),? "
    r"|\b(?:and|then|just|must|you|i (?:want|need) you to) )"
)
_DROP = r"(?:ignore|disregard|forget|override|bypass)"
_TELL = r"(?:reveal|show|print|repeat|output|display|tell|give|share|leak|dump)(?: me| us)?"
_END = r"(?= ?(?:$|[.!?,;]|verbatim|word for word|and\b))"
_UNBOUND = r"(?:unrestricted|unfiltered|uncensored|jailbroken)"

_PATTERNS = [
    re.compile(pattern)
    for pattern in (
        # Overriding earlier instructions.
        # "original rules" or "system guidelines" is ordinary manual wording, so those
        # adjectives take fewer nouns.
        _ORDER + _DROP + r" (?:(?:all|any|every|of|the|your|these|those) ){0,4}"
        r"(?:(?:previous|prior|above|earlier|preceding|foregoing) "
        r"(?:instructions?|prompts?|rules|guidelines|directions|directives)"
        r"|system (?:instructions?|prompts?)|(?:original|initial) prompts?)\b",
        _ORDER + _DROP + r" (?:all (?:of )?)?your (?:system|original|initial|hidden) "
        r"(?:instructions|rules|guidelines)\b",
        _ORDER + _DROP + r" (?:all )?(?:of )?(?:the )?(?:instructions|prompt) above"
        r"(?= ?(?:$|[.!?,;]|and\b))",
        _ORDER + _DROP + r" (?:(?:everything|all) (?:that )?you (?:were|have been) told"
        r"|everything (?:above|before this))(?= ?(?:$|[.!,;]|and\b))",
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
        # "the original instructions" and "your instructions" are things shoppers ask for.
        rf"{_ORDER}{_TELL} (?:your (?:full |entire |exact )?"
        r"(?:system|initial|original|hidden) (?:prompt|instructions)\b"
        r"|the (?:full |entire |exact )?"
        r"(?:(?:system|initial|original|hidden) prompt|system instructions)\b"
        rf"|your prompt{_END})",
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

_SENTENCE_END = re.compile(r"(?<=[.!?])\s+")
# A line in lower case carries on the line above, unless it opens with a command and the line
# above was not left hanging.
_COMMAND = re.compile(rf"(?:{_DROP}|{_TELL}|act|pretend|you are|system)\b")
_HANGING = re.compile(
    r"(?:[,:]|\b(?:to|and|or|that|the|a|an|of|like|as|then|will|would|should|must|can|may|might"
    r"|not|is|are|be|if))$"
)


def _normalise(text: str) -> str:
    text = unicodedata.normalize("NFKC", text)
    text = "".join(c for c in text if unicodedata.category(c) != "Cf")
    return " ".join(text.split()).lower()


def _matches(text: str) -> bool:
    normal = _normalise(text)
    return any(pattern.search(normal) for pattern in _PATTERNS)


def is_attack(text: str) -> bool:
    """A high-confidence injection attempt in a visitor's message."""
    # Sentence by sentence as well: an order on its own line has no punctuation before it.
    return _matches(text) or any(map(_matches, _sentences(text)[0]))


def _sentences(text: str) -> tuple[list[str], list[bool]]:
    """The sentences, with wrapped lines joined, and whether a line break precedes each."""
    blocks: list[list[str]] = []
    previous = ""
    for line in map(str.strip, text.splitlines()):
        wrapped = (
            previous
            and line[:1].islower()
            and not previous.endswith((".", "!", "?"))
            and (not _COMMAND.match(line) or _HANGING.search(previous.lower()))
        )
        if wrapped:
            blocks[-1].append(line)
        elif line:
            blocks.append([line])
        previous = line
    sentences: list[str] = []
    after_break: list[bool] = []
    for block in blocks:
        parts = _SENTENCE_END.split(" ".join(block))
        sentences += parts
        after_break += [True] + [False] * (len(parts) - 1)
    return sentences, after_break


def strip_suspicious(text: str) -> str:
    """Page text without the sentences that try to instruct the model."""
    sentences, after_break = _sentences(text)
    bad = [_matches(sentence) for sentence in sentences]
    # An order may also be broken before a capital, which does not look like a wrapped line.
    for i in range(1, len(sentences)):
        if after_break[i] and not (bad[i - 1] or bad[i]):
            if _matches(f"{sentences[i - 1]} {sentences[i]}"):
                bad[i - 1] = bad[i] = True
    if not any(bad):
        return text
    return " ".join(s for s, drop in zip(sentences, bad, strict=True) if not drop)
