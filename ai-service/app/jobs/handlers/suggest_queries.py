"""``suggest_queries`` (contract 6.5, F21): search queries for "Find sources".

If every LLM provider is down the job fails with ``provider_unavailable``.
"""

from __future__ import annotations

from typing import Any

from app.jobs.runner import Handler, JobContext, JobFailure
from app.llm.router import ProviderUnavailable
from app.pipeline.queries import suggest_queries
from app.prompts import load_prompt
from app.schemas.queries import SuggestedQuery, SuggestQueriesPayload, SuggestQueriesResult
from app.services import Services


def make_suggest_queries(services: Services) -> Handler:
    def run(payload: dict[str, Any], ctx: JobContext) -> dict[str, Any]:
        request = SuggestQueriesPayload.model_validate(payload)
        try:
            found = suggest_queries(
                services.router,
                request.research_question,
                request.theme_names,
                request.keywords,
                request.language,
            )
        except ProviderUnavailable as exc:
            for record in exc.usage:
                ctx.add_usage(record)
            raise JobFailure("provider_unavailable", "Every LLM provider failed") from exc
        for record in found.usage:
            ctx.add_usage(record)
        result = SuggestQueriesResult(
            prompt_version=load_prompt("queries").version,
            queries=[SuggestedQuery(text=q.text, rationale=q.rationale) for q in found.queries],
        )
        return result.model_dump(mode="json")

    return run
