"""The one error shape every non-2xx response has."""

from collections.abc import Mapping

from fastapi.responses import JSONResponse

STATUS = {
    "invalid_key": 401,
    "invalid_pass": 401,
    "pass_used": 409,
    "origin_not_allowed": 403,
    "forbidden": 403,
    "quota_exceeded": 429,
    "too_many_chats": 429,
    "message_too_long": 422,
    "too_large": 413,
    "not_found": 404,
    "key_limit": 409,
    "invalid_request": 422,
    # Not in the shared contract: a fault of the server rather than of the request.
    "internal_error": 500,
    "not_ready": 503,
}


class ApiError(Exception):
    def __init__(self, code: str, message: str, headers: Mapping[str, str] | None = None):
        super().__init__(message)
        self.code = code
        self.message = message
        self.headers = headers or {}


def error_response(
    code: str,
    message: str,
    status: int | None = None,
    headers: Mapping[str, str] | None = None,
) -> JSONResponse:
    body = {"error": {"code": code, "message": message}}
    return JSONResponse(body, status or STATUS[code], headers)
