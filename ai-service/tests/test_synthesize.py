"""Synthesis checks (spec 6.4) and the retry rule (app/pipeline/synthesize.py)."""

from __future__ import annotations

import json
from typing import Any

import pytest

from app.llm.base import ProviderError
from app.llm.router import LLMRouter, ProviderUnavailable
from app.pipeline.synthesize import (
    MAX_FINDINGS,
    MAX_INPUT_CHARS,
    MAX_INTERPRETATIONS,
    SynthesisReply,
    check_reply,
    select_chunks,
    synthesize_theme,
)
from app.prompts import load_prompt
from app.schemas.themes import SynthesisChunk
from tests.fakes import FakeProvider

COST = "Overall, 62% of respondents cited cost as the primary barrier to adopting cloud tools."
SKILLS = "Owner-managers reported that a lack of digital skills slowed adoption in rural firms."
SHOWN = {4812: COST, 4813: SKILLS}


def chunk(chunk_id: int, text: str, source_id: int = 41) -> SynthesisChunk:
    return SynthesisChunk(
        chunk_id=chunk_id, source_id=source_id, source_type="journal_article", text=text
    )


CHUNKS = [chunk(4812, COST), chunk(4813, SKILLS, source_id=42)]


def finding(key: str, chunk_id: int | None, quote: str | None, text: str = "A finding.") -> Any:
    return {"key": key, "text": text, "chunk_id": chunk_id, "quote": quote}


GOOD_F1 = finding("f1", 4812, "62% of respondents cited cost as the primary barrier", "Cost.")
GOOD_F2 = finding("f2", 4813, "a lack of digital skills slowed adoption in rural firms", "Skills.")


def reply(findings: list[Any], interpretations: list[Any] | None = None) -> SynthesisReply:
    return SynthesisReply.model_validate(
        {"findings": findings, "interpretations": interpretations or []}
    )


def text(findings: list[Any], interpretations: list[Any] | None = None) -> str:
    return json.dumps({"findings": findings, "interpretations": interpretations or []})


# ---------------------------------------------------------------- check_reply


def test_good_items_are_kept() -> None:
    interp = {"text": "Cost and skills both matter.", "supported_by": ["f1", "f2", "f1"]}
    checked = check_reply(reply([GOOD_F1, GOOD_F2], [interp]), SHOWN)
    assert (checked.total, checked.dropped, checked.kept) == (3, 0, 3)
    assert [f.key for f in checked.findings] == ["f1", "f2"]
    assert checked.findings[0].chunk_id == 4812
    assert checked.interpretations[0].supported_by == ["f1", "f2"]  # repeats removed


@pytest.mark.parametrize(
    ("bad", "reason"),
    [
        (finding("f9", 9999, "62% of respondents cited cost as the primary barrier"), "chunk_id"),
        (finding("f9", None, "62% of respondents cited cost as the primary barrier"), "chunk_id"),
        (finding("f9", 4812, "71% of respondents cited cost as the primary barrier"), "quote"),
        (finding("f9", 4812, None), "quote"),
        (finding("f9", 4812, "cost"), "quote"),  # too short to be evidence
        (finding("f9", 4813, "62% of respondents cited cost as the primary barrier"), "quote"),
        (finding("", 4812, "62% of respondents cited cost as the primary barrier"), "key"),
        (finding("f1", 4813, "a lack of digital skills slowed adoption"), "key"),  # repeated
    ],
)
def test_bad_findings_are_dropped(bad: Any, reason: str) -> None:
    checked = check_reply(reply([GOOD_F1, bad]), SHOWN)
    assert [f.key for f in checked.findings] == ["f1"]
    assert (checked.total, checked.dropped) == (2, 1)
    assert checked.failures[0].startswith("findings[1]")
    assert reason in checked.failures[0]


def test_quote_matching_is_normalised() -> None:
    spaced = finding("f1", 4812, "62%  of RESPONDENTS cited cost as the primary  barrier")
    checked = check_reply(reply([spaced]), SHOWN)
    assert checked.dropped == 0


def test_empty_items_are_not_claims() -> None:
    blank = finding("f2", 4812, "anything", text="   ")
    checked = check_reply(reply([GOOD_F1, blank], [{"text": " ", "supported_by": []}]), SHOWN)
    assert (checked.total, checked.dropped) == (1, 0)


@pytest.mark.parametrize("support", [[], ["f3"], ["f1", "f2"]])
def test_interpretations_need_kept_findings(support: list[str]) -> None:
    bad_f2 = finding("f2", 4813, "not in the excerpt at all, made up")
    interp = {"text": "An interpretation.", "supported_by": support}
    checked = check_reply(reply([GOOD_F1, bad_f2], [interp]), SHOWN)
    assert checked.interpretations == []
    assert "interpretations[0]" in checked.failures[-1]
    assert (checked.total, checked.dropped) == (3, 2)


def test_long_lists_are_capped() -> None:
    many = [
        finding(f"f{i}", 4812, "62% of respondents cited cost as the primary barrier")
        for i in range(MAX_FINDINGS + 3)
    ]
    interps = [{"text": f"I{i}.", "supported_by": ["f0"]} for i in range(MAX_INTERPRETATIONS + 2)]
    checked = check_reply(reply(many, interps), SHOWN)
    assert len(checked.findings) == MAX_FINDINGS
    assert len(checked.interpretations) == MAX_INTERPRETATIONS


def test_text_is_tidied_and_keys_trimmed() -> None:
    messy = dict(GOOD_F1, key="  f1 ", text="  Cost   was\nthe barrier.  ")
    checked = check_reply(reply([messy]), SHOWN)
    assert checked.findings[0].key == "f1"
    assert checked.findings[0].text == "Cost was the barrier."


# ---------------------------------------------------------------- select_chunks


def test_select_chunks_keeps_order_within_budget() -> None:
    big = [chunk(i, "x" * 9_000) for i in range(4)]
    assert [c.chunk_id for c in select_chunks(big)] == [0, 1]
    huge = [chunk(1, "y" * 20_000), chunk(2, "z" * (MAX_INPUT_CHARS - 19_999))]
    assert [c.chunk_id for c in select_chunks(huge)] == [1]


# ---------------------------------------------------------------- synthesize_theme


def run(provider_script: list[Any], chunks: list[SynthesisChunk] = CHUNKS) -> Any:
    provider = FakeProvider("gemini", provider_script)
    result = synthesize_theme(
        LLMRouter([provider]),
        "Cost barriers",
        "Why firms hold back.",
        "What slows SMEs?",
        chunks,
        "es",
    )
    return result, provider


def test_one_call_when_items_verify() -> None:
    interp = {"text": "Both.", "supported_by": ["f1", "f2"]}
    result, provider = run([text([GOOD_F1, GOOD_F2], [interp])])
    assert len(provider.calls) == 1
    assert result.checked.kept == 3
    system, user = provider.calls[0]
    assert system == load_prompt("synthesize").text
    assert "Output language: Spanish." in user
    assert user.endswith(
        'Write every "text" in Spanish, even when the excerpts are in another language.'
        " Quotes stay exactly as they are in the excerpt."
    )
    assert "<theme_name>Cost barriers</theme_name>" in user
    assert "<research_question>What slows SMEs?</research_question>" in user
    assert 'chunk_id="4812" source_id="41" source_type="journal_article"' in user
    assert [u.outcome for u in result.usage] == ["ok"]


def test_no_research_question_is_said_plainly() -> None:
    provider = FakeProvider("gemini", [text([GOOD_F1])])
    synthesize_theme(LLMRouter([provider]), "T", "", "  ", CHUNKS, "en")
    assert "<research_question>(none given)</research_question>" in provider.calls[0][1]


def test_more_than_30_percent_dropped_retries_once_and_keeps_the_better() -> None:
    bad = finding("f2", 4813, "invented sentence that is not there")
    result, provider = run([text([GOOD_F1, bad]), text([GOOD_F1, GOOD_F2])])
    assert len(provider.calls) == 2
    assert "findings[1] (quote is not a verbatim copy" in provider.calls[1][1]
    assert result.checked.kept == 2
    assert result.checked.dropped == 0
    assert len(result.usage) == 2


def test_a_worse_retry_is_ignored() -> None:
    bad = finding("f2", 4813, "invented sentence that is not there")
    result, provider = run([text([GOOD_F1, bad]), text([bad])])
    assert len(provider.calls) == 2
    assert [f.key for f in result.checked.findings] == ["f1"]
    assert result.checked.dropped == 1


def test_30_percent_or_less_is_not_retried() -> None:
    bad = finding("f4", 4813, "invented sentence that is not there")
    three = [GOOD_F1, GOOD_F2, dict(GOOD_F1, key="f3")]
    result, provider = run([text([*three, bad])])  # 1 of 4 = 25%
    assert len(provider.calls) == 1
    assert result.checked.dropped == 1


def test_empty_answer_is_not_retried() -> None:
    result, provider = run([text([])])
    assert len(provider.calls) == 1
    assert result.checked.total == 0


def test_chunks_left_out_of_the_prompt_cannot_be_cited() -> None:
    chunks = [chunk(1, "a" * 20_000), chunk(2, "b" * 10_000), chunk(4812, COST)]
    result, provider = run([text([GOOD_F1])], chunks)
    assert 'chunk_id="4812"' not in provider.calls[0][1]
    assert result.checked.findings == []


def test_retry_outage_keeps_the_first_answer() -> None:
    bad = finding("f2", 4813, "invented sentence that is not there")
    result, _ = run([text([GOOD_F1, bad]), ProviderError("server_error", "503")])
    assert [f.key for f in result.checked.findings] == ["f1"]
    assert [u.outcome for u in result.usage] == ["ok", "server_error"]


def test_first_call_outage_raises() -> None:
    with pytest.raises(ProviderUnavailable):
        run([ProviderError("rate_limited", "429")])
