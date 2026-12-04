"""OCR accuracy targets on the photo sets (brief B5/B6; ground truth in fixtures/images).

Each set is skipped until its photos are added and its status in ``expected.json`` is
``ready``. Only Tesseract runs here (no Gemini): the targets are about how well the
photos read on their own, and whether a page would be sent to Gemini.
"""

from __future__ import annotations

import json
from pathlib import Path
from typing import Any

import pymupdf
import pytest
from PIL import Image

from app.pipeline.intake.images import LOW_CONFIDENCE
from app.pipeline.ocr import clean_up, tesseract
from app.tools.evaluate import read_sheet, word_accuracy
from tests.ocr_support import needs_tesseract

IMAGES = Path(__file__).parent / "fixtures" / "images"
EXPECTED: dict[str, Any] = json.loads((IMAGES / "expected.json").read_text(encoding="utf-8"))
SHEETS: list[dict[str, Any]] = EXPECTED["sheets"]
CLEAN_PAGE_ACCURACY = 0.95  # measured 97-99.8% in the Docker image


@needs_tesseract
@pytest.mark.parametrize("sheet", SHEETS, ids=lambda s: f"sheet-{s['sheet']}")
def test_a_clean_render_of_each_sheet_matches_its_ground_truth(sheet: dict[str, Any]) -> None:
    """Checks the ground truth and the metric themselves, before any photo is involved."""
    with pymupdf.open(IMAGES / "to-photograph.pdf") as doc:  # type: ignore[no-untyped-call]
        pix = doc[sheet["sheet"] - 1].get_pixmap(dpi=200, colorspace=pymupdf.csGRAY)
        image = Image.frombytes("L", (pix.width, pix.height), pix.samples)
    found = tesseract(clean_up(image), sheet["language"])
    assert word_accuracy(sheet["text"], found.text) >= CLEAN_PAGE_ACCURACY


@needs_tesseract
@pytest.mark.parametrize("set_name", sorted(EXPECTED["sets"]))
def test_photo_set_meets_its_target(set_name: str) -> None:
    info = EXPECTED["sets"][set_name]
    if info["status"] != "ready":
        pytest.skip(f"{set_name} photos not taken yet")
    expect = info["expect"]
    read = []
    for sheet in SHEETS:
        path = IMAGES / set_name / f"sheet-{sheet['sheet']}.jpg"
        confidence, text, _ = read_sheet(path, sheet["language"])
        read.append((confidence, word_accuracy(sheet["text"], text)))
    accuracies = [round(a, 3) for _, a in read]
    confidences = [round(c, 2) for c, _ in read]

    if "min_word_accuracy" in expect:
        assert min(accuracies) >= expect["min_word_accuracy"], accuracies
    if "some_pages_below_confidence" in expect:
        assert any(c < expect["some_pages_below_confidence"] for c in confidences), confidences
    if expect.get("gemini_fallback") is False:
        assert all(c >= LOW_CONFIDENCE for c in confidences), confidences
    if expect.get("gemini_fallback") is True:
        assert any(c < LOW_CONFIDENCE for c in confidences), confidences
