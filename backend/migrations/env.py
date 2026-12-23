"""Runs migrations as the table owner. There is no offline mode."""

import asyncio
import os

from alembic import context
from sqlalchemy.ext.asyncio import create_async_engine

from wprag.config import get_settings


def run(connection) -> None:
    context.configure(connection=connection)
    with context.begin_transaction():
        context.run_migrations()


async def main() -> None:
    # The password the migrations give the wprag_app role, if they have to create it.
    context.config.attributes["app_db_password"] = os.environ.get("WPRAG_APP_DB_PASSWORD")
    engine = create_async_engine(get_settings().owner_database_url)
    async with engine.connect() as connection:
        await connection.run_sync(run)
    await engine.dispose()


asyncio.run(main())
