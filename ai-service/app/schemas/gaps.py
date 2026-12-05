"""``gap_report`` payload and result (contract 6.7, F14). Payloads are strict."""

from __future__ import annotations

from typing import Annotated

from pydantic import BaseModel, ConfigDict, Field, StringConstraints

from app.schemas.extract import Design, Language

MAX_SOURCES = 200
MAX_THEMES = 30
MAX_FINDINGS = 300

Country = Annotated[str, StringConstraints(min_length=2, max_length=3)]


class _Strict(BaseModel):
    model_config = ConfigDict(extra="forbid")


class GapMethods(_Strict):
    source_id: int
    design: Design | None = None
    sample_size: int | None = Field(default=None, ge=0)
    countries: list[Country] = Field(default_factory=list, max_length=50)
    period_start: int | None = Field(default=None, ge=1000, le=2100)
    period_end: int | None = Field(default=None, ge=1000, le=2100)
    population: str | None = Field(default=None, max_length=500)


class GapTheme(_Strict):
    theme_id: int
    name: str = Field(max_length=200)
    source_ids: list[int] = Field(default_factory=list, max_length=MAX_SOURCES)


class GapFinding(_Strict):
    finding_id: int
    source_id: int
    text: str = Field(min_length=1, max_length=2000)


class GapReportPayload(_Strict):
    language: Language
    research_question: str = Field(min_length=1, max_length=2000)
    methods: list[GapMethods] = Field(default_factory=list, max_length=MAX_SOURCES)
    themes: list[GapTheme] = Field(default_factory=list, max_length=MAX_THEMES)
    findings: list[GapFinding] = Field(default_factory=list, max_length=MAX_FINDINGS)


class ThinTheme(BaseModel):
    theme_id: int
    source_count: int


class GapCounts(BaseModel):
    countries: dict[str, int]
    years: dict[str, int]
    designs: dict[str, int]
    populations: dict[str, int]
    thin_themes: list[ThinTheme]


class GapEvidence(BaseModel):
    counts: dict[str, int] = Field(default_factory=dict)
    finding_ids: list[int] = Field(default_factory=list)


class Gap(BaseModel):
    text: str
    evidence: GapEvidence


class GapReportResult(BaseModel):
    prompt_version: str
    counts: GapCounts
    gaps: list[Gap]
    dropped_count: int = Field(default=0, ge=0)
