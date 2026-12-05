"""``chat_answer`` (contract 6.8, F15 stretch): one question answered from its chunks.

If every provider is down the job fails with ``provider_unavailable``, so PHP can show
"try again" instead of a "not supported" that would blame the user's sources.
"""

from __future__ import annotations

from typing import Any

from app.jobs.runner import Handler, JobContext, JobFailure
from app.llm.router import ProviderUnavailable
from app.pipeline.chat import answer_question
from app.prompts import load_prompt
from app.schemas.chat import ChatAnswerPayload, ChatAnswerResult
from app.services import Services


def make_chat_answer(services: Services) -> Handler:
    def run(payload: dict[str, Any], ctx: JobContext) -> dict[str, Any]:
        request = ChatAnswerPayload.model_validate(payload)
        try:
            outcome = answer_question(
                services.router,
                request.question,
                request.chunks,
                request.history,
                request.language,
            )
        except ProviderUnavailable as exc:
            for record in exc.usage:
                ctx.add_usage(record)
            raise JobFailure("provider_unavailable", "Every LLM provider failed") from exc
        for record in outcome.usage:
            ctx.add_usage(record)
        result = ChatAnswerResult(
            prompt_version=load_prompt("chat").version,
            answer=outcome.answer,
            findings=outcome.checked.findings,
            interpretations=outcome.checked.interpretations,
            reason=outcome.reason,
            dropped_count=outcome.checked.dropped,
        )
        return result.model_dump(mode="json")

    return run
