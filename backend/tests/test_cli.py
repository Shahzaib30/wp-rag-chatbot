import subprocess
import sys
import uuid

import pytest
from conftest import BACKEND

from wprag.security.keys import parse_api_key


def cli(*args: str) -> subprocess.CompletedProcess[str]:
    command = [sys.executable, "-m", "wprag.cli", *args]
    return subprocess.run(command, cwd=BACKEND, capture_output=True, text=True, timeout=60)


def printed(output: str) -> dict[str, str]:
    return dict(line.split(": ", 1) for line in output.splitlines())


@pytest.fixture
def site(migrated_db) -> dict[str, str]:
    r = cli("create-site", "--name", "N", "--origin", "https://x.test")
    assert r.returncode == 0, r.stderr
    return printed(r.stdout)


def test_cli_create_site_prints_key(site):
    uuid.UUID(site["site id"])
    assert parse_api_key(site["key"]) is not None


def test_cli_issue_revoke_and_delete(site):
    site_id = site["site id"]
    second = cli("issue-key", site_id)
    assert second.returncode == 0, second.stderr
    assert parse_api_key(printed(second.stdout)["key"]) is not None

    full = cli("issue-key", site_id)
    assert full.returncode == 1 and "two active keys" in full.stderr

    assert cli("revoke-key", site_id, parse_api_key(site["key"])[0]).returncode == 0
    assert cli("issue-key", site_id).returncode == 0

    assert cli("delete-site", site_id).returncode == 0
    gone = cli("issue-key", site_id)
    assert gone.returncode == 1 and "No such site" in gone.stderr


def test_cli_rejects_a_bad_origin(migrated_db):
    r = cli("create-site", "--name", "N", "--origin", "x.test")
    assert r.returncode == 1 and "origin" in r.stderr and "Traceback" not in r.stderr


def test_cli_update_and_list_sites(site):
    site_id = site["site id"]
    changes = ["--name", "New name", "--origin", "https://a.test", "--origin", "https://b.test"]
    changes += ["--language", "de", "--dont-know-text", "Keine Ahnung."]
    changes += ["--monthly-message-cap", "0", "--max-concurrent-chats", "2"]
    r = cli("update-site", site_id, *changes, "--retention-days", "30")
    assert r.returncode == 0, r.stderr
    assert printed(r.stdout) == {
        "site id": site_id,
        "name": "New name",
        "allowed_origins": "https://a.test, https://b.test",
        "language": "de",
        "dont_know_text": "Keine Ahnung.",
        "monthly_message_cap": "0",
        "max_concurrent_chats": "2",
        "retention_days": "30",
    }

    listed = cli("list-sites")
    assert listed.returncode == 0, listed.stderr
    [mine] = [s for s in map(printed, listed.stdout.split("\n\n")) if s["site id"] == site_id]
    assert mine.pop("created")
    assert mine == {
        "site id": site_id,
        "name": "New name",
        "allowed_origins": "https://a.test, https://b.test",
        "active keys": parse_api_key(site["key"])[0],
    }


def test_cli_update_without_or_with_bad_changes(site):
    nothing = cli("update-site", site["site id"])
    assert nothing.returncode == 1 and "at least one" in nothing.stderr
    bad = cli("update-site", site["site id"], "--retention-days", "0")
    assert bad.returncode == 1 and "retention_days" in bad.stderr
    unknown = cli("update-site", str(uuid.uuid4()), "--name", "x")
    assert unknown.returncode == 1 and "No such site" in unknown.stderr
