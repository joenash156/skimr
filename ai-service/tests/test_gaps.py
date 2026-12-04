"""gap_report (contract 6.7, F14): exact counts, evidence checks, retry, job."""

from __future__ import annotations

import json
from typing import Any

import pytest

from app.jobs.handlers.gap_report import make_gap_report
from app.jobs.runner import JobContext, JobFailure
from app.jobs.store import JobStore
from app.llm.base import ProviderError
from app.llm.router import LLMRouter
from app.pipeline.gaps import count_coverage, count_lookup, user_message, write_gaps
from app.schemas.gaps import GapFinding, GapMethods, GapReportPayload, GapTheme

from .fakes import FakeProvider, fake_services

METHODS = [
    GapMethods(
        source_id=41,
        design="survey",
        countries=["gh", "NG"],
        period_start=2021,
        period_end=2022,
        population="SME owners",
    ),
    GapMethods(
        source_id=42,
        design="survey",
        countries=["GH"],
        period_start=2023,
        population="sme  owners!",
    ),
    GapMethods(source_id=43, design="case_study", countries=["KE"]),
]
THEMES = [
    GapTheme(theme_id=7, name="Cost barriers", source_ids=[41, 42]),
    GapTheme(theme_id=9, name="Rural access", source_ids=[43]),
]
FINDINGS = [
    GapFinding(finding_id=501, source_id=41, text="Cost was the main barrier."),
    GapFinding(finding_id=502, source_id=43, text="Rural firms lacked internet access."),
]
COUNTS = count_coverage(METHODS, THEMES)


def gap(text: str, counts: list[tuple[str, float]] = (), ids: list[int] = ()) -> dict[str, Any]:
    return {
        "text": text,
        "evidence": {
            "counts": [{"key": k, "value": v} for k, v in counts],
            "finding_ids": list(ids),
        },
    }


def reply(*gaps: dict[str, Any]) -> str:
    return json.dumps({"gaps": list(gaps)})


def router_with(*script: Any) -> tuple[LLMRouter, FakeProvider]:
    provider = FakeProvider("gemini", list(script))
    return LLMRouter([provider]), provider


def run(router: LLMRouter) -> Any:
    return write_gaps(router, "Why do SMEs adopt AI slowly?", COUNTS, THEMES, FINDINGS, "en")


# ---------------------------------------------------------------- counts


def test_counts_are_exact() -> None:
    assert COUNTS.countries == {"GH": 2, "KE": 1, "NG": 1}
    assert COUNTS.years == {"2021": 1, "2022": 1, "2023": 1}
    assert COUNTS.designs["survey"] == 2 and COUNTS.designs["case_study"] == 1
    assert COUNTS.designs["experiment"] == 0  # unused designs are listed as 0
    assert COUNTS.populations == {"sme owners": 2}
    assert [(t.theme_id, t.source_count) for t in COUNTS.thin_themes] == [(9, 1)]


def test_overlong_periods_are_capped() -> None:
    counts = count_coverage([GapMethods(source_id=1, period_start=1900, period_end=2020)], [])
    assert len(counts.years) == 51


def test_count_paths() -> None:
    paths = count_lookup(COUNTS)
    assert paths["countries.GH"] == 2
    assert paths["designs.experiment"] == 0
    assert paths["thin_themes.9"] == 1
    assert paths["populations.sme owners"] == 2
    assert "thin_themes.7" not in paths


def test_findings_are_wrapped_as_data() -> None:
    message = user_message("Q?", COUNTS, THEMES, FINDINGS, "es")
    assert message.startswith("Output language: Spanish.")
    assert '<source_excerpt finding_id="501" source_id="41">' in message
    assert "<counts>" in message and '"thin_themes"' in message


# ---------------------------------------------------------------- evidence checks


def test_good_gaps_are_kept() -> None:
    router, provider = router_with(
        reply(
            gap("No experiments test interventions.", [("designs.experiment", 0)]),
            gap("Rural access rests on one source.", [("thin_themes.9", 1)], [502]),
        )
    )
    found = run(router)
    assert [g.text for g in found.gaps] == [
        "No experiments test interventions.",
        "Rural access rests on one source.",
    ]
    assert found.gaps[1].evidence.counts == {"thin_themes.9": 1}
    assert found.gaps[1].evidence.finding_ids == [502]
    assert found.dropped_count == 0 and len(provider.calls) == 1


def test_wrong_citations_are_removed_and_empty_gaps_dropped() -> None:
    router, provider = router_with(
        reply(
            gap("Ghana is over-represented.", [("countries.GH", 2), ("countries.GH", 5)]),
            gap("Only two Kenyan studies.", [("countries.KE", 2)]),  # wrong value
            gap("Nigeria barely appears.", [("countries.NG", 1), ("countries.ZA", 0)], [999]),
            gap("Survey heavy.", [("designs.survey", 2)]),
        ),
        reply(gap("never used", [("designs.survey", 2)])),
    )
    found = run(router)
    texts = [g.text for g in found.gaps]
    assert texts == ["Ghana is over-represented.", "Nigeria barely appears.", "Survey heavy."]
    assert found.gaps[1].evidence.counts == {"countries.NG": 1}
    assert found.gaps[1].evidence.finding_ids == []
    assert found.dropped_count == 1
    assert len(provider.calls) == 1  # 1 of 4 dropped: under 30%, no retry


def test_many_drops_trigger_one_retry_and_the_better_answer_wins() -> None:
    bad = reply(gap("Made up.", [("designs.longitudinal", 0)]), gap("Also made up.", [], [12]))
    good = reply(
        gap("No experiments.", [("designs.experiment", 0)]),
        gap("Rural access is thin.", [("thin_themes.9", 1)]),
    )
    router, provider = router_with(bad, good)
    found = run(router)
    assert len(provider.calls) == 2
    assert "cited counts or findings that don't exist" in provider.calls[1][1]
    assert [g.text for g in found.gaps] == ["No experiments.", "Rural access is thin."]
    assert len(found.usage) == 2


def test_at_most_eight_gaps_and_no_duplicates() -> None:
    items = [gap(f"Gap number {i}.", [("designs.survey", 2)]) for i in range(10)]
    items.insert(1, gap("gap NUMBER 0.", [("designs.survey", 2)]))
    router, _ = router_with(reply(*items))
    found = run(router)
    assert len(found.gaps) == 7  # the first 8 answers, one of them a duplicate
    assert found.gaps[0].text == "Gap number 0."


def test_failed_retry_keeps_the_first_answer() -> None:
    router, _ = router_with(reply(gap("Made up.", [("x.y", 1)])), ProviderError("timeout", "slow"))
    found = run(router)
    assert found.gaps == [] and found.dropped_count == 1 and len(found.usage) == 2


# ---------------------------------------------------------------- job

PAYLOAD = {
    "language": "en",
    "research_question": "Why do SMEs adopt AI slowly?",
    "methods": [m.model_dump() for m in METHODS],
    "themes": [t.model_dump() for t in THEMES],
    "findings": [f.model_dump() for f in FINDINGS],
}


def run_job(router: LLMRouter) -> dict[str, Any]:
    store = JobStore()
    job_id = store.create("gap_report", PAYLOAD)
    store.start(job_id)
    return make_gap_report(fake_services(router=router))(PAYLOAD, JobContext(job_id, store))


def test_job_result() -> None:
    router, _ = router_with(reply(gap("No experiments.", [("designs.experiment", 0)], [501])))
    result = run_job(router)
    assert result["prompt_version"] == "gaps@1"
    assert result["counts"]["countries"] == {"GH": 2, "KE": 1, "NG": 1}
    assert result["counts"]["thin_themes"] == [{"theme_id": 9, "source_count": 1}]
    assert result["gaps"] == [
        {
            "text": "No experiments.",
            "evidence": {"counts": {"designs.experiment": 0}, "finding_ids": [501]},
        }
    ]
    assert result["dropped_count"] == 0


def test_job_fails_when_every_provider_is_down() -> None:
    router, _ = router_with(ProviderError("server_error", "down"))
    with pytest.raises(JobFailure) as info:
        run_job(router)
    assert info.value.code == "provider_unavailable"


@pytest.mark.parametrize(
    "change",
    [
        {"research_question": ""},
        {"methods": [{"source_id": 1, "design": "astrology"}]},
        {"methods": [{"source_id": 1, "countries": ["Ghana"]}]},
        {"findings": [{"finding_id": 1, "source_id": 1, "text": ""}]},
        {"extra": True},
    ],
)
def test_bad_payloads_are_rejected(change: dict[str, Any]) -> None:
    with pytest.raises(ValueError):
        GapReportPayload.model_validate({**PAYLOAD, **change})
