import logging
import time
from uuid import uuid4

import pytest

from wprag.security.keys import generate_api_key
from wprag.security.masking import MaskingFilter, mask_pii
from wprag.security.passes import PassClaims, sign_pass


@pytest.fixture
def log():
    logger = logging.getLogger("wprag.test")
    mask = MaskingFilter()
    logger.addFilter(mask)
    yield logger
    logger.removeFilter(mask)


def test_mask_pii():
    assert mask_pii("mail me at jo.doe+x@example.co.uk") == "mail me at [email]"
    assert mask_pii("call +44 20 7946 0958 today") == "call [phone] today"
    assert mask_pii("card 4111 1111 1111 1111") == "card [card]"
    assert mask_pii("open 9-5, 3 to 5 days") == "open 9-5, 3 to 5 days"
    assert mask_pii("order #48213 from 2026-12-01") == "order #48213 from 2026-12-01"


@pytest.mark.parametrize(
    ("text", "masked"),
    [
        ("(020) 7946-0958.", "[phone]."),
        ("write 'o'brien@example.com' now", "write '[email]' now"),
        ("tel:+442079460958", "tel:[phone]"),
        ("電話09012345678です", "電話[phone]です"),
        ("4111-1111-1111-1111", "[card]"),
        ("4111111111111111 123", "[card] 123"),
        ("12 4111 1111 1111 1111", "12 [card]"),
        # "12 ... 1886" passes Luhn by chance and overlaps the card, so both are masked as one.
        ("12 4382 9517 1886 6936", "[card]"),
        ("07946095800 07946095801", "[phone]"),
        ("ring 07946 095800 1234567", "ring [phone]"),
        ("on 2026-12-01 ring 07946 095800", "on 2026-12-01 ring [phone]"),
        ("at 2026-12-01 13:23:25", "at 2026-12-01 13:23:25"),
        ("id 12345678", "id 12345678"),
        ("ref 1234567890123456", "ref 1234567890123456"),
    ],
)
def test_mask_pii_edges(text, masked):
    assert mask_pii(text) == masked


@pytest.mark.parametrize(
    "text",
    [
        # All-digit groups read as a phone number.
        "site=419def82-2154-4354-a5f9-123456789012",
        # All digits throughout, with stretches that pass Luhn like a card.
        "DELETE /v1/admin/sites/00000000-4111-4111-8111-111111111111 204",
        "site=12345678-1234-4234-8234-123456789012",
        "ID 12345678-1234-4234-8234-ABCDEF123456",
    ],
)
def test_mask_pii_leaves_uuids_alone(text):
    assert mask_pii(text) == text


def test_mask_pii_still_masks_around_a_uuid():
    uuid = "12345678-1234-4234-8234-123456789012"
    assert mask_pii(f"4111111111111111 {uuid} +44 20 7946 0958") == f"[card] {uuid} [phone]"


@pytest.mark.parametrize("unit", ["a'", "a@", "a@b", "a.", "a'b@c-"])
def test_long_adversarial_text_is_masked_quickly(unit):
    text = (unit * 64_000)[:64_000]
    start = time.perf_counter()
    mask_pii(text)
    assert time.perf_counter() - start < 0.2


def test_longest_valid_local_part_is_masked():
    assert mask_pii(f"{'x' * 64}@example.com") == "[email]"


def test_logging_filter_masks_secrets(caplog, log):
    full, _, _ = generate_api_key()
    log.warning("key %s from a@b.com", full)
    assert full not in caplog.text and "a@b.com" not in caplog.text and "[key]" in caplog.text


def test_logging_filter_masks_passes(caplog, log):
    claims = PassClaims("0123456789ab", uuid4(), uuid4(), uuid4(), 100, 160)
    token = sign_pass(claims, b"k" * 32)
    log.warning("pass %(token)s", {"token": token})
    assert caplog.messages == ["pass [pass]"]


def test_logging_filter_masks_tracebacks(caplog, log):
    full, _, _ = generate_api_key()
    try:
        raise ValueError(f"bad key {full} from a@b.com")
    except ValueError:
        log.exception("failed")
    assert "ValueError: bad key [key] from [email]" in caplog.text
    assert full not in caplog.text and "a@b.com" not in caplog.text


def test_logging_filter_survives_bad_arguments(caplog, log):
    log.warning("count %d", "a@b.com")
    assert caplog.messages == ["count %d ('[email]',)"]
