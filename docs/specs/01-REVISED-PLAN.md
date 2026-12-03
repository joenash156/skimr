# Skimr: Revised plan for the final 3 days (R1–R6)

**Version:** 1.0 (3 Dec 2026) · **Owner:** P1 (@joenash156) · **Replaces:** the B2–B6 task lists in the P2, P4 and P5 briefs

> **How to use this file:** the master spec (`00-MASTER-SPEC.md`) is still the source of truth for *what* we build. This file changes *who* builds it and *in what order*. Where it disagrees with a member brief, this file wins. The briefs' section 3a notes and "Definition of done" still apply.

---

## 1. What changed

- **Roles:** P1 now builds what remains of **P2** (backend features), **P4** (dashboard) and **P5** (public site and admin UI). **P3** finishes `ai-service/` (B5: images/OCR, scanned PDFs, `gap_report`).
- **Folder rules:** P1 may edit P2, P4 and P5 folders. `ai-service/` stays P3's. Shared files (`openapi.yaml`, `package.json`, `composer.json`, lock files, design tokens) are P1's anyway.
- **Branches:** keep the owner's prefix so history reads by area: `feature/p2-F06-pdf-sources`, `feature/p4-F06-sources-tab`. Cut every branch from a fresh `dev`. Never reuse a branch whose PR is merged.
- **Batches:** B0–B6 are replaced by **R1–R6** below. Each takes about half a day and ends with something that works on `dev`.

## 2. Where we are (3 Dec 2026)

| Area | Done | Missing |
| --- | --- | --- |
| P1 | Skeleton, middleware, CSP, auth, Google, `/me`, contract check, CI, deploy, migration page, auth modal | Security checklist (spec 20), release |
| P2 | All 31 tables (migration `Version20261127010734`), `MailService` + every template, `AiServiceClient`, `CloudinaryService` | Every feature endpoint. `src/Projects/` is a sketch with no routes (and SQL outside a repository) |
| P3 | `/health`, HMAC, `/v1/embed`, `extract_source` for `pdf`, `url`, `text`, `discovered`; `compare_methods`, `cluster_project`, `synthesize`, `suggest_queries`, `citation_analysis`; contract v0.4 | B5: `images` intake + OCR, scanned PDFs, `gap_report`. `chat_answer` (stretch) |
| P4 | Vite/React/Tailwind, API client, auth, shell, sidebar, topbar, UI kit | Overview, Projects, the project workspace and all its tabs, Find sources, Settings, Notifications |
| P5 | Whole public site in EN/FR/ES, SEO base, JSON-LD, sitemap, contact; admin users list state, mocks and presentation helpers | Admin screens, super-admin screens, public synthesis pages, guides |

## 3. Standards we keep

Running out of time doesn't lower the bar. Every PR still has:

- the endpoint in `docs/api/openapi.yaml` **before** the route (`composer contract` enforces it), with generated frontend types
- `ProjectPolicy` on every project-scoped read and write; 404 for anything not yours
- SQL only in repositories, prepared statements only
- the evidence rule re-checked in PHP before saving (spec 6.4)
- PHPUnit tests for new services, including one cross-user 404 test per resource; Vitest tests for forms and the main screens
- EN, FR and ES strings (FR/ES machine-drafted, listed in `docs/i18n-review.md`)
- light and dark mode, 360 px and 1440 px, keyboard use; loading, empty and error states
- green CI: `composer test|stan|cs|contract|audit`, `pnpm lint|typecheck|i18n:check|test|build|audit`

## 4. What we cut or defer

| Item | Decision | Why |
| --- | --- | --- |
| F15 Chat | **Cut** | Stretch in the spec; no time |
| Guides in FR/ES | Defer (EN only, 3 articles) | The brief already allows it |
| Lighthouse CI, Search Console submission | After the demo | Not needed to demo |
| Playwright end-to-end suite | One smoke test of the demo path, not the full suite | Time |
| Admin hero-slide and site-profile editors | Defer (values stay in code) | Nice to have; the site already works |
| Weekly digest email | Cut | Optional email |
| F22 images/OCR, F14 gaps | **Ship only if P3's B5 merges by the start of R5**; otherwise the `upload_images` flag stays off and the Gaps tab shows "Coming soon" | Depends on P3 |

## 5. Decisions for the AI contract (answers to `ai-service.md` §7)

1. Body under 2 MB and embed texts up to 10,000 characters: **yes**.
2. `upload_params`: PHP signs with `CloudinaryService::signedUploadParams()`; R3 confirms the shape against P3's `upload.py` and fixes whichever side is off.
3. `text` sources: **PHP keeps the typed citation** and ignores Python's `metadata` for those fields.
4. `cluster_project.samples`: **PHP picks** the 5 chunks closest to each source's mean vector.
5. Nothing else needed for now; R1 will flag any gap.
6. `methods_status`: **yes**. `failed` gets retried with `compare_methods` when the Methods tab opens.
7. `unsafe_url`, `fetch_failed`, `upload_failed`: **yes**.
8. Containment matches: store as `match_method = 'title'`.

---

## R1: Projects, PDF sources, jobs, quotas (F05, F06, F07, F20)

**Backend (`src/Projects`, `src/Sources`, `src/Ai`)**

1. Contract first: every R1 endpoint in `openapi.yaml`.
2. `ProjectPolicy` (owner, or accepted member: viewer reads, editor writes) and `ProjectRepository`. Move all SQL out of `QuotaService` into a `UsageRepository`.
3. Projects CRUD: `GET/POST /projects`, `GET/PATCH/DELETE /projects/{id}` (archive via `status`, soft delete).
4. Sources: `POST /projects/{id}/sources` for `type=pdf` (quota, `finfo` + `%PDF-`, 10 MB → 413, SHA-256 duplicate → 409, Cloudinary private upload, `sources` + `source_files` rows, `extract_source` job). `GET` list (filter by type and status), `GET/PATCH/DELETE` one (delete also removes Cloudinary files), `GET .../files` (signed URLs, 10 min), `POST .../retry`.
5. `JobService`: create, submit, `refresh()` (Python polled at most every 3 s; resubmit on 404, max 2; fail after 15 min), `applyResult()` for `extract_source` in one transaction (sections, chunks with packed vectors, references, methods, findings; `chunk_ordinal` → chunk id; status `ready` / `unreadable` / `abstract_only`), copy `usage[]` into `ai_usage`.
6. `GET /jobs/{id}`, `GET /ai/warmup`, `GET /me/usage`.

**Frontend (`features/projects`, `features/sources`)**

7. Overview: recent projects, sources processing (with progress), quota meters, quick actions.
8. Projects: list (cards/table, search, sort, archived filter), create and edit dialogs.
9. Workspace: header, URL tabs `/app/projects/:id/:tab`, warm-up notice.
10. Sources tab: "Add source" menu (items behind `features` flags), PDF dropzone with upload progress, sources table with `SourceTypeBadge` and status, job polling every 3 s, metadata edit, delete, retry.

**Acceptance:** a user creates a project, uploads 3 PDFs and sees them reach "Ready". User B gets 404 on user A's project, source, file and job. The 31st source returns `QUOTA_EXCEEDED`, shown as a friendly toast.

## R2: Search, themes, methods, synthesis (F08–F11): the core demo

**Backend (`src/Research`)**

1. `GET /projects/{id}/search?q=`: embed the query, cosine over the project's vectors (top 50) + `MATCH AGAINST` (top 50), reciprocal rank fusion (k = 60), top 10 with source, badge, page, section, snippet.
2. Themes: `POST` (`cluster_project`, counts 1 AI request), `GET`, `PATCH` (rename / merge).
3. `GET /projects/{id}/methods`: table from `source_methods`, each cell linked to its finding; reruns `compare_methods` for `failed` sources.
4. Syntheses: `POST` (`synthesize`, top 12 chunks per theme), `GET` list, `GET/PATCH` one (only `user_text` and headings editable). Drop interpretations with no valid finding.
5. `ai_cache` lookup before every job (`sha256(type + prompt version + canonical input)`).

**Frontend**

6. Search tab; Themes tab (cards, rename, merge, re-run with confirmation); Methods tab (table, quote tooltips, filters, CSV); Synthesis tab (generate, versions, `FindingBlock`, `InterpretationBlock`, editable user text, "N unsupported statements were removed").
7. `SourceChip` + source side panel (passage, "View original").

**Acceptance:** the spec section 2 worked example runs end to end on PDFs; a cached rerun returns in under 1 s; findings and interpretations are distinct at a glance in both themes.

## R3: Links, pasted text, Find sources, citations (F13, F16, F21, F23)

**Backend**

1. `POST .../sources` for `type=url` (validation, 30 links/day) and `type=text` (50,000 characters, citation fields); save the PDF or snapshot `source_files` row on completion.
2. `POST /projects/{id}/suggestions/queries` (cached 7 days).
3. `GET /discover` (OpenAlex + Semantic Scholar, merged by DOI, cached 7 days, ranked by `/v1/embed` with `project_id`), `POST /projects/{id}/discover/add`.
4. Citation chasing: `GET .../sources/{sid}/references` and `/cited-by` (OpenAlex), marked when already in the project.
5. `GET /projects/{id}/citations` (runs `citation_analysis`, stores edges and counts).

**Frontend**

6. Add link and Paste text dialogs; the "We couldn't read this page" fallback (Upload as PDF / Paste text, pre-filled).
7. Find sources page + tab: suggested query chips, results with open-access badge and relevance, Add; References / Cited by on a source.
8. Citation map tab (cytoscape; size by citations, colour by theme; Most cited / Bridging lists; table view).

**Acceptance:** a DOI link, a direct PDF link and a web page all become Ready; a login-only page offers both fallbacks; a suggested search adds an open-access paper with its PDF.

## R4: Admin console and user settings (F04, F12)

**Backend (`src/Admin`)**

1. Admin users API: list (filters, sort, pagination), detail, `suspend | reactivate | delete | reset-quota | resend-verification` (reason required, `RolePolicy::assertCanActOn`, audit row, suspension emails).
2. Super-admin API: admins list, invite, resend, suspend, delete, demote (last super admin protected); `GET/PATCH /admin/settings` (provider order, quotas, feature flags, maintenance); `GET /admin/stats`; `GET /admin/audit-logs` (admins see their own).
3. `QuotaService` reads quota defaults from settings.

**Frontend (`features/admin`, `features/settings`)**

4. Admin: Users list and detail with actions (reuse P5's state and presentation helpers); Admins; Settings; Audit log (filters, CSV); Stats (recharts with table fallback).
5. Settings: Profile (+ `POST /me/avatar`), Security, Preferences, Notifications, Data (`GET /me/export`, delete account).

**Acceptance:** an admin suspends a user with a reason, and the audit log shows it; an admin acting on an admin gets 403; the super admin invites an admin end to end.

## R5: Export, sharing, publishing, notifications (F17, F18, F19), plus F22 and F14 if P3's B5 has merged

**Backend**

1. Export: BibTeX, RIS, Word (PhpWord: themes → findings → shaded "AI interpretation" boxes → references), `CitationFormatter` for APA 7 / MLA 9 / Harvard incl. web pages.
2. Sharing: members `GET/POST/DELETE`, 7-day invite email, `POST /invites/accept`.
3. Publish: `POST .../syntheses/{sid}/publish` (slug, `published_at`, audit).
4. Notifications `GET/PATCH`, and the batched "Your sources are ready" email.
5. *If P3's B5 is in:* `type=images` (GD re-encode, 1–20 × 5 MB), `GET/PATCH .../sources/{sid}/text` (OCR correction → re-embed → `needs_review`), Gaps `POST/GET`.

**Public site**

6. `/{lang}/s/{slug}` (short quotes only, `Article` JSON-LD, 410 when unpublished) and `sitemap-syntheses.xml`.

**Frontend**

7. Export tab, Sharing tab (members, publish toggle with warning and copy link), Notifications page + bell, Shared with me.
8. *If P3's B5 is in:* Upload images dialog (reorder, citation form, photo tips), OCR review view, Gaps tab.

**Acceptance:** the .docx opens in Word and BibTeX imports into Zotero; a published synthesis is viewable logged out and returns 410 after unpublishing; an invited member sees the project under Shared with me.

## R6: Demo data, hardening, release

1. `app:seed-demo`: the "AI adoption in Ghanaian SMEs" project with pre-computed results (protects the demo from free-tier limits, spec 21).
2. Three EN guides in `content/guides/` with `BlogPosting` JSON-LD and `sitemap-guides.xml`.
3. Security checklist (spec 20) run and recorded; `composer audit` and `pnpm audit` clean.
4. One Playwright smoke test of the demo path; axe on the main screens; responsive pass at 360/768/1440 px.
5. Deploy to staging, tag `v1.0`.

**Acceptance:** the demo path runs on staging with seeded data, and every spec 20 security check passes.

---

## 6. Schedule

| When | Batch | Needs |
| --- | --- | --- |
| Day 1 morning | R1 | Local AI service running (P3's `ai-service`, `uvicorn`) |
| Day 1 afternoon | R2 | Gemini and Groq keys in `ai-service/.env` |
| Day 2 morning | R3 | OpenAlex and Semantic Scholar keys |
| Day 2 afternoon | R4 | – |
| Day 3 morning | R5 | P3's B5 merged (for images and gaps) |
| Day 3 afternoon | R6 | Staging access |

If a batch slips, the next one starts anyway and the leftovers move to R6. R1 and R2 never slip: they are the demo.

## 7. Risks

| Risk | Fallback |
| --- | --- |
| Free LLM quota runs out while testing | Cache every job result (`ai_cache`); test with 3–5 PDFs, not 15; seed the demo from saved results |
| P3's B5 not merged in time | Images and gaps stay behind flags / "Coming soon"; the rest of the demo is unaffected |
| Render cold start during the demo | `/ai/warmup` on workspace open; open the app 2 minutes early |
| One person reviewing their own PRs | CI must be green; every PR gets screenshots and a self-review against section 3 before merge |
