"""Pasted text, links, discovered papers and the Cloudinary upload (brief B4).

The network is a mock: requests are routed by Host header + path, because the SSRF
guard connects to the checked IP address and keeps the name in the Host header.
"""

from __future__ import annotations

import json
from collections.abc import Callable
from pathlib import Path
from typing import Any

import httpx
import pytest

from app.pipeline.intake.document import TextDocument
from app.pipeline.intake.text import MAX_TEXT_CHARS, TextUnreadable, parse_text
from app.pipeline.intake.url import (
    PageFound,
    PdfFound,
    Unusable,
    arxiv_id,
    doi_in_link,
    intake_discovered,
    intake_url,
)
from app.pipeline.metadata import MetadataClient, open_access_pdf, openalex_doi
from app.pipeline.upload import UploadError, UploadParams, upload
from app.schemas.extract import SourceMetadata

from .fakes import PDFS, public_dns

WEB = Path(__file__).parent / "fixtures" / "web"
PDF = (PDFS / "01-en-survey-social-media-sme-performance.pdf").read_bytes()
ARTICLE = (WEB / "article.html").read_text(encoding="utf-8")
ABSTRACT = "Small firms in Ghana adopt AI tools slowly because of cost and skills"
ABSTRACT_WORDS = ABSTRACT.split(" ")
WORK: dict[str, Any] = {
    "id": "https://openalex.org/W4391234567",
    "doi": "https://doi.org/10.1234/ABCD.5678",
    "title": "AI adoption among SMEs in Ghana",
    "publication_year": 2024,
    "type": "article",
    "authorships": [{"author": {"display_name": "Ama Mensah"}}],
    "primary_location": {"is_oa": False, "pdf_url": None, "source": {"display_name": "J. Tests"}},
    "best_oa_location": {"is_oa": True, "pdf_url": "https://repo.example.org/paper.pdf"},
    "abstract_inverted_index": {w: [i] for i, w in enumerate(ABSTRACT_WORDS)},
}

Route = Callable[[httpx.Request], httpx.Response]


def pdf(_: httpx.Request) -> httpx.Response:
    return httpx.Response(200, content=PDF, headers={"content-type": "application/pdf"})


def html(body: str, status: int = 200) -> Route:
    def route(_: httpx.Request) -> httpx.Response:
        return httpx.Response(status, content=body.encode(), headers={"content-type": "text/html"})

    return route


def as_json(data: Any) -> Route:
    def route(_: httpx.Request) -> httpx.Response:
        return httpx.Response(200, content=json.dumps(data).encode())

    return route


def redirect(location: str) -> Route:
    def route(_: httpx.Request) -> httpx.Response:
        return httpx.Response(302, headers={"location": location})

    return route


class Web:
    """Routes ``host/path`` to a response; anything else is a 404. Records what was asked."""

    def __init__(self, routes: dict[str, Route]) -> None:
        self.routes = routes
        self.asked: list[str] = []

    def __call__(self, request: httpx.Request) -> httpx.Response:
        key = f"{request.headers['host']}{request.url.path}"
        self.asked.append(key)
        route = self.routes.get(key)
        return route(request) if route else httpx.Response(404)

    def client(self) -> httpx.Client:
        return httpx.Client(transport=httpx.MockTransport(self))


def resolve_url(web: Web, link: str) -> PdfFound | PageFound | Unusable:
    client = web.client()
    return intake_url(client, MetadataClient(client), link, public_dns)


# ---------------------------------------------------------------- pasted text


def test_text_paragraphs_headings_and_lists() -> None:
    text = (
        "Small firms were surveyed in three regions of Ghana\nduring 2023.\n\n"
        "Methods\n\n"
        "We sent a question-\nnaire to 312 owners.\n\n"
        "- cost\n- skills\n- trust\n\n"
        "Results\n\n"
        "Cost was the main barrier."
    )
    doc = parse_text("  My   notes ", text, SourceMetadata())
    assert [(s.kind, s.heading) for s in doc.sections if s.paragraphs] == [
        ("body", ""),
        ("methods", "Methods"),
        ("results", "Results"),
    ]
    assert doc.sections[0].paragraphs == [
        "Small firms were surveyed in three regions of Ghana during 2023."
    ]
    assert doc.sections[1].paragraphs == [
        "We sent a questionnaire to 312 owners.",
        "- cost\n- skills\n- trust",
    ]
    assert doc.metadata.title == "My notes"
    assert all(s.page_start == 1 for s in doc.section_list())


def test_text_language_is_detected() -> None:
    text = "Les petites entreprises adoptent lentement les outils numériques à cause du coût. " * 5
    assert parse_text("Notes", text, SourceMetadata()).metadata.language == "fr"


def test_a_heading_like_sentence_stays_text() -> None:
    doc = parse_text("t", "Methods were not described in this report.", SourceMetadata())
    assert doc.sections[0].paragraphs == ["Methods were not described in this report."]


@pytest.mark.parametrize(
    ("text", "code"),
    [
        ("", "empty_text"),
        (" \n\n \t ", "empty_text"),
        ("Methods\n\nResults", "empty_text"),
        ("word " * (MAX_TEXT_CHARS // 4), "text_too_long"),
    ],
)
def test_unreadable_text(text: str, code: str) -> None:
    with pytest.raises(TextUnreadable) as info:
        parse_text("t", text, SourceMetadata())
    assert info.value.code == code


def test_typed_metadata_is_kept() -> None:
    typed = SourceMetadata(venue="Typed venue", year=2020)
    doc = parse_text("Title", "Some pasted notes about small firms.", typed)
    assert (doc.metadata.venue, doc.metadata.year, doc.metadata.title) == (
        "Typed venue",
        2020,
        "Title",
    )


# ---------------------------------------------------------------- link parsing


@pytest.mark.parametrize(
    ("link", "doi"),
    [
        ("https://doi.org/10.1234/ABCD.5678", "10.1234/abcd.5678"),
        ("http://dx.doi.org/10.1234/x%2Fy", "10.1234/x/y"),
        ("doi:10.1234/abc", "10.1234/abc"),
        ("10.1234/abc.", "10.1234/abc"),
        ("https://example.org/10.1234/abc", None),
        ("https://example.org/page", None),
    ],
)
def test_doi_in_link(link: str, doi: str | None) -> None:
    assert doi_in_link(link) == doi


@pytest.mark.parametrize(
    ("link", "paper"),
    [
        ("https://arxiv.org/abs/2401.01234", "2401.01234"),
        ("https://arxiv.org/abs/2401.01234v3", "2401.01234"),
        ("https://arxiv.org/pdf/2401.01234v2.pdf", "2401.01234"),
        ("https://www.arxiv.org/pdf/2401.12345", "2401.12345"),
        ("https://arxiv.org/list/cs.AI/recent", None),
    ],
)
def test_arxiv_id(link: str, paper: str | None) -> None:
    assert arxiv_id(link) == paper


def test_openalex_doi_and_open_access_pdf() -> None:
    assert openalex_doi(WORK) == "10.1234/abcd.5678"
    assert openalex_doi({"doi": None}) is None
    assert open_access_pdf(WORK) == "https://repo.example.org/paper.pdf"
    closed = {**WORK, "best_oa_location": None}
    assert open_access_pdf(closed) is None
    from_list = {**closed, "locations": [{"is_oa": True, "pdf_url": "https://b.example/p.pdf"}]}
    assert open_access_pdf(from_list) == "https://b.example/p.pdf"


# ---------------------------------------------------------------- links


def test_doi_link_resolves_to_the_open_access_pdf() -> None:
    web = Web(
        {
            "api.openalex.org/works/doi:10.1234/abcd.5678": as_json(WORK),
            "repo.example.org/paper.pdf": pdf,
        }
    )
    found = resolve_url(web, "https://doi.org/10.1234/ABCD.5678")
    assert isinstance(found, PdfFound)
    assert found.data == PDF
    assert found.url == "https://repo.example.org/paper.pdf"
    assert found.metadata is not None
    assert found.metadata.title == "AI adoption among SMEs in Ghana"
    assert found.metadata.doi == "10.1234/abcd.5678"
    assert found.metadata.openalex_id == "W4391234567"
    assert "doi.org/10.1234/abcd.5678" not in web.asked  # no need to visit the landing page


def test_doi_without_open_access_follows_the_landing_page_to_its_pdf() -> None:
    landing = (
        '<html><head><meta name="citation_pdf_url" content="/paper/5.full.pdf"></head>'
        "<body><p>Abstract only.</p></body></html>"
    )
    web = Web(
        {
            "api.openalex.org/works/doi:10.1234/abcd.5678": as_json(
                {**WORK, "best_oa_location": None}
            ),
            "doi.org/10.1234/abcd.5678": redirect("https://journal.example.org/paper/5"),
            "journal.example.org/paper/5": html(landing),
            "journal.example.org/paper/5.full.pdf": pdf,
        }
    )
    found = resolve_url(web, "doi:10.1234/abcd.5678")
    assert isinstance(found, PdfFound)
    assert found.url == "https://journal.example.org/paper/5.full.pdf"
    assert found.metadata is not None and found.metadata.title == "AI adoption among SMEs in Ghana"


def test_arxiv_link_gets_the_arxiv_pdf() -> None:
    web = Web({"arxiv.org/pdf/2401.01234": pdf})
    found = resolve_url(web, "https://arxiv.org/abs/2401.01234v2")
    assert isinstance(found, PdfFound)
    assert found.url == "https://arxiv.org/pdf/2401.01234"
    assert "api.openalex.org/works/doi:10.48550/arxiv.2401.01234" in web.asked


def test_direct_pdf_link() -> None:
    web = Web({"files.example.org/report.pdf": pdf})
    found = resolve_url(web, "https://files.example.org/report.pdf")
    assert isinstance(found, PdfFound)
    assert found.metadata is None


def test_web_page_link() -> None:
    web = Web({"news.example.org/story": html(ARTICLE)})
    found = resolve_url(web, "https://news.example.org/story")
    assert isinstance(found, PageFound)
    assert found.page.metadata.url == "https://news.example.org/story"
    assert found.page.metadata.title == "Why Ghanaian SMEs are slow to adopt AI tools"
    assert "41% of owners chose cost" in found.page.text


def test_journal_page_doi_enriches_a_page_without_a_pdf() -> None:
    page = ARTICLE.replace(
        "<head>", '<head><meta name="citation_doi" content="10.1234/abcd.5678">', 1
    )
    web = Web(
        {
            "journal.example.org/a": html(page),
            "api.openalex.org/works/doi:10.1234/abcd.5678": as_json(WORK),
        }
    )
    found = resolve_url(web, "https://journal.example.org/a")
    assert isinstance(found, PageFound)
    assert found.page.metadata.doi == "10.1234/abcd.5678"
    assert found.page.metadata.title == "AI adoption among SMEs in Ghana"
    assert found.page.metadata.url == "https://journal.example.org/a"


@pytest.mark.parametrize(
    ("status", "code"),
    [
        (401, "login_required"),
        (403, "blocked"),
        (429, "blocked"),
        (404, "fetch_failed"),
        (500, "fetch_failed"),
    ],
)
def test_http_errors(status: int, code: str) -> None:
    web = Web({"example.org/x": html("<p>no</p>", status)})
    found = resolve_url(web, "https://example.org/x")
    assert isinstance(found, Unusable)
    assert found.code == code
    assert found.metadata.url == "https://example.org/x"


@pytest.mark.parametrize("name", ["paywall.html", "js-only.html"])
def test_short_pages_are_unusable_with_a_reason(name: str) -> None:
    web = Web({"example.org/p": html((WEB / name).read_text(encoding="utf-8"))})
    found = resolve_url(web, "https://example.org/p")
    assert isinstance(found, Unusable)
    assert found.code == {"paywall.html": "login_required", "js-only.html": "js_required"}[name]
    assert found.metadata.title


@pytest.mark.parametrize(
    "link",
    ["http://127.0.0.1/admin", "http://169.254.169.254/latest/meta-data/", "file:///etc/passwd"],
)
def test_unsafe_links_are_refused_without_a_request(link: str) -> None:
    web = Web({})
    found = resolve_url(web, link)
    assert isinstance(found, Unusable)
    assert found.code == "unsafe_url"
    assert web.asked == []


def test_redirect_to_a_private_address_is_refused() -> None:
    web = Web({"example.org/go": redirect("http://10.0.0.5/")})
    found = resolve_url(web, "https://example.org/go")
    assert isinstance(found, Unusable) and found.code == "unsafe_url"


# ---------------------------------------------------------------- discovered


def test_discovered_with_a_pdf() -> None:
    web = Web({"repo.example.org/paper.pdf": pdf})
    found = intake_discovered(web.client(), WORK, "https://repo.example.org/paper.pdf", public_dns)
    assert isinstance(found, PdfFound)
    assert found.metadata is not None and found.metadata.doi == "10.1234/abcd.5678"


@pytest.mark.parametrize(
    "pdf_url", [None, "https://repo.example.org/gone.pdf", "http://10.0.0.1/p.pdf"]
)
def test_discovered_falls_back_to_the_abstract(pdf_url: str | None) -> None:
    web = Web({})
    found = intake_discovered(web.client(), WORK, pdf_url, public_dns)
    assert isinstance(found, TextDocument)
    assert [s.kind for s in found.section_list()] == ["abstract"]
    assert found.text.startswith("Abstract\n\nSmall firms in Ghana")
    assert found.metadata.doi == "10.1234/abcd.5678"
    assert found.metadata.title == "AI adoption among SMEs in Ghana"


def test_discovered_without_an_abstract_has_no_sections() -> None:
    work = {**WORK, "abstract_inverted_index": None}
    found = intake_discovered(Web({}).client(), work, None, public_dns)
    assert isinstance(found, TextDocument)
    assert found.section_list() == []


# ---------------------------------------------------------------- upload

PARAMS = UploadParams(
    url="https://api.cloudinary.com/v1_1/skimr-test/raw/upload",
    fields={
        "api_key": "k",
        "timestamp": "1",
        "signature": "s",
        "public_id": "dev/sources/u/s/file",
    },
)


def test_upload_sends_signed_fields_and_returns_public_id() -> None:
    seen: list[httpx.Request] = []

    def handler(request: httpx.Request) -> httpx.Response:
        seen.append(request)
        return httpx.Response(200, json={"public_id": "dev/sources/u/s/file"})

    client = httpx.Client(transport=httpx.MockTransport(handler))
    assert upload(client, PARAMS, b"hello", "snapshot.txt", "text/plain") == "dev/sources/u/s/file"
    body = seen[0].read()
    assert seen[0].method == "POST"
    for name in ("api_key", "timestamp", "signature", "public_id", "file"):
        assert f'name="{name}"'.encode() in body
    assert b"Content-Type: text/plain" in body


@pytest.mark.parametrize(
    "url",
    [
        "http://api.cloudinary.com/x",
        "https://evil.example/upload",
        "https://api.cloudinary.com.evil/x",
    ],
)
def test_upload_only_goes_to_cloudinary(url: str) -> None:
    def handler(request: httpx.Request) -> httpx.Response:
        raise AssertionError("no request expected")

    client = httpx.Client(transport=httpx.MockTransport(handler))
    with pytest.raises(UploadError):
        upload(client, UploadParams(url=url, fields={}), b"x", "f", "text/plain")


@pytest.mark.parametrize(
    "response",
    [
        httpx.Response(401, json={"error": {"message": "bad signature"}}),
        httpx.Response(200, content=b"not json"),
        httpx.Response(200, json={"secure_url": "x"}),
    ],
)
def test_upload_failures(response: httpx.Response) -> None:
    client = httpx.Client(transport=httpx.MockTransport(lambda _: response))
    with pytest.raises(UploadError) as info:
        upload(client, PARAMS, b"x", "f", "text/plain")
    assert info.value.code == "upload_failed"


def test_upload_params_reject_unknown_fields() -> None:
    with pytest.raises(ValueError):
        UploadParams.model_validate({"url": PARAMS.url, "fields": {}, "secret": "x"})
