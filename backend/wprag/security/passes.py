"""Short-lived chat passes: `<payload>.<signature>`, always signed with HMAC-SHA256."""

import base64
import hmac
import json
import re
from dataclasses import asdict, dataclass, fields
from uuid import UUID

MAX_LIFETIME = 60
CLOCK_SKEW = 30

_KID = re.compile(r"[0-9a-f]{12}")


class InvalidPass(Exception):
    pass


@dataclass(frozen=True)
class PassClaims:
    kid: str
    jti: UUID
    vid: UUID
    cid: UUID
    iat: int
    exp: int


def b64url(data: bytes) -> str:
    return base64.urlsafe_b64encode(data).rstrip(b"=").decode("ascii")


def b64url_decode(text: str) -> bytes:
    return base64.urlsafe_b64decode(text + "=" * (-len(text) % 4))


def _signature(payload: str, pass_key: bytes) -> str:
    return b64url(hmac.new(pass_key, payload.encode("ascii"), "sha256").digest())


def sign_pass(claims: PassClaims, pass_key: bytes) -> str:
    body = json.dumps(asdict(claims), separators=(",", ":"), default=str)
    payload = b64url(body.encode())
    return f"{payload}.{_signature(payload, pass_key)}"


def read_kid(token: str) -> str | None:
    """The unverified key id, good only for finding the key to verify the pass with."""
    try:
        kid = json.loads(b64url_decode(token.split(".")[0]))["kid"]
    except (ValueError, KeyError, TypeError, RecursionError):
        return None
    return kid if isinstance(kid, str) and _KID.fullmatch(kid) else None


def verify_pass(token: str, pass_key: bytes, now: int) -> PassClaims:
    parts = token.split(".")
    if len(parts) != 2 or not token.isascii():
        raise InvalidPass("malformed")
    payload, signature = parts
    if not hmac.compare_digest(signature, _signature(payload, pass_key)):
        raise InvalidPass("bad signature")
    claims = _parse_claims(payload)
    if claims.exp - claims.iat > MAX_LIFETIME:
        raise InvalidPass("lifetime too long")
    if claims.iat > now + CLOCK_SKEW:
        raise InvalidPass("issued in the future")
    if now > claims.exp:
        raise InvalidPass("expired")
    return claims


def _parse_claims(payload: str) -> PassClaims:
    try:
        data = json.loads(b64url_decode(payload))
    except (ValueError, RecursionError):
        raise InvalidPass("unreadable payload") from None
    if not isinstance(data, dict) or data.keys() != {f.name for f in fields(PassClaims)}:
        raise InvalidPass("wrong fields")
    # `type` rather than `isinstance`: true and false must not pass as integers.
    if any(type(data[name]) is not str for name in ("kid", "jti", "vid", "cid")) or any(
        type(data[name]) is not int for name in ("iat", "exp")
    ):
        raise InvalidPass("wrong types")
    try:
        ids = {name: UUID(data[name]) for name in ("jti", "vid", "cid")}
    except ValueError:
        raise InvalidPass("bad id") from None
    return PassClaims(**{**data, **ids})
