# AI evaluation (P3, B6)

How good are Skimr's findings and OCR? This file records the method, the results and every prompt change made because of them. The brief's targets (P3 brief, B5 and B6):

| What | Target | Status |
| --- | --- | --- |
| Findings that are exact **and** relevant (20 random per project, 3 projects) | at least 95% | Pending: first run |
| OCR word accuracy, good-light photos | at least 90%, no Gemini fallback | Pending: photos |
| Poor-light photos | some pages under 60% confidence, so the Gemini fallback runs | Pending: photos |
| Tilted photos (one landscape, EXIF rotation) | at least 80% | Pending: photos |
| Peak memory on Render | under 450 MB | 439 MiB in Docker with `--memory=512m` (B5); Render not measured yet |
| Cold start on Render | measured before the demo | Pending |

## 1. Sample projects

All sources are the repo's test fixtures (`ai-service/tests/fixtures/`), so anyone can rerun the evaluation.

| Project | Output language | Sources | Research question |
| --- | --- | --- | --- |
| `en-pdfs` | English | PDFs 01–05 and the scanned PDF 10 | What helps and what holds back technology adoption in small and medium-sized enterprises? |
| `fr-es` | French | PDFs 06, 07 (French) and 08, 09 (Spanish) | Comment les PME adoptent-elles les technologies numériques, et avec quels effets ? |
| `mixed` | English | Every source type: PDF 03, the scanned PDF 10, three web pages (article, report, blog), pasted text (the first 4 pages of PDF 05), and one photographed page (good-light sheet 1, once it exists) | What barriers do small firms face when they adopt digital tools? |

## 2. Method

`python -m app.tools.evaluate run` sends each project through the real job handlers in the order PHP uses: `extract_source` for every source, then `cluster_project`, `synthesize` and `gap_report`. PHP's share of the work (mean vectors, the 5 sample chunks per source, up to 12 chunks per theme) is done the same way PHP will do it. Metadata lookups (OpenAlex, Crossref) and the LLMs are real. The fixture files are served from a fake host inside the HTTP client, so the download, SSRF guard and Cloudinary-upload code all run unchanged.

The **findings** are the `key_finding`s from `extract_source` plus the theme findings from `synthesize`. Twenty are picked at random per project, with a fixed seed (6), so the same run always gives the same sample.

Each finding is marked twice:

- **Exact:** the finding says what its quote says, with nothing added, generalised or overstated. The quote itself is always verbatim, because the service drops any quote that isn't (spec §6.4), and `review.md` shows the check again for every finding.
- **Relevant:** the finding matters for its theme or for the research question, and it is a result, not background or a definition.

The **score** is the share that are both exact and relevant.

The tool spaces LLM calls 7 seconds apart (`--pace`), and retries a call up to 3 times after a rate limit (waiting 60 s) or a 503 "high demand" overload (waiting 30 s). Gemini's free tier allows about 10 calls a minute, and neither error says anything about answer quality. The service itself doesn't do this: it falls back to Groq, and PHP retries the job.

**OCR accuracy** is the share of the sheet's words that Tesseract read, each counted as often as it occurs, ignoring case, punctuation and order (Tesseract may read a side column before the main text; that is a layout choice, not a misread word). The ground truth is each sheet's text layer from the source PDF (`tests/fixtures/images/expected.json`). A clean 200 DPI render of the three sheets scores 97–99.8% (`tests/test_photo_ocr.py` checks it in CI), which shows that the ground truth and the metric are sound.

## 3. How to run it

Everything runs in the service's Docker image, which has Tesseract and the embedding model. From `ai-service/`, in PowerShell:

```powershell
docker build -t skimr-ai:b6 .

# 1. The three projects (about 15 minutes; uses about 40 Gemini calls).
#    .env is mounted read-only for the API keys; nothing prints them.
docker run --rm -v "${PWD}\.env:/srv/.env:ro" -v "${PWD}\tests\fixtures:/fixtures:ro" `
  -v "${PWD}\eval-out:/out" skimr-ai:b6 `
  python -m app.tools.evaluate run --fixtures /fixtures --out /out

# 2. Read eval-out\<project>\review.md, mark exact and relevant (y/n) in review.csv, then:
docker run --rm -v "${PWD}\eval-out:/out" skimr-ai:b6 `
  python -m app.tools.evaluate score /out/en-pdfs/review.csv /out/fr-es/review.csv /out/mixed/review.csv

# 3. OCR accuracy of the photo sets (Tesseract, plus Gemini on pages under 60%).
docker run --rm -v "${PWD}\.env:/srv/.env:ro" -v "${PWD}\tests\fixtures:/fixtures:ro" `
  skimr-ai:b6 python -m app.tools.evaluate ocr --fixtures /fixtures

# 4. Cold start: leave the Render service idle for 15+ minutes first.
docker run --rm skimr-ai:b6 python -m app.tools.evaluate coldstart https://<service>.onrender.com
```

`eval-out/` holds fixture text and model output. The tool writes a `.gitignore` into it, so it is never committed. Only the tables below are kept. Use `--project mixed` to rerun a single project.

## 4. Results: findings

*Pending: the first run with the real Gemini key.*

| Project | Reviewed | Exact | Relevant | Both (score) |
| --- | --- | --- | --- | --- |
| en-pdfs | | | | |
| fr-es | | | | |
| mixed | | | | |
| **All** | | | | |

Per run, from `run.json`: sources ready, themes, findings, quotes dropped by the evidence check, LLM calls and tokens, time.

| Project | Run date | Model | Prompt versions | Sources ready | Themes | Findings | Dropped | LLM calls | Time |
| --- | --- | --- | --- | --- | --- | --- | --- | --- | --- |
| en-pdfs | 2026-12-04 (run 1) | gemini-3.5-flash-lite | methods@1, themes@1, synthesize@1, gaps@1 | 6 of 6 | 2 | 8 (key findings only; `synthesize` failed on Gemini overloads) | 2 (most items had no quote at all, see section 5) | 14 | 36 min |

The model is `gemini-3.5-flash-lite` because `gemini-flash-latest` answered 503/504 ("high demand") all afternoon on 4 Dec, and `gemini-2.5-flash` is closed to new API keys. Render should use the model the evaluation used (`GEMINI_MODEL`).

### What failed review, and why

*One line per finding marked n: its id, which mark failed, and the reason (for example "overstates: the quote reports one country, the finding says SMEs in general").*

## 5. Prompt changes

Every prompt change bumps its `PROMPT_VERSION` (PHP's cache keys use it) and is followed by a rerun.

| Date | Prompt | Version | Change | Because of | Score before → after |
| --- | --- | --- | --- | --- | --- |
| 2026-12-04 | every prompt (the JSON schema sent with it) | unchanged | Every key in the schema is required; nullable keys stay nullable (`app/llm/router.py`, `json_schema_for`) | Run 1: in 7 of 9 methods replies Gemini filled every `value` and left out `chunk_ordinal` and `quote`, which the schema marked optional, so the evidence check dropped them. Where quotes were given, 25 of 27 verified. | not scored yet |
| 2026-12-04 | `methods` | methods@2 | Says a field without its quote is deleted; `design` must be exactly one listed word; finding `text` is one sentence of at most 40 words | Run 1: one reply hit the output limit (very long finding texts), and one `design` value ran on for hundreds of characters | not scored yet |

Also found by run 1, not changed: 2 of 27 quotes failed because of the PDF text itself, not the model. Table cells were extracted in the middle of a sentence, and one word was split without a hyphen ("techni cal"). The evidence rule rightly treats those as not verbatim.

## 6. Results: OCR

*Pending: the photo sets (`tests/fixtures/images/README.md`).*

| Set | Sheet | Language | Tesseract confidence | Word accuracy | Sent to Gemini | Gemini accuracy |
| --- | --- | --- | --- | --- | --- | --- |
| | | | | | | |

Scanned PDF 10 (4 pages, 150 DPI greyscale, English) has no ground-truth text, so it is checked by its results instead: in the smoke run, Tesseract read it at a mean confidence of 95% (every page between 94% and 96%), its DOI was found on page 1, and it gave 14 chunks.

## 7. Demo preparation

The day before the demo:

1. Wake the Render service (`GET /health`), then run the demo project through the app end to end: sources, themes, synthesis, gaps. PHP caches every AI result (spec §6.5), so the demo replays those results instead of calling the LLMs live.
2. Check every theme has a name, and that no source is stuck in `processing`.
3. Measure the cold start (section 3, step 4) and write it here. On the day, open `/health` about 2 minutes before presenting.

| Measured | First `/health` (cold) | Second (warm) |
| --- | --- | --- |
| | | |
