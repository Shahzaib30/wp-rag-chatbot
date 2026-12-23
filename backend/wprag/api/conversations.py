"""A visitor's conversation: read for a data export, deleted for an erasure."""

from typing import Annotated
from uuid import UUID

from fastapi import APIRouter, Depends, Response
from sqlalchemy import delete, select

from wprag.auth import SiteContext, require_api_key
from wprag.db import tenant_session
from wprag.errors import ApiError
from wprag.models import Conversation, Message

router = APIRouter(prefix="/v1/conversations")

Caller = Annotated[SiteContext, Depends(require_api_key)]


def _no_such_conversation() -> ApiError:
    return ApiError("not_found", "No such conversation")


def _uuid(conversation_id: str) -> UUID:
    # Parsed here: a UUID parameter would answer 422 where the answer is that there is none.
    try:
        return UUID(conversation_id)
    except ValueError:
        raise _no_such_conversation() from None


# The id in the path is the conversation's external_id, the only id WordPress knows.
ConversationId = Annotated[UUID, Depends(_uuid)]


def _named(site_id: UUID, external_id: UUID):
    return Conversation.site_id == site_id, Conversation.external_id == external_id


async def read_conversation(site_id: UUID, external_id: UUID) -> dict:
    async with tenant_session(site_id) as s:
        found = (
            await s.execute(
                select(Conversation.id, Conversation.visitor_id, Conversation.created_at).where(
                    *_named(site_id, external_id)
                )
            )
        ).one_or_none()
        if found is None:
            raise _no_such_conversation()
        messages = await s.execute(
            select(Message.role, Message.content, Message.sources, Message.created_at)
            .where(Message.site_id == site_id, Message.conversation_id == found.id)
            .order_by(Message.created_at, Message.id)
        )
    return {
        "id": external_id,
        "visitor_id": found.visitor_id,
        "created_at": found.created_at,
        "messages": [dict(row) for row in messages.mappings()],
    }


@router.get("/{conversation_id}")
async def get_conversation(caller: Caller, conversation_id: ConversationId):
    return await read_conversation(caller.site.id, conversation_id)


@router.delete("/{conversation_id}", status_code=204, response_class=Response)
async def delete_conversation(caller: Caller, conversation_id: ConversationId):
    # No error when there is none, so a retried erasure succeeds. The messages cascade.
    async with tenant_session(caller.site.id) as s:
        await s.execute(delete(Conversation).where(*_named(caller.site.id, conversation_id)))
