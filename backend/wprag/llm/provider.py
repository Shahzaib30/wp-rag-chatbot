"""Streams answers from an OpenAI-compatible chat service, and a scripted stand-in for tests."""

import asyncio
import json
from collections.abc import AsyncIterator
from dataclasses import dataclass
from typing import Protocol

import httpx

# 30 seconds is the longest silence allowed between two chunks, not a limit on the whole answer.
TIMEOUT = httpx.Timeout(30.0, connect=10.0)


@dataclass
class Usage:
    input_tokens: int
    output_tokens: int


class ModelError(Exception):
    """The message is a short category only: bodies and keys must not reach the logs."""


class ChatModel(Protocol):
    def stream(self, messages: list[dict], max_tokens: int) -> AsyncIterator[str | Usage]:
        """Yields pieces of text, then one Usage."""
        ...

    async def complete(self, messages: list[dict], max_tokens: int) -> tuple[str, Usage]: ...


class OpenAICompatibleModel:
    def __init__(
        self,
        base_url: str,
        api_key: str,
        model: str,
        extra_body: dict,
        client: httpx.AsyncClient | None = None,
    ):
        self._url = f"{base_url.rstrip('/')}/chat/completions"
        self._api_key = api_key
        self._model = model
        self._extra_body = extra_body
        self._client = client or httpx.AsyncClient()

    async def stream(self, messages: list[dict], max_tokens: int) -> AsyncIterator[str | Usage]:
        body = {
            "model": self._model,
            "messages": messages,
            "max_tokens": max_tokens,
            "stream": True,
            "stream_options": {"include_usage": True},
            "temperature": 0.2,
            **self._extra_body,
        }
        usage = Usage(0, 0)
        try:
            async with self._client.stream(
                "POST",
                self._url,
                json=body,
                headers={"Authorization": f"Bearer {self._api_key}"},
                timeout=TIMEOUT,
            ) as response:
                if response.status_code != 200:
                    raise ModelError(f"http_{response.status_code}")
                async for line in _lines(response):
                    # Everything else is a blank separator or a keep-alive comment.
                    if not line.startswith(b"data:"):
                        continue
                    data = line.removeprefix(b"data:").strip()
                    if data == b"[DONE]":
                        break
                    text, reported = _parse(data)
                    usage = reported or usage
                    if text:
                        yield text
                else:
                    # The connection closed cleanly, but the answer was cut short.
                    raise ModelError("bad_response")
        # "from None": the original error can carry the request, and with it the key.
        except httpx.TimeoutException:
            raise ModelError("timeout") from None
        except httpx.HTTPError:
            raise ModelError("connection") from None
        yield usage

    async def complete(self, messages: list[dict], max_tokens: int) -> tuple[str, Usage]:
        pieces = [piece async for piece in self.stream(messages, max_tokens)]
        return "".join(pieces[:-1]), pieces[-1]


async def _lines(response: httpx.Response) -> AsyncIterator[bytes]:
    # Not response.aiter_lines(): it also splits on Unicode line separators, which JSON may hold.
    buffer = b""
    async for chunk in response.aiter_bytes():
        *lines, buffer = (buffer + chunk).split(b"\n")
        for line in lines:
            yield line
    if buffer:
        yield buffer


def _parse(data: bytes) -> tuple[str, Usage | None]:
    try:
        chunk = json.loads(data)
        choices = chunk["choices"]
        text = (choices[0]["delta"].get("content") or "") if choices else ""
        usage = chunk.get("usage")
        if usage:
            usage = Usage(usage["prompt_tokens"], usage["completion_tokens"])
    except (ValueError, KeyError, TypeError, AttributeError, IndexError):
        raise ModelError("bad_response") from None
    return text, usage


_FAKE_USAGE = Usage(10, 5)


class FakeChatModel:
    """Streams a scripted answer, or raises a scripted error."""

    def __init__(
        self,
        script: list[str] | Exception,
        complete_text: str = "",
        usage: Usage = _FAKE_USAGE,
        delay: float = 0,
    ):
        self.script = script
        self.complete_text = complete_text
        self.usage = usage
        self.delay = delay
        self.calls: list[list[dict]] = []
        self.complete_calls: list[list[dict]] = []
        self.cancelled = False

    async def stream(self, messages: list[dict], max_tokens: int) -> AsyncIterator[str | Usage]:
        self.calls.append(messages)
        if isinstance(self.script, Exception):
            raise self.script
        sent = 0
        try:
            for piece in self.script:
                if self.delay > 0:
                    await asyncio.sleep(self.delay)
                sent += 1
                yield piece
            yield self.usage
        except (GeneratorExit, asyncio.CancelledError):
            self.cancelled = sent < len(self.script)
            raise

    async def complete(self, messages: list[dict], max_tokens: int) -> tuple[str, Usage]:
        self.complete_calls.append(messages)
        if isinstance(self.script, Exception):
            raise self.script
        return self.complete_text, self.usage
