"""Keeps personal data and secrets out of the logs."""

import logging
import re

# Secrets go first: their digit runs would otherwise be taken for phone or card numbers.
_API_KEY = re.compile(r"wprag_[0-9a-f]{12}_[0-9a-f]+")
_PASS = re.compile(r"eyJ[A-Za-z0-9_-]+\.[A-Za-z0-9_-]{43}")

# The lookbehind stops a long run without an "@" from being rescanned at every character.
# An apostrophe may be inside an address but not start one, so a quoted address keeps its quotes.
# The part before the "@" has at most 64 characters, and the bound keeps the search linear.
_EMAIL = re.compile(r"(?<![\w.%+-])[\w.%+-][\w.%+'-]{0,63}@[\w-]+(?:\.[\w-]+)+")
# ASCII boundaries, so that a number written against non-Latin text is still found.
_DIGIT_RUN = re.compile(r"(?<![A-Za-z0-9_])\d(?:[ -]?\d){12,}(?![A-Za-z0-9_])")
_PHONE = re.compile(r"(?<![A-Za-z0-9_])[+(]{0,2}\d(?:[ ()-]{0,3}\d)+(?![A-Za-z0-9_])")
_ISO_DATE = re.compile(r"(\d{4}-\d{2}-\d{2})")
# The canonical 8-4-4-4-12 form, which is how site and conversation ids are written.
_UUID = re.compile(
    r"(?<![A-Za-z0-9])([0-9A-Fa-f]{8}(?:-[0-9A-Fa-f]{4}){3}-[0-9A-Fa-f]{12})(?![A-Za-z0-9])"
)


def _passes_luhn(digits: str) -> bool:
    total = sum(int(d) for d in digits[-1::-2])
    total += sum(sum(divmod(int(d) * 2, 10)) for d in digits[-2::-2])
    return total % 10 == 0


def _mask_cards(match: re.Match[str]) -> str:
    # A card may sit next to a CVV or another number, and a stretch that takes in a neighbour
    # can pass Luhn by chance. So find every valid stretch of whole groups and mask the union.
    # Even indices are digits, odd are separators.
    parts = re.split(r"([ -])", match[0])
    spans: list[list[int]] = []
    for start in range(0, len(parts), 2):
        # 19 digits are at most 19 groups, which with their separators are 37 parts.
        for end in range(start + 1, min(len(parts), start + 37) + 1, 2):
            digits = "".join(parts[start:end:2])
            if 13 <= len(digits) <= 19 and _passes_luhn(digits):
                if spans and start < spans[-1][1]:
                    spans[-1][1] = max(spans[-1][1], end)
                else:
                    spans.append([start, end])
    # Last first, so that the earlier indices stay good.
    for start, end in reversed(spans):
        parts[start:end] = ["[card]"]
    return "".join(parts)


def _mask_phone(match: re.Match[str]) -> str:
    groups = re.findall(r"\d+", match[0])
    digits = sum(map(len, groups))
    # Over 15 digits in several groups is taken to be numbers side by side, so all of it goes.
    # A single group that long is an identifier.
    return "[phone]" if digits >= 9 and (digits <= 15 or len(groups) > 1) else match[0]


def _mask_numbers(text: str) -> str:
    text = _DIGIT_RUN.sub(_mask_cards, text)
    # Dates sit at the odd indices and are left alone, so "2026-12-01 13:23" is not a phone.
    pieces = _ISO_DATE.split(text)
    pieces[::2] = [_PHONE.sub(_mask_phone, piece) for piece in pieces[::2]]
    return "".join(pieces)


def mask_pii(text: str) -> str:
    text = _EMAIL.sub("[email]", text)
    # UUIDs sit at the odd indices and are left alone: their digit groups are not numbers.
    pieces = _UUID.split(text)
    pieces[::2] = [_mask_numbers(piece) for piece in pieces[::2]]
    return "".join(pieces)


def _mask_all(text: str) -> str:
    return mask_pii(_PASS.sub("[pass]", _API_KEY.sub("[key]", text)))


class MaskingFilter(logging.Filter):
    """Masks the finished message and traceback. Attach to handlers to cover every logger."""

    def filter(self, record: logging.LogRecord) -> bool:
        try:
            message = record.getMessage()
        except Exception:
            message = f"{record.msg} {record.args}"
        record.msg, record.args = _mask_all(message), ()
        if record.exc_info and not record.exc_text:
            record.exc_text = logging.Formatter().formatException(record.exc_info)
        if record.exc_text:
            record.exc_text = _mask_all(record.exc_text)
        if record.stack_info:
            record.stack_info = _mask_all(record.stack_info)
        return True
