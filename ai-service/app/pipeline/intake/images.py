"""Pages read with OCR: image sources and scanned PDFs (spec 6.2, brief B5).

Each image (or PDF page) is one page, loaded and read **one at a time** to save memory.

1. Tesseract reads every page first.
2. If every page is under 30% confidence the source is ``unreadable``
   (``ocr_unreadable``: "try a clearer photo"), and no Gemini quota is spent.
3. Otherwise pages under 60% are read again by Gemini, at most ``fallback_pages`` of
   them (PHP passes whether the user has fallback quota left today; at most 10 pages per
   job). Gemini's text replaces Tesseract's when it returns any; the page's ``engine``
   says which one was used. Each Gemini call is a usage record.

A page's ``confidence`` is always Tesseract's (how readable the image was), also when
Gemini's text is used.
"""

from __future__ import annotations

from collections.abc import Callable, Iterable, Iterator
from dataclasses import dataclass, field

import pymupdf
from PIL import Image

from app.llm.base import ImagePart
from app.llm.router import LLMRouter
from app.pipeline.intake.document import TextDocument
from app.pipeline.intake.text import build_sections, text_blocks
from app.pipeline.ocr import (
    ImageUnreadable,
    OcrText,
    clean_up,
    llm_image,
    open_image,
    read_with_llm,
    tesseract,
)
from app.schemas.extract import Language, SourceMetadata
from app.schemas.jobs import UsageRecord
from app.schemas.sources import OcrPage

LOW_CONFIDENCE = 0.6
UNREADABLE_CONFIDENCE = 0.3
MAX_FALLBACK_PAGES = 10
MAX_SCANNED_PAGES = 30
RENDER_DPI = 300
RENDER_MAX_SIDE = 3000  # as ocr.MAX_SIDE

PageLoader = Callable[[], Image.Image]
Progress = Callable[[int], None]


@dataclass
class OcrPages:
    pages: list[OcrPage]
    mean_confidence: float
    unreadable: bool
    usage: list[UsageRecord] = field(default_factory=list)

    def document(self, metadata: SourceMetadata) -> TextDocument:
        blocks = [(page.ordinal, text_blocks(page.text)) for page in self.pages]
        return TextDocument(build_sections(blocks), metadata)

    @property
    def text(self) -> str:
        return "\n\n".join(page.text for page in self.pages)


def ocr_pages(
    loaders: Iterable[tuple[int, PageLoader]],
    language: Language,
    router: LLMRouter,
    fallback_pages: int,
    progress: Progress | None = None,
) -> OcrPages:
    """OCR every page in order. ``fallback_pages``: how many may go to Gemini (0 = none)."""
    budget = max(0, min(fallback_pages, MAX_FALLBACK_PAGES))
    found: list[tuple[int, OcrText]] = []
    retry: dict[int, ImagePart] = {}
    for done, (ordinal, load) in enumerate(loaders, start=1):
        try:
            image = clean_up(load())
        except ImageUnreadable:
            found.append((ordinal, OcrText("", 0.0, 0)))
            continue
        text = tesseract(image, language)
        if text.confidence < LOW_CONFIDENCE and len(retry) < budget:
            retry[ordinal] = llm_image(image)
        del image
        found.append((ordinal, text))
        if progress is not None:
            progress(done)

    mean = round(sum(t.confidence for _, t in found) / len(found), 4) if found else 0.0
    if not found or all(t.confidence < UNREADABLE_CONFIDENCE for _, t in found):
        return OcrPages([], mean, unreadable=True)

    usage: list[UsageRecord] = []
    pages: list[OcrPage] = []
    for ordinal, text in found:
        page = OcrPage(
            ordinal=ordinal, confidence=text.confidence, text=text.text, engine="tesseract"
        )
        if ordinal in retry:
            read = read_with_llm(router, retry.pop(ordinal), language)
            usage.extend(read.usage)
            if read.text:
                page = page.model_copy(update={"text": read.text, "engine": "gemini"})
        pages.append(page)
    return OcrPages(pages, mean, unreadable=False, usage=usage)


# ---------------------------------------------------------------- page sources


def image_loader(fetch: Callable[[], bytes]) -> PageLoader:
    """A page from image bytes fetched only when the page's turn comes."""
    return lambda: open_image(fetch())


def scanned_pdf_pages(
    data: bytes, max_pages: int = MAX_SCANNED_PAGES
) -> Iterator[tuple[int, PageLoader]]:
    """Each page rendered in greyscale at up to 300 DPI (at most 3,000 px a side), on demand."""
    doc = pymupdf.open(stream=data, filetype="pdf")  # type: ignore[no-untyped-call]  # untyped lib
    try:
        for index in range(min(doc.page_count, max_pages)):

            def render(index: int = index) -> Image.Image:
                page = doc[index]
                longest = max(page.rect.width, page.rect.height, 1.0)
                dpi = min(RENDER_DPI, int(RENDER_MAX_SIDE * 72 / longest))
                pix = page.get_pixmap(dpi=dpi, colorspace=pymupdf.csGRAY)
                try:
                    return Image.frombytes("L", (pix.width, pix.height), pix.samples)
                except ValueError as exc:
                    raise ImageUnreadable("The page could not be rendered") from exc

            yield index + 1, render
    finally:
        doc.close()  # type: ignore[no-untyped-call]  # untyped lib
