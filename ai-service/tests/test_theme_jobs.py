"""``cluster_project`` and ``synthesize`` through ``POST /v1/jobs`` (contract 6.3, 6.4)."""

from __future__ import annotations

import json
import time
from collections.abc import Iterator
from typing import Any

import numpy as np
import pytest
from fastapi.testclient import TestClient

from app.config import load_settings
from app.llm.base import ProviderError
from app.llm.router import LLMRouter
from app.main import create_app
from app.schemas.themes import ClusterProjectResult, SynthesizeResult

from .conftest import TEST_SECRET, signed_headers
from .fakes import FakeEmbedder, FakeProvider, Reply, fake_services


def make_client(*script: Reply) -> tuple[TestClient, FakeProvider]:
    provider = FakeProvider("gemini", list(script))
    app = create_app(
        load_settings(environ={"AI_SERVICE_SECRET": TEST_SECRET}, env_file=None),
        services=fake_services(router=LLMRouter([provider]), embedder=FakeEmbedder()),
    )
    return TestClient(app), provider


def submit(client: TestClient, job_type: str, payload: dict[str, Any]) -> Any:
    body = json.dumps({"type": job_type, "payload": payload}).encode()
    return client.post("/v1/jobs", content=body, headers=signed_headers(body))


def run_job(client: TestClient, job_type: str, payload: dict[str, Any]) -> dict[str, Any]:
    response = submit(client, job_type, payload)
    assert response.status_code == 202, response.text
    job_id = response.json()["job_id"]
    deadline = time.monotonic() + 30
    while time.monotonic() < deadline:
        view: dict[str, Any] = client.get(f"/v1/jobs/{job_id}", headers=signed_headers(b"")).json()
        if view["status"] in {"succeeded", "failed"}:
            return view
        time.sleep(0.02)
    raise AssertionError("job did not finish")


# ---------------------------------------------------------------- cluster_project


def cluster_payload(groups: list[int], language: str = "en") -> dict[str, Any]:
    rng = np.random.default_rng(0)
    centres = rng.normal(size=(max(groups) + 1, 384))
    return {
        "language": language,
        "sources": [
            {
                "source_id": 100 + i,
                "vector": (centres[g] + 0.05 * rng.normal(size=384)).tolist(),
                "samples": [
                    {"chunk_id": 1000 + 10 * i + j, "text": f"Source {i} group {g} sample {j}."}
                    for j in range(2)
                ],
            }
            for i, g in enumerate(groups)
        ],
    }


def names_answer(system: str, user: str) -> str:
    count = user.count("<theme number=")
    themes = [
        {"theme": n, "name": f"Topic {n}", "description": "One line."} for n in range(1, count + 1)
    ]
    return json.dumps({"themes": themes})


@pytest.fixture
def themes_client() -> Iterator[tuple[TestClient, FakeProvider]]:
    client, provider = make_client(names_answer)
    with client:
        yield client, provider


def test_cluster_project_returns_named_themes(
    themes_client: tuple[TestClient, FakeProvider],
) -> None:
    client, provider = themes_client
    view = run_job(client, "cluster_project", cluster_payload([0, 0, 0, 1, 1], "fr"))
    assert view["status"] == "succeeded", view
    result = ClusterProjectResult.model_validate(view["result"])
    assert result.prompt_version == "themes@1"
    # largest theme first, named in order
    assert [t.name for t in result.themes] == ["Topic 1", "Topic 2"]
    assert sorted(result.themes[0].source_ids) == [100, 101, 102]
    assert sorted(result.themes[1].source_ids) == [103, 104]
    for theme in result.themes:
        assert len(theme.scores) == len(theme.source_ids)
        assert theme.description == "One line."
    assert result.unclustered == []
    assert view["progress"] == 100
    assert [u["outcome"] for u in view["usage"]] == ["ok"]
    assert "Output language: French." in provider.calls[0][1]


def test_cluster_project_hdbscan_noise_is_unclustered(
    themes_client: tuple[TestClient, FakeProvider],
) -> None:
    client, _ = themes_client
    payload = cluster_payload([0] * 4 + [1] * 4 + [2])
    # pointing away from both groups: farther from them than they are from each other
    away = -np.asarray(payload["sources"][0]["vector"]) - np.asarray(
        payload["sources"][4]["vector"]
    )
    payload["sources"][8]["vector"] = away.tolist()
    view = run_job(client, "cluster_project", payload)
    result = ClusterProjectResult.model_validate(view["result"])
    assert result.unclustered == [108]
    assert sorted(sorted(t.source_ids) for t in result.themes) == [
        [100, 101, 102, 103],
        [104, 105, 106, 107],
    ]


def test_cluster_project_fails_when_every_provider_is_down() -> None:
    client, _ = make_client(ProviderError("rate_limited", "429"))
    with client:
        view = run_job(client, "cluster_project", cluster_payload([0, 1]))
    assert view["status"] == "failed"
    assert view["error"]["code"] == "provider_unavailable"
    assert [u["outcome"] for u in view["usage"]] == ["rate_limited"]


def bad_cluster_payloads() -> list[tuple[dict[str, Any], str]]:
    one = cluster_payload([0])
    repeated = cluster_payload([0, 1])
    repeated["sources"][1]["source_id"] = 100
    short = cluster_payload([0, 1])
    short["sources"][0]["vector"] = [0.1] * 10
    infinite = cluster_payload([0, 1])
    infinite["sources"][0]["vector"][0] = float("inf")
    no_samples = cluster_payload([0, 1])
    no_samples["sources"][0]["samples"] = []
    extra = cluster_payload([0, 1])
    extra["sources"][0]["title"] = "unexpected"
    language = cluster_payload([0, 1], "pt")
    many = cluster_payload([0, 1] * 16)
    return [
        (one, "payload.sources"),
        (repeated, "payload.sources"),
        (short, "payload.sources.0.vector"),
        (infinite, "payload.sources.0.vector"),
        (no_samples, "payload.sources.0.samples"),
        (extra, "payload.sources.0.title"),
        (language, "payload.language"),
        (many, "payload.sources"),
    ]


@pytest.mark.parametrize(("payload", "field"), bad_cluster_payloads())
def test_cluster_project_bad_payloads_get_422(
    themes_client: tuple[TestClient, FakeProvider], payload: dict[str, Any], field: str
) -> None:
    client, _ = themes_client
    body = json.dumps({"type": "cluster_project", "payload": payload})
    body = body.replace("Infinity", "1e999")  # strict JSON has no Infinity; 1e999 overflows to inf
    response = client.post("/v1/jobs", content=body.encode(), headers=signed_headers(body.encode()))
    assert response.status_code == 422, response.text
    error = response.json()["error"]
    assert error["code"] == "invalid_request"
    assert error["message"].startswith(field), error["message"]


# ---------------------------------------------------------------- synthesize

COST = "Overall, 62% of respondents cited cost as the primary barrier to adopting cloud tools."
SKILLS = "Owner-managers reported that a lack of digital skills slowed adoption in rural firms."


def synth_payload(language: str = "en") -> dict[str, Any]:
    return {
        "language": language,
        "research_question": "What slows digital adoption in SMEs?",
        "themes": [
            {
                "theme_id": 7,
                "name": "Cost barriers",
                "description": "Why firms hold back.",
                "chunks": [
                    {
                        "chunk_id": 4812,
                        "source_id": 41,
                        "source_type": "journal_article",
                        "text": COST,
                    },
                    {"chunk_id": 4813, "source_id": 42, "source_type": "report", "text": SKILLS},
                ],
            },
            {
                "theme_id": 9,
                "name": "Skills",
                "chunks": [
                    {"chunk_id": 5000, "source_id": 42, "source_type": "report", "text": SKILLS},
                ],
            },
        ],
    }


def synthesis_answer(system: str, user: str) -> str:
    if 'chunk_id="4812"' in user:
        findings = [
            {
                "key": "f1",
                "text": "Cuesta.",
                "chunk_id": 4812,
                "quote": "62% of respondents cited cost as the primary barrier",
            },
            {
                "key": "f2",
                "text": "Habilidades.",
                "chunk_id": 4813,
                "quote": "a lack of digital skills slowed adoption in rural firms",
            },
            {
                "key": "f3",
                "text": "Inventado.",
                "chunk_id": 4813,
                "quote": "a sentence the paper never says",
            },
        ]
        interpretations = [
            {"text": "Ambos.", "supported_by": ["f1", "f2"]},
            {"text": "Mal.", "supported_by": ["f3"]},
        ]
    else:
        findings = [
            {
                "key": "f1",
                "text": "Skills.",
                "chunk_id": 5000,
                "quote": "a lack of digital skills slowed adoption in rural firms",
            },
        ]
        interpretations = []
    return json.dumps({"findings": findings, "interpretations": interpretations})


def test_synthesize_checks_every_item() -> None:
    client, provider = make_client(synthesis_answer)
    with client:
        view = run_job(client, "synthesize", synth_payload("es"))
    assert view["status"] == "succeeded", view
    result = SynthesizeResult.model_validate(view["result"])
    assert result.prompt_version == "synthesize@1"
    first, second = result.themes
    assert first.theme_id == 7
    assert [f.key for f in first.findings] == ["f1", "f2"]
    assert [i.supported_by for i in first.interpretations] == [["f1", "f2"]]
    assert first.dropped_count == 2  # f3 (bad quote) and the interpretation resting on it
    assert second.theme_id == 9
    assert [f.chunk_id for f in second.findings] == [5000]
    assert second.dropped_count == 0
    assert result.dropped_count == 2
    # 2 of 5 items failed in theme 7 (40%), so it was retried once; theme 9 needed one call
    assert len(provider.calls) == 3
    assert "Output language: Spanish." in provider.calls[0][1]
    assert view["progress"] == 100
    assert len(view["usage"]) == 3


def test_synthesize_fails_when_every_provider_is_down() -> None:
    client, _ = make_client(ProviderError("server_error", "503"))
    with client:
        view = run_job(client, "synthesize", synth_payload())
    assert view["status"] == "failed"
    assert view["error"]["code"] == "provider_unavailable"


def bad_synth_payloads() -> list[tuple[dict[str, Any], str]]:
    no_themes = dict(synth_payload(), themes=[])
    repeated_theme = synth_payload()
    repeated_theme["themes"][1]["theme_id"] = 7
    repeated_chunk = synth_payload()
    repeated_chunk["themes"][0]["chunks"][1]["chunk_id"] = 4812
    too_many_chunks = synth_payload()
    chunk = too_many_chunks["themes"][1]["chunks"][0]
    too_many_chunks["themes"][1]["chunks"] = [dict(chunk, chunk_id=i) for i in range(13)]
    bad_type = synth_payload()
    bad_type["themes"][0]["chunks"][0]["source_type"] = "tweet"
    empty_text = synth_payload()
    empty_text["themes"][0]["chunks"][0]["text"] = ""
    long_question = dict(synth_payload(), research_question="x" * 1001)
    return [
        (no_themes, "payload.themes"),
        (repeated_theme, "payload.themes"),
        (repeated_chunk, "payload.themes.0.chunks"),
        (too_many_chunks, "payload.themes.1.chunks"),
        (bad_type, "payload.themes.0.chunks.0.source_type"),
        (empty_text, "payload.themes.0.chunks.0.text"),
        (long_question, "payload.research_question"),
    ]


@pytest.mark.parametrize(("payload", "field"), bad_synth_payloads())
def test_synthesize_bad_payloads_get_422(payload: dict[str, Any], field: str) -> None:
    client, _ = make_client(synthesis_answer)
    with client:
        response = submit(client, "synthesize", payload)
    assert response.status_code == 422, response.text
    error = response.json()["error"]
    assert error["code"] == "invalid_request"
    assert error["message"].startswith(field), error["message"]
