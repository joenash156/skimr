"""``cluster_project`` (contract 6.3, F09): group a project's sources into named themes.

Grouping is local maths (``app/pipeline/themes.py``); only the naming calls the LLM. If
every provider is down the job fails with ``provider_unavailable``: themes without
names are no use to PHP.
"""

from __future__ import annotations

from typing import Any

from app.jobs.runner import Handler, JobContext, JobFailure
from app.llm.router import ProviderUnavailable
from app.pipeline.themes import SourceInput, group_sources, name_themes, naming_samples
from app.prompts import load_prompt
from app.schemas.themes import ClusterProjectPayload, ClusterProjectResult, Theme
from app.services import Services


def make_cluster_project(services: Services) -> Handler:
    def run(payload: dict[str, Any], ctx: JobContext) -> dict[str, Any]:
        request = ClusterProjectPayload.model_validate(payload)
        sources = [
            SourceInput(s.source_id, s.vector, [sample.text for sample in s.samples])
            for s in request.sources
        ]
        grouping = group_sources([s.vector for s in sources])
        ctx.set_progress(30)

        samples = [naming_samples(group, sources) for group in grouping.groups]
        try:
            naming = name_themes(services.router, samples, request.language)
        except ProviderUnavailable as exc:
            for record in exc.usage:
                ctx.add_usage(record)
            raise JobFailure("provider_unavailable", "Every LLM provider failed") from exc
        for record in naming.usage:
            ctx.add_usage(record)
        ctx.set_progress(90)

        themes = [
            Theme(
                name=named.name,
                description=named.description,
                source_ids=[sources[i].source_id for i in group.members],
                scores=group.scores,
            )
            for group, named in zip(grouping.groups, naming.themes, strict=True)
        ]
        result = ClusterProjectResult(
            prompt_version=load_prompt("themes").version,
            themes=themes,
            unclustered=[sources[i].source_id for i in grouping.noise],
        )
        return result.model_dump(mode="json")

    return run
