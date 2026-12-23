"""Reads request bodies without letting a caller send more than allowed."""

from collections.abc import Callable
from typing import Annotated, Any

from fastapi import Depends, Request
from fastapi.exceptions import RequestValidationError
from pydantic import BaseModel, ValidationError
from starlette.datastructures import Headers

from wprag.errors import ApiError, error_response

# Enough for any settings or site: only pages and lists of ids are larger.
SMALL_BODY = 64 * 1024


def _too_large(limit: int) -> ApiError:
    return ApiError("too_large", f"The body may be at most {limit} bytes")


def _declares_more_than(headers: Headers, limit: int) -> bool:
    length = headers.get("content-length", "")
    return length.isdecimal() and int(length) > limit


async def read_limited(request: Request, limit: int) -> bytes:
    """The body, or a too_large error as soon as it is known to be over the limit."""
    if _declares_more_than(request.headers, limit):
        raise _too_large(limit)
    body = bytearray()
    async for piece in request.stream():
        body += piece
        if len(body) > limit:
            raise _too_large(limit)
    return bytes(body)


def body_of(model: type[BaseModel], authenticate: Callable, limit: int | None = None):
    """A JSON body, read only once the caller is accepted: 401 comes before 413 and 422.

    FastAPI reads a declared body whole, before any dependency, so this reads it itself. The limit
    is max_ingest_bytes unless given.
    """

    async def read(request: Request, _caller: Annotated[Any, Depends(authenticate)]):
        body = await read_limited(request, limit or request.app.state.settings.max_ingest_bytes)
        try:
            return model.model_validate_json(body)
        except ValidationError as error:
            raise RequestValidationError(error.errors()) from None

    return Depends(read)


class BodyLimit:
    """Refuses a request that declares a body larger than any route takes, before routing it."""

    def __init__(self, app, limit: int):
        self.app = app
        self.limit = limit

    async def __call__(self, scope, receive, send):
        if scope["type"] == "http" and _declares_more_than(Headers(scope=scope), self.limit):
            error = _too_large(self.limit)
            return await error_response(error.code, error.message)(scope, receive, send)
        await self.app(scope, receive, send)
