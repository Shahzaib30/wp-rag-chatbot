import pytest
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
