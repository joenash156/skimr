"""Pasted text (spec 6.2 ``text``, brief B4): clean the whitespace, split into paragraphs.

- Line endings, invisible characters and repeated spaces are cleaned; lines broken with
  a hyphen are joined (text pasted from a PDF).
- A blank line separates paragraphs. Inside a paragraph, single line breaks are joined
  into one line, except in bulleted or numbered lists.
- A paragraph that is one short line naming a known section ("Methods", "Résultats")
  starts that section; text before any heading is one ``body`` section.

Empty text is ``empty_text``; over 50,000 characters is ``text_too_long`` (spec 6.2).
"""

from __future__ import annotations

import re
from collections.abc import Sequence

from app.pipeline.extract import detect_language, heading_kind
from app.pipeline.intake.document import DocSection, TextDocument
from app.pipeline.intake.pdf import join_hyphenated
from app.pipeline.textnorm import clean_line
from app.schemas.extract import SourceMetadata

MAX_TEXT_CHARS = 50_000
MAX_HEADING_WORDS = 8
_BLANK_LINES = re.compile(r"\n\s*\n")
_LIST_ITEM = re.compile(r"^(?:[-*•‣◦]\s|\d{1,2}[.)]\s|[a-z][.)]\s)")


class TextUnreadable(Exception):
    def __init__(self, code: str) -> None:
        super().__init__(code)
        self.code = code


def _paragraph(lines: list[str]) -> str:
    if len(lines) > 1 and sum(bool(_LIST_ITEM.match(line)) for line in lines) >= len(lines) / 2:
        return "\n".join(lines)
    return join_hyphenated("\n".join(lines)).replace("\n", " ")


def _is_heading(block: list[str]) -> bool:
    if len(block) != 1:
        return False
    line = block[0]
    return (
        len(line.split()) <= MAX_HEADING_WORDS
        and not line.endswith((".", ",", ";"))
        and heading_kind(line) is not None
    )


def text_blocks(text: str) -> list[list[str]]:
    """Clean, non-empty lines grouped by blank lines."""
    normalised = text.replace("\r\n", "\n").replace("\r", "\n")
    blocks = []
    for raw in _BLANK_LINES.split(normalised):
        lines = [clean_line(line) for line in raw.split("\n")]
        lines = [line for line in lines if line]
        if lines:
            blocks.append(lines)
    return blocks


def build_sections(pages: Sequence[tuple[int, list[list[str]]]]) -> list[DocSection]:
    """Sections from (page number, blocks) in page order: known headings start sections."""
    sections = [DocSection("body", "")]
    for page, blocks in pages:
        for block in blocks:
            if _is_heading(block):
                kind = heading_kind(block[0]) or "body"
                sections.append(DocSection(kind, block[0][:200], first_page=page))
            else:
                sections[-1].add(_paragraph(block), page)
    return sections


def parse_text(title: str, text: str, metadata: SourceMetadata) -> TextDocument:
    """Sections of pasted text. Raises ``TextUnreadable``."""
    blocks = text_blocks(text)
    if not blocks:
        raise TextUnreadable("empty_text")
    if sum(len(line) for block in blocks for line in block) > MAX_TEXT_CHARS:
        raise TextUnreadable("text_too_long")

    document = TextDocument(build_sections([(1, blocks)]), metadata)
    if not document.body_chars:
        raise TextUnreadable("empty_text")  # only headings
    language = detect_language(document.text) or metadata.language
    document.metadata = metadata.model_copy(
        update={"title": clean_line(title)[:500] or metadata.title, "language": language}
    )
    return document
