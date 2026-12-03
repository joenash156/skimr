"""A source that arrived as text rather than a PDF: a web page, pasted text or an abstract.

Everything is on "page" 1 (contract: pasted text uses page 1). Sections keep their own
headings; a section with no paragraphs is left out of the result.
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


@dataclass
class TextDocument:
    sections: list[DocSection]
    metadata: SourceMetadata

    def _filled(self) -> list[DocSection]:
        return [s for s in self.sections if s.paragraphs]

    def section_texts(self) -> list[SectionText]:
        return [SectionText(s.kind, [(1, p) for p in s.paragraphs]) for s in self._filled()]

    def section_list(self) -> list[Section]:
        return [
            Section(kind=s.kind, heading=s.heading, page_start=1, page_end=1, ordinal=i)
            for i, s in enumerate(self._filled())
        ]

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
