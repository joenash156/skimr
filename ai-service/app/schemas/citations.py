"""``citation_analysis`` payload and result (contract 6.6, F13). Payloads are strict."""

from __future__ import annotations

from typing import Literal

from pydantic import BaseModel, ConfigDict, Field, field_validator

MAX_SOURCES = 200
MAX_REFERENCES = 500


class _Strict(BaseModel):
    model_config = ConfigDict(extra="forbid")


class CitationReference(_Strict):
    reference_id: int
    raw_text: str = Field(default="", max_length=2000)
    doi: str | None = Field(default=None, max_length=300)
    title: str | None = Field(default=None, max_length=1000)
    year: int | None = Field(default=None, ge=1000, le=2100)


class CitationSource(_Strict):
    source_id: int
    doi: str | None = Field(default=None, max_length=300)
    title: str | None = Field(default=None, max_length=1000)
    year: int | None = Field(default=None, ge=1000, le=2100)
    openalex_id: str | None = Field(default=None, max_length=40)
    references: list[CitationReference] = Field(default_factory=list, max_length=MAX_REFERENCES)


class CitationAnalysisPayload(_Strict):
    sources: list[CitationSource] = Field(min_length=1, max_length=MAX_SOURCES)

    @field_validator("sources")
    @classmethod
    def _unique_ids(cls, sources: list[CitationSource]) -> list[CitationSource]:
        ids = [s.source_id for s in sources]
        if len(set(ids)) != len(ids):
            raise ValueError("source_id values must be unique")
        return sources


class CitationEdge(BaseModel):
    citing_source_id: int
    cited_source_id: int
    reference_id: int
    match_method: Literal["doi", "title"]
    confidence: float = Field(ge=0, le=1)


class SourceMetric(BaseModel):
    source_id: int
    in_degree: int = Field(ge=0)
    betweenness: float = Field(ge=0, le=1)


class CitedBy(BaseModel):
    source_id: int
    cited_by_count: int | None = Field(default=None, ge=0)
    provider: Literal["openalex", "semantic_scholar"] | None = None


class CitationAnalysisResult(BaseModel):
    edges: list[CitationEdge]
    metrics: list[SourceMetric]
    cited_by: list[CitedBy]
