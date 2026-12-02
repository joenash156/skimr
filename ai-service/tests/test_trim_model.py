"""app.tools.trim_model on a tiny tokenizer and model built here (no download).

The real model is checked by the Docker build (``--check``) and by the opt-in test at
the bottom (``SKIMR_REAL_MODEL=1``).
"""

from __future__ import annotations

import json
import os
from pathlib import Path

import numpy as np
import pytest

onnx = pytest.importorskip("onnx")  # build-time dependency, in requirements-dev.txt
from onnx import TensorProto, helper, numpy_helper  # noqa: E402
from tokenizers import Tokenizer, models, pre_tokenizers, processors  # noqa: E402

from app.tools.trim_model import MODEL_FILE, check, keep_piece, main, trim  # noqa: E402

SPACE = chr(0x2581)  # the Metaspace marker
PIECES = [
    "<s>", "<pad>", "</s>", "<unk>",
    SPACE + "the", SPACE + "caf" + chr(0xE9), SPACE + chr(0x3B2),  # Latin, Latin, Greek
    SPACE + chr(0x4F60) + chr(0x597D),  # Chinese: dropped
    SPACE + "firms", SPACE + chr(0x43C) + chr(0x438) + chr(0x440),  # Latin, Cyrillic: dropped
    SPACE, "s", "<mask>",
]
DIM = 4


@pytest.mark.parametrize(
    ("piece", "kept"),
    [
        ("hello", True),
        (SPACE + "na" + chr(0xEF) + "ve", True),  # naive with diaeresis
        (chr(0x153) + "uvre", True),  # oe ligature
        (chr(0x3B2), True),  # Greek beta
        (chr(0x3C7) + chr(0xB2), True),  # chi squared
        (chr(0xB5), True),  # micro sign: compatibility form is Greek mu
        (chr(0xBA), True),  # Spanish ordinal: compatibility form is "o"
        (chr(0x2265) + chr(0xB1) + chr(0xD7), True),  # >=, +-, times
        (chr(0x301), True),  # combining accent
        (chr(0x665), True),  # Arabic-Indic digit: a number, harmless
        (chr(0x4F60), False),  # Chinese
        (chr(0x43C), False),  # Cyrillic
        (chr(0x645), False),  # Arabic letter
        ("ab" + chr(0x5D0), False),  # mixed with Hebrew
    ],
)
def test_keep_piece(piece: str, kept: bool) -> None:
    assert keep_piece(piece) is kept


def build_model(folder: Path) -> np.ndarray:
    folder.mkdir()
    vocab = [(p, -float(i)) for i, p in enumerate(PIECES)]
    tok = Tokenizer(models.Unigram(vocab, unk_id=3, byte_fallback=False))
    tok.pre_tokenizer = pre_tokenizers.Metaspace()
    tok.post_processor = processors.TemplateProcessing(
        single="<s> $A </s>", special_tokens=[("<s>", 0), ("</s>", 2)]
    )
    tok.add_special_tokens(["<s>", "<pad>", "</s>", "<unk>", "<mask>"])
    tok.enable_padding(pad_id=1, pad_token="<pad>")
    tok.save(str(folder / "tokenizer.json"))
    decoder = {str(i): {"content": p, "special": True}
               for i, p in enumerate(PIECES) if p.startswith("<")}
    (folder / "tokenizer_config.json").write_text(
        json.dumps({"added_tokens_decoder": decoder, "pad_token": "<pad>", "model_max_length": 128})
    )
    (folder / "config.json").write_text(json.dumps({"vocab_size": len(PIECES) + 2}))
    (folder / "special_tokens_map.json").write_text(json.dumps({"pad_token": "<pad>"}))

    table = np.arange((len(PIECES) + 2) * DIM, dtype=np.float16).reshape(-1, DIM)  # padded rows
    graph = helper.make_graph(
        [helper.make_node("Gather", ["word_embeddings", "input_ids"], ["last_hidden_state"])],
        "tiny",
        [helper.make_tensor_value_info("input_ids", TensorProto.INT64, ["b", "s"])],
        [helper.make_tensor_value_info("last_hidden_state", TensorProto.FLOAT16, ["b", "s", DIM])],
        [numpy_helper.from_array(table, "word_embeddings")],
    )
    onnx.save(helper.make_model(graph), str(folder / MODEL_FILE))
    return table


def test_trim_renumbers_tokens_and_keeps_matching_rows(tmp_path: Path) -> None:
    table = build_model(tmp_path / "full")
    out = tmp_path / "trimmed"
    report = trim(tmp_path / "full", out)

    kept_old_ids = [i for i, p in enumerate(PIECES) if keep_piece(p)]
    assert (report.total, report.kept) == (len(PIECES), len(kept_old_ids))
    assert report.kept == len(PIECES) - 2  # the Chinese and the Cyrillic piece

    tok = json.loads((out / "tokenizer.json").read_text(encoding="utf-8"))
    pieces = [p for p, _ in tok["model"]["vocab"]]
    assert pieces == [PIECES[i] for i in kept_old_ids]
    assert pieces[:4] == ["<s>", "<pad>", "</s>", "<unk>"]  # special ids unchanged
    assert tok["model"]["unk_id"] == 3
    assert {t["content"]: t["id"] for t in tok["added_tokens"]}["<mask>"] == len(pieces) - 1
    assert tok["post_processor"]["special_tokens"]["</s>"]["ids"] == [2]
    assert tok["padding"]["pad_id"] == 1

    config = json.loads((out / "tokenizer_config.json").read_text())
    assert config["added_tokens_decoder"][str(len(pieces) - 1)]["content"] == "<mask>"
    assert json.loads((out / "config.json").read_text())["vocab_size"] == len(pieces)
    assert (out / "special_tokens_map.json").is_file()  # other files copied

    model = onnx.load(str(out / MODEL_FILE))
    rows = numpy_helper.to_array(model.graph.initializer[0])
    assert rows.shape == (len(pieces), DIM)
    assert np.array_equal(rows, table[kept_old_ids])  # each kept token keeps its vector


def test_trimmed_tokenizer_gives_the_same_tokens_for_latin_text(tmp_path: Path) -> None:
    build_model(tmp_path / "full")
    trim(tmp_path / "full", tmp_path / "trimmed")
    full = Tokenizer.from_file(str(tmp_path / "full" / "tokenizer.json"))
    trimmed = Tokenizer.from_file(str(tmp_path / "trimmed" / "tokenizer.json"))
    text = "the caf" + chr(0xE9) + " firms " + chr(0x3B2)
    assert full.encode(text).tokens == trimmed.encode(text).tokens
    chinese = chr(0x4F60) + chr(0x597D)
    assert 3 in trimmed.encode(chinese).ids  # other scripts become <unk> (id 3)


def test_rejects_a_model_without_a_word_embedding_gather(tmp_path: Path) -> None:
    build_model(tmp_path / "full")
    model = onnx.load(str(tmp_path / "full" / MODEL_FILE))
    model.graph.node[0].input[1] = "something_else"
    onnx.save(model, str(tmp_path / "full" / MODEL_FILE))
    with pytest.raises(ValueError, match="word-embedding"):
        trim(tmp_path / "full", tmp_path / "trimmed")


def test_rejects_a_non_unigram_tokenizer(tmp_path: Path) -> None:
    build_model(tmp_path / "full")
    path = tmp_path / "full" / "tokenizer.json"
    data = json.loads(path.read_text(encoding="utf-8"))
    data["model"]["type"] = "WordPiece"
    path.write_text(json.dumps(data), encoding="utf-8")
    with pytest.raises(ValueError, match="Unigram"):
        trim(tmp_path / "full", tmp_path / "trimmed")


def test_cli_without_check(tmp_path: Path, capsys: pytest.CaptureFixture[str]) -> None:
    build_model(tmp_path / "full")
    assert main(["--source", str(tmp_path / "full"), "--out", str(tmp_path / "t")]) == 0
    assert f"Kept {len(PIECES) - 2} of {len(PIECES)} tokens" in capsys.readouterr().out


@pytest.mark.skipif(
    os.environ.get("SKIMR_REAL_MODEL") != "1",
    reason="downloads the 220 MB model; run with SKIMR_REAL_MODEL=1",
)
def test_real_model_trims_to_identical_embeddings(tmp_path: Path) -> None:
    from app.tools.trim_model import download

    source = download()
    report = trim(source, tmp_path / "trimmed")
    assert report.kept < report.total * 0.6
    assert check(source, tmp_path / "trimmed") > 0.9999
