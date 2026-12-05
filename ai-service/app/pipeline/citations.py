"""Which sources in a project cite each other (contract 6.6 ``citation_analysis``, F13).

A reference matches another source in the project:

1. by DOI (``match_method: "doi"``, confidence 1.0), otherwise
2. by title (``"title"``): rapidfuzz ``token_sort_ratio`` of the normalised titles is at
   least 90 and, when both years are known, they are at most 1 apart. Confidence is
   the ratio / 100. The reference's title is the one PHP sent, or guessed from its raw
   text (``guess_reference_title``). When no title can be found, a source title of 5 or
   more words appearing whole in the reference's raw text counts, with confidence 0.9.

A source never cites itself, and each (citing, cited) pair gives one edge: the first
matching reference. The graph (networkx) gives each source its in-degree (citations
from inside the project) and betweenness (how much it bridges others; normalised 0-1).
No LLM calls.
"""

from __future__ import annotations

import re
import unicodedata
from collections.abc import Sequence
from dataclasses import dataclass
from typing import Literal

from rapidfuzz import fuzz

from app.pipeline.extract import guess_reference_title

MIN_TITLE_RATIO = 90.0
MAX_YEAR_GAP = 1
MIN_CONTAINED_WORDS = 5
CONTAINED_CONFIDENCE = 0.9
_NOT_WORD = re.compile(r"[^\w]+")
_DOI_PREFIX = re.compile(r"^(?:https?://(?:dx\.)?doi\.org/|doi:\s*)", re.IGNORECASE)


@dataclass(frozen=True)
class Ref:
    reference_id: int
    raw_text: str
    doi: str | None
    title: str | None
    year: int | None


@dataclass(frozen=True)
class Work:
    source_id: int
    doi: str | None
    title: str | None
    year: int | None
    references: Sequence[Ref]


@dataclass(frozen=True)
class Edge:
    citing_source_id: int
    cited_source_id: int
    reference_id: int
    match_method: Literal["doi", "title"]
    confidence: float


@dataclass(frozen=True)
class Metric:
    source_id: int
    in_degree: int
    betweenness: float


def normalise_title(text: str) -> str:
    """Lower case, accents and punctuation removed, single spaces."""
    decomposed = unicodedata.normalize("NFKD", text)
    plain = "".join(c for c in decomposed if not unicodedata.combining(c))
    return " ".join(_NOT_WORD.sub(" ", plain.casefold()).replace("_", " ").split())


def normalise_doi(doi: str | None) -> str | None:
    if not doi:
        return None
    clean = _DOI_PREFIX.sub("", doi.strip()).rstrip(".,;").lower()
    return clean if clean.startswith("10.") else None


def _years_agree(a: int | None, b: int | None) -> bool:
    return a is None or b is None or abs(a - b) <= MAX_YEAR_GAP


@dataclass(frozen=True)
class _Target:
    source_id: int
    title: str  # normalised
    year: int | None


def _title_match(ref: Ref, targets: Sequence[_Target], citing: int) -> tuple[int, float] | None:
    """(cited source id, confidence) of the best title match, if any."""
    title = ref.title or guess_reference_title(ref.raw_text)
    wanted = normalise_title(title) if title else ""
    raw = f" {normalise_title(ref.raw_text)} " if not wanted else ""
    best: tuple[float, int] | None = None
    for target in targets:
        if target.source_id == citing or not _years_agree(ref.year, target.year):
            continue
        if wanted:
            score = fuzz.token_sort_ratio(wanted, target.title)
            confidence = score / 100
        elif len(target.title.split()) >= MIN_CONTAINED_WORDS and f" {target.title} " in raw:
            score, confidence = MIN_TITLE_RATIO, CONTAINED_CONFIDENCE
        else:
            continue
        if score >= MIN_TITLE_RATIO and (best is None or confidence > best[0]):
            best = (confidence, target.source_id)
    return (best[1], round(best[0], 4)) if best else None


def match_references(works: Sequence[Work]) -> list[Edge]:
    by_doi: dict[str, int] = {}
    for work in works:
        doi = normalise_doi(work.doi)
        if doi and doi not in by_doi:
            by_doi[doi] = work.source_id
    targets = [
        _Target(w.source_id, normalise_title(w.title), w.year)
        for w in works
        if w.title and normalise_title(w.title)
    ]
    edges: list[Edge] = []
    linked: set[tuple[int, int]] = set()
    for work in works:
        for ref in work.references:
            cited = by_doi.get(normalise_doi(ref.doi) or "")
            if cited is not None and cited != work.source_id:
                found: tuple[int, float, Literal["doi", "title"]] | None = (cited, 1.0, "doi")
            else:
                match = _title_match(ref, targets, work.source_id)
                found = (match[0], match[1], "title") if match else None
            if found is None or (work.source_id, found[0]) in linked:
                continue
            linked.add((work.source_id, found[0]))
            edges.append(Edge(work.source_id, found[0], ref.reference_id, found[2], found[1]))
    return edges


def graph_metrics(source_ids: Sequence[int], edges: Sequence[Edge]) -> list[Metric]:
    import networkx as nx  # type: ignore[import-untyped]  # imported here: only this job needs it

    graph = nx.DiGraph()
    graph.add_nodes_from(source_ids)
    graph.add_edges_from((e.citing_source_id, e.cited_source_id) for e in edges)
    betweenness = nx.betweenness_centrality(graph, normalized=True)
    return [
        Metric(sid, int(graph.in_degree(sid)), round(float(betweenness.get(sid, 0.0)), 4))
        for sid in source_ids
    ]
