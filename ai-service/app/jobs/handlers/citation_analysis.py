"""``citation_analysis`` (contract 6.6, F13): who cites whom inside a project.

Reference matching and graph metrics are local (``app/pipeline/citations.py``); external
cited-by counts come from OpenAlex or Semantic Scholar (``app/pipeline/cited_by.py``).
No LLM calls, so ``usage`` stays empty.
"""

from __future__ import annotations

from typing import Any

from app.jobs.runner import Handler, JobContext
from app.pipeline.citations import Ref, Work, graph_metrics, match_references
from app.pipeline.cited_by import WorkIds
from app.schemas.citations import (
    CitationAnalysisPayload,
    CitationAnalysisResult,
    CitationEdge,
    CitedBy,
    SourceMetric,
)
from app.services import Services


def make_citation_analysis(services: Services) -> Handler:
    def run(payload: dict[str, Any], ctx: JobContext) -> dict[str, Any]:
        request = CitationAnalysisPayload.model_validate(payload)
        works = [
            Work(
                s.source_id,
                s.doi,
                s.title,
                s.year,
                [Ref(r.reference_id, r.raw_text, r.doi, r.title, r.year) for r in s.references],
            )
            for s in request.sources
        ]
        edges = match_references(works)
        metrics = graph_metrics([w.source_id for w in works], edges)
        ctx.set_progress(30)

        counts = services.cited_by.counts(
            [WorkIds(s.source_id, s.doi, s.openalex_id) for s in request.sources]
        )
        ctx.set_progress(90)
        result = CitationAnalysisResult(
            edges=[
                CitationEdge(
                    citing_source_id=e.citing_source_id,
                    cited_source_id=e.cited_source_id,
                    reference_id=e.reference_id,
                    match_method=e.match_method,
                    confidence=e.confidence,
                )
                for e in edges
            ],
            metrics=[
                SourceMetric(
                    source_id=m.source_id, in_degree=m.in_degree, betweenness=m.betweenness
                )
                for m in metrics
            ],
            cited_by=[
                CitedBy(source_id=c.source_id, cited_by_count=c.cited_by_count, provider=c.provider)
                for c in counts
            ],
        )
        return result.model_dump(mode="json")

    return run
