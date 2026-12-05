"""Tests that run the real Tesseract are skipped where it isn't installed (Windows dev
machines); CI and the Docker image have it."""

from __future__ import annotations

import pytesseract  # type: ignore[import-untyped]
import pytest


def tesseract_available() -> bool:
    try:
        pytesseract.get_tesseract_version()
    except (pytesseract.TesseractNotFoundError, OSError):
        return False
    return True


needs_tesseract = pytest.mark.skipif(
    not tesseract_available(), reason="Tesseract is not installed (CI and Docker have it)"
)
