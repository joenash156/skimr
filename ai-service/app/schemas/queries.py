"""``suggest_queries`` payload and result (contract 6.5, F21). Payloads are strict."""

from __future__ import annotations

from typing import Annotated

from pydantic import BaseModel, ConfigDict, Field, StringConstraints

from app.schemas.extract import Language

ThemeName = Annotated[str, StringConstraints(max_length=200)]
Keyword = Annotated[str, StringConstraints(max_length=100)]


class SuggestQueriesPayload(BaseModel):
    model_config = ConfigDict(extra="forbid")

    language: Language
    research_question: str = Field(min_length=1, max_length=2000)
    theme_names: list[ThemeName] = Field(default_factory=list, max_length=30)
    keywords: list[Keyword] = Field(default_factory=list, max_length=50)


class SuggestedQuery(BaseModel):
    text: str
    rationale: str


class SuggestQueriesResult(BaseModel):
    prompt_version: str
    queries: list[SuggestedQuery]
