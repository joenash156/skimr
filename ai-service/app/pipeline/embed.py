"""Text embeddings (spec 6.3): a multilingual 384-dimension model via fastembed (ONNX).

``paraphrase-multilingual-MiniLM-L12-v2`` is the only multilingual 384-dimension model on
fastembed's supported list. It reads at most 128 tokens (about 500 characters), so a
longer text is embedded as overlapping windows whose vectors are averaged, so the whole
chunk counts, not just its first third. Vectors are L2-normalised: cosine similarity is
a dot product.

The model is loaded once (at startup, ``warm()``) and calls are serialised with a lock,
so two jobs never hold two sets of activations at once (512 MB limit, spec 17.3).

In the Docker image ``EMBED_MODEL_PATH`` points to a copy trimmed to Latin and Greek
tokens (``app/tools/trim_model.py``): the same vectors for EN/FR/ES text with about
half the memory. Without it, the full model is downloaded and used.
"""

from __future__ import annotations

import os
import threading
from collections.abc import Sequence
from typing import Any, Protocol

import numpy as np

EMBEDDING_DIM = 384
MODEL_NAME = "sentence-transformers/paraphrase-multilingual-MiniLM-L12-v2"
WINDOW_CHARS = 500
WINDOW_OVERLAP = 100
MAX_WINDOWS_PER_TEXT = 24  # 10,000 characters of title + abstract
# 8 windows per ONNX run: 16 added a ~57 MB activation spike that broke the 512 MB limit.
BATCH_SIZE = 8
THREADS = 2


class Embedder(Protocol):
    def warm(self) -> None: ...

    def embed(self, texts: Sequence[str]) -> list[list[float]]:
        """One normalised ``EMBEDDING_DIM`` vector per text, in order."""
        ...


def windows(text: str) -> list[str]:
    """Overlapping slices of about ``WINDOW_CHARS``, cut at spaces."""
    text = " ".join(text.split())
    if len(text) <= WINDOW_CHARS:
        return [text]
    out: list[str] = []
    start = 0
    while start < len(text) and len(out) < MAX_WINDOWS_PER_TEXT:
        end = min(start + WINDOW_CHARS, len(text))
        if end < len(text):
            space = text.rfind(" ", start + WINDOW_CHARS // 2, end)
            end = space if space != -1 else end
        out.append(text[start:end])
        if end >= len(text):
            break
        nxt = text.find(" ", end - WINDOW_OVERLAP, end)
        start = nxt + 1 if nxt != -1 else end
    return out


def _normalise(matrix: np.ndarray[Any, Any]) -> np.ndarray[Any, Any]:
    norms = np.linalg.norm(matrix, axis=1, keepdims=True)
    result: np.ndarray[Any, Any] = matrix / np.where(norms == 0, 1.0, norms)
    return result


class FastEmbedder:
    """The real model. Loading downloads it once into ``FASTEMBED_CACHE_PATH`` (the
    Docker image ships it, so production never downloads at startup)."""

    def __init__(self, model_name: str = MODEL_NAME) -> None:
        self._model_name = model_name
        self._model: Any = None
        self._lock = threading.Lock()

    def warm(self) -> None:
        with self._lock:
            self._load_locked()

    def _load_locked(self) -> Any:
        if self._model is None:
            from fastembed import TextEmbedding  # heavy import, deferred until needed

            self._model = TextEmbedding(
                model_name=self._model_name,
                specific_model_path=os.environ.get("EMBED_MODEL_PATH") or None,
                cache_dir=os.environ.get("FASTEMBED_CACHE_PATH") or None,
                threads=THREADS,
                # No memory arena: about 80 MB less while embedding, about 15% slower.
                enable_cpu_mem_arena=False,
            )
        return self._model

    def embed(self, texts: Sequence[str]) -> list[list[float]]:
        if not texts:
            return []
        owners: list[int] = []
        pieces: list[str] = []
        for index, text in enumerate(texts):
            for piece in windows(text) if text.strip() else [""]:
                owners.append(index)
                pieces.append(piece)
        with self._lock:
            model = self._load_locked()
            vectors = np.asarray(
                list(model.embed(pieces, batch_size=BATCH_SIZE)), dtype=np.float32
            )
        sums = np.zeros((len(texts), EMBEDDING_DIM), dtype=np.float32)
        np.add.at(sums, np.asarray(owners), _normalise(vectors))
        return [[round(float(x), 6) for x in row] for row in _normalise(sums)]
