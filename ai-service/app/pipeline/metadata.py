"""Metadata enrichment by DOI (spec 6.3, 6.5): OpenAlex first, Crossref as the fallback.

Both are free DOI lookups. Responses are cached in memory for 7 days (spec 6.5; the
service keeps no files). A lookup that fails for any reason just returns None: the
metadata guessed from the PDF is kept. The OpenAlex key travels as a query parameter,
so request URLs are never logged.
"""

from __future__ import annotations

import re
import threading
import time
from collections import OrderedDict
from collections.abc import Callable
from typing import Any
from urllib.parse import quote

import httpx
from pydantic import SecretStr

from app.schemas.extract import Author, Language, SourceMetadata, WorkType

OPENALEX_URL = "https://api.openalex.org/works/doi:{doi}"
CROSSREF_URL = "https://api.crossref.org/works/{doi}"
LOOKUP_TIMEOUT_SECONDS = 10.0
CACHE_TTL_SECONDS = 7 * 24 * 3600
CACHE_SIZE = 512
MAX_ABSTRACT_CHARS = 5000

_VALID_DOI = re.compile(r"^10\.\d{4,9}/\S{1,200}$")
_TAGS = re.compile(r"<[^>]+>")
_LANGUAGES: frozenset[str] = frozenset({"en", "fr", "es"})

_OPENALEX_TYPES: dict[str, WorkType] = {
    "article": "journal_article", "review": "journal_article", "letter": "journal_article",
    "editorial": "journal_article", "book": "book", "book-chapter": "chapter",
    "report": "report", "dissertation": "thesis",
}
_CROSSREF_TYPES: dict[str, WorkType] = {
    "journal-article": "journal_article", "book": "book", "monograph": "book",
    "edited-book": "book", "book-chapter": "chapter", "report": "report",
    "dissertation": "thesis",
}


def split_name(name: str) -> Author:
    words = name.split()
    if not words:
        return Author()
    return Author(given=" ".join(words[:-1]), family=words[-1])


def _abstract_from_index(index: Any) -> str:
    """OpenAlex stores abstracts as {word: [positions]}."""
    if not isinstance(index, dict):
        return ""
    slots: dict[int, str] = {}
    for word, positions in index.items():
        if isinstance(positions, list):
            for position in positions:
                if isinstance(position, int) and 0 <= position < 5000:
                    slots[position] = str(word)
    return " ".join(slots[i] for i in sorted(slots))[:MAX_ABSTRACT_CHARS]


def _text(value: Any) -> str | None:
    if isinstance(value, list):
        value = value[0] if value else None
    if isinstance(value, str) and value.strip():
        return " ".join(value.split())
    return None


def _year(value: Any) -> int | None:
    return value if isinstance(value, int) and 1000 <= value <= 2100 else None


def _language(value: Any) -> Language | None:
    if isinstance(value, str) and value[:2].lower() in _LANGUAGES:
        lang: Language = value[:2].lower()  # type: ignore[assignment]  # checked just above
        return lang
    return None


def parse_openalex(work: dict[str, Any]) -> SourceMetadata:
    location = work.get("primary_location") or {}
    source = location.get("source") or {}
    biblio = work.get("biblio") or {}
    first, last = biblio.get("first_page"), biblio.get("last_page")
    authors = [
        split_name(
            str((a.get("author") or {}).get("display_name") or a.get("raw_author_name") or "")
        )
        for a in work.get("authorships") or []
        if isinstance(a, dict)
    ]
    openalex_id = str(work.get("id") or "").rsplit("/", 1)[-1] or None
    return SourceMetadata(
        title=_text(work.get("title") or work.get("display_name")),
        authors=[a for a in authors if a.family],
        year=_year(work.get("publication_year")),
        openalex_id=openalex_id if openalex_id and openalex_id.startswith("W") else None,
        venue=_text(source.get("display_name")),
        publisher=_text(source.get("host_organization_name")),
        published_date=_text(work.get("publication_date")),
        page_range=f"{first}-{last}" if first and last else _text(first),
        abstract=_abstract_from_index(work.get("abstract_inverted_index")),
        language=_language(work.get("language")),
        work_type=_OPENALEX_TYPES.get(str(work.get("type")), "other") if work.get("type") else None,
    )


def openalex_doi(work: dict[str, Any]) -> str | None:
    """``"https://doi.org/10.1/x"`` -> ``"10.1/x"`` (lower case), if the work has a DOI."""
    raw = str(work.get("doi") or "").strip().lower()
    doi = re.sub(r"^https?://(?:dx\.)?doi\.org/", "", raw)
    return doi if _VALID_DOI.match(doi) else None


def open_access_pdf(work: dict[str, Any]) -> str | None:
    """The work's open-access PDF link, best location first, if OpenAlex knows one."""
    locations = [work.get("best_oa_location"), work.get("primary_location")]
    locations += list(work.get("locations") or [])
    for location in locations:
        if isinstance(location, dict) and location.get("is_oa") is not False:
            url = location.get("pdf_url")
            if isinstance(url, str) and url.startswith(("http://", "https://")):
                return url
    return None


def parse_crossref(message: dict[str, Any]) -> SourceMetadata:
    issued = (message.get("issued") or message.get("published") or {}).get("date-parts") or [[]]
    year = issued[0][0] if issued and issued[0] else None
    abstract = _TAGS.sub(" ", str(message.get("abstract") or ""))
    authors = [
        Author(given=str(a.get("given") or ""), family=str(a.get("family") or ""))
        for a in message.get("author") or []
        if isinstance(a, dict) and a.get("family")
    ]
    kind = message.get("type")
    return SourceMetadata(
        title=_text(message.get("title")),
        authors=authors,
        year=_year(year),
        venue=_text(message.get("container-title")),
        publisher=_text(message.get("publisher")),
        page_range=_text(message.get("page")),
        abstract=" ".join(abstract.split())[:MAX_ABSTRACT_CHARS],
        language=_language(message.get("language")),
        work_type=_CROSSREF_TYPES.get(str(kind), "other") if kind else None,
    )


def merge(guessed: SourceMetadata, found: SourceMetadata | None) -> SourceMetadata:
    """Values from OpenAlex/Crossref replace those guessed from the file (contract 6.1)."""
    if found is None:
        return guessed
    updates = {
        name: value
        for name, value in found.model_dump().items()
        if value not in (None, "", []) and name not in {"doi", "page_count", "url"}
    }
    return guessed.model_copy(update={**updates, "authors": found.authors or guessed.authors})


class MetadataClient:
    """DOI lookups with a small in-memory cache. Thread-safe."""

    def __init__(
        self,
        http: httpx.Client,
        openalex_api_key: SecretStr | None = None,
        clock: Callable[[], float] = time.monotonic,
    ) -> None:
        self._http = http
        self._key = openalex_api_key or SecretStr("")
        self._clock = clock
        self._cache: OrderedDict[str, tuple[float, SourceMetadata | None]] = OrderedDict()
        self._lock = threading.Lock()

    def lookup(self, doi: str) -> SourceMetadata | None:
        doi = doi.strip().lower()
        if not _VALID_DOI.match(doi):
            return None
        with self._lock:
            cached = self._cache.get(doi)
            if cached is not None and cached[0] > self._clock():
                self._cache.move_to_end(doi)
                return cached[1]
        found = self._openalex(doi) or self._crossref(doi)
        if found is None:
            return None  # not cached: the failure may be temporary
        with self._lock:
            self._cache[doi] = (self._clock() + CACHE_TTL_SECONDS, found)
            while len(self._cache) > CACHE_SIZE:
                self._cache.popitem(last=False)
        return found

    def _get_json(self, url: str, params: dict[str, str]) -> dict[str, Any] | None:
        try:
            response = self._http.get(url, params=params, timeout=LOOKUP_TIMEOUT_SECONDS)
        except httpx.HTTPError:
            return None
        if response.status_code != 200:
            return None
        try:
            data = response.json()
        except ValueError:
            return None
        return data if isinstance(data, dict) else None

    def openalex_work(self, doi: str) -> dict[str, Any] | None:
        """The raw OpenAlex work for a DOI (not cached: used once per added link)."""
        doi = doi.strip().lower()
        if not _VALID_DOI.match(doi):
            return None
        params = {"api_key": self._key.get_secret_value()} if self._key.get_secret_value() else {}
        return self._get_json(OPENALEX_URL.format(doi=quote(doi, safe="/")), params)

    def _openalex(self, doi: str) -> SourceMetadata | None:
        work = self.openalex_work(doi)
        return parse_openalex(work) if work else None

    def _crossref(self, doi: str) -> SourceMetadata | None:
        data = self._get_json(CROSSREF_URL.format(doi=quote(doi, safe="/")), {})
        message = (data or {}).get("message")
        return parse_crossref(message) if isinstance(message, dict) else None
