"""Operator endpoints, and the site management they share with the CLI."""

import re
from typing import Annotated
from uuid import UUID

from fastapi import APIRouter, Depends, Path, Response
from pydantic import (
    AfterValidator,
    BaseModel,
    ConfigDict,
    Field,
    StringConstraints,
    ValidationError,
)
from sqlalchemy import func, select

from wprag.auth import require_operator
from wprag.config import get_settings
from wprag.db import system_session
from wprag.errors import ApiError
from wprag.models import ApiKey, Site
from wprag.security.keys import (
    derive_pass_key,
    encrypt,
    generate_api_key,
    hash_secret,
    parse_api_key,
)

MAX_ACTIVE_KEYS = 2
INT_MAX = 2**31 - 1

# The host is a name, an IPv4 address or a bracketed IPv6 address. No user, path or wildcard.
_ORIGIN = re.compile(r"(https?)://([a-z0-9_.-]+|\[[0-9a-f:.]+\])(?::([0-9]{1,5}))?")


def _origin(value: str) -> str:
    """Checks an origin and writes it the way a browser sends it, so it can be compared as is."""
    match = _ORIGIN.fullmatch(value.lower())
    if not match or (match[3] and int(match[3]) > 65535):
        raise ValueError("an origin is http(s)://host or http(s)://host:port and nothing more")
    scheme, host, port = match.groups()
    default = {"http": 80, "https": 443}[scheme]
    return f"{scheme}://{host}" + (f":{int(port)}" if port and int(port) != default else "")


def _no_nul(value: str) -> str:
    if "\x00" in value:  # PostgreSQL cannot store it
        raise ValueError("must not contain NUL characters")
    return value


def text_of(min_length: int, max_length: int):
    constraints = StringConstraints(
        strip_whitespace=True, min_length=min_length, max_length=max_length
    )
    return Annotated[str, constraints, AfterValidator(_no_nul)]


Name = text_of(1, 200)
Language = text_of(2, 10)
DontKnowText = text_of(1, 500)
Origin = Annotated[str, AfterValidator(_origin)]


class NewSite(BaseModel):
    model_config = ConfigDict(extra="forbid")

    name: Name
    allowed_origins: list[Origin] = Field(min_length=1, max_length=20)
    # Left out, these take the database's defaults.
    language: Language | None = None
    dont_know_text: DontKnowText | None = None
    monthly_message_cap: int | None = Field(None, ge=0, le=INT_MAX)
    max_concurrent_chats: int | None = Field(None, ge=1, le=INT_MAX)
    retention_days: int | None = Field(None, ge=1, le=INT_MAX)


def _no_such_site() -> ApiError:
    return ApiError("not_found", "No such site")


async def create_site(name: str, allowed_origins: list[str], **options) -> Site:
    try:
        new = NewSite(name=name, allowed_origins=allowed_origins, **options)
    except ValidationError as error:
        first = error.errors()[0]
        field = ".".join(str(part) for part in first["loc"])
        raise ApiError("invalid_request", f"{field}: {first['msg']}") from None
    site = Site(**new.model_dump(exclude_none=True))
    async with system_session() as s:
        s.add(site)
    return site


async def issue_key(site_id: UUID) -> str:
    key, kid, secret = generate_api_key()
    pass_key = encrypt(derive_pass_key(secret), get_settings().master_key)
    async with system_session() as s:
        # Locking the site makes concurrent requests count the keys one after another.
        if await s.get(Site, site_id, with_for_update=True) is None:
            raise _no_such_site()
        active = await s.scalar(
            select(func.count())
            .select_from(ApiKey)
            .where(ApiKey.site_id == site_id, ApiKey.revoked_at.is_(None))
        )
        if active >= MAX_ACTIVE_KEYS:
            raise ApiError("key_limit", "The site already has two active keys; revoke one first")
        s.add(
            ApiKey(
                kid=kid,
                site_id=site_id,
                secret_hash=hash_secret(secret),
                pass_key_encrypted=pass_key,
            )
        )
    return key


async def revoke_key(site_id: UUID, kid: str) -> None:
    async with system_session() as s:
        row = await s.get(ApiKey, kid)
        if row is None or row.site_id != site_id:
            raise ApiError("not_found", "No such key")
        if row.revoked_at is None:
            row.revoked_at = func.now()


async def delete_site(site_id: UUID) -> None:
    async with system_session() as s:
        site = await s.get(Site, site_id)
        if site is None:
            raise _no_such_site()
        # Every other table references sites with ON DELETE CASCADE.
        await s.delete(site)


router = APIRouter(prefix="/v1/admin/sites", dependencies=[Depends(require_operator)])


@router.post("", status_code=201)
async def post_site(body: NewSite):
    site = await create_site(**body.model_dump(exclude_none=True))
    return {"id": site.id, **{field: getattr(site, field) for field in NewSite.model_fields}}


@router.post("/{site_id}/keys", status_code=201)
async def post_key(site_id: UUID):
    key = await issue_key(site_id)
    return {"key": key, "kid": parse_api_key(key)[0]}


@router.delete("/{site_id}/keys/{kid}", status_code=204, response_class=Response)
async def delete_key(site_id: UUID, kid: Annotated[str, Path(pattern="^[0-9a-f]{12}$")]):
    await revoke_key(site_id, kid)


@router.delete("/{site_id}", status_code=204, response_class=Response)
async def remove_site(site_id: UUID):
    await delete_site(site_id)
