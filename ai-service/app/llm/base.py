"""What every LLM provider implements, and how failures are classified (spec 6.5)."""

from __future__ import annotations

from dataclasses import dataclass
from typing import Any, Literal, Protocol

Outcome = Literal["ok", "timeout", "rate_limited", "server_error", "invalid_json", "error"]

CALL_TIMEOUT_SECONDS = 40.0


@dataclass(frozen=True)
class LLMReply:
    """Raw model output plus what PHP needs for ``ai_usage``."""

    text: str
    model: str
    tokens_in: int
    tokens_out: int


@dataclass(frozen=True)
class ImagePart:
    """An image sent with the prompt (OCR fallback). Only providers with ``reads_images``."""

    data: bytes
    mime_type: str


class ProviderError(Exception):
    """A failed call. ``outcome`` decides the usage record; the message never holds secrets."""

    def __init__(self, outcome: Outcome, message: str, *, tokens_in: int = 0, tokens_out: int = 0):
        super().__init__(message)
        self.outcome: Outcome = outcome
        self.tokens_in = tokens_in
        self.tokens_out = tokens_out


def outcome_for_status(status: int | None) -> Outcome:
    if status == 429:
        return "rate_limited"
    if status is not None and status >= 500:
        return "server_error"
    if status == 408:
        return "timeout"
    return "error"


class Provider(Protocol):
    name: str
    model: str
    reads_images: bool

    def generate_json(
        self,
        system: str,
        user: str,
        json_schema: dict[str, Any],
        max_tokens: int,
        image: ImagePart | None = None,
    ) -> LLMReply:
        """One call asking for JSON matching ``json_schema``. Raises ``ProviderError``."""
        ...
