from __future__ import annotations

from typing import Any

import httpx
import pytest
from pydantic import SecretStr

from app.pipeline.metadata import MetadataClient, merge, parse_crossref, parse_openalex
from app.schemas.extract import Author, SourceMetadata

from .fakes import json_response

DOI = "10.1371/journal.pone.0247320"

OPENALEX_WORK: dict[str, Any] = {
    "id": "https://openalex.org/W3137281547",
    "doi": "https://doi.org/10.1371/journal.pone.0247320",
    "title": "Effects of entrepreneurial orientation on social media adoption",
    "publication_year": 2021,
    "publication_date": "2021-04-01",
    "language": "en",
    "type": "article",
    "authorships": [
        {"author": {"display_name": "Sikandar Ali Qalati"}},
        {"author": {"display_name": "Mingyue Fan"}},
        {"author": {}, "raw_author_name": ""},
    ],
    "primary_location": {
        "source": {
            "display_name": "PLoS ONE", "host_organization_name": "Public Library of Science"
        }
    },
    "biblio": {"first_page": "e0247320", "last_page": None},
    "abstract_inverted_index": {"Small": [0], "firms": [1], "adopt": [2], "tools.": [3]},
}

CROSSREF_MESSAGE: dict[str, Any] = {
    "title": ["Les identités des dirigeants de PME"],
    "author": [{"given": "Amira", "family": "Ben Salah"}, {"given": "X"}],
    "issued": {"date-parts": [[2024, 3]]},
    "container-title": ["Revue Interdisciplinaire Droit et Organisations"],
    "publisher": "HAL",
    "page": "12-34",
    "abstract": "<jats:p>Une <jats:italic>étude</jats:italic> des PME.</jats:p>",
    "type": "journal-article",
    "language": "fr",
}


def test_parse_openalex() -> None:
    meta = parse_openalex(OPENALEX_WORK)
    assert meta.title == OPENALEX_WORK["title"]
    assert meta.authors == [
        Author(given="Sikandar Ali", family="Qalati"),
        Author(given="Mingyue", family="Fan"),
    ]
    assert (meta.year, meta.openalex_id, meta.language) == (2021, "W3137281547", "en")
    assert (meta.venue, meta.publisher) == ("PLoS ONE", "Public Library of Science")
    assert meta.work_type == "journal_article"
    assert meta.page_range == "e0247320"
    assert meta.abstract == "Small firms adopt tools."
    assert meta.published_date == "2021-04-01"


def test_parse_openalex_unknown_values() -> None:
    meta = parse_openalex({"type": "dataset", "language": "pt", "publication_year": "2020"})
    assert (meta.work_type, meta.language, meta.year, meta.title) == ("other", None, None, None)


def test_parse_crossref() -> None:
    meta = parse_crossref(CROSSREF_MESSAGE)
    assert meta.title == "Les identités des dirigeants de PME"
    assert meta.authors == [Author(given="Amira", family="Ben Salah")]
    assert (meta.year, meta.page_range, meta.language) == (2024, "12-34", "fr")
    assert meta.abstract == "Une étude des PME."  # JATS tags stripped
    assert meta.work_type == "journal_article"


def test_merge_prefers_looked_up_values_but_keeps_the_rest() -> None:
    guessed = SourceMetadata(
        title="Guessed title", authors=[Author(given="A", family="Guess")], year=2020,
        doi=DOI, language="en", page_count=18,
    )
    found = SourceMetadata(title="Real title", year=2021, venue="PLoS ONE", abstract="")
    merged = merge(guessed, found)
    assert (merged.title, merged.year, merged.venue) == ("Real title", 2021, "PLoS ONE")
    assert merged.authors == guessed.authors  # lookup had none
    assert (merged.doi, merged.page_count, merged.language) == (DOI, 18, "en")
    assert merge(guessed, None) == guessed


class Recorder:
    def __init__(self, responses: dict[str, httpx.Response]) -> None:
        self.responses = responses
        self.requests: list[httpx.Request] = []

    def __call__(self, request: httpx.Request) -> httpx.Response:
        self.requests.append(request)
        return self.responses.get(request.url.host, httpx.Response(404))


def make(recorder: Recorder, key: str = "") -> MetadataClient:
    http = httpx.Client(transport=httpx.MockTransport(recorder))
    return MetadataClient(http, SecretStr(key))


def test_openalex_lookup_with_key() -> None:
    recorder = Recorder({"api.openalex.org": json_response(OPENALEX_WORK)})
    meta = make(recorder, key="oa-test-key").lookup(DOI.upper())
    assert meta is not None and meta.openalex_id == "W3137281547"
    request = recorder.requests[0]
    assert request.url.path == f"/works/doi:{DOI}"
    assert request.url.params["api_key"] == "oa-test-key"


def test_no_key_no_parameter() -> None:
    recorder = Recorder({"api.openalex.org": json_response(OPENALEX_WORK)})
    make(recorder).lookup(DOI)
    assert "api_key" not in recorder.requests[0].url.params


@pytest.mark.parametrize(
    "openalex",
    [httpx.Response(404), httpx.Response(429), httpx.Response(200, content=b"not json")],
)
def test_falls_back_to_crossref(openalex: httpx.Response) -> None:
    recorder = Recorder(
        {
            "api.openalex.org": openalex,
            "api.crossref.org": json_response({"message": CROSSREF_MESSAGE}),
        }
    )
    meta = make(recorder).lookup(DOI)
    assert meta is not None and meta.publisher == "HAL"
    assert [r.url.host for r in recorder.requests] == ["api.openalex.org", "api.crossref.org"]


def test_both_fail_gives_none_and_is_not_cached() -> None:
    recorder = Recorder({})
    client = make(recorder)
    assert client.lookup(DOI) is None
    assert client.lookup(DOI) is None
    assert len(recorder.requests) == 4  # retried: a failure may be temporary


def test_network_error_gives_none() -> None:
    def broken(request: httpx.Request) -> httpx.Response:
        raise httpx.ConnectError("down", request=request)

    client = MetadataClient(httpx.Client(transport=httpx.MockTransport(broken)))
    assert client.lookup(DOI) is None


def test_results_are_cached_for_7_days() -> None:
    now = [0.0]
    recorder = Recorder({"api.openalex.org": json_response(OPENALEX_WORK)})
    client = MetadataClient(
        httpx.Client(transport=httpx.MockTransport(recorder)), clock=lambda: now[0]
    )
    client.lookup(DOI)
    now[0] = 6 * 24 * 3600
    client.lookup(DOI.upper())
    assert len(recorder.requests) == 1
    now[0] = 8 * 24 * 3600
    client.lookup(DOI)
    assert len(recorder.requests) == 2


@pytest.mark.parametrize("doi", ["", "not-a-doi", "10.12/short", "10.1234/" + "x" * 300])
def test_invalid_dois_make_no_request(doi: str) -> None:
    recorder = Recorder({})
    assert make(recorder).lookup(doi) is None
    assert recorder.requests == []
