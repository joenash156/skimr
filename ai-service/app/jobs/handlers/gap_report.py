"""``gap_report`` (contract 6.7, F14): what the project's sources don't cover yet.

Counts are exact local maths (``app/pipeline/gaps.py``); only the gap statements call
the LLM. If every provider is down the job fails with ``provider_unavailable``.
"""

from __future__ import annotations

from typing import Any

from app.jobs.runner import Handler, JobContext, JobFailure
from app.llm.router import ProviderUnavailable
from app.pipeline.gaps import count_coverage, write_gaps
from app.prompts import load_prompt
from app.schemas.gaps import GapReportPayload, GapReportResult
from app.services import Services


def make_gap_report(services: Services) -> Handler:
    def run(payload: dict[str, Any], ctx: JobContext) -> dict[str, Any]:
        request = GapReportPayload.model_validate(payload)
        counts = count_coverage(request.methods, request.themes)
        ctx.set_progress(30)
        try:
            found = write_gaps(
                services.router,
                request.research_question,
                counts,
                request.themes,
                request.findings,
                request.language,
            )
        except ProviderUnavailable as exc:
            for record in exc.usage:
                ctx.add_usage(record)
            raise JobFailure("provider_unavailable", "Every LLM provider failed") from exc
        for record in found.usage:
            ctx.add_usage(record)
        result = GapReportResult(
            prompt_version=load_prompt("gaps").version,
            counts=counts,
            gaps=found.gaps,
            dropped_count=found.dropped_count,
        )
        return result.model_dump(mode="json")

    return run
