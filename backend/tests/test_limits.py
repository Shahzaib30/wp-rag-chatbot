import asyncio
from datetime import UTC, date, datetime, timedelta

from sqlalchemy import select

from wprag.db import tenant_session
from wprag.limits import ChatSlots, month_messages, record_usage, refund_message, take_message
from wprag.llm.provider import Usage
from wprag.models import UsageDaily


def today() -> date:
    return datetime.now(UTC).date()


def test_slots_are_limited_per_site():
    slots = ChatSlots()
    assert slots.acquire("a", 2) and slots.acquire("a", 2)
    assert not slots.acquire("a", 2)
    assert slots.acquire("b", 1)
    slots.release("a")
    assert slots.acquire("a", 2) and not slots.acquire("a", 2)


def test_a_refused_slot_is_not_taken():
    slots = ChatSlots()
    assert slots.acquire("a", 1) and not slots.acquire("a", 1)
    slots.release("a")
    assert slots.acquire("a", 1)


async def take(site) -> date | None:
    async with tenant_session(site.id) as s:
        return await take_message(s, site.id)


async def test_messages_are_taken_up_to_the_cap(make_site):
    site = await make_site(monthly_message_cap=2)
    assert [await take(site) for _ in range(3)] == [today(), today(), None]
    async with tenant_session(site.id) as s:
        assert await month_messages(s, site.id) == 2
        await refund_message(s, site.id, today())
    assert [await take(site) for _ in range(2)] == [today(), None]


async def test_the_last_message_is_taken_once(make_site):
    site = await make_site(monthly_message_cap=1)
    async with tenant_session(site.id) as s:
        assert await take_message(s, site.id) == today()
        second = asyncio.create_task(take(site))
        # It must wait: only the commit settles whether a message is left.
        assert not (await asyncio.wait({second}, timeout=0.3))[0]
    assert await asyncio.wait_for(second, 10) is None


async def test_usage_adds_up_over_the_day(make_site):
    site = await make_site()
    assert await take(site) == await take(site) == today()
    async with tenant_session(site.id) as s:
        await record_usage(s, site.id, today(), Usage(10, 5), answered=True)
        await record_usage(s, site.id, today(), Usage(7, 0), answered=False)
    async with tenant_session(site.id) as s:
        row = (await s.scalars(select(UsageDaily))).one()
    assert row.day == today() and row.messages == 2 and row.unanswered == 1
    assert (row.input_tokens, row.output_tokens) == (17, 5)


async def test_month_counts_this_month_and_this_site_only(make_site):
    site, other = await make_site(), await make_site()
    first = today().replace(day=1)
    rows = [
        UsageDaily(site_id=site.id, day=first - timedelta(days=1), messages=100),
        UsageDaily(site_id=site.id, day=first, messages=3),
        UsageDaily(site_id=site.id, day=first + timedelta(days=1), messages=4),
    ]
    async with tenant_session(site.id) as s:
        s.add_all(rows)
    async with tenant_session(site.id) as s:
        assert await month_messages(s, site.id) == 7
    async with tenant_session(other.id) as s:
        assert await month_messages(s, other.id) == 0
