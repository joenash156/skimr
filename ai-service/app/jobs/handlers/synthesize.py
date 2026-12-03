"""``synthesize`` (contract 6.4, F11): findings and interpretations for each theme.

One LLM call per theme (plus at most one retry), so every prompt stays small. If every
provider is down the job fails with ``provider_unavailable``: a synthesis with themes
missing would look complete when it isn't.
"""

from __future__ import annotations

from typing import Any

from app.jobs.runner import Handler, JobContext, JobFailure
from app.llm.router import ProviderUnavailable
from app.pipeline.synthesize import synthesize_theme
from app.prompts import load_prompt
from app.schemas.themes import SynthesizePayload, SynthesizeResult, ThemeSynthesis
from app.services import Services


def make_synthesize(services: Services) -> Handler:
    def run(payload: dict[str, Any], ctx: JobContext) -> dict[str, Any]:
        request = SynthesizePayload.model_validate(payload)
        results: list[ThemeSynthesis] = []
        for done, theme in enumerate(request.themes):
            try:
                outcome = synthesize_theme(
                    services.router,
                    theme.name,
                    theme.description,
                    request.research_question,
                    theme.chunks,
                    request.language,
                )
            except ProviderUnavailable as exc:
                for record in exc.usage:
                    ctx.add_usage(record)
                raise JobFailure("provider_unavailable", "Every LLM provider failed") from exc
            for record in outcome.usage:
                ctx.add_usage(record)
            checked = outcome.checked
            results.append(
                ThemeSynthesis(
                    theme_id=theme.theme_id,
                    findings=checked.findings,
                    interpretations=checked.interpretations,
                    dropped_count=checked.dropped,
                )
            )
            ctx.set_progress(int(100 * (done + 1) / len(request.themes)) - 1)
        result = SynthesizeResult(
            prompt_version=load_prompt("synthesize").version,
            themes=results,
            dropped_count=sum(t.dropped_count for t in results),
        )
        return result.model_dump(mode="json")

    return run
