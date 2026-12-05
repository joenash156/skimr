"""Turn a fetched web page into text, sections and metadata (spec 6.2 ``url``, brief B4).

trafilatura finds the main text and drops menus, banners, comments and footers. Its XML
output keeps headings, paragraphs, lists and tables apart, so the page's own headings
become sections (a heading naming a known section, like "Methodology", gets that kind;
any other heading starts a ``body`` section). Tables become one line per row.

Fewer than 500 characters of main text means the page can't be used (spec 6.2). Why is
guessed from the page and the HTTP status: ``login_required`` (sign-in or subscription
wall), ``js_required`` (an app shell that needs JavaScript), ``blocked`` (a bot check or
refusal), otherwise ``too_short``.
"""

from __future__ import annotations

import json
import re
from typing import Any
from urllib.parse import urljoin

import trafilatura
from lxml import etree  # type: ignore[import-untyped]
from lxml import html as lxml_html

from app.pipeline.extract import detect_language, find_doi, heading_kind
from app.pipeline.intake.document import DocSection, TextDocument
from app.pipeline.metadata import split_name
from app.pipeline.textnorm import clean_line
from app.schemas.extract import Language, SourceMetadata, WorkType

MIN_TEXT_CHARS = 500
_LOGIN = re.compile(
    r"\b(?:sign in|log in|login|subscribe|subscriber|subscription|members only|paywall"
    r"|create (?:a free )?account|se connecter|connectez-vous|abonnez-vous|s'abonner|abonn[ée]s?"
    r"|iniciar sesi[oó]n|inicia sesi[oó]n|suscr[ií]bete|suscripci[oó]n|suscriptores)\b",
    re.IGNORECASE,
)
_JAVASCRIPT = re.compile(
    r"\b(?:enable javascript|javascript is (?:required|disabled)|requires javascript"
    r"|activez javascript|activer javascript|habilita javascript|activa javascript)\b",
    re.IGNORECASE,
)
_BLOCKED = re.compile(
    r"\b(?:access denied|are you a robot|captcha|checking your browser|unusual traffic"
    r"|request blocked|forbidden|acc[eè]s refus[ée]|acceso denegado)\b",
    re.IGNORECASE,
)
_BLOCKED_STATUSES = {402, 403, 429, 451, 503}
_NOT_NAMES = re.compile(r"\b(?:staff|team|editor|editorial|admin|reporter|desk|newsroom)\b", re.I)
_NAME_SPLIT = re.compile(r"\s*(?:;|,|\band\b|\bet\b|\by\b|&)\s*", re.IGNORECASE)
_LD_TYPES: dict[str, WorkType] = {
    "report": "report",
    "scholarlyarticle": "journal_article",
    "medicalscholarlyarticle": "journal_article",
    "thesis": "thesis",
    "book": "book",
    "chapter": "chapter",
}


# ---------------------------------------------------------------- text


def _node_text(node: Any) -> str:
    return clean_line(" ".join(node.itertext()))


def _block_lines(node: Any) -> list[str]:
    """The lines a block element contributes: a paragraph, list items or table rows."""
    tag = node.tag
    if tag == "list":
        return [f"- {t}" for item in node.iter("item") if (t := _node_text(item))]
    if tag == "table":
        rows = []
        for row in node.iter("row"):
            cells = [_node_text(cell) for cell in row.iter("cell")]
            if any(cells):
                rows.append(" | ".join(cells))
        return ["\n".join(rows)] if rows else []
    text = _node_text(node)
    return [text] if text else []


def _sections(xml: str, title: str | None) -> list[DocSection]:
    root = etree.fromstring(xml.encode("utf-8"))
    main = root.find("main")
    sections = [DocSection("body", "")]
    if main is None:
        return sections
    folded_title = clean_line(title or "").casefold()
    for node in main:
        if node.tag == "head":
            heading = _node_text(node)
            if not heading or heading.casefold() == folded_title:
                continue  # the page title is metadata, not a section
            sections.append(DocSection(heading_kind(heading) or "body", heading[:200]))
            continue
        sections[-1].paragraphs.extend(_block_lines(node))
    return sections


# ---------------------------------------------------------------- metadata


def _tree(html: str) -> Any:
    try:
        return lxml_html.fromstring(html)
    except (etree.ParserError, ValueError):
        return None


def _json_ld(html: str) -> list[dict[str, Any]]:
    tree = _tree(html)
    if tree is None:
        return []
    found: list[dict[str, Any]] = []
    for script in tree.xpath('//script[@type="application/ld+json"]'):
        try:
            data = json.loads(script.text_content())
        except ValueError:
            continue
        for item in data if isinstance(data, list) else [data]:
            if not isinstance(item, dict):
                continue
            found.append(item)
            graph = item.get("@graph")
            if isinstance(graph, list):
                found.extend(g for g in graph if isinstance(g, dict))
    return found


def scholarly_links(html: str, base_url: str) -> tuple[str | None, str | None]:
    """(DOI, PDF URL) from a journal page's Highwire/Dublin Core meta tags, if any."""
    tree = _tree(html)
    if tree is None:
        return None, None

    def meta(*names: str) -> str | None:
        for name in names:
            for value in tree.xpath(
                f'//meta[translate(@name, "ABCDEFGHIJKLMNOPQRSTUVWXYZ", '
                f'"abcdefghijklmnopqrstuvwxyz")="{name}"]/@content'
            ):
                if str(value).strip():
                    return str(value).strip()
        return None

    raw_doi = meta("citation_doi", "dc.identifier", "prism.doi")
    doi = find_doi(raw_doi) if raw_doi else None
    doi = doi.lower() if doi else None
    pdf = meta("citation_pdf_url")
    return doi, urljoin(base_url, pdf) if pdf else None


def _work_type(page_type: str | None, ld: list[dict[str, Any]]) -> WorkType:
    for item in ld:
        types = item.get("@type")
        for name in types if isinstance(types, list) else [types]:
            if isinstance(name, str) and name.lower() in _LD_TYPES:
                return _LD_TYPES[name.lower()]
    if page_type and page_type.lower() in _LD_TYPES:
        return _LD_TYPES[page_type.lower()]
    return "web_page"


def _authors(raw: str | None) -> list[Any]:
    names = [n.strip() for n in _NAME_SPLIT.split(raw or "") if n.strip()]
    return [split_name(n) for n in names if not _NOT_NAMES.search(n)][:50]


def _html_language(html: str) -> Language | None:
    match = re.search(r"<html[^>]*\blang=[\"']?([a-zA-Z]{2})", html[:4000])
    lang = match.group(1).lower() if match else None
    return lang if lang in ("en", "fr", "es") else None  # type: ignore[return-value]


def page_metadata(html: str, url: str) -> SourceMetadata:
    meta = trafilatura.extract_metadata(html, default_url=url)
    ld = _json_ld(html)
    date = getattr(meta, "date", None) if meta else None
    year = int(date[:4]) if date and re.match(r"^\d{4}", date) else None
    return SourceMetadata(
        title=clean_line(meta.title)[:500] if meta and meta.title else None,
        authors=_authors(meta.author if meta else None),
        year=year,
        url=url,
        site_name=clean_line(meta.sitename)[:200] if meta and meta.sitename else None,
        published_date=date,
        work_type=_work_type(getattr(meta, "pagetype", None) if meta else None, ld),
        language=_html_language(html),
    )


# ---------------------------------------------------------------- entry points


def parse_page(html: str, url: str) -> TextDocument:
    metadata = page_metadata(html, url)
    xml = trafilatura.extract(
        html,
        url=url,
        output_format="xml",
        include_comments=False,
        include_tables=True,
        include_images=False,
        include_links=False,
    )
    sections = _sections(xml, metadata.title) if xml else [DocSection("body", "")]
    page = TextDocument(sections, metadata)
    page.metadata = metadata.model_copy(
        update={"language": detect_language(page.text) or metadata.language}
    )
    return page


def unreadable_reason(html: str, text: str, status: int) -> str:
    """Why a page gave under 500 characters: login_required, js_required, blocked or too_short."""
    if status == 401:
        return "login_required"
    visible = _visible_text(html)
    if status in _BLOCKED_STATUSES or _BLOCKED.search(visible[:5000]):
        return "blocked" if not _LOGIN.search(text) else "login_required"
    if _LOGIN.search(text) or _LOGIN.search(visible[:5000]) or 'type="password"' in html:
        return "login_required"
    if _JAVASCRIPT.search(visible) or _app_shell(html, visible):
        return "js_required"
    return "too_short"


def _visible_text(html: str) -> str:
    tree = _tree(html)
    if tree is None:
        return ""
    for bad in tree.xpath("//script|//style|//template"):
        bad.drop_tree()
    return clean_line(tree.text_content())


def _app_shell(html: str, visible: str) -> bool:
    scripts = len(re.findall(r"<script\b", html, re.IGNORECASE))
    return scripts >= 1 and len(visible) < 200
