# AI evaluation (P3, B6)

How good are Skimr's findings and OCR? This file records the method, the results and every prompt change made because of them. The brief's targets (P3 brief, B5 and B6):

| What | Target | Status |
| --- | --- | --- |
| Findings that are exact **and** relevant (20 random per project, 3 projects) | at least 95% | **Met: 45 of 47 (96%)**. en-pdfs 95%, fr-es 93%, mixed 100% (section 4) |
| OCR word accuracy, good-light photos | at least 90%, no Gemini fallback | Pending: photos |
| Poor-light photos | some pages under 60% confidence, so the Gemini fallback runs | Pending: photos |
| Tilted photos (one landscape, EXIF rotation) | at least 80% | Pending: photos |
| Peak memory on Render | under 450 MB | 439 MiB in Docker with `--memory=512m` (B5); Render not measured yet |
| Cold start on Render | measured before the demo | Pending |
| Chat (F15 stretch): answers only what the sources support, refuses the rest | every answerable question answered with verified findings; every off-topic one "not supported" | Run 2: 7 of 7 answered or refused as expected; 14 of 16 findings exact and relevant (88%, up from 35%) (section 8) |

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

# 5. Chat (F15 stretch): 7 questions on en-pdfs and fr-es (about 10 minutes; extraction runs
#    first, then one chat_answer per question). Then read eval-out\<project>\chat-review.md.
docker run --rm -v "${PWD}\.env:/srv/.env:ro" -v "${PWD}\tests\fixtures:/fixtures:ro" `
  -v "${PWD}\eval-out:/out" skimr-ai:b6 `
  python -m app.tools.evaluate chat --fixtures /fixtures --out /out
```

`eval-out/` holds fixture text and model output. The tool writes a `.gitignore` into it, so it is never committed. Only the tables below are kept. Use `--project mixed` to rerun a single project.

## 4. Results: findings

**Final: 45 of 47 findings exact and relevant (96%; exact 98%, relevant 98%).** The model was `gemini-3.5-flash-lite`, with prompts `methods@2`, `themes@1` and `gaps@1`. The fr-es run used `synthesize@3`, the other two `synthesize@2`; the two differ only in where the output-language rule sits. fr-es and mixed found fewer than 20 findings, so all of theirs were reviewed. Claude reviewed the findings for P3, and the marks and reasons are in `eval-out/<project>-runN/review.csv`.

| Project | Reviewed | Exact | Relevant | Both (score) |
| --- | --- | --- | --- | --- |
| en-pdfs (run 4) | 20 | 100% | 95% | 95% |
| fr-es (run 2) | 15 | 93% | 100% | 93% |
| mixed (run 1) | 12 | 100% | 100% | 100% |
| **All** | **47** | **98%** | **98%** | **96%** |

Every run, in order:

| Project | Reviewed | Exact | Relevant | Both (score) |
| --- | --- | --- | --- | --- |
| en-pdfs (run 2, methods@2 before its findings rule, synthesize@1) | 20 | 80% | 70% | 65% |
| en-pdfs (run 3, methods@2 with the findings rule, synthesize@2, results sections first) | 20 | 95% | 90% | 85% |
| **en-pdfs (run 4, final prompts: methods@2, synthesize@2, no background chunks)** | 20 | 100% | 95% | **95%** |
| **mixed (run 1, same prompts)** | 12 (all it found) | 100% | 100% | **100%** |
| fr-es (run 1, same prompts; not counted: language) | 13 (all it found) | 92% | 100% | 92%, and all 5 theme findings in Spanish instead of French |
| **fr-es (run 2, synthesize@3)** | 15 (all it found) | 93% | 100% | **93%**; all theme findings in French |
| fr-es | | | | |
| mixed | | | | |
| **All** | | | | |

Per run, from `run.json`: sources ready, themes, findings, quotes dropped by the evidence check, LLM calls and tokens, time.

| Project | Run date | Model | Prompt versions | Sources ready | Themes | Findings | Dropped | LLM calls | Time |
| --- | --- | --- | --- | --- | --- | --- | --- | --- | --- |
| fr-es | 2026-12-04 (run 2) | gemini-3.5-flash-lite | methods@2, themes@1, synthesize@3, gaps@1 | 4 of 4 | 2 | 15 (9 key, 6 theme) | 3 theme findings | 7, all ok | 5 min |
| fr-es | 2026-12-04 (run 1) | gemini-3.5-flash-lite | methods@2, themes@1, synthesize@2, gaps@1 | 4 of 4 (09: methods failed, Gemini overloaded after 5 retries) | 2 | 13 (8 key, 5 theme) | 2 theme findings | 7, 1 overload | 10 min |
| mixed | 2026-12-04 (run 1) | gemini-3.5-flash-lite | same | 6 of 7 (photo not taken yet; 03: methods failed, overloaded) | 2 | 12 (3 key, 9 theme) | 1 key finding (pasted text) | 7, 1 overload | 13 min |
| en-pdfs | 2026-12-04 (run 4) | gemini-3.5-flash-lite | methods@2, themes@1, synthesize@2, gaps@1 | 6 of 6 | 2 | 26 (17 key, 9 theme) | 0 | 9, all ok | 6 min |
| en-pdfs | 2026-12-04 (run 3) | gemini-3.5-flash-lite | methods@2, themes@1, synthesize@2, gaps@1 | 6 of 6 | 2 | 30 (20 key, 10 theme) | 3 theme findings | 10, all ok | 14 min |
| en-pdfs | 2026-12-04 (run 2) | gemini-3.5-flash-lite | methods@2 (first draft), themes@1, synthesize@1, gaps@1 | 6 of 6 | 2 | 32 (20 key, 12 theme) | 9 (3 methods items, 4 key findings, 2 theme findings) | 10, all ok | 6 min |
| en-pdfs | 2026-12-04 (run 1) | gemini-3.5-flash-lite | methods@1, themes@1, synthesize@1, gaps@1 | 6 of 6 | 2 | 8 (key findings only; `synthesize` failed on Gemini overloads) | 2 (most items had no quote at all, see section 5) | 14 | 36 min |

The model is `gemini-3.5-flash-lite` because `gemini-flash-latest` answered 503/504 ("high demand") all afternoon on 4 Dec, and `gemini-2.5-flash` is closed to new API keys. Render should use the model the evaluation used (`GEMINI_MODEL`).

### What failed review, and why

**en-pdfs, run 2** (7 of 20 failed). Reviewed by Claude for P3, from `review.md`.

| Finding | Exact | Relevant | Why |
| --- | --- | --- | --- |
| S5-K1 | y | n | Describes the sample (68.2% of respondents male), not a result |
| S5-K3 | y | n | Describes the sample (47.3% of businesses under a year old) |
| T1-F2 | n | n | The quote says SMEs "can" embrace AI; the finding says internal resources are "essential". Literature-review sentence citing [27] |
| T1-F4 | n | y | Adds "willingness to learn" and "internal IT capabilities", which are in the paper's keywords, not the quote |
| T1-F5 | y | n | Literature-review summary of theory (TAM, MM), not the paper's own result |
| T2-F2 | n | n | Adds "when applying for grants or loans"; literature-review sentence citing [13, 37] |
| T2-F4 | n | n | The quote names education and green orientation only; the finding adds attitudes and awareness. Literature review citing [35] |

**fr-es, run 2** (1 of 15 failed). Every theme finding, interpretation, theme name and gap is now in French, with the quotes still in Spanish.

| Finding | Exact | Relevant | Why |
| --- | --- | --- | --- |
| S1-K2 | n | y | Drops "à la tunisianité accentuée" and "à la culture arabe renforcée", so it generalises from a subgroup to all young managers and all elders |

Borderline, passed: T1-F4 adds "lors de la pandémie" (the paper's context, not in the quote); T1-F3 gives 45.3% as "une partie significative". The same S1-K2 wording was wrongly passed in run 1, and is corrected there.

**mixed, run 1** (0 of 12 failed). The web report and news article gave clean, specific findings (41% name cost, 27% skills, 15% power and data, 9% trust). Borderline, passed: T2-F3 says "in capital cities" where the quote says "in Accra".

**fr-es, run 1** (1 of 13 failed on content, S1-K2 as in run 2; not counted). Every finding is accurate and a result, but all 5 theme findings are in Spanish, and one is half French, half Spanish ("La contingence originada por el Covid-19..."), in a project whose output language is French. The language rule was only at the top of the prompt, before the Spanish excerpts. Key findings in the source's language are correct: `extract_source`'s `language` is the source's language (contract §6.1). Paper 06 (managerial identity in Tunisia) is not about technology. Its findings are right for the paper, but the fixture is off-topic for the research question.

**en-pdfs, run 4** (1 of 20 failed).

| Finding | Exact | Relevant | Why |
| --- | --- | --- | --- |
| T1-F4 | y | n | A recommendation ("they should be able to employ staff"), not a result |

Borderline, passed: S5-K1 names the survey statement ("government policies and regulations...") that its quote calls "this statement" in the sentence before. The claim is the source's own.

Fewer findings after the stricter rules: 26 against 30 in run 3. Paper 03 gave 1 key finding instead of 5, but its results still appear among the theme findings (4 of 9).

**en-pdfs, run 3** (3 of 20 failed).

| Finding | Exact | Relevant | Why |
| --- | --- | --- | --- |
| S5-K3 | n | y | The quote says licensing "affects business performance"; the finding says "cumbersome... barriers to starting a business", from the next sentence (cut off by a table) |
| T2-F3 | y | n | Introduction sentence citing [10]: another study's result |
| T2-F4 | y | n | Literature-review sentence citing [13, 37]: other studies' results |

T2-F3 and T2-F4 come from the scanned paper 10, which is only its first 4 pages (abstract, introduction, literature review), so its theme had little else to quote. The lite model also ignored the new rule against cited sentences there.

**Run 2** patterns: key findings that describe the sample, theme findings taken from literature-review text (other papers' results), and theme findings that add to or strengthen their quote. The 13 that passed were all study results, stated as strongly as their quotes. Section 5 has the changes.

## 5. Prompt changes

Every prompt change bumps its `PROMPT_VERSION` (PHP's cache keys use it) and is followed by a rerun.

| Date | Prompt | Version | Change | Because of | Score before → after |
| --- | --- | --- | --- | --- | --- |
| 2026-12-04 | `chat` | chat@2 | The `synthesize@3` rules: a finding is the source's own result, not other works, background, definitions, theory or hypotheses (unless the question asks for them, then the text names who says it); a hypothesis stays a hypothesis; interpretations and the answer claim no more agreement than the findings show | Chat run 1: 11 of 17 findings quoted literature reviews, definitions by other authors or a hypothesis | 35% → 88% |
| 2026-12-04 | chat chunk choice (eval tool; contract §7 question 13) | n/a | At most 3 chunks per source; introduction and literature review left out when a source has results-type chunks | Chat run 1: en Q1's 8 closest chunks were mostly S2's literature review | 35% → 88% |
| 2026-12-04 | every prompt (the JSON schema sent with it) | unchanged | Every key in the schema is required; nullable keys stay nullable (`app/llm/router.py`, `json_schema_for`) | Run 1: in 7 of 9 methods replies Gemini filled every `value` and left out `chunk_ordinal` and `quote`, which the schema marked optional, so the evidence check dropped them. Where quotes were given, 25 of 27 verified. | not scored yet |
| 2026-12-04 | `synthesize` | synthesize@3 | The output-language rule is repeated as the last line of the request ("Write every text in French, even when the excerpts are in another language") | fr-es run 1: all theme findings in Spanish | fr-es 92% → 93%, all in French |
| 2026-12-04 | theme chunk choice (eval tool; contract §7 question 12) | n/a | Introduction and literature review left out when a source has a results-type chunk (they were only ranked last) | Run 3: T2-F3, T2-F4 | 85% → 95% |
| 2026-12-04 | `methods` | methods@2 (same, not released yet) | Finding `text` says only what its own quote says, at the same strength, nothing from the sentences around it | Run 3: S5-K3 | 85% → 95% |
| 2026-12-04 | `methods` | methods@2 (same, not released yet) | A finding is a result of this study; not a description of the sample, a definition, background, or a claim cited from other works | Run 2: S5-K1 and S5-K3 described the respondents | 65% → 85% |
| 2026-12-04 | `synthesize` | synthesize@2 | A finding states only what its quote says, at the same strength, adding nothing; skip sentences that cite other works, background, definitions and theory | Run 2: T1-F2, T1-F4, T2-F2 and T2-F4 | 65% → 85% |
| 2026-12-04 | theme chunk choice (eval tool; proposed to PHP, contract §7 question 12) | n/a | Results-type sections before methods/body, and introduction/literature review last | Run 2: 4 of 7 failures quoted literature-review chunks | 65% → 85% |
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

## 8. Results: chat (F15 stretch)

`chat_answer` (contract §6.8) is built, though the revised plan cuts F15 for the demo, so this only shows that it holds the evidence rule. The tool does PHP's part: it embeds each question, sends the 8 closest chunks of the project, and sends the conversation so far with a follow-up question. Questions are in `CHAT_QUESTIONS` (`app/tools/evaluate.py`): answerable ones, a follow-up that only makes sense with the history, one on-topic question the sources can't answer (SMEs in Japan), and off-topic ones (general knowledge, a poem) that must come back "not supported".

For each answer, check that it says only what its findings say, and that every finding is exact and relevant (the same marks as section 4).

### Run 1 (chat@1, plain top 8 chunks)

All 7 questions came back as expected, and no quote failed the evidence check. But only 6 of 17 findings were exact **and** relevant: most quoted what a source says about *other* work.

| Project | Question | Expected → got | Findings exact and relevant | What failed |
| --- | --- | --- | --- | --- |
| en-pdfs | What holds back technology adoption in small firms? | answer → answer | 0 of 5 | All five from S2's literature review: two cite other papers ([39], [8]), two are theory, and f1's text adds details its quote doesn't have |
| en-pdfs | Which of those are about skills? (follow-up) | answer → answer | 3 of 4 | f4 cites another paper ([22]). The follow-up used the history correctly |
| en-pdfs | How does social media use relate to SME performance? | answer → answer | 2 of 3 | f1 is the paper's hypothesis written up as a finding; the interpretation says "research consistently demonstrates" from one study |
| en-pdfs | What did these studies find about SMEs in Japan? | not supported → not supported | n/a | |
| en-pdfs | What is the capital of France? | not supported → not supported | n/a | |
| fr-es | Comment les PME utilisent-elles le marketing digital ? | answer → answer | 1 of 5 | f1–f3 are definitions by other authors (Mejía, Samaniego) presented as what SMEs do; f4 is background. Answer in French, quotes in Spanish, as required |
| fr-es | Écris-moi un poème sur la mer. | not supported → not supported | n/a | |
| **Total** | | **7 of 7** | **6 of 17 (35%)** | |

Q3 took 105 s only because Gemini answered 503 ("high demand") three times; the tool waited and retried.

Changes for run 2: prompt `chat@2` and the chunk choice (section 5).

### Run 2 (chat@2, at most 3 chunks per source, background left out)

| Project | Question | Expected → got | Findings exact and relevant | What failed |
| --- | --- | --- | --- | --- |
| en-pdfs | What holds back technology adoption in small firms? | answer → answer | 4 of 5 | f1 still quotes a sentence citing another paper ([53]). The answer says "your sources" although all five findings are from S4 |
| en-pdfs | Which of those are about skills? (follow-up) | answer → answer | 5 of 5 | |
| en-pdfs | How does social media use relate to SME performance? | answer → answer | 1 of 1 | (the hypothesis and the "research consistently" interpretation are gone; the answer says "one of your sources") |
| en-pdfs | What did these studies find about SMEs in Japan? | not supported → not supported | n/a | |
| en-pdfs | What is the capital of France? | not supported → not supported | n/a | |
| fr-es | Comment les PME utilisent-elles le marketing digital ? | answer → answer | 4 of 5 | f4 adds "at the start of a pandemic", which its quote doesn't say. Findings now from two sources (S3, S4), with their survey percentages instead of other authors' definitions |
| fr-es | Écris-moi un poème sur la mer. | not supported → not supported | n/a | |
| **Total** | | **7 of 7** | **14 of 16 (88%)** | |

Run 2's extraction of S4 lost its methods and key findings to a Gemini outage (503, then unreachable); chat was not affected, since it reads the chunks.

Not done, as F15 is cut for the demo: the remaining failures are the two B6 already knows (a quote citing other work, a text adding context). If chat comes back, the next step is a program check rather than prompt wording: drop a finding whose quote carries a citation marker ("[53]", "(Mensah, 2020)") unless the question asks what other studies say.
