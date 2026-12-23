"""Keeps personal data and secrets out of the logs."""

import logging
import re

# Secrets go first: their digit runs would otherwise be taken for phone or card numbers.
_API_KEY = re.compile(r"wprag_[0-9a-f]{12}_[0-9a-f]+")
_PASS = re.compile(r"eyJ[A-Za-z0-9_-]+\.[A-Za-z0-9_-]{43}")

# The lookbehind stops a long run without an "@" from being rescanned at every character.
# An apostrophe may be inside an address but not start one, so a quoted address keeps its quotes.
_EMAIL = re.compile(r"(?<![\w.%+-])[\w.%+-][\w.%+'-]*@[\w-]+(?:\.[\w-]+)+")
# ASCII boundaries, so that a number written against non-Latin text is still found.
_DIGIT_RUN = re.compile(r"(?<![A-Za-z0-9_])\d(?:[ -]?\d){12,}(?![A-Za-z0-9_])")
_PHONE = re.compile(r"(?<![A-Za-z0-9_])[+(]{0,2}\d(?:[ ()-]{0,3}\d)+(?![A-Za-z0-9_])")
_ISO_DATE = re.compile(r"(\d{4}-\d{2}-\d{2})")


def _passes_luhn(digits: str) -> bool:
    total = sum(int(d) for d in digits[-1::-2])
    total += sum(sum(divmod(int(d) * 2, 10)) for d in digits[-2::-2])
    return total % 10 == 0


def _mask_cards(match: re.Match[str]) -> str:
    # A card may be followed by its CVV or preceded by another number, so try every
    # stretch of whole groups, longest first. Even indices are digits, odd are separators.
    parts = re.split(r"([ -])", match[0])
    start = 0
    while start < len(parts):
        for end in range(min(len(parts), start + 37), start, -2):
            digits = "".join(parts[start:end:2])
            if 13 <= len(digits) <= 19 and _passes_luhn(digits):
                parts[start:end] = ["[card]"]
                break
        start += 2
    return "".join(parts)


def _mask_phone(match: re.Match[str]) -> str:
    return "[phone]" if 9 <= sum(c.isdigit() for c in match[0]) <= 15 else match[0]


def mask_pii(text: str) -> str:
    text = _EMAIL.sub("[email]", text)
    text = _DIGIT_RUN.sub(_mask_cards, text)
    # Dates sit at the odd indices and are left alone, so "2026-12-01 13:23" is not a phone.
    pieces = _ISO_DATE.split(text)
    pieces[::2] = [_PHONE.sub(_mask_phone, piece) for piece in pieces[::2]]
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
