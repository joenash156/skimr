"""Research gaps (contract 6.7 ``gap_report``, F14).

1. ``count_coverage``: exact counts from the methods table and themes, per source:
   countries studied, years covered by each study period, designs (every design, 0 when
   unused, so "no experiments" can be cited), populations, and themes with fewer than
   2 sources.
2. One LLM call (``gaps@1``) writes at most 8 gaps, each citing counts and/or findings.
3. ``check_gap``: a cited count must exist in the counts with exactly that value, and a
   finding id must have been sent. Wrong citations are removed; a gap left with none is
   dropped (``dropped_count``). If more than 30% of the gaps are dropped (or there are
   none), the model is asked once more and the answer that kept more gaps wins.
"""

from __future__ import annotations

import json
import re
from collections import Counter
from collections.abc import Sequence
from dataclasses import dataclass, field
from typing import get_args

from pydantic import BaseModel, ConfigDict, Field

from app.llm.router import LLMRouter, ProviderUnavailable
from app.prompts import LANGUAGE_NAMES, excerpt, load_prompt
from app.schemas.extract import Design, Language
from app.schemas.gaps import (
    Gap,
    GapCounts,
    GapEvidence,
    GapFinding,
    GapMethods,
    GapTheme,
    ThinTheme,
)
from app.schemas.jobs import UsageRecord

MAX_GAPS = 8
MAX_GAP_CHARS = 500
MAX_PERIOD_YEARS = 50
MAX_POPULATIONS = 20
MAX_PROMPT_FINDINGS = 120
MAX_FINDING_CHARS = 300
RETRY_DROP_SHARE = 0.3
MAX_OUTPUT_TOKENS = 3072
DESIGNS: tuple[str, ...] = get_args(Design)
_NOT_WORD = re.compile(r"[^\w\s-]")


# ---------------------------------------------------------------- counts


def _population_key(text: str) -> str:
    return " ".join(_NOT_WORD.sub(" ", text.casefold()).split())[:80]


def count_coverage(methods: Sequence[GapMethods], themes: Sequence[GapTheme]) -> GapCounts:
    countries: Counter[str] = Counter()
    years: Counter[str] = Counter()
    designs: Counter[str] = Counter({d: 0 for d in DESIGNS})
    populations: Counter[str] = Counter()
    for m in methods:
        for code in {c.strip().upper() for c in m.countries if c.strip()}:
            countries[code] += 1
        start, end = m.period_start or m.period_end, m.period_end or m.period_start
        if start and end:
            start, end = min(start, end), max(start, end)
            for year in range(start, min(end, start + MAX_PERIOD_YEARS) + 1):
                years[str(year)] += 1
        if m.design:
            designs[m.design] += 1
        if m.population and (key := _population_key(m.population)):
            populations[key] += 1
    thin = [
        ThinTheme(theme_id=t.theme_id, source_count=len(set(t.source_ids)))
        for t in themes
        if len(set(t.source_ids)) < 2
    ]
    return GapCounts(
        countries=dict(sorted(countries.items())),
        years=dict(sorted(years.items())),
        designs={d: designs[d] for d in DESIGNS},
        populations=dict(populations.most_common(MAX_POPULATIONS)),
        thin_themes=thin,
    )


def count_lookup(counts: GapCounts) -> dict[str, int]:
    """Every citable path: ``designs.survey``, ``countries.GH``, ``thin_themes.7``..."""
    paths: dict[str, int] = {}
    for section in ("countries", "years", "designs", "populations"):
        for key, value in getattr(counts, section).items():
            paths[f"{section}.{key}"] = value
    for thin in counts.thin_themes:
        paths[f"thin_themes.{thin.theme_id}"] = thin.source_count
    return paths


# ---------------------------------------------------------------- the LLM's answer


class _CountRef(BaseModel):
    model_config = ConfigDict(extra="ignore")

    key: str = ""
    value: float | None = None


class _EvidenceReply(BaseModel):
    model_config = ConfigDict(extra="ignore")

    counts: list[_CountRef] = Field(default_factory=list)
    finding_ids: list[int] = Field(default_factory=list)


class _GapReply(BaseModel):
    model_config = ConfigDict(extra="ignore")

    text: str = ""
    evidence: _EvidenceReply = Field(default_factory=_EvidenceReply)


class GapsReply(BaseModel):
    model_config = ConfigDict(extra="ignore")

    gaps: list[_GapReply] = Field(default_factory=list)


@dataclass
class GapsResult:
    gaps: list[Gap]
    dropped_count: int
    usage: list[UsageRecord] = field(default_factory=list)


def check_gap(item: _GapReply, paths: dict[str, int], finding_ids: set[int]) -> Gap | None:
    """The gap with only correct citations, or None if none are left (or no text)."""
    text = " ".join(item.text.split())[:MAX_GAP_CHARS]
    if not text:
        return None
    counts: dict[str, int] = {}
    for ref in item.evidence.counts:
        key = ref.key.strip()
        if key in paths and ref.value is not None and float(ref.value) == paths[key]:
            counts[key] = paths[key]
    ids = list(dict.fromkeys(i for i in item.evidence.finding_ids if i in finding_ids))
    if not counts and not ids:
        return None
    return Gap(text=text, evidence=GapEvidence(counts=counts, finding_ids=ids))


def _checked(reply: GapsReply, paths: dict[str, int], finding_ids: set[int]) -> GapsResult:
    gaps: list[Gap] = []
    seen: set[str] = set()
    dropped = 0
    for item in reply.gaps[:MAX_GAPS]:
        gap = check_gap(item, paths, finding_ids)
        if gap is None:
            dropped += 1
        elif gap.text.casefold() not in seen:
            seen.add(gap.text.casefold())
            gaps.append(gap)
    return GapsResult(gaps, dropped)


def user_message(
    question: str,
    counts: GapCounts,
    themes: Sequence[GapTheme],
    findings: Sequence[GapFinding],
    language: Language,
) -> str:
    theme_lines = [
        f"- theme {t.theme_id}: {' '.join(t.name.split())} ({len(set(t.source_ids))} sources)"
        for t in themes
    ]
    parts = [
        f"Output language: {LANGUAGE_NAMES[language]}.",
        f"Research question: {' '.join(question.split())}",
        "",
        "<counts>",
        json.dumps(counts.model_dump(mode="json"), ensure_ascii=False),
        "</counts>",
        "",
        "Themes:",
        *(theme_lines or ["(none)"]),
        "",
        "Findings:",
    ]
    parts.extend(
        excerpt(f.text[:MAX_FINDING_CHARS], finding_id=f.finding_id, source_id=f.source_id)
        for f in findings
    )
    return "\n".join(parts)


def write_gaps(
    router: LLMRouter,
    question: str,
    counts: GapCounts,
    themes: Sequence[GapTheme],
    findings: Sequence[GapFinding],
    language: Language,
) -> GapsResult:
    """Raises ``ProviderUnavailable`` if the first call finds no provider."""
    prompt = load_prompt("gaps")
    shown = list(findings[:MAX_PROMPT_FINDINGS])
    user = user_message(question, counts, themes, shown, language)
    paths = count_lookup(counts)
    ids = {f.finding_id for f in shown}

    first = router.generate(prompt.text, user, GapsReply, MAX_OUTPUT_TOKENS)
    usage = list(first.usage)
    best = _checked(first.value, paths, ids)
    total = len(best.gaps) + best.dropped_count
    if not total or best.dropped_count / total > RETRY_DROP_SHARE:
        retry_user = (
            f"{user}\n\nYour previous answer cited counts or findings that don't exist or have "
            "other values. Cite only keys from <counts> with their exact values, and only "
            "finding ids that were given."
        )
        try:
            retry = router.generate(prompt.text, retry_user, GapsReply, MAX_OUTPUT_TOKENS)
        except ProviderUnavailable as exc:
            usage.extend(exc.usage)
        else:
            usage.extend(retry.usage)
            second = _checked(retry.value, paths, ids)
            if len(second.gaps) > len(best.gaps):
                best = second
    return GapsResult(best.gaps, best.dropped_count, usage)
