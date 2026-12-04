"""Groq through the ``openai`` SDK pointed at Groq's OpenAI-compatible API (backup, spec 6.5).

JSON mode (``json_object``) works on every Groq model, so the schema goes into the
system prompt and the router validates the reply.
"""

from __future__ import annotations

import json
from typing import Any

import httpx2
import openai
from pydantic import SecretStr

from app.llm.base import (
    CALL_TIMEOUT_SECONDS,
    ImagePart,
    LLMReply,
    ProviderError,
    outcome_for_status,
)

BASE_URL = "https://api.groq.com/openai/v1"
DEFAULT_MODEL = "openai/gpt-oss-120b"


class GroqProvider:
    name = "groq"
    reads_images = False

    def __init__(
        self,
        api_key: SecretStr,
        model: str = DEFAULT_MODEL,
        http_client: httpx2.Client | None = None,  # the openai SDK runs on httpx2
        timeout: float = CALL_TIMEOUT_SECONDS,
    ) -> None:
        self.model = model
        self._client = openai.OpenAI(
            api_key=api_key.get_secret_value(),
            base_url=BASE_URL,
            timeout=timeout,
            max_retries=0,  # the router falls back instead
            http_client=http_client,
        )

    def generate_json(
        self,
        system: str,
        user: str,
        json_schema: dict[str, Any],
        max_tokens: int,
        image: ImagePart | None = None,
    ) -> LLMReply:
        if image is not None:
            raise ProviderError("error", "Groq can't read images")
        schema_note = (
            "\n\nReply with one JSON object only, matching this JSON Schema:\n"
            + json.dumps(json_schema, ensure_ascii=False)
        )
        try:
            response = self._client.chat.completions.create(
                model=self.model,
                messages=[
                    {"role": "system", "content": system + schema_note},
                    {"role": "user", "content": user},
                ],
                response_format={"type": "json_object"},
                max_completion_tokens=max_tokens,
                temperature=0.1,
            )
        except openai.APITimeoutError as exc:
            raise ProviderError("timeout", "Groq timed out") from exc
        except openai.APIStatusError as exc:
            outcome = outcome_for_status(exc.status_code)
            raise ProviderError(outcome, f"Groq HTTP {exc.status_code}") from exc
        except openai.APIError as exc:
            raise ProviderError("error", "Groq could not be reached") from exc
        usage = response.usage
        tokens_in = usage.prompt_tokens if usage else 0
        tokens_out = usage.completion_tokens if usage else 0
        text = response.choices[0].message.content if response.choices else None
        if not text:
            raise ProviderError(
                "invalid_json", "Groq returned no text", tokens_in=tokens_in, tokens_out=tokens_out
            )
        model = response.model or self.model
        return LLMReply(text=text, model=model, tokens_in=tokens_in, tokens_out=tokens_out)
