"""Operator endpoints, and the site management they share with the CLI."""

import re
from datetime import UTC, date, datetime, timedelta
from typing import Annotated
from uuid import UUID

from fastapi import APIRouter, Depends, Path, Query, Response
from pydantic import (
    AfterValidator,
    AwareDatetime,
    BaseModel,
    ConfigDict,
    Field,
    StringConstraints,
    ValidationError,
    model_validator,
)
from sqlalchemy import Text, cast, func, select, update
from sqlalchemy.dialects.postgresql import ARRAY, aggregate_order_by

from wprag.api.body import SMALL_BODY, body_of
from wprag.api.conversations import ConversationId, read_conversation
from wprag.auth import require_operator
from wprag.config import get_settings
from wprag.db import system_session, tenant_session
from wprag.errors import ApiError
from wprag.models import ApiKey, Conversation, Message, Site, UsageDaily
from wprag.security.keys import (
    derive_pass_key,
    encrypt,
    generate_api_key,
    hash_secret,
    parse_api_key,
)

MAX_ACTIVE_KEYS = 2
INT_MAX = 2**31 - 1
USAGE_DAYS = 30
MAX_USAGE_DAYS = 366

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


Origins = Annotated[list[Origin], Field(min_length=1, max_length=20)]


class _SiteOptions(BaseModel):
    model_config = ConfigDict(extra="forbid")

    language: Language | None = None
    dont_know_text: DontKnowText | None = None
    monthly_message_cap: int | None = Field(None, ge=0, le=INT_MAX)
    max_concurrent_chats: int | None = Field(None, ge=1, le=INT_MAX)
    retention_days: int | None = Field(None, ge=1, le=INT_MAX)


class NewSite(_SiteOptions):
    """Options left out take the database's defaults."""

    name: Name
    allowed_origins: Origins


class SiteChanges(_SiteOptions):
    """What is left out stays as it is."""

    name: Name | None = None
    allowed_origins: Origins | None = None

    @model_validator(mode="after")
    def at_least_one(self):
        if not self.model_dump(exclude_none=True):
            raise ValueError("send at least one field to change")
        return self


SITE_FIELDS = (
    "name",
    "allowed_origins",
    "language",
    "dont_know_text",
    "monthly_message_cap",
    "max_concurrent_chats",
    "retention_days",
)


def _checked(model: type[BaseModel], values: dict) -> dict:
    """The values that were given, for callers that do not come through a route."""
    try:
        return model(**values).model_dump(exclude_none=True)
    except ValidationError as error:
        first = error.errors()[0]
        field = ".".join(str(part) for part in first["loc"])
        raise ApiError("invalid_request", f"{field}: {first['msg']}".lstrip(": ")) from None


def _no_such_site() -> ApiError:
    return ApiError("not_found", "No such site")


async def create_site(name: str, allowed_origins: list[str], **options) -> Site:
    site = Site(**_checked(NewSite, {"name": name, "allowed_origins": allowed_origins, **options}))
    async with system_session() as s:
        s.add(site)
    return site


async def update_site(site_id: UUID, **changes) -> Site:
    """Changes the fields given, and returns the site as it then is."""
    values = _checked(SiteChanges, changes)
    async with system_session() as s:
        site = await s.scalar(
            update(Site).where(Site.id == site_id).values(**values).returning(Site)
        )
    if site is None:
        raise _no_such_site()
    return site


async def list_sites() -> list[dict]:
    """Every site with the ids of its active keys, oldest first."""
    keys = func.array_agg(aggregate_order_by(ApiKey.kid, ApiKey.created_at, ApiKey.kid))
    active_keys = (
        select(func.coalesce(keys, cast([], ARRAY(Text))))
        .where(ApiKey.site_id == Site.id, ApiKey.revoked_at.is_(None))
        .scalar_subquery()
    )
    async with system_session() as s:
        sites = await s.execute(
            select(
                Site.id,
                Site.name,
                Site.allowed_origins,
                Site.created_at,
                active_keys.label("active_keys"),
            ).order_by(Site.created_at, Site.id)
        )
    return [dict(site) for site in sites.mappings()]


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


def _described(site: Site) -> dict:
    return {"id": site.id, **{field: getattr(site, field) for field in SITE_FIELDS}}


@router.get("")
async def get_sites():
    return {"sites": await list_sites()}


@router.post("", status_code=201)
async def post_site(body: Annotated[NewSite, body_of(NewSite, require_operator, SMALL_BODY)]):
    return _described(await create_site(**body.model_dump(exclude_none=True)))


@router.patch("/{site_id}")
async def patch_site(
    site_id: UUID,
    body: Annotated[SiteChanges, body_of(SiteChanges, require_operator, SMALL_BODY)],
):
    return _described(await update_site(site_id, **body.model_dump(exclude_none=True)))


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


async def _existing_site(site_id: UUID) -> UUID:
    """The site in the path. A report opens a session for it only once it is known to exist."""
    async with system_session() as s:
        if await s.get(Site, site_id) is None:
            raise _no_such_site()
    return site_id


ExistingSite = Annotated[UUID, Depends(_existing_site)]


@router.get("/{site_id}/usage")
async def get_usage(
    site_id: ExistingSite,
    first: Annotated[date | None, Query(alias="from")] = None,
    last: Annotated[date | None, Query(alias="to")] = None,
):
    """What the site used each day, both ends included. Days are in UTC, as they are counted."""
    last = last or datetime.now(UTC).date()
    if first is None:
        # No date is earlier than date.min.
        first = last - min(timedelta(days=USAGE_DAYS - 1), last - date.min)
    if not 0 <= (last - first).days < MAX_USAGE_DAYS:
        raise ApiError(
            "invalid_request",
            f"from must not be after to, and at most {MAX_USAGE_DAYS} days may be asked for",
        )
    async with tenant_session(site_id) as s:
        days = await s.execute(
            select(
                UsageDaily.day,
                UsageDaily.messages,
                UsageDaily.input_tokens,
                UsageDaily.output_tokens,
                UsageDaily.unanswered,
            )
            .where(UsageDaily.site_id == site_id, UsageDaily.day.between(first, last))
            .order_by(UsageDaily.day)
        )
    return {"days": [dict(row) for row in days.mappings()]}


@router.get("/{site_id}/conversations")
async def list_conversations(
    site_id: ExistingSite,
    limit: Annotated[int, Query(ge=1, le=200)] = 50,
    before: AwareDatetime | None = None,
):
    """The newest first. next_before, sent back as before, gets the ones that follow."""
    message_count = (
        select(func.count())
        .where(Message.site_id == site_id, Message.conversation_id == Conversation.id)
        .scalar_subquery()
    )
    query = (
        select(
            Conversation.external_id.label("id"),
            Conversation.created_at,
            Conversation.last_message_at,
            message_count.label("message_count"),
        )
        .where(Conversation.site_id == site_id)
        .order_by(Conversation.last_message_at.desc(), Conversation.external_id)
        .limit(limit + 1)  # one more, to know whether any remain
    )
    if before is not None:
        query = query.where(Conversation.last_message_at < before)
    async with tenant_session(site_id) as s:
        rows = [dict(row) for row in (await s.execute(query)).mappings()]
    page = rows[:limit]
    return {
        "conversations": page,
        "next_before": page[-1]["last_message_at"] if len(rows) > limit else None,
    }


@router.get("/{site_id}/conversations/{conversation_id}")
async def get_conversation(site_id: ExistingSite, conversation_id: ConversationId):
    return await read_conversation(site_id, conversation_id)
