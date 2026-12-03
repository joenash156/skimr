"""Long-lived helpers shared by every job: one HTTP client, the embedding model, the LLM
router and the metadata client. Built once per app; tests pass fakes instead."""

from __future__ import annotations

from dataclasses import dataclass

import httpx

from app import __version__
from app.config import Settings
from app.llm.base import Provider
from app.llm.router import LLMRouter
from app.pipeline.cited_by import CitedByClient
from app.pipeline.embed import Embedder, FastEmbedder
from app.pipeline.intake.ssrf import Resolver, system_resolver
from app.pipeline.metadata import MetadataClient

# Spec 11.2: an honest User-Agent naming Skimr. No personal contact details.
USER_AGENT = f"Skimr-AI/{__version__} (research synthesis service)"
MAX_REDIRECTS = 3


@dataclass
class Services:
    http: httpx.Client
    embedder: Embedder
    router: LLMRouter
    metadata: MetadataClient
    cited_by: CitedByClient
    resolve: Resolver = system_resolver  # DNS for the SSRF guard; tests use a fake

    def close(self) -> None:
        self.http.close()


def build_providers(settings: Settings) -> list[Provider]:
    """Providers in ``LLM_PROVIDER_ORDER``; one without an API key is left out."""
    providers: list[Provider] = []
    for name in settings.llm_provider_order:
        if name == "gemini" and settings.gemini_api_key.get_secret_value():
            from app.llm.gemini import GeminiProvider

            providers.append(GeminiProvider(settings.gemini_api_key, settings.gemini_model))
        elif name == "groq" and settings.groq_api_key.get_secret_value():
            from app.llm.groq import GroqProvider

            providers.append(GroqProvider(settings.groq_api_key, settings.groq_model))
    return providers


def build_services(settings: Settings) -> Services:
    http = httpx.Client(
        headers={"User-Agent": USER_AGENT},
        max_redirects=MAX_REDIRECTS,
        timeout=httpx.Timeout(30.0, connect=10.0),
    )
    return Services(
        http=http,
        embedder=FastEmbedder(),
        router=LLMRouter(build_providers(settings)),
        metadata=MetadataClient(http, settings.openalex_api_key),
        cited_by=CitedByClient(
            http, settings.openalex_api_key, settings.semantic_scholar_api_key
        ),
    )
