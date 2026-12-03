"""OCR for photographed pages and scanned PDFs (spec 6.2 ``images``, brief B5).

1. Clean-up with Pillow: fix rotation from EXIF, greyscale, enlarge to 1,500 px wide if
   smaller (Tesseract reads small text badly), stretch the contrast, sharpen. JPEGs are
   decoded at reduced size when very large, and huge images are scaled down, to save
   memory.
2. Tesseract (``image_to_data``) in the source's language. The page confidence is the
   mean of the word confidences (0-1). Only one Tesseract runs at a time: it is a
   separate process and its memory counts against the service's 512 MB.
3. ``read_with_llm``: a page under 60% confidence can be read again by Gemini (prompt
   ``ocr@1``); the caller decides when (quota, see ``intake/images.py``).
"""

from __future__ import annotations

import io
import threading
from dataclasses import dataclass, field
from typing import Any

import pytesseract  # type: ignore[import-untyped]
from PIL import Image, ImageFilter, ImageOps, UnidentifiedImageError
from pydantic import BaseModel, ConfigDict

from app.llm.base import ImagePart
from app.llm.router import LLMRouter, ProviderUnavailable
from app.prompts import LANGUAGE_NAMES, load_prompt
from app.schemas.extract import Language
from app.schemas.jobs import UsageRecord

MIN_WIDTH = 1500
MAX_SIDE = 3000  # about 250 DPI on A4: same accuracy, less memory (B5 memory check)
MAX_PIXELS = 40_000_000  # a 5 MB photo is at most about 24 MP; anything bigger is refused
LLM_MAX_SIDE = 2000
LLM_MAX_TOKENS = 8192
TESSERACT_TIMEOUT_SECONDS = 120
TESSERACT_LANGUAGES: dict[Language, str] = {"en": "eng", "fr": "fra", "es": "spa"}

_tesseract_lock = threading.Lock()


class ImageUnreadable(Exception):
    """The bytes aren't an image Pillow can open (or it is absurdly large)."""


@dataclass
class OcrText:
    text: str
    confidence: float  # 0-1, mean word confidence
    words: int


@dataclass
class LlmRead:
    text: str | None
    usage: list[UsageRecord] = field(default_factory=list)


# ---------------------------------------------------------------- clean-up


def open_image(data: bytes) -> Image.Image:
    """Decode, rotate from EXIF and convert to greyscale. Raises ``ImageUnreadable``."""
    try:
        image: Image.Image = Image.open(io.BytesIO(data))
        if image.width * image.height > MAX_PIXELS:
            raise ImageUnreadable("The image is too large")
        image.draft("L", (MAX_SIDE, MAX_SIDE))  # JPEG: decode at a smaller size if huge
        image = ImageOps.exif_transpose(image) or image
        grey = image.convert("L")
    except (UnidentifiedImageError, OSError, ValueError, Image.DecompressionBombError) as exc:
        raise ImageUnreadable("The file is not a readable image") from exc
    return grey


def clean_up(image: Image.Image) -> Image.Image:
    """Size and contrast for Tesseract. ``image`` is greyscale."""
    width, height = image.size
    scale = 1.0
    if width < MIN_WIDTH:
        scale = MIN_WIDTH / width
    elif max(width, height) > MAX_SIDE:
        scale = MAX_SIDE / max(width, height)
    if scale != 1.0:
        size = (max(1, round(width * scale)), max(1, round(height * scale)))
        image = image.resize(size, Image.Resampling.LANCZOS)
    image = ImageOps.autocontrast(image, cutoff=1)
    return image.filter(ImageFilter.SHARPEN)


# ---------------------------------------------------------------- Tesseract


def page_text(data: dict[str, list[Any]]) -> OcrText:
    """Text (lines joined, paragraphs blank-line separated) and confidence from
    ``image_to_data`` output."""
    paragraphs: dict[tuple[int, int], dict[int, list[str]]] = {}
    confidences: list[float] = []
    for i, word in enumerate(data.get("text", [])):
        word = str(word).strip()
        try:
            conf = float(data["conf"][i])
        except (KeyError, IndexError, TypeError, ValueError):
            conf = -1.0
        if not word or conf < 0:
            continue
        confidences.append(min(conf, 100.0))
        key = (int(data["block_num"][i]), int(data["par_num"][i]))
        paragraphs.setdefault(key, {}).setdefault(int(data["line_num"][i]), []).append(word)
    text = "\n\n".join(
        "\n".join(" ".join(words) for _, words in sorted(lines.items()))
        for _, lines in sorted(paragraphs.items())
    )
    confidence = sum(confidences) / len(confidences) / 100 if confidences else 0.0
    return OcrText(text, round(confidence, 4), len(confidences))


def tesseract(image: Image.Image, language: Language) -> OcrText:
    """OCR one cleaned page. One Tesseract process at a time."""
    with _tesseract_lock:
        data = pytesseract.image_to_data(
            image,
            lang=TESSERACT_LANGUAGES[language],
            config="--oem 1 --psm 3",
            output_type=pytesseract.Output.DICT,
            timeout=TESSERACT_TIMEOUT_SECONDS,
        )
    return page_text(data)


# ---------------------------------------------------------------- Gemini fallback


class _PageReply(BaseModel):
    model_config = ConfigDict(extra="ignore")

    text: str = ""


def llm_image(image: Image.Image) -> ImagePart:
    """A JPEG of the page, at most 2,000 px on its longest side (fewer tokens)."""
    copy = image.copy()
    copy.thumbnail((LLM_MAX_SIDE, LLM_MAX_SIDE), Image.Resampling.LANCZOS)
    buffer = io.BytesIO()
    copy.save(buffer, format="JPEG", quality=85)
    return ImagePart(buffer.getvalue(), "image/jpeg")


def read_with_llm(router: LLMRouter, page: ImagePart, language: Language) -> LlmRead:
    """Gemini's reading of the page, or ``text=None`` if no provider could read it."""
    prompt = load_prompt("ocr")
    user = (
        f"Expected language of the page: {LANGUAGE_NAMES[language]}. "
        "Transcribe the attached page image."
    )
    try:
        result = router.generate(prompt.text, user, _PageReply, LLM_MAX_TOKENS, image=page)
    except ProviderUnavailable as exc:
        return LlmRead(None, list(exc.usage))
    text = result.value.text.strip()
    return LlmRead(text or None, list(result.usage))
