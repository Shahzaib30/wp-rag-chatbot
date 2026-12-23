"""Turns queued ingest jobs into indexed, embedded chunks, one job at a time."""

import asyncio
import hashlib
import json
import logging
from contextlib import contextmanager
from datetime import datetime, timedelta

from sqlalchemy import cast, delete, func, select, text, update
from sqlalchemy.dialects.postgresql import REGCONFIG
from sqlalchemy.exc import DBAPIError
from sqlalchemy.ext.asyncio import AsyncSession

from wprag.db import system_session, tenant_session
from wprag.ingest.chunk import Chunk as TextChunk
from wprag.ingest.chunk import chunk_blocks
from wprag.ingest.clean import clean_html
from wprag.ml.embedder import Embedder
from wprag.models import Chunk, Document, IngestJob, Site

# The delay after each failed attempt but the last.
RETRY_DELAYS = (timedelta(seconds=30), timedelta(minutes=5))
MAX_ATTEMPTS = len(RETRY_DELAYS) + 1
# Small enough that a batch ends well before claim_ingest_job() takes the job to be abandoned.
BATCH = 4

TS_CONFIGS = {
    "en": "english",
    "de": "german",
    "fr": "french",
    "es": "spanish",
    "it": "italian",
    "pt": "portuguese",
    "nl": "dutch",
    "sv": "swedish",
    "da": "danish",
    "fi": "finnish",
    "no": "norwegian",
    "nb": "norwegian",
    "ru": "russian",
    "hu": "hungarian",
    "ro": "romanian",
    "tr": "turkish",
}

logger = logging.getLogger("wprag.worker")


class _StageFailed(Exception):
    """Its message is safe to store and log: it never quotes the page."""


@contextmanager
def _stage(name: str):
    try:
        yield
    except Exception as error:
        category = getattr(error, "category", type(error).__name__)
        raise _StageFailed(f"{name} failed ({category})") from error


def passage_text(title: str, heading_path: str, text: str) -> str:
    return "\n".join(part for part in (title, heading_path, text) if part)


def ts_config(language: str) -> str:
    """The PostgreSQL text search configuration for a language such as "de" or "en_US"."""
    return TS_CONFIGS.get(language[:2].lower(), "simple")


async def run_one_job(embedder: Embedder) -> bool:
    """Claim and process one job. Returns False when no job is due.

    A job is withdrawn by marking it done (as finish does), and taken over by claiming it again.
    Either way, nothing more is written for it here.
    """
    job = await _claim()
    if job is None:
        return False
    try:
        if job.attempts > MAX_ATTEMPTS:
            # Reclaimed after each attempt stopped without an outcome, such as by running
            # out of memory. Trying again could go on for ever.
            await _fail(job, "the worker stopped while indexing")
        elif job.action == "delete":
            await _delete(job)
        else:
            await _upsert(job, embedder)
    except Exception as error:
        known = isinstance(error, _StageFailed)
        await _fail(job, str(error) if known else f"indexing failed ({type(error).__name__})")
    return True


async def _claim() -> IngestJob | None:
    try:
        async with system_session() as s:
            row = (await s.execute(text("SELECT id, site_id FROM claim_ingest_job()"))).first()
    except DBAPIError as error:
        # The statement has no parameters, so the database's message quotes no data.
        logger.error("could not claim a job: %s", error.orig)
        raise
    if row is None:
        return None
    async with tenant_session(row.site_id) as s:
        # None if the site was deleted in between.
        return await s.scalar(
            select(IngestJob).where(IngestJob.id == row.id, IngestJob.site_id == row.site_id)
        )


def _ours(job: IngestJob):
    """Matches the job's row while this claim on it stands."""
    return (
        IngestJob.id == job.id,
        IngestJob.site_id == job.site_id,
        IngestJob.status == "running",
        IngestJob.attempts == job.attempts,
    )


async def _lock(s: AsyncSession, job: IngestJob) -> IngestJob | None:
    """Holds the job until the transaction ends, so it cannot be withdrawn halfway through."""
    return await s.scalar(select(IngestJob).where(*_ours(job)).with_for_update())


async def _keep_claim(job: IngestJob) -> bool:
    """Shows the job is still being worked on. Returns False if it is no longer ours."""
    async with tenant_session(job.site_id) as s:
        result = await s.execute(update(IngestJob).where(*_ours(job)).values(updated_at=func.now()))
    return result.rowcount == 1


def _same_page(job: IngestJob):
    return Document.site_id == job.site_id, Document.external_id == job.external_id


async def _delete(job: IngestJob) -> None:
    async with tenant_session(job.site_id) as s:
        held = await _lock(s, job)
        if held is None:
            return
        await s.execute(delete(Document).where(*_same_page(job)))
        held.status, held.error = "done", None


async def _upsert(job: IngestJob, embedder: Embedder) -> None:
    page = job.payload
    content_hash = hashlib.sha256(
        json.dumps([page["title"], page["url"], page["html"]]).encode()
    ).hexdigest()
    async with tenant_session(job.site_id) as s:
        language = page.get("language") or await s.scalar(
            select(Site.language).where(Site.id == job.site_id)
        )
        document = await s.scalar(select(Document).where(*_same_page(job)))
        unchanged = (
            document is not None
            and document.content_hash == content_hash
            and document.language == language
            # Vectors from another model cannot be compared with this one's.
            and not await s.scalar(
                select(
                    select(Chunk.id)
                    .where(
                        Chunk.site_id == job.site_id,
                        Chunk.document_id == document.id,
                        Chunk.embedding_model != embedder.name,
                    )
                    .exists()
                )
            )
        )

    pieces = vectors = None
    if not unchanged:
        with _stage("cleaning"):
            # In a thread: a long page takes seconds, and the event loop has other work.
            pieces = await asyncio.to_thread(lambda: chunk_blocks(clean_html(page["html"])))
        with _stage("embedding"):
            vectors = await _embed(job, embedder, page["title"], pieces)
        if vectors is None:
            return

    modified = page.get("modified")
    async with tenant_session(job.site_id) as s:
        held = await _lock(s, job)
        if held is None:
            return
        document = await s.scalar(select(Document).where(*_same_page(job)))
        if document is None:
            document = Document(site_id=job.site_id, external_id=job.external_id)
            s.add(document)
        document.title, document.url = page["title"], page["url"]
        document.type, document.language = page.get("type"), language
        document.modified_at = datetime.fromisoformat(modified) if modified else None
        document.content_hash = content_hash
        document.status, document.error = "indexed", None
        document.indexed_at = func.now()
        await s.flush()
        if pieces is not None:
            await s.execute(
                delete(Chunk).where(Chunk.site_id == job.site_id, Chunk.document_id == document.id)
            )
            config = cast(ts_config(language), REGCONFIG)
            s.add_all(
                Chunk(
                    site_id=job.site_id,
                    document_id=document.id,
                    ordinal=piece.ordinal,
                    heading_path=piece.heading_path,
                    text=piece.text,
                    tsv=func.to_tsvector(
                        config, passage_text(page["title"], piece.heading_path, piece.text)
                    ),
                    embedding=vector,
                    embedding_model=embedder.name,
                )
                for piece, vector in zip(pieces, vectors, strict=True)
            )
        held.status, held.error = "done", None


async def _embed(
    job: IngestJob, embedder: Embedder, title: str, pieces: list[TextChunk]
) -> list[list[float]] | None:
    """One vector per chunk, or None once the job is no longer ours.

    Takes minutes for a long page, so no transaction is open while the model runs.
    """
    texts = [passage_text(title, piece.heading_path, piece.text) for piece in pieces]
    vectors = []
    for start in range(0, len(texts), BATCH):
        vectors += await embedder.embed_passages(texts[start : start + BATCH])
        if not await _keep_claim(job):
            return None
    return vectors


async def _fail(job: IngestJob, reason: str) -> None:
    """Queue the job again, or after the last attempt record the page as failed."""
    logger.warning("job %s site=%s attempt %s: %s", job.id, job.site_id, job.attempts, reason)
    async with tenant_session(job.site_id) as s:
        held = await _lock(s, job)
        if held is None:
            return
        held.error = reason
        if job.attempts < MAX_ATTEMPTS:
            held.status = "queued"
            held.run_after = func.now() + RETRY_DELAYS[job.attempts - 1]
            return
        held.status = "failed"
        await _mark_failed(s, job, reason)


async def _mark_failed(s: AsyncSession, job: IngestJob, reason: str) -> None:
    """A page that was indexed before keeps its chunks, and so stays answerable."""
    document = await s.scalar(select(Document).where(*_same_page(job)))
    if document is None:
        if job.action == "delete":
            return
        # The status endpoint counts failures from documents, so one is made for this too.
        document = Document(
            site_id=job.site_id,
            external_id=job.external_id,
            title=job.payload.get("title", ""),
            url=job.payload.get("url", ""),
            type=job.payload.get("type"),
            language=job.payload.get("language"),
        )
        s.add(document)
    document.status, document.error = "failed", reason
