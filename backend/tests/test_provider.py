import asyncio
import json
import traceback

import httpx
import pytest

from wprag.llm.provider import FakeChatModel, ModelError, OpenAICompatibleModel, Usage

KEY = "sk-secret-test-key"
HI = [{"role": "user", "content": "hi"}]


def data(payload: dict) -> bytes:
    return f"data: {json.dumps(payload, ensure_ascii=False)}\n\n".encode()


def delta(text: str) -> bytes:
    return data({"choices": [{"delta": {"content": text}}], "usage": None})


USAGE = data({"choices": [], "usage": {"prompt_tokens": 12, "completion_tokens": 2}})
DONE = b"data: [DONE]\n\n"
BODY = delta("Hel") + delta("lo") + USAGE + DONE


class Body(httpx.AsyncByteStream):
    """A response body sent part by part, which may fail at the end and notes being closed."""

    def __init__(self, *parts: bytes, error: Exception | None = None):
        self.parts = parts
        self.error = error
        self.closed = False

    async def __aiter__(self):
        for part in self.parts:
            yield part
        if self.error:
            raise self.error

    async def aclose(self):
        self.closed = True


def make_model(handler, **extra_body) -> OpenAICompatibleModel:
    client = httpx.AsyncClient(transport=httpx.MockTransport(handler))
    return OpenAICompatibleModel("https://llm.test/v1/", KEY, "some-model", extra_body, client)


def replying(*parts: bytes, status: int = 200, error: Exception | None = None):
    return make_model(lambda request: httpx.Response(status, stream=Body(*parts, error=error)))


async def collect(model) -> list:
    return [x async for x in model.stream(HI, 50)]


async def test_stream_yields_text_then_usage():
    assert await collect(replying(BODY)) == ["Hel", "lo", Usage(12, 2)]


async def test_lines_split_across_network_chunks_are_joined():
    # A line separator is legal unescaped inside JSON, and must not end a line.
    text = "a\N{LINE SEPARATOR}é"
    body = delta(text) + USAGE + DONE
    parts = [body[i : i + 1] for i in range(len(body))]
    assert await collect(replying(*parts)) == [text, Usage(12, 2)]


async def test_missing_usage_chunk_counts_as_zero():
    assert await collect(replying(delta("x") + DONE)) == ["x", Usage(0, 0)]


async def test_complete_joins_the_stream():
    assert await replying(BODY).complete(HI, 50) == ("Hello", Usage(12, 2))


async def test_request_shape():
    requests = []

    def handler(request):
        requests.append(request)
        return httpx.Response(200, content=BODY)

    await collect(make_model(handler, thinking={"type": "disabled"}, top_p=0.5))

    [request] = requests
    assert request.method == "POST"
    assert str(request.url) == "https://llm.test/v1/chat/completions"
    assert request.headers["authorization"] == f"Bearer {KEY}"
    assert json.loads(request.content) == {
        "model": "some-model",
        "messages": HI,
        "max_tokens": 50,
        "stream": True,
        "stream_options": {"include_usage": True},
        "temperature": 0.2,
        "thinking": {"type": "disabled"},
        "top_p": 0.5,
    }
    timeout = request.extensions["timeout"]
    assert (timeout["connect"], timeout["read"]) == (10, 30)


async def test_http_500_raises_model_error():
    with pytest.raises(ModelError, match="^http_500$"):
        await collect(replying(b"upstream broke", status=500))


async def test_timeout_raises_model_error():
    def handler(request):
        raise httpx.ConnectTimeout("too slow", request=request)

    with pytest.raises(ModelError, match="^timeout$"):
        await collect(make_model(handler))


async def test_connection_dropped_mid_stream_raises_model_error():
    model = replying(delta("Hel"), error=httpx.ReadError("reset"))
    out = []
    with pytest.raises(ModelError, match="^connection$"):
        async for piece in model.stream(HI, 50):
            out.append(piece)
    assert out == ["Hel"]


@pytest.mark.parametrize(
    "body",
    [
        delta("Hel"),  # ends without [DONE]
        b"data: not json\n\n" + DONE,
        data({"error": {"message": "overloaded"}}) + DONE,
    ],
)
async def test_broken_stream_raises_model_error(body):
    with pytest.raises(ModelError, match="^bad_response$"):
        await collect(replying(body))


async def test_empty_delta_and_keepalive_lines_are_skipped():
    body = (
        b": keep-alive\n\n\r\n"
        + data({"choices": [{"delta": {"role": "assistant", "content": ""}}]})
        + data({"choices": [{"delta": {"content": None}}]})
        + data({"choices": [{"delta": {}, "finish_reason": "stop"}]})
        + delta("ok").replace(b"\n", b"\r\n")
        + USAGE
        + DONE
    )
    assert await collect(replying(body)) == ["ok", Usage(12, 2)]


@pytest.mark.parametrize("status", [200, 401])
async def test_error_message_never_contains_the_api_key(status):
    # The service echoes the key back, both as an error body and as garbage in a stream.
    model = replying(f"data: bad key {KEY}\n\n".encode(), status=status)
    with pytest.raises(ModelError) as caught:
        await collect(model)
    assert KEY not in "".join(traceback.format_exception(caught.value))


async def test_closing_the_stream_closes_the_http_response():
    body = Body(delta("Hel"), delta("lo"), DONE)
    model = make_model(lambda request: httpx.Response(200, stream=body))
    stream = model.stream(HI, 50)
    assert await anext(stream) == "Hel"
    assert not body.closed
    await stream.aclose()
    assert body.closed


async def test_fake_streams_its_script_and_records_calls():
    fake = FakeChatModel(["a", "b"], complete_text="done")
    assert await collect(fake) == ["a", "b", Usage(10, 5)]
    assert await fake.complete(HI, 5) == ("done", Usage(10, 5))
    assert fake.calls == [HI]
    assert fake.complete_calls == [HI]
    assert not fake.cancelled


async def test_fake_with_an_exception_raises_it():
    fake = FakeChatModel(ModelError("timeout"))
    with pytest.raises(ModelError):
        await collect(fake)
    with pytest.raises(ModelError):
        await fake.complete(HI, 5)


async def test_fake_notes_being_closed_early():
    fake = FakeChatModel(["a", "b"])
    stream = fake.stream(HI, 5)
    await anext(stream)
    await stream.aclose()
    assert fake.cancelled


async def test_fake_notes_being_cancelled():
    fake = FakeChatModel(["a"], delay=60)
    task = asyncio.create_task(collect(fake))
    await asyncio.sleep(0)
    task.cancel()
    with pytest.raises(asyncio.CancelledError):
        await task
    assert fake.cancelled


async def test_fake_closed_after_the_whole_script_is_not_cancelled():
    fake = FakeChatModel(["a"])
    stream = fake.stream(HI, 5)
    await anext(stream)
    await stream.aclose()
    assert not fake.cancelled
