# Translations awaiting review

Spec 13: machine translation is allowed for a first draft, but a team member who reads the language reviews it before release. Until then, the strings are listed here.

When you review a file, tick it and write your name and the date. When you add machine-drafted FR or ES strings, add a row.

| File | Keys | Drafted by | FR reviewed | ES reviewed |
| --- | --- | --- | --- | --- |
| `backend/translations/api/shared.{fr,es}.json` | all `errors.*` (11 keys) | P1, B0 (machine draft) | [ ] | [ ] |
| `backend/translations/api/shared.{fr,es}.json` | `errors.turnstile_failed`, `errors.invalid_token`, `errors.email_not_verified` | P1, B1 (machine draft) | [ ] | [ ] |
| `backend/translations/api/auth.{fr,es}.json` | `validation.password.*` (3 keys) | P1, B1 (machine draft) | [ ] | [ ] |
| `backend/translations/api/shared.{fr,es}.json` | `validation.*` (8 keys: required, too_long, too_short, invalid, email, phone, accepted, confirmation) | P1, B1 (machine draft) | [ ] | [ ] |
| `backend/translations/api/auth.{fr,es}.json` | `auth.errors.*` (5 keys), `auth.messages.reset_link_sent` | P1, B1 (machine draft) | [ ] | [ ] |
| `backend/translations/api/auth.{fr,es}.json` | `auth.messages.email_change_sent` | P1, B2 (machine draft) | [ ] | [ ] |
| `backend/translations/public/{fr,es}.json` | `public.home.demo.*` (hero example synthesis, 8 keys) | P1, polish of P5 B2 (machine draft) | [ ] | [ ] |
| `backend/translations/public/{fr,es}.json` | `public.slogan` (moved from `home.eyebrow`), `public.theme.{legend,light,dark,system}`, `public.home.kickers.*` (5 keys) | P1, public UI v2 (machine draft) | [ ] | [ ] |
| `backend/translations/public/{fr,es}.json` | `public.get_started`, `public.home.slides.*` (default carousel headings and alt text), `public.home.carousel.*` | P1, hero carousel (machine draft) | [ ] | [ ] |
| `backend/translations/public/{fr,es}.json` | `public.pages.common.*`, `public.pages.about.*` (mission, audience, principles, facts, CTA), `public.pages.contact.*` (topics, reply note, links, form heading), `public.pages.features.tier_intros.*`, `public.pages.how_it_works.cta_heading` | P1, inner pages redesign (machine draft) | [ ] | [ ] |
| `backend/translations/public/{fr,es}.json` | `public.socials.*`, `public.footer.{product,legal,contact}`, `public.pages.contact.reach_heading`; page titles now use "|" | P1, brand + socials (machine draft) | [ ] | [ ] |
| `frontend/src/locales/{fr,es}/auth.json` | `modal.{tabs_label,tab_login,tab_register}` (auth modal switch) | P1, auth modal (reuses the existing "Log in"/"Sign up" wording) | [ ] | [ ] |
| `frontend/src/locales/{fr,es}/auth.json` | `login.{title,description}`, `register.{title,description}` (now "Welcome" headings), `modal.showcase.*` (split-screen pitch; sample text copied from `public.home.demo.*`) | P1, split-screen auth modal (machine draft) | [ ] | [ ] |
| `frontend/src/locales/{fr,es}/{projects,sources,overview}.json` | New namespaces: projects list, form and workspace; sources tab, upload, citation editor, statuses and errors; overview greeting, quick actions and limits | P1 (R1, P4 work; machine draft) | [ ] | [ ] |
| `frontend/src/locales/{fr,es}/research.json` | New namespace: search, section names, evidence panel, AI interpretation label, themes, methods table, synthesis (incl. the removed-statements notice) | P1 (R2, P4 work; machine draft) | [ ] | [ ] |
| `frontend/src/locales/{fr,es}/discover.json`, `sources.json` (`link.*`, `paste.*`, `unreadable.*`, link `errors.*`), `research.json` (`citations.*`) | R3: Find sources, suggested searches, citation chasing, add link, paste text, unreadable fallback, citation map | P1 (R3, P4 work; machine draft) | [ ] | [ ] |
| `frontend/src/locales/{fr,es}/overview.json` (`stats.*`, `charts.*`); `backend/translations/public/{fr,es}.json` (`public.account.*`) | Overview stat cards and charts; public header account menu when signed in | P1 (UI polish; machine draft) | [ ] | [ ] |
| `frontend/src/locales/{fr,es}/projects.json` (`form.disciplines*`, `form.discipline_placeholder`, `delete.{type_to_confirm,name_label,copy,copied,copy_name}`); `common.json` (`ui.remove_item`) | Discipline chips; type-the-name delete confirmation | P1 (UX fixes; machine draft) | [ ] | [ ] |
| `backend/translations/api/sources.{fr,es}.json` (`sources.link.*`, `sources.text.too_long`, `sources.error.*` for links: login_required, js_required, blocked, too_short, unsafe_url, fetch_failed, download_failed, upload_failed, text_too_long); `discover.{fr,es}.json` (new) | R3 backend: link and pasted-text sources, Find sources errors | P1 (R3, P2 work; machine draft) | [ ] | [ ] |
| `frontend/src/locales/{fr,es}/export.json` (new); `backend/translations/api/export.{fr,es}.json` (new: Word export labels and errors) | R5 Export tab and the .docx text | P1 (R5, P2/P4 work; machine draft) | [ ] | [ ] |
| `frontend/src/locales/{fr,es}/settings.json` (new), `common.json` (`account.profile`); `backend/translations/api/me.{fr,es}.json` (new) | Settings pages; avatar errors | P1 (R4 settings, P4/P2 work; machine draft) | [ ] | [ ] |
| `frontend/src/locales/{fr,es}/sharing.json` (new); `backend/translations/api/sharing.{fr,es}.json` (new); `backend/templates/emails/{fr,es}/*` (`project_invite`) | R5 Sharing tab, Shared with me, accept-invitation page; sharing API errors; project invitation email | P3 for P1 (R5, P2/P4 work; machine draft) | [ ] | [ ] |
| `frontend/src/locales/{fr,es}/sharing.json` (`description`, `publish.*`); `backend/translations/public/{fr,es}.json` (`public.synthesis.*`) | R5 publish card in the Sharing tab; the public synthesis page and its 410 page | P3 for P1 (R5, P2/P4/P5 work; machine draft) | [ ] | [ ] |
| `frontend/src/locales/{fr,es}/admin.json` (`layout.*`, `stats.*`, `audit.*`, new `users.*` keys: search submit, pagination label, usage, action confirmations and hint); `backend/translations/api/admin.{fr,es}.json` (new) | F12 admin console: users, user actions, usage stats, audit log | P3 for P1 (F12, P2/P5 work; machine draft) | [ ] | [ ] |
| `frontend/src/locales/{fr,es}/notifications.json` (new), `common.json` (`nav.notifications_unread`); `backend/templates/emails/{fr,es}/*` (`sources_ready`, `synthesis_ready`) | R5 Notifications page and bell; "Your sources are ready" and "Your synthesis is ready" emails | P3 for P1 (R5, P2/P4 work; machine draft) | [ ] | [ ] |
