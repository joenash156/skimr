"""The evidence rule (spec 6.4): a quote counts only if it appears verbatim in its chunk.

Both texts are normalised the same way first:

- Unicode compatibility forms folded (ligatures, full-width letters), invisible characters removed
- smart quotes made plain, every kind of dash made ``-``
- words hyphenated across a line break joined
- lower-cased, whitespace collapsed, and no space next to a double quote (French
  guillemets carry spaces inside: ``« frein »`` and ``"frein"`` compare equal)

Then the quote must be an exact substring of the chunk. If that fails, the check is
repeated with hyphens removed from both, so ``COVID-19`` still matches a chunk where
the PDF split it as ``COVID-`` / ``19``. Nothing else is fuzzy: a paraphrase, an
ellipsis or a changed word fails.
"""

from __future__ import annotations

import re
import unicodedata

# Code points, not literal characters, so nothing invisible hides in the source.
_QUOTES: dict[int, str | None] = {
    0x2018: "'", 0x2019: "'", 0x201A: "'", 0x201B: "'", 0x2032: "'", 0x00B4: "'", 0x0060: "'",
    0x201C: '"', 0x201D: '"', 0x201E: '"', 0x201F: '"', 0x2033: '"', 0x00AB: '"', 0x00BB: '"',
}
_DASHES: dict[int, str | None] = dict.fromkeys(
    [0x2010, 0x2011, 0x2012, 0x2013, 0x2014, 0x2015, 0x2212, 0xFE58, 0xFE63, 0xFF0D], "-"
)
_INVISIBLE: dict[int, str | None] = dict.fromkeys(
    [0x00AD, 0x200B, 0x200C, 0x200D, 0x2060, 0xFEFF], None
)
_TABLE = {**_QUOTES, **_DASHES, **_INVISIBLE}
_HYPHEN_BREAK = re.compile(r"(\w)-[ \t]*\r?\n\s*(\w)")
_WHITESPACE = re.compile(r"\s+")
_SPACED_QUOTE = re.compile(r'\s*"\s*')


def normalize(text: str) -> str:
    """The comparison form of ``text`` (see the module docstring)."""
    text = unicodedata.normalize("NFKC", text).translate(_TABLE)
    text = _HYPHEN_BREAK.sub(r"\1\2", text)
    text = _WHITESPACE.sub(" ", text.casefold())
    return _SPACED_QUOTE.sub('"', text).strip()


def verify(quote: str, chunk_text: str) -> bool:
    """True if ``quote`` appears verbatim (after normalising both) in ``chunk_text``."""
    needle = normalize(quote)
    if not needle:
        return False
    haystack = normalize(chunk_text)
    if needle in haystack:
        return True
    return needle.replace("-", "") in haystack.replace("-", "")
