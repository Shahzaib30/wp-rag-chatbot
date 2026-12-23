"""Liveness and readiness, without authentication."""

import asyncio
import logging

from fastapi import APIRouter, Request
from sqlalchemy import text

from wprag.db import system_session
from wprag.errors import error_response

router = APIRouter()
logger = logging.getLogger("wprag.api")

DATABASE_TIMEOUT = 5


async def _database_answers() -> bool:
    try:
        async with asyncio.timeout(DATABASE_TIMEOUT):
            async with system_session() as s:
                await s.execute(text("SELECT 1"))
    except Exception as error:
        logger.warning("database not ready: %s", type(error).__name__)
        return False
    return True


@router.get("/healthz")
async def healthz():
    return {"status": "ok"}


@router.get("/readyz")
async def readyz(request: Request):
    models = (request.app.state.embedder, request.app.state.reranker)
    loaded = all(model is not None and model.loaded for model in models)
    if not loaded or not await _database_answers():
        return error_response("not_ready", "The service is not ready yet")
    return {"status": "ready"}
