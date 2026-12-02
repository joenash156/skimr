"""Registry of job handlers by job type. Each batch adds its job types here (spec 6.1)."""

from __future__ import annotations

from pydantic import BaseModel

from app.jobs.handlers.compare_methods import make_compare_methods
from app.jobs.handlers.extract_source import make_extract_source
from app.jobs.runner import Handler
from app.schemas.sources import CompareMethodsPayload, ExtractSourcePayload
from app.services import Services

# Checked when the job is submitted, so a bad payload gets 422 at once (contract 3).
PAYLOAD_MODELS: dict[str, type[BaseModel]] = {
    "extract_source": ExtractSourcePayload,
    "compare_methods": CompareMethodsPayload,
}


def build_handlers(services: Services) -> dict[str, Handler]:
    return {
        "extract_source": make_extract_source(services),
        "compare_methods": make_compare_methods(services),
    }
