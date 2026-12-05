"""A source that arrived as text rather than a PDF text layer: a web page, pasted text,
an abstract, or OCR text from images and scanned PDFs.

Web pages, pasted text and abstracts are all on "page" 1 (contract: pasted text uses
page 1). OCR text keeps each paragraph's page (image number or PDF page). Sections keep
their own headings; a section with no paragraphs is left out of the result.
"""

from __future__ import annotations

from dataclasses import dataclass, field

from app.pipeline.chunk import SectionText
from app.schemas.extract import Section, SectionKind, SourceMetadata


@dataclass
class DocSection:
    kind: SectionKind
    heading: str
    paragraphs: list[str] = field(default_factory=list)
    pages: list[int] = field(default_factory=list)  # per paragraph; missing means page 1
    first_page: int = 1  # where the heading is

    def add(self, text: str, page: int = 1) -> None:
        self.paragraphs.append(text)
        self.pages.extend([1] * (len(self.paragraphs) - 1 - len(self.pages)))
        self.pages.append(page)

    def page_of(self, index: int) -> int:
        return self.pages[index] if index < len(self.pages) else 1


@dataclass
class TextDocument:
    sections: list[DocSection]
    metadata: SourceMetadata

    def _filled(self) -> list[DocSection]:
        return [s for s in self.sections if s.paragraphs]

    def section_texts(self) -> list[SectionText]:
        return [
            SectionText(s.kind, [(s.page_of(i), p) for i, p in enumerate(s.paragraphs)])
            for s in self._filled()
        ]

    def section_list(self) -> list[Section]:
        sections = []
        for ordinal, s in enumerate(self._filled()):
            pages = [s.page_of(i) for i in range(len(s.paragraphs))]
            start = min([s.first_page, *pages]) if s.heading else min(pages)
            sections.append(
                Section(
                    kind=s.kind,
                    heading=s.heading,
                    page_start=start,
                    page_end=max(pages),
                    ordinal=ordinal,
                )
            )
        return sections

    @property
    def body_chars(self) -> int:
        return sum(len(p) for s in self.sections for p in s.paragraphs)

    @property
    def text(self) -> str:
        """Headings and paragraphs, blank-line separated (the snapshot's content)."""
        parts: list[str] = []
        for s in self._filled():
            if s.heading:
                parts.append(s.heading)
            parts.extend(s.paragraphs)
        return "\n\n".join(parts)
