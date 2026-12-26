# DevRank — Project Guide (CLAUDE.md)

A developer ranking & hiring platform. Developers build a public track record
(forum answers, AI-proctored quizzes), companies post jobs and reach out to
talent, admins moderate. **Laravel 12 + Inertia.js + React 19**, MySQL.

## Stack & architecture
- **Backend:** Laravel 12 (**12.78.0**, PHP **8.3**). Thin controllers → **fat services** in `app/Services/*`. One `*Service` per domain.
- **Frontend:** Inertia + React 19 in `resources/js/Pages/*`, layouts in `resources/js/Layouts/*`, shared bits in `resources/js/Components/*`. Vite build. `@/` alias → `resources/js`.
- **Auth/roles:** Spatie laravel-permission. Monaco editor for quiz code. Recharts for admin analytics. PDF, Excel, DataTables and axios packages were unused and removed on 25 Dec 2026.
- **Styling:** design tokens + global classes live in `resources/css/app.css`; page CSS in `resources/css/pages/*` (imported by app.css). Dark theme.
- **Full feature/role spec:** [`docs/FUNCTIONALITY.md`](docs/FUNCTIONALITY.md) — what every role can do, reconstructed from the code.

## Running it
- Dev (all-in-one): `composer dev` (serve + queue + pail + vite). Or `php artisan serve` + `npm run dev`.
- Build assets: `npm run build` (required after JS/CSS changes to see them without the dev server).
- **DB:** MySQL at `127.0.0.1:3306`, database `devrank`, user `root`, no password (XAMPP). `.env` is git-ignored.
- Reset data: `php artisan migrate:fresh --seed` (DemoUserSeeder is slow, ~10-17s).
- Queue is `database`; mail notifications are `ShouldQueue` — run `php artisan queue:work` for real sending. Mail → Mailtrap sandbox in `.env`.

## Seeded logins (from seeders)
- Super-admin: `admin@devrank.com` / `Admin@123`
- Sub-admin: `subadmin@devrank.com` / `Admin@123`
- Demo candidates: e.g. `arjun@devrank.com` / `Demo@123`
- Demo companies: e.g. `harshit@techventures.com` / `Demo@123`

## Roles (Spatie) & access
`guest` (public) · `candidate` · `company` · `sub_admin` · `super_admin`.
Routes in `routes/web.php`; signed-in areas require **verified + active** account.
Full role→feature breakdown: the shared "DevRank — Functionality by Role" doc.
- **Quiz/challenge/question management (upload) is permission-gated**, not role-gated: the `admin/quiz` group requires **`permission:quizzes.manage`** (super_admin always; **sub_admin when granted** — it's in sub_admin's default grants). **Deleting** quizzes/questions requires **`quizzes.delete`** (super_admin only; sub_admin auto-excluded via the `%.delete%` rule). Delete buttons are hidden in the UI when the admin lacks `quizzes.delete` (`auth.user.permissions`), and the AdminLayout hides the "Quiz Mgmt" nav item without `quizzes.manage`. To revoke upload access from a specific sub_admin, remove `quizzes.manage` from that account. Candidates/companies are never allowed (403).

## Scoring & limits
Three user scores:
- `total_rank_score` — earned activity (forum likes/replies/accepts + quiz points).
- `human_score` (candidates) — % of AI-analysed coding answers **not** flagged as AI. Computed in `ScoreService`.
- `trust_score` (companies) — hiring conduct, a **weighted blend** of two signals: interview-board ghosting rate (matched by `company_name`) **and** application-response conduct (see SLA below). Only the signals a company actually has are counted, so a review-only company scores as it did before the blend.

`ScoreService` recomputes on quiz-complete, interview events, **and every application status change**; full backfill via **`php artisan devrank:recompute-scores`** (also scheduled daily to catch applications that silently cross the SLA). Points & monthly limits are config in **`config/devrank.php`** (`points.*` incl. `interview_review` + `github_verified`, `limits.*`, `ai.*`, `sla.*`, `github.*`, `privacy.*`).
Posting an interview review awards `points.interview_review` (default 15), reversed on delete (floored at 0).
Quiz ranking uses a **delta model** (retakes bank only improvement; AI-flagged answers earn 0). **GitHub import** uses the same delta model (reconnecting refreshes stats without re-awarding).

## Response SLA / "zero ghosting" enforcement (#10)
- **Mandatory rejection reasons:** rejecting a job applicant requires a reason (≥10 chars), enforced **server-side** (`JobController::updateApplicationStatus` `required_if:status,rejected`) *and* in the Applicants UI (confirm disabled until valid). No silent closes.
- **Response SLA feeds trust_score:** `job_applications.responded_at` is stamped on the first move off `applied` (stops the SLA clock). Applications left un-responded past **`config('devrank.sla.response_days')`** (default 14) count as breaches; `trust_score = 100 − weighted(ghost_rate, sla_breach_rate)` (`sla.ghost_weight`/`sla.response_weight`). `ScoreService::updateTrustScoreForUser` / `applicationBreachRate`.
- Applicants view flags **overdue/awaiting** applicants + shows an SLA banner. `getJobApplicants` returns `awaiting_response` / `sla_overdue` per row.

## Security & DPDP compliance
- **Security headers:** `app/Http/Middleware/SecurityHeaders.php` on the web group (X-Content-Type-Options, X-Frame-Options, Referrer-Policy, Permissions-Policy, X-Permitted-Cross-Domain-Policies, HSTS on https). ⚠️ CSP intentionally **not** enforced (Vite/Inertia inline assets need nonces).
- **Rate limiting:** `throttle` on login (5/min), register (10/min), password-reset (5 & 6/min), data-export (4/min).
- **DPDP (Digital Personal Data Protection Act, 2023) — implemented:** consent capture at registration (mandatory checkbox incl. a **"I am 18+" declaration** → `users.consented_at`); public `/privacy` + `/terms` pages (`LegalController`) — the notice covers access/correction/erasure/withdraw, the **nominee right (§14)** and **escalation to the Data Protection Board of India**; **data export** `GET /account/data-export` (full JSON); **erasure** `DELETE /account` (password-confirmed → PII scrubbed, email released, soft-delete, authored content anonymised) via `AccountService`; self-service hub `/account/settings` (`Settings/Account.jsx`); grievance contact (officer + phone, env-overridable) in `config('devrank.privacy.*')` — shown on both pages. **Still open (operational, owner):** breach-notification process + retention policy. Full audit: [`docs/SECURITY_DPDP.md`](docs/SECURITY_DPDP.md).
- **The personal-data surface lives in `AccountService`** — when adding a personal field, update export + erasure there.

## GitHub import — verified rank signal (#6)
- **Laravel Socialite** GitHub OAuth **connect** flow (account link for logged-in candidates, NOT a login provider): `GithubController@redirect|callback`, routes `/auth/github/{redirect,callback}` (candidate-only). `GithubImportService::linkAndImport` verifies identity (`users.github_id` unique — one GitHub per account), imports public repos/followers/stars/top-language (forks excluded, public API), and banks **capped** rank points (`config('devrank.github.points')` + `points.github_verified`) via the **delta model**.
- **Master switch `config('devrank.github.enabled')`** = true only when `GITHUB_CLIENT_ID` is set → the "Connect GitHub" UI/routes stay hidden (404) with no OAuth app (mirrors `aiEnabled`). Exposed to React as shared prop **`githubEnabled`**. Candidate dashboard shows a connect card → verified badge.
- Owner setup: register an OAuth app at github.com/settings/developers, callback `<APP_URL>/auth/github/callback`, set `GITHUB_CLIENT_ID`/`GITHUB_CLIENT_SECRET`.

## Verifiable rank credentials (#2) — BUILT
- **Signed embeddable badge + public audit page.** `CredentialService` mints a public, revocable token per candidate (`credential_tokens`). Public routes: **`GET /badge/{token}.svg`** (hand-built shields-style SVG, rendered live from the DB each request — forged query params ignored; `metric=rank|tag:{slug}|human`) and **`GET /verify/{token}`** (`Verify/Credential.jsx` audit page — rank/score/percentile/skill-rankings/how-earned, already-public data only). Candidate dashboard has a **"Your verified rank badge"** card (live preview + copy Markdown/HTML/Link + rotate/revoke); token minted opt-in. `human` metric **404s while `config('devrank.ai.enabled')` is off** (never leaks a hidden readout). Secret: `config('devrank.credentials.secret')` (falls back to `APP_KEY`). Design notes: [`docs/CREDENTIALS_SCOPE.md`](docs/CREDENTIALS_SCOPE.md).

## Judge0 objective code execution (#1) — BUILT (unlocks coding challenges)
- **Runs coding submissions against hidden test cases** for a provable correctness score — this makes coding questions gradable **without AI**. `Judge0Service::run(source, language, testCases)` submits each case to Judge0 (`POST /submissions?wait=true`), status id 3 = passed; returns passed/total + weighted score. Never throws — sandbox failure → graceful fallback (0 marks, no crash).
- **Master switch `config('devrank.judge0.enabled')`** = true only when `JUDGE0_URL` is set (self-hosted or RapidAPI; `JUDGE0_KEY`/`JUDGE0_HOST` optional). Off by default. Exposed to React as shared prop **`judge0Enabled`**.
- **Coding is shown/gradable when `codingEnabled()` = Judge0 OR AI is on** (`QuizService`) — replaces the old AI-only gate everywhere (attempt view, published-count, completion denominator, admin builder). `gradeCoding` now combines **Judge0 correctness** (`marks = round(marks × weight_passed/weight_total)`, stored in `quiz_answers.tests_passed/tests_total`) with the **AI human-check** (integrity flag): AI-flagged cheating → 0 marks regardless of correctness; "it's human AND passes 18/20". With Judge0 on and AI off, coding is graded purely on correctness (`ai_flagged` stays false).
- **Test cases:** `question_test_cases` (input, expected_output, is_sample, weight). Admin coding-question form has a test-case editor (sample cases shown to candidates; hidden cases grade silently); a coding question needs ≥1 test case when Judge0 is on. Candidate attempt shows sample tests + a **"▶ Run sample tests"** button → `POST /quiz/attempt/{attempt}/run` (`throttle:20,1`, `runSamples`) with per-case pass/fail + actual output.
- ⚠️ To turn on: set `JUDGE0_URL` (e.g. self-hosted `http://localhost:2358`). Language map in `config('devrank.judge0.languages')` (JS/Python/PHP/Java/C++).

## AI mock interview (#5) — BUILT (data moat)
- **Practise the real rounds companies run**, built from crowd-sourced interview-board reports. `MockInterviewService`: `prepData(company, role)` aggregates real `rounds_detail` (types/difficulty/descriptions) + `tips`; `start()` creates a `mock_interviews` session (JSON `transcript`); `complete()` grades it. Candidate routes `/mock-interview{,/{mock},/{mock}/submit}` (candidate-only, `throttle:10,1`); pages `MockInterview/Index|Show`; entry via nav "🎤 Mock Interview" + interview-board "Practice with AI".
- **Two modes (gated on `config('devrank.ai.enabled')`):** AI **on** → questions AI-generated grounded in the real data + each answer scored 0–10 with feedback + an overall readiness score/summary (reuses the Anthropic call pattern from `AiScoringService`). AI **off** → "prep mode": questions derived directly from the real rounds, real tips shown, **no API call/cost** (`ai_graded=false`, no score).

## Smart matching (#4), skill paths (#9), seasons/challenges (#8) — BUILT
- **Matching (`MatchService`):** 0–100 score = skill overlap (candidate forum tags ∩ job tags, 50%) + rank (25%) + experience fit (15%) + preference fit (10%). Candidate dashboard "Top job matches" + **open-to-work toggle** (`MatchController::toggleAvailability`); company **Browse Talent** (`/company/talent`) ranks `open_to_work` candidates by match to a chosen job. **Saved searches + job alerts:** candidates save job-board filters (`saved_searches`), and `JobService::fireJobAlerts` notifies them (`job_alert`) when a matching job is posted (`SavedSearch::matchesJob`).
- **Skill paths (`SkillPathService`, `/skill-paths`):** per-skill "climb" (engaged, room to improve) vs "new" paths recommending unattempted published quizzes in that tag + open forum questions to answer. Built from existing content — no authored curriculum.
- **Seasons / leagues / weekly challenges (`SeasonService`, public `/challenges`):** `seasons` + `season_scores`; a **weekly challenge is a Quiz** with `is_challenge` + `season_id` + `challenge_starts_at/ends_at`. **Season points = sum of a candidate's BEST percentage per season challenge** (idempotent on retakes); leagues **Gold (top 10%) / Silver (35%) / Bronze** by season rank. Awarded in `QuizService::completeAttempt`. `SeasonSeeder` creates a current season + 2 live challenges.
- **How challenge/test questions are uploaded:** a challenge is just a quiz, so questions go through the **existing admin quiz builder** (`Admin/Quiz/Questions.jsx` → `storeQuestion`, one at a time) **plus a bulk JSON import** — `POST /admin/quiz/{quiz}/questions/bulk` (`storeQuestionsBulk`, paste-JSON panel): an array of `{body, marks?, explanation?, options:[{option_text,is_correct}]}` MCQs (exactly one correct each). Flag the quiz as a challenge + set its window in the quiz create/edit form (auto-joins the current season). Coding questions still need AI grading (blocked when AI off).

## Verified hire outcomes + salary transparency (#11) — BUILT
- **Two-sided hire confirmation + aggregate salary transparency.** `HireService` + `hire_outcomes` table (one row per `job_application`, unique). Flow: a company **records a hire** from the Applicants view (`POST /company/applications/{application}/hire` → `Company\JobController@hire` → `recordHire`) capturing the real offer (`offered_salary`/`salary_currency`/`salary_period`/`starts_on`); the application moves to the **new terminal `hired`** pipeline stage (enum extended in the migration), the SLA clock is stamped, and the candidate is notified. The candidate then **confirms or declines** on `/hires` (`Hires/Index.jsx`; `POST /hires/{hireOutcome}/confirm|decline`, candidate-only) — confirm → `status=verified`; decline → `status=declined` **and the application rolls back to `offered`** (pipeline stays honest). Statuses: `pending → verified | declined`.
- **Salary is candidate-consented + k-anonymised.** At confirm time the candidate opts into sharing (`salary_shared`, default false) and can stop or start it any time on `/hires` (`PUT /hires/{hireOutcome}/sharing`). Public **`GET /salaries`** (`Salaries/Index.jsx`, `HireController@salaries`) shows **aggregate-only** medians/p25–p75/ranges from `verified` + `salary_shared` outcomes — never an individual figure. Every bucket (overall / by experience level / by role) is **suppressed until 5 different people share in it** (`hires.min_sample`, never below 5; one offer per person); the p25–p75 range needs 10 (`hires.range_sample`); figures are rounded to ₹50,000 (1,000 in other currencies). Salaries are **annualised** (monthly × 12) and **grouped per currency** (never blended); the largest-sample currency is reported.
- **Trust signal, not score mutation:** verified hires surface as a **"Verified Hires" count** on the public company profile (`PublicProfileService::getCompanyProfile` → replaced the old hardcoded "42 Platform Hires" mock) and company dashboard stats. The penalty-based `trust_score` formula (ghosting + SLA) is intentionally **left untouched** to preserve its tested invariants.
- **DPDP:** the offer figure is personal data — added to `AccountService` **export** (`hire_outcomes`) and **erasure** (nulls `offered_salary` + sets `salary_shared=false` so it drops out of transparency aggregates, keeping only the anonymised hire fact). Salary sharing is explicit opt-in (consent).
- **Notifications:** `hire_recorded` (→ candidate), `hire_verified` / `hire_declined` (→ company) via `NotificationService::notify`.
- Nav: **"Salaries"** public link (all roles) + candidate **"🎉 My Hires"** dropdown item; candidate dashboard shows a **pending-hire confirmation card** (`stats.pending_hires`). Config: `config('devrank.hires.min_sample')` (env `DEVRANK_SALARY_MIN_SAMPLE`).

## Deployment (live on shared hosting — samatasrivastva.com)
- **Live site:** `https://www.samatasrivastva.com` (cPanel shared host, `/home3/samarev5/samatasrivastva.com`). Forced HTTPS+www via a root `.htaccess` that routes to `public/` (app kept whole in the domain folder — host locks the docroot). PHP 8.3, Composer 2.6, no Node on server (assets prebuilt + shipped).
- **Not indexed:** `robots.txt` Disallow all + `<meta robots noindex>` + `X-Robots-Tag` header, all gated on **`config('app.indexable')`** (env `APP_INDEXABLE`, default false). Flip to true + edit robots.txt to go public.
- **DB-backed** sessions + queue (`SESSION_DRIVER`/`QUEUE_CONNECTION=database`); **ONE shared-host cron** (virtunize-style) — ⚠️ **must use the explicit PHP 8.3 binary, NOT plain `php`** (cron's default `php` on cPanel can resolve to an older version → the app's `>=8.3` platform check fails every run and nothing is scheduled): `* * * * * cd /home3/samarev5/samatasrivastva.com && /opt/cpanel/ea-php83/root/usr/bin/php artisan schedule:run >> /home3/samarev5/logs/cron-samatasrivastva.log 2>&1`. The Laravel scheduler in **`routes/console.php`** drives everything: daily `jobs:expire` (00:00) + `devrank:recompute-scores` (02:00) + **`queue:work --stop-when-empty --max-time=50 --tries=3` every minute, `runInBackground()` + `withoutOverlapping(2)`** (no persistent worker, no separate queue cron — mail/notifications drain within ~a minute). Mail = Mailtrap sandbox for now. Judge0/AI off (MCQ-only). **GitHub OAuth configured on production** — OAuth app registered, `GITHUB_CLIENT_ID/SECRET` set in the server `.env`, callback `https://www.samatasrivastva.com/auth/github/callback`; the Connect-GitHub card is live on the candidate dashboard.
- **Deploy workflow (delta):** edit + commit in the working folder → `npm run build` if JS/CSS changed → run `C:\Users\samsr\devrank-deploy\sync.ps1` → it writes ONLY the changed files (+ rebuilt `public/build`, minus dev/secret/compiled-source/.md) into `devrank-deploy\changes\` → upload that folder's contents (overlay) → on server `php artisan config:clear && config:cache && route:cache && view:cache` → `git rev-parse HEAD > devrank-deploy\.last-deploy` to advance the baseline. Local-only `devrank-deploy\docs\` holds the credentials + features Word docs (never uploaded). Full runbook: [`docs/DEPLOYMENT.md`](docs/DEPLOYMENT.md).

## Lazy loading / code-splitting
- **Inertia pages are lazy-resolved** in `app.jsx` — `import.meta.glob('./Pages/**/*.jsx')` (no `eager`), `resolve` returns `importPage()` (a Promise). Each page is its **own chunk**, fetched on demand; the main app bundle is ~10 KB (was ~383 KB when eager). Inertia caches resolved components so back/forward is instant. Heavy sub-deps stay isolated (`charts`/`monaco`/`RichTextEditor` chunks; `vendor` = React/ReactDOM/Inertia in one chunk — don't split it). **Prefer lazy where possible:** React.lazy for heavy/below-the-fold components (e.g. `RichTextEditor`), per-page chunks for pages. The reveal re-arm (finish/navigate/popstate) already covers lazy pages.
- **`MultiSelect`** (`resources/js/Components/MultiSelect.jsx`, CSS `components/multiselect.css`) — reusable searchable multi-select dropdown (checkbox list + filter box, click-outside/ESC close). Props: `options:[{value,label}]`, `selected:[]`, `onChange(next)`, `placeholder`, `searchPlaceholder`.

## Dialogs (no native browser popups)
- **Never use `window.confirm` / `window.prompt` / `alert`** — they don't match the dark theme. Use the portal-styled system in **`resources/js/lib/dialog.jsx`** (CSS `resources/css/components/dialog.css`): `await confirmDialog(msg, { title, confirmText, cancelText, danger })` → `bool`; `await promptDialog(msg, defaultValue, { title, placeholder, confirmText })` → `string | null`; `toast(msg, 'success'|'error'|'info')`; `copyToClipboard(text)` → Promise (async Clipboard API + `execCommand` fallback) — used for "🔗 Copy link" buttons which `.then(() => toast('Link copied'))`. Imperative Promise API in its own React root on `<body>` (`#dr-dialog-root`), usable anywhere without wrapping the app. ESC/backdrop cancels, Enter confirms; `danger:true` = coral button. All native `confirm`/`prompt` call sites route through it.

## UI conventions (nav / footer / legal — added this pass)
- **Forum filtering:** `/forum` accepts `search`, `category` (id **or** slug — `getTopics` handles both), a **multi-select `filters[]` array** (a searchable `MultiSelect` dropdown **before** the search box: `latest | pinned | hot | unanswered | solved`), and **`tag`** (trending-tag + topic-tag chips are clickable → filter by tag slug; active-tag chip with clear; **Clear** button clears all). `getTopics($search,$categoryId,$filters,$tag)`: the content filters (`pinned|hot|unanswered|solved`) combine with **OR** (grouped, so they AND with search/category/tag); `latest` forces newest-first ordering, else pinned→activity. Topics expose **`is_solved`** (via `withExists`) for the Solved badge — there is **no `accepted_reply_id` column**.
- **Leaderboard:** candidate table has **no per-row "View"** action (removed — it was a dead `href="#"`). Skills filter is a **searchable multi-select dropdown** (`MultiSelect`) next to the search box — sends `tags[]` (array of slugs), `getCandidates($search, $tags)` does an **OR** match (`whereHas('replies.topic.tags', whereIn slug)`); selecting a skill applies immediately, **Search** applies the text, **Clear** resets both (shown only when something is active). The old hardcoded top-row skill buttons are gone.
- **Forum categories sidebar:** `ForumService::getCategories()` uses `withCount('topics')` ordered by `topics_count desc` → real counts, busiest categories first (previously selected no count, so every sidebar count rendered `0`). The forum filter-bar clear button is labelled **Clear** (was "Reset").
- **Job board search vs filters are independent:** the filter-panel **"Clear all"** clears only the facet filters and **keeps the search text**; a separate **Clear** button next to Search clears only the search text (keeps facets). Display-only job tags use **`tag tag-static`** (`cursor:default` — the shared `.tag` is `cursor:pointer` for the clickable filter tags).
- **Job apply = résumé upload + per-application info-sharing consent (DPDP).** The `ApplyForm` on `JobBoard/Show` (sidebar) has: cover letter, an optional résumé (a saved one, or a pdf/doc/docx upload ≤5 MB, stored privately), and **"Share with this employer"** checkboxes for the contact fields the candidate actually has (email/phone/location/github/linkedin — passed as the `shareable` prop from `JobBoardController@show`). Only the ticked fields are saved to **`job_applications.shared_fields`** (JSON) and surfaced to the company. `JobService::getJobApplicants` returns **`shared_contact`** built **server-side** from `shared_fields` (never leak un-shared fields); `Company/Jobs/Applicants` renders them as chips. Uses `forceFormData` for the upload. DPDP: `shared_fields`+`resume_path` added to `AccountService` export; erasure nulls `resume_path`/`cover_letter`/`shared_fields` on the candidate's applications.
- **`RichTextEditor` clears on form reset.** TipTap sets `content` once at init; a `useEffect` now syncs **external** `value` changes into the editor (tracked against a `lastEmitted` ref so typing doesn't fight the caret). So a form that does `form.reset()` on success (e.g. the forum reply) actually **clears the editor UI**, not just the form data. On-page content forms clear on success; forms that redirect clear by navigating away; search/filter forms intentionally keep their query.
- **"Order by latest":** content feeds default newest-first and already did (`->latest()` / `orderByDesc('created_at')` in Admin/Interview/Jobs-admin/Notifications/Quizzes/Hires/Interests). Intentionally-ranked views are the exceptions and stay as-is: leaderboard & admin-candidates (by `total_rank_score`), seasons (by points), public job board (featured → `published_at`), company applicants (pipeline stage → `created_at`), forum default (pinned → last activity; the **Latest** filter gives pure newest-first).
- **Public legal/info pages:** `/privacy`, `/terms`, `/cookies`, `/about` (all `LegalController`, pages in `resources/js/Pages/Legal/*`, wrapped in `MainLayout` + `FullFooter`). Footer legal links point to these; Company column is **About Us only** (Blog/Careers/Press removed).
- **Footer** (`Components/Footer.jsx`): `FullFooter` (marketing, dynamic year, `SocialLinks` — placeholder `#` hrefs until real URLs given) is placed **outside** page content containers (putting it inside a padded `.container`/`.profile-container` leaves a blank bar below it). Signed-in shells that lack a marketing footer (`AdminLayout`, `CompanyLayout`) render a slim `.app-footer` copyright bar instead.
- **Top nav** (`MainLayout`): logo → `/dashboard` when signed in (else `/`); admin pages get a full-width bar (`navbar--admin`) with role nav links (admin is no longer blank); the user pill shows a `▾` caret; the dropdown has no separate "Admin Panel" item (Dashboard already redirects admins there). `NotificationBell` always shows a count badge (muted `.is-zero` at 0).
- **Job board filters are multi-select** (checkboxes, not radios): `job_type`/`work_mode`/`experience` are arrays → `whereIn` in `JobService::getPublicJobs`; `JobBoardController` normalises each to an array; `SavedSearch::matchesJob` accepts array-or-scalar filters.

## Roadmap status (11-item plan; see FEATURE-STATUS.md for detail)
**Built ✅ (11/11 — COMPLETE):** #1 Judge0 code execution · #2 verifiable rank credentials · #3 bias-reduced hiring · #4 smart matching · #5 AI mock-interview · #6 GitHub import · #7 in-app notifications · #8 seasons/leagues/weekly challenges · #9 skill paths · #10 response SLAs · #11 verified hire outcomes + salary transparency.
**Polish done:** admin **Seasons UI** (`/admin/seasons`, `Admin\SeasonController`, gated by `quizzes.manage`; single active season); **bulk import now supports coding + test cases** (`{type:"coding",language,test_cases:[…]}`); **Reverb real-time notifications** (additive to polling — see In-app notifications); **HMAC receipt** on `/verify` (`CredentialService::receipt`).
**Resolved:** the `monaco-editor` transitive **dompurify** advisory is fixed via an npm **`overrides`** block forcing `dompurify@^3.4.15` (patched) → `npm audit` = **0 vulnerabilities**. (Monaco is CDN-loaded at runtime, so this was dev-dependency hygiene, not the forum XSS boundary — that's server-side HTMLPurifier.)
**Owner config to go live (not code):** `JUDGE0_URL` (unlocks coding) · GitHub OAuth (`GITHUB_CLIENT_ID/SECRET`) · staging `.env` (`APP_DEBUG=false`, HTTPS, SMTP) · cron `schedule:run` (daily `jobs:expire` + `devrank:recompute-scores`) · optionally `DEVRANK_AI_ENABLED=true`+`ANTHROPIC_API_KEY` for the AI human-check.

## Conventions & gotchas (learned the hard way)
- **`auth.user.roles` is an array of STRINGS** (`getRoleNames()`). In React use `roles.includes('candidate')` — **never** `roles.some(r => r.name === …)` (silently always false).
- **`.container`** is a global centered 1200px wrapper (defined in `app.css`), NOT bare Tailwind. Footer (`.home-footer`) is full-bleed by design.
- Base **`.btn` / `.btn-*`** button classes live in `app.css` (they were missing before; don't re-inline them per page).
- Fonts (**Geist**, Geist Mono, Instrument Serif) are loaded via Google Fonts `<link>` in `resources/views/app.blade.php`.
- **`ProfileViewLog`** columns are `company_id` / `candidate_id` / `view_type` (not viewer_id/profile_id).
- **Contact gate + identity anonymization share ONE rule (`AnonymityService`).** The "mutual interest" rule — reveal to the candidate themselves, an admin, or a **company whose interest that candidate has ACCEPTED** — is `AnonymityService::canReveal` (batch: `revealSet`/`shouldMask`). Two things it gates, both enforced **server-side** (masked data never reaches the client):
  - **Contact details** (`email`, `github_url`, `linkedin_url`) are always private on the public profile; page reads `contact_unlocked`. Applicants who **applied** to a company's job still show their résumé in the applicant view (consented by applying) — intentionally not gated.
  - **Bias-reduced hiring (#3):** a candidate who opts into **`users.anonymous`** has their **name → "Candidate #XXXX", avatar/location nulled** in discovery (`PublicProfileService` sets `identity_locked`; `LeaderboardService` + Browse Talent set `masked`) until mutual interest. **Rank/skills/answers stay visible** (evaluate on merit). Candidate toggles it on the dashboard ("Go anonymous" → `POST /candidate/anonymous`).
- **Forum posts & replies are rich HTML** (TipTap editor, `resources/js/Components/RichTextEditor.jsx`, React.lazy-loaded so it stays out of the main bundle). **`HtmlSanitizer` (HTMLPurifier) is the single XSS trust boundary** — every body is sanitized server-side on save in `ForumService` (never trust the client). Bodies render via `dangerouslySetInnerHTML` with `.rich-content` styling. Inline images upload to `POST /forum/upload-image` → `storage/app/public/forum-images` (public disk). Body length is validated on **stripped-text** length, not raw HTML.
- **composer:** runtime is now **PHP 8.3** (`composer.json` requires `^8.3`, `config.platform.php=8.3.36`). The lock was re-resolved to **symfony 7.4** (8.3-compatible), so **`--ignore-platform-reqs` is NO LONGER needed** — plain `composer install/update` works. (Previously symfony v8 in the lock needed 8.4, forcing the ignore flag.) `composer check-platform-reqs` passes clean on 8.3; `composer audit` = 0 advisories.
- **AI scoring** (`AiScoringService`) needs `ANTHROPIC_API_KEY`. **Master switch: `config('devrank.ai.enabled')` (`DEVRANK_AI_ENABLED`, default `false`).** When **off** AND Judge0 also off (phase-1 launch, no key, no cost): quizzes run **MCQ-only** (coding questions are filtered out of `getQuizForAttempt` and the completion denominator via `codingEnabled()`, and `gradeCoding` short-circuits so **zero API calls** are made), the admin quiz builder blocks coding questions, and the **`human_score` "% Human" UI is hidden**. **Note:** enabling **Judge0** alone (see #1) unlocks coding questions (graded on correctness) even with AI off — `codingEnabled()` = Judge0 OR AI. (leaderboard column, candidate dashboard card → shows Profile Views instead, public profile readouts). The flag is exposed to React as the shared Inertia prop **`aiEnabled`**. When **on:** model id / threshold / blend weights / `flag_on_api_failure` are all `config('devrank.ai.*')`; on API failure the flag decision falls back to the paste/typing heuristic (paste-cheating still caught), quality degrades to manual-review — no crash.
- Config keys for limits are `config('devrank.limits.monthly_applications|monthly_job_posts|monthly_outreach', …)`.
- ⚠️ **`SUM()`/aggregate aliases must NOT collide with a cast attribute.** Eloquent runs `$casts` over *any* selected column by name — so `selectRaw('SUM(passed) as passed')` on a model that casts `passed => boolean` collapses the sum to `true`/`1` (silent data corruption, not an error). Alias aggregates to a **non-attribute** name (`passed_count`, `flagged_count`, `total`). Bit us during the query-pattern perf pass; verified via naive-vs-grouped cross-checks. Grouping *by* a real column (`status, COUNT(*) as c`) is fine — the cast on `status` just re-emits its own value.
- **Data-loading is query-pattern-bound, not index-bound.** Three index passes + per-table composites cover every hot filter (`interest_requests`, `topic_tag`, `job_applications (jobs_listing_id/status, user_id/status, status/responded_at)`, `quiz_attempts (quiz_id/status, status/completed_at)`, `season_scores (season_id/points)`, etc.) — an audit found **no missing-index issues**. The remaining wins are collapsing N+1 / per-row-count loops into one grouped query (done for MockInterview practice picker, admin Quiz/Season index, SkillPath, company public profile, candidate dashboard). Pattern everywhere: fetch a collection, then `selectRaw('key, COUNT(*)/SUM(...)')->groupBy('key')->pluck(...)` keyed in PHP, or `whereDoesntHave` instead of a pull-all-ids `whereNotIn`.

## Frontend motion & interaction layer
A small, reusable, **reduced-motion-safe** system powers all page animation — don't hand-roll per-page effects, use these:
- **CSS:** `resources/css/animations.css` (imported last in `app.css`). Keyframes + utility classes.
- **Engine:** `resources/js/lib/reveal.js` — an IntersectionObserver, armed globally in `app.jsx`. Adds `.js-reveal` to `<html>`; a 1.5s safety-net (armed *inside* `scanReveal`) reveals anything still hidden, so **content is never stranded invisible** (no-JS = fully visible). ⚠️ **Re-arm on `finish` is not enough:** browser back/forward restores the page via **`popstate`, which does NOT fire Inertia's `finish`** → `scanReveal` never runs → every `[data-reveal]` stays at `opacity:0` and the page looks blank (the safety net also never arms). Fixed by also re-arming on Inertia **`navigate`** + a native **`popstate`** listener (`app.jsx`). If you add a new navigation path, make sure reveals re-arm after it.
- **`CountUp`** component (`resources/js/Components/CountUp.jsx`) — viewport-triggered number roll; use for real numeric stats only.
- **Conventions (attributes/classes):**
  - `data-reveal` on a section/card → fade+slide in on scroll/load. Variants: `="fade"`, `="scale"`, `="left"`, `="right"`, `="none"` (state-only, for bars).
  - `data-reveal-stagger="80"` on a **parent** → its direct `[data-reveal]` children get an incremental delay (value = ms step).
  - `bar-grow` + `data-reveal="none"` + `style={{'--bar-w': pct}}` → a meter that grows 0→target when revealed. Convert any inline-width fill this way.
  - Hover/press: `hover-lift` (cards), `hover-raise` (small), `pop-on-active` (buttons), `link-underline`, `hover-sheen`. Ambient: `dr-live-dot`, `dr-float`, `dr-skeleton`.
- ⚠️ Numbers "counting" (e.g. a stat briefly showing a low value) or a dim first frame in a screenshot are **CountUp / reveal mid-animation, not bugs**. Verify final values in the DB/tinker, not a mid-flight screenshot.

## Company applicant view & admin categories (added this pass)
- **Company sees applicants per job:** `GET /company/jobs/{job}/applicants` (`Company\JobController@applicants`) → `Company/Jobs/Applicants.jsx`; status moves via `PUT /company/applications/{application}/status`. Backed by `JobService::getJobApplicants/getRecentApplicants/updateApplicationStatus`. Owner-scoped.
- **Company & Admin dashboards read real data** now — `DashboardService::getCompanyStats` returns real pipeline/trust/outreach/recent-applicants (the old page was hardcoded mock).
- **Admin forum-category CRUD:** `/admin/categories` (`AdminController@categories|storeCategory|updateCategory|destroyCategory|toggleCategory` → `AdminService`), page `Admin/Categories.jsx`. Delete is **blocked while a category has topics** (topics require a category).

## In-app notifications (engagement)
- Purpose-built (NOT Laravel's `Notifiable` DB channel): table **`user_notifications`**, model `UserNotification`, `NotificationService`, `NotificationController`, page `Notifications/Index.jsx`, and a nav bell **`Components/NotificationBell.jsx`** (in `MainLayout`, so candidates + companies; admins on `AdminLayout` don't get it yet).
- **Delivery = polling + optional Reverb push.** The bell fetches `GET /notifications/feed` every 45s (visible tab) + after each Inertia nav. **Real-time is an additive layer:** `NotificationService::notify` fires `App\Events\NotificationCreated` (`ShouldBroadcastNow`) on private channel `notifications.{userId}`, wrapped in try/catch so a broadcast failure never breaks the DB write. Frontend `resources/js/lib/echo.js` is a **guarded** Echo/Reverb singleton — null (real-time off, polling covers it) unless `VITE_REVERB_APP_KEY` is set. Off by default (`BROADCAST_CONNECTION=log/null` = no-op). To enable: `BROADCAST_CONNECTION=reverb` + `REVERB_*`/`VITE_REVERB_*` (see `.env.example`) + `php artisan reverb:start`.
- Routes: `GET /notifications`, `GET /notifications/feed` (JSON), `POST /notifications/read-all`, `POST /notifications/{notification}/read`. Fetch POSTs send the `X-XSRF-TOKEN` cookie header.
- **Triggers** (call `app(NotificationService::class)->notify(...)`, `actorId` skips self-notify): outreach received (`InterestService::sendInterest`), interest accepted/declined (`respond`), answer accepted + new reply (`ForumService`), quiz passed (`QuizService::completeAttempt`), **rank-up** (`ScoreService::notifyRankChanges` — daily via `recompute-scores`, compares `users.last_rank_position`, silent on baseline), **admin moderation** (`NotificationService::notifyAdmins` → all super+sub admins, fired when an interview review auto-hides at the report threshold). Admins inherit the bell because **`AdminLayout` wraps `MainLayout`**.

## Automated tests (added in the module-testing pass)
- **`php artisan test`** runs against a separate **`devrank_test`** database (phpunit.xml) with `RefreshDatabase` — never the dev DB. Create it once: `CREATE DATABASE devrank_test;` (XAMPP root, no password).
- **`npm run test:jsx`** fails if any file in `resources/js` uses a name (component or variable) it never imports/declares (that crash blanked the reset-password page).
- Module test reports + tracker live in the project files (`testing/`). Every fix gets a test proved to fail with the fix undone.

## Auth hardening (module 1)
- **Rate limits are per route:** the `throttle` alias is `App\Http\Middleware\ThrottlePerRoute` (adds method+URI to the key). Laravel's default shared ONE counter per user/IP across every throttled route.
- **Password change signs out other sessions:** `AuthenticateSession` is on the web group; reset also rotates `remember_token` and fires `PasswordReset`.
- **No account enumeration:** forgot-password always says "If that email is registered…"; the reset form gives the same "invalid or expired link" for unknown email and bad token.
- **Back after logout shows nothing:** `NoStoreForAuthenticated` sets `Cache-Control: no-store` + `Inertia::encryptHistory()` for signed-in users; logout calls `Inertia::clearHistory()`. (History encryption needs a secure context: HTTPS or localhost/127.0.0.1.)
- **Themed error page:** `bootstrap/app.php` renders `Pages/Error.jsx` for 403/404/429/503 (500 too when `APP_DEBUG` is off); 419 → `back(303)` with "page expired" (JSON callers still get 419); an expired verify link → `/email/verify` with `status=link-expired`.
- Login uses `redirect()->intended()`; shared `auth.user.verified` (the bell only polls when verified).
- **Local:** the XAMPP subfolder URL (`localhost/devrank/public`) loads blank because Vite chunks are requested from `/build/…`; use `php artisan serve` (127.0.0.1:8000).

## Points, quizzes, saved jobs and profile rules (23 Dec 2026)
- **Quiz attempts run on the server's clock.** `QuizAttempt::secondsLeft()` / `isExpired()` (30 s grace); late answers get 422. MCQ answers can be changed until submit; code is graded once. The save response must never say whether an answer is right.
- **Retake points:** each attempt stores only the points it ADDED (`rank_points_awarded`), so earlier points are the **sum**, never the max. `completeAttempt()` locks the row: a second submit does nothing.
- **Challenges** can only be started between their dates (`Quiz::closedReason()`).
- **Forum points:** `replies.points_awarded` records what a reply earned; none on your own topic or past `limits.daily_rewarded_replies`; own answers cannot be accepted.
- **Take points away only with `User::deductRankPoints()`.** The column is unsigned, so `GREATEST(score - n, 0)` throws when the score is below n.
- **Interview reviews:** `limits.daily_reviews` and `limits.review_cooldown_days` per company.
- **Admin-set limits:** read `daily_rewarded_replies`, `daily_reviews` and `review_cooldown_days` through `Setting::limit()`, never `config()`. The super admin edits them at `/admin/settings` (`system.settings`); config holds the defaults (3, 1, 90).
- **Quiz page:** `POST /quiz/{quiz}/start` redirects to `GET /quiz/attempt/{attempt}`, which is safe to refresh and returns `savedAnswers`.
- **No "verified human" or AI wording** on a page unless it is shown only when `aiEnabled` is on.
- **Candidate profile** `/candidate/profile`, **saved jobs** `/saved-jobs` (`saved_jobs`, in export and erasure).
- **fetch() calls** use `csrfHeaders()` from `resources/js/lib/csrf.js`; there is no csrf meta tag on the page.
- Rank as "top X%" comes from `CredentialService::topPercent()` only.
- Trending tags are cached for 10 minutes.

## Résumés, cover letters and page tests (module 2, 23 Dec 2026)
- **Saved documents:** `candidate_documents` (`CandidateDocument`, `CandidateDocumentService`), up to 3 résumés and 3 cover letters per candidate, managed on `/candidate/profile`, chosen on the job page (`resume_id`; a one-off upload wins).
- **Résumé files live on the private `local` disk**, never `public`. Downloads: `/candidate/documents/{id}` (owner) and `/company/applications/{id}/resume` (company that owns the job). Applying makes a **copy**, so deleting a saved résumé never empties a sent application. The company's applicant list gets `has_resume`, never a path. Résumés are not part of the public profile unlock.
- **Consent boxes on the apply form start empty.**
- **Quiz totals shown to people** come from `QuizService::visibleTotals()` (coding questions do not count while nothing can grade them).
- **Job pay** is formatted only by `resources/js/lib/salary.js`.
- **Home page** figures and top five come from `HomeController`; no invented numbers.
- **Notifications:** pass `actorId` (who it is about) whenever the text names a person. Account erasure deletes the person's own notifications and every row with their `actor_id`.
- **Employers see an applicant's location only if it was ticked** (`shared_contact`), never in the `candidate` array.
- **Reveal on later content:** `reveal.js` watches for `[data-reveal]` elements added without a page visit (tabs, filters), so no page needs its own scan.
- **Quiz attempts keep `total_marks`**, the total they were graded against.
- **A refused application** returns an `apply` error as well as the message, so the form keeps what was typed.
- **`npm run test:pages`** renders real pages with sample props and checks the text; add a case when a page's wording or form defaults matter.

## Privacy on public pages, and phone layout (module 3, 23 Dec 2026)
- **Never send a whole `User` row to a page.** `withCount()` before `select()` adds `users.*`; put `select([...])` first. `PublicPagesPrivacyTest` opens every public route and fails on private fields; add a sample address there for each new public page.
- **`/company/{id}` is for the company role only and `/candidate/{id}` for the candidate role only** (404 for anyone else's id); the same goes for the admin switches behind them. Leaderboard search by name skips anonymous candidates the viewer may not see.
- **`users.show_location`** (default off): a location is shown to others only when it is on, or to people `AnonymityService::canReveal` allows; anonymous mode always hides it. A hidden location is left out of the text, never replaced by "India" or "N/A".
- **Rank shown anywhere** = `CredentialService::globalRank()`, or `ranksForScores()` for a list (one query): active candidates only, equal scores share a rank. Never worked out from points or from the row number.
- **Anonymous names:** any list that loads a `user`/`candidate` for others to see selects `anonymous` too and passes them to `AnonymityService::maskUsers()`; a notice that names a candidate uses `nameFor($candidate, $reader)`. Stored notices are masked again when read (`NotificationService::maskNames`), so a new notice wording that names a candidate must be added to its pattern. Masked interview reviews also drop `user_id` and say "Anonymous candidate", because an employer knows its applicants' ids; the page gets `is_owner` instead.
- **Phone menu:** at 768 px and below `.nav-links` is a panel opened by `.nav-menu-btn` in `MainLayout`.
- **Page grids:** use `grid-2`, `grid-4` or `layout-sidebar-right`, and `minmax(0, 1fr)` instead of plain `1fr` in layouts. `npm run test:pages` fails on a fixed inline grid.

## Honest jobs (module 4, 23 Dec 2026)
- **Salary:** both amounts are required (above 0) while a job is active; an older job without them can still be paused or closed (`JobController::salaryRules`).
- **Reply time:** `JobService::replyDays()` = middle value over answered applicants plus those waiting past `sla.response_days`; null (shown as "No reply history yet") until three were answered. Wording lives in `resources/js/lib/replyTime.js`; the "Fast Responder" badge needs 3 days or less.
- **Silent jobs:** `jobs:close-silent` (daily 00:05) sends a notice after `sla.response_days` with a closing date (`job_applications.job_closes_at`) and closes the job on that date (`jobs_listing.closed_for_silence_at`). The date never moves once given. The days come from `Setting::limit('silent_job_days')` (default 21, 15 to 90, `/admin/settings`). A notice for a job that is not open carries no date; it gets one after the job opens.
- **Opening again** (company or admin) is refused by `JobListing::mustAnswerFirst()` while applicants wait; the days it was closed are added to `expires_at` by the model, so change a job's status through the model, not a query.
- **Who is waiting:** use the scopes `JobApplication::awaitingReply()` and `overdue()`; closed accounts do not count.
- **Deleting a job** is refused while someone waits. Deleted jobs still count in the trust score, response rate and reply time.
- **A closed job's page** opens only for people who applied.
- **`User` counters, scores and dates** (`monthly_*`, `limits_reset_at`, `total_rank_score`…) are not fillable: `update()` skips them without an error. Use `forceFill([...])->save()` or `increment()`.

## Own applications and reopening jobs (module 5, 24 Dec 2026)
- **`/my-applications`** (`MyApplicationController`, `Candidate/Applications.jsx`): a candidate's applications with status and the company's rejection reason (sent only while the status is `rejected`; `company_notes` never). Status notices link there. The reason is in the data export and is erased with the account.
- **Opening a job after its end date** starts a new listing period: `JobListing::needsNewPeriod()` plus the model's `updating` hook set new `expires_at` and `published_at`. For a company this counts as a job post of the month (`JobController::update`); for an admin it does not.
- **An expired job can be edited and stay expired;** `expired` is accepted only for a job that already is.
- **`toast()` returns nothing** on purpose: Inertia waits for what `onSuccess` returns and keeps the form locked meanwhile.

## Jobs: open jobs, hires, withdrawing (area 1, 25 Dec 2026)
- **Is a job open?** Only `JobListing::active()` (query) and `isOpen()` (one loaded job): status active, before its end date, company not blocked or closed. Never check `status = 'active'` alone on a page for candidates. The job page gets `isOpen`.
- **Closing a company account closes its active and paused jobs.** A blocked company's jobs come back when it is unblocked.
- **Post and edit share everything:** `Components/JobFields.jsx` on the page, `JobController::jobRules()` on the server. Experience levels and currencies are in `JobListing` constants and `lib/jobOptions.js`: change both. When a job is not being opened, a value it already holds is never refused.
- **Moving or hiring an applicant** goes through `JobController::changeIfOpen()`: it locks and re-reads the application, and refuses for a closed account, a withdrawn or a hired person. The candidate answers a hire once.
- **Withdraw** (`POST /my-applications/{application}/withdraw`): deletes the résumé copy, letter and shared fields, cannot be undone, and does not count as an answer by the company.
- **One notice for many people:** `NotificationService::notifyMany()` (one insert per 500, no instant push).
- **Amounts of money in text:** `formatAmount()` in `lib/salary.js`.
- **Two test runs at once** need their own database and `TEST_TOKEN=b`, or they share the fake file storage.

## Forum: moderation, points and pictures (area 2, 26 Dec 2026)
- **Every change to an answer goes through `ForumService::locked()`** (question, then answer, then people): it reads the answer again, does nothing on one that is gone or hidden, and recounts `topics.replies_count` from the visible answers. That stored number is the only one shown.
- **Points follow the answer:** `earned()` = posting + likes by others + accepted. Hide, delete and restore take back or return exactly that.
- **Reports** (`forum_reports`, one per person and post) hide nothing by themselves. Admins hide, restore, keep or delete at `/admin/moderation` and `/admin/topics`; reasons are shown without who gave them. Hide can be undone, delete cannot. Deleting needs the permission `topics.delete` for a question and `replies.delete` for an answer (super admin). "Keep" only clears the reports; it never shows a hidden post.
- **A hidden question** (`status` = `moderated`) goes back to open or closed (`was_closed`). Only `restore` shows it again. Use `Topic::listed()` and `Reply::visible()` wherever other people see forum content or counts.
- **A question others have answered cannot be deleted by its asker,** but can be edited; its address stays. `edited_at` is what "(edited)" means, never `updated_at`.
- **"Hot"** = answers from three other people in seven days, cached for 10 minutes.
- **The list is sorted by `last_reply_at`,** which starts as the time of asking (`Topic::booted()`), so it is never empty.
- **Pictures and company logos** go through `ForumImageService::store()` (needs PHP `gd` and `exif`): drawn again without hidden data, at most 1,600 px; refused above 40 megapixels (JPG) or 25 (others), because of memory. Forum pictures: 20 a day per person. Posts keep only pictures from `/storage/forum-images/`. `forum:clean-images` (daily 03:00, `--dry-run`) removes the ones no post has used for two days.
- **Web addresses** of questions and categories come from `ForumService::freeSlug()`.
- **Measuring forum speed:** commit the test rows first (in `devrank_qa`). Inside an open transaction MySQL cannot answer from an index alone, and the times come out many times too high.

## Page speed (24 Dec 2026)
- **The live server is about 280 ms away per request** (HTTP/1.1, about 550 ms more for a new connection). Every extra round trip is felt, so avoid redirects and requests that wait for each other.
- **`app.blade.php` names the page's own script**, so it loads together with the app. `Vite::createAssetPathsUsing` keeps asset paths root-relative; another spelling is downloaded twice.
- **`lib/warmPages.js`** fetches the code of the pages this role can open in the background, again after the role changes.
- **`lib/openAhead.js`** asks for `/robots.txt` when the person moves, scrolls or types after a pause, because the server closes a connection after about 5 idle seconds. A `preconnect` link was tried and did not work reliably.
- **Do not use Inertia's `prefetch`** on links: tried and removed. It reloads forms on phones, can overwrite session messages, and can show a signed-in page after logout.
- **Built files are cached for good** by the rule in `public/.htaccess`.
- **Open a notice with `openNotice()`** (`lib/notices.js`): it does not wait for "read" to be saved.
- **Links inside the site use `<Link>`**, never `<a href="/...">` (downloads excepted; `npm run test:pages` checks it).

## Changing packages (module 6, 25 Dec 2026)
- **`vendor/` is swapped as a whole on the server, never unpacked over the old one**, and `rm -f bootstrap/cache/*.php` comes before any `php artisan` command: those files name the installed packages, and a removed one stops the site and artisan (seen in the rehearsal). Then `package:discover`, `config:cache`, `route:cache`, `view:cache`.
- The archive carries `vendor/vendor.sha256`; `verify.sh` checks every package file against it.
- **npm drops `@floating-ui/dom` from `package-lock.json`** on `npm uninstall`, `install` and `audit fix`, though the text editor's menus need it. After such a command run `npm ls --all`; if it says "missing", put that entry back from git and run `npm ci`.

## Full database on the shared host (25 Dec 2026)
- The live MySQL server is shared and often full (error 1040, limit 150 for all sites together). `App\Database\PatientMySqlConnector` waits 0.1, 0.3 and 0.6 s and tries again, once per page. Only error 1040; every other connection problem is reported at once.
- `tests/Support/busy-mysql.php <port> <refusals> [every]` stands in front of the local MySQL and refuses connections, for testing (`DB_PORT=<port>`).

## After every module (Samar, 23 Dec 2026)
Before a module is called done: remove proven dead code, check queries on a copy with thousands of rows (`EXPLAIN`, query count flat as rows grow), then run the whole test suite again. Unused files and packages are listed for Samar's pick first.

## Testing approach (no Chrome extension yet)
- **Routes:** curl audit — log in per role (CSRF via `XSRF-TOKEN` cookie → `X-XSRF-TOKEN` header), GET every page, expect 200.
- **Write flows:** call the service/controller logic directly in `php artisan tinker` inside a `DB::beginTransaction()` … `DB::rollBack()` so nothing persists. This is how the real bugs were caught.
- ⚠️ **When filtering tinker/artisan output in bash, do NOT `grep -v warning`** — MySQL data-truncation errors start with "Warning:" and get hidden. Filter only the harmless `Module "openssl" is already loaded` line.
- Deeper UI click-through: the in-app **Browser pane** works (login-per-role, click, screenshot, console/JS checks) — used this pass to verify the motion layer, applicant view, and category CRUD end-to-end. Curl route-audit trick: `GET /account` to seed the `XSRF-TOKEN` cookie, url-decode it (`sed 's/%3D/=/g;s/%2F/\//g;s/%2B/+/g'`) into an `X-XSRF-TOKEN` header on the login POST, then reuse the cookie jar.

## Git
- Work on `main` (solo repo; owner pushes directly). Remote: `github.com/samar3088/devrank`.
- **Push fix:** this repo has `http.sslBackend=schannel` set locally to get past an SSL "unable to get local issuer certificate" error behind a TLS-intercepting proxy. If pushes fail with that error again, re-apply: `git config http.sslBackend schannel`.
- End commit messages with:
  `Co-Authored-By: Claude Opus 4.8 <noreply@anthropic.com>`

See **handoff.md** for current session state and what's pending.

## graphify

This project has a knowledge graph at graphify-out/ with god nodes, community structure, and cross-file relationships.

Rules:
- When graphify-out/graph.json exists, use the graph before your first grep, search or source-file read for a codebase question, and put this rule in every subagent prompt that explores code. For a precise structural lookup, run a terse `file:line` command — `graphify def NAME`, `graphify callers NAME` / `graphify callees NAME` (add `--depth 3` for callers of callers), `graphify chain FROM TO`, `graphify importers FILE`, `graphify tests NAME`, or `graphify outline FILE`; `callers` already cross-checks with rg, so do not grep again to confirm. Use `graphify query "<question>"` for a broad question about how a feature spans files. Read raw files only for the lines these commands point to. Use `graphify path "<A>" "<B>"` for relationships and `graphify explain "<concept>"` for focused concepts. When the answer is under a Markdown heading, `graphify section "<heading>"` prints that section's text, so the .md need not be opened. These return a scoped subgraph, usually much smaller than GRAPH_REPORT.md or raw grep output.
- If graphify-out/wiki/index.md exists, use it for broad navigation instead of raw source browsing.
- Read graphify-out/GRAPH_REPORT.md only for broad architecture review or when query/path/explain do not surface enough context.
- After modifying code, run `graphify update .` to keep the graph current (AST-only, no API cost).
- A committed graphify-out/graph.json is rewritten whole on every build, so a large diff to it in a pull request is expected. Do not flag it as churn or suggest skipping the graph rebuild or its hooks.

## Add-ons: Superpowers, Ponytail, Graphify, RTK (Samar, 22 Dec 2026)

Installed for this project only. **These rules override the add-ons' own skills and modes.**

**Suggest first, Samar picks.** Whatever an add-on or a check finds, list it and stop. Change nothing until Samar picks the items to resolve. This covers:
- **Bugs:** what, where (file:line or URL), how it was proved, severity.
- **Security:** checked against `C:\Users\samsr\.claude\Security-Checks.md`.
- **DPDP** (India, 2023): checked against `C:\Users\samsr\.claude\DPDP-Checks.md`. Every personal field must reach both export and erasure in `AccountService`.
- **Functionality and code improvements,** including Ponytail's shorter code. Each suggestion says what it removes and how behaviour is proved unchanged (the tests that cover it, or one to add). Never cut validation, access checks, privacy rules, rate limits, audit logs or loaders to save lines.

Fix only what Samar picks. Every fix gets a test proved to fail with the fix undone (`Testing-Instructions.md` rule 3, step 18).

**Always read the global rule files** in `C:\Users\samsr\.claude\`, never a copy inside this project.

**Limits on the add-ons:**
- No git worktrees and no branches: work in place on `main`.
- No subagents unless Samar asks.
- Add-ons never commit, and that includes `.gitignore` changes. Commits happen on Samar's yes; ask which account before a push.
- Ponytail writes no `shortcut:` comments into the code; it lists the shortcut in its suggestion instead. Its task board and webhook stay off, and `/ponytail-task-to-pr` is used only if Samar asks for it by name.
- Graphify runs locally only (no hosted service, no API keys), not `--strict`.
- RTK shortens command output. Use `rtk bypass <cmd>` when the full output matters, such as a failing test's whole trace. Telemetry stays off.

**Development files stay git-ignored:** the add-on skills and settings, Graphify's files, `.rtk/`, `_deploy/` and `docs/plans/`.

**How work is finished:** local first, production only after Samar confirms the local results, under `Testing-Instructions.md` rule 6.3. `_deploy/` at the project root holds only the files to upload, checked file by file, with `UPDATE-STEPS-<date>.md` and the server commands. Empty it as soon as Samar confirms the upload. This replaces the older `devrank-deploy\sync.ps1` steps above (that folder was not on the PC on 23 Dec 2026). The full order is section 4 of `docs/plans/code-check-testing-features-plan.md`.
