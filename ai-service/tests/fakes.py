"""Test doubles: an embedder without a model, scripted LLM providers, mocked HTTP."""

from __future__ import annotations

import hashlib
import ipaddress
import json
import math
from collections.abc import Callable, Sequence
from pathlib import Path
from typing import Any

import httpx

from app.llm.base import ImagePart, LLMReply, ProviderError
from app.llm.router import LLMRouter
from app.pipeline.cited_by import CitedByClient
from app.pipeline.embed import EMBEDDING_DIM
from app.pipeline.intake.ssrf import Resolver
from app.pipeline.metadata import MetadataClient
from app.services import Services

PDFS = Path(__file__).parent / "fixtures" / "pdfs"


class FakeEmbedder:
    """Deterministic bag-of-words vectors: same text, same vector; shared words, closer."""

    def __init__(self) -> None:
        self.warmed = 0
        self.calls: list[int] = []

    def warm(self) -> None:
        self.warmed += 1

    def embed(self, texts: Sequence[str]) -> list[list[float]]:
        self.calls.append(len(texts))
        out = []
        for text in texts:
            vector = [0.0] * EMBEDDING_DIM
            for word in text.casefold().split():
                slot = int(hashlib.blake2s(word.encode(), digest_size=4).hexdigest(), 16)
                vector[slot % EMBEDDING_DIM] += 1.0
            norm = math.sqrt(sum(x * x for x in vector)) or 1.0
            out.append([x / norm for x in vector])
        return out


Reply = str | ProviderError | Callable[[str, str], str]


class FakeProvider:
    """Answers from a script, one entry per call; the last entry repeats."""

    def __init__(
        self,
        name: str,
        script: Sequence[Reply],
        model: str = "fake-model",
        reads_images: bool = False,
    ) -> None:
        self.name = name
        self.model = model
        self.reads_images = reads_images
        self.images: list[ImagePart | None] = []
        self._script = list(script)
        self.calls: list[tuple[str, str]] = []

    def generate_json(
        self,
        system: str,
        user: str,
        json_schema: dict[str, Any],
        max_tokens: int,
        image: ImagePart | None = None,
    ) -> LLMReply:
        self.calls.append((system, user))
        self.images.append(image)
        step = self._script[min(len(self.calls), len(self._script)) - 1]
        if isinstance(step, ProviderError):
            raise step
        text = step(system, user) if callable(step) else step
        return LLMReply(text=text, model=self.model, tokens_in=100, tokens_out=20)


def no_network(request: httpx.Request) -> httpx.Response:
    raise AssertionError(f"unexpected HTTP request to {request.url.host}")


PUBLIC_IP = "93.184.216.34"


def public_dns(host: str, port: int) -> list[str]:
    """Every name is a public address (the SSRF guard's resolver, without real DNS).

    A literal IP resolves to itself, so private addresses are still refused."""
    try:
        return [str(ipaddress.ip_address(host.strip("[]")))]
    except ValueError:
        return [PUBLIC_IP]


def fake_services(
    router: LLMRouter | None = None,
    http_handler: Callable[[httpx.Request], httpx.Response] = no_network,
    embedder: FakeEmbedder | None = None,
    resolve: Resolver = public_dns,
) -> Services:
    http = httpx.Client(transport=httpx.MockTransport(http_handler), max_redirects=3)
    return Services(
        http=http,
        embedder=embedder or FakeEmbedder(),
        router=router or LLMRouter([]),
        metadata=MetadataClient(http),
        cited_by=CitedByClient(http),
        resolve=resolve,
    )


def json_response(data: Any, status: int = 200) -> httpx.Response:
    """A JSON reply for an ``httpx.MockTransport`` handler."""
    headers = {"content-type": "application/json"}
    return httpx.Response(status, content=json.dumps(data).encode(), headers=headers)
