"""Method and key-finding extraction (spec 6.3 "Method extraction", 6.4, brief B2).

The Methods and Results chunks go to the LLM as ``<source_excerpt chunk_ordinal="n">``.
Every field it returns must carry a quote that passes ``evidence.verify`` against the
chunk it names; a field that fails is set to null and counted in ``dropped_count``. If
more than 30% of the items fail, the call is retried once with the list of failures.

Chunks are referred to by their position in the list given to ``extract_methods``; the
caller maps that back to a ``chunk_ordinal`` (extract_source) or ``chunk_id``
(compare_methods).
"""

from __future__ import annotations

import re
from collections.abc import Sequence
from dataclasses import dataclass, field
from typing import Any, get_args

from pydantic import BaseModel, ConfigDict, Field

from app.llm.router import LLMRouter, ProviderUnavailable
from app.pipeline.evidence import normalize, verify
from app.prompts import excerpt, load_prompt
from app.schemas.extract import Design, Language, SectionKind
from app.schemas.jobs import UsageRecord

DESIGNS: frozenset[str] = frozenset(get_args(Design))

METHOD_SECTIONS: tuple[SectionKind, ...] = ("methods", "results")
MAX_INPUT_CHUNKS = 20
MAX_INPUT_CHARS = 24_000  # about 6k tokens: fits Groq's free-tier limits as well as Gemini's
MAX_FINDINGS = 6
MIN_QUOTE_CHARS = 8
RETRY_DROP_RATIO = 0.30
MAX_OUTPUT_TOKENS = 8192
FIELDS = (
    "design", "sample_size", "countries", "period_start", "period_end",
    "data_collection", "analysis", "population",
)
_COUNTRY = re.compile(r"^[A-Z]{2}$")
_LANGUAGE_NAMES: dict[Language, str] = {"en": "English", "fr": "French", "es": "Spanish"}


# ---------------------------------------------------------------- what the LLM returns
# Lenient on extra keys and loose on value types: values are checked below, field by field.


class _Item(BaseModel):
    model_config = ConfigDict(extra="ignore")

    chunk_ordinal: int | None = None
    quote: str | None = None


class _TextItem(_Item):
    value: str | None = None


class _IntItem(_Item):
    value: int | str | None = None


class _ListItem(_Item):
    value: list[str] | str | None = None


class _Methods(BaseModel):
    model_config = ConfigDict(extra="ignore")

    design: _TextItem | None = None
    sample_size: _IntItem | None = None
    countries: _ListItem | None = None
    period_start: _IntItem | None = None
    period_end: _IntItem | None = None
    data_collection: _TextItem | None = None
    analysis: _TextItem | None = None
    population: _TextItem | None = None


class _Finding(_Item):
    text: str = ""


class MethodsReply(BaseModel):
    model_config = ConfigDict(extra="ignore")

    methods_described: bool
    methods: _Methods | None = None
    findings: list[_Finding] = Field(default_factory=list)


# ---------------------------------------------------------------- what we return


@dataclass(frozen=True)
class InputChunk:
    section_kind: SectionKind
    page: int
    text: str


@dataclass(frozen=True)
class Evidence:
    ref: int  # position in the input list
    quote: str


@dataclass
class MethodsResult:
    values: dict[str, Any] | None  # None: no method described, or nothing verified
    evidence: dict[str, Evidence]
    findings: list[tuple[str, Evidence]]
    dropped_count: int
    prompt_version: str | None
    usage: list[UsageRecord] = field(default_factory=list)
    called: bool = False


def select_chunks(chunks: Sequence[InputChunk]) -> list[int]:
    """Positions of the chunks to send: Methods first, then Results, within the budget."""
    chosen: list[int] = []
    used = 0
    for kind in METHOD_SECTIONS:
        for position, chunk in enumerate(chunks):
            if chunk.section_kind != kind:
                continue
            if len(chosen) >= MAX_INPUT_CHUNKS or used + len(chunk.text) > MAX_INPUT_CHARS:
                return chosen
            chosen.append(position)
            used += len(chunk.text)
    return chosen


def _as_int(value: Any) -> int | None:
    if isinstance(value, bool):
        return None
    if isinstance(value, int):
        return value
    if isinstance(value, str) and re.fullmatch(r"\s*\d{1,3}(?:[ ,.]\d{3})*\s*|\s*\d+\s*", value):
        return int(re.sub(r"\D", "", value))
    return None


def _clean_value(name: str, value: Any) -> Any:
    """The value in contract form, or None if it isn't a usable value."""
    if name == "design":
        text = str(value or "").strip().lower().replace(" ", "_").replace("-", "_")
        return (text if text in DESIGNS else "other") if text else None
    if name == "sample_size":
        number = _as_int(value)
        return number if number is not None and 0 < number <= 100_000_000 else None
    if name in {"period_start", "period_end"}:
        year = _as_int(value)
        return year if year is not None and 1800 <= year <= 2100 else None
    if name == "countries":
        items = value.split(",") if isinstance(value, str) else value or []
        codes = sorted({str(c).strip().upper() for c in items if c})
        codes = [c for c in codes if _COUNTRY.match(c)]
        return codes or None
    text = " ".join(str(value or "").split())
    return text[:500] or None


@dataclass
class _Checked:
    values: dict[str, Any]
    evidence: dict[str, Evidence]
    findings: list[tuple[str, Evidence]]
    total: int
    dropped: int
    failures: list[str]


def _quote_ok(item: _Item, chunks: dict[int, str]) -> bool:
    if item.chunk_ordinal is None or item.quote is None:
        return False
    text = chunks.get(item.chunk_ordinal)
    return (
        text is not None
        and len(normalize(item.quote)) >= MIN_QUOTE_CHARS
        and verify(item.quote, text)
    )


def _evidence(item: _Item) -> Evidence:
    # Only called after _quote_ok, which rejects a missing ordinal or quote.
    return Evidence(item.chunk_ordinal or 0, item.quote or "")


def check_reply(reply: MethodsReply, chunks: dict[int, str]) -> _Checked:
    """Apply the evidence rule. ``chunks`` maps the ordinals shown to the model to text."""
    checked = _Checked({}, {}, [], 0, 0, [])
    if reply.methods_described and reply.methods is not None:
        for name in FIELDS:
            item = getattr(reply.methods, name)
            if item is None:
                continue
            value = _clean_value(name, item.value)
            if value is None:
                continue  # an empty or unusable value is not a claim, so not counted
            checked.total += 1
            if _quote_ok(item, chunks):
                checked.values[name] = value
                checked.evidence[name] = _evidence(item)
            else:
                checked.dropped += 1
                checked.failures.append(f"methods.{name} (chunk_ordinal {item.chunk_ordinal})")
        start, end = checked.values.get("period_start"), checked.values.get("period_end")
        if start is not None and end is not None and start > end:
            checked.values["period_start"], checked.values["period_end"] = end, start
            checked.evidence["period_start"], checked.evidence["period_end"] = (
                checked.evidence["period_end"], checked.evidence["period_start"],
            )
    for position, finding in enumerate(reply.findings[:MAX_FINDINGS]):
        text = " ".join(finding.text.split())[:500]
        if not text:
            continue
        checked.total += 1
        if _quote_ok(finding, chunks):
            checked.findings.append((text, _evidence(finding)))
        else:
            checked.dropped += 1
            checked.failures.append(f"findings[{position}] (chunk_ordinal {finding.chunk_ordinal})")
    return checked


def _user_message(chunks: Sequence[InputChunk], chosen: Sequence[int], language: Language) -> str:
    parts = [f"Output language: {_LANGUAGE_NAMES[language]}.", "", "Excerpts:"]
    for ordinal, position in enumerate(chosen):
        chunk = chunks[position]
        parts.append(
            excerpt(chunk.text, chunk_ordinal=ordinal, section=chunk.section_kind, page=chunk.page)
        )
    return "\n".join(parts)


def _retry_message(first: str, failures: Sequence[str]) -> str:
    return (
        first
        + "\n\nYour previous answer had quotes that are NOT verbatim copies of the excerpt"
        " they name: " + "; ".join(failures) + ". Copy each quote exactly from that one"
        " excerpt, or set the field to null."
    )


def extract_methods(
    router: LLMRouter, chunks: Sequence[InputChunk], language: Language
) -> MethodsResult:
    """Run method extraction. Skipped (no LLM call) when there is no Methods section.

    Raises ``ProviderUnavailable`` if every provider fails on the first call.
    """
    prompt = load_prompt("methods")
    if not any(c.section_kind == "methods" for c in chunks):
        return MethodsResult(None, {}, [], 0, None)
    chosen = select_chunks(chunks)
    shown = {ordinal: chunks[position].text for ordinal, position in enumerate(chosen)}
    user = _user_message(chunks, chosen, language)

    result = router.generate(prompt.text, user, MethodsReply, MAX_OUTPUT_TOKENS)
    usage = list(result.usage)
    checked = check_reply(result.value, shown)
    if checked.total and checked.dropped / checked.total > RETRY_DROP_RATIO:
        try:
            retry = router.generate(
                prompt.text, _retry_message(user, checked.failures), MethodsReply, MAX_OUTPUT_TOKENS
            )
        except ProviderUnavailable as exc:
            usage.extend(exc.usage)
        else:
            usage.extend(retry.usage)
            second = check_reply(retry.value, shown)
            kept_first = checked.total - checked.dropped
            if second.total - second.dropped >= kept_first:
                checked = second

    def to_input(evidence: Evidence) -> Evidence:
        return Evidence(chosen[evidence.ref], evidence.quote)

    values: dict[str, Any] | None = None
    if checked.values:
        values = {name: checked.values.get(name) for name in FIELDS}
    return MethodsResult(
        values=values,
        evidence={name: to_input(ev) for name, ev in checked.evidence.items()},
        findings=[(text, to_input(ev)) for text, ev in checked.findings],
        dropped_count=checked.dropped,
        prompt_version=prompt.version,
        usage=usage,
        called=True,
    )
