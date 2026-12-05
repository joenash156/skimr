"""The B6 evaluation tool (``app/tools/evaluate.py``), offline: fake LLM, fake embedder."""

from __future__ import annotations

import csv
import json
import re
from pathlib import Path
from typing import Any

import httpx
import pytest
from pydantic import BaseModel

from app.jobs.handlers import build_handlers
from app.jobs.store import JobStore
from app.llm.base import LLMReply, ProviderError
from app.llm.router import LLMRouter, ProviderUnavailable
from app.pipeline.cited_by import CitedByClient
from app.pipeline.metadata import MetadataClient
from app.schemas.sources import ExtractSourcePayload
from app.services import Services
from app.tools import evaluate
from app.tools.evaluate import (
    CHAT_QUESTIONS,
    EVAL_IP,
    FILES_HOST,
    PAGES_HOST,
    PROJECTS,
    ChatQuestion,
    Finding,
    FixtureTransport,
    JobRun,
    PacedProvider,
    Project,
    SourceRun,
    SourceSpec,
    chat_payload,
    eval_resolver,
    extract_sources,
    run_chat,
    run_project,
    sample_findings,
    score_file,
    source_payload,
    theme_chunks,
    top_chunks,
    word_accuracy,
    write_chat_review,
    write_review,
)
from tests.fakes import FakeEmbedder, FakeProvider

FIXTURES = Path(__file__).parent / "fixtures"


class Empty(BaseModel):
    pass


# ---------------------------------------------------------------- word accuracy


def test_word_accuracy_counts_expected_words_read_in_order() -> None:
    expected = "Financial constraints are the two primary barriers."
    assert word_accuracy(expected, expected) == 1.0
    assert word_accuracy(expected, "Financial constraints are the two barriers") == pytest.approx(
        6 / 7
    )
    assert word_accuracy(expected, "") == 0.0
    assert word_accuracy("", "anything") == 1.0


def test_word_accuracy_ignores_reading_order_but_counts_repeats() -> None:
    expected = "main text here. side note"
    assert word_accuracy(expected, "side note main text here") == 1.0
    assert word_accuracy("AI and AI", "AI and al") == pytest.approx(2 / 3)


def test_word_accuracy_ignores_case_punctuation_and_line_break_hyphens() -> None:
    expected = "outdated techno" + chr(0xAD) + " logical infrastructures, (2020)"
    assert word_accuracy(expected, "Outdated techno-\nlogical infrastructures 2020") == 1.0


def test_word_accuracy_of_the_photo_sheets_against_themselves() -> None:
    _, sheets = evaluate.photo_sets(FIXTURES)
    for sheet in sheets:
        assert word_accuracy(sheet["text"], sheet["text"]) == 1.0


# ---------------------------------------------------------------- fake hosts


def transport(real: list[httpx.Request] | None = None) -> FixtureTransport:
    seen = real if real is not None else []

    def handler(request: httpx.Request) -> httpx.Response:
        seen.append(request)
        return httpx.Response(404)

    return FixtureTransport(FIXTURES, httpx.MockTransport(handler))


def test_transport_serves_fixture_files() -> None:
    with httpx.Client(transport=transport()) as client:
        response = client.get(f"https://{FILES_HOST}/web/article.html")
    assert response.status_code == 200
    assert response.headers["content-type"] == "text/html"
    assert b"Ghanaian SMEs" in response.content


def test_transport_uses_the_host_header_as_the_ssrf_guard_sends_it() -> None:
    with httpx.Client(transport=transport()) as client:
        response = client.get(f"https://{EVAL_IP}/web/blog.html", headers={"Host": PAGES_HOST})
    assert response.status_code == 200


def test_transport_never_serves_files_outside_the_fixtures() -> None:
    with httpx.Client(transport=transport()) as client:
        assert client.get(f"https://{FILES_HOST}/../conftest.py").status_code == 404
        assert client.get(f"https://{FILES_HOST}/%2E%2E/conftest.py").status_code == 404
        assert client.get(f"https://{FILES_HOST}/pdfs/nope.pdf").status_code == 404


def test_transport_fakes_cloudinary_and_passes_the_rest_on() -> None:
    real: list[httpx.Request] = []
    with httpx.Client(transport=transport(real)) as client:
        upload = client.post("https://api.cloudinary.com/v1_1/x/raw/upload", data={"a": "b"})
        client.get("https://api.openalex.org/works/doi:10.1/x")
    assert upload.json() == {"public_id": "skimr-eval/upload-1"}
    assert [r.url.host for r in real] == ["api.openalex.org"]


def test_resolver_makes_only_the_fake_hosts_public() -> None:
    assert eval_resolver(FILES_HOST, 443) == [EVAL_IP]
    assert eval_resolver(PAGES_HOST, 443) == [EVAL_IP]


def test_every_sample_payload_is_valid() -> None:
    kinds = set()
    for project in PROJECTS:
        for spec in project.sources:
            kinds.add(spec.kind)
            ExtractSourcePayload.model_validate(source_payload(spec, FIXTURES))
    assert kinds == {"pdf", "url", "text", "images"}  # the mixed project has every kind


def test_three_projects_and_the_pasted_text_is_long_enough() -> None:
    assert len(PROJECTS) == 3
    text_spec = next(s for p in PROJECTS for s in p.sources if s.kind == "text")
    text = source_payload(text_spec, FIXTURES)["input"]["text"]
    assert 2_000 < len(text) <= 50_000


# ---------------------------------------------------------------- helpers


def source_with(source_id: int, vectors: dict[int, list[float]]) -> SourceRun:
    source = SourceRun(source_id, SourceSpec("pdf", ("x.pdf",), "en"), JobRun({}, None, 0, []))
    source.vectors = vectors
    source.chunks = {o: f"chunk {o}" for o in vectors}
    return source


def test_theme_chunks_take_turns_between_sources_and_stop_at_the_limit() -> None:
    a = source_with(1, {o: [1.0, 0.1 * o] for o in range(10)})
    b = source_with(2, {o: [1.0, -0.1 * o] for o in range(3)})
    picked = theme_chunks([a, b], limit=8)
    assert len(picked) == 8
    assert [s.source_id for s, _ in picked[:6]] == [1, 2, 1, 2, 1, 2]
    assert {s.source_id for s, _ in picked[6:]} == {1}  # b has run out


def test_theme_chunks_leave_out_background_when_a_source_has_results() -> None:
    source = source_with(1, {0: [1.0, 0.0], 1: [0.9, 0.1], 2: [0.1, 0.9], 3: [0.5, 0.5]})
    source.kinds = {0: "literature_review", 1: "introduction", 2: "results", 3: "body"}
    # The results chunk is the farthest from the centre, but it comes first.
    assert [o for _, o in theme_chunks([source], limit=4)] == [2, 3]


def test_theme_chunks_use_background_when_a_source_has_nothing_else() -> None:
    source = source_with(1, {0: [1.0, 0.0], 1: [0.0, 1.0], 2: [0.5, 0.5]})
    source.kinds = {0: "introduction", 1: "body", 2: "literature_review"}
    picked = [o for _, o in theme_chunks([source], limit=3)]
    assert picked[0] == 1
    assert sorted(picked[1:]) == [0, 2]


def finding(n: int) -> Finding:
    return Finding(f"S1-K{n}", "key_finding", 1, "Paper", "", f"F{n}", "q", "q")


def test_sample_is_repeatable_capped_and_in_order() -> None:
    findings = [finding(n) for n in range(50)]
    first = sample_findings(findings, 20, seed=6)
    assert first == sample_findings(findings, 20, seed=6)
    assert len(first) == 20
    assert [findings.index(f) for f in first] == sorted(findings.index(f) for f in first)
    assert len(sample_findings(findings[:5], 20, seed=6)) == 5


# ---------------------------------------------------------------- scoring


def write_marks(path: Path, marks: list[tuple[str, str]]) -> Path:
    path.parent.mkdir(parents=True, exist_ok=True)
    with path.open("w", encoding="utf-8", newline="") as handle:
        writer = csv.writer(handle)
        writer.writerow(evaluate.REVIEW_COLUMNS)
        for i, (exact, relevant) in enumerate(marks):
            writer.writerow(
                [f"S1-K{i}", "key_finding", "P", "", "t", "q", "y", exact, relevant, ""]
            )
    return path


def test_score_counts_findings_that_are_both_exact_and_relevant(tmp_path: Path) -> None:
    path = write_marks(
        tmp_path / "en" / "review.csv", [("y", "y"), ("Yes", "n"), ("n", "y"), ("", "y")]
    )
    score = score_file(path)
    assert (score.name, score.reviewed, score.exact, score.relevant, score.both) == (
        "en",
        3,
        2,
        2,
        1,
    )
    assert score.unreviewed == 1


def test_score_command_passes_only_at_95_percent_with_everything_marked(
    tmp_path: Path, capsys: pytest.CaptureFixture[str]
) -> None:
    good = write_marks(tmp_path / "a" / "review.csv", [("y", "y")] * 20)
    assert evaluate.main(["score", str(good)]) == 0
    assert "| **All** | 20 | 100% | 100% | 100% |" in capsys.readouterr().out

    one_off = write_marks(tmp_path / "b" / "review.csv", [("y", "y")] * 19 + [("n", "y")])
    assert evaluate.main(["score", str(good), str(one_off)]) == 0  # 39 of 40 = 97.5%

    unmarked = write_marks(tmp_path / "c" / "review.csv", [("y", "y")] * 19 + [("", "")])
    assert evaluate.main(["score", str(unmarked)]) == 1
    assert "1 findings not marked yet" in capsys.readouterr().out

    bad = write_marks(tmp_path / "d" / "review.csv", [("y", "y")] * 18 + [("n", "n")] * 2)
    assert evaluate.main(["score", str(bad)]) == 1  # 90%


# ---------------------------------------------------------------- a whole project, offline

_EXCERPT = re.compile(
    r'<source_excerpt (chunk_ordinal|chunk_id)="(\d+)"[^>]*>\n(.*?)\n</source_excerpt>', re.S
)


def fake_llm(system: str, user: str) -> str:
    """Quotes the first words of the first excerpt it is shown, so every check passes."""
    if "<theme number=" in user:
        count = user.count("<theme number=")
        themes = [
            {"theme": n, "name": f"Topic {n}", "description": "One line."}
            for n in range(1, count + 1)
        ]
        return json.dumps({"themes": themes})
    match = _EXCERPT.search(user)
    if match is None:
        return json.dumps({"gaps": []})
    field, ref, text = match.group(1), int(match.group(2)), match.group(3)
    quote = " ".join(text.split()[:8])
    if field == "chunk_ordinal":
        found = {"text": "A key finding.", "chunk_ordinal": ref, "quote": quote}
        return json.dumps({"methods_described": True, "findings": [found]})
    found = {"key": "f1", "text": "A theme finding.", "chunk_id": ref, "quote": quote}
    return json.dumps({"findings": [found], "interpretations": []})


def offline_services(provider: FakeProvider | None) -> Services:
    http = httpx.Client(transport=transport(), max_redirects=3)
    return Services(
        http=http,
        embedder=FakeEmbedder(),
        router=LLMRouter([provider] if provider else []),
        metadata=MetadataClient(http),
        cited_by=CitedByClient(http),
        resolve=eval_resolver,
    )


SMALL = Project(
    name="small",
    language="en",
    research_question="What holds small firms back?",
    sources=(
        SourceSpec("pdf", ("pdfs/05-en-mixed-small-micro-enterprises-ethiopia.pdf",), "en"),
        SourceSpec("url", ("web/report.html",), "en"),
        SourceSpec("url", ("web/article.html",), "en"),
        SourceSpec("images", ("images/not-taken/sheet-1.jpg",), "en", title="Photos"),
    ),
)


def test_run_project_end_to_end(tmp_path: Path) -> None:
    services = offline_services(FakeProvider("gemini", [fake_llm]))
    log: list[str] = []
    run = run_project(build_handlers(services), SMALL, FIXTURES, log.append)

    assert [s.result["status"] for s in run.sources] == ["ready", "ready", "ready"]
    assert run.skipped == ["images images/not-taken/sheet-1.jpg: file not there yet"]
    assert {s.result["resolved_kind"] for s in run.sources} == {"pdf", "web_page"}
    assert set(run.jobs) == {"cluster_project", "synthesize", "gap_report"}
    assert all(job.error is None for job in run.jobs.values())
    kinds = {f.kind for f in run.findings}
    assert kinds == {"key_finding", "synthesis"}
    assert all(f.verified for f in run.findings)
    assert any("cluster_project: " in line for line in log)

    out = tmp_path / "out"
    evaluate.prepare_out(out)
    sample = sample_findings(run.findings, 20, seed=6)
    write_review(run, sample, out / "small")
    assert (out / ".gitignore").read_text(encoding="utf-8") == "*\n"
    review = (out / "small" / "review.md").read_text(encoding="utf-8")
    assert "Research question: What holds small firms back?" in review
    with (out / "small" / "review.csv").open(encoding="utf-8", newline="") as handle:
        rows = list(csv.DictReader(handle))
    assert len(rows) == len(sample)
    assert {r["quote_verified"] for r in rows} == {"y"}
    summary: dict[str, Any] = json.loads((out / "small" / "run.json").read_text(encoding="utf-8"))
    assert summary["usage"]["gemini"]["calls"] >= 5
    assert "chunks" not in summary["sources"][0]["result"]  # no source text or vectors kept


def test_run_project_keeps_going_when_every_provider_is_down() -> None:
    services = offline_services(None)
    run = run_project(build_handlers(services), SMALL, FIXTURES, lambda _: None)
    # The news article has no Methods section, so it never asks the LLM.
    assert [s.result["methods_status"] for s in run.sources] == ["failed", "failed", "not_found"]
    assert all(s.result["status"] == "ready" for s in run.sources)
    assert run.jobs["cluster_project"].error is not None
    assert run.jobs["cluster_project"].error.startswith("provider_unavailable")
    assert run.findings == []


# ---------------------------------------------------------------- pacing


class Clock:
    def __init__(self) -> None:
        self.now = 0.0
        self.slept: list[float] = []

    def sleep(self, seconds: float) -> None:
        self.slept.append(round(seconds, 1))
        self.now += seconds

    def __call__(self) -> float:
        return self.now


def test_paced_provider_spaces_calls_and_retries_rate_limits_and_overloads(
    tmp_path: Path,
) -> None:
    clock = Clock()
    limited, busy = ProviderError("rate_limited", "429"), ProviderError("server_error", "503")
    inner = FakeProvider("gemini", ["{}", limited, busy, '{"a": 1}', *[busy] * 6])
    log = evaluate.LlmLog(tmp_path / "log.jsonl")
    log.project = "p"
    paced = PacedProvider(inner, gap=7, sleep=clock.sleep, clock=clock, log=log)
    assert isinstance(paced.generate_json("system line\nmore", "u", {}, 10), LLMReply)
    assert clock.slept == []  # the first call never waits
    clock.now += 2
    assert paced.generate_json("s", "u", {}, 10).text == '{"a": 1}'
    # the gap, a rate limit (60 s), then an overload on the 2nd attempt (30 s x 2)
    assert clock.slept == [5.0, 60.0, 60.0]
    assert len(inner.calls) == 4
    clock.slept.clear()
    with pytest.raises(ProviderError):  # still overloaded after 5 retries: passed on
        paced.generate_json("s", "u", {}, 10)
    assert clock.slept == [7.0, 30.0, 60.0, 90.0, 120.0, 150.0]
    assert len(inner.calls) == 10

    lines = [json.loads(x) for x in (tmp_path / "log.jsonl").read_text("utf-8").splitlines()]
    assert lines[0] == {"project": "p", "prompt": "system line", "user": "u", "reply": "{}"}
    assert lines[1]["error"] == "429"
    assert len(lines) == 10


def test_eval_router_never_skips_a_provider() -> None:
    down = FakeProvider("gemini", [ProviderError("server_error", "503")] * 4 + ["{}"])
    router = evaluate.EvalRouter([down])
    for _ in range(4):
        with pytest.raises(ProviderUnavailable):
            router.generate("s", "u", Empty)
    router.generate("s", "u", Empty)  # the service's router would skip it for 5 minutes
    assert len(down.calls) == 5


def test_paced_provider_passes_other_errors_straight_on() -> None:
    clock = Clock()
    inner = FakeProvider("groq", [ProviderError("error", "400")])
    paced = PacedProvider(inner, gap=0, sleep=clock.sleep, clock=clock)
    with pytest.raises(ProviderError):
        paced.generate_json("s", "u", {}, 10)
    assert len(inner.calls) == 1
    assert paced.reads_images is False


# ---------------------------------------------------------------- provider check


def test_check_reports_why_a_provider_failed() -> None:
    class Cause(Exception):
        status = "INVALID_ARGUMENT"
        message = "API key not valid. Please pass a valid API key."

    def bad(system: str, user: str) -> str:
        try:
            raise Cause()
        except Cause as cause:
            raise ProviderError("error", "Gemini HTTP 400") from cause

    lines: list[str] = []
    failing = FakeProvider("gemini", [bad])
    assert evaluate.check_providers([failing], lines.append) is False
    assert lines == [
        "gemini (fake-model): FAILED: Gemini HTTP 400: INVALID_ARGUMENT API key not valid. "
        "Please pass a valid API key."
    ]
    lines.clear()
    assert evaluate.check_providers([failing, FakeProvider("groq", ["{}"])], lines.append)
    assert lines[1] == "groq (fake-model): ok"


# ---------------------------------------------------------------- chat (F15)


def test_chat_questions_name_real_projects() -> None:
    assert set(CHAT_QUESTIONS) <= {p.name for p in PROJECTS}
    for questions in CHAT_QUESTIONS.values():
        assert not questions[0].follow_up
        assert {q.expect for q in questions} == {"answer", "not_supported"}


def test_top_chunks_are_the_closest_across_sources() -> None:
    a = source_with(1, {0: [1.0, 0.0], 1: [0.0, 1.0]})
    b = source_with(2, {0: [0.9, 0.1], 1: [0.5, 0.5]})
    picked = top_chunks([a, b], [1.0, 0.0], size=3)
    assert [(s.source_id, o) for s, o in picked] == [(1, 0), (2, 0), (2, 1)]


def test_top_chunks_take_at_most_per_source_from_one_source() -> None:
    a = source_with(1, {0: [1.0, 0.0], 1: [0.99, 0.01], 2: [0.98, 0.02]})
    b = source_with(2, {0: [0.0, 1.0]})
    picked = top_chunks([a, b], [1.0, 0.0], size=3, per_source=2)
    assert [(s.source_id, o) for s, o in picked] == [(1, 0), (1, 1), (2, 0)]


def test_top_chunks_leave_out_background_when_a_source_has_results() -> None:
    a = source_with(1, {0: [1.0, 0.0], 1: [0.5, 0.5]})
    a.kinds = {0: "literature_review", 1: "results"}
    b = source_with(2, {0: [0.9, 0.1]})
    b.kinds = {0: "introduction"}  # nothing else in this source, so it stays
    picked = top_chunks([a, b], [1.0, 0.0])
    assert [(s.source_id, o) for s, o in picked] == [(2, 0), (1, 1)]


def test_chat_payload_is_valid_and_keeps_the_last_6_messages() -> None:
    from app.schemas.chat import ChatAnswerPayload

    source = source_with(3, {0: [1.0], 1: [0.5]})
    history = [{"role": "user", "text": f"m{i}"} for i in range(9)]
    payload = chat_payload("en", "Why?", [(source, 1)], history)
    parsed = ChatAnswerPayload.model_validate(payload)
    assert [c.chunk_id for c in parsed.chunks] == [3001]
    assert [m.text for m in parsed.history] == ["m3", "m4", "m5", "m6", "m7", "m8"]


def chat_llm(system: str, user: str) -> str:
    """Like ``fake_llm``, and answers every question except one about capitals."""
    reply: dict[str, Any] = json.loads(fake_llm(system, user))
    if "<question>" in user:
        question = user.split("<question>")[1]
        reply["answer"] = None if "capital" in question.casefold() else "An answer."
    return json.dumps(reply)


def test_run_chat_end_to_end(tmp_path: Path) -> None:
    provider = FakeProvider("gemini", [chat_llm])
    services = offline_services(provider)
    handlers = build_handlers(services)
    run = extract_sources(JobStore(), handlers, SMALL, FIXTURES, lambda _: None)
    questions = [
        ChatQuestion("What holds small firms back?", "answer"),
        ChatQuestion("And which of those matter most?", "answer", follow_up=True),
        ChatQuestion("What is the capital of France?", "not_supported"),
        ChatQuestion("Who sells the cheapest phones?", "not_supported"),  # the fake answers it
    ]
    log: list[str] = []
    turns = run_chat(handlers, services.embedder.embed, run, questions, log.append)

    assert [t.outcome for t in turns] == ["answer", "answer", "not_supported", "answer"]
    assert [t.as_expected for t in turns] == [True, True, True, False]
    assert all(len(t.chunks) == 8 for t in turns)
    asked = [user for _, user in provider.calls if "<question>" in user]
    assert "Conversation so far" not in asked[0]
    assert '<history_message role="assistant">An answer.</history_message>' in asked[1]
    assert "Conversation so far" not in asked[2]  # a new question starts a new thread
    assert len(log) == 4

    write_chat_review(run, turns, tmp_path)
    review = (tmp_path / "chat-review.md").read_text(encoding="utf-8")
    assert "3 of 4 questions answered or refused as expected." in review
    assert "EXPECTED not_supported" in review
    assert "NOT VERIFIED" not in review
    dump = json.loads((tmp_path / "chat.json").read_text(encoding="utf-8"))
    assert dump[2]["result"]["reason"] == "not_supported"
