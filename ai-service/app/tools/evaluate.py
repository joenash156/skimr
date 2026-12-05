"""B6 evaluation: run sample projects end to end with the real LLMs, and score OCR.

Usage (inside the Docker image, which has Tesseract and the embedding model; see
``docs/ai-evaluation.md`` for the full ``docker run`` lines)::

    python -m app.tools.evaluate run --fixtures tests/fixtures --out eval-out
    python -m app.tools.evaluate score eval-out/*/review.csv
    python -m app.tools.evaluate ocr --fixtures tests/fixtures
    python -m app.tools.evaluate coldstart https://<service>.onrender.com

``run`` sends each sample project through the real job handlers, in the order PHP will:
``extract_source`` for every source, then ``cluster_project``, ``synthesize`` and
``gap_report``. The fixture files are served from a fake host inside the HTTP client,
so the pipeline runs unchanged (download, SSRF guard, Cloudinary upload) without a
server; metadata lookups (OpenAlex, Crossref) and the LLMs are real. It then picks 20
random findings per project and writes ``review.md`` (to read) and ``review.csv`` (to
mark ``exact`` and ``relevant`` with y/n). ``score`` adds the marks up.

API keys come from ``ai-service/.env`` or the environment, as for the service, and are
never printed.
"""

from __future__ import annotations

import argparse
import csv
import json
import math
import mimetypes
import random
import re
import sys
import time
from collections import Counter
from collections.abc import Callable, Iterable, Sequence
from dataclasses import dataclass, field
from pathlib import Path
from typing import Any, Literal

import httpx

from app.jobs.handlers import build_handlers
from app.jobs.runner import Handler, JobContext, JobFailure
from app.jobs.store import JobStore
from app.llm.base import ImagePart, LLMReply, Provider, ProviderError
from app.llm.router import LLMRouter
from app.pipeline.evidence import normalize, verify
from app.pipeline.intake.images import LOW_CONFIDENCE
from app.pipeline.intake.ssrf import Resolver, system_resolver
from app.schemas.extract import Language
from app.schemas.jobs import UsageRecord

FILES_HOST = "fixtures.skimr.test"  # signed-file URLs (PDFs, photos)
PAGES_HOST = "pages.example.org"  # web pages, fetched through the SSRF guard
EVAL_IP = "93.184.216.34"  # what the fake hosts "resolve" to: public, so the guard allows it
UPLOAD_PARAMS = {
    "url": "https://api.cloudinary.com/v1_1/skimr-eval/raw/upload",
    "fields": {"api_key": "eval", "timestamp": "0", "signature": "eval"},
}
SAMPLE_SIZE = 20
SEED = 6
MAX_THEME_CHUNKS = 12  # synthesize: at most 12 chunks per theme (contract 6.4)
MAX_SAMPLES = 5  # cluster_project: at most 5 sample chunks per source (contract 6.3)
PASTED_PAGES = 4  # the "pasted text" source is the first pages of a PDF
TARGET_SCORE = 0.95
PACE_SECONDS = 7.0  # Gemini's free tier allows about 10 calls a minute
RATE_LIMIT_WAIT_SECONDS = 60.0
OVERLOAD_WAIT_SECONDS = 30.0  # times the attempt: 30, 60, 90 ... ("high demand" passes)
MAX_RETRIES = 5

SourceKind = Literal["pdf", "url", "text", "images"]


# ---------------------------------------------------------------- sample projects


@dataclass(frozen=True)
class SourceSpec:
    kind: SourceKind
    paths: tuple[str, ...]  # relative to the fixtures folder
    language: Language
    title: str | None = None  # text and images sources


@dataclass(frozen=True)
class Project:
    name: str
    language: Language
    research_question: str
    sources: tuple[SourceSpec, ...]


def _pdf(name: str) -> SourceSpec:
    language: Language = "fr" if "-fr-" in name else "es" if "-es-" in name else "en"
    return SourceSpec("pdf", (f"pdfs/{name}",), language)


PROJECTS: tuple[Project, ...] = (
    Project(
        name="en-pdfs",
        language="en",
        research_question=(
            "What helps and what holds back technology adoption in small and "
            "medium-sized enterprises?"
        ),
        sources=(
            _pdf("01-en-survey-social-media-sme-performance.pdf"),
            _pdf("02-en-survey-fintech-sme-financing.pdf"),
            _pdf("03-en-qualitative-ecommerce-skills-smes.pdf"),
            _pdf("04-en-qualitative-ai-integration-smes.pdf"),
            _pdf("05-en-mixed-small-micro-enterprises-ethiopia.pdf"),
            _pdf("10-en-scanned-sustainability-barriers-smes.pdf"),
        ),
    ),
    Project(
        name="fr-es",
        language="fr",
        research_question=(
            "Comment les PME adoptent-elles les technologies numériques, et avec quels effets ?"
        ),
        sources=(
            _pdf("06-fr-survey-identites-dirigeants-pme-tunisie.pdf"),
            _pdf("07-fr-survey-nouvelles-technologies-pme-1987.pdf"),
            _pdf("08-es-mixed-transformacion-digital-mipymes.pdf"),
            _pdf("09-es-survey-marketing-digital-mipymes.pdf"),
        ),
    ),
    Project(
        name="mixed",
        language="en",
        research_question="What barriers do small firms face when they adopt digital tools?",
        sources=(
            _pdf("03-en-qualitative-ecommerce-skills-smes.pdf"),
            _pdf("10-en-scanned-sustainability-barriers-smes.pdf"),
            SourceSpec("url", ("web/article.html",), "en"),
            SourceSpec("url", ("web/report.html",), "en"),
            SourceSpec("url", ("web/blog.html",), "en"),
            SourceSpec(
                "text",
                ("pdfs/05-en-mixed-small-micro-enterprises-ethiopia.pdf",),
                "en",
                title="Performance and challenges of small and micro enterprises (pasted)",
            ),
            SourceSpec(
                "images",
                ("images/good-light/sheet-1.jpg",),
                "en",
                title="Navigating the AI landscape in SMEs (photographed page)",
            ),
        ),
    ),
)


# ---------------------------------------------------------------- fake hosts


class FixtureTransport(httpx.BaseTransport):
    """Serves fixture files on the fake hosts and fakes Cloudinary; the rest goes to ``real``.

    The SSRF guard connects to the checked IP address and sends the name in the Host
    header, so the Host header decides which host a request is for.
    """

    def __init__(self, root: Path, real: httpx.BaseTransport) -> None:
        self.root = root.resolve()
        self.real = real
        self.uploads = 0

    def handle_request(self, request: httpx.Request) -> httpx.Response:
        host = request.headers.get("host", request.url.host).split(":", 1)[0].lower()
        if host in {FILES_HOST, PAGES_HOST}:
            return self._file(request)
        if host == "api.cloudinary.com":
            self.uploads += 1
            body = json.dumps({"public_id": f"skimr-eval/upload-{self.uploads}"}).encode()
            return httpx.Response(
                200, content=body, headers={"content-type": "application/json"}, request=request
            )
        return self.real.handle_request(request)

    def _file(self, request: httpx.Request) -> httpx.Response:
        path = (self.root / request.url.path.lstrip("/")).resolve()
        if not path.is_relative_to(self.root) or not path.is_file():
            return httpx.Response(404, request=request)
        media = mimetypes.guess_type(path.name)[0] or "application/octet-stream"
        return httpx.Response(
            200, content=path.read_bytes(), headers={"content-type": media}, request=request
        )

    def close(self) -> None:
        self.real.close()


def eval_resolver(host: str, port: int) -> list[str]:
    if host in {FILES_HOST, PAGES_HOST}:
        return [EVAL_IP]
    return system_resolver(host, port)


def source_payload(spec: SourceSpec, fixtures: Path) -> dict[str, Any]:
    """The ``extract_source`` payload PHP would send for ``spec``."""
    source: dict[str, Any]
    if spec.kind == "pdf":
        source = {"kind": "pdf", "file_url": f"https://{FILES_HOST}/{spec.paths[0]}"}
    elif spec.kind == "images":
        urls = [f"https://{FILES_HOST}/{p}" for p in spec.paths]
        source = {"kind": "images", "file_urls": urls, "title": spec.title}
    elif spec.kind == "url":
        source = {
            "kind": "url",
            "url": f"https://{PAGES_HOST}/{spec.paths[0]}",
            "upload_params": UPLOAD_PARAMS,
        }
    else:
        source = {
            "kind": "text",
            "title": spec.title or "Pasted text",
            "text": pasted_text(fixtures / spec.paths[0]),
        }
    return {
        "source_uuid": f"eval-{spec.paths[0]}",
        "language": spec.language,
        "ocr_fallback_allowed": True,
        "input": source,
    }


def pasted_text(pdf: Path) -> str:
    """What a user would paste: the text of the PDF's first pages."""
    from app.pipeline.extract import extract_pdf
    from app.pipeline.intake.pdf import read_pdf

    pages = extract_pdf(read_pdf(pdf.read_bytes())).pages[:PASTED_PAGES]
    return "\n\n".join(page.text for page in pages)


def missing_files(spec: SourceSpec, fixtures: Path) -> list[str]:
    return [p for p in spec.paths if not (fixtures / p).is_file()]


# ---------------------------------------------------------------- pacing


_RETRY_WAITS = {
    "rate_limited": RATE_LIMIT_WAIT_SECONDS,
    "server_error": OVERLOAD_WAIT_SECONDS,
    "timeout": OVERLOAD_WAIT_SECONDS,
}
_ESCALATES = {"server_error", "timeout"}


class LlmLog:
    """Every prompt and reply, one JSON line each, to see why quotes fail the check."""

    def __init__(self, path: Path | None) -> None:
        self.path = path
        self.project = ""

    def write(self, entry: dict[str, Any]) -> None:
        if self.path is None:
            return
        line = json.dumps({"project": self.project, **entry}, ensure_ascii=False)
        with self.path.open("a", encoding="utf-8") as handle:
            handle.write(line + "\n")


class PacedProvider:
    """A provider whose calls are spaced out, retried after a rate limit or an overload.

    Only for the evaluation: it runs many calls back to back on a free tier, and a rate
    limit says nothing about the quality of the answers being evaluated. (The service
    itself falls back to the next provider and PHP retries the job.)
    """

    def __init__(
        self,
        inner: Provider,
        gap: float,
        sleep: Callable[[float], None] = time.sleep,
        clock: Callable[[], float] = time.monotonic,
        log: LlmLog | None = None,
    ) -> None:
        self.inner = inner
        self.log = log or LlmLog(None)
        self.name = inner.name
        self.model = inner.model
        self.reads_images = getattr(inner, "reads_images", False)
        self.gap = gap
        self._sleep = sleep
        self._clock = clock
        self._last: float | None = None

    def generate_json(
        self,
        system: str,
        user: str,
        json_schema: dict[str, Any],
        max_tokens: int,
        image: ImagePart | None = None,
    ) -> LLMReply:
        for attempt in range(MAX_RETRIES + 1):
            if self._last is not None:
                wait = self._last + self.gap - self._clock()
                if wait > 0:
                    self._sleep(wait)
            try:
                if image is None:
                    reply = self.inner.generate_json(system, user, json_schema, max_tokens)
                else:
                    reply = self.inner.generate_json(system, user, json_schema, max_tokens, image)
            except ProviderError as exc:
                self.log.write(
                    {"prompt": system.split("\n", 1)[0], "user": user, "error": str(exc)}
                )
                pause = _RETRY_WAITS.get(exc.outcome)
                if pause is None or attempt == MAX_RETRIES:
                    self._last = self._clock()
                    raise
                if exc.outcome in _ESCALATES:
                    pause *= attempt + 1
                self._sleep(pause)
                self._last = None  # that wait was long enough
                continue
            self._last = self._clock()
            self.log.write({"prompt": system.split("\n", 1)[0], "user": user, "reply": reply.text})
            return reply
        raise AssertionError("unreachable")


class EvalRouter(LLMRouter):
    """The service's router without its circuit breaker. After 3 failures the breaker
    skips a provider for 5 minutes; with only Gemini, one overload spike then fails every
    job that follows, which says nothing about answer quality."""

    def is_open(self, name: str) -> bool:
        return False


# ---------------------------------------------------------------- running jobs


@dataclass
class JobRun:
    result: dict[str, Any] | None
    error: str | None
    seconds: float
    usage: list[UsageRecord]


def run_job(store: JobStore, handler: Handler, job_type: str, payload: dict[str, Any]) -> JobRun:
    """Run one job in this thread, as the job runner would."""
    job_id = store.create(job_type, {})
    store.start(job_id)
    started = time.perf_counter()
    result: dict[str, Any] | None = None
    error: str | None = None
    try:
        result = handler(payload, JobContext(job_id, store))
    except JobFailure as exc:
        error = f"{exc.code}: {exc.message}"
    except Exception as exc:  # one crash must not end the whole evaluation
        error = f"internal_error: {type(exc).__name__}: {exc}"
    seconds = round(time.perf_counter() - started, 1)
    view = store.view(job_id)
    usage = list(view.usage) if view is not None else []
    return JobRun(result, error, seconds, usage)


@dataclass
class SourceRun:
    source_id: int
    spec: SourceSpec
    job: JobRun
    chunks: dict[int, str] = field(default_factory=dict)  # ordinal -> text
    vectors: dict[int, list[float]] = field(default_factory=dict)
    kinds: dict[int, str] = field(default_factory=dict)  # ordinal -> section_kind

    @property
    def result(self) -> dict[str, Any]:
        return self.job.result or {}

    @property
    def ready(self) -> bool:
        return self.result.get("status") in {"ready", "abstract_only"} and bool(self.chunks)

    @property
    def title(self) -> str:
        title = (self.result.get("metadata") or {}).get("title")
        return str(title or self.spec.title or self.spec.paths[0])

    def chunk_id(self, ordinal: int) -> int:
        return self.source_id * 1000 + ordinal


@dataclass
class Finding:
    id: str
    kind: Literal["key_finding", "synthesis"]
    source_id: int
    source: str
    theme: str
    text: str
    quote: str
    chunk_text: str

    @property
    def verified(self) -> bool:
        return verify(self.quote, self.chunk_text)


@dataclass
class ProjectRun:
    project: Project
    sources: list[SourceRun]
    jobs: dict[str, JobRun] = field(default_factory=dict)
    findings: list[Finding] = field(default_factory=list)
    skipped: list[str] = field(default_factory=list)


def _mean(vectors: Sequence[Sequence[float]]) -> list[float]:
    total = [sum(column) for column in zip(*vectors, strict=True)]
    norm = math.sqrt(sum(x * x for x in total)) or 1.0
    return [x / norm for x in total]


def _cosine(a: Sequence[float], b: Sequence[float]) -> float:
    dot = sum(x * y for x, y in zip(a, b, strict=True))
    norm = math.sqrt(sum(x * x for x in a)) * math.sqrt(sum(y * y for y in b))
    return dot / norm if norm else 0.0


def closest(source: SourceRun, centre: Sequence[float]) -> list[int]:
    """The source's chunk ordinals, most similar to ``centre`` first."""
    return sorted(source.vectors, key=lambda o: -_cosine(source.vectors[o], centre))


def cluster_payload(project: Project, sources: Sequence[SourceRun]) -> dict[str, Any]:
    """PHP's side (contract 6.3): mean vector per source and its 5 closest chunks."""
    entries = []
    for source in sources:
        vector = _mean(list(source.vectors.values()))
        samples = [
            {"chunk_id": source.chunk_id(o), "text": source.chunks[o]}
            for o in closest(source, vector)[:MAX_SAMPLES]
        ]
        entries.append({"source_id": source.source_id, "vector": vector, "samples": samples})
    return {"language": project.language, "sources": entries}


# Where a source states its own results come first. Background (introduction, literature
# review), which reports other works' results, is used only when a source has no
# results-type chunk at all. Evaluation runs 2 and 3: every theme finding that quoted
# background was another paper's result.
SECTION_TIERS: dict[str, int] = {
    "abstract": 0,
    "results": 0,
    "discussion": 0,
    "conclusion": 0,
    "methods": 1,
    "body": 1,
    "other": 1,
    "introduction": 2,
    "literature_review": 2,
}
BACKGROUND_TIER = 2


def theme_chunks(
    members: Sequence[SourceRun], limit: int = MAX_THEME_CHUNKS
) -> list[tuple[SourceRun, int]]:
    """Up to ``limit`` chunks for one theme, taken in turn from each source so that no
    single paper fills the prompt. Within a source: results-type sections first (see
    ``SECTION_TIERS``), then closest to the theme's centre; background only if the
    source has no results-type chunk."""
    centre = _mean([_mean(list(s.vectors.values())) for s in members])

    def tier(source: SourceRun, ordinal: int) -> int:
        return SECTION_TIERS.get(source.kinds.get(ordinal, "other"), 1)

    def ordered(source: SourceRun) -> list[int]:
        ranked = sorted(closest(source, centre), key=lambda o: tier(source, o))
        if any(tier(source, o) == 0 for o in ranked):
            ranked = [o for o in ranked if tier(source, o) < BACKGROUND_TIER]
        return ranked

    queues = [[(s, o) for o in ordered(s)] for s in members]
    picked: list[tuple[SourceRun, int]] = []
    while len(picked) < limit and any(queues):
        for queue in queues:
            if queue and len(picked) < limit:
                picked.append(queue.pop(0))
    return picked


def gap_payload(
    project: Project,
    sources: Sequence[SourceRun],
    themes: Sequence[dict[str, Any]],
    findings: Sequence[tuple[int, str]],
) -> dict[str, Any]:
    methods = []
    for source in sources:
        found = source.result.get("methods") or {}
        if not found:
            continue
        methods.append(
            {
                "source_id": source.source_id,
                "design": found.get("design"),
                "sample_size": found.get("sample_size"),
                "countries": [c for c in found.get("countries") or [] if 2 <= len(c) <= 3],
                "period_start": found.get("period_start"),
                "period_end": found.get("period_end"),
                "population": (found.get("population") or None) and found["population"][:500],
            }
        )
    return {
        "language": project.language,
        "research_question": project.research_question,
        "methods": methods,
        "themes": [
            {"theme_id": i, "name": t["name"][:200], "source_ids": t["source_ids"]}
            for i, t in enumerate(themes, start=1)
        ],
        "findings": [
            {"finding_id": i, "source_id": sid, "text": text[:2000]}
            for i, (sid, text) in enumerate(findings[:300], start=1)
        ],
    }


Log = Callable[[str], None]


def run_project(
    handlers: dict[str, Handler], project: Project, fixtures: Path, log: Log = print
) -> ProjectRun:
    store = JobStore()
    run = extract_sources(store, handlers, project, fixtures, log)
    ready = [s for s in run.sources if s.ready]
    if len(ready) < 2:
        log(f"[{project.name}] fewer than 2 ready sources: no themes")
        return run
    return _theme_jobs(store, handlers, run, ready, log)


def extract_sources(
    store: JobStore,
    handlers: dict[str, Handler],
    project: Project,
    fixtures: Path,
    log: Log = print,
) -> ProjectRun:
    """``extract_source`` for each of the project's sources, and their key findings."""
    run = ProjectRun(project, [])
    for source_id, spec in enumerate(project.sources, start=1):
        missing = missing_files(spec, fixtures)
        if missing:
            run.skipped.append(f"{spec.kind} {', '.join(missing)}: file not there yet")
            log(f"[{project.name}] skipped {spec.kind} {spec.paths[0]}: file not there yet")
            continue
        job = run_job(
            store, handlers["extract_source"], "extract_source", source_payload(spec, fixtures)
        )
        source = SourceRun(source_id, spec, job)
        for chunk in source.result.get("chunks", []):
            source.chunks[chunk["ordinal"]] = chunk["text"]
            source.kinds[chunk["ordinal"]] = chunk["section_kind"]
            source.vectors[chunk["ordinal"]] = chunk.pop("embedding")
        run.sources.append(source)
        result = source.result
        log(
            f"[{project.name}] S{source_id} {spec.kind} {spec.paths[0]}: "
            f"{job.error or result.get('status')}, {len(source.chunks)} chunks, "
            f"methods {result.get('methods_status')}, {len(result.get('findings', []))} findings, "
            f"{job.seconds} s"
        )
        for index, item in enumerate(result.get("findings", []), start=1):
            run.findings.append(
                Finding(
                    id=f"S{source_id}-K{index}",
                    kind="key_finding",
                    source_id=source_id,
                    source=source.title,
                    theme="",
                    text=item["text"],
                    quote=item["quote"],
                    chunk_text=source.chunks.get(item["chunk_ordinal"], ""),
                )
            )
    return run


def _theme_jobs(
    store: JobStore,
    handlers: dict[str, Handler],
    run: ProjectRun,
    ready: list[SourceRun],
    log: Log,
) -> ProjectRun:
    """``cluster_project``, ``synthesize`` and ``gap_report`` on the ready sources."""
    project = run.project
    cluster = run_job(
        store, handlers["cluster_project"], "cluster_project", cluster_payload(project, ready)
    )
    run.jobs["cluster_project"] = cluster
    themes = (cluster.result or {}).get("themes", [])
    log(
        f"[{project.name}] cluster_project: {cluster.error or f'{len(themes)} themes'}, "
        f"{cluster.seconds} s"
    )
    if not themes:
        return run

    by_id = {s.source_id: s for s in ready}
    chunk_owner: dict[int, tuple[SourceRun, int]] = {}
    synth_themes = []
    for theme_id, theme in enumerate(themes, start=1):
        picked = theme_chunks([by_id[i] for i in theme["source_ids"]])
        chunks = []
        for source, ordinal in picked:
            chunk_owner[source.chunk_id(ordinal)] = (source, ordinal)
            work_type = (source.result.get("metadata") or {}).get("work_type") or "other"
            chunks.append(
                {
                    "chunk_id": source.chunk_id(ordinal),
                    "source_id": source.source_id,
                    "source_type": work_type,
                    "text": source.chunks[ordinal],
                }
            )
        synth_themes.append(
            {
                "theme_id": theme_id,
                "name": theme["name"][:200],
                "description": theme["description"][:1000],
                "chunks": chunks,
            }
        )
    synth = run_job(
        store,
        handlers["synthesize"],
        "synthesize",
        {
            "language": project.language,
            "research_question": project.research_question,
            "themes": synth_themes,
        },
    )
    run.jobs["synthesize"] = synth
    names = {t["theme_id"]: t["name"] for t in synth_themes}
    for theme in (synth.result or {}).get("themes", []):
        for index, item in enumerate(theme["findings"], start=1):
            source, ordinal = chunk_owner[item["chunk_id"]]
            run.findings.append(
                Finding(
                    id=f"T{theme['theme_id']}-F{index}",
                    kind="synthesis",
                    source_id=source.source_id,
                    source=source.title,
                    theme=names[theme["theme_id"]],
                    text=item["text"],
                    quote=item["quote"],
                    chunk_text=source.chunks[ordinal],
                )
            )
    log(
        f"[{project.name}] synthesize: {synth.error or 'ok'}, "
        f"{sum(1 for f in run.findings if f.kind == 'synthesis')} findings, "
        f"{(synth.result or {}).get('dropped_count', 0)} dropped, {synth.seconds} s"
    )

    for_gaps = [(f.source_id, f.text) for f in run.findings]
    gaps = run_job(
        store, handlers["gap_report"], "gap_report", gap_payload(project, ready, themes, for_gaps)
    )
    run.jobs["gap_report"] = gaps
    gap_count = len((gaps.result or {}).get("gaps", []))
    log(f"[{project.name}] gap_report: {gaps.error or f'{gap_count} gaps'}, {gaps.seconds} s")
    return run


# ---------------------------------------------------------------- output


def sample_findings(findings: Sequence[Finding], size: int, seed: int) -> list[Finding]:
    """``size`` findings chosen at random (repeatable with the same seed), in id order."""
    rng = random.Random(seed)  # noqa: S311  # sampling for review, not security
    chosen = rng.sample(list(findings), min(size, len(findings)))
    return sorted(chosen, key=lambda f: findings.index(f))


def usage_summary(records: Iterable[UsageRecord]) -> dict[str, dict[str, int]]:
    summary: dict[str, Counter[str]] = {}
    for r in records:
        row = summary.setdefault(r.provider, Counter())
        row["calls"] += 1
        row["tokens_in"] += r.tokens_in
        row["tokens_out"] += r.tokens_out
        row[f"outcome_{r.outcome}"] += 1
    return {name: dict(row) for name, row in summary.items()}


def run_summary(run: ProjectRun) -> dict[str, Any]:
    """Everything worth keeping from the run, without chunk texts or vectors."""

    def strip(result: dict[str, Any] | None) -> dict[str, Any] | None:
        if result is None:
            return None
        kept = {k: v for k, v in result.items() if k not in {"chunks", "references"}}
        if "ocr" in kept:
            kept["ocr"] = {
                **kept["ocr"],
                "pages": [
                    {k: v for k, v in p.items() if k != "text"} for p in kept["ocr"]["pages"]
                ],
            }
        kept["chunk_count"] = len(result.get("chunks", []))
        return kept

    all_usage = [u for s in run.sources for u in s.job.usage]
    all_usage += [u for j in run.jobs.values() for u in j.usage]
    return {
        "project": run.project.name,
        "language": run.project.language,
        "research_question": run.project.research_question,
        "skipped": run.skipped,
        "sources": [
            {
                "source_id": s.source_id,
                "kind": s.spec.kind,
                "files": list(s.spec.paths),
                "seconds": s.job.seconds,
                "error": s.job.error,
                "result": strip(s.job.result),
            }
            for s in run.sources
        ],
        "jobs": {
            name: {"seconds": j.seconds, "error": j.error, "result": j.result}
            for name, j in run.jobs.items()
        },
        "finding_count": len(run.findings),
        "unverified_quotes": [f.id for f in run.findings if not f.verified],
        "usage": usage_summary(all_usage),
        "total_seconds": round(
            sum(s.job.seconds for s in run.sources) + sum(j.seconds for j in run.jobs.values()), 1
        ),
    }


REVIEW_COLUMNS = [
    "id",
    "kind",
    "source",
    "theme",
    "finding",
    "quote",
    "quote_verified",
    "exact",
    "relevant",
    "note",
]


def write_review(run: ProjectRun, sample: Sequence[Finding], folder: Path) -> None:
    folder.mkdir(parents=True, exist_ok=True)
    project = run.project
    lines = [
        f"# Review: {project.name}",
        "",
        f"Research question: {project.research_question}",
        "",
        f"{len(sample)} of {len(run.findings)} findings, chosen at random. For each one, mark "
        "`exact` (the finding says what the quote says: nothing added, nothing overstated) and "
        "`relevant` (it matters for the theme or the research question) with y or n in "
        "`review.csv`.",
        "",
    ]
    for f in sample:
        where = f'theme "{f.theme}"' if f.theme else "key finding"
        lines += [
            f"## {f.id} ({where})",
            "",
            f"Source: {f.source}",
            "",
            f"**Finding:** {f.text}",
            "",
            f"> {f.quote}",
            "",
            f"Quote found verbatim in its chunk: {'yes' if f.verified else '**NO**'}",
            "",
            "<details><summary>Chunk</summary>",
            "",
            f.chunk_text,
            "",
            "</details>",
            "",
        ]
    (folder / "review.md").write_text("\n".join(lines), encoding="utf-8")
    with (folder / "review.csv").open("w", encoding="utf-8", newline="") as handle:
        writer = csv.writer(handle)
        writer.writerow(REVIEW_COLUMNS)
        for f in sample:
            writer.writerow(
                [
                    f.id,
                    f.kind,
                    f.source,
                    f.theme,
                    f.text,
                    f.quote,
                    "y" if f.verified else "n",
                    "",
                    "",
                    "",
                ]
            )
    (folder / "run.json").write_text(
        json.dumps(run_summary(run), indent=2, ensure_ascii=False), encoding="utf-8"
    )


def prepare_out(out: Path) -> None:
    """The output holds fixture text and model output: keep it out of git."""
    out.mkdir(parents=True, exist_ok=True)
    ignore = out / ".gitignore"
    if not ignore.exists():
        ignore.write_text("*\n", encoding="utf-8")


# ---------------------------------------------------------------- scoring


@dataclass
class Score:
    name: str
    reviewed: int
    exact: int
    relevant: int
    both: int
    unreviewed: int

    def rate(self, count: int) -> float:
        return count / self.reviewed if self.reviewed else 0.0


def _mark(value: str) -> bool | None:
    value = value.strip().lower()
    if value in {"y", "yes", "1", "true"}:
        return True
    if value in {"n", "no", "0", "false"}:
        return False
    return None


def score_file(path: Path) -> Score:
    with path.open(encoding="utf-8", newline="") as handle:
        rows = list(csv.DictReader(handle))
    score = Score(path.parent.name or path.stem, 0, 0, 0, 0, 0)
    for row in rows:
        exact, relevant = _mark(row.get("exact", "")), _mark(row.get("relevant", ""))
        if exact is None or relevant is None:
            score.unreviewed += 1
            continue
        score.reviewed += 1
        score.exact += exact
        score.relevant += relevant
        score.both += exact and relevant  # bools count as 0 or 1
    return score


def score_table(scores: Sequence[Score]) -> str:
    total = Score(
        "**All**",
        reviewed=sum(s.reviewed for s in scores),
        exact=sum(s.exact for s in scores),
        relevant=sum(s.relevant for s in scores),
        both=sum(s.both for s in scores),
        unreviewed=sum(s.unreviewed for s in scores),
    )
    lines = [
        "| Project | Reviewed | Exact | Relevant | Both (score) |",
        "| --- | --- | --- | --- | --- |",
    ]
    for s in [*scores, total]:
        lines.append(
            f"| {s.name} | {s.reviewed} | {s.rate(s.exact):.0%} | "
            f"{s.rate(s.relevant):.0%} | {s.rate(s.both):.0%} |"
        )
    return "\n".join(lines)


# ---------------------------------------------------------------- OCR accuracy

_SOFT_HYPHEN_BREAK = re.compile(chr(0xAD) + r"\s*")
_WORD = re.compile(r"\w+")


def words(text: str) -> list[str]:
    """Lower-case words, with words split by a line-break hyphen joined again."""
    return _WORD.findall(normalize(_SOFT_HYPHEN_BREAK.sub("", text)))


def word_accuracy(expected: str, got: str) -> float:
    """Share of the expected words that OCR read (0-1), counting each word as often as it
    occurs. Order and punctuation are ignored: Tesseract may read a side column before
    the main text, which is a layout choice, not a misread word."""
    want = Counter(words(expected))
    if not want:
        return 1.0
    read = Counter(words(got))
    return sum(min(count, read[word]) for word, count in want.items()) / want.total()


@dataclass
class SheetResult:
    set_name: str
    sheet: int
    language: Language
    confidence: float
    accuracy: float
    low: bool  # under 60%: the service would send it to Gemini
    gemini_accuracy: float | None = None


def read_sheet(path: Path, language: Language) -> tuple[float, str, Any]:
    """Tesseract's (confidence, text) for one photo, as the service reads it, plus the image."""
    from app.pipeline.ocr import clean_up, open_image, tesseract

    image = clean_up(open_image(path.read_bytes()))
    found = tesseract(image, language)
    return found.confidence, found.text, image


def photo_sets(fixtures: Path) -> tuple[dict[str, Any], list[dict[str, Any]]]:
    data = json.loads((fixtures / "images" / "expected.json").read_text(encoding="utf-8"))
    return data["sets"], data["sheets"]


def ocr_report(fixtures: Path, router: Any | None, log: Log = print) -> list[SheetResult]:
    """Tesseract on every photo of every ready set; Gemini too for low pages when ``router``."""
    from app.pipeline.ocr import llm_image, read_with_llm

    sets, sheets = photo_sets(fixtures)
    results: list[SheetResult] = []
    for name, info in sets.items():
        if info.get("status") != "ready":
            log(f"{name}: skipped (photos not taken yet)")
            continue
        for sheet in sheets:
            language: Language = sheet["language"]
            path = fixtures / "images" / name / f"sheet-{sheet['sheet']}.jpg"
            confidence, text, image = read_sheet(path, language)
            result = SheetResult(
                name,
                sheet["sheet"],
                language,
                confidence,
                word_accuracy(sheet["text"], text),
                confidence < LOW_CONFIDENCE,
            )
            if result.low and router is not None:
                read = read_with_llm(router, llm_image(image), language)
                if read.text:
                    result.gemini_accuracy = word_accuracy(sheet["text"], read.text)
            results.append(result)
            log(
                f"{name} sheet {sheet['sheet']} ({language}): confidence {confidence:.0%}, "
                f"accuracy {result.accuracy:.1%}"
                + (f", Gemini {result.gemini_accuracy:.1%}" if result.gemini_accuracy else "")
            )
    return results


def ocr_table(results: Sequence[SheetResult]) -> str:
    lines = [
        "| Set | Sheet | Language | Tesseract confidence | Word accuracy | Sent to Gemini "
        "| Gemini accuracy |",
        "| --- | --- | --- | --- | --- | --- | --- |",
    ]
    for r in results:
        gemini = f"{r.gemini_accuracy:.1%}" if r.gemini_accuracy is not None else "-"
        lines.append(
            f"| {r.set_name} | {r.sheet} | {r.language} | {r.confidence:.0%} | "
            f"{r.accuracy:.1%} | {'yes' if r.low else 'no'} | {gemini} |"
        )
    return "\n".join(lines)


# ---------------------------------------------------------------- command line


# ---------------------------------------------------------------- chat (F15)

CHAT_CHUNKS = 8  # contract 6.8: PHP sends the top 8 chunks
CHAT_HISTORY = 6  # and the last 6 messages
CHAT_PER_SOURCE = 3  # proposed to PHP (contract 7, question 13); chat run 1: one paper filled Q1


@dataclass(frozen=True)
class ChatQuestion:
    text: str
    expect: Literal["answer", "not_supported"]
    follow_up: bool = False  # sent with the conversation so far


CHAT_QUESTIONS: dict[str, tuple[ChatQuestion, ...]] = {
    "en-pdfs": (
        ChatQuestion("What holds back technology adoption in small firms?", "answer"),
        ChatQuestion("Which of those are about skills?", "answer", follow_up=True),
        ChatQuestion("How does social media use relate to SME performance?", "answer"),
        ChatQuestion("What did these studies find about SMEs in Japan?", "not_supported"),
        ChatQuestion("What is the capital of France?", "not_supported"),
    ),
    "fr-es": (
        ChatQuestion("Comment les PME utilisent-elles le marketing digital ?", "answer"),
        ChatQuestion("Écris-moi un poème sur la mer.", "not_supported"),
    ),
}


@dataclass
class ChatTurn:
    question: ChatQuestion
    chunks: list[tuple[SourceRun, int]]
    job: JobRun

    @property
    def result(self) -> dict[str, Any]:
        return self.job.result or {}

    @property
    def outcome(self) -> str:
        if self.job.error:
            return "error"
        return "not_supported" if self.result.get("reason") == "not_supported" else "answer"

    @property
    def as_expected(self) -> bool:
        return self.outcome == self.question.expect


def _searchable(source: SourceRun) -> list[int]:
    """A source's chunks for chat search: introduction and literature review are left out
    when the source has a results-type chunk (contract 7, questions 12 and 13)."""
    tiers = {o: SECTION_TIERS.get(source.kinds.get(o, "other"), 1) for o in source.vectors}
    if 0 in tiers.values():
        return [o for o, t in tiers.items() if t < BACKGROUND_TIER]
    return list(tiers)


def top_chunks(
    sources: Sequence[SourceRun],
    query: Sequence[float],
    size: int = CHAT_CHUNKS,
    per_source: int = CHAT_PER_SOURCE,
) -> list[tuple[SourceRun, int]]:
    """PHP's side (contract 6.8): the chunks closest in meaning to the question, at most
    ``per_source`` from one source so that no single paper fills the prompt."""
    scored = [
        (_cosine(source.vectors[ordinal], query), source.source_id, ordinal, source)
        for source in sources
        for ordinal in _searchable(source)
    ]
    scored.sort(key=lambda item: (-item[0], item[1], item[2]))
    picked: list[tuple[SourceRun, int]] = []
    taken: Counter[int] = Counter()
    for _, source_id, ordinal, source in scored:
        if taken[source_id] < per_source:
            picked.append((source, ordinal))
            taken[source_id] += 1
            if len(picked) == size:
                break
    return picked


def chat_payload(
    language: Language,
    question: str,
    chunks: Sequence[tuple[SourceRun, int]],
    history: Sequence[dict[str, str]],
) -> dict[str, Any]:
    return {
        "language": language,
        "question": question,
        "chunks": [
            {
                "chunk_id": source.chunk_id(ordinal),
                "source_id": source.source_id,
                "text": source.chunks[ordinal],
            }
            for source, ordinal in chunks
        ],
        "history": list(history[-CHAT_HISTORY:]),
    }


def run_chat(
    handlers: dict[str, Handler],
    embed: Callable[[Sequence[str]], list[list[float]]],
    run: ProjectRun,
    questions: Sequence[ChatQuestion],
    log: Log = print,
) -> list[ChatTurn]:
    """Ask each question as PHP would; a follow-up carries the conversation so far."""
    store = JobStore()
    ready = [s for s in run.sources if s.ready]
    turns: list[ChatTurn] = []
    history: list[dict[str, str]] = []
    vectors = embed([q.text for q in questions])
    for question, vector in zip(questions, vectors, strict=True):
        if not question.follow_up:
            history = []
        chunks = top_chunks(ready, vector)
        payload = chat_payload(run.project.language, question.text, chunks, history)
        job = run_job(store, handlers["chat_answer"], "chat_answer", payload)
        turn = ChatTurn(question, chunks, job)
        turns.append(turn)
        history.append({"role": "user", "text": question.text})
        answer = turn.result.get("answer")
        history.append({"role": "assistant", "text": answer or "Not supported by your sources."})
        log(
            f"[{run.project.name}] chat: {turn.outcome} (expected {question.expect}), "
            f"{len(turn.result.get('findings', []))} findings, "
            f"{turn.result.get('dropped_count', 0)} dropped, {turn.job.seconds} s"
        )
    return turns


def write_chat_review(run: ProjectRun, turns: Sequence[ChatTurn], folder: Path) -> None:
    """``chat-review.md`` (to read) and ``chat.json`` (everything) for one project."""
    folder.mkdir(parents=True, exist_ok=True)
    owners = {
        source.chunk_id(ordinal): (source, ordinal)
        for turn in turns
        for source, ordinal in turn.chunks
    }
    expected = sum(t.as_expected for t in turns)
    lines = [
        f"# Chat review: {run.project.name}",
        "",
        f"{expected} of {len(turns)} questions answered or refused as expected.",
        "For each answer, check that it says only what its findings say, and that each "
        "finding is exact (its quote says it) and relevant (it answers the question).",
    ]
    for number, turn in enumerate(turns, start=1):
        question = turn.question
        mark = "as expected" if turn.as_expected else f"EXPECTED {question.expect}"
        lines += [
            "",
            f"## Q{number}{' (follow-up)' if question.follow_up else ''}: {question.text}",
            "",
            f"**Outcome:** {turn.outcome} ({mark}); "
            f"{turn.result.get('dropped_count', 0)} items dropped by the checks; "
            f"{turn.job.seconds} s",
            "",
        ]
        if turn.job.error:
            lines.append(f"**Error:** {turn.job.error}")
            continue
        lines.append(f"**Answer:** {turn.result.get('answer') or '(not supported)'}")
        for finding in turn.result.get("findings", []):
            source, ordinal = owners[finding["chunk_id"]]
            verified = verify(finding["quote"], source.chunks[ordinal])
            lines += [
                "",
                f"- **{finding['key']}** {finding['text']}",
                f"  - quote{'' if verified else ' (NOT VERIFIED)'}: \"{finding['quote']}\"",
                f"  - source: S{source.source_id} {source.title}",
            ]
        for item in turn.result.get("interpretations", []):
            lines.append(f"- *Interpretation* ({', '.join(item['supported_by'])}): {item['text']}")
    (folder / "chat-review.md").write_text("\n".join(lines) + "\n", encoding="utf-8")
    dump = [
        {
            "question": t.question.text,
            "expect": t.question.expect,
            "outcome": t.outcome,
            "error": t.job.error,
            "seconds": t.job.seconds,
            "chunks": [s.chunk_id(o) for s, o in t.chunks],
            "result": t.result,
            "usage": usage_summary(t.job.usage),
        }
        for t in turns
    ]
    (folder / "chat.json").write_text(json.dumps(dump, indent=2, ensure_ascii=False), "utf-8")


def _services(
    fixtures: Path, pace: float = PACE_SECONDS, log: LlmLog | None = None
) -> tuple[Any, list[Provider]]:
    """The service's real helpers, with the fixture hosts added to its HTTP client."""
    from pydantic import ValidationError

    from app.config import load_settings
    from app.pipeline.cited_by import CitedByClient
    from app.pipeline.embed import FastEmbedder
    from app.pipeline.metadata import MetadataClient
    from app.services import MAX_REDIRECTS, USER_AGENT, Services, build_providers

    try:
        settings = load_settings()
    except ValidationError as exc:  # hide_input_in_errors: no secret values in the message
        first = exc.errors()[0]
        raise SystemExit(f"error: settings: {first['loc']}: {first['msg']}") from None
    providers: list[Provider] = [PacedProvider(p, pace, log=log) for p in build_providers(settings)]
    if not providers:
        raise SystemExit("error: no LLM key: set GEMINI_API_KEY (or GROQ_API_KEY) in .env")
    http = httpx.Client(
        transport=FixtureTransport(fixtures, httpx.HTTPTransport()),
        headers={"User-Agent": USER_AGENT},
        max_redirects=MAX_REDIRECTS,
        timeout=httpx.Timeout(30.0, connect=10.0),
    )
    resolver: Resolver = eval_resolver
    services = Services(
        http=http,
        embedder=FastEmbedder(),
        router=EvalRouter(providers),
        metadata=MetadataClient(http, settings.openalex_api_key),
        cited_by=CitedByClient(http, settings.openalex_api_key, settings.semantic_scholar_api_key),
        resolve=resolver,
    )
    return services, providers


def _utf8_stdout() -> None:
    reconfigure = getattr(sys.stdout, "reconfigure", None)
    if callable(reconfigure):
        reconfigure(encoding="utf-8")


_CHECK_SCHEMA = {
    "type": "object",
    "properties": {"ok": {"type": "boolean"}},
    "required": ["ok"],
}


def describe_failure(exc: BaseException) -> str:
    """Why a call failed, from the provider's own error (status and message, never a key)."""
    cause = exc.__cause__
    parts = [str(exc)]
    if cause is not None:
        status = getattr(cause, "status", None)
        message = getattr(cause, "message", None) or str(cause)
        parts.append(" ".join(str(x) for x in (status, message) if x))
    return ": ".join(parts)[:500]


def check_providers(providers: Sequence[Provider], log: Log = print) -> bool:
    """One tiny call per provider. True if at least one answered."""
    working = False
    for provider in providers:
        try:
            provider.generate_json(
                'Answer with JSON: {"ok": true}.', "Are you there?", _CHECK_SCHEMA, 50
            )
        except ProviderError as exc:
            log(f"{provider.name} ({provider.model}): FAILED: {describe_failure(exc)}")
        else:
            working = True
            log(f"{provider.name} ({provider.model}): ok")
    return working


def _cmd_check(args: argparse.Namespace) -> int:
    services, providers = _services(args.fixtures, pace=0)
    try:
        return 0 if check_providers(providers) else 1
    finally:
        services.close()


def _cmd_run(args: argparse.Namespace) -> int:
    fixtures: Path = args.fixtures
    projects = [p for p in PROJECTS if not args.project or p.name in args.project]
    if not projects:
        print(
            f"error: no project named {args.project}; choose from "
            f"{', '.join(p.name for p in PROJECTS)}",
            file=sys.stderr,
        )
        return 2
    prepare_out(args.out)
    log = LlmLog(args.out / "llm-log.jsonl")
    services, providers = _services(fixtures, args.pace, log)
    if not check_providers(providers):
        services.close()
        print("error: no LLM provider answered; fix the key or model above, then run again")
        return 1
    try:
        handlers = build_handlers(services)
        for project in projects:
            log.project = project.name
            run = run_project(handlers, project, fixtures)
            sample = sample_findings(run.findings, args.sample, args.seed)
            write_review(run, sample, args.out / project.name)
            summary = run_summary(run)
            print(
                f"[{project.name}] {len(run.findings)} findings, {len(sample)} to review, "
                f"{len(summary['unverified_quotes'])} unverified quotes, "
                f"{summary['total_seconds']} s, usage {summary['usage']}"
            )
    finally:
        services.close()
    print(f"Wrote {args.out}/<project>/review.md, review.csv and run.json")
    return 0


def _cmd_chat(args: argparse.Namespace) -> int:
    projects = [p for p in PROJECTS if p.name in CHAT_QUESTIONS]
    if args.project:
        projects = [p for p in projects if p.name in args.project]
    if not projects:
        print(f"error: chat questions exist for {', '.join(CHAT_QUESTIONS)}", file=sys.stderr)
        return 2
    prepare_out(args.out)
    log = LlmLog(args.out / "chat-llm-log.jsonl")
    services, providers = _services(args.fixtures, args.pace, log)
    if not check_providers(providers):
        services.close()
        print("error: no LLM provider answered; fix the key or model above, then run again")
        return 1
    try:
        handlers = build_handlers(services)
        for project in projects:
            log.project = project.name
            run = extract_sources(JobStore(), handlers, project, args.fixtures)
            turns = run_chat(handlers, services.embedder.embed, run, CHAT_QUESTIONS[project.name])
            write_chat_review(run, turns, args.out / project.name)
            print(
                f"[{project.name}] {sum(t.as_expected for t in turns)} of {len(turns)} "
                "questions as expected"
            )
    finally:
        services.close()
    print(f"Wrote {args.out}/<project>/chat-review.md and chat.json")
    return 0


def _cmd_score(args: argparse.Namespace) -> int:
    scores = [score_file(path) for path in args.csv]
    print(score_table(scores))
    pending = sum(s.unreviewed for s in scores)
    if pending:
        print(f"\n{pending} findings not marked yet (exact and relevant need y or n).")
    total_reviewed = sum(s.reviewed for s in scores)
    both = sum(s.both for s in scores)
    passed = total_reviewed > 0 and both / total_reviewed >= TARGET_SCORE and not pending
    print(f"\nTarget {TARGET_SCORE:.0%}: {'met' if passed else 'not met yet'}")
    return 0 if passed else 1


def _cmd_ocr(args: argparse.Namespace) -> int:
    router = None
    if not args.no_llm:
        router = _services(args.fixtures)[0].router
    results = ocr_report(args.fixtures, router)
    if results:
        print()
        print(ocr_table(results))
    return 0


def _cmd_coldstart(args: argparse.Namespace) -> int:
    """Time ``/health`` on a sleeping service (Render free tier), then once more warm."""
    url = args.url.rstrip("/") + "/health"
    with httpx.Client(timeout=httpx.Timeout(180.0, connect=180.0)) as client:
        for label in ("first (cold if the service was asleep)", "second (warm)"):
            started = time.perf_counter()
            try:
                status = client.get(url).status_code
            except httpx.HTTPError as exc:
                print(f"{label}: failed: {type(exc).__name__}")
                return 1
            print(f"{label}: HTTP {status} in {time.perf_counter() - started:.1f} s")
    return 0


def main(argv: list[str] | None = None) -> int:
    parser = argparse.ArgumentParser(
        prog="python -m app.tools.evaluate",
        description="B6 evaluation tools (see docs/ai-evaluation.md).",
    )
    commands = parser.add_subparsers(dest="command", required=True)

    check = commands.add_parser("check", help="one tiny call per LLM provider")
    check.add_argument("--fixtures", type=Path, default=Path("tests/fixtures"))
    check.set_defaults(func=_cmd_check)

    run = commands.add_parser("run", help="run the sample projects and write review sheets")
    run.add_argument("--fixtures", type=Path, default=Path("tests/fixtures"))
    run.add_argument("--out", type=Path, default=Path("eval-out"))
    run.add_argument("--project", action="append", help="only this project (repeatable)")
    run.add_argument("--sample", type=int, default=SAMPLE_SIZE)
    run.add_argument("--seed", type=int, default=SEED)
    run.add_argument(
        "--pace", type=float, default=PACE_SECONDS, help="seconds between LLM calls (0: none)"
    )
    run.set_defaults(func=_cmd_run)

    chat = commands.add_parser("chat", help="ask chat_answer questions about sample projects")
    chat.add_argument("--fixtures", type=Path, default=Path("tests/fixtures"))
    chat.add_argument("--out", type=Path, default=Path("eval-out"))
    chat.add_argument("--project", action="append", help="only this project (repeatable)")
    chat.add_argument(
        "--pace", type=float, default=PACE_SECONDS, help="seconds between LLM calls (0: none)"
    )
    chat.set_defaults(func=_cmd_chat)

    score = commands.add_parser("score", help="add up the marks in review.csv files")
    score.add_argument("csv", type=Path, nargs="+")
    score.set_defaults(func=_cmd_score)

    ocr = commands.add_parser("ocr", help="word accuracy of the photo sets")
    ocr.add_argument("--fixtures", type=Path, default=Path("tests/fixtures"))
    ocr.add_argument("--no-llm", action="store_true", help="Tesseract only, no Gemini calls")
    ocr.set_defaults(func=_cmd_ocr)

    cold = commands.add_parser("coldstart", help="time /health on the deployed service")
    cold.add_argument("url")
    cold.set_defaults(func=_cmd_coldstart)

    args = parser.parse_args(argv)
    _utf8_stdout()
    func: Callable[[argparse.Namespace], int] = args.func
    return func(args)


if __name__ == "__main__":
    raise SystemExit(main())
