"""Runs migrations as the table owner. There is no offline mode."""

import asyncio
import os

from alembic import context
from alembic.util import CommandError
from sqlalchemy.ext.asyncio import create_async_engine

from wprag.config import get_settings


def run(connection) -> None:
    context.configure(connection=connection)
    with context.begin_transaction():
        context.run_migrations()


async def main() -> None:
    owner_url = get_settings().owner_database_url
    if not owner_url:
        raise CommandError("Set WPRAG_OWNER_DATABASE_URL: migrations run as the owner")
    # The password the migrations give the wprag_app role, if they have to create it.
    context.config.attributes["app_db_password"] = os.environ.get("WPRAG_APP_DB_PASSWORD")
    engine = create_async_engine(owner_url)
    async with engine.connect() as connection:
        await connection.run_sync(run)
    await engine.dispose()


asyncio.run(main())
