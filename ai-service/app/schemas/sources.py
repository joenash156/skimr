"""``extract_source`` and ``compare_methods`` payloads and results (contract 6.1, 6.2).

Payloads are strict (unknown fields are rejected with 422). Only ``input.kind = "pdf"``
exists so far; the other kinds arrive in B4 and B5.
"""

from __future__ import annotations

from typing import Literal

from pydantic import BaseModel, ConfigDict, Field

from app.schemas.extract import Design, Language, Reference, Section, SectionKind, SourceMetadata

SourceStatus = Literal["ready", "unreadable", "abstract_only"]
MethodsStatus = Literal["ok", "not_found", "failed"]


class _Strict(BaseModel):
    model_config = ConfigDict(extra="forbid")


# ---------------------------------------------------------------- extract_source


class PdfInput(_Strict):
    kind: Literal["pdf"]
    file_url: str = Field(min_length=8, max_length=4096)


class ExtractSourcePayload(_Strict):
    source_uuid: str = Field(min_length=1, max_length=64)
    language: Language
    ocr_fallback_allowed: bool = False
    input: PdfInput  # becomes a union on "kind" when B4/B5 add url, text, discovered, images


class OcrPage(BaseModel):
    ordinal: int = Field(ge=1)
    confidence: float = Field(ge=0, le=1)
    text: str
    engine: Literal["tesseract", "gemini"]


class OcrInfo(BaseModel):
    used: bool = False
    mean_confidence: float | None = None
    pages: list[OcrPage] = Field(default_factory=list)


class ResultChunk(BaseModel):
    ordinal: int = Field(ge=0)
    section_kind: SectionKind
    page: int = Field(ge=1)
    text: str
    embedding: list[float]


class OrdinalEvidence(BaseModel):
    chunk_ordinal: int = Field(ge=0)
    quote: str


class IdEvidence(BaseModel):
    chunk_id: int
    quote: str


class _MethodValues(BaseModel):
    design: Design | None = None
    sample_size: int | None = None
    countries: list[str] | None = None
    period_start: int | None = None
    period_end: int | None = None
    data_collection: str | None = None
    analysis: str | None = None
    population: str | None = None


class OrdinalMethods(_MethodValues):
    evidence: dict[str, OrdinalEvidence] = Field(default_factory=dict)


class IdMethods(_MethodValues):
    evidence: dict[str, IdEvidence] = Field(default_factory=dict)


class OrdinalFinding(BaseModel):
    text: str
    chunk_ordinal: int = Field(ge=0)
    quote: str
    kind: Literal["key_finding"] = "key_finding"


class IdFinding(BaseModel):
    text: str
    chunk_id: int
    quote: str
    kind: Literal["key_finding"] = "key_finding"


class ExtractSourceResult(BaseModel):
    status: SourceStatus
    error_code: str | None = None
    resolved_kind: Literal["pdf"] = "pdf"
    uploaded_public_id: str | None = None
    snapshot_public_id: str | None = None
    prompt_version: str | None = None
    metadata: SourceMetadata
    ocr: OcrInfo = Field(default_factory=OcrInfo)
    sections: list[Section] = Field(default_factory=list)
    chunks: list[ResultChunk] = Field(default_factory=list)
    references: list[Reference] = Field(default_factory=list)
    methods: OrdinalMethods | None = None
    methods_status: MethodsStatus = "not_found"
    findings: list[OrdinalFinding] = Field(default_factory=list)
    dropped_count: int = Field(default=0, ge=0)


# ---------------------------------------------------------------- compare_methods


class CompareChunk(_Strict):
    chunk_id: int
    section_kind: SectionKind
    page: int = Field(ge=1)
    text: str = Field(max_length=20_000)


class CompareSource(_Strict):
    source_id: int
    chunks: list[CompareChunk] = Field(max_length=20)


class CompareMethodsPayload(_Strict):
    language: Language
    sources: list[CompareSource] = Field(min_length=1, max_length=30)


class CompareSourceResult(BaseModel):
    source_id: int
    methods: IdMethods | None = None
    methods_status: MethodsStatus = "not_found"
    findings: list[IdFinding] = Field(default_factory=list)
    dropped_count: int = Field(default=0, ge=0)


class CompareMethodsResult(BaseModel):
    prompt_version: str | None = None
    sources: list[CompareSourceResult]
