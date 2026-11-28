from __future__ import annotations

import json
import os
from pathlib import Path
from typing import Any

import numpy as np
import pytest
from fastapi.testclient import TestClient

from app.pipeline.embed import (
    EMBEDDING_DIM,
    MAX_WINDOWS_PER_TEXT,
    MODEL_NAME,
    WINDOW_CHARS,
    FastEmbedder,
    windows,
)

from .conftest import signed_headers


def post_embed(client: TestClient, body: dict[str, Any]) -> Any:
    raw = json.dumps(body).encode()
    return client.post("/v1/embed", content=raw, headers=signed_headers(raw))


def test_returns_one_384_dim_vector_per_text(client: TestClient) -> None:
    texts = ["AI adoption in Ghanaian SMEs", "adopción de IA", "adoption de l'IA"]
    response = post_embed(client, {"texts": texts})
    assert response.status_code == 200
    vectors = response.json()["vectors"]
    assert len(vectors) == len(texts)
    assert all(len(v) == EMBEDDING_DIM for v in vectors)


def test_accepts_exactly_32_texts(client: TestClient) -> None:
    response = post_embed(client, {"texts": [f"t{i}" for i in range(32)]})
    assert response.status_code == 200
    assert len(response.json()["vectors"]) == 32


@pytest.mark.parametrize(
    "body",
    [
        {"texts": [f"t{i}" for i in range(33)]},  # too many
        {"texts": []},  # empty
        {},  # missing
        {"texts": "not a list"},
        {"texts": ["ok"], "extra": 1},
    ],
)
def test_invalid_requests_are_rejected(client: TestClient, body: dict[str, Any]) -> None:
    assert post_embed(client, body).status_code == 422


def test_requires_signature(client: TestClient) -> None:
    assert client.post("/v1/embed", json={"texts": ["x"]}).status_code == 401


def test_text_over_10000_characters_is_rejected(client: TestClient) -> None:
    assert post_embed(client, {"texts": ["x" * 10_001]}).status_code == 422


def test_short_text_is_one_window() -> None:
    assert windows("  AI   adoption in SMEs ") == ["AI adoption in SMEs"]


def test_long_text_is_split_into_overlapping_windows_at_spaces() -> None:
    text = " ".join(f"word{i}" for i in range(400))  # about 3,000 characters
    parts = windows(text)
    assert len(parts) > 5
    assert all(len(p) <= WINDOW_CHARS for p in parts)
    assert all(not p.startswith(" ") and not p.endswith(" ") for p in parts)
    words = text.split()
    assert all(w in words for p in parts for w in p.split())  # never cut inside a word
    assert parts[0].split()[-1] in parts[1]  # consecutive windows overlap
    assert parts[-1].endswith("word399")  # the whole text is covered


def test_windows_are_capped() -> None:
    assert len(windows("abcdefghi " * 5000)) == MAX_WINDOWS_PER_TEXT


@pytest.mark.skipif(
    os.environ.get("SKIMR_REAL_MODEL") != "1",
    reason="downloads the 220 MB model; run with SKIMR_REAL_MODEL=1",
)
def test_real_model_is_multilingual_and_normalised() -> None:
    embedder = FastEmbedder()
    long_es = "La adopción de la inteligencia artificial en las pymes de Ghana. " * 30
    vectors = np.array(
        embedder.embed(
            ["AI adoption among SMEs in Ghana", "L'adoption de l'IA par les PME", long_es, ""]
        )
    )
    assert vectors.shape == (4, EMBEDDING_DIM)
    assert np.allclose(np.linalg.norm(vectors[:3], axis=1), 1.0, atol=1e-4)
    assert vectors[0] @ vectors[1] > 0.6  # same meaning, different language


def test_docker_image_bakes_in_the_trimmed_model() -> None:
    from app.tools import trim_model

    assert trim_model.MODEL_NAME == MODEL_NAME  # the build trims the model the service uses
    dockerfile = (Path(__file__).parent.parent / "Dockerfile").read_text(encoding="utf-8")
    assert "trim_model.py --out /model --check" in dockerfile
    assert "COPY --from=model /model /srv/model" in dockerfile
    assert "EMBED_MODEL_PATH=/srv/model" in dockerfile


def test_embedder_loads_the_model_from_embed_model_path(
    monkeypatch: pytest.MonkeyPatch, tmp_path: Path
) -> None:
    seen: dict[str, object] = {}

    class FakeTextEmbedding:
        def __init__(self, **kwargs: object) -> None:
            seen.update(kwargs)

    import fastembed

    monkeypatch.setattr(fastembed, "TextEmbedding", FakeTextEmbedding)
    monkeypatch.setenv("EMBED_MODEL_PATH", str(tmp_path))
    FastEmbedder().warm()
    assert seen["specific_model_path"] == str(tmp_path)
    assert seen["model_name"] == MODEL_NAME
    assert seen["enable_cpu_mem_arena"] is False
