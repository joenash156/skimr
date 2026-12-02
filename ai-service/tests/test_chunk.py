from __future__ import annotations

from itertools import pairwise
from pathlib import Path

import pytest

from app.pipeline.chunk import (
    MAX_CHUNKS,
    OVERLAP_CHARS,
    TARGET_CHARS,
    SectionText,
    chunk_sections,
)
from app.pipeline.extract import section_texts
from app.pipeline.intake.pdf import read_pdf

from .pdf_factory import LOREM, FakePage, make_pdf

PDFS = Path(__file__).parent / "fixtures" / "pdfs"
SENTENCE = "Small firms in Ghana adopted mobile money faster than banks expected. "


def section(kind: str, *pieces: tuple[int, str]) -> SectionText:
    return SectionText(kind=kind, pieces=list(pieces))  # type: ignore[arg-type]


def test_short_section_is_one_chunk() -> None:
    chunks = chunk_sections([section("abstract", (1, "  A short   abstract. "))])
    assert [(c.ordinal, c.section_kind, c.page, c.text) for c in chunks] == [
        (0, "abstract", 1, "A short abstract.")
    ]


def test_long_section_is_split_near_target_with_overlap() -> None:
    text = SENTENCE * 100  # about 7,000 characters
    chunks = chunk_sections([section("results", (3, text))])
    assert len(chunks) >= 4
    assert all(len(c.text) <= TARGET_CHARS for c in chunks)
    assert all(len(c.text) >= 1200 for c in chunks[:-1])
    for first, second in pairwise(chunks):
        assert first.text.endswith(".")  # ends at a sentence
        tail = first.text[-OVERLAP_CHARS // 2 :]
        assert tail in second.text  # the next chunk repeats the end of this one
    assert chunks[-1].text.endswith("expected.")


def test_overlap_is_about_15_percent() -> None:
    chunks = chunk_sections([section("results", (1, SENTENCE * 100))])
    total = sum(len(c.text) for c in chunks)
    original = len((SENTENCE * 100).strip())
    assert 0.08 < (total - original) / original < 0.20


def test_next_chunk_starts_at_a_sentence() -> None:
    chunks = chunk_sections([section("results", (1, SENTENCE * 100))])
    assert all(c.text.startswith("Small firms") for c in chunks)


def test_never_cuts_inside_a_word() -> None:
    words = " ".join(f"w{i:05d}" for i in range(1500))  # no sentence ends at all
    for chunk in chunk_sections([section("body", (1, words))]):
        assert all(len(token) == 6 and token.startswith("w") for token in chunk.text.split())


def test_prefers_paragraph_breaks() -> None:
    para = "x" * 1300 + "."
    chunks = chunk_sections([section("body", (1, para), (1, "y" * 300 + "."), (1, "z" * 900))])
    assert chunks[0].text.endswith("y" * 300 + ".")


def test_chunks_never_cross_sections() -> None:
    chunks = chunk_sections(
        [section("methods", (4, SENTENCE * 3)), section("results", (5, SENTENCE * 3))]
    )
    assert [(c.section_kind, c.page) for c in chunks] == [("methods", 4), ("results", 5)]
    assert [c.ordinal for c in chunks] == [0, 1]


def test_page_is_where_the_chunk_starts() -> None:
    chunks = chunk_sections(
        [section("results", (2, SENTENCE * 20), (3, SENTENCE * 20), (4, SENTENCE * 20))]
    )
    # 1,400 characters a page: the overlap makes the second and third chunks start one
    # page before the paragraph break they end at.
    assert [c.page for c in chunks] == [2, 2, 3]


def test_empty_sections_and_pieces_are_skipped() -> None:
    chunks = chunk_sections([section("abstract"), section("body", (1, "   "), (2, "Text."))])
    assert [(c.ordinal, c.page, c.text) for c in chunks] == [(0, 2, "Text.")]


def test_number_of_chunks_is_capped() -> None:
    sections = [section("body", (1, SENTENCE * 30))] * (MAX_CHUNKS + 10)
    assert len(chunk_sections(sections)) == MAX_CHUNKS


def test_pdf_section_texts_follow_the_headings() -> None:
    pages = [
        FakePage(heading="1. Introduction", body=[LOREM] * 2),
        FakePage(heading="2. Methods", body=[f"We surveyed 312 firms. {LOREM}"]),
        FakePage(heading="References", body=["Smith, J. (2020). A study. Journal, 1, 1-2."]),
    ]
    sections = section_texts(read_pdf(make_pdf(pages)))
    assert [s.kind for s in sections] == ["introduction", "methods", "references"]
    methods = sections[1]
    assert methods.pieces[0][0] == 2
    assert "We surveyed 312 firms." in methods.pieces[0][1]
    assert all("2. Methods" not in text for _, text in methods.pieces)  # heading left out


def test_text_before_the_first_heading_is_other() -> None:
    pages = [FakePage(body=["Title page and authors."]), FakePage(heading="Results", body=[LOREM])]
    kinds = [s.kind for s in section_texts(read_pdf(make_pdf(pages)))]
    assert kinds == ["other", "results"]


def test_document_without_headings_is_one_body_section() -> None:
    sections = section_texts(read_pdf(make_pdf([FakePage(body=[LOREM])] * 2)))
    assert [s.kind for s in sections] == ["body"]
    assert [page for page, _ in sections[0].pieces] == [1, 2]


@pytest.mark.parametrize("name", sorted(p.name for p in PDFS.glob("0*.pdf")))
def test_fixture_pdfs_chunk_cleanly(name: str) -> None:
    doc = read_pdf((PDFS / name).read_bytes())
    chunks = chunk_sections(s for s in section_texts(doc) if s.kind != "references")
    assert len(chunks) >= 10
    assert all(0 < len(c.text) <= TARGET_CHARS for c in chunks)
    assert all(1 <= c.page <= doc.page_count for c in chunks)
    assert [c.ordinal for c in chunks] == list(range(len(chunks)))
    assert not any(c.section_kind == "references" for c in chunks)
