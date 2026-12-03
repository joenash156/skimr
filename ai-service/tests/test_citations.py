"""citation_analysis (contract 6.6, F13): matching, graph metrics and cited-by counts."""

from __future__ import annotations

import json
from typing import Any
from urllib.parse import parse_qs, urlsplit

import httpx
import pytest
from pydantic import SecretStr

from app.jobs.handlers.citation_analysis import make_citation_analysis
from app.jobs.runner import JobContext
from app.jobs.store import JobStore
from app.pipeline.citations import (
    Edge,
    Ref,
    Work,
    graph_metrics,
    match_references,
    normalise_doi,
    normalise_title,
)
from app.pipeline.cited_by import CitedByClient, WorkIds
from app.schemas.citations import CitationAnalysisPayload

from .fakes import fake_services


def ref(
    rid: int,
    raw: str = "",
    doi: str | None = None,
    title: str | None = None,
    year: int | None = None,
) -> Ref:
    return Ref(rid, raw, doi, title, year)


A = Work(1, "10.1/a", "Mobile money and small firm growth in Ghana", 2020, [])
B = Work(2, None, "Digital skills of SME owners in West Africa", 2021, [])
C = Work(3, "10.1/c", "Why small firms adopt AI tools: evidence from Accra", 2023, [])


def with_refs(work: Work, *refs: Ref) -> Work:
    return Work(work.source_id, work.doi, work.title, work.year, list(refs))


# ---------------------------------------------------------------- normalising


def test_normalise_title_and_doi() -> None:
    assert (
        normalise_title("  Évaluation des PME: une étude (2020)! ")
        == "evaluation des pme une etude 2020"
    )
    assert normalise_doi("https://doi.org/10.1234/ABC.") == "10.1234/abc"
    assert normalise_doi("doi: 10.1/x") == "10.1/x"
    assert normalise_doi("not a doi") is None
    assert normalise_doi(None) is None


# ---------------------------------------------------------------- matching


def test_doi_match() -> None:
    citing = with_refs(C, ref(900, "Someone (2020) ...", doi="https://doi.org/10.1/A"))
    edges = match_references([A, B, citing])
    assert edges == [Edge(3, 1, 900, "doi", 1.0)]


def test_title_match_from_given_title_with_year_within_one() -> None:
    citing = with_refs(C, ref(901, title="Digital skills of SME owners in West-Africa", year=2022))
    [edge] = match_references([A, B, citing])
    assert (edge.cited_source_id, edge.match_method) == (2, "title")
    assert 0.9 <= edge.confidence <= 1.0


def test_title_match_from_raw_text_guess() -> None:
    raw = "Mensah, A. (2020). Mobile money and small-firm growth in Ghana. J. Afr. Bus., 3, 1-9."
    citing = with_refs(C, ref(902, raw, year=2020))
    [edge] = match_references([A, B, citing])
    assert (edge.cited_source_id, edge.match_method) == (1, "title")


def test_title_contained_in_raw_text_when_no_title_can_be_guessed() -> None:
    raw = "Owusu K digital skills of sme owners in west africa Afr J 2021 4 1 9"
    citing = with_refs(C, ref(903, raw, year=2021))
    [edge] = match_references([A, B, citing])
    assert (edge.cited_source_id, edge.confidence) == (2, 0.9)


@pytest.mark.parametrize(
    "reference",
    [
        ref(904, title="Digital skills of SME owners in West Africa", year=2018),  # year too far
        ref(905, title="Digital skills of bank staff in East Asia", year=2021),  # different
        ref(906, doi="10.9/unknown"),  # DOI of a work outside the project, no title
    ],
)
def test_non_matches(reference: Ref) -> None:
    assert match_references([A, B, with_refs(C, reference)]) == []


def test_no_self_citation_and_one_edge_per_pair() -> None:
    citing = with_refs(
        A,
        ref(910, doi="10.1/a"),  # itself
        ref(911, doi="10.1/c"),
        ref(912, title="Why small firms adopt AI tools: evidence from Accra", year=2023),
    )
    edges = match_references([citing, B, C])
    assert edges == [Edge(1, 3, 911, "doi", 1.0)]


def test_unknown_years_still_match_on_title() -> None:
    citing = with_refs(C, ref(913, title="Mobile money and small firm growth in Ghana"))
    assert [e.cited_source_id for e in match_references([A, citing])] == [1]


# ---------------------------------------------------------------- graph


def test_graph_metrics() -> None:
    # 1 -> 2 -> 3, and 4 -> 2: source 2 is cited twice and bridges 1 to 3.
    edges = [Edge(1, 2, 1, "doi", 1.0), Edge(2, 3, 2, "doi", 1.0), Edge(4, 2, 3, "doi", 1.0)]
    metrics = {m.source_id: m for m in graph_metrics([1, 2, 3, 4, 5], edges)}
    assert metrics[2].in_degree == 2
    assert metrics[3].in_degree == 1
    assert metrics[5].in_degree == 0
    assert metrics[2].betweenness > 0
    assert metrics[1].betweenness == 0 and metrics[5].betweenness == 0
    assert all(0 <= m.betweenness <= 1 for m in metrics.values())


# ---------------------------------------------------------------- cited-by counts


class Apis:
    def __init__(
        self, openalex: list[dict[str, Any]], s2: dict[str, int] | None = None, fail: bool = False
    ) -> None:
        self.openalex = openalex
        self.s2 = s2 or {}
        self.fail = fail
        self.requests: list[httpx.Request] = []

    def __call__(self, request: httpx.Request) -> httpx.Response:
        self.requests.append(request)
        if self.fail:
            return httpx.Response(503)
        if request.url.host == "api.openalex.org":
            field, _, values = parse_qs(urlsplit(str(request.url)).query)["filter"][0].partition(
                ":"
            )
            wanted = set(values.split("|"))
            results = [
                w
                for w in self.openalex
                if (field == "openalex" and w["id"].rsplit("/", 1)[-1] in wanted)
                or (field == "doi" and (w["doi"] or "").removeprefix("https://doi.org/") in wanted)
            ]
            return httpx.Response(200, json={"results": results})
        if request.url.host == "api.semanticscholar.org":
            ids = json.loads(request.content)["ids"]
            return httpx.Response(
                200,
                json=[{"citationCount": self.s2[i[4:]]} if i[4:] in self.s2 else None for i in ids],
            )
        return httpx.Response(404)


OPENALEX_WORKS = [
    {"id": "https://openalex.org/W1", "doi": "https://doi.org/10.1/a", "cited_by_count": 17},
    {"id": "https://openalex.org/W3", "doi": None, "cited_by_count": 4},
]
WORK_IDS = [
    WorkIds(1, "10.1/a", None),  # OpenAlex by DOI
    WorkIds(2, "10.1/b", None),  # Semantic Scholar
    WorkIds(3, None, "W3"),  # OpenAlex by id
    WorkIds(4, None, None),  # nothing to ask
    WorkIds(5, "10.1/zzz", None),  # nobody knows it
]


def client(apis: Apis, **keys: str) -> CitedByClient:
    http = httpx.Client(transport=httpx.MockTransport(apis))
    return CitedByClient(http, *(SecretStr(keys[k]) if k in keys else None for k in ("oa", "s2")))


def test_counts_from_openalex_then_semantic_scholar() -> None:
    apis = Apis(OPENALEX_WORKS, {"10.1/b": 9})
    counts = {c.source_id: c for c in client(apis, s2="s2-key").counts(WORK_IDS)}
    assert (counts[1].cited_by_count, counts[1].provider) == (17, "openalex")
    assert (counts[2].cited_by_count, counts[2].provider) == (9, "semantic_scholar")
    assert (counts[3].cited_by_count, counts[3].provider) == (4, "openalex")
    assert (counts[4].cited_by_count, counts[4].provider) == (None, None)
    assert (counts[5].cited_by_count, counts[5].provider) == (None, None)
    s2 = [r for r in apis.requests if r.url.host == "api.semanticscholar.org"]
    assert s2[0].headers["x-api-key"] == "s2-key"
    assert json.loads(s2[0].content)["ids"] == ["DOI:10.1/b", "DOI:10.1/zzz"]


def test_found_counts_are_cached() -> None:
    apis = Apis(OPENALEX_WORKS, {"10.1/b": 9})
    cited_by = client(apis)
    cited_by.counts(WORK_IDS)
    asked = len(apis.requests)
    again = cited_by.counts(WORK_IDS[:3])
    assert len(apis.requests) == asked  # all three were cached
    assert [c.cited_by_count for c in again] == [17, 9, 4]


def test_openalex_key_is_a_query_parameter() -> None:
    apis = Apis(OPENALEX_WORKS)
    client(apis, oa="oa-key").counts([WorkIds(1, "10.1/a", None)])
    assert parse_qs(urlsplit(str(apis.requests[0].url)).query)["api_key"] == ["oa-key"]


def test_failures_mean_not_found() -> None:
    counts = client(Apis([], fail=True)).counts(WORK_IDS)
    assert all(c.cited_by_count is None and c.provider is None for c in counts)


def test_batches_of_fifty() -> None:
    apis = Apis([])
    client(apis).counts([WorkIds(i, f"10.1/{i}", None) for i in range(120)])
    openalex = [r for r in apis.requests if r.url.host == "api.openalex.org"]
    s2 = [r for r in apis.requests if r.url.host == "api.semanticscholar.org"]
    assert len(openalex) == 3 and len(s2) == 3


# ---------------------------------------------------------------- job


def test_job_result() -> None:
    payload = {
        "sources": [
            {
                "source_id": 41,
                "doi": "10.1/a",
                "title": A.title,
                "year": 2020,
                "openalex_id": "W1",
                "references": [],
            },
            {
                "source_id": 43,
                "doi": None,
                "title": C.title,
                "year": 2023,
                "openalex_id": None,
                "references": [
                    {
                        "reference_id": 900,
                        "raw_text": "x",
                        "doi": "10.1/a",
                        "title": None,
                        "year": 2020,
                    }
                ],
            },
        ]
    }
    store = JobStore()
    job_id = store.create("citation_analysis", payload)
    store.start(job_id)
    handler = make_citation_analysis(fake_services(http_handler=Apis(OPENALEX_WORKS)))
    result = handler(payload, JobContext(job_id, store))
    assert result["edges"] == [
        {
            "citing_source_id": 43,
            "cited_source_id": 41,
            "reference_id": 900,
            "match_method": "doi",
            "confidence": 1.0,
        }
    ]
    assert {m["source_id"]: m["in_degree"] for m in result["metrics"]} == {41: 1, 43: 0}
    assert result["cited_by"] == [
        {"source_id": 41, "cited_by_count": 17, "provider": "openalex"},
        {"source_id": 43, "cited_by_count": None, "provider": None},
    ]


@pytest.mark.parametrize(
    "payload",
    [
        {"sources": []},
        {"sources": [{"source_id": 1}, {"source_id": 1}]},
        {"sources": [{"source_id": 1, "references": [{"reference_id": 1, "extra": 1}]}]},
    ],
)
def test_bad_payloads_are_rejected(payload: dict[str, Any]) -> None:
    with pytest.raises(ValueError):
        CitationAnalysisPayload.model_validate(payload)
