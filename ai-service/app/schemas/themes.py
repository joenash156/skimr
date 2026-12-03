"""``cluster_project`` and ``synthesize`` payloads and results (contract 6.3, 6.4).

Payloads are strict (unknown fields are rejected with 422). PHP sends real ids and the
results echo them back; Python never invents ids.
"""

from __future__ import annotations

import math
from typing import Annotated

from pydantic import BaseModel, ConfigDict, Field, field_validator

from app.pipeline.embed import EMBEDDING_DIM
from app.schemas.extract import Language, WorkType

MAX_CHUNK_CHARS = 20_000


class _Strict(BaseModel):
    model_config = ConfigDict(extra="forbid")


def _unique(ids: list[int], what: str) -> None:
    if len(set(ids)) != len(ids):
        raise ValueError(f"{what} must be unique")


# ---------------------------------------------------------------- cluster_project


class Sample(_Strict):
    chunk_id: int
    text: str = Field(min_length=1, max_length=MAX_CHUNK_CHARS)


class ClusterSource(_Strict):
    source_id: int
    vector: list[float] = Field(min_length=EMBEDDING_DIM, max_length=EMBEDDING_DIM)
    samples: list[Sample] = Field(min_length=1, max_length=5)

    @field_validator("vector")
    @classmethod
    def _finite(cls, vector: list[float]) -> list[float]:
        if not all(math.isfinite(v) for v in vector):
            raise ValueError("vector values must be finite numbers")
        return vector


class ClusterProjectPayload(_Strict):
    language: Language
    sources: list[ClusterSource] = Field(min_length=2, max_length=30)

    @field_validator("sources")
    @classmethod
    def _unique_sources(cls, sources: list[ClusterSource]) -> list[ClusterSource]:
        _unique([s.source_id for s in sources], "source_id")
        return sources


class Theme(BaseModel):
    name: str
    description: str
    source_ids: list[int]
    scores: list[Annotated[float, Field(ge=0, le=1)]]


class ClusterProjectResult(BaseModel):
    prompt_version: str | None = None
    themes: list[Theme]
    unclustered: list[int] = Field(default_factory=list)


# ---------------------------------------------------------------- synthesize


class SynthesisChunk(_Strict):
    chunk_id: int
    source_id: int
    source_type: WorkType
    text: str = Field(min_length=1, max_length=MAX_CHUNK_CHARS)


class SynthesisTheme(_Strict):
    theme_id: int
    name: str = Field(min_length=1, max_length=200)
    description: str = Field(default="", max_length=1000)
    chunks: list[SynthesisChunk] = Field(min_length=1, max_length=12)

    @field_validator("chunks")
    @classmethod
    def _unique_chunks(cls, chunks: list[SynthesisChunk]) -> list[SynthesisChunk]:
        _unique([c.chunk_id for c in chunks], "chunk_id")
        return chunks


class SynthesizePayload(_Strict):
    language: Language
    research_question: str = Field(default="", max_length=1000)
    themes: list[SynthesisTheme] = Field(min_length=1, max_length=6)

    @field_validator("themes")
    @classmethod
    def _unique_themes(cls, themes: list[SynthesisTheme]) -> list[SynthesisTheme]:
        _unique([t.theme_id for t in themes], "theme_id")
        return themes


class SynthesisFinding(BaseModel):
    key: str
    text: str
    chunk_id: int
    quote: str


class Interpretation(BaseModel):
    text: str
    supported_by: list[str]


class ThemeSynthesis(BaseModel):
    theme_id: int
    findings: list[SynthesisFinding] = Field(default_factory=list)
    interpretations: list[Interpretation] = Field(default_factory=list)
    dropped_count: int = Field(default=0, ge=0)


class SynthesizeResult(BaseModel):
    prompt_version: str
    themes: list[ThemeSynthesis]
    dropped_count: int = Field(default=0, ge=0)
