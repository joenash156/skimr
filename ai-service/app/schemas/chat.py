"""``chat_answer`` payload and result (contract 6.8, F15 stretch).

PHP picks the chunks (the top 8 for the question) and the last 6 messages of the
thread, and sends real ids; the result echoes them back.
"""

from __future__ import annotations

from typing import Literal

from pydantic import BaseModel, ConfigDict, Field, field_validator

from app.schemas.extract import Language
from app.schemas.themes import MAX_CHUNK_CHARS, Interpretation, SynthesisFinding

MAX_CHAT_CHUNKS = 8
MAX_HISTORY = 6
MAX_QUESTION_CHARS = 1000
MAX_MESSAGE_CHARS = 4000


class _Strict(BaseModel):
    model_config = ConfigDict(extra="forbid")


class ChatChunk(_Strict):
    chunk_id: int
    source_id: int
    text: str = Field(min_length=1, max_length=MAX_CHUNK_CHARS)


class ChatMessage(_Strict):
    role: Literal["user", "assistant"]
    text: str = Field(min_length=1, max_length=MAX_MESSAGE_CHARS)


class ChatAnswerPayload(_Strict):
    language: Language
    question: str = Field(min_length=1, max_length=MAX_QUESTION_CHARS)
    # Empty when the project search found nothing: the answer is then "not_supported"
    # without an LLM call.
    chunks: list[ChatChunk] = Field(default_factory=list, max_length=MAX_CHAT_CHUNKS)
    history: list[ChatMessage] = Field(default_factory=list, max_length=MAX_HISTORY)

    @field_validator("question")
    @classmethod
    def _not_blank(cls, question: str) -> str:
        if not question.strip():
            raise ValueError("question must not be blank")
        return question

    @field_validator("chunks")
    @classmethod
    def _unique_chunks(cls, chunks: list[ChatChunk]) -> list[ChatChunk]:
        if len({c.chunk_id for c in chunks}) != len(chunks):
            raise ValueError("chunk_id must be unique")
        return chunks


ChatReason = Literal["not_supported"]


class ChatAnswerResult(BaseModel):
    prompt_version: str
    answer: str | None
    findings: list[SynthesisFinding] = Field(default_factory=list)
    interpretations: list[Interpretation] = Field(default_factory=list)
    reason: ChatReason | None = None
    dropped_count: int = Field(default=0, ge=0)
