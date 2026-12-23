"""Endpoints the plugin calls to queue pages for indexing and to read how far it has got."""

from datetime import datetime
from typing import Annotated, Literal
from urllib.parse import urlsplit

from fastapi import APIRouter, Depends, Request
from fastapi.exceptions import RequestValidationError
from pydantic import AfterValidator, BaseModel, ConfigDict, Field, TypeAdapter, ValidationError
from sqlalchemy import Text, all_, delete, func, literal, select, update
from sqlalchemy.dialects.postgresql import ARRAY

from wprag.api.admin import Origin, text_of
from wprag.auth import SiteContext, require_api_key
from wprag.db import tenant_session
from wprag.errors import ApiError
from wprag.models import Document, IngestJob

MAX_BATCH = 20
MAX_VALID_IDS = 50_000
MAX_ERRORS = 50

router = APIRouter(prefix="/v1")

Caller = Annotated[SiteContext, Depends(require_api_key)]

_origin = TypeAdapter(Origin)

ExternalId = text_of(1, 64)
# Page text can hold a NUL, which PostgreSQL cannot store. Dropped, so it does not fail the batch.
PageText = Annotated[str, AfterValidator(lambda value: value.replace("\x00", ""))]


class IncomingDocument(BaseModel):
    model_config = ConfigDict(extra="forbid")

    id: ExternalId
    action: Literal["upsert", "delete"]
    title: PageText | None = None
    url: PageText | None = None
    type: PageText | None = None
    language: PageText | None = None
    modified: datetime | None = None
    html: PageText | None = None


class Batch(BaseModel):
    model_config = ConfigDict(extra="forbid")

    documents: list[IncomingDocument] = Field(min_length=1, max_length=MAX_BATCH)


class ValidIds(BaseModel):
    model_config = ConfigDict(extra="forbid")

    valid_ids: list[ExternalId] = Field(max_length=MAX_VALID_IDS)


def _body_of(model: type[BaseModel]):
    """A body of at most max_ingest_bytes, read only once the caller's key is accepted.

    FastAPI reads a declared body whole, before any dependency, so this reads it itself.
    """

    async def read(request: Request, caller: Caller):
        limit = request.app.state.settings.max_ingest_bytes
        too_large = ApiError("too_large", f"The body may be at most {limit} bytes")
        length = request.headers.get("content-length", "")
        if length.isdecimal() and int(length) > limit:
            raise too_large
        body = bytearray()
        async for piece in request.stream():
            body += piece
            if len(body) > limit:
                raise too_large
        try:
            return model.model_validate_json(bytes(body))
        except ValidationError as error:
            raise RequestValidationError(error.errors()) from None

    return Depends(read)


def _url_allowed(url: str, allowed_origins: list[str]) -> bool:
    try:
        parts = urlsplit(url)
        # A browser ends the host at a backslash, urlsplit does not: the two would disagree.
        if "\\" in parts.netloc:
            return False
        host_and_port = parts.netloc.rpartition("@")[2]
        return _origin.validate_python(f"{parts.scheme}://{host_and_port}") in allowed_origins
    except ValueError:  # not a URL, or not one with an origin
        return False


def _refusal(document: IncomingDocument, allowed_origins: list[str]) -> str | None:
    if document.action == "delete":
        return None
    if document.title is None or document.url is None or document.html is None:
        return "missing_fields"
    if not _url_allowed(document.url, allowed_origins):
        return "url_not_allowed"
    return None


def _job(document: IncomingDocument, site_id) -> IngestJob:
    if document.action == "delete":
        payload = {"id": document.id, "action": document.action}
    else:
        payload = document.model_dump(mode="json", exclude_none=True)
    return IngestJob(
        site_id=site_id, external_id=document.id, action=document.action, payload=payload
    )


@router.post("/ingest", status_code=202)
async def ingest(caller: Caller, batch: Annotated[Batch, _body_of(Batch)]):
    jobs, rejected = [], []
    for document in batch.documents:
        reason = _refusal(document, caller.site.allowed_origins)
        if reason:
            rejected.append({"id": document.id, "reason": reason})
        else:
            jobs.append(_job(document, caller.site.id))
    async with tenant_session(caller.site.id) as s:
        s.add_all(jobs)
    return {"queued": [job.external_id for job in jobs], "rejected": rejected}


@router.post("/ingest/finish")
async def finish(caller: Caller, body: Annotated[ValidIds, _body_of(ValidIds)]):
    # One array parameter: a statement takes too few parameters to list every id.
    valid = literal(body.valid_ids, ARRAY(Text))
    async with tenant_session(caller.site.id) as s:
        # Pages that are gone must not be indexed afterwards, with a document yet or not. The worker
        # writes nothing for a job marked done, also one it is already running.
        await s.execute(
            update(IngestJob)
            .where(
                IngestJob.site_id == caller.site.id,
                IngestJob.status.in_(("queued", "running")),
                IngestJob.action == "upsert",
                IngestJob.external_id != all_(valid),
            )
            .values(status="done")
        )
        removed = await s.execute(
            delete(Document).where(
                Document.site_id == caller.site.id, Document.external_id != all_(valid)
            )
        )
    return {"removed": removed.rowcount}


@router.get("/index/status")
async def index_status(caller: Caller):
    mine = Document.site_id == caller.site.id
    async with tenant_session(caller.site.id) as s:
        documents = (
            await s.execute(
                select(
                    func.count().filter(Document.status == "indexed").label("indexed"),
                    func.count().filter(Document.status == "failed").label("failed"),
                    func.max(Document.indexed_at).label("last_sync"),
                ).where(mine)
            )
        ).one()
        waiting = await s.scalar(
            select(func.count())
            .select_from(IngestJob)
            .where(
                IngestJob.site_id == caller.site.id,
                IngestJob.status.in_(("queued", "running")),
            )
        )
        errors = await s.execute(
            select(Document.external_id.label("id"), Document.title, Document.error)
            .where(mine, Document.status == "failed")
            .order_by(Document.external_id)
            .limit(MAX_ERRORS)
        )
    return {
        "indexed": documents.indexed,
        "waiting": waiting,
        "failed": documents.failed,
        "last_sync": documents.last_sync,
        "errors": [dict(row) for row in errors.mappings()],
    }
