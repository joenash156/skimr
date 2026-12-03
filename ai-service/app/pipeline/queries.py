"""Suggested searches for a project (contract 6.5 ``suggest_queries``, F21).

One LLM call (``queries@1``) turns the research question, theme names and keywords into
5-8 search queries with a one-sentence rationale each. Answers are cleaned (operators,
quotes and trailing punctuation removed), overlong ones are dropped and duplicates
(same words, any order or case) are removed. If fewer than 5 good queries remain, the
model is asked once more and new distinct queries are added from the second answer.
"""

from __future__ import annotations

import re
from collections.abc import Sequence
from dataclasses import dataclass, field

from pydantic import BaseModel, ConfigDict, Field

from app.llm.router import LLMRouter, ProviderUnavailable
from app.prompts import LANGUAGE_NAMES, load_prompt
from app.schemas.extract import Language
from app.schemas.jobs import UsageRecord

MIN_QUERIES = 5
MAX_QUERIES = 8
MAX_QUERY_WORDS = 12
MAX_QUERY_CHARS = 150
MAX_RATIONALE_CHARS = 300
MAX_OUTPUT_TOKENS = 1536
_OPERATORS = re.compile(r"\b(?:AND|OR|NOT)\b|[\"“”«»]|\b[a-z_]+:(?=\S)")
_TRIM = " \t.,;:?!-'"
_TAG = re.compile(r"<\s*/?\s*project", re.IGNORECASE)


class _Query(BaseModel):
    model_config = ConfigDict(extra="ignore")

    text: str = ""
    rationale: str = ""


class QueriesReply(BaseModel):
    model_config = ConfigDict(extra="ignore")

    queries: list[_Query] = Field(default_factory=list)


@dataclass(frozen=True)
class Query:
    text: str
    rationale: str


@dataclass
class QueriesResult:
    queries: list[Query]
    usage: list[UsageRecord] = field(default_factory=list)


def clean_query(text: str) -> str:
    words = _OPERATORS.sub(" ", text).split()
    return " ".join(words).strip(_TRIM)


def _key(text: str) -> tuple[str, ...]:
    return tuple(sorted(set(re.findall(r"\w+", text.casefold()))))


def _accept(found: list[Query], seen: set[tuple[str, ...]], item: _Query) -> None:
    text = clean_query(item.text)
    rationale = " ".join(item.rationale.split())[:MAX_RATIONALE_CHARS]
    if not text or len(text) > MAX_QUERY_CHARS or len(text.split()) > MAX_QUERY_WORDS:
        return
    key = _key(text)
    if not rationale or not key or key in seen:
        return
    seen.add(key)
    found.append(Query(text, rationale))


def _defuse(text: str) -> str:
    return _TAG.sub("[project", " ".join(text.split()))


def user_message(
    question: str, theme_names: Sequence[str], keywords: Sequence[str], language: Language
) -> str:
    lines = [f"Output language: {LANGUAGE_NAMES[language]}.", "", "<project>"]
    lines.append(f"Research question: {_defuse(question)}")
    themes = "; ".join(_defuse(t) for t in theme_names if t.strip()) or "(none yet)"
    lines.append(f"Themes so far: {themes}")
    words = ", ".join(_defuse(k) for k in keywords if k.strip()) or "(none yet)"
    lines.append(f"Keywords from the sources: {words}")
    lines.append("</project>")
    return "\n".join(lines)


def suggest_queries(
    router: LLMRouter,
    question: str,
    theme_names: Sequence[str],
    keywords: Sequence[str],
    language: Language,
) -> QueriesResult:
    """5-8 distinct queries (fewer only if two answers didn't give enough good ones).

    Raises ``ProviderUnavailable`` if the first call finds no provider."""
    prompt = load_prompt("queries")
    user = user_message(question, theme_names, keywords, language)
    first = router.generate(prompt.text, user, QueriesReply, MAX_OUTPUT_TOKENS)
    usage = list(first.usage)
    found: list[Query] = []
    seen: set[tuple[str, ...]] = set()
    for item in first.value.queries:
        _accept(found, seen, item)

    if len(found) < MIN_QUERIES:
        already = "; ".join(q.text for q in found) or "none"
        retry_user = (
            f"{user}\n\nYour previous answer gave only {len(found)} usable queries ({already})."
            f" Give {MIN_QUERIES} to {MAX_QUERIES} different queries of at most"
            f" {MAX_QUERY_WORDS} plain keywords, each with a one-sentence rationale."
        )
        try:
            retry = router.generate(prompt.text, retry_user, QueriesReply, MAX_OUTPUT_TOKENS)
        except ProviderUnavailable as exc:
            usage.extend(exc.usage)
        else:
            usage.extend(retry.usage)
            for item in retry.value.queries:
                _accept(found, seen, item)
    return QueriesResult(found[:MAX_QUERIES], usage)
