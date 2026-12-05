"""Registry of job handlers by job type. Each batch adds its job types here (spec 6.1)."""

from __future__ import annotations

from pydantic import BaseModel

from app.jobs.handlers.chat_answer import make_chat_answer
from app.jobs.handlers.citation_analysis import make_citation_analysis
from app.jobs.handlers.cluster_project import make_cluster_project
from app.jobs.handlers.compare_methods import make_compare_methods
from app.jobs.handlers.extract_source import make_extract_source
from app.jobs.handlers.gap_report import make_gap_report
from app.jobs.handlers.suggest_queries import make_suggest_queries
from app.jobs.handlers.synthesize import make_synthesize
from app.jobs.runner import Handler
from app.schemas.chat import ChatAnswerPayload
from app.schemas.citations import CitationAnalysisPayload
from app.schemas.gaps import GapReportPayload
from app.schemas.queries import SuggestQueriesPayload
from app.schemas.sources import CompareMethodsPayload, ExtractSourcePayload
from app.schemas.themes import ClusterProjectPayload, SynthesizePayload
from app.services import Services

# Checked when the job is submitted, so a bad payload gets 422 at once (contract 3).
PAYLOAD_MODELS: dict[str, type[BaseModel]] = {
    "extract_source": ExtractSourcePayload,
    "compare_methods": CompareMethodsPayload,
    "cluster_project": ClusterProjectPayload,
    "synthesize": SynthesizePayload,
    "suggest_queries": SuggestQueriesPayload,
    "citation_analysis": CitationAnalysisPayload,
    "gap_report": GapReportPayload,
    "chat_answer": ChatAnswerPayload,
}


def build_handlers(services: Services) -> dict[str, Handler]:
    return {
        "extract_source": make_extract_source(services),
        "compare_methods": make_compare_methods(services),
        "cluster_project": make_cluster_project(services),
        "synthesize": make_synthesize(services),
        "suggest_queries": make_suggest_queries(services),
        "citation_analysis": make_citation_analysis(services),
        "gap_report": make_gap_report(services),
        "chat_answer": make_chat_answer(services),
    }
