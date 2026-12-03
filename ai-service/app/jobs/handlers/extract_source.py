"""``extract_source`` (contract 6.1; brief B2 for ``pdf``, B4 for the other kinds).

pdf: download -> read + structure -> metadata lookup -> chunk -> embed -> methods (LLM).
url: fetch through the SSRF guard (``app/pipeline/intake/url.py``). A PDF is uploaded
to Cloudinary with PHP's ``upload_params`` and then handled like ``pdf``; a web page's
extracted text is uploaded as a ``text/plain`` snapshot and handled as a text document.
text: pasted text, cleaned and split into paragraphs; typed citation details win.
discovered: the open-access PDF if ``pdf_url`` gives one, otherwise the abstract
(``abstract_only``).

Progress: fetch/download 10, extract 30, embed 60, LLM 90, done 100.

A source that can't be read is a *successful* job with ``status: "unreadable"`` (the UI
offers another upload); only failures on our side fail the job (``download_failed``,
``upload_failed``). If every LLM provider is down, the source is still returned ready,
with ``methods_status: "failed"``, so PHP can fill the methods in later with
``compare_methods``.
"""

from __future__ import annotations

from typing import Any

from app.jobs.runner import Handler, JobContext, JobFailure
from app.llm.router import ProviderUnavailable
from app.pipeline.chunk import Chunk, chunk_sections
from app.pipeline.extract import extract_pdf, section_texts
from app.pipeline.intake.document import TextDocument
from app.pipeline.intake.download import DownloadError, download
from app.pipeline.intake.pdf import PdfError, read_pdf
from app.pipeline.intake.text import TextUnreadable, parse_text
from app.pipeline.intake.url import PdfFound, Unusable, intake_discovered, intake_url
from app.pipeline.metadata import merge
from app.pipeline.methods import InputChunk, MethodsResult, extract_methods
from app.pipeline.upload import UploadError, UploadParams, upload
from app.schemas.extract import Language, Reference, Section, SourceMetadata
from app.schemas.sources import (
    Citation,
    ExtractSourcePayload,
    ExtractSourceResult,
    MethodsStatus,
    OrdinalEvidence,
    OrdinalFinding,
    OrdinalMethods,
    ResolvedKind,
    ResultChunk,
    SourceStatus,
    TextInput,
)
from app.services import Services


def _unreadable(
    code: str, metadata: SourceMetadata, resolved_kind: ResolvedKind = "pdf"
) -> dict[str, Any]:
    result = ExtractSourceResult(
        status="unreadable", error_code=code, resolved_kind=resolved_kind, metadata=metadata
    )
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


def _upload(services: Services, params: UploadParams, data: bytes, name: str, kind: str) -> str:
    try:
        return upload(services.http, params, data, name, kind)
    except UploadError as exc:
        raise JobFailure(exc.code, exc.message) from exc


def _typed_metadata(citation: Citation | None) -> SourceMetadata:
    if citation is None:
        return SourceMetadata()
    return SourceMetadata(**citation.model_dump(exclude_none=True))


def make_extract_source(services: Services) -> Handler:
    def finish(
        ctx: JobContext,
        language: Language,
        chunks: list[Chunk],
        *,
        status: SourceStatus,
        resolved_kind: ResolvedKind,
        metadata: SourceMetadata,
        sections: list[Section],
        references: list[Reference],
        uploaded_public_id: str | None = None,
        snapshot_public_id: str | None = None,
    ) -> dict[str, Any]:
        """Embed and extract methods (progress 30 -> 60 -> 90), then build the result."""
        ctx.set_progress(30)
        vectors = services.embedder.embed([c.text for c in chunks]) if chunks else []
        ctx.set_progress(60)

        inputs = [InputChunk(c.section_kind, c.page, c.text) for c in chunks]
        outcome: MethodsResult | None
        try:
            outcome = extract_methods(services.router, inputs, language)
        except ProviderUnavailable as exc:
            outcome = None
            for record in exc.usage:
                ctx.add_usage(record)
        else:
            for record in outcome.usage:
                ctx.add_usage(record)
        ctx.set_progress(90)

        methods_status, methods, findings = methods_fields(outcome)
        result = ExtractSourceResult(
            status=status,
            resolved_kind=resolved_kind,
            uploaded_public_id=uploaded_public_id,
            snapshot_public_id=snapshot_public_id,
            prompt_version=outcome.prompt_version if outcome is not None else None,
            metadata=metadata,
            sections=sections,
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
            references=references,
            methods=methods,
            methods_status=methods_status,
            findings=findings,
            dropped_count=outcome.dropped_count if outcome is not None else 0,
        )
        return result.model_dump(mode="json")

    def from_pdf(
        ctx: JobContext,
        language: Language,
        data: bytes,
        known: SourceMetadata | None = None,
        uploaded_public_id: str | None = None,
    ) -> dict[str, Any]:
        """A PDF's bytes to a result. ``known``: metadata already looked up (url, discovered)."""
        try:
            doc = read_pdf(data)
        except PdfError as exc:
            return _unreadable(exc.code, known or SourceMetadata())
        extraction = extract_pdf(doc)
        metadata = extraction.metadata
        if known is not None:
            metadata = merge(metadata, known).model_copy(
                update={"doi": known.doi or metadata.doi, "url": known.url}
            )
        if doc.needs_ocr:
            # Scanned PDF: OCR arrives in B5. Until then it can't be read.
            return _unreadable("ocr_unreadable", metadata)
        if known is None and metadata.doi:
            metadata = merge(metadata, services.metadata.lookup(metadata.doi))
        if metadata.language is None:
            metadata = metadata.model_copy(update={"language": language})
        # The reference list is returned as references[], not chunked: it would swamp search.
        chunks = chunk_sections(s for s in section_texts(doc) if s.kind != "references")
        del doc
        if not chunks:
            return _unreadable("empty_text", metadata)
        return finish(
            ctx,
            language,
            chunks,
            status="ready",
            resolved_kind="pdf",
            metadata=metadata,
            sections=extraction.sections,
            references=extraction.references,
            uploaded_public_id=uploaded_public_id,
        )

    def from_document(
        ctx: JobContext,
        language: Language,
        document: TextDocument,
        *,
        status: SourceStatus,
        resolved_kind: ResolvedKind,
        snapshot_public_id: str | None = None,
    ) -> dict[str, Any]:
        metadata = document.metadata
        if metadata.language is None:
            metadata = metadata.model_copy(update={"language": language})
        chunks = chunk_sections(document.section_texts())
        if not chunks and status != "abstract_only":
            return _unreadable("empty_text", metadata, resolved_kind)
        return finish(
            ctx,
            language,
            chunks,
            status=status,
            resolved_kind=resolved_kind,
            metadata=metadata,
            sections=document.section_list(),
            references=[],
            snapshot_public_id=snapshot_public_id,
        )

    def from_found_pdf(
        ctx: JobContext, language: Language, found: PdfFound, params: UploadParams
    ) -> dict[str, Any]:
        public_id = _upload(services, params, found.data, "source.pdf", "application/pdf")
        return from_pdf(ctx, language, found.data, found.metadata, public_id)

    def from_text(ctx: JobContext, language: Language, text_input: TextInput) -> dict[str, Any]:
        typed = _typed_metadata(text_input.citation)
        base = typed
        if typed.doi:
            # Look the DOI up for the abstract and venue; what the user typed still wins.
            base = merge(services.metadata.lookup(typed.doi) or SourceMetadata(), typed)
            base = base.model_copy(update={"doi": typed.doi, "url": typed.url})
        try:
            document = parse_text(text_input.title, text_input.text, base)
        except TextUnreadable as exc:
            return _unreadable(
                exc.code, base.model_copy(update={"title": text_input.title}), "text"
            )
        ctx.set_progress(10)
        return from_document(ctx, language, document, status="ready", resolved_kind="text")

    def run(payload: dict[str, Any], ctx: JobContext) -> dict[str, Any]:
        request = ExtractSourcePayload.model_validate(payload)
        language = request.language
        source = request.input

        if source.kind == "text":
            return from_text(ctx, language, source)

        if source.kind == "pdf":
            try:
                data = download(services.http, source.file_url)
            except DownloadError as exc:
                if exc.code == "file_too_large":
                    return _unreadable(exc.code, SourceMetadata())
                raise JobFailure("download_failed", exc.message) from exc
            ctx.set_progress(10)
            return from_pdf(ctx, language, data)

        if source.kind == "discovered":
            found = intake_discovered(services.http, source.work, source.pdf_url, services.resolve)
            ctx.set_progress(10)
            if isinstance(found, PdfFound):
                return from_found_pdf(ctx, language, found, source.upload_params)
            return from_document(
                ctx, language, found, status="abstract_only", resolved_kind="abstract"
            )

        outcome = intake_url(services.http, services.metadata, source.url, services.resolve)
        ctx.set_progress(10)
        if isinstance(outcome, Unusable):
            return _unreadable(outcome.code, outcome.metadata, "web_page")
        if isinstance(outcome, PdfFound):
            if outcome.metadata is None:
                outcome.metadata = SourceMetadata(url=source.url)
            else:
                outcome.metadata = outcome.metadata.model_copy(update={"url": source.url})
            return from_found_pdf(ctx, language, outcome, source.upload_params)
        page = outcome.page
        snapshot = page.text.encode("utf-8")
        snapshot_id = _upload(
            services, source.upload_params, snapshot, "snapshot.txt", "text/plain"
        )
        return from_document(
            ctx,
            language,
            page,
            status="ready",
            resolved_kind="web_page",
            snapshot_public_id=snapshot_id,
        )

    return run
