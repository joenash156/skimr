"""evidence.verify (spec 6.4). Every branch is covered:

- normalize: one path, exercised by each kind of difference below
- verify: empty quote -> False; exact match -> True; hyphen-free match -> True; miss -> False
"""

from __future__ import annotations

import pytest

from app.pipeline.evidence import normalize, verify

CHUNK = (
    "Of the 312 firms surveyed in Accra and Kumasi, 62% of respondents cited cost as the\n"
    "primary barrier to adopt-\ning AI tools. The data were collected between 2021 and 2022"
    " through a structured ques\u00adtionnaire."
    " Le co\u00fbt \u00e9tait \u00ab le principal frein \u00bb"
    " selon les dirigeants. COVID-\n19 restrictions slowed the fieldwork."
)


@pytest.mark.parametrize(
    "quote",
    [
        "62% of respondents cited cost as the primary barrier",  # line break in the chunk
        "62%   OF RESPONDENTS cited   cost",  # case and spacing
        "primary barrier to adopting AI tools",  # hyphen line break joined
        "through a structured questionnaire",  # soft hyphen removed
        "Le co\u00fbt \u00e9tait \"le principal frein\"",  # guillemets made plain quotes
        "COVID-19 restrictions slowed the fieldwork",  # hyphen kept by the PDF, quoted with one
        "collected between 2021 and 2022",  # plain
    ],
)
def test_verbatim_quotes_pass(quote: str) -> None:
    assert verify(quote, CHUNK)


def test_smart_quotes_and_dashes_match_plain_ones() -> None:
    chunk = "The so-called \u201cdigital divide\u201d \u2014 the gap between firms \u2014 widened."
    assert verify('so-called "digital divide" - the gap between firms - widened', chunk)
    assert verify("the so\u2011called \u00abdigital divide\u00bb", chunk)  # guillemets too


def test_ligatures_and_full_width_forms_match() -> None:
    assert verify("efficient firms", "Only e\ufb03cient \uff46irms survived.")


@pytest.mark.parametrize(
    "quote",
    [
        "62% of respondents cited price as the primary barrier",  # one word changed
        "62% of respondents ... primary barrier",  # shortened with an ellipsis
        "Of the 312 firms surveyed in Lagos",  # wrong place
        "cost was the main barrier for most firms",  # paraphrase
        "the primary barrier to adopt ing AI tools",  # broken differently
    ],
)
def test_changed_quotes_fail(quote: str) -> None:
    assert not verify(quote, CHUNK)


@pytest.mark.parametrize("quote", ["", "   ", "\u200b\u00ad", "\n\t"])
def test_empty_quote_fails(quote: str) -> None:
    assert not verify(quote, CHUNK)


def test_quote_longer_than_chunk_fails() -> None:
    assert not verify(CHUNK + " and more", CHUNK)


def test_normalize() -> None:
    raw = "  The \u201cBIG\u201d\u2014de-\n  cision\u00a0here "
    assert normalize(raw) == 'the"big"-decision here'
