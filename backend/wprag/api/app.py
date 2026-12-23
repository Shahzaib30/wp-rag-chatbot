"""The application: its services, its error shape and its logs."""

import asyncio
import logging
import os
import traceback
from contextlib import asynccontextmanager

import httpx
from cryptography.fernet import Fernet
from fastapi import FastAPI, Request
from fastapi.exceptions import RequestValidationError
from starlette.exceptions import HTTPException

from wprag.api import admin, chat, conversations, health, ingest, site
from wprag.api.body import BodyLimit
from wprag.config import Settings, get_settings
from wprag.db import dispose_engine, only_api_process
from wprag.errors import ApiError, error_response
from wprag.limits import ChatSlots
from wprag.llm.provider import OpenAICompatibleModel
from wprag.ml.embedder import FastEmbedEmbedder
from wprag.ml.reranker import FastEmbedReranker
from wprag.security.masking import MaskingFilter

LOG_FORMAT = "%(asctime)s %(levelname)s %(name)s %(message)s"
MAX_LOGGED_PATH = 200  # characters
MIN_OPERATOR_TOKEN = 32  # characters

logger = logging.getLogger("wprag.api")


def install_log_masking() -> None:
    """Masks each record as it is made, whichever logger makes it and whichever handler gets it.

    A filter on the root logger would miss records propagated from child loggers, and one on the
    handlers would miss handlers added later.
    """
    make_record = logging.getLogRecordFactory()
    if getattr(make_record, "masks_pii", False):
        return
    mask = MaskingFilter()

    def make_masked_record(*args, **kwargs):
        record = make_record(*args, **kwargs)
        # uvicorn's formatter unpacks this record's arguments, which masking would clear.
        if record.name != "uvicorn.access":
            mask.filter(record)
        return record

    make_masked_record.masks_pii = True
    logging.setLogRecordFactory(make_masked_record)


def _configure_logging() -> None:
    install_log_masking()
    if not logging.root.handlers:
        handler = logging.StreamHandler()
        handler.setFormatter(logging.Formatter(LOG_FORMAT))
        logging.root.addHandler(handler)
    logging.getLogger("wprag").setLevel(logging.INFO)
    # Replaced by AccessLog: uvicorn's line has the query string and cannot be masked.
    logging.getLogger("uvicorn.access").disabled = True


def _loggable(path: str) -> str:
    # Escaped, so a newline in the path cannot start a forged log line.
    path = path.encode("unicode_escape").decode("ascii")
    if len(path) > MAX_LOGGED_PATH:
        # Cut between segments: half an address or key would not be recognised and masked.
        path = path[: MAX_LOGGED_PATH - 4].rpartition("/")[0] + "/..."
    return path


class AccessLog:
    """Logs method, path, status and site, and answers for errors nothing else handled.

    Plain ASGI, so that it does not buffer streamed responses.
    """

    def __init__(self, app):
        self.app = app

    async def __call__(self, scope, receive, send):
        if scope["type"] != "http":
            return await self.app(scope, receive, send)
        state = scope.setdefault("state", {})
        status = None

        async def record_status(message):
            nonlocal status
            if message["type"] == "http.response.start":
                status = message["status"]
            await send(message)

        try:
            await self.app(scope, receive, record_status)
        except Exception as error:
            # The exception's message is left out: it can quote what a visitor typed.
            frames = "".join(traceback.format_tb(error.__traceback__))
            logger.error("unhandled %s\n%s", type(error).__name__, frames)
            if status is None:
                response = error_response(
                    "internal_error", "Something went wrong", headers=state.get("cors_headers")
                )
                await response(scope, receive, record_status)
        finally:
            logger.info(
                "%s %s %s site=%s",
                scope["method"],
                _loggable(scope["path"]),
                status or "-",
                state.get("site_id", "-"),
            )


async def _api_error(request: Request, error: ApiError):
    # Set by the chat endpoint, so that the widget can read the error.
    cors = getattr(request.state, "cors_headers", None) or {}
    return error_response(error.code, error.message, headers={**cors, **error.headers})


async def _validation_error(request: Request, error: RequestValidationError):
    # Where and why, never the value sent: it may be a secret.
    problems = "; ".join(
        ": ".join(filter(None, (".".join(map(str, e["loc"])), e["msg"]))) for e in error.errors()
    )
    return error_response("invalid_request", problems)


async def _http_error(request: Request, error: HTTPException):
    code = "not_found" if error.status_code == 404 else "invalid_request"
    return error_response(code, str(error.detail), error.status_code, error.headers)


@asynccontextmanager
async def _lifespan(app: FastAPI):
    yield
    await dispose_engine()


def create_app(
    settings: Settings,
    embedder=None,
    reranker=None,
    chat_model=None,
    *,
    api_docs: bool = True,
    lifespan=_lifespan,
) -> FastAPI:
    _configure_logging()
    app = FastAPI(
        title="wprag",
        lifespan=lifespan,
        docs_url="/docs" if api_docs else None,
        redoc_url="/redoc" if api_docs else None,
        openapi_url="/openapi.json" if api_docs else None,
    )
    app.state.settings = settings
    app.state.embedder = embedder
    app.state.reranker = reranker
    app.state.chat_model = chat_model
    app.state.chat_slots = ChatSlots()
    app.add_middleware(BodyLimit, limit=settings.max_ingest_bytes)
    app.add_middleware(AccessLog)  # last, so that it is the outermost and logs every request
    app.add_exception_handler(ApiError, _api_error)
    app.add_exception_handler(RequestValidationError, _validation_error)
    app.add_exception_handler(HTTPException, _http_error)
    for module in (health, site, admin, ingest, chat, conversations):
        app.include_router(module.router)
    return app


def _check_settings(settings: Settings) -> None:
    """Refuses settings with which the API would start, and then fail at every chat."""
    if not settings.deepseek_api_key.strip():
        raise RuntimeError("Set DEEPSEEK_API_KEY: no question can be answered without it")
    try:
        Fernet(settings.master_key)
    except ValueError:
        raise RuntimeError(
            "WPRAG_MASTER_KEY is not a Fernet key; the README says how to make one"
        ) from None
    if len(settings.operator_token) < MIN_OPERATOR_TOKEN:
        raise RuntimeError(
            f"WPRAG_OPERATOR_TOKEN must have at least {MIN_OPERATOR_TOKEN} characters"
        )


def build_app() -> FastAPI:
    """The app as production runs it, from the environment:

    uvicorn wprag.api.app:build_app --factory --workers 1 --no-access-log

    The models are loaded at startup, so no request is accepted before they are ready.
    """
    # Chat slots are counted in memory, so a second process would double every limit.
    if os.environ.get("WEB_CONCURRENCY", "1") != "1":
        raise RuntimeError(
            "The API must run as exactly one process: unset WEB_CONCURRENCY or set it to 1"
        )
    settings = get_settings()
    _check_settings(settings)
    client = httpx.AsyncClient()
    chat_model = OpenAICompatibleModel(
        settings.llm_base_url,
        settings.deepseek_api_key,
        settings.llm_model,
        settings.llm_extra_body,
        client=client,
    )

    @asynccontextmanager
    async def lifespan(app: FastAPI):
        # The lock comes before the models, so a second process is refused at once.
        async with client, _lifespan(app), only_api_process():
            app.state.embedder = await asyncio.to_thread(
                FastEmbedEmbedder, settings.embedding_model, settings.model_cache_dir
            )
            app.state.reranker = await asyncio.to_thread(
                FastEmbedReranker, settings.rerank_model, settings.model_cache_dir
            )
            yield

    return create_app(settings, chat_model=chat_model, api_docs=False, lifespan=lifespan)
