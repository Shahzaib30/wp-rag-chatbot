"""The indexing worker and its housekeeping: python -m wprag.worker."""

import asyncio
import logging
import time
from datetime import timedelta
from uuid import UUID

from sqlalchemy import delete, func, select

from wprag.api.app import install_log_masking
from wprag.config import get_settings
from wprag.db import system_session, tenant_session
from wprag.ingest.worker import run_one_job
from wprag.ml.embedder import Embedder, FastEmbedEmbedder
from wprag.models import Conversation, IngestJob, Site, UsedPass

IDLE_SECONDS = 2
MAINTENANCE_SECONDS = 600
FINISHED_JOBS_KEPT = timedelta(hours=24)
# A pass forgotten too early could be used again: the clocks of the API and the database can differ.
EXPIRED_PASSES_KEPT = timedelta(minutes=5)

logger = logging.getLogger("wprag.worker")


async def purge_expired() -> None:
    """Delete what each site no longer needs: expired pass ids, conversations older than the
    site keeps them, and ingest jobs that ended more than a day ago.

    An error is logged and the next site is done.
    """
    async with system_session() as s:
        sites = (await s.execute(select(Site.id, Site.retention_days))).all()
    for site_id, retention_days in sites:
        try:
            await _purge_site(site_id, retention_days)
        except Exception as error:
            logger.error("purge failed site=%s: %s", site_id, type(error).__name__)


async def _purge_site(site_id: UUID, retention_days: int) -> None:
    async with tenant_session(site_id) as s:
        await s.execute(
            delete(UsedPass).where(
                UsedPass.site_id == site_id,
                UsedPass.expires_at < func.now() - EXPIRED_PASSES_KEPT,
            )
        )
        # Messages go with their conversation.
        await s.execute(
            delete(Conversation).where(
                Conversation.site_id == site_id,
                Conversation.last_message_at < func.now() - timedelta(days=retention_days),
            )
        )
        # A finished job still holds its page's HTML. A failure stays listed on its document.
        await s.execute(
            delete(IngestJob).where(
                IngestJob.site_id == site_id,
                IngestJob.status.in_(("done", "failed")),
                IngestJob.updated_at < func.now() - FINISHED_JOBS_KEPT,
            )
        )


async def _work(embedder: Embedder) -> None:
    next_purge = time.monotonic()
    while True:
        busy = False
        # A database that is down must not end the worker.
        try:
            if time.monotonic() >= next_purge:
                next_purge = time.monotonic() + MAINTENANCE_SECONDS
                await purge_expired()
            busy = await run_one_job(embedder)
        except Exception as error:
            # The exception's message is left out: it can quote what a visitor typed.
            logger.error("worker error: %s", type(error).__name__)
        if not busy:
            await asyncio.sleep(IDLE_SECONDS)


def main() -> None:
    install_log_masking()
    logging.basicConfig(format="%(asctime)s %(levelname)s %(name)s %(message)s")
    logging.getLogger("wprag").setLevel(logging.INFO)
    settings = get_settings()
    embedder = FastEmbedEmbedder(settings.embedding_model, settings.model_cache_dir)
    logger.info("worker ready")
    asyncio.run(_work(embedder))


if __name__ == "__main__":
    main()
