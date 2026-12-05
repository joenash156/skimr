"""Gemini through ``google-genai`` (main provider, spec 6.5).

The SDK runs on ``httpx`` or ``httpx2`` (the next major version, which it installs), so
network errors from either are handled.
"""

from __future__ import annotations

from typing import Any

import httpx
import httpx2
from google import genai
from google.genai import errors, types
from pydantic import SecretStr

from app.llm.base import (
    CALL_TIMEOUT_SECONDS,
    ImagePart,
    LLMReply,
    ProviderError,
    outcome_for_status,
)

DEFAULT_MODEL = "gemini-flash-latest"
# google-genai 3.x calls the stable v1 API by default, which has neither the
# "-latest" model aliases nor JSON-schema output (response_json_schema): every call
# was a 404. Both are on v1beta.
API_VERSION = "v1beta"


def _contents(user: str, image: ImagePart | None) -> Any:
    if image is None:
        return user
    return [types.Part.from_bytes(data=image.data, mime_type=image.mime_type), user]


class GeminiProvider:
    name = "gemini"
    reads_images = True

    def __init__(
        self,
        api_key: SecretStr,
        model: str = DEFAULT_MODEL,
        http_client: httpx.Client | httpx2.Client | None = None,
        timeout: float = CALL_TIMEOUT_SECONDS,
    ) -> None:
        self.model = model
        options = types.HttpOptions(
            api_version=API_VERSION,
            timeout=int(timeout * 1000),  # milliseconds; no SDK retries: the router falls back
            httpx_client=http_client,
        )
        self._client = genai.Client(api_key=api_key.get_secret_value(), http_options=options)

    def generate_json(
        self,
        system: str,
        user: str,
        json_schema: dict[str, Any],
        max_tokens: int,
        image: ImagePart | None = None,
    ) -> LLMReply:
        config = types.GenerateContentConfig(
            system_instruction=system,
            response_mime_type="application/json",
            response_json_schema=json_schema,
            max_output_tokens=max_tokens,
            temperature=0.1,
        )
        try:
            response = self._client.models.generate_content(
                model=self.model, contents=_contents(user, image), config=config
            )
        except errors.APIError as exc:
            raise ProviderError(outcome_for_status(exc.code), f"Gemini HTTP {exc.code}") from exc
        except (httpx.TimeoutException, httpx2.TimeoutException) as exc:
            raise ProviderError("timeout", "Gemini timed out") from exc
        except (httpx.HTTPError, httpx2.HTTPError) as exc:
            raise ProviderError("error", "Gemini could not be reached") from exc
        meta = response.usage_metadata
        tokens_in = (meta.prompt_token_count or 0) if meta else 0
        tokens_out = 0
        if meta:
            tokens_out = (meta.candidates_token_count or 0) + (meta.thoughts_token_count or 0)
        text = response.text
        if not text:
            raise ProviderError(
                "invalid_json", "Gemini returned no text",
                tokens_in=tokens_in, tokens_out=tokens_out,
            )
        return LLMReply(
            text=text,
            model=response.model_version or self.model,
            tokens_in=tokens_in,
            tokens_out=tokens_out,
        )
