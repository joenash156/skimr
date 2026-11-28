"""``extract_source`` for ``input.kind = "pdf"`` (contract 6.1, brief B2).

download -> read + structure -> metadata lookup -> chunk -> embed -> methods (LLM).
Progress: download 10, extract 30, embed 60, LLM 90, done 100.

A file that can't be read is a *successful* job with ``status: "unreadable"`` (the UI
offers another upload); only failures on our side fail the job. If every LLM provider
is down, the source is still returned ready, with ``methods_status: "failed"``, so PHP
can fill the methods in later with ``compare_methods``.
"""

from __future__ import annotations

from typing import Any

from app.jobs.runner import Handler, JobContext, JobFailure
from app.llm.router import ProviderUnavailable
from app.pipeline.chunk import chunk_sections
from app.pipeline.extract import extract_pdf, section_texts
from app.pipeline.intake.download import DownloadError, download
from app.pipeline.intake.pdf import PdfError, read_pdf
from app.pipeline.metadata import merge
from app.pipeline.methods import InputChunk, MethodsResult, extract_methods
from app.schemas.extract import SourceMetadata
from app.schemas.sources import (
    ExtractSourcePayload,
    ExtractSourceResult,
    MethodsStatus,
    OrdinalEvidence,
    OrdinalFinding,
    OrdinalMethods,
    ResultChunk,
)
from app.services import Services


def _unreadable(code: str, metadata: SourceMetadata) -> dict[str, Any]:
    result = ExtractSourceResult(status="unreadable", error_code=code, metadata=metadata)
    return result.model_dump(mode="json")


def methods_fields(outcome: MethodsResult | None) -> tuple[MethodsStatus, Any, list[Any]]:
    """(status, methods, findings) in ``chunk_ordinal`` form."""
    if outcome is None:
        return "failed", None, []
    if not outcome.called:
        return "not_found", None, []
    methods = None
    if outcome.values is not None:
        methods = OrdinalMethods(
            **outcome.values,
            evidence={
                name: OrdinalEvidence(chunk_ordinal=ev.ref, quote=ev.quote)
                for name, ev in outcome.evidence.items()
            },
        )
    findings = [
        OrdinalFinding(text=text, chunk_ordinal=ev.ref, quote=ev.quote)
        for text, ev in outcome.findings
    ]
    status: MethodsStatus = "ok" if methods is not None or findings else "not_found"
    return status, methods, findings


def make_extract_source(services: Services) -> Handler:
    def run(payload: dict[str, Any], ctx: JobContext) -> dict[str, Any]:
        request = ExtractSourcePayload.model_validate(payload)
        try:
            data = download(services.http, request.input.file_url)
        except DownloadError as exc:
            if exc.code == "file_too_large":
                return _unreadable(exc.code, SourceMetadata())
            raise JobFailure("download_failed", exc.message) from exc
        ctx.set_progress(10)

        try:
            doc = read_pdf(data)
        except PdfError as exc:
            return _unreadable(exc.code, SourceMetadata())
        del data
        extraction = extract_pdf(doc)
        if doc.needs_ocr:
            # Scanned PDF: OCR arrives in B5. Until then it can't be read.
            return _unreadable("ocr_unreadable", extraction.metadata)
        metadata = extraction.metadata
        if metadata.doi:
            metadata = merge(metadata, services.metadata.lookup(metadata.doi))
        if metadata.language is None:
            metadata = metadata.model_copy(update={"language": request.language})
        # The reference list is returned as references[], not chunked: it would swamp search.
        chunks = chunk_sections(s for s in section_texts(doc) if s.kind != "references")
        del doc
        if not chunks:
            return _unreadable("empty_text", metadata)
        ctx.set_progress(30)

        vectors = services.embedder.embed([c.text for c in chunks])
        ctx.set_progress(60)

        inputs = [InputChunk(c.section_kind, c.page, c.text) for c in chunks]
        outcome: MethodsResult | None
        try:
            outcome = extract_methods(services.router, inputs, request.language)
        except ProviderUnavailable as exc:
            outcome = None
            for record in exc.usage:
                ctx.add_usage(record)
        else:
            for record in outcome.usage:
                ctx.add_usage(record)
        ctx.set_progress(90)

        status, methods, findings = methods_fields(outcome)
        result = ExtractSourceResult(
            status="ready",
            prompt_version=outcome.prompt_version if outcome is not None else None,
            metadata=metadata,
            sections=extraction.sections,
            chunks=[
                ResultChunk(
                    ordinal=c.ordinal,
                    section_kind=c.section_kind,
                    page=c.page,
                    text=c.text,
                    embedding=vector,
                )
                for c, vector in zip(chunks, vectors, strict=True)
            ],
            references=extraction.references,
            methods=methods,
            methods_status=status,
            findings=findings,
            dropped_count=outcome.dropped_count if outcome is not None else 0,
        )
        return result.model_dump(mode="json")

    return run
