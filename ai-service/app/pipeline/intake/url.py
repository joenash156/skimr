"""Links and discovered papers (spec 6.2 ``url`` and ``discovered``, brief B4).

A link is resolved in this order:

1. A DOI (``https://doi.org/10.x/y``, ``doi:10.x/y`` or a bare ``10.x/y``) or an arXiv
   page is looked up in OpenAlex; its open-access PDF is fetched if there is one
   (arXiv always has one).
2. Otherwise the link itself is fetched through the SSRF guard. A PDF response is used
   as a PDF. A journal page that names its PDF (``citation_pdf_url``) gets that PDF
   tried too, and its ``citation_doi`` enriches the metadata.
3. Any other page has its main text extracted (``app/pipeline/intake/web.py``). Under
   500 characters it is unreadable, with a reason.

A discovered paper (an OpenAlex work found through search) with a ``pdf_url`` gets that
PDF; without one, or if the PDF can't be fetched, only its abstract is used
(``abstract_only``).
"""

from __future__ import annotations

import re
from dataclasses import dataclass
from typing import Any
from urllib.parse import unquote

import httpx
from trafilatura.utils import decode_file

from app.pipeline.intake.document import DocSection, TextDocument
from app.pipeline.intake.ssrf import Fetched, FetchError, Resolver, fetch
from app.pipeline.intake.web import parse_page, scholarly_links, unreadable_reason
from app.pipeline.metadata import (
    MetadataClient,
    merge,
    open_access_pdf,
    openalex_doi,
    parse_openalex,
)
from app.schemas.extract import SourceMetadata

MIN_TEXT_CHARS = 500
_DOI_LINK = re.compile(r"^(?:https?://(?:dx\.)?doi\.org/|doi:\s*)?(10\.\d{4,9}/\S+)$", re.I)
_ARXIV = re.compile(
    r"^https?://(?:www\.|export\.)?arxiv\.org/(?:abs|pdf)/(\d{4}\.\d{4,5})(?:v\d+)?(?:\.pdf)?/?$",
    re.IGNORECASE,
)
_BLOCKED_STATUSES = {402, 403, 429, 451, 503}


@dataclass
class PdfFound:
    data: bytes
    url: str  # where the PDF came from
    metadata: SourceMetadata | None  # from OpenAlex or the page, if known


@dataclass
class PageFound:
    page: TextDocument


@dataclass
class Unusable:
    code: str
    metadata: SourceMetadata


def doi_in_link(link: str) -> str | None:
    match = _DOI_LINK.match(unquote(link.strip()))
    return match.group(1).rstrip(".,;)").lower() if match else None


def arxiv_id(link: str) -> str | None:
    match = _ARXIV.match(link.strip())
    return match.group(1) if match else None


def _try_pdf(client: httpx.Client, url: str, resolve: Resolver) -> Fetched | None:
    """The PDF at ``url``, or None if it isn't a reachable PDF (no error: a fallback)."""
    try:
        fetched = fetch(client, url, resolve=resolve)
    except FetchError:
        return None
    return fetched if fetched.status == 200 and fetched.is_pdf else None


def _status_code(status: int) -> str:
    if status == 401:
        return "login_required"
    if status in _BLOCKED_STATUSES:
        return "blocked"
    return "fetch_failed"


def intake_url(
    client: httpx.Client, metadata: MetadataClient, link: str, resolve: Resolver
) -> PdfFound | PageFound | Unusable:
    known: SourceMetadata | None = None
    candidates: list[str] = []
    paper = arxiv_id(link)
    doi = doi_in_link(link) or (f"10.48550/arxiv.{paper}" if paper else None)
    if paper:
        candidates.append(f"https://arxiv.org/pdf/{paper}")
    if doi:
        work = metadata.openalex_work(doi)
        if work:
            known = parse_openalex(work).model_copy(update={"doi": openalex_doi(work) or doi})
            pdf_url = open_access_pdf(work)
            if pdf_url:
                candidates.insert(0, pdf_url)
        else:
            found = metadata.lookup(doi)
            known = found.model_copy(update={"doi": doi}) if found else None
    for candidate in dict.fromkeys(candidates):
        pdf = _try_pdf(client, candidate, resolve)
        if pdf is not None:
            return PdfFound(pdf.body, candidate, known)

    # A bare DOI ("doi:10.x/y") is visited through doi.org; anything else as given, so the
    # SSRF guard refuses other schemes (file:, ftp:) as unsafe_url.
    is_http = link.lower().startswith(("http://", "https://"))
    page_url = f"https://doi.org/{doi}" if doi and not is_http else link
    fallback = (known or SourceMetadata()).model_copy(update={"url": link})
    try:
        fetched = fetch(client, page_url, resolve=resolve)
    except FetchError as exc:
        return Unusable(exc.code, fallback)
    if fetched.status == 200 and fetched.is_pdf:
        return PdfFound(fetched.body, fetched.url, known)
    if fetched.status != 200:
        return Unusable(_status_code(fetched.status), fallback)

    html = decode_file(fetched.body)
    page = parse_page(html, fetched.url)
    page_doi, page_pdf = scholarly_links(html, fetched.url)
    if page_doi and not known:
        found = metadata.lookup(page_doi)
        known = found.model_copy(update={"doi": page_doi}) if found else None
    if page_pdf:
        pdf = _try_pdf(client, page_pdf, resolve)
        if pdf is not None:
            return PdfFound(pdf.body, page_pdf, merge(page.metadata, known))
    page.metadata = merge(page.metadata, known).model_copy(
        update={"url": link, "doi": (known.doi if known else None) or page_doi}
    )
    if page.body_chars < MIN_TEXT_CHARS:
        return Unusable(unreadable_reason(html, page.text, fetched.status), page.metadata)
    return PageFound(page)


def abstract_document(metadata: SourceMetadata) -> TextDocument:
    sections = (
        [DocSection("abstract", "Abstract", [metadata.abstract])] if metadata.abstract else []
    )
    return TextDocument(sections, metadata)


def intake_discovered(
    client: httpx.Client, work: dict[str, Any], pdf_url: str | None, resolve: Resolver
) -> PdfFound | TextDocument:
    """The paper's PDF if ``pdf_url`` gives one, otherwise its abstract."""
    known = parse_openalex(work).model_copy(update={"doi": openalex_doi(work)})
    if pdf_url:
        pdf = _try_pdf(client, pdf_url, resolve)
        if pdf is not None:
            return PdfFound(pdf.body, pdf_url, known)
    return abstract_document(known)
