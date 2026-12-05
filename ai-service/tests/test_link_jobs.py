"""extract_source for ``url``, ``text`` and ``discovered`` (brief B4 acceptance).

A DOI link, a direct PDF link and a web page all become ready sources; a discovered
paper with a PDF is ready, and one without is abstract_only. The network is a mock.
"""

from __future__ import annotations

from typing import Any

import httpx
import pytest

from app.jobs.handlers.extract_source import make_extract_source
from app.jobs.runner import JobContext, JobFailure
from app.jobs.store import JobStore
from app.schemas.sources import ExtractSourceResult

from .fakes import fake_services
from .test_link_intake import ARTICLE, PDF, WEB, WORK, Web, as_json, html, pdf

UPLOAD_URL = "https://api.cloudinary.com/v1_1/skimr-test/raw/upload"
UPLOAD_PARAMS = {
    "url": UPLOAD_URL,
    "fields": {"api_key": "k", "timestamp": "1", "signature": "s", "public_id": "dev/src/file"},
}


class Cloudinary:
    def __init__(self, status: int = 200) -> None:
        self.bodies: list[bytes] = []
        self.status = status

    def __call__(self, request: httpx.Request) -> httpx.Response:
        self.bodies.append(request.read())
        return httpx.Response(self.status, json={"public_id": "dev/src/file"})


def run(web: Web, input_: dict[str, Any]) -> tuple[ExtractSourceResult, list[int]]:
    store = JobStore()
    job_id = store.create("extract_source", {})
    store.start(job_id)
    progress: list[int] = []
    real = store.set_progress

    def record(jid: str, percent: int) -> None:
        progress.append(percent)
        real(jid, percent)

    store.set_progress = record  # type: ignore[method-assign]
    handler = make_extract_source(fake_services(http_handler=web))
    payload = {"source_uuid": "s1", "language": "en", "input": input_}
    result = handler(payload, JobContext(job_id, store))
    return ExtractSourceResult.model_validate(result), progress


def link(url: str) -> dict[str, Any]:
    return {"kind": "url", "url": url, "upload_params": UPLOAD_PARAMS}


def with_cloudinary(routes: dict[str, Any], cloudinary: Cloudinary) -> Web:
    return Web({**routes, "api.cloudinary.com/v1_1/skimr-test/raw/upload": cloudinary})


def test_doi_link_becomes_a_ready_pdf_source() -> None:
    cloudinary = Cloudinary()
    web = with_cloudinary(
        {
            "api.openalex.org/works/doi:10.1234/abcd.5678": as_json(WORK),
            "repo.example.org/paper.pdf": pdf,
        },
        cloudinary,
    )
    result, progress = run(web, link("https://doi.org/10.1234/abcd.5678"))
    assert result.status == "ready"
    assert result.resolved_kind == "pdf"
    assert result.uploaded_public_id == "dev/src/file"
    assert result.snapshot_public_id is None
    assert result.metadata.title == "AI adoption among SMEs in Ghana"
    assert result.metadata.doi == "10.1234/abcd.5678"
    assert result.metadata.url == "https://doi.org/10.1234/abcd.5678"
    assert result.chunks and result.sections
    assert len(cloudinary.bodies) == 1
    assert PDF[:200] in cloudinary.bodies[0]
    assert b"Content-Type: application/pdf" in cloudinary.bodies[0]
    assert progress == [10, 30, 60, 90]


def test_direct_pdf_link_becomes_a_ready_source() -> None:
    cloudinary = Cloudinary()
    web = with_cloudinary({"files.example.org/report.pdf": pdf}, cloudinary)
    result, _ = run(web, link("https://files.example.org/report.pdf"))
    assert (result.status, result.resolved_kind) == ("ready", "pdf")
    assert result.uploaded_public_id == "dev/src/file"
    assert result.metadata.url == "https://files.example.org/report.pdf"


def test_web_page_becomes_a_ready_source_with_a_text_snapshot() -> None:
    cloudinary = Cloudinary()
    web = with_cloudinary({"news.example.org/story": html(ARTICLE)}, cloudinary)
    result, progress = run(web, link("https://news.example.org/story"))
    assert result.status == "ready"
    assert result.resolved_kind == "web_page"
    assert result.snapshot_public_id == "dev/src/file"
    assert result.uploaded_public_id is None
    assert result.metadata.work_type == "web_page"
    assert result.metadata.site_name == "Coastline Business Journal"
    assert result.references == []
    assert all(c.page == 1 for c in result.chunks)
    assert "41% of owners chose cost" in " ".join(c.text for c in result.chunks)
    snapshot = cloudinary.bodies[0]
    assert b"Content-Type: text/plain" in snapshot
    assert b"41% of owners chose cost" in snapshot
    assert b"<html" not in snapshot and b"Accept all cookies" not in snapshot
    assert progress == [10, 30, 60, 90]


def test_methods_are_extracted_from_a_report_page() -> None:
    # No LLM provider here: the methods step is tried (the page has a Methodology
    # section) and reported failed, which proves the page's methods chunk reached it.
    report = (WEB / "report.html").read_text(encoding="utf-8")
    web = with_cloudinary({"lab.example.org/r": html(report)}, Cloudinary())
    result, _ = run(web, link("https://lab.example.org/r"))
    assert result.status == "ready"
    assert "methods" in {c.section_kind for c in result.chunks}
    assert result.methods_status == "failed"


def test_paywalled_page_is_unreadable_and_nothing_is_uploaded() -> None:
    cloudinary = Cloudinary()
    paywall = (WEB / "paywall.html").read_text(encoding="utf-8")
    web = with_cloudinary({"example.org/p": html(paywall)}, cloudinary)
    result, _ = run(web, link("https://example.org/p"))
    assert (result.status, result.error_code) == ("unreadable", "login_required")
    assert result.resolved_kind == "web_page"
    assert result.chunks == [] and result.sections == []
    assert result.metadata.title == "The hidden cost of digital tools for informal traders"
    assert cloudinary.bodies == []


def test_unsafe_link_is_unreadable() -> None:
    web = Web({})
    result, _ = run(web, link("http://169.254.169.254/latest/meta-data/"))
    assert (result.status, result.error_code) == ("unreadable", "unsafe_url")
    assert web.asked == []


def test_failed_upload_fails_the_job() -> None:
    web = with_cloudinary({"news.example.org/story": html(ARTICLE)}, Cloudinary(status=401))
    with pytest.raises(JobFailure) as info:
        run(web, link("https://news.example.org/story"))
    assert info.value.code == "upload_failed"


# ---------------------------------------------------------------- text

TEXT = (
    "Owners of small firms in Accra described why they had not adopted AI tools. "
    "Most named the monthly cost, and several said nobody on their staff could set the "
    "tools up. A few mentioned that customers preferred talking to a person.\n\n"
    "Methods\n\n"
    "We interviewed 24 owners in 2023 using a semi-structured guide."
)


def test_pasted_text_becomes_a_ready_source() -> None:
    result, progress = run(Web({}), {"kind": "text", "title": "Interview notes", "text": TEXT})
    assert (result.status, result.resolved_kind) == ("ready", "text")
    assert result.metadata.title == "Interview notes"
    assert result.metadata.language == "en"
    assert [s.kind for s in result.sections] == ["body", "methods"]
    assert result.uploaded_public_id is None and result.snapshot_public_id is None
    assert progress == [10, 30, 60, 90]


def test_typed_citation_wins_over_openalex() -> None:
    web = Web({"api.openalex.org/works/doi:10.1234/abcd.5678": as_json(WORK)})
    citation = {
        "authors": [{"given": "Kofi", "family": "Owusu"}],
        "venue": "My typed venue",
        "doi": "10.1234/abcd.5678",
    }
    result, _ = run(web, {"kind": "text", "title": "Notes", "text": TEXT, "citation": citation})
    meta = result.metadata
    assert meta.venue == "My typed venue"
    assert [a.family for a in meta.authors] == ["Owusu"]
    assert meta.year == 2024  # not typed: from OpenAlex
    assert meta.title == "Notes"
    assert meta.doi == "10.1234/abcd.5678"


@pytest.mark.parametrize(
    ("text", "code"), [("   ", "empty_text"), ("x " * 30_000, "text_too_long")]
)
def test_unreadable_pasted_text(text: str, code: str) -> None:
    result, _ = run(Web({}), {"kind": "text", "title": "Notes", "text": text})
    assert (result.status, result.error_code, result.resolved_kind) == ("unreadable", code, "text")
    assert result.metadata.title == "Notes"


# ---------------------------------------------------------------- discovered


def discovered(pdf_url: str | None) -> dict[str, Any]:
    return {"kind": "discovered", "work": WORK, "pdf_url": pdf_url, "upload_params": UPLOAD_PARAMS}


def test_discovered_paper_with_a_pdf_is_ready() -> None:
    cloudinary = Cloudinary()
    web = with_cloudinary({"repo.example.org/paper.pdf": pdf}, cloudinary)
    result, _ = run(web, discovered("https://repo.example.org/paper.pdf"))
    assert (result.status, result.resolved_kind) == ("ready", "pdf")
    assert result.uploaded_public_id == "dev/src/file"
    assert result.metadata.openalex_id == "W4391234567"
    assert result.metadata.doi == "10.1234/abcd.5678"


def test_discovered_paper_without_a_pdf_is_abstract_only() -> None:
    result, progress = run(Web({}), discovered(None))
    assert (result.status, result.resolved_kind) == ("abstract_only", "abstract")
    assert [c.section_kind for c in result.chunks] == ["abstract"]
    assert result.chunks[0].text.startswith("Small firms in Ghana")
    assert result.methods_status == "not_found"
    assert result.prompt_version is None
    assert result.uploaded_public_id is None
    assert progress == [10, 30, 60, 90]


def test_discovered_paper_without_abstract_or_pdf_keeps_its_metadata() -> None:
    work = {**WORK, "abstract_inverted_index": None}
    payload = {**discovered(None), "work": work}
    result, _ = run(Web({}), payload)
    assert result.status == "abstract_only"
    assert result.chunks == []
    assert result.metadata.title == "AI adoption among SMEs in Ghana"
