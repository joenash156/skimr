"""``LLMRouter``: providers in ``LLM_PROVIDER_ORDER``, with fallback and a circuit breaker.

- A call falls through to the next provider on a timeout, 429, 5xx, any other API error,
  or a reply that isn't valid JSON for the requested model (spec 6.5).
- After 3 failures in a row a provider is skipped for 5 minutes. One success resets it.
- Every attempt, failed or not, becomes a usage record; PHP copies them to ``ai_usage``.
"""

from __future__ import annotations

import json
import logging
import re
import threading
import time
from collections.abc import Callable, Sequence
from dataclasses import dataclass
from typing import Any, Generic, TypeVar

from pydantic import BaseModel, ValidationError

from app.llm.base import ImagePart, Outcome, Provider, ProviderError
from app.schemas.jobs import UsageRecord

FAILURES_TO_OPEN = 3
OPEN_SECONDS = 5 * 60

T = TypeVar("T", bound=BaseModel)
logger = logging.getLogger(__name__)
_FENCE = re.compile(r"^\s*```(?:json)?\s*(.*?)\s*```\s*$", re.DOTALL)


class ProviderUnavailable(Exception):
    """Every provider failed or was skipped. ``usage`` still lists the failed attempts."""

    def __init__(self, usage: list[UsageRecord]) -> None:
        super().__init__("No LLM provider could answer")
        self.usage = usage


@dataclass(frozen=True)
class RouterResult(Generic[T]):
    value: T
    usage: list[UsageRecord]


def json_schema_for(model: type[BaseModel]) -> dict[str, Any]:
    """The model's JSON schema for the provider: every ``$ref`` inlined (providers handle
    that best), and every key **required**.

    Our reply models give most fields a default, so that a reply missing a key still
    parses. In the schema sent to the provider, though, an optional key is one it may
    leave out, and under structured output Gemini did: it filled in "value" and skipped
    "chunk_ordinal" and "quote", so the evidence check dropped nearly everything (B6
    evaluation). Nullable keys stay nullable; they just can't be left out.
    """
    schema = model.model_json_schema()
    defs: dict[str, Any] = schema.pop("$defs", {})

    def resolve(node: Any) -> Any:
        if isinstance(node, dict):
            ref = node.get("$ref")
            if isinstance(ref, str) and ref.startswith("#/$defs/"):
                return resolve(defs[ref.split("/")[-1]])
            out = {key: resolve(value) for key, value in node.items() if key != "title"}
            if isinstance(out.get("properties"), dict):
                out["required"] = list(out["properties"])
            return out
        if isinstance(node, list):
            return [resolve(item) for item in node]
        return node

    resolved: dict[str, Any] = resolve(schema)
    return resolved


def parse_reply(text: str, model: type[T]) -> T:
    """Strict parse of a model reply; tolerates only a Markdown code fence around it."""
    fenced = _FENCE.match(text)
    data = json.loads(fenced.group(1) if fenced else text)
    return model.model_validate(data)


class _Breaker:
    def __init__(self) -> None:
        self.failures = 0
        self.open_until = 0.0


class LLMRouter:
    def __init__(
        self,
        providers: Sequence[Provider],
        clock: Callable[[], float] = time.monotonic,
    ) -> None:
        self._providers = list(providers)
        self._clock = clock
        self._breakers = {p.name: _Breaker() for p in self._providers}
        self._lock = threading.Lock()

    @property
    def provider_names(self) -> list[str]:
        return [p.name for p in self._providers]

    def is_open(self, name: str) -> bool:
        with self._lock:
            return self._breakers[name].open_until > self._clock()

    def generate(
        self,
        system: str,
        user: str,
        model: type[T],
        max_tokens: int = 4096,
        image: ImagePart | None = None,
    ) -> RouterResult[T]:
        """The first provider's valid answer, or ``ProviderUnavailable``.

        With an ``image``, only providers that read images are tried."""
        schema = json_schema_for(model)
        usage: list[UsageRecord] = []
        for provider in self._providers:
            if self.is_open(provider.name):
                continue
            if image is not None and not getattr(provider, "reads_images", False):
                continue
            started = self._clock()
            outcome: Outcome = "ok"
            tokens_in = tokens_out = 0
            model_name = provider.model
            value: T | None = None
            try:
                if image is None:
                    reply = provider.generate_json(system, user, schema, max_tokens)
                else:
                    reply = provider.generate_json(system, user, schema, max_tokens, image=image)
                model_name, tokens_in, tokens_out = reply.model, reply.tokens_in, reply.tokens_out
                value = parse_reply(reply.text, model)
            except ProviderError as exc:
                outcome, tokens_in, tokens_out = exc.outcome, exc.tokens_in, exc.tokens_out
            except (ValueError, ValidationError):  # json.JSONDecodeError is a ValueError
                outcome = "invalid_json"
            except Exception:
                logger.exception("LLM provider %s crashed", provider.name)
                outcome = "error"
            usage.append(
                UsageRecord(
                    provider=provider.name,
                    model=model_name,
                    tokens_in=tokens_in,
                    tokens_out=tokens_out,
                    latency_ms=int((self._clock() - started) * 1000),
                    outcome=outcome,
                )
            )
            self._record(provider.name, success=value is not None)
            if value is not None:
                return RouterResult(value=value, usage=usage)
            logger.warning("LLM provider %s failed (%s); trying the next", provider.name, outcome)
        raise ProviderUnavailable(usage)

    def _record(self, name: str, *, success: bool) -> None:
        with self._lock:
            breaker = self._breakers[name]
            if success:
                breaker.failures = 0
                return
            breaker.failures += 1
            if breaker.failures >= FAILURES_TO_OPEN:
                breaker.open_until = self._clock() + OPEN_SECONDS
