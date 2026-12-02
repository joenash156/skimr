"""Chunking (spec 6.3): about 1,800 characters, 15% overlap, never crossing a section.

Input is each section's text as paragraphs tagged with their page. A chunk ends at the
last paragraph break, sentence end or space before the size limit (never mid-word), and
the next one starts 135-270 characters earlier: at a sentence start if there is one in
that window, otherwise at a word. ``page`` is the page where the chunk's first
character sits.
"""

from __future__ import annotations

import bisect
import re
from collections.abc import Iterable, Sequence
from dataclasses import dataclass

from pydantic import BaseModel, Field

from app.schemas.extract import SectionKind

TARGET_CHARS = 1800
OVERLAP_CHARS = 270  # 15% of TARGET_CHARS
MIN_BREAK_CHARS = 1200  # look for a break no earlier than this into the chunk
MAX_CHUNKS = 600  # a 250-page book; keeps the result (and memory) bounded

_SENTENCE_END = re.compile(r"[.!?;:][\"')\]]?\s")
_PARAGRAPH = "\n\n"


@dataclass(frozen=True)
class SectionText:
    """One section's text: ``pieces`` are (page, paragraph) in reading order."""

    kind: SectionKind
    pieces: Sequence[tuple[int, str]]


class Chunk(BaseModel):
    ordinal: int = Field(ge=0)
    section_kind: SectionKind
    page: int = Field(ge=1)
    text: str


def _find_break(text: str, start: int, limit: int) -> int:
    """Best end position in ``text[start + MIN_BREAK_CHARS : limit]``."""
    low = start + MIN_BREAK_CHARS
    paragraph = text.rfind(_PARAGRAPH, low, limit)
    if paragraph != -1:
        return paragraph
    last_sentence = -1
    for match in _SENTENCE_END.finditer(text, low, limit):
        last_sentence = match.end() - 1
    if last_sentence != -1:
        return last_sentence
    space = text.rfind(" ", low, limit)
    return space if space != -1 else limit


def _next_start(text: str, end: int, start: int) -> int:
    """About ``OVERLAP_CHARS`` before ``end``: a sentence start if possible, else a word."""
    candidate = max(end - OVERLAP_CHARS, start + 1)
    sentence = _SENTENCE_END.search(text, candidate, max(end - OVERLAP_CHARS // 2, candidate))
    if sentence is not None:
        return sentence.end()
    space = text.find(" ", candidate, end)
    return space + 1 if space != -1 else end


def _split(text: str) -> list[tuple[int, int]]:
    """(start, end) spans of ``text``."""
    spans: list[tuple[int, int]] = []
    start = 0
    while start < len(text):
        if len(text) - start <= TARGET_CHARS:
            spans.append((start, len(text)))
            break
        end = _find_break(text, start, start + TARGET_CHARS)
        spans.append((start, end))
        start = _next_start(text, end, start)
    return spans


def chunk_sections(sections: Iterable[SectionText]) -> list[Chunk]:
    chunks: list[Chunk] = []
    for section in sections:
        pieces = [(page, " ".join(text.split())) for page, text in section.pieces]
        pieces = [(page, text) for page, text in pieces if text]
        if not pieces:
            continue
        offsets: list[int] = []
        parts: list[str] = []
        position = 0
        for _, text in pieces:
            offsets.append(position)
            parts.append(text)
            position += len(text) + len(_PARAGRAPH)
        full = _PARAGRAPH.join(parts)
        for start, end in _split(full):
            body = full[start:end].strip()
            if not body:
                continue
            first = start + (len(full[start:end]) - len(full[start:end].lstrip()))
            page = pieces[bisect.bisect_right(offsets, first) - 1][0]
            chunks.append(
                Chunk(ordinal=len(chunks), section_kind=section.kind, page=page, text=body)
            )
            if len(chunks) >= MAX_CHUNKS:
                return chunks
    return chunks
