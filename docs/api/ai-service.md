# AI service contract (PHP ⇄ Python)

| | |
| --- | --- |
| **Status** | **v0.7.** P1 answered questions 1–8 on 3 Dec 2026 (§7); 9–13 are still open. `extract_source` (pdf) and `compare_methods` (B2), `cluster_project` and `synthesize` (B3), `extract_source` (url, text, discovered), `suggest_queries` and `citation_analysis` (B4), `extract_source` (images, scanned PDFs) and `gap_report` (B5), and `chat_answer` (B6 stretch) are implemented as described here. |
| **Owners** | P3 (Kwantsimah) and P2 (Prince); changes need both (see `.github/CODEOWNERS`). |
| **Source of truth** | Master spec §6, §10.3, §11.2 and §9.2. If this file and the spec disagree, the spec wins; tell P1. |
| **Code** | Pydantic models in `ai-service/app/schemas/` mirror this file. |

Only PHP calls this service. Python never calls PHP and never touches the database (spec §6).

**Items marked ❓ are still open (§7, questions 9–13).** Since 3 Dec 2026, P1 builds the PHP side (`docs/specs/01-REVISED-PLAN.md`), so P1 answers them.

---

## 1. Transport

- Base URL: `AI_SERVICE_URL`. Locally `http://localhost:8000`; staging `https://skimr-ai.onrender.com`.
- Requests and responses are JSON, UTF-8, `Content-Type: application/json`.
- Render's free tier sleeps after 15 minutes idle and takes about 1 minute to wake. `GET /health` wakes it (spec §17.3).
- **Request size:** PHP keeps every request body under **2 MB**. The largest expected request is `cluster_project` or `synthesize`, at roughly 300 KB.

## 2. Authentication (HMAC)

Every request except `GET /health` carries two headers:

| Header | Value |
| --- | --- |
| `X-Timestamp` | Current Unix time in **whole seconds**, e.g. `1700000000` |
| `X-Signature` | `hex(HMAC-SHA256(AI_SERVICE_SECRET, X-Timestamp + "." + raw_body))`, **lowercase hex**, 64 characters |

- `raw_body` is the exact bytes sent. Sign the body string *after* `json_encode`, and send exactly that string. A GET has an empty body, so the message is `"1700000000."`.
- Python refuses the request if the timestamp is more than **300 seconds** off its own clock, in either direction.
- `AI_SERVICE_SECRET` is the same value on both sides: 64 random hex characters (at least 32 characters). Python refuses to start with a placeholder.

PHP reference:

```php
$body = json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
$ts   = (string) time();
$sig  = hash_hmac('sha256', $ts . '.' . $body, $secret);   // lowercase hex by default
// send $body unchanged, with X-Timestamp: $ts and X-Signature: $sig
```

**Test vector.** Python has a unit test for it (`ai-service/tests/test_security.py`); P2 should add the same test in PHP. The secret is a test-only value.

```
secret    = test-secret-0123456789abcdef0123456789abcdef
timestamp = 1700000000
body      = {"type":"ping"}
signature = ab9499695086d393f3e0d63badae2ec8de73efedc7e8ceb06e04ebe7ef355623
```

## 3. Errors

Every non-2xx response has the same shape. Messages never contain secrets, header values or source text.

```json
{"error": {"code": "invalid_signature", "message": "X-Signature does not match"}}
```

| HTTP | `code` | Meaning, and what PHP does |
| --- | --- | --- |
| 401 | `missing_signature`, `invalid_timestamp`, `expired_timestamp`, `invalid_signature` | Signing bug or clock skew. Don't retry; log and alert. |
| 404 | `job_not_found` | The job id is unknown: Python restarted, or the job finished more than 30 minutes ago. **Resubmit** (at most 2 times, spec §6.1). |
| 422 | `invalid_request` | Body doesn't match the schema. The message names the field. A bug: don't retry. |
| 422 | `unknown_job_type` | Job type not implemented (yet). |
| 5xx | – | Render waking up or crashing. Retry later; the job may be lost (then 404). |

## 4. Endpoints

### `GET /health` (open)

`200 {"status": "ok"}`

### `POST /v1/jobs`

```json
{"type": "extract_source", "payload": { ... }, "callback": "none"}
```

- `type` is one of the job types in §6.
- `callback` is optional and may only be `"none"` or `null`. PHP always polls.
- No other top-level fields are allowed.

Response `202 {"job_id": "3f2b0c1e9a8d4f6b8c7d6e5f4a3b2c1d"}`. The id is 32 lowercase hex characters; PHP stores it in `ai_jobs.remote_job_id`.

### `GET /v1/jobs/{job_id}`

```json
{
  "status": "succeeded",
  "progress": 100,
  "result": { ... },
  "usage": [
    {"provider": "gemini", "model": "gemini-2.5-flash", "tokens_in": 5120, "tokens_out": 830,
     "latency_ms": 2140, "outcome": "ok"}
  ]
}
```

| Field | Notes |
| --- | --- |
| `status` | `queued`, `running`, `succeeded` or `failed` |
| `progress` | 0–100 |
| `result` | **Only** when `succeeded`. Its shape depends on the job type (§6). |
| `error` | **Only** when `failed`: `{"code", "message"}`. Codes: `internal_error` (a bug or crash on our side), `download_failed`, `upload_failed` (Cloudinary refused a PHP-signed upload, §6.1), `provider_unavailable` (every LLM failed). |
| `usage` | Always present, possibly `[]`. One record per LLM or OCR-fallback call; PHP copies each one into `ai_usage`. It is also filled on failure, because tokens were still spent. |

`usage[].provider` is `gemini` or `groq`. `usage[].outcome` is one of:

- `ok`
- `timeout`
- `rate_limited`
- `server_error`
- `invalid_json`
- `error`

Failed calls are listed too; that is how fallback shows up.

**Rules for polling:**

- PHP polls at most once every 3 seconds per job.
- Python keeps a finished job for **30 minutes**, then returns 404.
- Python runs at most 2 jobs at once; others wait as `queued`.
- PHP marks a job failed after 15 minutes (spec §6.1).

**"Failed job" vs "unreadable source":** a source that can't be read (a paywall, an unreadable photo) is a **successful** job with `result.status = "unreadable"` and an `error_code`, so the UI can offer to upload or paste instead. `status: failed` is only for problems on our side.

### `POST /v1/embed` (synchronous)

```json
// request
{"texts": ["AI adoption in Ghanaian SMEs", "..."]}
// response 200
{"vectors": [[0.0123, -0.0456, ...], ...]}
```

- 1–32 texts. `vectors[i]` belongs to `texts[i]`. Each vector has 384 floats and is L2-normalised, so cosine similarity is a dot product.
- Each text is at most **10,000 characters** (queries, or title + abstract).
- Since B2 these are real vectors from `paraphrase-multilingual-MiniLM-L12-v2` (English, French and Spanish, and other Latin-script languages, so a French query finds an English chunk). To fit in 512 MB the service uses a copy trimmed to Latin and Greek tokens, which gives the same vectors for that text; words in other scripts (Chinese, Arabic, Cyrillic) are not understood. The model reads at most 128 tokens (about 500 characters), so a longer text is embedded as overlapping windows whose vectors are averaged.
- Chunk embeddings in `extract_source` come from the same model, so query and chunk vectors can be compared directly.

## 5. Shared types

| Name | Shape |
| --- | --- |
| `Language` | `"en"`, `"fr"` or `"es"`. Generated text uses the **request's** `language`; quotes always stay in the source's own language (spec §6.5). |
| `Author` | `{"given": "Ama", "family": "Mensah"}`. Either part may be `""`. |
| `WorkType` | Matches `sources.work_type`: `journal_article`, `book`, `chapter`, `report`, `web_page`, `thesis` or `other` |
| `SectionKind` | `abstract`, `introduction`, `literature_review`, `methods`, `results`, `discussion`, `conclusion`, `references`, `body` or `other`. Web pages and pasted text without headings get a single `body` section. |
| `Design` | `survey`, `case_study`, `mixed_methods`, `experiment`, `quasi_experiment`, `qualitative`, `review`, `meta_analysis`, `secondary_data` or `other` |
| `Country` | ISO 3166-1 alpha-2, upper case: `"GH"`, `"FR"` |
| `Quote` | Verbatim text from the referenced chunk. Python has checked it with `evidence.verify()`: lowercased, whitespace collapsed, hyphen line breaks joined and smart quotes made plain, then an exact substring match (spec §6.4). Anything that fails is dropped and counted in `dropped_count`. |
| `prompt_version` | Every job that calls an LLM returns `prompt_version` (e.g. `"methods@3"`). PHP puts it in `ai_cache` keys (spec §6.5). |

**Id rule.** At extraction, chunks have no database ids yet, so `extract_source` results refer to chunks by `chunk_ordinal`, the 0-based position in `chunks[]`. Every later job receives real `chunk_id`s, `source_id`s and so on from PHP, and its results use those. Python only echoes ids back; it never invents them.

## 6. Job types

| `type` | Available from | Typical time |
| --- | --- | --- |
| `extract_source` | pdf: B2 · url, text, discovered: B4 · images and scanned PDFs: B5 | 20 s – 3 min |
| `compare_methods` | B2 | 10–60 s |
| `cluster_project` | B3 | 5–30 s |
| `synthesize` | B3 | 30 s – 3 min |
| `suggest_queries` | B4 | 5–15 s |
| `citation_analysis` | B4 | 5–60 s |
| `gap_report` | B5 | 10–60 s |
| `chat_answer` | B6 (stretch, F15) | 5–20 s |

Until a job type exists, `POST /v1/jobs` answers `422 unknown_job_type`. `embed_query` is not a job; it uses `/v1/embed`.

### 6.1 `extract_source`

**Payload**

```json
{
  "source_uuid": "0b6e…",
  "language": "en",
  "ocr_fallback_allowed": true,
  "input": {"kind": "pdf", "file_url": "https://res.cloudinary.com/…signed"}
}
```

| `input.kind` | Other fields of `input` |
| --- | --- |
| `pdf` | `file_url`: signed Cloudinary URL, valid 15 minutes, at most 10 MB |
| `images` | `file_urls`: 1–20 signed URLs **in page order**, at most 5 MB each. ❓ Also optional `title` (up to 500 characters) and `citation` (as for `text`, plus `work_type` and `page_range`), from the upload form. |
| `url` | `url`: at most 2,048 characters: an http(s) link, a DOI (`https://doi.org/10.x/y`, `doi:10.x/y`) or an arXiv link; `upload_params` (below) |
| `text` | `title` (1–500 characters), `text` (up to 50,000 characters; longer or empty text is `unreadable`, not a 422). Also `citation`: optional `{authors: [{given, family}], year, venue, publisher, doi, url}`, as typed by the user. Typed values win; with a `doi`, OpenAlex/Crossref fill only what wasn't typed. PHP keeps the typed citation itself and ignores `metadata`'s citation fields for `text` sources, so `citation` mainly helps the DOI lookup (the abstract and venue). |
| `discovered` | `work`: the OpenAlex work object; `pdf_url`: string or `null`; `upload_params`. With a `pdf_url` that gives a PDF: `ready`, like a PDF link. Otherwise (no `pdf_url`, or it fails): `abstract_only`, with chunks from `work`'s abstract (none if it has no abstract). |

- `language` is the source's language as PHP knows it. It picks the OCR language and is the starting point for detection. Python reports the detected language in `metadata.language`.
- `ocr_fallback_allowed` (from B5): whether this user still has Gemini OCR-fallback pages left today (spec §6.6). Python only uses the fallback when this is `true`, and each fallback page appears as one `usage` record. ❓ Python can't see how many pages are left, so one job may use up to 10. PHP should count the `usage` records with `provider: "gemini"` from `extract_source` toward the daily 10 pages; a user with 3 pages left could go over by up to 7 in one job. If that matters, PHP could send the number of pages left instead (an `ocr_fallback_pages` field).

**OCR** (images, and PDFs with under 200 text characters per page):

1. Each image (or PDF page rendered at up to 300 DPI) is cleaned up with Pillow: EXIF rotation, greyscale, enlarged to 1,500 px wide if smaller or reduced to 3,000 px on its longest side if larger, contrast stretched. It is read by Tesseract in `language` (eng, fra or spa). Pages are read one at a time.
2. If **every** page is under 30% confidence: `unreadable` with `ocr_unreadable`. No fallback is spent.
3. Otherwise, pages under 60% are read again by Gemini when `ocr_fallback_allowed` is true, at most 10 per job. Gemini's text replaces Tesseract's when it returns any (`engine: "gemini"`).
4. The text keeps its page numbers. Lines naming a known section ("Methods", "Résultats") start sections, and a references section becomes `references[]`.
5. ❓ A scanned PDF is read up to its first **30 pages** (OCR is slow on Render's small CPU).

**`upload_params`**: when a link turns out to be a PDF, or a web page is saved as a snapshot, Python uploads the file to Cloudinary, because only Python fetched it. PHP signs the upload in advance:

```json
{"url": "https://api.cloudinary.com/v1_1/<cloud>/raw/upload",
 "fields": {"api_key": "…", "timestamp": "…", "signature": "…", "public_id": "skimr-dev/sources/<user>/<source>/file",
            "type": "authenticated"}}
```

Python sends a multipart POST to `url` with every entry of `fields` plus `file`. It never needs the Cloudinary secret, and only `https://api.cloudinary.com` is accepted as `url`. It returns the resulting `public_id` as `uploaded_public_id` (a PDF) or `snapshot_public_id` (a web page), and the snapshot is plain extracted text (`text/plain`), never HTML (spec §11.2). One `upload_params` is used for whichever of the two happens, since PHP can't know in advance; PHP can tell which from `resolved_kind`. PHP signs it with `CloudinaryService::signedUploadParams()`; R3 checks the shape against `app/pipeline/upload.py` and fixes whichever side is off. If Cloudinary refuses the upload, the job **fails** with `upload_failed` and PHP resubmits with fresh parameters.

How a link is resolved (spec §6.2):

1. A DOI or arXiv link is looked up in OpenAlex, and the work's open-access PDF is fetched if there is one (arXiv: always).
2. Otherwise the link is fetched through the SSRF guard (spec §11.2): http(s) on ports 80/443 only, every DNS address public, redirects (max 3) checked again, 20 s, 2 MB of HTML or 10 MB of PDF.
3. A PDF response is uploaded and handled as `pdf`. A journal page that names its PDF (`citation_pdf_url`) has that PDF tried first; its `citation_doi` enriches the metadata.
4. Any other page: main text, headings, lists and tables via trafilatura; metadata (title, authors, date, site name, `work_type` from JSON-LD, else `web_page`). Under 500 characters of main text is `unreadable`.

Link `error_code`s: `login_required` (HTTP 401, or a sign-in/subscription wall), `blocked` (HTTP 402/403/429/451/503, or a bot check), `js_required` (a JavaScript-only page), `too_short`, `unsafe_url` (refused by the SSRF guard: private address, other scheme or port), `fetch_failed` (unreachable, timed out, too many redirects, other HTTP errors), `file_too_large`.

**Result**

```json
{
  "status": "ready",
  "error_code": null,
  "resolved_kind": "pdf",
  "uploaded_public_id": null,
  "snapshot_public_id": null,
  "prompt_version": "methods@2",
  "metadata": {
    "title": "AI adoption among SMEs in Ghana", "authors": [{"given": "Ama", "family": "Mensah"}],
    "year": 2024, "doi": "10.1234/abcd.5678", "openalex_id": "W4391234567", "url": null,
    "venue": "Journal of …", "publisher": null, "site_name": null, "published_date": null,
    "page_range": null, "abstract": "…", "language": "en", "work_type": "journal_article",
    "is_peer_reviewed": null, "page_count": 14
  },
  "ocr": {"used": false, "mean_confidence": null,
          "pages": [{"ordinal": 1, "confidence": 0.91, "text": "…", "engine": "tesseract"}]},
  "sections": [{"kind": "methods", "heading": "3. Methodology", "page_start": 4, "page_end": 6, "ordinal": 3}],
  "chunks": [{"ordinal": 0, "section_kind": "abstract", "page": 1, "text": "…", "embedding": [0.01, …]}],
  "references": [{"raw_text": "Mensah, A. (2021) …", "doi": null, "title": null, "year": 2021}],
  "methods": {
    "design": "survey", "sample_size": 312, "countries": ["GH"], "period_start": 2021, "period_end": 2022,
    "data_collection": "…", "analysis": "…", "population": "…",
    "evidence": {"design": {"chunk_ordinal": 7, "quote": "…"}, "sample_size": {"chunk_ordinal": 7, "quote": "…"}}
  },
  "methods_status": "ok",
  "findings": [{"text": "…", "chunk_ordinal": 12, "quote": "…", "kind": "key_finding"}],
  "dropped_count": 0
}
```

| Field | Notes |
| --- | --- |
| `status` | `ready`, `unreadable` or `abstract_only` (a discovered paper with no PDF: chunks come from the abstract only). These match `sources.status`. |
| `error_code` | `null` unless the status is `unreadable`. One of: `invalid_pdf`, `encrypted_pdf`, `file_too_large`, `login_required`, `js_required`, `blocked`, `too_short`, `unsafe_url`, `fetch_failed`, `ocr_unreadable`, `empty_text`, `text_too_long`. (A failed download of a PHP-signed Cloudinary URL is not the source's fault: the job **fails** with `download_failed`, and PHP resubmits.) When `unreadable`, every list is empty and `metadata` holds whatever was found. |
| `resolved_kind` | What the source turned out to be: `pdf`, `images`, `web_page`, `text` or `abstract` (e.g. a `url` that resolved to a `pdf`). Set on `unreadable` results too. |
| `uploaded_public_id` | Set when Python uploaded a PDF it fetched (`url`, `discovered`) |
| `snapshot_public_id` | Set when Python uploaded a web-page text snapshot |
| `metadata` | Any field may be `null`, or `""` / `[]`. OpenAlex/Crossref values replace values guessed from the PDF. `page_count` counts images for `images` sources. For links, `url` is the link the user gave. |
| `ocr` | `used: false` with `pages: []` for text PDFs, links and pasted text. Otherwise there is one entry per page or image: `confidence` is 0–1 (the mean word confidence), `engine` is `tesseract` or `gemini`, and `text` goes into `source_files.ocr_text`. `mean_confidence` goes into `sources.ocr_confidence`. `confidence` is always Tesseract's, also on a page Gemini re-read: it says how readable the image was. On an `ocr_unreadable` result, `used` is true and `mean_confidence` is set, but `pages` is empty. |
| `sections[].page_*` | 1-based pages (or image numbers). Web pages, pasted text and abstracts use page 1. |
| `chunks` | About 1,800 characters each, 15% overlap, never crossing a section; `page` is where the chunk starts. `embedding` is 384 floats (store as float32: 1,536 bytes). The reference list is **not** chunked (it is in `references`). Text before the first heading (title page, authors) is a chunk with `section_kind: "other"`. At most 600 chunks. |
| `methods` | `null` when no method is described (common for web pages and pasted text), or when no field passed verification. Any field whose quote fails verification is `null` and counted in `dropped_count`. `evidence` holds only the fields that have a value. Only the Methods and Results chunks are sent to the LLM (Methods first, at most 20 chunks / 24,000 characters), and the step is skipped (no LLM call) when there is no Methods section. |
| `methods_status` | **New in v0.2.** `ok`: the LLM ran and something verified. `not_found`: no Methods section, the LLM found no method, or nothing verified. `failed`: every LLM provider failed (see `usage`); the source is still `ready` with chunks, and PHP can run `compare_methods` for it later instead of losing the whole extraction. |
| `prompt_version` | `null` when no LLM call was made. |
| `findings[].kind` | `key_finding` |
| `dropped_count` | The number of items removed because their quote didn't verify. The UI shows "N unsupported statements were removed". |

Progress: download or fetch 10, extract 30, embed 60, LLM 90, done 100.

`references[].title` is guessed from the raw text when the style shows it (quoted titles, APA, Vancouver); otherwise `null`.

Progress for OCR sources moves from 10 to 29 as pages are read. An image over 5 MB is `unreadable` with `file_too_large`. A failed image download fails the job with `download_failed`, as for PDFs.

**Payloads are validated when the job is submitted** (`extract_source`, `compare_methods`): a bad payload gets `422 invalid_request` straight away, and the message names the field (`payload.input.file_url: Field required`) without echoing its value.

### 6.2 `compare_methods`

Re-runs method extraction only, for sources that are missing it.

```json
// payload
{"language": "en",
 "sources": [{"source_id": 41, "chunks": [{"chunk_id": 4812, "section_kind": "methods", "page": 4, "text": "…"}]}]}
// result
{"prompt_version": "methods@2",
 "sources": [{"source_id": 41,
              "methods": {"design": "survey", "…": "…",
                          "evidence": {"design": {"chunk_id": 4812, "quote": "…"}}},
              "findings": [{"text": "…", "chunk_id": 4812, "quote": "…", "kind": "key_finding"}],
              "dropped_count": 0}]}
```

The fields are the same as in `extract_source` (including `methods_status`), but evidence uses `chunk_id` instead of `chunk_ordinal`. PHP sends only the Methods and Results chunks, at most 20 per source and 30 sources per job. A source whose chunks include no `methods` chunk is skipped (`methods_status: "not_found"`, no LLM call). If every LLM provider fails, the job **fails** with `provider_unavailable`, because method extraction is the whole job.

### 6.3 `cluster_project`

```json
// payload: one entry per ready source; vector = mean of its chunk vectors
{"language": "en",
 "sources": [{"source_id": 41, "vector": [0.01, …],
              "samples": [{"chunk_id": 4812, "text": "…"}]}]}
// result
{"prompt_version": "themes@1",
 "themes": [{"name": "Cost and infrastructure barriers",
             "description": "One sentence in the requested language.",
             "source_ids": [41, 43, 57], "scores": [0.92, 0.81, 0.77]}],
 "unclustered": [60]}
```

- Needs at least 2 sources; at most 30. `source_id`s must be unique.
- `vector` has exactly 384 finite numbers (any length; Python normalises it).
- `samples` holds 1–5 chunks per source, the ones PHP finds closest to the source vector, most similar first. Each `text` is at most 20,000 characters.
- `scores[i]` (0–1) belongs to `source_ids[i]` and goes into `theme_sources.score`. It is the cosine similarity between the source and its theme's centre. Within a theme, sources are listed most typical first; themes are listed largest first.
- Each `name` is at most 6 words.
- There are 2–6 themes. A source appears in at most one theme, or in `unclustered`.
- How sources are grouped (spec §6.3):
  - 8 or more sources: HDBSCAN (`min_cluster_size=2`). Its noise points go to `unclustered`.
  - Fewer than 8 sources, or HDBSCAN found fewer than 2 or more than 6 groups: k-means with k = 2–6 by the best silhouette score. Nothing is unclustered.
  - 2 sources give 2 themes of one source each. If every vector is identical, there is 1 theme.
- The LLM names all themes in one call, from the samples of each theme's 3 most typical sources. A name over 6 words or a missing name is retried once. After that, a long name is cut to 6 words, and a missing one becomes "Theme n" / "Thème n" / "Tema n" with an empty `description`.
- If every LLM provider fails, the job **fails** with `provider_unavailable` (themes without names are no use).

### 6.4 `synthesize`

```json
// payload
{"language": "en", "research_question": "…",
 "themes": [{"theme_id": 7, "name": "…", "description": "…",
             "chunks": [{"chunk_id": 4812, "source_id": 41, "source_type": "journal_article", "text": "…"}]}]}
// result
{"prompt_version": "synthesize@3",
 "themes": [{"theme_id": 7,
             "findings": [{"key": "f1", "text": "Cost was the main barrier for 62% of firms",
                           "chunk_id": 4812, "quote": "62% of respondents cited cost as the primary barrier"}],
             "interpretations": [{"text": "Cost barriers dominate in survey-based studies",
                                  "supported_by": ["f1", "f3"]}],
             "dropped_count": 0}],
 "dropped_count": 0}
```

- 1–6 themes, with unique `theme_id`s. `research_question` is at most 1,000 characters and may be `""`; `description` may be left out.
- 1–12 chunks per theme, with unique `chunk_id`s within a theme, in the order PHP ranks them. ❓ **Which chunks:** take them in turn from the theme's sources, and within a source prefer the `abstract`, `results`, `discussion` and `conclusion` sections, then `methods`, `body` and `other`. Leave out `introduction` and `literature_review` chunks unless the source has no `abstract`, `results`, `discussion` or `conclusion` chunk. Within each group, most similar to the theme first. In the B6 evaluation, chunks picked by similarity alone were often literature-review text, which reports *other* papers' results (§7, question 12). Each `text` is at most 20,000 characters. If a theme's chunks exceed about 24,000 characters in total, the last ones are left out of the prompt, and findings can't cite them.
- `source_type` is the source's `WorkType`.
- One LLM call per theme. At most 8 findings and 4 interpretations per theme.
- Checks follow spec §6.4:
  - every `chunk_id` must be one that was sent
  - every quote must verify
  - every `supported_by` key must point to a finding that passed; an interpretation with any bad key, or none, is dropped
  - if more than 30% of items fail, Python retries once and keeps whichever answer kept more items
- Finding `key`s are unique within a theme.
- The top-level `dropped_count` is the total across themes.
- If every LLM provider fails, the job **fails** with `provider_unavailable`.

### 6.5 `suggest_queries` (F21)

```json
// payload
{"language": "en", "research_question": "…", "theme_names": ["…"], "keywords": ["…"]}
// result
{"prompt_version": "queries@1", "queries": [{"text": "SME AI adoption barriers Ghana", "rationale": "…"}]}
```

There are 5–8 queries. `rationale` is in `language`; the query text may be in any language.

- Payload limits: `research_question` 1–2,000 characters; `theme_names` at most 30 (200 characters each); `keywords` at most 50 (100 characters each).
- Queries are plain keywords (quotes, `AND`/`OR`/`NOT` and field prefixes are removed), at most 12 words, and no two have the same set of words. Fewer than 5 good ones triggers one retry; in the rare case both answers are poor, fewer than 5 come back.
- If every LLM provider fails, the job **fails** with `provider_unavailable`.

### 6.6 `citation_analysis`

```json
// payload: every ready source in the project
{"sources": [{"source_id": 41, "doi": "10.1234/x", "title": "…", "year": 2024, "openalex_id": "W123",
              "references": [{"reference_id": 900, "raw_text": "…", "doi": null, "title": "…", "year": 2021}]}]}
// result
{"edges": [{"citing_source_id": 41, "cited_source_id": 43, "reference_id": 900,
            "match_method": "doi", "confidence": 1.0}],
 "metrics": [{"source_id": 43, "in_degree": 3, "betweenness": 0.12}],
 "cited_by": [{"source_id": 41, "cited_by_count": 17, "provider": "openalex"}]}
```

- `match_method` is `doi` or `title`.
- A title match needs a normalised `token_sort_ratio` of at least 90, with the year within ±1. Its `confidence` is the ratio divided by 100.
- `cited_by.provider` is `openalex`, `semantic_scholar` or `null` (if the count wasn't found; `cited_by_count` is then `null`).
- When a reference has no title (PHP's or guessed from `raw_text`), a source title of 5 or more words appearing whole in `raw_text` counts as a title match with `confidence` 0.9. PHP stores these as `match_method = 'title'`.
- Years are compared only when both are known. A source never cites itself, and each (citing, cited) pair is one edge (the first matching reference).
- `metrics` has one entry per source: `in_degree` counts citations from other sources in the project; `betweenness` is normalised 0–1 ("bridging papers").
- `cited_by` has one entry per source. OpenAlex is asked by `openalex_id`, else `doi`; DOIs it doesn't know go to Semantic Scholar. Counts are cached 7 days. A failed lookup is `null`, never a failed job.
- Payload limits: at most 200 sources (unique `source_id`s) and 500 references each.
- This job makes no LLM calls, so there's no `prompt_version` and `usage` is `[]`.

### 6.7 `gap_report` (F14)

```json
// payload
{"language": "en", "research_question": "…",
 "methods": [{"source_id": 41, "design": "survey", "sample_size": 312, "countries": ["GH"],
              "period_start": 2021, "period_end": 2022, "population": "…"}],
 "themes": [{"theme_id": 7, "name": "…", "source_ids": [41, 43]}],
 "findings": [{"finding_id": 501, "source_id": 41, "text": "…"}]}
// result
{"prompt_version": "gaps@1",
 "counts": {"countries": {"GH": 9, "NG": 2}, "years": {"2019": 1, "2024": 5},
            "designs": {"survey": 9, "case_study": 4}, "populations": {"…": 3},
            "thin_themes": [{"theme_id": 9, "source_count": 1}]},
 "gaps": [{"text": "No experimental studies were found.",
           "evidence": {"counts": {"designs.experiment": 0}, "finding_ids": [501, 502]}}],
 "dropped_count": 0}
```

- Counts are computed by Python, one per source:
  - `countries`: upper-case codes.
  - `years`: every year inside each source's `period_start`–`period_end`, up to 50 years.
  - `designs`: every design value, with 0 for unused ones, so "no experiments" can be cited.
  - `populations`: lower-cased, at most 20.
  - `thin_themes`: themes with fewer than 2 sources.
- An evidence count is a path into `counts`: `countries.GH`, `years.2019`, `designs.experiment`, `populations.sme owners` or `thin_themes.9` (theme id → source count).
- There are at most 8 gaps.
- Each `evidence` must cite counts that appear in `counts` **with that exact value**, or `finding_ids` that were sent. Wrong citations are removed. Gaps left without evidence are dropped and counted in `dropped_count`. If more than 30% are dropped, Python asks once more and keeps the better answer.
- Payload limits: 200 `methods`, 30 `themes`, 300 `findings` (the prompt uses the first 120, 300 characters each).
- If every LLM provider fails, the job **fails** with `provider_unavailable`.
- `gaps[].text` maps to `gap_items.text` and `evidence` to `gap_items.evidence`.

### 6.8 `chat_answer` (stretch, F15)

```json
// payload
{"language": "en", "question": "…",
 "chunks": [{"chunk_id": 4812, "source_id": 41, "text": "…"}],
 "history": [{"role": "user", "text": "…"}, {"role": "assistant", "text": "…"}]}
// result
{"prompt_version": "chat@2",
 "answer": "Short answer in the requested language.",
 "findings": [{"key": "f1", "text": "…", "chunk_id": 4812, "quote": "…"}],
 "interpretations": [{"text": "…", "supported_by": ["f1"]}],
 "reason": null, "dropped_count": 0}
```

- `question`: 1–1000 characters, not blank. `chunks`: at most 8, unique `chunk_id`s, the best match first (PHP's search for the question; contract §4 `/v1/embed` gives the query vector). `history`: at most 6 messages, oldest first, `role` is `user` or `assistant`, each at most 4,000 characters. Anything else gets 422.
- `chunks` may be empty (the search found nothing). The result is then "not supported" at once, with no LLM call.
- The same checks as `synthesize` apply (§6.4), with the same single retry when more than 30% of the items fail. Findings and interpretations map to the same shapes as there; `chunk_id`s are the ones sent.
- `answer` (at most 1,500 characters, in `language`) is kept only if at least one finding passes. Otherwise, or if the model says the excerpts don't answer the question (also for small talk and general-knowledge questions): `"answer": null, "reason": "not_supported"`, both lists empty. `dropped_count` still says how many items failed.
- `history` is context only (what "it" refers to), never evidence: each message is cut to 1,000 characters in the prompt, and earlier answers can't be quoted.
- If every LLM provider fails, the job **fails** with `provider_unavailable`, so PHP can say "try again" rather than "not supported".
- Prompt version `chat@2`. ❓ Question 13: the revised plan (§4) cuts F15, so nothing calls this yet.

## 7. Questions for PHP

### Answered by P1 (3 Dec 2026, `docs/specs/01-REVISED-PLAN.md` §5)

| # | Question | Answer |
| --- | --- | --- |
| 1 | Request bodies under 2 MB, and `/v1/embed` texts at most 10,000 characters each? | Yes. |
| 2 | Does the `upload_params` shape (§6.1) fit how PHP signs Cloudinary uploads? | PHP signs with `CloudinaryService::signedUploadParams()`. R3 checks the shape against `app/pipeline/upload.py` and fixes whichever side is off. |
| 3 | Should `text` sources send a `citation`, or does PHP keep the typed citation? | PHP keeps the typed citation and ignores Python's `metadata` for those fields. |
| 4 | Who picks the `cluster_project.samples`? | PHP picks the 5 chunks closest to each source's mean vector. |
| 5 | Anything PHP needs that isn't in the results? | Nothing for now; R1 will flag any gap. |
| 6 | `methods_status` (v0.2)? | Yes. PHP retries `failed` with `compare_methods` when the Methods tab opens. |
| 7 | `unsafe_url`, `fetch_failed` and `upload_failed`, and one `upload_params` for either file (v0.4)? | Yes. |
| 8 | Containment matches in `citation_analysis`: `title` edges or a separate `match_method`? | Stored as `match_method = 'title'`. |

### Still open (❓)

9. New in v0.5, `images` input: optional `title` and `citation` (§6.1). Does PHP send the upload form's citation fields this way?
10. OCR fallback quota (§6.1): `ocr_fallback_allowed` is a yes/no, so one job may use up to 10 Gemini pages. Is counting the `gemini` usage records afterwards enough, or would you rather send `ocr_fallback_pages` (pages left today)?
11. Scanned PDFs are OCR'd up to their first 30 pages (§6.1). OK?
12. New in v0.6, `synthesize` chunk choice (§6.4): can PHP pick a theme's 12 chunks from results-type sections, and leave out introduction and literature-review chunks when a source has results? `chunks.section_kind` is already stored. In the B6 evaluation, every rejected theme finding that quoted background was another paper's result (`docs/ai-evaluation.md`).

13. New in v0.7: `chat_answer` (§6.8) is implemented, though the revised plan (§4) cuts F15 Chat. If chat comes back after the demo, PHP needs: `chat_threads`/`chat_messages` (spec §10), `GET/POST /projects/{id}/chat`, the search for the top 8 chunks (proposed: at most 3 from one source, and introduction and literature-review chunks left out when a source has results-type sections, as in question 12; the chat evaluation in `docs/ai-evaluation.md` §8 shows why), the quota (one AI request per question), and the evidence re-check before saving. Nothing to do now.

## 8. Changelog

| Version | Date | Change |
| --- | --- | --- |
| 0.1 | 2026-11-26 | First draft by P3, for review with P2 |
| 0.2 | 2026-11-28 | B2: real embeddings in `/v1/embed`; `extract_source` (pdf) and `compare_methods` implemented; ❓ `methods_status`; references not chunked; scanned PDFs `unreadable` until B5; payloads validated on submit |
| 0.3 | 2026-12-03 | B3: `cluster_project` and `synthesize` implemented; their payload limits, grouping rules, naming fallback and `provider_unavailable` failure written down |
| 0.4 | 2026-12-03 | B4: `extract_source` for `url`, `text` and `discovered`; link resolution and SSRF rules; `resolved_kind` values; ❓ `unsafe_url`, `fetch_failed`, `upload_failed`; reference titles guessed; `suggest_queries` and `citation_analysis` implemented with their limits |
| 0.5 | 2026-12-03 | B5: OCR for `images` and scanned PDFs (rules, fallback, 30-page cap ❓); `images` input `title`/`citation` ❓; `resolved_kind: "images"`; `gap_report` implemented with its counts, evidence checks and limits |
| 0.6 | 2026-12-04 | B6: P1's answers to questions 1–8 recorded (§7) and their ❓ marks removed; 9–11 stay open. ❓ Question 12: which chunks PHP sends to `synthesize`. Prompt versions `methods@2` and `synthesize@3`. No change to any payload or result. |
| 0.7 | 2026-12-04 | B6 stretch: `chat_answer` implemented (§6.8): limits, empty `chunks`, when the answer is "not supported", `provider_unavailable`, prompt `chat@2`. ❓ Question 13: F15 is cut in the revised plan. |
