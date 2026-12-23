"""What a site may use: chats at one time and messages a month."""

from collections import Counter
from datetime import UTC, date, datetime
from uuid import UUID

from sqlalchemy import func, select
from sqlalchemy.dialects.postgresql import insert
from sqlalchemy.ext.asyncio import AsyncSession

from wprag.llm.provider import Usage
from wprag.models import UsageDaily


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
    """The messages answered since the calendar month began, in UTC."""
    return await session.scalar(
        select(func.coalesce(func.sum(UsageDaily.messages), 0)).where(
            UsageDaily.site_id == site_id, UsageDaily.day >= _today().replace(day=1)
        )
    )


async def record_usage(session: AsyncSession, site_id: UUID, usage: Usage, answered: bool) -> None:
    """Counts one message towards today."""
    counts = {
        "messages": 1,
        "input_tokens": usage.input_tokens,
        "output_tokens": usage.output_tokens,
        "unanswered": 0 if answered else 1,
    }
    await session.execute(
        insert(UsageDaily)
        .values(site_id=site_id, day=_today(), **counts)
        .on_conflict_do_update(
            index_elements=[UsageDaily.site_id, UsageDaily.day],
            set_={name: getattr(UsageDaily, name) + count for name, count in counts.items()},
        )
    )
