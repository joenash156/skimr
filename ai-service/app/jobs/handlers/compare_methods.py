"""``compare_methods`` (contract 6.2): method extraction only, for sources missing it.

Same extraction and evidence rule as ``extract_source``, but PHP sends real chunk ids
and the result refers to them. If every LLM provider is down the job fails with
``provider_unavailable``: method extraction is the whole job.
"""

from __future__ import annotations

from typing import Any

from app.jobs.runner import Handler, JobContext, JobFailure
from app.llm.router import ProviderUnavailable
from app.pipeline.methods import InputChunk, extract_methods
from app.prompts import load_prompt
from app.schemas.sources import (
    CompareMethodsPayload,
    CompareMethodsResult,
    CompareSourceResult,
    IdEvidence,
    IdFinding,
    IdMethods,
)
from app.services import Services


def make_compare_methods(services: Services) -> Handler:
    def run(payload: dict[str, Any], ctx: JobContext) -> dict[str, Any]:
        request = CompareMethodsPayload.model_validate(payload)
        results: list[CompareSourceResult] = []
        called = False
        for done, source in enumerate(request.sources):
            ids = [c.chunk_id for c in source.chunks]
            inputs = [InputChunk(c.section_kind, c.page, c.text) for c in source.chunks]
            try:
                outcome = extract_methods(services.router, inputs, request.language)
            except ProviderUnavailable as exc:
                for record in exc.usage:
                    ctx.add_usage(record)
                raise JobFailure("provider_unavailable", "Every LLM provider failed") from exc
            for record in outcome.usage:
                ctx.add_usage(record)
            called = called or outcome.called
            methods = None
            if outcome.values is not None:
                methods = IdMethods(
                    **outcome.values,
                    evidence={
                        name: IdEvidence(chunk_id=ids[ev.ref], quote=ev.quote)
                        for name, ev in outcome.evidence.items()
                    },
                )
            findings = [
                IdFinding(text=text, chunk_id=ids[ev.ref], quote=ev.quote)
                for text, ev in outcome.findings
            ]
            results.append(
                CompareSourceResult(
                    source_id=source.source_id,
                    methods=methods,
                    methods_status="ok" if methods is not None or findings else "not_found",
                    findings=findings,
                    dropped_count=outcome.dropped_count,
                )
            )
            ctx.set_progress(int(100 * (done + 1) / len(request.sources)) - 1)
        version = load_prompt("methods").version if called else None
        return CompareMethodsResult(prompt_version=version, sources=results).model_dump(mode="json")

    return run
