"""Web page parsing against the 5 saved pages (brief B4 acceptance: ready or unreadable)."""

from __future__ import annotations

import json
from pathlib import Path
from typing import Any

import pytest

from app.pipeline.intake.web import (
    MIN_TEXT_CHARS,
    parse_page,
    scholarly_links,
    unreadable_reason,
)

WEB = Path(__file__).parent / "fixtures" / "web"
EXPECTED: dict[str, dict[str, Any]] = json.loads(
    (WEB / "expected.json").read_text(encoding="utf-8")
)["files"]


def html_of(name: str) -> str:
    return (WEB / name).read_text(encoding="utf-8")


@pytest.mark.parametrize("name", sorted(EXPECTED))
def test_saved_page_is_ready_or_unreadable_as_expected(name: str) -> None:
    spec = EXPECTED[name]
    html = html_of(name)
    page = parse_page(html, f"https://example.org/{name}")
    if spec["status"] == "ready":
        assert page.body_chars >= max(spec["min_chars"], MIN_TEXT_CHARS)
        for phrase in spec["must_contain"]:
            assert phrase in page.text, phrase
        for phrase in spec["must_not_contain"]:
            assert phrase not in page.text, phrase
    else:
        assert page.body_chars <= spec["max_chars"]
        assert unreadable_reason(html, page.text, 200) == spec["error_code"]


@pytest.mark.parametrize("name", sorted(EXPECTED))
def test_saved_page_metadata(name: str) -> None:
    page = parse_page(html_of(name), f"https://example.org/{name}")
    found = page.metadata.model_dump(mode="json")
    for field, value in EXPECTED[name]["metadata"].items():
        assert found[field] == value, field
    assert found["url"] == f"https://example.org/{name}"


def test_report_headings_become_sections_with_kinds() -> None:
    page = parse_page(html_of("report.html"), "https://example.org/report")
    headings = [s.heading for s in page.section_list()]
    for heading in EXPECTED["report.html"]["sections"]:
        assert heading in headings
    kinds = {s.heading: s.kind for s in page.section_list()}
    assert kinds["Methodology"] == "methods"
    assert all(s.page_start == 1 and s.page_end == 1 for s in page.section_list())


def test_page_without_headings_is_one_body_section() -> None:
    page = parse_page(html_of("blog.html"), "https://example.org/blog")
    assert {s.kind for s in page.section_list()} <= {"body", "conclusion", "results"}
    assert page.section_texts()[0].kind == "body"


def test_lists_and_tables_keep_their_rows() -> None:
    rows = "".join(f"<tr><td>Region {i}</td><td>{i * 7}%</td></tr>" for i in range(1, 4))
    html = (
        "<html lang='en'><head><title>Survey tables</title></head><body><article>"
        "<h1>Survey tables</h1>"
        + "<p>"
        + "Firms reported their adoption of digital tools across the regions surveyed. " * 6
        + "</p><ul><li>First point about cost</li><li>Second point about skills</li></ul>"
        + f"<table>{rows}</table></article></body></html>"
    )
    text = parse_page(html, "https://example.org/t").text
    assert "- First point about cost" in text
    assert "Region 2 | 14%" in text


def test_scholarly_links_from_highwire_tags() -> None:
    html = (
        "<html><head>"
        '<meta name="citation_doi" content="doi:10.1234/ABC.5">'
        '<meta name="citation_pdf_url" content="/content/paper.pdf">'
        "</head><body></body></html>"
    )
    doi, pdf = scholarly_links(html, "https://journal.example.org/article/5")
    assert doi == "10.1234/abc.5"
    assert pdf == "https://journal.example.org/content/paper.pdf"


def test_scholarly_links_none_on_ordinary_pages() -> None:
    assert scholarly_links(html_of("blog.html"), "https://example.org/b") == (None, None)


@pytest.mark.parametrize(
    ("html", "status", "code"),
    [
        ("<html><body><p>Hello</p></body></html>", 401, "login_required"),
        ("<html><body><p>Hello</p></body></html>", 403, "blocked"),
        ("<html><body><h1>Checking your browser</h1></body></html>", 200, "blocked"),
        ('<html><body><form><input type="password"></form></body></html>', 200, "login_required"),
        (
            "<html><body><p>Please enable JavaScript to continue.</p></body></html>",
            200,
            "js_required",
        ),
        ("<html><body><p>A short note.</p></body></html>", 200, "too_short"),
    ],
)
def test_unreadable_reasons(html: str, status: int, code: str) -> None:
    assert unreadable_reason(html, "", status) == code
