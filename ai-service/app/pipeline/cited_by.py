"""External citation counts (contract 6.6 ``cited_by``): OpenAlex, then Semantic Scholar.

OpenAlex is asked in batches of 50 (by OpenAlex id when known, otherwise by DOI). DOIs
OpenAlex doesn't know are asked from Semantic Scholar's batch endpoint. A source that
neither knows gets ``provider: null`` and ``cited_by_count: null``. Any failure just
means "not found": the job never fails because of a count.

Found counts are cached in memory for 7 days (spec 6.5). Keys travel as a query
parameter (OpenAlex) or header (Semantic Scholar), and request URLs are never logged.
"""

from __future__ import annotations

import re
import threading
import time
from collections import OrderedDict
from collections.abc import Callable, Sequence
from dataclasses import dataclass
from typing import Any, Literal

import httpx
from pydantic import SecretStr

from app.pipeline.citations import normalise_doi

OPENALEX_WORKS_URL = "https://api.openalex.org/works"
SEMANTIC_SCHOLAR_BATCH_URL = "https://api.semanticscholar.org/graph/v1/paper/batch"
BATCH_SIZE = 50
TIMEOUT_SECONDS = 10.0
CACHE_TTL_SECONDS = 7 * 24 * 3600
CACHE_SIZE = 4096
_OPENALEX_ID = re.compile(r"^W\d{1,12}$")
_FILTER_UNSAFE = re.compile(r"[|,\s]")

Provider = Literal["openalex", "semantic_scholar"]


@dataclass(frozen=True)
class WorkIds:
    source_id: int
    doi: str | None
    openalex_id: str | None


@dataclass(frozen=True)
class Count:
    source_id: int
    cited_by_count: int | None
    provider: Provider | None


def _count(value: Any) -> int | None:
    return value if isinstance(value, int) and value >= 0 else None


class CitedByClient:
    """Thread-safe; one per app."""

    def __init__(
        self,
        http: httpx.Client,
        openalex_api_key: SecretStr | None = None,
        semantic_scholar_api_key: SecretStr | None = None,
        clock: Callable[[], float] = time.monotonic,
    ) -> None:
        self._http = http
        self._openalex_key = (openalex_api_key or SecretStr("")).get_secret_value()
        self._s2_key = (semantic_scholar_api_key or SecretStr("")).get_secret_value()
        self._clock = clock
        self._cache: OrderedDict[str, tuple[float, int, Provider]] = OrderedDict()
        self._lock = threading.Lock()

    # ------------------------------------------------------------ cache

    def _cached(self, key: str) -> tuple[int, Provider] | None:
        with self._lock:
            hit = self._cache.get(key)
            if hit is None or hit[0] <= self._clock():
                return None
            self._cache.move_to_end(key)
            return hit[1], hit[2]

    def _store(self, key: str, count: int, provider: Provider) -> None:
        with self._lock:
            self._cache[key] = (self._clock() + CACHE_TTL_SECONDS, count, provider)
            while len(self._cache) > CACHE_SIZE:
                self._cache.popitem(last=False)

    # ------------------------------------------------------------ providers

    def _openalex(self, field: str, values: Sequence[str]) -> dict[str, int]:
        """{"openalex:W1" or "doi:10.x/y": count} for one filter field (``openalex``, ``doi``)."""
        found: dict[str, int] = {}
        for start in range(0, len(values), BATCH_SIZE):
            batch = values[start : start + BATCH_SIZE]
            params = {
                "filter": f"{field}:{'|'.join(batch)}",
                "per-page": str(BATCH_SIZE),
                "select": "id,doi,cited_by_count",
            }
            if self._openalex_key:
                params["api_key"] = self._openalex_key
            try:
                response = self._http.get(
                    OPENALEX_WORKS_URL, params=params, timeout=TIMEOUT_SECONDS
                )
                results = response.json().get("results") if response.status_code == 200 else None
            except (httpx.HTTPError, ValueError, AttributeError):
                continue
            for work in results if isinstance(results, list) else []:
                if not isinstance(work, dict) or _count(work.get("cited_by_count")) is None:
                    continue
                count = work["cited_by_count"]
                work_id = str(work.get("id") or "").rsplit("/", 1)[-1]
                doi = normalise_doi(str(work.get("doi") or ""))
                if _OPENALEX_ID.match(work_id):
                    found[f"openalex:{work_id}"] = count
                if doi:
                    found[f"doi:{doi}"] = count
        return found

    def _semantic_scholar(self, dois: Sequence[str]) -> dict[str, int]:
        found: dict[str, int] = {}
        headers = {"x-api-key": self._s2_key} if self._s2_key else {}
        for start in range(0, len(dois), BATCH_SIZE):
            batch = list(dois[start : start + BATCH_SIZE])
            try:
                response = self._http.post(
                    SEMANTIC_SCHOLAR_BATCH_URL,
                    params={"fields": "citationCount"},
                    json={"ids": [f"DOI:{doi}" for doi in batch]},
                    headers=headers,
                    timeout=TIMEOUT_SECONDS,
                )
                papers = response.json() if response.status_code == 200 else None
            except (httpx.HTTPError, ValueError):
                continue
            if not isinstance(papers, list) or len(papers) != len(batch):
                continue
            for doi, paper in zip(batch, papers, strict=True):
                count = _count(paper.get("citationCount")) if isinstance(paper, dict) else None
                if count is not None:
                    found[doi] = count
        return found

    # ------------------------------------------------------------ entry point

    def counts(self, works: Sequence[WorkIds]) -> list[Count]:
        keys: dict[int, list[str]] = {}
        for work in works:
            options = []
            if work.openalex_id and _OPENALEX_ID.match(work.openalex_id):
                options.append(f"openalex:{work.openalex_id}")
            doi = normalise_doi(work.doi)
            if doi and not _FILTER_UNSAFE.search(doi):
                options.append(f"doi:{doi}")
            keys[work.source_id] = options

        answers: dict[str, tuple[int, Provider]] = {}
        for options in keys.values():
            for key in options:
                hit = self._cached(key)
                if hit is not None:
                    answers[key] = hit

        def unanswered(prefix: str) -> list[str]:
            wanted = {
                key[len(prefix) :]
                for options in keys.values()
                if not any(k in answers for k in options)
                for key in options
                if key.startswith(prefix)
            }
            return sorted(wanted)

        for field, prefix in (("openalex", "openalex:"), ("doi", "doi:")):
            values = unanswered(prefix)
            if values:
                for key, count in self._openalex(field, values).items():
                    answers[key] = (count, "openalex")
                    self._store(key, count, "openalex")
        dois = unanswered("doi:")
        if dois:
            for doi, count in self._semantic_scholar(dois).items():
                answers[f"doi:{doi}"] = (count, "semantic_scholar")
                self._store(f"doi:{doi}", count, "semantic_scholar")

        result = []
        for work in works:
            hit = next((answers[k] for k in keys[work.source_id] if k in answers), None)
            result.append(Count(work.source_id, hit[0] if hit else None, hit[1] if hit else None))
        return result
