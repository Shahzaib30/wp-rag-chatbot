import os
import subprocess
import sys

import pytest
from conftest import BACKEND
from pydantic import ValidationError

from wprag.config import Settings


def test_validation_error_does_not_print_secrets(monkeypatch):
    for name in ("WPRAG_DATABASE_URL", "WPRAG_OWNER_DATABASE_URL", "WPRAG_OPERATOR_TOKEN"):
        monkeypatch.delenv(name)
    monkeypatch.setenv("WPRAG_MASTER_KEY", "FAKEMASTERKEY")
    monkeypatch.setenv("DEEPSEEK_API_KEY", "FAKEDEEPSEEKKEY")

    with pytest.raises(ValidationError) as error:
        Settings()

    printed = str(error.value) + repr(error.value)
    assert "database_url" in printed
    assert "FAKE" not in printed


def test_only_the_database_and_master_key_are_needed_by_every_process(monkeypatch):
    # The worker and the API have no use for the owner's connection, nor the worker for the token.
    for name in ("WPRAG_OWNER_DATABASE_URL", "WPRAG_OPERATOR_TOKEN", "DEEPSEEK_API_KEY"):
        monkeypatch.delenv(name)
    settings = Settings()
    assert settings.owner_database_url is None and settings.operator_token == ""


def test_migrations_say_that_they_need_the_owner_url():
    env = {k: v for k, v in os.environ.items() if k != "WPRAG_OWNER_DATABASE_URL"}
    command = [sys.executable, "-m", "alembic", "upgrade", "head"]
    r = subprocess.run(command, cwd=BACKEND, env=env, capture_output=True, text=True, timeout=60)
    assert r.returncode != 0
    assert "Set WPRAG_OWNER_DATABASE_URL" in r.stdout + r.stderr
    assert "Traceback" not in r.stderr
