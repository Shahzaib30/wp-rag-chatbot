import hashlib
import hmac
import re

import pytest
from cryptography.fernet import Fernet, InvalidToken

from wprag.security.keys import (
    decrypt,
    derive_pass_key,
    encrypt,
    generate_api_key,
    hash_secret,
    parse_api_key,
)


def test_key_round_trip():
    full, kid, secret = generate_api_key()
    assert re.fullmatch(r"wprag_[0-9a-f]{12}_[0-9a-f]{64}", full)
    assert parse_api_key(full) == (kid, secret)


@pytest.mark.parametrize(
    "bad",
    [
        "",
        "wprag_",
        "wprag_abc_def",
        "WPRAG_" + "a" * 12 + "_" + "b" * 64,
        "wprag_" + "a" * 12 + "_" + "b" * 64 + chr(10),
        "x" * 5000,
    ],
)
def test_parse_rejects(bad):
    assert parse_api_key(bad) is None


def test_hash_secret_is_sha256_hex():
    assert hash_secret("abc") == hashlib.sha256(b"abc").hexdigest()


def test_pass_key_is_fixed_vector():
    expected = hmac.new(b"00" * 32, b"chat-pass-v1", "sha256").hexdigest()
    assert derive_pass_key("00" * 32).hex() == expected


def test_encrypt_round_trip_and_wrong_key():
    k1, k2 = Fernet.generate_key().decode(), Fernet.generate_key().decode()
    assert decrypt(encrypt(b"x", k1), k1) == b"x"
    with pytest.raises(InvalidToken):
        decrypt(encrypt(b"x", k1), k2)
