import hmac
import json
import re
from dataclasses import replace
from uuid import UUID, uuid4

import pytest
from conftest import BACKEND

from wprag.errors import STATUS
from wprag.security.keys import derive_pass_key, parse_api_key
from wprag.security.passes import (
    InvalidPass,
    PassClaims,
    b64url,
    b64url_decode,
    read_kid,
    sign_pass,
    verify_pass,
)


@pytest.fixture
def key() -> bytes:
    return b"k" * 32


@pytest.fixture
def claims() -> PassClaims:
    return PassClaims(
        kid="0123456789ab",
        jti=uuid4(),
        vid=uuid4(),
        cid=uuid4(),
        iat=1_800_000_000,
        exp=1_800_000_060,
    )


def _signed(payload: bytes, key: bytes) -> str:
    p = b64url(payload)
    return f"{p}.{b64url(hmac.new(key, p.encode(), 'sha256').digest())}"


def _payload(claims: PassClaims, key: bytes) -> dict:
    return json.loads(b64url_decode(sign_pass(claims, key).split(".")[0]))


def test_pass_wire_format(claims, key):
    token = sign_pass(claims, key)
    p, s = token.split(".")
    assert "=" not in token
    assert b64url_decode(p).decode() == (
        f'{{"kid":"{claims.kid}","jti":"{claims.jti}","vid":"{claims.vid}",'
        f'"cid":"{claims.cid}","iat":{claims.iat},"exp":{claims.exp}}}'
    )
    assert b64url_decode(s) == hmac.new(key, p.encode(), "sha256").digest()


def test_pass_round_trip(claims, key):
    assert verify_pass(sign_pass(claims, key), key, now=claims.iat + 1) == claims


def test_pass_time_limits_are_inclusive(claims, key):
    token = sign_pass(claims, key)
    assert verify_pass(token, key, now=claims.exp) == claims
    assert verify_pass(token, key, now=claims.iat - 30) == claims


def test_pass_expired(claims, key):
    with pytest.raises(InvalidPass):
        verify_pass(sign_pass(claims, key), key, now=claims.exp + 1)


def test_pass_tampered_payload(claims, key):
    p, s = sign_pass(claims, key).split(".")
    forged = b64url(json.dumps({**json.loads(b64url_decode(p)), "vid": str(uuid4())}).encode())
    with pytest.raises(InvalidPass):
        verify_pass(f"{forged}.{s}", key, now=claims.iat)


def test_pass_wrong_key(claims, key):
    with pytest.raises(InvalidPass):
        verify_pass(sign_pass(claims, key), bytes(32), now=claims.iat)


def test_pass_lifetime_over_60_seconds_rejected(claims, key):
    long = replace(claims, exp=claims.iat + 61)
    with pytest.raises(InvalidPass):
        verify_pass(sign_pass(long, key), key, now=claims.iat)


def test_pass_issued_in_future_rejected(claims, key):
    with pytest.raises(InvalidPass):
        verify_pass(sign_pass(claims, key), key, now=claims.iat - 31)


@pytest.mark.parametrize(
    "junk", ["", ".", "a.b.c", "!!!.???", "e30.e30", "é.é", chr(0xD800) + ".a", "a.é"]
)
def test_pass_malformed(junk, key):
    with pytest.raises(InvalidPass):
        verify_pass(junk, key, now=0)


@pytest.mark.parametrize(
    "change",
    [
        {"extra": 1},
        {"kid": 1},
        {"jti": "not-a-uuid"},
        {"vid": 7},
        {"cid": None},
        {"iat": "1800000000"},
        {"iat": True},
        {"exp": 1_800_000_060.0},
    ],
)
def test_pass_signed_but_wrong_claims(claims, key, change):
    token = _signed(json.dumps({**_payload(claims, key), **change}).encode(), key)
    with pytest.raises(InvalidPass):
        verify_pass(token, key, now=claims.iat)


@pytest.mark.parametrize("payload", [b"[]", b"1", b"not json", bytes([255]), b"{}"])
def test_pass_signed_but_not_claims(key, payload):
    with pytest.raises(InvalidPass):
        verify_pass(_signed(payload, key), key, now=0)


def test_read_kid(claims, key):
    assert read_kid(sign_pass(claims, key)) == claims.kid


@pytest.mark.parametrize(
    "junk",
    [
        "",
        "a",
        "é.a",
        "e30.a",
        "W10.a",
        b64url(json.dumps({"kid": 5}).encode()) + ".a",
        b64url(json.dumps({"kid": chr(0) * 12}).encode()) + ".a",
        b64url(b"[" * 100_000) + ".a",
    ],
)
def test_read_kid_rejects_junk(junk):
    assert read_kid(junk) is None


def test_worked_example_in_the_api_reference():
    # The plugin is tested against this example, so the document must match the code.
    blocks = re.findall(r"^```\n(.+)\n```$", (BACKEND / "API.md").read_text(), re.M)
    [key] = [block for block in blocks if parse_api_key(block)]
    [body] = [block for block in blocks if block.startswith("{")]
    [token] = [block for block in blocks if block.startswith("eyJ")]
    kid, secret = parse_api_key(key)
    pass_key = derive_pass_key(secret)
    assert pass_key.hex() in blocks
    claims = json.loads(body)
    assert verify_pass(token, pass_key, claims["iat"]) == PassClaims(
        kid,
        *(UUID(claims[name]) for name in ("jti", "vid", "cid")),
        claims["iat"],
        claims["exp"],
    )
    assert token.split(".")[0] == b64url(body.encode())


def test_api_reference_lists_every_error_code():
    text = (BACKEND / "API.md").read_text()
    table = text.split("## Error codes")[1].split("\n## ")[0]
    listed = dict(re.findall(r"^\| `(\w+)` \| (\d+)", table, re.M))
    assert listed == {code: str(status) for code, status in STATUS.items()}
