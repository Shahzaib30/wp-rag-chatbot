import pytest
from sqlalchemy import text
from sqlalchemy.exc import DBAPIError

from wprag.db import system_session


async def test_database_errors_do_not_quote_the_parameters(clean_db):
    with pytest.raises(DBAPIError, match="division by zero") as error:
        async with system_session() as s:
            await s.execute(
                text("SELECT length(CAST(:message AS text)) / 0"), {"message": "visitor words"}
            )
    assert "visitor words" not in str(error.value)
