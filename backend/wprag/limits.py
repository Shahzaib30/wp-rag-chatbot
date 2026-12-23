"""What a site may use: chats at one time and messages a month."""

from collections import Counter
from datetime import UTC, date, datetime
from uuid import UUID

from sqlalchemy import func, select, update
from sqlalchemy.dialects.postgresql import insert
from sqlalchemy.ext.asyncio import AsyncSession

from wprag.llm.provider import Usage
from wprag.models import Site, UsageDaily


class ChatSlots:
    """Counts each site's running chats. In memory, so the API must run as a single process."""

    def __init__(self):
        self._taken: Counter[UUID] = Counter()

    def acquire(self, site_id: UUID, limit: int) -> bool:
        if self._taken[site_id] >= limit:
            return False
        self._taken[site_id] += 1
        return True

    def release(self, site_id: UUID) -> None:
        self._taken[site_id] -= 1
        if self._taken[site_id] <= 0:
            del self._taken[site_id]


def _today() -> date:
    return datetime.now(UTC).date()


async def month_messages(session: AsyncSession, site_id: UUID) -> int:
    """The messages counted since the calendar month began, in UTC."""
    return await session.scalar(
        select(func.coalesce(func.sum(UsageDaily.messages), 0)).where(
            UsageDaily.site_id == site_id, UsageDaily.day >= _today().replace(day=1)
        )
    )


async def take_message(session: AsyncSession, site_id: UUID) -> date | None:
    """Counts one message, and returns the day it counts for. None if the month's cap is reached."""
    # Locking the site makes concurrent requests count one after another. The weaker lock does not
    # hold up inserts of rows that reference the site.
    cap = await session.scalar(
        select(Site.monthly_message_cap).where(Site.id == site_id).with_for_update(key_share=True)
    )
    if cap is None or await month_messages(session, site_id) >= cap:
        return None
    day = _today()
    await session.execute(
        insert(UsageDaily)
        .values(site_id=site_id, day=day, messages=1)
        .on_conflict_do_update(
            index_elements=[UsageDaily.site_id, UsageDaily.day],
            set_={"messages": UsageDaily.messages + 1},
        )
    )
    return day


async def refund_message(session: AsyncSession, site_id: UUID, day: date) -> None:
    """Takes back a message that was counted for that day."""
    await session.execute(
        update(UsageDaily)
        .where(UsageDaily.site_id == site_id, UsageDaily.day == day)
        .values(messages=UsageDaily.messages - 1)
    )


async def record_usage(
    session: AsyncSession, site_id: UUID, day: date, usage: Usage, answered: bool
) -> None:
    """Adds what answering a message took to the day the message was counted for."""
    await session.execute(
        update(UsageDaily)
        .where(UsageDaily.site_id == site_id, UsageDaily.day == day)
        .values(
            input_tokens=UsageDaily.input_tokens + usage.input_tokens,
            output_tokens=UsageDaily.output_tokens + usage.output_tokens,
            unanswered=UsageDaily.unanswered + (0 if answered else 1),
        )
    )
