"""OCR (brief B5): clean-up, Tesseract output, the fallback rules, image and scanned
sources. Tesseract is faked except in the ``needs_tesseract`` tests."""

from __future__ import annotations

import io
import json
from collections.abc import Callable
from typing import Any

import httpx
import pymupdf
import pytest
from PIL import Image

from app.jobs.handlers.extract_source import make_extract_source
from app.jobs.runner import JobContext, JobFailure
from app.jobs.store import JobStore
from app.llm.base import ProviderError
from app.llm.router import LLMRouter
from app.pipeline import ocr
from app.pipeline.intake import images as images_module
from app.pipeline.intake.images import (
    MAX_FALLBACK_PAGES,
    RENDER_MAX_SIDE,
    ocr_pages,
    scanned_pdf_pages,
)
from app.pipeline.ocr import (
    MIN_WIDTH,
    ImageUnreadable,
    OcrText,
    clean_up,
    open_image,
    page_text,
)
from app.schemas.sources import ExtractSourceResult

from .fakes import FakeProvider, fake_services
from .ocr_support import needs_tesseract
from .pdf_factory import FakePage, make_pdf

# ---------------------------------------------------------------- helpers


def jpeg(width: int = 800, height: int = 600, orientation: int | None = None) -> bytes:
    image = Image.new("RGB", (width, height), "white")
    buffer = io.BytesIO()
    exif = Image.Exif()
    if orientation:
        exif[0x0112] = orientation
    image.save(buffer, format="JPEG", exif=exif)
    return buffer.getvalue()


def data_for(lines: list[list[tuple[str, float]]]) -> dict[str, list[Any]]:
    """``image_to_data`` output: each inner list is one line of (word, confidence)."""
    out: dict[str, list[Any]] = {
        k: [] for k in ("text", "conf", "block_num", "par_num", "line_num")
    }
    for number, line in enumerate(lines, start=1):
        out["text"].append("")  # Tesseract's line-level row: no text, conf -1
        out["conf"].append(-1)
        out["block_num"].append(1)
        out["par_num"].append(1 if number < 3 else 2)
        out["line_num"].append(number)
        for word, conf in line:
            out["text"].append(word)
            out["conf"].append(conf)
            out["block_num"].append(1)
            out["par_num"].append(1 if number < 3 else 2)
            out["line_num"].append(number)
    return out


def fake_tesseract(confidences: list[float]) -> Callable[..., OcrText]:
    """Page n gets confidences[n-1] and a recognisable text."""
    calls = iter(range(len(confidences)))

    def read(image: Image.Image, language: str) -> OcrText:
        n = next(calls)
        text = f"Tesseract page {n + 1}. Small firms reported that cost was the main barrier."
        return OcrText(text, confidences[n], 12)

    return read


def blank_pages(count: int) -> list[tuple[int, Callable[[], Image.Image]]]:
    return [(n, lambda: Image.new("L", (1000, 1400), 255)) for n in range(1, count + 1)]


def gemini(*script: Any) -> tuple[LLMRouter, FakeProvider]:
    provider = FakeProvider("gemini", list(script), reads_images=True)
    return LLMRouter([provider]), provider


# ---------------------------------------------------------------- clean-up


def test_small_images_are_enlarged_and_greyscale() -> None:
    image = clean_up(open_image(jpeg(800, 600)))
    assert image.mode == "L"
    assert image.width == MIN_WIDTH


def test_huge_images_are_scaled_down() -> None:
    image = clean_up(open_image(jpeg(6000, 3000)))
    assert max(image.size) <= ocr.MAX_SIDE


def test_exif_rotation_is_applied() -> None:
    # Orientation 6: the camera was turned; the stored pixels are 800 wide, 600 high.
    image = open_image(jpeg(800, 600, orientation=6))
    assert image.size == (600, 800)


@pytest.mark.parametrize("data", [b"not an image", b"%PDF-1.7 nope", b""])
def test_non_images_are_unreadable(data: bytes) -> None:
    with pytest.raises(ImageUnreadable):
        open_image(data)


def test_page_text_lines_paragraphs_and_confidence() -> None:
    data = data_for(
        [
            [("Small", 90.0), ("firms", 80.0)],
            [("adopt", 70.0), ("slowly.", 60.0)],
            [("Second", 100.0), ("paragraph.", 100.0)],
        ]
    )
    found = page_text(data)
    assert found.text == "Small firms\nadopt slowly.\n\nSecond paragraph."
    assert found.confidence == pytest.approx(0.8333, abs=1e-4)
    assert found.words == 6


def test_page_without_words_has_zero_confidence() -> None:
    assert page_text({"text": ["", " "], "conf": [-1, -1]}) == OcrText("", 0.0, 0)


# ---------------------------------------------------------------- fallback rules


def test_good_pages_never_use_gemini(monkeypatch: pytest.MonkeyPatch) -> None:
    monkeypatch.setattr(images_module, "tesseract", fake_tesseract([0.92, 0.88]))
    router, provider = gemini(json.dumps({"text": "x"}))
    pages = ocr_pages(blank_pages(2), "en", router, fallback_pages=10)
    assert [p.engine for p in pages.pages] == ["tesseract", "tesseract"]
    assert provider.calls == [] and pages.usage == []
    assert pages.mean_confidence == pytest.approx(0.9)


def test_low_pages_are_read_by_gemini(monkeypatch: pytest.MonkeyPatch) -> None:
    monkeypatch.setattr(images_module, "tesseract", fake_tesseract([0.9, 0.45, 0.5]))
    router, provider = gemini(json.dumps({"text": "Gemini read this page clearly."}))
    progress: list[int] = []
    pages = ocr_pages(blank_pages(3), "fr", router, fallback_pages=10, progress=progress.append)
    assert [p.engine for p in pages.pages] == ["tesseract", "gemini", "gemini"]
    assert pages.pages[1].text == "Gemini read this page clearly."
    assert pages.pages[1].confidence == 0.45  # Tesseract's: how readable the image was
    assert len(pages.usage) == 2 and all(u.provider == "gemini" for u in pages.usage)
    assert all(img is not None and img.mime_type == "image/jpeg" for img in provider.images)
    assert "French" in provider.calls[0][1]
    assert progress == [1, 2, 3]


def test_fallback_is_capped_by_quota(monkeypatch: pytest.MonkeyPatch) -> None:
    monkeypatch.setattr(images_module, "tesseract", fake_tesseract([0.5] * 4))
    router, provider = gemini(json.dumps({"text": "Gemini text."}))
    pages = ocr_pages(blank_pages(4), "en", router, fallback_pages=1)
    assert [p.engine for p in pages.pages] == ["gemini", "tesseract", "tesseract", "tesseract"]
    assert len(provider.calls) == 1


def test_fallback_never_exceeds_ten_pages(monkeypatch: pytest.MonkeyPatch) -> None:
    monkeypatch.setattr(images_module, "tesseract", fake_tesseract([0.5] * 14))
    router, provider = gemini(json.dumps({"text": "Gemini text."}))
    ocr_pages(blank_pages(14), "en", router, fallback_pages=50)
    assert len(provider.calls) == MAX_FALLBACK_PAGES


def test_no_quota_means_no_gemini(monkeypatch: pytest.MonkeyPatch) -> None:
    monkeypatch.setattr(images_module, "tesseract", fake_tesseract([0.5, 0.5]))
    router, provider = gemini(json.dumps({"text": "x"}))
    pages = ocr_pages(blank_pages(2), "en", router, fallback_pages=0)
    assert provider.calls == [] and {p.engine for p in pages.pages} == {"tesseract"}


@pytest.mark.parametrize(
    "reply", [json.dumps({"text": "   "}), ProviderError("server_error", "down")]
)
def test_failed_or_empty_gemini_keeps_tesseract(
    monkeypatch: pytest.MonkeyPatch, reply: Any
) -> None:
    monkeypatch.setattr(images_module, "tesseract", fake_tesseract([0.5]))
    router, _ = gemini(reply)
    pages = ocr_pages(blank_pages(1), "en", router, fallback_pages=10)
    assert pages.pages[0].engine == "tesseract"
    assert pages.pages[0].text.startswith("Tesseract page 1")
    assert len(pages.usage) == 1  # the attempt is still a usage record


def test_groq_is_never_asked_to_read_an_image(monkeypatch: pytest.MonkeyPatch) -> None:
    monkeypatch.setattr(images_module, "tesseract", fake_tesseract([0.5]))
    groq = FakeProvider("groq", [json.dumps({"text": "x"})])
    pages = ocr_pages(blank_pages(1), "en", LLMRouter([groq]), fallback_pages=10)
    assert groq.calls == [] and pages.usage == [] and pages.pages[0].engine == "tesseract"


def test_every_page_under_30_percent_is_unreadable_without_spending_quota(
    monkeypatch: pytest.MonkeyPatch,
) -> None:
    monkeypatch.setattr(images_module, "tesseract", fake_tesseract([0.1, 0.29]))
    router, provider = gemini(json.dumps({"text": "x"}))
    pages = ocr_pages(blank_pages(2), "en", router, fallback_pages=10)
    assert pages.unreadable and pages.pages == []
    assert provider.calls == []


def test_an_undecodable_page_counts_as_unreadable(monkeypatch: pytest.MonkeyPatch) -> None:
    monkeypatch.setattr(images_module, "tesseract", fake_tesseract([0.9]))

    def broken() -> Image.Image:
        raise ImageUnreadable("bad")

    loaders = [(1, broken), *blank_pages(1)]
    loaders[1] = (2, loaders[1][1])
    pages = ocr_pages(loaders, "en", LLMRouter([]), fallback_pages=0)
    first = pages.pages[0]
    assert (first.ordinal, first.confidence, first.text) == (1, 0.0, "")
    assert pages.pages[1].ordinal == 2 and pages.pages[1].confidence == 0.9


def test_ocr_document_keeps_page_numbers_and_headings(monkeypatch: pytest.MonkeyPatch) -> None:
    texts = iter(
        [
            OcrText("Introduction\n\nSmall firms in Accra were studied.", 0.9, 8),
            OcrText("Methods\n\nWe interviewed 24 owners in 2023.", 0.9, 8),
        ]
    )
    monkeypatch.setattr(images_module, "tesseract", lambda image, language: next(texts))
    pages = ocr_pages(blank_pages(2), "en", LLMRouter([]), fallback_pages=0)
    from app.schemas.extract import SourceMetadata

    doc = pages.document(SourceMetadata())
    sections = doc.section_list()
    assert [(s.kind, s.page_start, s.page_end) for s in sections] == [
        ("introduction", 1, 1),
        ("methods", 2, 2),
    ]


def test_scanned_pdf_pages_render_greyscale_up_to_the_size_cap() -> None:
    pdf = make_pdf([FakePage(body=["One"]), FakePage(body=["Two"]), FakePage(body=["Three"])])
    rendered = [(n, load()) for n, load in scanned_pdf_pages(pdf, max_pages=2)]
    assert [n for n, _ in rendered] == [1, 2]
    assert all(img.mode == "L" for _, img in rendered)
    # A4 at 300 DPI would be 3,508 px tall: it is rendered just under the 3,000 px cap.
    width, height = rendered[0][1].size
    assert 2950 <= height <= RENDER_MAX_SIDE
    assert abs(width / height - 595 / 842) < 0.01


# ---------------------------------------------------------------- images job

CDN = "https://res.cloudinary.com/skimr-test/image/authenticated/s--sig--/v1/"


def image_job(
    monkeypatch: pytest.MonkeyPatch,
    confidences: list[float],
    *,
    input_extra: dict[str, Any] | None = None,
    fallback: bool = False,
    router: LLMRouter | None = None,
    images: dict[str, bytes] | None = None,
) -> tuple[ExtractSourceResult, list[str]]:
    monkeypatch.setattr(images_module, "tesseract", fake_tesseract(confidences))
    files = images or {f"p{i}.jpg": jpeg() for i in range(1, len(confidences) + 1)}
    asked: list[str] = []

    def handler(request: httpx.Request) -> httpx.Response:
        asked.append(str(request.url))
        name = str(request.url).removeprefix(CDN)
        if name in files:
            return httpx.Response(200, content=files[name])
        return httpx.Response(404)

    store = JobStore()
    job_id = store.create("extract_source", {})
    store.start(job_id)
    run = make_extract_source(fake_services(router=router, http_handler=handler))
    payload = {
        "source_uuid": "img",
        "language": "en",
        "ocr_fallback_allowed": fallback,
        "input": {
            "kind": "images",
            "file_urls": [CDN + name for name in files],
            **(input_extra or {}),
        },
    }
    result = run(payload, JobContext(job_id, store))
    return ExtractSourceResult.model_validate(result), asked


def test_images_become_a_ready_source(monkeypatch: pytest.MonkeyPatch) -> None:
    citation = {
        "authors": [{"given": "Ama", "family": "Mensah"}],
        "year": 2019,
        "work_type": "chapter",
        "publisher": "Accra Press",
        "page_range": "45-47",
    }
    result, asked = image_job(
        monkeypatch,
        [0.91, 0.87, 0.9],
        input_extra={"title": "Small firms in Ghana, chapter 3", "citation": citation},
    )
    assert (result.status, result.resolved_kind) == ("ready", "images")
    assert result.ocr.used is True
    assert [p.ordinal for p in result.ocr.pages] == [1, 2, 3]
    assert result.ocr.mean_confidence == pytest.approx(0.8933, abs=1e-4)
    assert {c.page for c in result.chunks} <= {1, 2, 3}
    meta = result.metadata
    assert meta.title == "Small firms in Ghana, chapter 3"
    assert (meta.year, meta.work_type, meta.page_range, meta.page_count) == (
        2019,
        "chapter",
        "45-47",
        3,
    )
    assert [a.family for a in meta.authors] == ["Mensah"]
    assert len(asked) == 3  # one download per image, in page order
    assert asked == sorted(asked)


def test_fallback_only_when_php_allows_it(monkeypatch: pytest.MonkeyPatch) -> None:
    router, _ = gemini(json.dumps({"text": "Gemini text of a dark page about firms."}))
    result, _ = image_job(monkeypatch, [0.9, 0.4], fallback=True, router=router)
    assert [p.engine for p in result.ocr.pages] == ["tesseract", "gemini"]
    router2, provider2 = gemini(json.dumps({"text": "x"}))
    result2, _ = image_job(monkeypatch, [0.9, 0.4], fallback=False, router=router2)
    assert provider2.calls == [] and {p.engine for p in result2.ocr.pages} == {"tesseract"}


def test_unreadable_photos(monkeypatch: pytest.MonkeyPatch) -> None:
    result, _ = image_job(monkeypatch, [0.1, 0.2], input_extra={"title": "Dark photos"})
    assert (result.status, result.error_code, result.resolved_kind) == (
        "unreadable",
        "ocr_unreadable",
        "images",
    )
    assert result.chunks == [] and result.ocr.used is True
    assert result.metadata.title == "Dark photos"


def test_too_large_image_is_unreadable(monkeypatch: pytest.MonkeyPatch) -> None:
    big = b"\xff\xd8" + b"x" * (5 * 1024 * 1024 + 1)
    result, _ = image_job(monkeypatch, [0.9], images={"big.jpg": big})
    assert (result.status, result.error_code) == ("unreadable", "file_too_large")


def test_missing_image_fails_the_job(monkeypatch: pytest.MonkeyPatch) -> None:
    monkeypatch.setattr(images_module, "tesseract", fake_tesseract([0.9]))
    store = JobStore()
    job_id = store.create("extract_source", {})
    store.start(job_id)
    run = make_extract_source(fake_services(http_handler=lambda r: httpx.Response(403)))
    payload = {
        "source_uuid": "x",
        "language": "en",
        "input": {"kind": "images", "file_urls": [CDN + "gone.jpg"]},
    }
    with pytest.raises(JobFailure) as info:
        run(payload, JobContext(job_id, store))
    assert info.value.code == "download_failed"


# ---------------------------------------------------------------- real Tesseract


def rendered_page(lines: list[str]) -> Image.Image:
    pdf = make_pdf([FakePage(heading="Methods", body=lines)])
    doc = pymupdf.open(stream=pdf, filetype="pdf")
    pix = doc[0].get_pixmap(dpi=300, colorspace=pymupdf.csGRAY)
    image = Image.frombytes("L", (pix.width, pix.height), pix.samples)
    doc.close()
    return image


@needs_tesseract
@pytest.mark.parametrize(
    ("language", "line"),
    [
        ("en", "Small firms reported that cost was the main barrier to adoption."),
        ("fr", "Les petites entreprises citent le cout comme principal obstacle."),
        ("es", "Las pequenas empresas citan el costo como principal obstaculo."),
    ],
)
def test_real_tesseract_reads_a_clean_page(language: str, line: str) -> None:
    from app.pipeline.ocr import tesseract

    found = tesseract(clean_up(rendered_page([line, line])), language)  # type: ignore[arg-type]
    assert found.confidence >= 0.8
    assert line in " ".join(found.text.split())
    assert "Methods" in found.text
