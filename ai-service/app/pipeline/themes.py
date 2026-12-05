"""Group sources into themes and name them (spec 6.3 "Cluster", brief B3, contract 6.3).

1. Each source vector is L2-normalised, so euclidean distance ranks pairs as cosine does.
2. With 8 or more sources, HDBSCAN (``min_cluster_size=2``); its noise points become
   ``unclustered``. If it finds fewer than 2 or more than 6 groups, or with fewer than 8
   sources, k-means with k = 2-6 by the best silhouette score instead (no noise).
3. A source's score is the cosine similarity of its vector to its theme's centre.
4. One LLM call names every theme from the samples of its 3 most typical sources. Names
   longer than 6 words, or missing, get one retry; after that a long name is cut to 6
   words and a missing one becomes "Theme n" in the output language.
"""

from __future__ import annotations

import re
from collections.abc import Sequence
from dataclasses import dataclass, field

import numpy as np
from pydantic import BaseModel, ConfigDict, Field

from app.llm.router import LLMRouter, ProviderUnavailable
from app.pipeline.cluster import Labels, Matrix, hdbscan, kmeans, silhouette_score
from app.prompts import LANGUAGE_NAMES, excerpt, load_prompt
from app.schemas.extract import Language
from app.schemas.jobs import UsageRecord

HDBSCAN_MIN_SOURCES = 8
MIN_THEMES = 2
MAX_THEMES = 6
MAX_NAME_WORDS = 6
NAMING_SAMPLES = 3
SAMPLE_CHARS = 1_200  # 6 themes x 3 samples stays near 22k characters
MAX_DESCRIPTION_CHARS = 300
MAX_OUTPUT_TOKENS = 2048
_FALLBACK_NAME: dict[Language, str] = {"en": "Theme {n}", "fr": "Thème {n}", "es": "Tema {n}"}
_DASHES = "-\N{EN DASH}\N{EM DASH}"
_TRIM = " \t\"'“”«»‘’.:;," + _DASHES
_LABEL = re.compile(r"^(?:theme|th[eè]me|tema|cluster)\s*\d*\s*[:.\-" + _DASHES[1:] + r"]\s*", re.I)


@dataclass(frozen=True)
class SourceInput:
    source_id: int
    vector: Sequence[float]
    samples: Sequence[str]


@dataclass(frozen=True)
class Group:
    members: list[int]  # positions in the input, most typical first
    scores: list[float]


@dataclass
class Grouping:
    groups: list[Group]
    noise: list[int]
    method: str  # "hdbscan", "kmeans" or "single"


@dataclass
class NamedTheme:
    name: str
    description: str


@dataclass
class NamingResult:
    themes: list[NamedTheme]
    usage: list[UsageRecord] = field(default_factory=list)


# ---------------------------------------------------------------- grouping


def _normalise(vectors: Sequence[Sequence[float]]) -> Matrix:
    x = np.asarray(vectors, dtype=np.float64)
    norms = np.linalg.norm(x, axis=1, keepdims=True)
    result: Matrix = x / np.where(norms == 0, 1.0, norms)
    return result


def _best_kmeans(x: Matrix) -> Labels | None:
    """k-means labels with the best silhouette for k = 2..6, or None if none is usable."""
    n = len(x)
    if n == MIN_THEMES:
        return np.arange(n, dtype=np.int64)  # two sources: one theme each
    best: tuple[float, Labels] | None = None
    for k in range(MIN_THEMES, min(MAX_THEMES, n - 1) + 1):
        labels, _ = kmeans(x, k)
        if len(np.unique(labels)) != k:
            continue  # duplicate vectors: fewer distinct groups than k
        score = silhouette_score(x, labels)
        if best is None or score > best[0] + 1e-12:
            best = (score, labels)
    return None if best is None else best[1]


def group_sources(vectors: Sequence[Sequence[float]]) -> Grouping:
    """Themes as positions into ``vectors``, largest theme first."""
    x = _normalise(vectors)
    labels: Labels | None = None
    method = "kmeans"
    if len(x) >= HDBSCAN_MIN_SOURCES:
        found = hdbscan(x, min_cluster_size=2)
        if MIN_THEMES <= len(set(found.tolist()) - {-1}) <= MAX_THEMES:
            labels, method = found, "hdbscan"
    if labels is None:
        labels = _best_kmeans(x)
    if labels is None:  # every vector the same: nothing to tell apart
        labels, method = np.zeros(len(x), dtype=np.int64), "single"

    groups: list[Group] = []
    for name in sorted(set(labels.tolist()) - {-1}):
        members = [i for i in range(len(x)) if labels[i] == name]
        centre = x[members].mean(axis=0)
        centre /= max(float(np.linalg.norm(centre)), 1e-12)
        scores = [round(min(max(float(x[i] @ centre), 0.0), 1.0), 4) for i in members]
        order = sorted(range(len(members)), key=lambda j: (-scores[j], members[j]))
        groups.append(Group([members[j] for j in order], [scores[j] for j in order]))
    groups.sort(key=lambda g: (-len(g.members), -sum(g.scores) / len(g.scores), g.members[0]))
    noise = [i for i in range(len(x)) if labels[i] == -1]
    return Grouping(groups, noise, method)


# ---------------------------------------------------------------- naming


class _ThemeName(BaseModel):
    model_config = ConfigDict(extra="ignore")

    theme: int
    name: str = ""
    description: str = ""


class ThemesReply(BaseModel):
    model_config = ConfigDict(extra="ignore")

    themes: list[_ThemeName] = Field(default_factory=list)


def naming_samples(group: Group, sources: Sequence[SourceInput]) -> list[str]:
    """Up to 3 samples: the best sample of each of the most typical sources first."""
    chosen: list[str] = []
    depth = 0
    while len(chosen) < NAMING_SAMPLES:
        added = False
        for position in group.members:
            samples = sources[position].samples
            if depth < len(samples):
                chosen.append(samples[depth])
                added = True
                if len(chosen) == NAMING_SAMPLES:
                    break
        if not added:
            break
        depth += 1
    return chosen


def clean_name(name: str) -> str:
    text = " ".join(name.split()).strip(_TRIM)
    return _LABEL.sub("", text)


def clean_description(text: str) -> str:
    return " ".join(text.split())[:MAX_DESCRIPTION_CHARS]


def _valid(item: _ThemeName | None) -> bool:
    if item is None:
        return False
    name = clean_name(item.name)
    short = len(name.split()) <= MAX_NAME_WORDS
    return bool(name) and short and bool(clean_description(item.description))


def _by_number(reply: ThemesReply, count: int) -> dict[int, _ThemeName]:
    out: dict[int, _ThemeName] = {}
    for item in reply.themes:
        if 1 <= item.theme <= count and item.theme not in out:
            out[item.theme] = item
    return out


def _user_message(samples: Sequence[Sequence[str]], language: Language) -> str:
    parts = [f"Output language: {LANGUAGE_NAMES[language]}.", f"Themes: {len(samples)}.", ""]
    for number, texts in enumerate(samples, start=1):
        parts.append(f'<theme number="{number}">')
        parts.extend(excerpt(text[:SAMPLE_CHARS], sample=i + 1) for i, text in enumerate(texts))
        parts.append("</theme>")
    return "\n".join(parts)


def _retry_message(first: str, problems: Sequence[str]) -> str:
    return (
        first
        + "\n\nYour previous answer had problems: "
        + "; ".join(problems)
        + f". Give every theme a name of at most {MAX_NAME_WORDS} words and a one-sentence"
        " description."
    )


def name_themes(
    router: LLMRouter, samples: Sequence[Sequence[str]], language: Language
) -> NamingResult:
    """A name and description per theme, in order. Raises ``ProviderUnavailable`` if the
    first call finds no provider."""
    prompt = load_prompt("themes")
    user = _user_message(samples, language)
    first = router.generate(prompt.text, user, ThemesReply, MAX_OUTPUT_TOKENS)
    usage = list(first.usage)
    answers = _by_number(first.value, len(samples))

    problems = []
    for number in range(1, len(samples) + 1):
        item = answers.get(number)
        if item is None:
            problems.append(f"theme {number} is missing")
        elif not _valid(item):
            problems.append(
                f"theme {number} has a name over {MAX_NAME_WORDS} words or no description"
            )
    if problems:
        try:
            retry = router.generate(
                prompt.text, _retry_message(user, problems), ThemesReply, MAX_OUTPUT_TOKENS
            )
        except ProviderUnavailable as exc:
            usage.extend(exc.usage)
        else:
            usage.extend(retry.usage)
            for number, item in _by_number(retry.value, len(samples)).items():
                if not _valid(answers.get(number)) and (_valid(item) or number not in answers):
                    answers[number] = item

    themes: list[NamedTheme] = []
    for number in range(1, len(samples) + 1):
        item = answers.get(number)
        name = clean_name(item.name) if item else ""
        words = name.split()[:MAX_NAME_WORDS]
        name = " ".join(words).strip(_TRIM) or _FALLBACK_NAME[language].format(n=number)
        description = clean_description(item.description) if item else ""
        themes.append(NamedTheme(name, description))
    return NamingResult(themes, usage)
