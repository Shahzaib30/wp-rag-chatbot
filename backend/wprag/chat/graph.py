"""Turns one visitor question into a guarded, cited answer, streamed as it is written."""

import re
from collections.abc import Awaitable, Callable
from contextlib import aclosing
from dataclasses import dataclass, replace
from typing import TypedDict

from langgraph.graph import END, START, StateGraph
from langgraph.runtime import Runtime

from wprag.chat import retrieve
from wprag.chat.prompts import (
    GREETING_TEXT,
    NO_ANSWER,
    REFUSAL_TEXT,
    answer_messages,
    rewrite_messages,
)
from wprag.chat.retrieve import Passage
from wprag.config import Settings
from wprag.db import tenant_session
from wprag.ingest.worker import passage_text
from wprag.llm.provider import ChatModel, Usage
from wprag.ml.embedder import Embedder
from wprag.ml.reranker import Reranker
from wprag.models import Site
from wprag.security.injection import is_attack, strip_suspicious

ANSWER_TOKENS = 600
REWRITE_TOKENS = 80
HISTORY_MESSAGES = 6
# Characters of the answer held back at its start, and after a bracket that may open a citation.
HELD_START = 12
HELD_BRACKET = 6

_GREETINGS = {
    "hi",
    "hello",
    "hey",
    "good morning",
    "good afternoon",
    "good evening",
    "thanks",
    "thank you",
}
_CITATION = re.compile(r"\[(\d+)\]")
_SIGNAL = re.compile(re.escape(NO_ANSWER), re.IGNORECASE)


@dataclass
class Event:
    name: str
    data: dict


@dataclass
class ChatResult:
    text: str
    sources: list[dict]
    answered: bool
    usage: Usage


@dataclass
class ChatDeps:
    embedder: Embedder
    reranker: Reranker
    chat_model: ChatModel
    settings: Settings


Emit = Callable[[Event], Awaitable[None]]


@dataclass
class _Context:
    site: Site
    history: list[dict]
    deps: ChatDeps
    emit: Emit


class _State(TypedDict, total=False):
    question: str  # rewritten by contextualize when there is history
    usage: Usage
    passages: list[Passage]
    excerpts: list[str]  # what the model reads of each passage
    draft: str  # empty if the model found no answer
    result: ChatResult


_Runtime = Runtime[_Context]


class _AnswerFilter:
    """Decides what of a streamed answer can be shown.

    Whatever feed and finish return is final: it holds no citation of a passage that does not
    exist, and no part of the no-answer signal.
    """

    def __init__(self, passages: int):
        self._passages = passages
        self._bracket = ""  # from the first "[" that may still become a citation
        self._pending = ""  # citations checked, but may still become the signal
        self.text = ""
        self.no_answer = False

    def feed(self, piece: str) -> str:
        self._pending += "".join(map(self._check_citation, piece))
        self._look_for_signal()
        if self.no_answer or (not self.text and len(self._pending) < HELD_START):
            return ""
        return self._release(len(self._pending) - self._signal_start())

    def finish(self) -> str:
        # The output limit can cut a citation in two.
        self._pending += re.sub(r"\[\d*$", "", self._bracket)
        self._bracket = ""
        self._look_for_signal()
        return "" if self.no_answer else self._release(len(self._pending))

    def _check_citation(self, char: str) -> str:
        """The text that is settled by one more character."""
        if not self._bracket and char != "[":
            return char
        self._bracket += char
        inside = self._bracket[self._bracket.rindex("[") + 1 :]
        if char == "]":
            if inside[:-1].isdecimal():
                before = self._bracket[: -len(inside) - 1]
                n = int(inside[:-1])
                if not 1 <= n <= self._passages:
                    # What stood before the marker can still open another one.
                    self._bracket = before
                    return ""
                self._bracket = f"{before}[{n}]"
        # A number is held however long it gets, or the end of its marker would be missed.
        elif len(inside) <= HELD_BRACKET or inside.isdecimal():
            return ""
        settled, self._bracket = self._bracket, ""
        return settled

    def _look_for_signal(self) -> None:
        self.no_answer = self.no_answer or bool(_SIGNAL.search(self._pending))

    def _signal_start(self) -> int:
        """The length of the longest end of the pending text that may begin the signal."""
        for length in range(len(NO_ANSWER) - 1, 0, -1):
            if self._pending[-length:].upper() == NO_ANSWER[:length]:
                return length
        return 0

    def _release(self, length: int) -> str:
        shown, self._pending = self._pending[:length], self._pending[length:]
        self.text += shown
        return shown


async def _reply(state: _State, emit: Emit, text: str, answered: bool = False) -> _State:
    await emit(Event("replace", {"text": text}))
    return {"result": ChatResult(text, [], answered, state["usage"])}


async def _refuse(state: _State, runtime: _Runtime) -> _State:
    return await _reply(state, runtime.context.emit, REFUSAL_TEXT)


async def _greet(state: _State, runtime: _Runtime) -> _State:
    return await _reply(state, runtime.context.emit, GREETING_TEXT, answered=True)


async def _dont_know(state: _State, runtime: _Runtime) -> _State:
    return await _reply(state, runtime.context.emit, runtime.context.site.dont_know_text)


async def _guard_input(state: _State) -> _State:
    return {"usage": Usage(0, 0)}


def _after_guard_input(state: _State) -> str:
    question = state["question"]
    if is_attack(question):
        return "refuse"
    if " ".join(re.sub(r"[^\w\s]", "", question.lower()).split()) in _GREETINGS:
        return "greet"
    return "contextualize"


async def _contextualize(state: _State, runtime: _Runtime) -> _State:
    history = runtime.context.history[-HISTORY_MESSAGES:]
    if not history:
        return {}
    rewritten, usage = await runtime.context.deps.chat_model.complete(
        rewrite_messages(state["question"], history), REWRITE_TOKENS
    )
    return {
        "question": " ".join(rewritten.split()) or state["question"],
        "usage": _sum(state["usage"], usage),
    }


async def _retrieve(state: _State, runtime: _Runtime) -> _State:
    site, embedder = runtime.context.site, runtime.context.deps.embedder
    question = state["question"]
    embedding = await embedder.embed_query(question)
    # Open for the search only: a connection must not wait for a model.
    async with tenant_session(site.id) as session:
        passages = await retrieve.search(
            session, site, question, embedder, query_embedding=embedding
        )
    return {"passages": passages}


async def _rerank(state: _State, runtime: _Runtime) -> _State:
    deps = runtime.context.deps
    passages = await retrieve.rerank(
        state["question"],
        state["passages"],
        deps.reranker,
        deps.settings.rerank_candidates,
        deps.settings.rerank_keep,
        deps.settings.rerank_threshold,
    )
    return {"passages": passages}


async def _guard_context(state: _State) -> _State:
    cleaned = [replace(p, text=strip_suspicious(p.text)) for p in state["passages"]]
    passages = [p for p in cleaned if p.text.strip()]
    # Titles and headings are page text too. The passage keeps its title for the sources.
    excerpts = [
        passage_text(strip_suspicious(p.title), strip_suspicious(p.heading_path), p.text)
        for p in passages
    ]
    return {"passages": passages, "excerpts": excerpts}


async def _generate(state: _State, runtime: _Runtime) -> _State:
    emit = runtime.context.emit
    answer = _AnswerFilter(len(state["passages"]))
    usage = state["usage"]
    messages = answer_messages(state["question"], state["excerpts"])
    # Closed at once if the chat is cancelled or the visitor cannot be reached.
    async with aclosing(runtime.context.deps.chat_model.stream(messages, ANSWER_TOKENS)) as stream:
        async for piece in stream:
            if isinstance(piece, Usage):
                usage = _sum(usage, piece)
            elif text := answer.feed(piece):
                await emit(Event("token", {"text": text}))
    rest = answer.finish()
    # Without a citation the answer is about to be replaced, so the rest need not flash by.
    if rest and _CITATION.search(answer.text):
        await emit(Event("token", {"text": rest}))
    return {"draft": "" if answer.no_answer else answer.text, "usage": usage}


async def _verify(state: _State, runtime: _Runtime) -> _State:
    # The filter let only citations of existing passages through.
    cited = sorted({int(n) for n in _CITATION.findall(state["draft"])})
    if not cited:
        return await _dont_know(state, runtime)
    sources: dict[str, dict] = {}
    for n in cited:
        passage = state["passages"][n - 1]
        sources.setdefault(passage.url, {"n": n, "title": passage.title, "url": passage.url})
    result = ChatResult(state["draft"], list(sources.values()), True, state["usage"])
    await runtime.context.emit(Event("sources", {"sources": result.sources}))
    return {"result": result}


def _sum(a: Usage, b: Usage) -> Usage:
    return Usage(a.input_tokens + b.input_tokens, a.output_tokens + b.output_tokens)


def _if_passages(next_node: str) -> Callable[[_State], str]:
    return lambda state: next_node if state["passages"] else "dont_know"


def _build():
    graph = StateGraph(_State, context_schema=_Context)
    graph.add_node("guard_input", _guard_input)
    graph.add_node("contextualize", _contextualize)
    graph.add_node("retrieve", _retrieve)
    graph.add_node("rerank", _rerank)
    graph.add_node("guard_context", _guard_context)
    graph.add_node("generate", _generate)
    graph.add_node("verify", _verify)
    graph.add_node("refuse", _refuse)
    graph.add_node("greet", _greet)
    graph.add_node("dont_know", _dont_know)

    graph.add_edge(START, "guard_input")
    graph.add_conditional_edges(
        "guard_input", _after_guard_input, ["refuse", "greet", "contextualize"]
    )
    graph.add_edge("contextualize", "retrieve")
    graph.add_edge("retrieve", "rerank")
    graph.add_conditional_edges(
        "rerank", _if_passages("guard_context"), ["guard_context", "dont_know"]
    )
    graph.add_conditional_edges(
        "guard_context", _if_passages("generate"), ["generate", "dont_know"]
    )
    graph.add_edge("generate", "verify")
    for last in ("refuse", "greet", "dont_know", "verify"):
        graph.add_edge(last, END)
    return graph.compile()


_GRAPH = _build()


async def run_chat(
    site: Site, question: str, history: list[dict], deps: ChatDeps, emit: Emit
) -> ChatResult:
    """Answers a masked question, given the conversation so far, oldest message first.

    Emits token, replace and sources events. A ModelError is passed on to the caller.
    """
    # Events go straight to the caller rather than through LangGraph's stream writer, which would
    # queue them: this way a slow or departed visitor holds up or ends the model call.
    state = await _GRAPH.ainvoke(
        {"question": question}, context=_Context(site, history, deps, emit)
    )
    return state["result"]
