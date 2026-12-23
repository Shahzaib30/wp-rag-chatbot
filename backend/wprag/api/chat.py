"""The endpoint visitors' browsers call: one message in, a stream of events out."""

import asyncio
import json
import logging
import time
from collections.abc import AsyncIterator
from datetime import UTC, date, datetime
from uuid import UUID

from fastapi import APIRouter, Request, Response
from fastapi.responses import StreamingResponse
from pydantic import TypeAdapter
from sqlalchemy import func, select
from sqlalchemy.dialects.postgresql import insert

from wprag.api.admin import Origin
from wprag.api.body import read_limited
from wprag.chat.graph import HISTORY_MESSAGES, ChatDeps, ChatResult, Event, run_chat
from wprag.chat.sse import encode, with_heartbeats
from wprag.db import system_session, tenant_session
from wprag.errors import ApiError
from wprag.limits import month_messages, record_usage, refund_message, take_message
from wprag.llm.provider import ModelError
from wprag.models import ApiKey, Conversation, Message, Site, UsedPass
from wprag.security.keys import decrypt
from wprag.security.masking import mask_pii
from wprag.security.passes import InvalidPass, PassClaims, read_kid, verify_pass

MAX_BODY_BYTES = 16 * 1024

router = APIRouter(prefix="/v1")
logger = logging.getLogger("wprag.api")

_origin = TypeAdapter(Origin)


def _parse(body: bytes) -> tuple[str, str]:
    # Not a pydantic model: its parser refuses the lone surrogates that _storable drops.
    try:
        data = json.loads(body)
    except (ValueError, RecursionError):
        data = None
    if isinstance(data, dict):
        token, message = data.get("pass"), data.get("message")
        if isinstance(token, str) and isinstance(message, str):
            return token, message
    raise ApiError("invalid_request", "The body must be JSON with a pass and a message")


async def _check_pass(token: str, master_key: str) -> tuple[Site, PassClaims]:
    # One answer for every failure, so it tells a guesser nothing.
    refused = ApiError("invalid_pass", "Missing or invalid pass")
    kid = read_kid(token)
    if kid is None:
        raise refused
    async with system_session() as s:
        found = await s.execute(
            select(Site, ApiKey.pass_key_encrypted)
            .join(ApiKey, ApiKey.site_id == Site.id)
            .where(ApiKey.kid == kid, ApiKey.revoked_at.is_(None))
        )
        row = found.one_or_none()
    if row is None:
        raise refused
    site, pass_key = row
    try:
        return site, verify_pass(token, decrypt(pass_key, master_key), int(time.time()))
    except InvalidPass:
        raise refused from None


def _readable_by(origin: str) -> dict[str, str]:
    """The headers that let a page of this origin read the response."""
    return {"Access-Control-Allow-Origin": origin, "Vary": "Origin"}


def _check_origin(origin: str, site: Site) -> None:
    try:
        allowed = _origin.validate_python(origin) in site.allowed_origins
    except ValueError:  # none, or "null"
        allowed = False
    if not allowed:
        raise ApiError("origin_not_allowed", "Chat is not allowed from this origin")


def _storable(text: str) -> str:
    """Drops what PostgreSQL cannot store: NUL characters and lone surrogates."""
    return text.replace("\x00", "").encode("utf-8", "ignore").decode("utf-8")


def _check_message(message: str, max_chars: int) -> str:
    """The message with personal data masked. Nothing after this sees the original."""
    message = _storable(message).strip()
    if not message:
        raise ApiError("invalid_request", "The message is empty")
    if len(message) > max_chars:
        raise ApiError("message_too_long", f"A message may be at most {max_chars} characters")
    return mask_pii(message)


def _not_yours() -> ApiError:
    return ApiError("forbidden", "This conversation belongs to another visitor")


def _cap_reached() -> ApiError:
    return ApiError("quota_exceeded", "This site has used up its messages for this month")


async def _check_conversation_and_cap(site: Site, claims: PassClaims) -> None:
    """Refuses early what _store_question would refuse, before a slot is taken."""
    async with tenant_session(site.id) as s:
        owner = await s.scalar(
            select(Conversation.visitor_id).where(
                Conversation.site_id == site.id, Conversation.external_id == claims.cid
            )
        )
        if owner is not None and owner != claims.vid:
            raise _not_yours()
        if await month_messages(s, site.id) >= site.monthly_message_cap:
            raise _cap_reached()


async def _store_question(
    site: Site, claims: PassClaims, question: str
) -> tuple[Message, list[dict], date]:
    """Uses up the pass, counts the message and stores it, or does none of these.

    Returns the message, the ones before it, and the day it was counted for.
    """
    async with tenant_session(site.id) as s:
        counted_on = await take_message(s, site.id)
        if counted_on is None:
            raise _cap_reached()
        # Updates nothing if another visitor started the conversation since it was checked.
        conversation_id = await s.scalar(
            insert(Conversation)
            .values(site_id=site.id, external_id=claims.cid, visitor_id=claims.vid)
            .on_conflict_do_update(
                index_elements=[Conversation.site_id, Conversation.external_id],
                set_={"last_message_at": func.now()},
                where=Conversation.visitor_id == claims.vid,
            )
            .returning(Conversation.id)
        )
        if conversation_id is None:
            raise _not_yours()
        # Waits for another request using the same pass, and inserts nothing if that one commits.
        recorded = await s.scalar(
            insert(UsedPass)
            .values(
                site_id=site.id,
                jti=claims.jti,
                expires_at=datetime.fromtimestamp(claims.exp, UTC),
            )
            .on_conflict_do_nothing()
            .returning(UsedPass.jti)
        )
        if recorded is None:
            raise ApiError("pass_used", "This pass has already been used")
        latest = await s.execute(
            select(Message.role, Message.content)
            .where(Message.site_id == site.id, Message.conversation_id == conversation_id)
            .order_by(Message.created_at.desc())
            .limit(HISTORY_MESSAGES)
        )
        history = [dict(row) for row in latest.mappings()][::-1]
        message = Message(
            site_id=site.id, conversation_id=conversation_id, role="user", content=question
        )
        s.add(message)
    return message, history, counted_on


async def _store_answer(
    site: Site, conversation_id: UUID, counted_on: date, result: ChatResult
) -> None:
    async with tenant_session(site.id) as s:
        s.add(
            Message(
                site_id=site.id,
                conversation_id=conversation_id,
                role="assistant",
                content=_storable(result.text),
                sources=result.sources,
                answered=result.answered,
            )
        )
        await record_usage(s, site.id, counted_on, result.usage, result.answered)


async def _refund(site: Site, counted_on: date) -> None:
    # The visitor must hear of the first failure even if this one follows from it.
    try:
        async with tenant_session(site.id) as s:
            await refund_message(s, site.id, counted_on)
    except Exception as error:
        logger.error("refund failed site=%s: %s", site.id, type(error).__name__)


async def _answer(
    site: Site,
    question: Message,
    history: list[dict],
    counted_on: date,
    deps: ChatDeps,
    queue: asyncio.Queue,
) -> None:
    """Puts the encoded events of one answer on the queue, then None.

    A failure refunds the message. A visitor who leaves cancels this, and gets no refund.
    """

    async def emit(event: Event) -> None:
        queue.put_nowait(encode(event))

    try:
        result = await run_chat(site, question.content, history, deps, emit)
        await _store_answer(site, question.conversation_id, counted_on, result)
        await emit(Event("done", {}))
    except ModelError as error:
        logger.warning("model unavailable site=%s: %s", site.id, error)
        await _refund(site, counted_on)
        text = "The assistant is unavailable right now"
        await emit(Event("error", {"code": "model_unavailable", "message": text}))
    except Exception as error:
        # The exception's message is left out: it can quote what a visitor typed.
        logger.error("chat failed site=%s: %s", site.id, type(error).__name__)
        await _refund(site, counted_on)
        text = "Something went wrong"
        await emit(Event("error", {"code": "internal_error", "message": text}))
    finally:
        # Also when something inside was cancelled, or the visitor would get heartbeats for ever.
        queue.put_nowait(None)


async def _read(queue: asyncio.Queue) -> AsyncIterator[bytes]:
    while (piece := await queue.get()) is not None:
        yield piece


class _AnswerStream(StreamingResponse):
    """Streams the queue, and cancels the answer if the visitor leaves before its end."""

    media_type = "text/event-stream"

    def __init__(self, queue: asyncio.Queue, answering: asyncio.Task, headers: dict[str, str]):
        super().__init__(with_heartbeats(_read(queue)), headers=headers)
        self._answering = answering

    async def __call__(self, scope, receive, send) -> None:
        # Here rather than in the generator, whose finally is skipped if it never started.
        try:
            await super().__call__(scope, receive, send)
        finally:
            self._answering.cancel()
            await asyncio.wait({self._answering})
            await self.body_iterator.aclose()


@router.post("/chat")
async def chat(request: Request):
    services = request.app.state
    origin = request.headers.get("origin", "")
    # Sent with the errors. Until the site is known any origin may read them, as in the preflight.
    request.state.cors_headers = _readable_by(origin) if origin else None
    token, message = _parse(await read_limited(request, MAX_BODY_BYTES))
    site, claims = await _check_pass(token, services.settings.master_key)
    request.state.site_id = site.id
    request.state.cors_headers = None
    _check_origin(origin, site)
    request.state.cors_headers = cors = _readable_by(origin)
    text = _check_message(message, services.settings.max_message_chars)
    await _check_conversation_and_cap(site, claims)

    if not services.chat_slots.acquire(site.id, site.max_concurrent_chats):
        raise ApiError(
            "too_many_chats",
            "Too many chats are running; try again in a moment",
            headers={"Retry-After": "5"},
        )
    try:
        question, history, counted_on = await _store_question(site, claims, text)
    except BaseException:
        services.chat_slots.release(site.id)
        raise
    queue = asyncio.Queue()
    queue.put_nowait(
        encode(Event("meta", {"conversation_id": str(claims.cid), "message_id": str(question.id)}))
    )
    deps = ChatDeps(services.embedder, services.reranker, services.chat_model, services.settings)
    answering = asyncio.create_task(_answer(site, question, history, counted_on, deps, queue))
    # Unlike a finally block in the task, this also runs if it is cancelled before it starts.
    answering.add_done_callback(lambda _: services.chat_slots.release(site.id))
    headers = {**cors, "Cache-Control": "no-store", "X-Accel-Buffering": "no"}
    return _AnswerStream(queue, answering, headers)


@router.options("/chat")
async def preflight(request: Request):
    # The site is unknown until the pass arrives, so any origin may ask. The POST checks it.
    headers = {
        "Access-Control-Allow-Methods": "POST",
        "Access-Control-Allow-Headers": "content-type",
        "Access-Control-Max-Age": "600",
        "Vary": "Origin",
    }
    if origin := request.headers.get("origin"):
        headers |= _readable_by(origin)
    return Response(status_code=204, headers=headers)
