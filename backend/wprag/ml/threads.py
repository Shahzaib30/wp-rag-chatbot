"""Running a model off the event loop."""

import asyncio
from collections.abc import Callable
from typing import TypeVar

T = TypeVar("T")


async def run_alone(lock: asyncio.Lock, call: Callable[[], T]) -> T:
    """Run a blocking call in a thread, holding the lock until the thread has ended.

    Cancelling the caller cannot stop the thread, so it does not release the lock either.
    """
    await lock.acquire()
    running = asyncio.ensure_future(asyncio.to_thread(call))

    def ended(task: asyncio.Future) -> None:
        lock.release()
        if not task.cancelled():
            task.exception()  # read, as a cancelled caller never will

    running.add_done_callback(ended)
    return await asyncio.shield(running)
