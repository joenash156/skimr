"""Chat with your sources (spec 6.3 "Chat", F15 stretch; contract 6.8).

The question is answered from the chunks PHP found for it, under the same checks as
``synthesize`` (spec 6.4): every finding's quote must be verbatim from the excerpt it
names, and interpretations may only rest on findings that passed. The free-text answer
is kept only if at least one finding survives; otherwise the reply is "not supported",
so the chat never says something the sources do not back.
"""

from __future__ import annotations

import re
from collections.abc import Sequence
from dataclasses import dataclass

from app.llm.router import LLMRouter
from app.pipeline.synthesize import Checked, SynthesisReply, generate_checked
from app.prompts import LANGUAGE_NAMES, excerpt, load_prompt
from app.schemas.chat import ChatChunk, ChatMessage, ChatReason
from app.schemas.extract import Language
from app.schemas.jobs import UsageRecord

MAX_INPUT_CHARS = 24_000  # the synthesize budget (Groq's free tier)
MAX_ANSWER_CHARS = 1500
HISTORY_MESSAGE_CHARS = 1000  # earlier messages are context, not evidence

# Tags the prompt gives meaning to; written inside untrusted text they are defused.
_OUR_TAGS = re.compile(r"<\s*(/?)\s*(question|history_message)", re.IGNORECASE)


class ChatReply(SynthesisReply):
    answer: str | None = None


@dataclass
class ChatOutcome:
    answer: str | None
    checked: Checked
    reason: ChatReason | None
    usage: list[UsageRecord]


def _defuse(text: str) -> str:
    return _OUR_TAGS.sub(r"[\1\2", " ".join(text.split()))


def select_chunks(chunks: Sequence[ChatChunk]) -> list[ChatChunk]:
    """The chunks that fit the prompt budget, in the order PHP ranked them."""
    chosen: list[ChatChunk] = []
    used = 0
    for chunk in chunks:
        if chosen and used + len(chunk.text) > MAX_INPUT_CHARS:
            break
        chosen.append(chunk)
        used += len(chunk.text)
    return chosen


def user_message(
    question: str,
    chunks: Sequence[ChatChunk],
    history: Sequence[ChatMessage],
    language: Language,
) -> str:
    parts = [f"Output language: {LANGUAGE_NAMES[language]}.", "", "Excerpts:"]
    parts += [excerpt(c.text, chunk_id=c.chunk_id, source_id=c.source_id) for c in chunks]
    if history:
        parts += ["", "Conversation so far (oldest first):"]
        for message in history:
            text = _defuse(message.text)[:HISTORY_MESSAGE_CHARS]
            parts.append(f'<history_message role="{message.role}">{text}</history_message>')
    parts += [
        "",
        f"<question>{_defuse(question)}</question>",
        "",
        f'Write "answer" and every "text" in {LANGUAGE_NAMES[language]}.',
    ]
    return "\n".join(parts)


def answer_question(
    router: LLMRouter,
    question: str,
    chunks: Sequence[ChatChunk],
    history: Sequence[ChatMessage],
    language: Language,
) -> ChatOutcome:
    """Answer from the chunks, or say it is not supported. Raises ``ProviderUnavailable``
    if the first call finds no provider."""
    chosen = select_chunks(chunks)
    if not chosen:
        return ChatOutcome(None, Checked(), "not_supported", [])
    shown = {c.chunk_id: c.text for c in chosen}
    prompt = load_prompt("chat")
    user = user_message(question, chosen, history, language)
    out = generate_checked(router, prompt.text, user, ChatReply, shown)

    answer = " ".join((out.reply.answer or "").split())[:MAX_ANSWER_CHARS]
    if not answer or not out.checked.findings:
        empty = Checked(total=out.checked.total, dropped=out.checked.dropped)
        return ChatOutcome(None, empty, "not_supported", out.usage)
    return ChatOutcome(answer, out.checked, None, out.usage)
