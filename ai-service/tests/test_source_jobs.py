"""extract_source (pdf) and compare_methods through the real API (brief B2 acceptance).

Everything outside the process is faked: the signed download URL, OpenAlex and Crossref
(mocked HTTP), the LLM (a scripted provider that quotes real excerpt text) and the
embedding model. The PDFs are the 10 real fixtures.
"""

from __future__ import annotations

import json
import re
import time
from collections.abc import Iterator
from pathlib import Path
from typing import Any

import httpx
import pytest
from fastapi.testclient import TestClient

from app.config import load_settings
from app.llm.base import ProviderError
from app.llm.router import LLMRouter
from app.main import create_app
from app.pipeline.chunk import TARGET_CHARS
from app.pipeline.embed import EMBEDDING_DIM
from app.schemas.sources import CompareMethodsResult, ExtractSourceResult

from .conftest import TEST_SECRET, signed_headers
from .fakes import PDFS, FakeEmbedder, FakeProvider, fake_services, json_response
from .ocr_support import tesseract_available

EXPECTED: dict[str, dict[str, Any]] = json.loads(
    (PDFS / "expected.json").read_text(encoding="utf-8")
)["files"]
CDN = "https://res.cloudinary.com/skimr-test/raw/authenticated/s--sig--/v1/"
EXCERPT = re.compile(
    r'<source_excerpt chunk_ordinal="(\d+)" section="(\w+)" page="\d+">\n(.*?)\n</source_excerpt>',
    re.DOTALL,
)


def quote_from(text: str, length: int = 90) -> str:
    """A verbatim slice of ``text`` ending at a space (what a good model returns)."""
    cut = text[:length]
    return cut[: cut.rfind(" ")] if " " in cut else cut


def methods_answer(system: str, user: str) -> str:
    """Quotes the first methods and results excerpts verbatim, plus one invented quote
    (1 of 4 items dropped: under the 30% that triggers a retry)."""
    excerpts = EXCERPT.findall(user)
    methods = next(e for e in excerpts if e[1] == "methods")
    results = next((e for e in excerpts if e[1] == "results"), methods)
    return json.dumps(
        {
            "methods_described": True,
            "methods": {
                "design": {"value": "survey", "chunk_ordinal": int(methods[0]),
                           "quote": quote_from(methods[2])},
                "data_collection": {"value": "Questionnaire", "chunk_ordinal": int(methods[0]),
                                    "quote": quote_from(methods[2], 70)},
                "sample_size": {"value": 999, "chunk_ordinal": int(methods[0]),
                                "quote": "a sentence the paper never contains"},
            },
            "findings": [
                {"text": "A key finding", "chunk_ordinal": int(results[0]),
                 "quote": quote_from(results[2], 120)},
            ],
        }
    )


class Network:
    """Mock HTTP: fixture PDFs behind the CDN URL; OpenAlex knows one DOI."""

    def __init__(self) -> None:
        self.hosts: list[str] = []

    def __call__(self, request: httpx.Request) -> httpx.Response:
        self.hosts.append(request.url.host)
        url = str(request.url)
        if url.startswith(CDN):
            path = PDFS / url[len(CDN) :]
            if path.is_file():
                return httpx.Response(200, content=path.read_bytes())
            if url.endswith("not-a-pdf.pdf"):
                return httpx.Response(200, content=b"<html>login page</html>")
            if url.endswith("huge.pdf"):
                return httpx.Response(200, headers={"content-length": str(11 * 1024 * 1024)})
            return httpx.Response(404)
        if request.url.host == "api.openalex.org" and "journal.pone.0247320" in url:
            return json_response(
                {"id": "https://openalex.org/W3137281547", "title": "Title from OpenAlex",
                 "publication_year": 2021, "type": "article",
                 "primary_location": {"source": {"display_name": "PLoS ONE"}}}
            )
        return httpx.Response(404)


@pytest.fixture
def network() -> Network:
    return Network()


@pytest.fixture
def provider() -> FakeProvider:
    return FakeProvider("gemini", [methods_answer])


def make_client(network: Network, router: LLMRouter, embedder: FakeEmbedder) -> TestClient:
    app = create_app(
        load_settings(environ={"AI_SERVICE_SECRET": TEST_SECRET}, env_file=None),
        services=fake_services(router=router, http_handler=network, embedder=embedder),
    )
    return TestClient(app)


@pytest.fixture
def embedder() -> FakeEmbedder:
    return FakeEmbedder()


@pytest.fixture
def api(network: Network, provider: FakeProvider, embedder: FakeEmbedder) -> Iterator[TestClient]:
    with make_client(network, LLMRouter([provider]), embedder) as client:
        yield client


def submit(client: TestClient, job_type: str, payload: dict[str, Any]) -> Any:
    body = json.dumps({"type": job_type, "payload": payload}).encode()
    return client.post("/v1/jobs", content=body, headers=signed_headers(body))


def run_job(client: TestClient, job_type: str, payload: dict[str, Any]) -> dict[str, Any]:
    response = submit(client, job_type, payload)
    assert response.status_code == 202, response.text
    job_id = response.json()["job_id"]
    deadline = time.monotonic() + 60
    while time.monotonic() < deadline:
        poll = client.get(f"/v1/jobs/{job_id}", headers=signed_headers(b""))
        view: dict[str, Any] = poll.json()
        if view["status"] in {"succeeded", "failed"}:
            return view
        time.sleep(0.05)
    raise AssertionError("job did not finish")


def pdf_payload(name: str, language: str = "en") -> dict[str, Any]:
    return {
        "source_uuid": "0b6e3c1e-9a8d-4f6b-8c7d-6e5f4a3b2c1d",
        "language": language,
        "ocr_fallback_allowed": False,
        "input": {"kind": "pdf", "file_url": CDN + name},
    }


# ---------------------------------------------------------------- acceptance: 10 PDFs


@pytest.mark.parametrize("name", sorted(EXPECTED))
def test_every_fixture_pdf_returns_a_valid_result(
    api: TestClient, name: str, embedder: FakeEmbedder
) -> None:
    expected = EXPECTED[name]
    if expected["needs_ocr"] and not tesseract_available():
        pytest.skip("Tesseract is not installed (CI and Docker have it)")
    view = run_job(api, "extract_source", pdf_payload(name, expected["language"]))
    assert view["status"] == "succeeded", view
    assert view["progress"] == 100
    result = ExtractSourceResult.model_validate(view["result"])  # the contract's shape

    if expected["needs_ocr"]:
        # Scanned: every page is read with OCR and the source becomes searchable (B5).
        assert result.status == "ready" and result.error_code is None
        assert result.resolved_kind == "pdf"
        assert result.ocr.used is True
        assert [p.ordinal for p in result.ocr.pages] == list(range(1, expected["page_count"] + 1))
        assert all(p.engine == "tesseract" for p in result.ocr.pages)
        assert result.ocr.mean_confidence is not None and result.ocr.mean_confidence >= 0.6
        assert view["usage"] == []  # no fallback: ocr_fallback_allowed is false
        text = " ".join(" ".join(c.text.split()) for c in result.chunks)
        for phrase in expected["ocr_must_contain"]:
            assert phrase in text, phrase
        assert all(1 <= c.page <= expected["page_count"] for c in result.chunks)
        return

    assert result.status == "ready" and result.error_code is None
    assert result.metadata.page_count == expected["page_count"]
    assert result.ocr.used is False and result.ocr.pages == []
    # chunks: in order, sized, embedded, never the reference list
    assert len(result.chunks) >= 10
    assert [c.ordinal for c in result.chunks] == list(range(len(result.chunks)))
    assert all(0 < len(c.text) <= TARGET_CHARS for c in result.chunks)
    assert all(len(c.embedding) == EMBEDDING_DIM for c in result.chunks)
    assert all(1 <= c.page <= expected["page_count"] for c in result.chunks)
    assert not any(c.section_kind == "references" for c in result.chunks)
    assert embedder.calls == [len(result.chunks)]  # one batch per source
    assert {s.kind for s in result.sections} >= {s["kind"] for s in expected["sections"]}

    if any(c.section_kind == "methods" for c in result.chunks):
        # the verbatim design quote survives, the invented sample-size quote is dropped
        assert result.methods_status == "ok"
        assert result.methods is not None and result.methods.design == "survey"
        assert result.methods.sample_size is None
        assert set(result.methods.evidence) == {"design", "data_collection"}
        evidence = result.methods.evidence["design"]
        assert evidence.quote in result.chunks[evidence.chunk_ordinal].text
        assert result.chunks[evidence.chunk_ordinal].section_kind == "methods"
        assert len(result.findings) == 1
        finding = result.findings[0]
        assert finding.quote in result.chunks[finding.chunk_ordinal].text
        assert result.dropped_count == 1
        assert result.prompt_version == "methods@2"
        assert [(u["provider"], u["outcome"]) for u in view["usage"]] == [("gemini", "ok")]
    else:
        assert result.methods_status == "not_found" and result.methods is None
        assert view["usage"] == [] and result.prompt_version is None


def test_openalex_metadata_replaces_guesses(api: TestClient, network: Network) -> None:
    payload = pdf_payload("01-en-survey-social-media-sme-performance.pdf")
    view = run_job(api, "extract_source", payload)
    meta = view["result"]["metadata"]
    assert meta["title"] == "Title from OpenAlex"
    assert (meta["openalex_id"], meta["venue"]) == ("W3137281547", "PLoS ONE")
    assert meta["doi"] == "10.1371/journal.pone.0247320"
    assert "api.openalex.org" in network.hosts


def test_progress_reaches_each_stage(network: Network, embedder: FakeEmbedder) -> None:
    seen: list[int] = []

    def watching(system: str, user: str) -> str:
        seen.append(client.app.state.runner.store.view(job_id).progress)  # type: ignore[attr-defined]
        return methods_answer(system, user)

    with make_client(network, LLMRouter([FakeProvider("gemini", [watching])]), embedder) as client:
        job_id = submit(
            client, "extract_source", pdf_payload("02-en-survey-fintech-sme-financing.pdf")
        ).json()["job_id"]
        deadline = time.monotonic() + 60
        poll = f"/v1/jobs/{job_id}"
        while client.get(poll, headers=signed_headers(b"")).json()["status"] != "succeeded":
            assert time.monotonic() < deadline
            time.sleep(0.05)
    assert seen == [60]  # the LLM step starts after embedding (60%)


# ---------------------------------------------------------------- unreadable vs failed


@pytest.mark.parametrize(
    ("name", "code"),
    [("not-a-pdf.pdf", "invalid_pdf"), ("huge.pdf", "file_too_large")],
)
def test_unreadable_files_are_successful_jobs(api: TestClient, name: str, code: str) -> None:
    view = run_job(api, "extract_source", pdf_payload(name))
    assert view["status"] == "succeeded"
    result = view["result"]
    assert (result["status"], result["error_code"]) == ("unreadable", code)
    assert result["chunks"] == [] and result["sections"] == [] and result["methods"] is None


def test_failed_download_fails_the_job(api: TestClient) -> None:
    view = run_job(api, "extract_source", pdf_payload("missing.pdf"))
    assert view["status"] == "failed"
    assert view["error"]["code"] == "download_failed"
    assert CDN not in json.dumps(view)  # the signed URL is never echoed


def test_llm_outage_still_returns_the_source(network: Network, embedder: FakeEmbedder) -> None:
    down = [FakeProvider("gemini", [ProviderError("rate_limited", "429")]),
            FakeProvider("groq", [ProviderError("server_error", "503")])]
    with make_client(network, LLMRouter(down), embedder) as client:
        payload = pdf_payload("04-en-qualitative-ai-integration-smes.pdf")
        view = run_job(client, "extract_source", payload)
    assert view["status"] == "succeeded"
    result = view["result"]
    assert result["status"] == "ready" and len(result["chunks"]) >= 10
    assert result["methods_status"] == "failed" and result["methods"] is None
    assert [(u["provider"], u["outcome"]) for u in view["usage"]] == [
        ("gemini", "rate_limited"), ("groq", "server_error"),
    ]


def test_falls_back_to_groq_when_gemini_is_rate_limited(
    network: Network, embedder: FakeEmbedder
) -> None:
    providers = [FakeProvider("gemini", [ProviderError("rate_limited", "429")]),
                 FakeProvider("groq", [methods_answer])]
    with make_client(network, LLMRouter(providers), embedder) as client:
        payload = pdf_payload("05-en-mixed-small-micro-enterprises-ethiopia.pdf")
        view = run_job(client, "extract_source", payload)
    assert view["result"]["methods"]["design"] == "survey"
    assert [(u["provider"], u["outcome"]) for u in view["usage"]] == [
        ("gemini", "rate_limited"), ("groq", "ok"),
    ]


# ---------------------------------------------------------------- payload validation


@pytest.mark.parametrize(
    ("change", "field"),
    [
        ({"language": "de"}, "payload.language"),
        ({"input": {"kind": "video", "file_urls": ["https://x"]}}, "payload.input: Input tag"),
        ({"input": {"kind": "images", "file_urls": []}}, "payload.input.file_urls"),
        ({"input": {"kind": "url", "url": "https://example.org"}}, "payload.input.upload_params"),
        ({"input": {"kind": "pdf"}}, "payload.input.file_url"),
        ({"extra": True}, "payload.extra"),
        ({"source_uuid": ""}, "payload.source_uuid"),
    ],
)
def test_bad_payloads_get_422_at_once(api: TestClient, change: dict[str, Any], field: str) -> None:
    response = submit(api, "extract_source", {**pdf_payload("x.pdf"), **change})
    assert response.status_code == 422
    error = response.json()["error"]
    assert error["code"] == "invalid_request"
    assert error["message"].startswith(field)
    assert "example.org" not in error["message"]  # input values are never echoed


# ---------------------------------------------------------------- compare_methods


def compare_payload() -> dict[str, Any]:
    methods = ("We interviewed 24 owner-managers of small firms in Accra between 2019 and 2020"
               " using semi-structured interviews.")
    results = "Most owners said that the cost of software was the main obstacle to growth."
    return {
        "language": "en",
        "sources": [
            {"source_id": 41, "chunks": [
                {"chunk_id": 4812, "section_kind": "methods", "page": 4, "text": methods},
                {"chunk_id": 4813, "section_kind": "results", "page": 6, "text": results},
            ]},
            {"source_id": 42, "chunks": [
                {"chunk_id": 5000, "section_kind": "results", "page": 2, "text": results},
            ]},
        ],
    }


def test_compare_methods_uses_chunk_ids(api: TestClient) -> None:
    view = run_job(api, "compare_methods", compare_payload())
    assert view["status"] == "succeeded", view
    result = CompareMethodsResult.model_validate(view["result"])
    assert result.prompt_version == "methods@2"
    first, second = result.sources
    assert first.source_id == 41 and first.methods_status == "ok"
    assert first.methods is not None and first.methods.design == "survey"
    assert first.methods.evidence["design"].chunk_id == 4812
    assert [(f.chunk_id, f.kind) for f in first.findings] == [(4813, "key_finding")]
    assert first.dropped_count == 1
    # no methods chunk: skipped, no LLM call
    assert (second.source_id, second.methods_status, second.methods) == (42, "not_found", None)
    assert len(view["usage"]) == 1


def test_compare_methods_fails_when_every_provider_is_down(
    network: Network, embedder: FakeEmbedder
) -> None:
    down = LLMRouter([FakeProvider("gemini", [ProviderError("server_error", "500")])])
    with make_client(network, down, embedder) as client:
        view = run_job(client, "compare_methods", compare_payload())
    assert view["status"] == "failed"
    assert view["error"]["code"] == "provider_unavailable"
    assert [u["outcome"] for u in view["usage"]] == ["server_error"]


@pytest.mark.parametrize(
    "change",
    [{"sources": []}, {"language": "pt"},
     {"sources": [{"source_id": 1, "chunks": [{"chunk_id": 1}]}]}],
)
def test_compare_methods_bad_payloads(api: TestClient, change: dict[str, Any]) -> None:
    assert submit(api, "compare_methods", {**compare_payload(), **change}).status_code == 422


def test_unknown_job_types_still_get_422(api: TestClient) -> None:
    response = submit(api, "summarize_everything", {})
    assert response.status_code == 422
    assert response.json()["error"]["code"] == "unknown_job_type"


def test_lifespan_warms_the_embedder_once(network: Network, provider: FakeProvider) -> None:
    embedder = FakeEmbedder()
    with make_client(network, LLMRouter([provider]), embedder):
        pass
    assert embedder.warmed == 1


def test_fixture_list_matches_the_folder() -> None:
    assert sorted(EXPECTED) == sorted(p.name for p in Path(PDFS).glob("*.pdf"))
