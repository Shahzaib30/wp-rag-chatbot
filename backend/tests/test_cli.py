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
