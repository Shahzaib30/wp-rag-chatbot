"""Reads request bodies without letting a caller send more than allowed."""

from fastapi import Request

from wprag.errors import ApiError


async def read_limited(request: Request, limit: int) -> bytes:
    """The body, or a too_large error as soon as it is known to be over the limit."""
    too_large = ApiError("too_large", f"The body may be at most {limit} bytes")
    length = request.headers.get("content-length", "")
    if length.isdecimal() and int(length) > limit:
        raise too_large
    body = bytearray()
    async for piece in request.stream():
        body += piece
        if len(body) > limit:
            raise too_large
    return bytes(body)
