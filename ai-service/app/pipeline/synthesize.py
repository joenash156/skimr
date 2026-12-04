"""Evidence-backed synthesis of one theme (spec 6.3 "Synthesize", 6.4; contract 6.4).

The theme's chunks go to the LLM as ``<source_excerpt chunk_id="...">``. Every item it
returns is checked before it is kept (spec 6.4):

1. a finding's ``chunk_id`` must be one of the chunks shown in the prompt;
2. its quote must pass ``evidence.verify`` against that chunk;
3. every ``supported_by`` key of an interpretation must name a finding that passed.

Failed items are removed and counted. If more than 30% fail, the call is retried once
with the list of failures, and the answer that kept more items wins.
"""

from __future__ import annotations

from collections.abc import Sequence
from dataclasses import dataclass, field
from typing import Generic, TypeVar

from pydantic import BaseModel, ConfigDict, Field

from app.llm.router import LLMRouter, ProviderUnavailable
from app.pipeline.evidence import normalize, verify
from app.prompts import LANGUAGE_NAMES, excerpt, load_prompt
from app.schemas.extract import Language
from app.schemas.jobs import UsageRecord
from app.schemas.themes import Interpretation, SynthesisChunk, SynthesisFinding

MAX_FINDINGS = 8
MAX_INTERPRETATIONS = 4
MAX_INPUT_CHARS = 24_000  # same budget as method extraction (Groq's free tier)
MAX_TEXT_CHARS = 500
MAX_KEY_CHARS = 20
MIN_QUOTE_CHARS = 8
RETRY_DROP_RATIO = 0.30
MAX_OUTPUT_TOKENS = 8192


# ---------------------------------------------------------------- what the LLM returns


class _Finding(BaseModel):
    model_config = ConfigDict(extra="ignore")

    key: str = ""
    text: str = ""
    chunk_id: int | None = None
    quote: str | None = None


class _Interpretation(BaseModel):
    model_config = ConfigDict(extra="ignore")

    text: str = ""
    supported_by: list[str] = Field(default_factory=list)


class SynthesisReply(BaseModel):
    model_config = ConfigDict(extra="ignore")

    findings: list[_Finding] = Field(default_factory=list)
    interpretations: list[_Interpretation] = Field(default_factory=list)


# ---------------------------------------------------------------- checking


@dataclass
class Checked:
    findings: list[SynthesisFinding] = field(default_factory=list)
    interpretations: list[Interpretation] = field(default_factory=list)
    total: int = 0
    dropped: int = 0
    failures: list[str] = field(default_factory=list)

    @property
    def kept(self) -> int:
        return self.total - self.dropped


def _clean(text: str) -> str:
    return " ".join(text.split())[:MAX_TEXT_CHARS]


def check_reply(reply: SynthesisReply, shown: dict[int, str]) -> Checked:
    """Apply the spec 6.4 checks. ``shown`` maps the chunk ids in the prompt to their text."""
    checked = Checked()
    keys: set[str] = set()
    for position, item in enumerate(reply.findings[:MAX_FINDINGS]):
        text = _clean(item.text)
        if not text:
            continue  # no claim, so nothing to drop
        checked.total += 1
        key = item.key.strip()[:MAX_KEY_CHARS]
        chunk_id, quote = item.chunk_id, item.quote or ""
        chunk = shown.get(chunk_id) if chunk_id is not None else None
        problem = None
        if not key or key in keys:
            problem = "missing or repeated key"
        elif chunk_id is None or chunk is None:
            problem = "chunk_id was not one of the excerpts"
        elif len(normalize(quote)) < MIN_QUOTE_CHARS or not verify(quote, chunk):
            problem = "quote is not a verbatim copy of that excerpt"
        if problem or chunk_id is None:
            checked.dropped += 1
            checked.failures.append(f"findings[{position}] ({problem})")
            continue
        keys.add(key)
        checked.findings.append(
            SynthesisFinding(key=key, text=text, chunk_id=chunk_id, quote=quote)
        )
    for position, interpretation in enumerate(reply.interpretations[:MAX_INTERPRETATIONS]):
        text = _clean(interpretation.text)
        if not text:
            continue
        checked.total += 1
        support = list(dict.fromkeys(k.strip() for k in interpretation.supported_by))
        if not support or any(k not in keys for k in support):
            checked.dropped += 1
            checked.failures.append(
                f"interpretations[{position}] (supported_by must name kept findings)"
            )
            continue
        checked.interpretations.append(Interpretation(text=text, supported_by=support))
    return checked


# ---------------------------------------------------------------- the call


@dataclass
class ThemeResult:
    checked: Checked
    usage: list[UsageRecord]


def select_chunks(chunks: Sequence[SynthesisChunk]) -> list[SynthesisChunk]:
    """The chunks that fit the prompt budget, in the order PHP ranked them."""
    chosen: list[SynthesisChunk] = []
    used = 0
    for chunk in chunks:
        if chosen and used + len(chunk.text) > MAX_INPUT_CHARS:
            break
        chosen.append(chunk)
        used += len(chunk.text)
    return chosen


def _user_message(
    name: str,
    description: str,
    question: str,
    chunks: Sequence[SynthesisChunk],
    language: Language,
) -> str:
    parts = [
        f"Output language: {LANGUAGE_NAMES[language]}.",
        "",
        f"<theme_name>{_clean(name)}</theme_name>",
        f"<theme_description>{_clean(description)}</theme_description>",
        f"<research_question>{_clean(question) or '(none given)'}</research_question>",
        "",
        "Excerpts:",
    ]
    for chunk in chunks:
        parts.append(
            excerpt(
                chunk.text,
                chunk_id=chunk.chunk_id,
                source_id=chunk.source_id,
                source_type=chunk.source_type,
            )
        )
    # Repeated last: after many excerpts in another language, the model wrote its
    # findings in that language (B6 evaluation, fr-es project).
    parts += [
        "",
        f'Write every "text" in {LANGUAGE_NAMES[language]}, even when the excerpts are in'
        " another language. Quotes stay exactly as they are in the excerpt.",
    ]
    return "\n".join(parts)


def _retry_message(first: str, failures: Sequence[str]) -> str:
    return (
        first
        + "\n\nYour previous answer had items that failed the checks: "
        + "; ".join(failures)
        + ". Copy every quote exactly from the one excerpt its chunk_id names, use only"
        " chunk_ids of the excerpts above, and make supported_by name only your findings."
    )


R = TypeVar("R", bound=SynthesisReply)


@dataclass
class CheckedReply(Generic[R]):
    """The reply that was kept (the first, or a better retry) and its checks."""

    reply: R
    checked: Checked
    usage: list[UsageRecord]


def generate_checked(
    router: LLMRouter, system: str, user: str, model: type[R], shown: dict[int, str]
) -> CheckedReply[R]:
    """One call, checked with ``check_reply``. If more than 30% of the items fail, ask
    once more with the failures listed and keep whichever answer kept more items.
    Raises ``ProviderUnavailable`` if the first call finds no provider; an outage on the
    retry keeps the first answer. Used by ``synthesize`` and ``chat_answer``."""
    first = router.generate(system, user, model, MAX_OUTPUT_TOKENS)
    out = CheckedReply(first.value, check_reply(first.value, shown), list(first.usage))
    checked = out.checked
    if checked.total and checked.dropped / checked.total > RETRY_DROP_RATIO:
        try:
            retry = router.generate(
                system, _retry_message(user, checked.failures), model, MAX_OUTPUT_TOKENS
            )
        except ProviderUnavailable as exc:
            out.usage.extend(exc.usage)
        else:
            out.usage.extend(retry.usage)
            second = check_reply(retry.value, shown)
            if second.kept >= checked.kept:
                out.reply, out.checked = retry.value, second
    return out


def synthesize_theme(
    router: LLMRouter,
    name: str,
    description: str,
    question: str,
    chunks: Sequence[SynthesisChunk],
    language: Language,
) -> ThemeResult:
    """Findings and interpretations for one theme. Raises ``ProviderUnavailable`` if the
    first call finds no provider."""
    prompt = load_prompt("synthesize")
    chosen = select_chunks(chunks)
    shown = {c.chunk_id: c.text for c in chosen}
    user = _user_message(name, description, question, chosen, language)
    out = generate_checked(router, prompt.text, user, SynthesisReply, shown)
    return ThemeResult(out.checked, out.usage)
