from datetime import UTC, date, datetime, timedelta
from uuid import uuid4

import pytest
from conftest import auth

from wprag.db import tenant_session
from wprag.models import UsageDaily


def today() -> date:
    return datetime.now(UTC).date()


async def add_usage(site, day: date, **counts) -> None:
    async with tenant_session(site.id) as s:
        s.add(UsageDaily(site_id=site.id, day=day, **counts))


def day_row(day: date, messages=0, input_tokens=0, output_tokens=0, unanswered=0) -> dict:
    return {
        "day": day.isoformat(),
        "messages": messages,
        "input_tokens": input_tokens,
        "output_tokens": output_tokens,
        "unanswered": unanswered,
    }


async def test_usage_report(client, two_sites_with_keys, operator_headers):
    (a, _), (b, _) = two_sites_with_keys
    now = today()
    counts = {"messages": 3, "input_tokens": 100, "output_tokens": 40, "unanswered": 1}
    await add_usage(a, now, **counts)
    for age in (29, 30, 2):
        await add_usage(a, now - timedelta(days=age), messages=age)
    await add_usage(b, now, messages=99)
    url = f"/v1/admin/sites/{a.id}/usage"

    # The last 30 days by default, oldest first, without the days that had no usage.
    r = await client.get(url, headers=operator_headers)
    assert r.status_code == 200
    assert r.json() == {
        "days": [
            day_row(now - timedelta(days=29), messages=29),
            day_row(now - timedelta(days=2), messages=2),
            day_row(now, **counts),
        ]
    }

    # Both ends are included.
    ends = {"from": now - timedelta(days=30), "to": now - timedelta(days=2)}
    r = await client.get(url, headers=operator_headers, params=ends)
    assert [d["messages"] for d in r.json()["days"]] == [30, 29, 2]


@pytest.mark.parametrize(
    ("params", "status"),
    [
        ({"from": "2026-12-02", "to": "2026-12-01"}, 422),
        ({"from": "2026-12-01", "to": "2026-12-01"}, 200),
        ({"from": "2024-01-01", "to": "2024-12-31"}, 200),  # 366 days
        ({"from": "2024-01-01", "to": "2025-01-01"}, 422),
        ({"from": "yesterday"}, 422),
        ({"to": "0001-01-01"}, 200),  # no earlier date to start from
    ],
)
async def test_usage_range(client, site_with_key, operator_headers, params, status):
    site, _ = site_with_key
    url = f"/v1/admin/sites/{site.id}/usage"
    r = await client.get(url, headers=operator_headers, params=params)
    assert r.status_code == status
    if status == 422:
        assert r.json()["error"]["code"] == "invalid_request"


async def test_conversation_paging(client, two_sites_with_keys, conversation_on, operator_headers):
    (a, _), (b, _) = two_sites_with_keys
    start = datetime(2026, 12, 1, tzinfo=UTC)
    made = [
        await conversation_on(a, messages=i + 1, at=start + timedelta(hours=i)) for i in range(5)
    ]
    await conversation_on(b)
    url = f"/v1/admin/sites/{a.id}/conversations"

    pages, params = [], {"limit": 2}
    while True:
        r = await client.get(url, headers=operator_headers, params=params)
        assert r.status_code == 200
        body = r.json()
        pages.append(body["conversations"])
        if body["next_before"] is None:
            break
        assert body["next_before"] == body["conversations"][-1]["last_message_at"]
        params = {"limit": 2, "before": body["next_before"]}
        assert len(pages) < 5

    assert [len(page) for page in pages] == [2, 2, 1]
    listed = [c for page in pages for c in page]
    assert [c["id"] for c in listed] == [str(cid) for cid in reversed(made)]
    assert [c["message_count"] for c in listed] == [5, 4, 3, 2, 1]
    newest = listed[0]
    assert set(newest) == {"id", "created_at", "last_message_at", "message_count"}
    assert datetime.fromisoformat(newest["created_at"]) == start + timedelta(hours=4)
    assert datetime.fromisoformat(newest["last_message_at"]) == start + timedelta(
        hours=4, seconds=4
    )


async def test_full_last_page_has_no_next(client, site_with_key, conversation_on, operator_headers):
    site, _ = site_with_key
    await conversation_on(site)
    await conversation_on(site, messages=0)
    url = f"/v1/admin/sites/{site.id}/conversations"
    r = await client.get(url, headers=operator_headers, params={"limit": 2})
    assert r.json()["next_before"] is None
    assert sorted(c["message_count"] for c in r.json()["conversations"]) == [0, 2]


@pytest.mark.parametrize(
    ("params", "status"),
    [
        ({"limit": 0}, 422),
        ({"limit": 1}, 200),
        ({"limit": 200}, 200),
        ({"limit": 201}, 422),
        ({"before": "soon"}, 422),
        ({"before": "2026-12-01T10:00:00"}, 422),  # no time zone
    ],
)
async def test_conversation_list_limits(client, site_with_key, operator_headers, params, status):
    site, _ = site_with_key
    url = f"/v1/admin/sites/{site.id}/conversations"
    r = await client.get(url, headers=operator_headers, params=params)
    assert r.status_code == status


async def test_admin_reads_a_conversation(
    client, two_sites_with_keys, conversation_on, operator_headers
):
    (a, key_a), (b, _) = two_sites_with_keys
    cid = await conversation_on(a)

    r = await client.get(f"/v1/admin/sites/{a.id}/conversations/{cid}", headers=operator_headers)

    own = await client.get(f"/v1/conversations/{cid}", headers=auth(key_a))
    assert r.status_code == 200 and r.json() == own.json()
    # Under another site's path it does not exist, and neither does a malformed id.
    for path in (f"{b.id}/conversations/{cid}", f"{a.id}/conversations/abc"):
        r = await client.get(f"/v1/admin/sites/{path}", headers=operator_headers)
        assert r.status_code == 404 and r.json()["error"]["code"] == "not_found"


REPORTS = ["usage", "conversations", "conversations/00000000-0000-4000-8000-000000000000"]


@pytest.mark.parametrize("report", REPORTS)
async def test_admin_reports_need_the_operator_token(client, site_with_key, report):
    site, key = site_with_key
    for headers in ({}, auth(key), auth("wrong")):
        r = await client.get(f"/v1/admin/sites/{site.id}/{report}", headers=headers)
        assert r.status_code == 401 and r.json()["error"]["code"] == "invalid_key"


@pytest.mark.parametrize("report", REPORTS)
async def test_admin_unknown_site_is_404(client, operator_headers, report):
    r = await client.get(f"/v1/admin/sites/{uuid4()}/{report}", headers=operator_headers)
    assert r.status_code == 404
    assert r.json()["error"] == {"code": "not_found", "message": "No such site"}
