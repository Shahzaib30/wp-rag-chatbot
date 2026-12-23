"""Who is calling: a site, by its API key, or the operator, by the operator token."""

import hmac
from dataclasses import dataclass

from fastapi import Request

from wprag.db import system_session
from wprag.errors import ApiError
from wprag.models import ApiKey, Site
from wprag.security.keys import hash_secret, parse_api_key


@dataclass(frozen=True)
class SiteContext:
    site: Site
    kid: str


def _bearer(request: Request) -> str:
    scheme, _, token = request.headers.get("authorization", "").partition(" ")
    return token if scheme.lower() == "bearer" else ""


def _invalid_key() -> ApiError:
    # One answer for every failure, so it tells a guesser nothing.
    return ApiError("invalid_key", "Missing or invalid key")


async def require_api_key(request: Request) -> SiteContext:
    parsed = parse_api_key(_bearer(request))
    if parsed is None:
        raise _invalid_key()
    kid, secret = parsed
    async with system_session() as s:
        row = await s.get(ApiKey, kid)
        # An unknown kid is compared too, so it takes as long as a wrong secret.
        stored = row.secret_hash if row else hash_secret("")
        matches = hmac.compare_digest(hash_secret(secret), stored)
        if row is None or not matches or row.revoked_at is not None:
            raise _invalid_key()
        site = await s.get(Site, row.site_id)
    if site is None:  # deleted since the key was read
        raise _invalid_key()
    request.state.site_id = site.id
    return SiteContext(site, kid)


async def require_operator(request: Request) -> None:
    expected = request.app.state.settings.operator_token
    # Bytes, because compare_digest refuses non-ASCII strings. An unset token admits nobody.
    if not expected or not hmac.compare_digest(_bearer(request).encode(), expected.encode()):
        raise _invalid_key()
