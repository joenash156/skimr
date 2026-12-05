"""Prompt files (``app/prompts/<name>.md``), each starting with its ``PROMPT_VERSION``.

Bump the version whenever a prompt changes: PHP puts it in ``ai_cache`` keys (spec 6.5),
so old cached answers stop being reused.
"""

from __future__ import annotations

import re
from dataclasses import dataclass
from functools import cache
from pathlib import Path

from app.schemas.extract import Language

# How the user message names the output language (spec 6.5: the interface language).
LANGUAGE_NAMES: dict[Language, str] = {"en": "English", "fr": "French", "es": "Spanish"}

_DIR = Path(__file__).resolve().parent
_HEADER = re.compile(r"^PROMPT_VERSION:\s*([a-z_]+@\d+)\s*\n---\s*\n")
_SOURCE_TAG = re.compile(r"<\s*/?\s*source_excerpt", re.IGNORECASE)


@dataclass(frozen=True)
class Prompt:
    version: str
    text: str


@cache
def load_prompt(name: str) -> Prompt:
    raw = (_DIR / f"{name}.md").read_text(encoding="utf-8").replace("\r\n", "\n")
    match = _HEADER.match(raw)
    if match is None:
        raise ValueError(f"Prompt {name} has no PROMPT_VERSION header")
    return Prompt(version=match.group(1), text=raw[match.end() :].strip())


def excerpt(text: str, **attributes: object) -> str:
    """Wrap untrusted source text as data. Tags inside the text are defused."""
    attrs = " ".join(f'{key}="{value}"' for key, value in attributes.items())
    safe = _SOURCE_TAG.sub("[source_excerpt", text)
    return f"<source_excerpt {attrs}>\n{safe}\n</source_excerpt>"
