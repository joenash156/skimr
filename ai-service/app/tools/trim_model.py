"""Trim the embedding model's vocabulary to the scripts Skimr's sources use (build time only).

Why: ``paraphrase-multilingual-MiniLM-L12-v2`` has a 250,000-entry vocabulary for ~50
languages. Its tokenizer takes about 250 MB of RAM and its vocabulary table about 190 MB,
which does not fit Render's 512 MB next to the app. Sources are English, French or
Spanish, so only Latin-script tokens are ever produced; Greek is kept for statistics
(beta, alpha, chi, mu), plus every digit, punctuation mark, symbol and combining mark.
That is under half the vocabulary.

How: the kept tokens are renumbered in order (the special tokens 0-3 keep their ids),
the tokenizer files are rewritten with the new ids, and the model's word-embedding table
keeps only the matching rows. Nothing else in the model changes, so for text in the
kept scripts the tokens and the embeddings are exactly the same as the full model's.
Text in other scripts (Chinese, Arabic, Cyrillic...) becomes ``<unk>``.

Run by the Docker build (``--check`` compares against the full model and fails the
build on any difference):

    python -m app.tools.trim_model --out /model --check

Needs ``onnx`` (requirements-model.txt), which the running service never imports.
"""

from __future__ import annotations

import argparse
import json
import shutil
import sys
import unicodedata
from dataclasses import dataclass
from pathlib import Path
from typing import Any

import numpy as np

MODEL_NAME = "sentence-transformers/paraphrase-multilingual-MiniLM-L12-v2"
MODEL_FILE = "model_optimized.onnx"
TOKENIZER_FILES = ("tokenizer.json", "tokenizer_config.json", "config.json")
_KEEP_NAMES = ("LATIN", "GREEK", "COMBINING")
_KEEP_CATEGORIES = "PNSZM"  # punctuation, numbers, symbols, separators, marks

# Sentences the check compares between the full and the trimmed model. Escapes, not
# literal characters, so nothing invisible hides in the source.
CHECK_TEXTS = (
    "Of the 312 firms surveyed in Accra, 62% cited cost as the main barrier"
    " (\u03b2 = 0.41, p < .01).",
    "Les dirigeants des PME tunisiennes \u00ab cr\u00e9ent \u00bb une culture d\u2019entreprise"
    " familiale ; \u0153uvre, \u00e7a, na\u00efve.",
    "La adopci\u00f3n de la tecnolog\u00eda en las mipymes espa\u00f1olas creci\u00f3 un 1.\u00ba"
    " trimestre \u2014 \u00bfpor qu\u00e9? \u00a1S\u00ed!",
    "Cronbach\u2019s \u03b1 \u2265 0.8, \u03c7\u00b2(4) = 12.3,"
    " \u00b5 \u00b1 \u03c3, 5 \u00d7 10\u207b\u00b3.",
    "FinTech, e-commerce, COVID-19 and AI adoption among SMEs in Ghana"
    " and C\u00f4te d\u2019Ivoire.",
)


def _char_kept(ch: str) -> bool:
    if ch.isascii() or unicodedata.category(ch)[0] in _KEEP_CATEGORIES:
        return True
    return unicodedata.name(ch, "").startswith(_KEEP_NAMES)


def keep_piece(piece: str) -> bool:
    """True if every character is Latin, Greek, or a digit/punctuation/symbol/mark.

    A character is also kept when its compatibility form is (``\u00b5`` is Greek mu,
    ``\u00aa`` is ``a``).
    """
    return all(
        _char_kept(ch) or all(_char_kept(c) for c in unicodedata.normalize("NFKC", ch))
        for ch in piece
    )


@dataclass(frozen=True)
class TrimReport:
    total: int
    kept: int


def _remap_post_processor(post: dict[str, Any] | None, remap: dict[int, int]) -> None:
    if post is None:
        return
    kind = post.get("type")
    if kind == "TemplateProcessing":
        for token in post["special_tokens"].values():
            token["ids"] = [remap[i] for i in token["ids"]]
    elif kind in {"RobertaProcessing", "BertProcessing"}:
        for key in ("sep", "cls"):
            post[key] = [post[key][0], remap[post[key][1]]]
    elif kind == "Sequence":
        for step in post["processors"]:
            _remap_post_processor(step, remap)
    elif kind not in {"ByteLevel"}:
        raise ValueError(f"Unsupported tokenizer post-processor: {kind}")


def _word_embeddings(model: Any) -> Any:
    """The initializer gathered by ``input_ids``: the word-embedding table."""
    initializers = {t.name: t for t in model.graph.initializer}
    for node in model.graph.node:
        is_lookup = node.op_type == "Gather" and list(node.input[1:]) == ["input_ids"]
        if is_lookup and node.input[0] in initializers:
            return initializers[node.input[0]]
    raise ValueError("No word-embedding Gather on input_ids found in the model")


def trim(source: Path, out: Path) -> TrimReport:
    """Write a trimmed copy of the model folder ``source`` into ``out``."""
    import onnx  # build-time dependency only
    from onnx import numpy_helper

    out.mkdir(parents=True, exist_ok=True)
    tokenizer = json.loads((source / "tokenizer.json").read_text(encoding="utf-8"))
    model_section = tokenizer["model"]
    if model_section.get("type") != "Unigram":
        raise ValueError(f"Expected a Unigram tokenizer, got {model_section.get('type')}")
    vocab: list[list[Any]] = model_section["vocab"]
    special = {int(t["id"]) for t in tokenizer.get("added_tokens", [])}
    unk = int(model_section["unk_id"])
    keep = sorted(
        {i for i, (piece, _) in enumerate(vocab) if keep_piece(piece)} | special | {unk}
    )
    remap = {old: new for new, old in enumerate(keep)}

    model_section["vocab"] = [vocab[i] for i in keep]
    model_section["unk_id"] = remap[unk]
    for token in tokenizer.get("added_tokens", []):
        token["id"] = remap[int(token["id"])]
    _remap_post_processor(tokenizer.get("post_processor"), remap)
    if tokenizer.get("padding"):
        tokenizer["padding"]["pad_id"] = remap[int(tokenizer["padding"]["pad_id"])]
    (out / "tokenizer.json").write_text(
        json.dumps(tokenizer, ensure_ascii=False), encoding="utf-8"
    )

    tokenizer_config = json.loads((source / "tokenizer_config.json").read_text(encoding="utf-8"))
    decoder = tokenizer_config.get("added_tokens_decoder")
    if isinstance(decoder, dict):
        tokenizer_config["added_tokens_decoder"] = {
            str(remap[int(old)]): value for old, value in decoder.items()
        }
    (out / "tokenizer_config.json").write_text(json.dumps(tokenizer_config), encoding="utf-8")

    config_path = source / "config.json"
    if config_path.exists():
        config = json.loads(config_path.read_text(encoding="utf-8"))
        config["vocab_size"] = len(keep)
        (out / "config.json").write_text(json.dumps(config), encoding="utf-8")

    for extra in source.iterdir():
        if extra.is_file() and extra.name not in {*TOKENIZER_FILES, MODEL_FILE}:
            shutil.copyfile(extra, out / extra.name)

    model = onnx.load(str(source / MODEL_FILE))
    table = _word_embeddings(model)
    rows = numpy_helper.to_array(table)
    if keep[-1] >= rows.shape[0]:
        raise ValueError("The tokenizer has more tokens than the model's embedding table")
    table.CopyFrom(numpy_helper.from_array(np.ascontiguousarray(rows[keep]), table.name))
    onnx.save(model, str(out / MODEL_FILE))
    return TrimReport(total=len(vocab), kept=len(keep))


def check(source: Path, out: Path, texts: tuple[str, ...] = CHECK_TEXTS) -> float:
    """Same tokens and (near-)identical vectors as the full model. Returns the lowest cosine."""
    from fastembed import TextEmbedding
    from tokenizers import Tokenizer

    full_tok = Tokenizer.from_file(str(source / "tokenizer.json"))
    trimmed_tok = Tokenizer.from_file(str(out / "tokenizer.json"))
    for text in texts:
        full, trimmed = full_tok.encode(text).tokens, trimmed_tok.encode(text).tokens
        if full != trimmed:
            raise AssertionError(f"Tokens differ for {text!r}: {full} != {trimmed}")
    vectors = []
    for folder in (source, out):
        model = TextEmbedding(MODEL_NAME, specific_model_path=str(folder))
        vectors.append(np.asarray(list(model.embed(list(texts)))))
        del model
    a, b = (v / np.linalg.norm(v, axis=1, keepdims=True) for v in vectors)
    return float(np.min(np.sum(a * b, axis=1)))


def download() -> Path:
    """The full model's folder, downloaded by fastembed if needed (not loaded)."""
    from fastembed import TextEmbedding

    model = TextEmbedding(MODEL_NAME, lazy_load=True)
    folder = getattr(model.model, "_model_dir", None)  # fastembed keeps it on the inner model
    if folder is None:
        raise RuntimeError("fastembed did not report where it downloaded the model")
    return Path(folder)


def main(argv: list[str] | None = None) -> int:
    parser = argparse.ArgumentParser(description=__doc__.split("\n", 1)[0])
    parser.add_argument("--out", type=Path, required=True, help="folder for the trimmed model")
    parser.add_argument("--source", type=Path, help="full model folder (default: download it)")
    parser.add_argument("--check", action="store_true", help="compare with the full model")
    args = parser.parse_args(argv)
    source = args.source or download()
    report = trim(source, args.out)
    print(f"Kept {report.kept:,} of {report.total:,} tokens ({report.kept / report.total:.0%})")
    if args.check:
        lowest = check(source, args.out)
        print(f"Check: identical tokens; lowest cosine to the full model {lowest:.6f}")
        if lowest < 0.9999:
            print("The trimmed model differs from the full one", file=sys.stderr)
            return 1
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
