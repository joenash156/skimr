"""LLMRouter, GeminiProvider and GroqProvider (brief B2 task 5).

The provider tests use the real SDKs with a mocked HTTP transport, so they check what
each SDK actually raises for a 429, a 5xx or a timeout.
"""

from __future__ import annotations

import json
from collections.abc import Callable
from typing import Any

import httpx
import httpx2
import pytest
from pydantic import BaseModel, SecretStr

from app.config import load_settings
from app.llm.base import LLMReply, ProviderError
from app.llm.gemini import GeminiProvider
from app.llm.groq import GroqProvider
from app.llm.router import (
    FAILURES_TO_OPEN,
    OPEN_SECONDS,
    LLMRouter,
    ProviderUnavailable,
    json_schema_for,
    parse_reply,
)
from app.services import build_providers

from .fakes import FakeProvider

ANSWER = '{"answer": "yes", "count": 3}'


class Answer(BaseModel):
    answer: str
    count: int


class Wrapper(BaseModel):
    items: list[Answer]
    best: Answer | None = None


# ---------------------------------------------------------------- router


def test_first_provider_answers() -> None:
    gemini, groq = FakeProvider("gemini", [ANSWER]), FakeProvider("groq", [ANSWER])
    result = LLMRouter([gemini, groq]).generate("sys", "user", Answer)
    assert result.value == Answer(answer="yes", count=3)
    assert [(u.provider, u.outcome) for u in result.usage] == [("gemini", "ok")]
    assert groq.calls == []


@pytest.mark.parametrize(
    ("failure", "outcome"),
    [
        (ProviderError("rate_limited", "429"), "rate_limited"),
        (ProviderError("server_error", "503"), "server_error"),
        (ProviderError("timeout", "slow"), "timeout"),
        ("not json at all", "invalid_json"),
        ('{"answer": "yes"}', "invalid_json"),  # valid JSON, wrong shape
    ],
)
def test_falls_back_on_failure(failure: str | ProviderError, outcome: str) -> None:
    router = LLMRouter([FakeProvider("gemini", [failure]), FakeProvider("groq", [ANSWER])])
    result = router.generate("sys", "user", Answer)
    assert result.value.count == 3
    assert [(u.provider, u.outcome) for u in result.usage] == [("gemini", outcome), ("groq", "ok")]


def test_unexpected_exception_counts_as_error() -> None:
    def boom(system: str, user: str) -> str:
        raise RuntimeError("bug")

    router = LLMRouter([FakeProvider("gemini", [boom]), FakeProvider("groq", [ANSWER])])
    assert [u.outcome for u in router.generate("s", "u", Answer).usage] == ["error", "ok"]


def test_all_fail_raises_with_usage() -> None:
    router = LLMRouter(
        [
            FakeProvider("gemini", [ProviderError("rate_limited", "429", tokens_in=5)]),
            FakeProvider("groq", ["{bad"]),
        ]
    )
    with pytest.raises(ProviderUnavailable) as excinfo:
        router.generate("s", "u", Answer)
    usage = excinfo.value.usage
    assert [(u.provider, u.outcome, u.tokens_in) for u in usage] == [
        ("gemini", "rate_limited", 5),
        ("groq", "invalid_json", 100),
    ]


def test_no_providers_raises() -> None:
    with pytest.raises(ProviderUnavailable) as excinfo:
        LLMRouter([]).generate("s", "u", Answer)
    assert excinfo.value.usage == []


def test_usage_record_fields() -> None:
    now = [10.0]

    class Slow(FakeProvider):
        def generate_json(self, *args: Any, **kwargs: Any) -> LLMReply:
            now[0] += 0.25
            return super().generate_json(*args, **kwargs)

    router = LLMRouter([Slow("gemini", [ANSWER], model="gemini-x")], clock=lambda: now[0])
    record = router.generate("s", "u", Answer).usage[0]
    assert record.model_dump() == {
        "provider": "gemini", "model": "gemini-x", "tokens_in": 100, "tokens_out": 20,
        "latency_ms": 250, "outcome": "ok",
    }


def test_circuit_breaker_skips_a_failing_provider_for_5_minutes() -> None:
    now = [0.0]
    gemini = FakeProvider("gemini", [ProviderError("rate_limited", "429")])
    groq = FakeProvider("groq", [ANSWER])
    router = LLMRouter([gemini, groq], clock=lambda: now[0])
    for _ in range(FAILURES_TO_OPEN):
        router.generate("s", "u", Answer)
    assert len(gemini.calls) == FAILURES_TO_OPEN
    assert router.is_open("gemini")

    result = router.generate("s", "u", Answer)  # gemini skipped: no call, no usage record
    assert len(gemini.calls) == FAILURES_TO_OPEN
    assert [u.provider for u in result.usage] == ["groq"]

    now[0] = OPEN_SECONDS + 1  # after 5 minutes it is tried again
    router.generate("s", "u", Answer)
    assert len(gemini.calls) == FAILURES_TO_OPEN + 1


def test_a_success_resets_the_failure_count() -> None:
    fail = ProviderError("timeout", "t")
    script: list[str | ProviderError] = [fail, fail, ANSWER, fail, fail]
    gemini = FakeProvider("gemini", script)
    router = LLMRouter([gemini, FakeProvider("groq", [ANSWER])])
    for _ in range(5):
        router.generate("s", "u", Answer)
    assert not router.is_open("gemini")  # never 3 failures in a row


def test_parse_reply_accepts_a_code_fence_only() -> None:
    assert parse_reply("```json\n" + ANSWER + "\n```", Answer).count == 3
    with pytest.raises(ValueError):
        parse_reply("Here you go: " + ANSWER, Answer)


def test_json_schema_inlines_refs() -> None:
    schema = json_schema_for(Wrapper)
    text = json.dumps(schema)
    assert "$ref" not in text and "$defs" not in text and '"title"' not in text
    assert schema["properties"]["items"]["items"]["properties"]["count"]["type"] == "integer"


def test_json_schema_requires_every_key_even_nullable_ones() -> None:
    from app.pipeline.methods import MethodsReply

    schema = json_schema_for(MethodsReply)
    finding = schema["properties"]["findings"]["items"]
    assert finding["required"] == ["chunk_ordinal", "quote", "text"]
    assert {"type": "null"} in finding["properties"]["quote"]["anyOf"]  # still nullable
    design = next(
        option
        for option in schema["properties"]["methods"]["anyOf"][0]["properties"]["design"]["anyOf"]
        if option.get("type") == "object"
    )
    assert design["required"] == ["chunk_ordinal", "quote", "value"]
    # Parsing stays lenient: a reply without those keys still parses (and is then dropped).
    assert MethodsReply.model_validate({"methods_described": False}).findings == []


def test_build_providers_follows_order_and_skips_missing_keys(
    monkeypatch: pytest.MonkeyPatch,
) -> None:
    monkeypatch.setattr("app.llm.gemini.genai.Client", lambda **kwargs: object())  # no SSL setup

    def names(env: dict[str, str]) -> list[str]:
        settings = load_settings(
            environ={"AI_SERVICE_SECRET": "s" * 40, **env}, env_file=None
        )
        return [p.name for p in build_providers(settings)]

    keys = {"GEMINI_API_KEY": "g-test", "GROQ_API_KEY": "q-test"}
    assert names(keys) == ["gemini", "groq"]
    assert names({**keys, "LLM_PROVIDER_ORDER": "groq,gemini"}) == ["groq", "gemini"]
    assert names({"GROQ_API_KEY": "q-test"}) == ["groq"]
    assert names({}) == []


# ---------------------------------------------------------------- Gemini via google-genai


def gemini_reply(text: str) -> dict[str, Any]:
    return {
        "candidates": [
            {"content": {"role": "model", "parts": [{"text": text}]}, "finishReason": "STOP"}
        ],
        "usageMetadata": {
            "promptTokenCount": 120, "candidatesTokenCount": 30, "thoughtsTokenCount": 5,
            "totalTokenCount": 155,
        },
        "modelVersion": "gemini-2.5-flash",
    }


def google_error(code: int, status: str) -> httpx.Response:
    return httpx.Response(code, json={"error": {"code": code, "message": "x", "status": status}})


_gemini_handler: list[Callable[[httpx.Request], httpx.Response]] = []
_gemini: list[GeminiProvider] = []


def gemini_with(handler: Callable[[httpx.Request], httpx.Response]) -> GeminiProvider:
    """One shared provider (creating a google-genai client builds two SSL contexts, which
    takes seconds on Windows); each test swaps in its own HTTP handler."""
    _gemini_handler[:] = [handler]
    if not _gemini:
        transport = httpx.MockTransport(lambda request: _gemini_handler[0](request))
        _gemini.append(
            GeminiProvider(SecretStr("g-test-key"), http_client=httpx.Client(transport=transport))
        )
    return _gemini[0]


def test_gemini_success_and_request_shape() -> None:
    seen: list[httpx.Request] = []

    def handler(request: httpx.Request) -> httpx.Response:
        seen.append(request)
        return httpx.Response(200, json=gemini_reply(ANSWER))

    reply = gemini_with(handler).generate_json("system!", "user!", {"type": "object"}, 512)
    assert reply == LLMReply(text=ANSWER, model="gemini-2.5-flash", tokens_in=120, tokens_out=35)
    request = seen[0]
    # v1beta: the SDK's default (v1) has no "-latest" aliases and no JSON-schema output.
    assert request.url.path == "/v1beta/models/gemini-flash-latest:generateContent"
    body = json.loads(request.content)
    assert body["generationConfig"]["responseMimeType"] == "application/json"
    assert body["generationConfig"]["maxOutputTokens"] == 512
    assert body["generationConfig"]["responseJsonSchema"] == {"type": "object"}
    assert body["systemInstruction"]["parts"][0]["text"] == "system!"
    assert "g-test-key" not in str(request.url)  # the key goes in a header


@pytest.mark.parametrize(
    ("response", "outcome"),
    [
        (google_error(429, "RESOURCE_EXHAUSTED"), "rate_limited"),
        (google_error(500, "INTERNAL"), "server_error"),
        (google_error(503, "UNAVAILABLE"), "server_error"),
        (google_error(400, "INVALID_ARGUMENT"), "error"),
        (google_error(403, "PERMISSION_DENIED"), "error"),
    ],
)
def test_gemini_errors(response: httpx.Response, outcome: str) -> None:
    with pytest.raises(ProviderError) as excinfo:
        gemini_with(lambda r: response).generate_json("s", "u", {}, 100)
    assert excinfo.value.outcome == outcome
    assert "g-test-key" not in str(excinfo.value)


def test_gemini_timeout() -> None:
    def handler(request: httpx.Request) -> httpx.Response:
        raise httpx.ReadTimeout("slow", request=request)

    with pytest.raises(ProviderError) as excinfo:
        gemini_with(handler).generate_json("s", "u", {}, 100)
    assert excinfo.value.outcome == "timeout"


def test_gemini_empty_reply_is_invalid_json() -> None:
    empty = {"candidates": [{"content": {"parts": []}, "finishReason": "MAX_TOKENS"}]}
    with pytest.raises(ProviderError) as excinfo:
        gemini_with(lambda r: httpx.Response(200, json=empty)).generate_json("s", "u", {}, 100)
    assert excinfo.value.outcome == "invalid_json"


# ---------------------------------------------------------------- Groq via the openai SDK


def groq_reply(text: str) -> dict[str, Any]:
    return {
        "id": "chatcmpl-1", "object": "chat.completion", "created": 1700000000,
        "model": "openai/gpt-oss-120b",
        "choices": [
            {"index": 0, "message": {"role": "assistant", "content": text}, "finish_reason": "stop"}
        ],
        "usage": {"prompt_tokens": 90, "completion_tokens": 12, "total_tokens": 102},
    }


def groq_with(handler: Callable[[httpx2.Request], httpx2.Response]) -> GroqProvider:
    http = httpx2.Client(transport=httpx2.MockTransport(handler))
    return GroqProvider(SecretStr("q-test-key"), http_client=http)


def test_groq_success_and_request_shape() -> None:
    seen: list[httpx2.Request] = []

    def handler(request: httpx2.Request) -> httpx2.Response:
        seen.append(request)
        return httpx2.Response(200, json=groq_reply(ANSWER))

    schema = {"type": "object", "properties": {"answer": {"type": "string"}}}
    reply = groq_with(handler).generate_json("system!", "user!", schema, 256)
    assert reply == LLMReply(text=ANSWER, model="openai/gpt-oss-120b", tokens_in=90, tokens_out=12)
    request = seen[0]
    assert str(request.url) == "https://api.groq.com/openai/v1/chat/completions"
    body = json.loads(request.content)
    assert body["response_format"] == {"type": "json_object"}
    assert body["max_completion_tokens"] == 256
    assert body["messages"][0]["content"].startswith("system!")
    assert '"answer"' in body["messages"][0]["content"]  # the schema travels in the prompt
    assert request.headers["authorization"] == "Bearer q-test-key"


@pytest.mark.parametrize(
    ("status", "outcome"),
    [(429, "rate_limited"), (500, "server_error"), (503, "server_error"), (400, "error"),
     (401, "error"), (413, "error")],
)
def test_groq_errors(status: int, outcome: str) -> None:
    response = httpx2.Response(status, json={"error": {"message": "x", "type": "x"}})
    with pytest.raises(ProviderError) as excinfo:
        groq_with(lambda r: response).generate_json("s", "u", {}, 100)
    assert excinfo.value.outcome == outcome
    assert "q-test-key" not in str(excinfo.value)


def test_groq_timeout() -> None:
    def handler(request: httpx2.Request) -> httpx2.Response:
        raise httpx2.ReadTimeout("slow", request=request)

    with pytest.raises(ProviderError) as excinfo:
        groq_with(handler).generate_json("s", "u", {}, 100)
    assert excinfo.value.outcome == "timeout"


def test_groq_empty_reply_is_invalid_json() -> None:
    with pytest.raises(ProviderError) as excinfo:
        empty = groq_with(lambda r: httpx2.Response(200, json=groq_reply("")))
        empty.generate_json("s", "u", {}, 1)
    assert excinfo.value.outcome == "invalid_json"


# ---------------------------------------------------------------- acceptance


def test_router_falls_back_to_groq_when_gemini_returns_429() -> None:
    """Brief B2 acceptance: the real SDKs, Gemini mocked to 429, Groq answers."""
    gemini = gemini_with(lambda r: google_error(429, "RESOURCE_EXHAUSTED"))
    groq = groq_with(lambda r: httpx2.Response(200, json=groq_reply(ANSWER)))
    result = LLMRouter([gemini, groq]).generate("sys", "user", Answer)
    assert result.value == Answer(answer="yes", count=3)
    assert [(u.provider, u.outcome) for u in result.usage] == [
        ("gemini", "rate_limited"),
        ("groq", "ok"),
    ]
