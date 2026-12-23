"""The server-sent event format."""

import asyncio
import json
from collections.abc import AsyncIterator

from wprag.chat.graph import Event

HEARTBEAT = b": hb\n\n"


def encode(event: Event) -> bytes:
    # json escapes line breaks, so text cannot end the event or start another one.
    return f"event: {event.name}\ndata: {json.dumps(event.data)}\n\n".encode()


async def with_heartbeats(
    events: AsyncIterator[bytes], every: float = 15.0
) -> AsyncIterator[bytes]:
    """Passes the events on, with a comment line after each `every` seconds of silence."""

    async def read() -> bytes:
        return await anext(events)

    while True:
        # A task, because a timeout around anext would cancel the source.
        reading = asyncio.create_task(read())
        try:
            while not (await asyncio.wait({reading}, timeout=every))[0]:
                yield HEARTBEAT
            piece = reading.result()
        except StopAsyncIteration:
            return
        finally:
            reading.cancel()
        yield piece
