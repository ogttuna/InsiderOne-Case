# Smart Campaign Composer: guide for Claude Code

## What this is

InsiderOne take-home case. A marketer writes a campaign brief in natural language. Claude turns it into an
audience segment rule and SMS/email drafts. The backend validates them, a human previews, edits and approves,
messages go through a queue to a mock provider, and a dashboard tracks delivery live. Claude proposes; the human
decides. Recipients are seeded fake users, and nothing reaches real people.

## Repository documents

- `README.md`: setup, demo flow, architecture and known limitations.
- `docs/REQUIREMENTS.md`: the brief as numbered requirements (`R-xx`), bonuses (`B-x`), ambiguities (`U-xx`),
  decisions made (`T-xx`) and proposals with their current status (`Ö-xx`). The brief itself is the source of truth;
  never add new obligations to it.
- `docs/PLAN.md`: implementation history, scope, commands run and completion evidence, including checks not run.
- `docs/ACCEPTANCE.md`: expected behaviour per scenario, plus the 6-person reference dataset.
- `DECISIONS.md`: decisions that have actually been made, with reasons.
- `ai-sessions/README.md`: session-record index, provenance and sensitive-data cleanup instructions.

Hard limits (details in REQUIREMENTS):

- SMS ≤ 160 chars; email subject ≤ 80 chars.
- No message on a channel without consent.
- LLM output is JSON, validated by the backend and never run as SQL.
- Tests run with a mock LLM and no API key.
- ≤ 100 msgs/sec per channel. This is a ceiling, not a target.
- The same message never reaches the same person twice. Queue jobs *may* run more than once; that is acceptable.
  What must never happen is a second send of the same message.

## Architecture

- **One Laravel 13 app.** It serves the JSON API under `/api` and the Vue 3 + TypeScript SPA shell from the same
  origin, through the catch-all route in `routes/web.php`. CORS is disabled.
- **Web and worker share the code.** The `app` (HTTP) and `queue` (worker) services run the same code and the same
  image as separate processes.
- **Separate HTTP mock provider.** The mock provider is a separate service outside the Laravel app. The app talks to
  it only over HTTP, as it would to a real SMS/email provider. The Node service in `docker/mock-provider` stores
  accepted messages in SQLite on its own persistent volume (DECISIONS.md §17); Laravel never reads that database
  directly.
- **Dependencies have specific roles.** Vue Router provides campaign URLs, Playwright covers the end-to-end flow,
  and `postgres` (postgres.js) supports scenarios that change recipients in the isolated e2e database. The app uses
  native `fetch` and PHPUnit; there is no Pinia, axios, Pest, Redis, API versioning or websocket layer.
- **Separated responsibilities, no unnecessary layers.** HTTP input and validation, business rules, queue jobs and
  access to external services (Claude, provider) live in separate places. Controllers stay thin. Don't add
  repositories, interfaces or other layers "for later"; add an abstraction only for a concrete need. The mock LLM
  needed none: it is a fake Claude service behind the official SDK (DECISIONS §15). Its bounded parser in
  `docker/fake-anthropic/brief.mjs` reads city, time window, cart/purchase and explicit offer phrases; unmatched
  text returns `needs_changes`, never a partially applied rule. Tests live beside it and run with `make test`.

## Conventions

Code, identifiers, comments and commit messages are in English. README.md, DECISIONS.md, `docs/` and
`ai-sessions/README.md` are in Turkish.

**Backend**

- Explicit JSON endpoints for campaign create, edit, approve and report. Validate with Laravel's standard tools
  (FormRequest, validation rules). `GET /api/campaigns` is paged (20, `ListCampaignsRequest`); its `meta` counts
  every campaign, never only the page, and `api()` passes `meta` on.
- Call `env()` only in `config/`; everywhere else use `config()`. Take the model from
  `config('services.anthropic.model')`.
- Treat LLM output as untrusted input: it must be structured JSON, validated server-side, and never put into SQL
  as text.
- Campaign recipients live in `recipients` (consents as columns, `locale` defaults to `tr`) with their shopping
  history in `recipient_events`; `users` is not for recipients.
- Audience rules go through `App\Audience\SegmentRule::fromArray()` only, for HTTP input and LLM output alike. All
  conditions must hold; anything invalid or unsupported (including unknown keys) rejects the whole rule, and an empty
  rule is rejected. Conditions are EXISTS sub-queries with bound parameters over the window
  `[reference − N days, reference)`. Stored rules use `fromStoredArray`: the same structural checks without
  requiring that a recipient still lives in the saved city. Format: DECISIONS.md §13.
- A channel is reachable only with consent and a non-blank address; use `AudienceCounter::SMS_REACHABLE` /
  `EMAIL_REACHABLE`, never redefine it.
- An unsupported request never makes us change the conditions and carry on: return a clear error that names what
  is unsupported, so the user can edit the brief. No clarifying question-and-answer flow (DECISIONS §14).
- Audience time windows ("last 30 days") are evaluated against `App\Support\DemoReferenceDate`, never `now()`.
  Queue, retries, rate limits and timestamps use the real clock.
- `DatabaseSeeder` runs on every `docker compose up` (the `app` service command also runs migrations), so seeders
  must be insert-only: never change an existing row. One-off `docker compose run app …` commands do neither.
- Atomic enqueue is verified (`QueueAtomicityTest`): a record and its job written on the default connection inside
  one transaction commit or roll back together. Keep `DB_QUEUE_CONNECTION` unset and `after_commit` false.
- The regular test suites use isolated PostgreSQL and local HTTP fixtures or fake transports, never the development
  database or the paid Claude API. `phpunit.xml` forces an empty `ANTHROPIC_API_KEY` and
  the test database/role, and `tests/TestCase.php` refuses to run unless Laravel is actually connected to exactly
  that database and role (a `_test` database, a non-superuser role), so a stale config cache stops it too. Tests that commit
  real transactions use `DatabaseTruncation` and clean up after themselves. Races are tested for real with
  `Tests\Support\Race` (forked processes with their own sessions, released together). Scripts that run outside PHPUnit
  (`tests/Experiments/`) must apply the same guard themselves before their first write: pass every DB setting
  explicitly, ignore cached config (`APP_CONFIG_CACHE`), and verify the actual database and role (see
  `worker-crash.sh`). The isolated e2e stack's database server is marked with `cluster_name=campaign-composer-e2e`;
  its services start only after `docker/e2e/assert-isolated-database.php` confirms that server, database and role,
  and anything else that writes there (`tests/e2e/isolated-database.ts`, `delivery-load.sh`) checks the same first
  (DECISIONS §7; tried by `tests/Experiments/wrong-database.sh`).

- Streams to the browser are NDJSON, one event per line. `POST /api/generations` sends `audience`, `delta` (with
  `field`, `language` and, for A/B, `variant`), optional `repairing` events (stage/attempt/limit), then exactly one
  terminal event: `done` or `error` (with `code`). A correction clears all previous variant/language texts;
  terminal events include `repairs`.
  Only `done` is success, and it is sent
  only after the SDK delivered `message_stop` with `end_turn` and the backend's checks passed; the draft is then
  saved as revision 1 of a new campaign, whose id `done` carries. A failed generation saves nothing. Flush each line with
  `ob_flush()` (when a buffer is active) and `flush()`. A blank line carries no event and every reader skips it: it
  is written while the model works without text, so a closed browser is noticed (DECISIONS §20). Error codes:
  `needs_changes` (with `unsupported` and `unclear` lists), `invalid_output`, `incomplete`, `unavailable`,
  `configuration`, `account`, `rate_limited` (with `retry_after`), `refused`.
- Generation starts with two model calls (DECISIONS §15, §20): the audience rule (not streamed) is validated and counted
  first; the content call is made only for a usable rule (no unsupported or unclear part). Both ask for JSON through
  a schema, and the output is still parsed strictly (`ModelJson`, `SegmentAnswer`, `Draft`). Completed invalid
  answers share at most two corrections across both stages (`ModelCorrection`): the last answer and bounded
  validation feedback are data, not instructions. Unsupported/unclear briefs, refusal and incomplete streams are
  not corrected. Only the final valid draft is saved. Correction calls carry `repair` in usage logs and are
  reserved by the live-evaluation budget before any paid call. `App\Generation\Claude`
  is the only class that talks to the model: SDK retries are off, each call runs at most twice, only before its
  answer started and only if the wait Claude asks for fits in the call's budget. Two time limits: 60 s per call to
  connect and start answering, retries included (each attempt gets what is left, `ClaudeHttp`); once the drafts'
  answer started, 180 s to finish (`AnswerTimeLimit`: Guzzle's `timeout` ends at a streamed answer's headers) with
  pauses of at most 30 s. Every call writes one `claude.call` log line (tokens, `usage`, attempts, timings; never the
  key); tokens Claude never reported are unknown (`usage: incomplete`), never zero.
- Characters are counted with `App\Support\TextLength` (NFC + graphemes) and on screen with `lib/textLength.ts`;
  both are tested against `tests/Fixtures/text-length.json`. Limits are checked after each reachable recipient's
  values are filled in (`DraftChecker`); variables are only `{{first_name}}`, `{{last_name}}`, `{{city}}`
  (`MessageTemplate`), and a blank value is reported, never replaced by a fallback. Blank, for texts and values
  alike, is `TextLength::isBlank` (`Str::trim`, as requests are trimmed): never PHP's `trim()`, which misses Unicode
  spaces.
- SMS encoding and segment counts are informational (`App\Support\SmsSegments`, `lib/smsSegments.ts`, shared
  fixture `tests/Fixtures/sms-segments.json`; DECISIONS.md §15). Measure the exact personalized payload; do not
  normalize recipient values or split a message into extra provider calls/jobs. The 160-grapheme acceptance limit
  stays separate. UI labels distinguish the template estimate, personalized preview and per-language audience
  summary.
- Campaigns change only through `App\Campaigns\CampaignReview` (DECISIONS §16): every edit names its
  `base_revision` and becomes a new, immutable revision; an approval names the revision and the reviewed
  `audience_version`, and passes only for the latest revision of a draft, when the audience is still exactly that
  version, the texts pass `DraftChecker` and someone is reachable. Both lock the campaign row first
  (`lockForUpdate`). Rule and all texts are stored together in `campaign_revisions`; `campaigns.rule` mirrors the
  latest revision for compatibility. Only draft rules are editable. Refusals are `CampaignRejected`
  (409 / 422) and carry the current campaign. Model drafts, edits, previews and approvals all use the same
  `DraftChecker`, checked against an `AudienceState`.
- An audience version (`App\Audience\AudienceState`) hashes every member's id, channel reachability, used address,
  first/last name, city and language (only when not the default `tr`, so older versions keep their hash): counts are
  never enough. `CampaignAudiences` records saved-rule states in `campaign_audiences`, but not unsaved candidate
  previews. The approved one is `campaigns.approved_audience_id`, and sending must use it (Ö-09). A field
  that starts to affect messages must join the hash. The screen never marks a changed audience as reviewed by
  itself.
- Sending (DECISIONS.md §17–§19): `DeliveryScheduler` writes one `messages` row per person and channel, with the
  approved text filled in, and queues its `SendMessage` job on the `database` connection, inside the approval
  transaction; nothing else creates messages. A message changes only through `MessageSender`, with conditional
  updates, so a final status (`sent`, `failed`, `skipped`, `unknown`) never changes. An attempt is claimed by its
  number: one call at a time per message. `attempts` keeps increasing for ownership; `rate_limited_attempts`
  counts durably recorded direct send 429s. Only their difference spends `max_attempts` and advances error backoff.
  A lookup's 429 does not refund its preceding unanswered send. The last counted attempt, if interrupted, is
  looked up, never repeated. After any wait, `MessageSender::claim` locks the message then recipient with
  `FOR UPDATE NOWAIT` in a short transaction. The claim UPDATE includes current consent, non-blank address and
  equality with the approved address. Lock contention defers one second without counting an attempt; only
  SQLSTATE `55P03` is handled as contention. The transaction ends before HTTP. Result writes do not require
  consent again: a later revocation must not hide provider acceptance. Every provider call
  (status lookups too) takes a slot from `ChannelRateLimiter` (1–100 per second; any other `DELIVERY_RATE_LIMIT`
  stops the app and workers at boot) and carries the message's idempotency key. The safety margin
  (`DELIVERY_RATE_LIMIT_MARGIN_MS`, default 50 ms) must be non-negative; it is checked at boot and before taking
  a slot, so an invalid negative margin cannot shorten the interval. A
  Retry-After is never shortened, also from a lookup, and pauses the whole channel (`paused_until_us`): a worker
  that slept until its slot rechecks it and does not call. A 2xx without the provider's message id is not an
  acceptance. `SendMessage` never gives up (`$tries = 0`): it leaves the queue only once its message is final, so a
  result the database could not record is retried until it can be; the 60-minute delivery deadline is checked by
  `MessageSender`. A message whose outcome is unknown is never shown as `failed`.
  Message columns that hold texts or names are `text`: a subject of 80 characters can be far more than 255 code
  points. `ProviderClient` is the only class that talks to the provider. Campaigns approved
  before Stage 8 have no messages and are never sent.
- Scheduled sending (DECISIONS.md §24): an approval may carry `scheduled_for`, an absolute ISO 8601 time with an
  offset, 1 minute to 30 days ahead (`ApproveCampaignRequest`); it is stored in UTC. Everything is still written at
  approval; each message's `not_before` is when delivery starts (approval or scheduled time) and its jobs are delayed
  until then. `MessageSender` never calls before `not_before`, and the deadline, the overdue check (`DeliveryWatch`)
  and the report's `deadline_at` count from it. A schedule is cancelled only through `CampaignReview::cancelSchedule`
  (campaign row locked; before the time; all messages still untried, else 409 `sending_started` and nothing
  changes), which ends them as `skipped` (`schedule_cancelled`) through `MessageSender::cancelUnstarted`. Delivery
  states add `scheduled` and `cancelled`.
- A/B variants (DECISIONS.md §25): `campaigns.ab_test` is fixed at generation (`ab_test` in the request; one content
  call writes `{a, b}`, deltas carry `variant`, `done` adds `draft_b` / `checks_b`). A revision's own texts are A, B
  is in its `b_*` columns (all set or all null); edits send both (`b`, else 422) and both pass `DraftChecker` against
  the whole reachable audience before saving or approval. `App\Delivery\VariantSplit` is the only place that assigns
  variants: reachable people grouped by channels, then language, ordered by `sha256("campaign:recipient")`, dealt
  alternately (people within 1). `DeliveryScheduler` writes the variant on each message at approval; it never changes, so
  retries and restarts send the same text, and a person's channels share one variant. After approval, the split and a
  previewed person's variant come from the messages. Results per variant are delivery results only (no winner).
- Languages (DECISIONS.md §26): `App\Enums\Language` (`tr`, `en`). A person's language is the primary subtag of
  `recipients.locale` (`Language::forLocale`); blank or unsupported is `tr`. A content (`App\Generation\Content`) is
  both languages: Turkish at the top, English under `en`, in the model's answer, revisions (`en_*`, `b_en_*`), edits
  and previews alike (`en` missing → 422). `DraftChecker` checks each language against the people who get it
  (`AudienceState::membersIn`) and returns a `ContentCheck` (English problems as `en.sms.text`). `DeliveryScheduler`
  writes each message in the person's language from the approved audience and stores it (`messages.language`); it
  never changes. Older revisions without English read as blank English texts and cannot be approved until written.
- Watching delivery (DECISIONS.md §21): `GET /api/metrics` and `GET /api/health` (readiness: database down → 503
  `unhealthy`; queue and delivery warnings → `degraded`, 200); liveness stays `/up`. Both read through
  `App\Monitoring\DeliveryWatch`, so they agree. The initial `DatabaseProbe` runs in a separate PHP process stopped
  after `readiness_timeout_seconds` (3 s), since a name lookup or connection inside the request cannot be cut short.
  Subsequent readiness queries each use `statement_timeout`. This is not a 3 s limit for the whole endpoint: a
  connection failure after the probe can still delay it. The metrics endpoint also has no overall server deadline
  (DECISIONS.md §21); client polling has its own time limits. `ProviderClient` writes every call to `provider_calls`
  (start time by the app's clock, in µs); a failed write is reported, never stops delivery. Jobs that throw are tracked by uuid in
  `queue_job_errors` (queue events, cleared by the next clean run). `ProviderReconciliation` compares only finished
  campaigns with the provider's list, takes a rate-limit slot, stores the result and never changes a local status.
  A 429 on the list pauses the channel for its Retry-After, like any 429. The list is used whole or not at all: a
  record without id or key, of another channel or campaign, or a key listed twice makes the comparison an error,
  never a difference or a clean match.
  Tests that commit (`DatabaseTruncation`) must truncate these tables too.
- An approved campaign is shown, previewed and checked with its stored approved audience (`CampaignAudiences::now`);
  audience changes are reported only for drafts.
- Only the app's own pages may change anything through the API: `App\Http\Middleware\SameOriginApi` checks the
  host, `Sec-Fetch-Site` / `Origin` and a JSON body (trusted origins: `config('app.trusted_origins')`). Ports are
  bound to `127.0.0.1`. There is no sign-in.
- `ANTHROPIC_MODE` picks the model (DECISIONS §20): `fake` (default) is the local fake Claude service
  (`docker/fake-anthropic`, part of the stack), `real` the Claude API with `ANTHROPIC_API_KEY`; both through the
  official SDK. A real failure is an error, never answered by the fake; a missing key fails at generation time, not
  at boot. The key stays in the backend (the page gets only mode and model). `phpunit.xml` and the isolated e2e stack
  force `fake`. `tests/Experiments/claude-real.sh` (with `CONFIRM_REAL_CLAUDE=1`) is the separate paid evaluation;
  using generation in a development app configured as `real` also makes billed calls.
  Tests fake the SDK's transport (`tests/Support/FakeClaude.php`, through `Claude::fromConfig($transport)`;
  `phpunit.xml` points the fake service at an unresolvable host). Tests fake the
  provider the same way (`Tests\Support\FakeProvider`, `PROVIDER_URL` unresolvable) and run delivery jobs with
  Laravel's real worker (`Tests\Support\RunsQueue`, with `queue:work`'s defaults: one try, a cache).

**Frontend**

- Write Vue 3 `<script setup lang="ts">` components and keep state in components and composables.
- Use native `fetch`; streams are read with `ReadableStream` (see `composables/useNdjsonStream.ts`). A body that
  ends without `done` is a failure, never a success. Only the latest run is listened to: a new run, or leaving the
  screen that started it, aborts the request and ignores whatever it still delivers.
- Screens have URLs (Vue Router, `resources/js/router.ts`); `/campaigns` lists them and a saved campaign lives at
  `/campaigns/{id}`.
- The campaign editor keeps the revision it started from and the audience version it reviewed apart from the latest
  ones the server reports (`lib/campaignEditor.ts`): unsaved rules and texts never silently move onto a revision saved
  elsewhere, and a changed audience is shown as a difference the user reviews. A conflict is compared with the saved
  texts of the variant and language on screen (`savedMessage`), never only A in Turkish. Approval is disabled while anything
  is unsaved, conflicting, unreviewed or in progress. An approval whose answer is unclear (no answer, 5xx, or a 2xx
  whose body is not whole JSON with `data`: `api()` reports `unreadable_answer`) re-reads the campaign. While the
  outcome is unknown, the screen shows neither success nor refusal (an `info` notice), even after its checks end.
  Only a campaign screen that is still open moves to the dashboard after an approval; a closed one also stops
  checking, and the approval itself is never cancelled.
- `RuleEditor` edits only the existing AND rule schema. Previews send `rule` and `base_revision` and use the
  candidate audience for counts, samples, languages and personalized checks. Invalid candidates never fall back
  to showing the saved audience. Only the latest preview response is shown.
- Approval opens `ConfirmDialog` first; no approval request is made until its explicit confirmation. The dialog
  freezes revision, audience version and scheduled time, names unique reachable people and channel counts, and
  never silently swaps in a newer server revision. Server validation remains authoritative. Scheduled cancellation
  and unsaved SPA navigation use the same dialog; tab closing/reloading retains the browser's `beforeunload`.
- Times a user picks or reads are on the browser's clock with the zone named (`lib/schedule.ts`); the server only
  gets absolute times.
- Frontend unit tests use Vitest (`resources/js/**/*.test.ts`).
- Answers that update what a screen shows go through `lib/responseOrder.ts`: a late answer never takes the screen
  back to an earlier state.
- The delivery dashboard (`/campaigns/{id}/delivery`) polls every 1.5 s while delivery is `scheduled` or `sending`
  and stops in every other state; `/system` polls metrics and health every 5 s, each on its own. A failed poll keeps the last known state, says
  so and retries with a doubling delay (`lib/polling.ts`). Every poll request has a time limit (`withTimeLimit`); one
  without an answer in time is a failure. Without a current health answer the banner is grey ("Güncel duruma
  ulaşılamadı") and the last state is shown only as text with its time, never as the current colour.
- Shared look (DECISIONS §22): one shell (`App.vue`: a left menu from `lg` up, a top bar below). Colours are theme
  tokens in `resources/css/app.css` (ink, paper, line, one accent, `variant-a` / `variant-b`); cards, buttons,
  fields, badges, tabs and stats are classes there. Icons are `components/AppIcon.vue` (inline SVG); messages are
  shown with `SmsPreview` / `EmailPreview`; loading, empty and error states use `components/StateMessage.vue`. Keep the `data-testid`s the e2e tests use. API errors reach the
  screen as Turkish messages (framework errors via `bootstrap/app.php`, rule validation via
  `SegmentRule::MESSAGES` and readable `ATTRIBUTES`). Rule error keys retain their paths for field mapping and model corrections.

## Claude Code project settings

`.claude/settings.json` denies Read/Edit for `.env`, `.env.backup` and `.env.production` at any depth in
this project; `.env.example` stays accessible. These are file-tool permissions, not an OS sandbox for arbitrary
shell commands. Personal `.claude/settings.local.json` is separate and ignored by Git.

The `PostToolUse` hook for `Edit|Write` runs `.claude/hooks/check-after-edit.mjs` (Node 24 on the host, Docker,
and the project's existing images/dependencies are required). PHP edits run Pint and PHPUnit; frontend/mock edits
run ESLint, Prettier and Vitest; shared build/config edits run both. Documentation and generated files are skipped.
Checks use read-only source, a masked `.env`, disposable PostgreSQL/storage and networks without internet access.
Before Node checks, the hook creates only missing empty `.vite-temp`, `.cache` and `.vite` mountpoints under
ignored `node_modules`; symlinks or files at these paths are rejected. Actual caches remain in tmpfs.
`node tests/Experiments/hook-clean.mjs` verifies a missing-cache first run and a second run on a disposable copy.
No development service or volume is started, stopped or reused. A failure, timeout or missing prerequisite reports
an unsuccessful check; exit 2 reports it to Claude but cannot undo the edit. Bash/external edits do not trigger
`Edit|Write`; the hook does not replace `make check`, `make e2e` or CI. Details and limitations: DECISIONS.md §27.

## Application commands (all run in Docker)

- `make up`, `down`, `destroy`, `restart`, `logs`, `shell` (`destroy` also deletes the stack's volumes).
- `make test`: PHPUnit against the PostgreSQL database `campaign_composer_test`, then Vitest.
- `node tests/Browser/generation-check.mjs`: headless Chrome check of the generation screen. It writes to the
  development database (campaigns). The user wants tests to leave development data alone: don't run it unless
  asked; `make e2e` covers generation on isolated data.
- `make e2e`: the Playwright tests (`tests/e2e/`: delivery, campaign review incl. two tabs, audience change and other
  origins, unclear approval answers, scheduling, A/B variants, more campaigns than a page) on an isolated stack (`compose.e2e.yaml`, project `campaign-composer-e2e`, own
  volumes, removed afterwards). `tests/Experiments/delivery-load.sh`: the load, failure and crash experiment on the
  same isolated stack, with two A/B campaigns, every recipient's language turned around and SMS consents withdrawn
  after approval; it checks that the approved language, variant and texts were kept. Each run keeps its records in
  `storage/experiments/` (not in git).
  `tests/Experiments/wrong-database.sh`: tries stale settings against a temporary database server; the e2e services
  and PHPUnit must stop before writing. `tests/Experiments/claude-real.sh`: the live Claude evaluation on the
  isolated stack (`CONFIRM_REAL_CLAUDE=1`; `TRIAL_MODE=fake` is a free rehearsal). Scenarios, fixture people, expected
  results and limits are written beforehand in `tests/Experiments/LiveEval/live-eval.json` and are not changed after a
  real run; `LiveEval.php` checks the fixture, reserves each run's worst-case cost ($1 budget: a run that does not fit
  is NOT RUN, nothing is repeated to pass) and judges the model and the backend separately. A run whose call log is
  missing, empty, broken or incomplete is never counted as free: it costs its whole reservation and no new run starts
  (`LiveEvalBudgetTest`). Generated texts are not language-checked by marker words: every TR/EN field needs a
  recorded review in `<run>-language.json`; until then the result is `REVIEW REQUIRED` (exit 6). The offline
  `tests/Experiments/LiveEval/review.php <records>` command verifies text hashes and complete reasons, writes a
  separate reviewed report, and never calls the model or database. An automated failure cannot be overridden.
  One run drives the browser
  (`tests/e2e/real-claude.spec.ts`): A/B generation, an English edit, approval, delivery to the mock provider. Never
  run it without the user's approval.
- `make lint`, `format`, `analyse`, `check`: Pint, ESLint, Prettier, Larastan (level 8) and vue-tsc.
- CI (`.github/workflows/ci.yml`, DECISIONS §23): `make check` and `make e2e` as two parallel jobs on every push and
  pull request, from a fresh clone and without secrets. Tests must not depend on local state: a fresh clone has no
  `.env` (the entrypoint copies `.env.example`), no `vendor/`, `node_modules/` or `public/build` (page tests call
  `withoutVite()`).
- `make vite`: Vite dev server with HMR (`up` serves a static build instead).
- One-off commands: `docker compose exec app php artisan …` and `docker compose run --rm --no-deps assets npm …`

## Gotchas

- The queue workers, the mock provider and the fake Claude service do not reload code, so run `make restart` after
  changing jobs, delivery code, `docker/mock-provider` or `docker/fake-anthropic`.
- The development stack's mock provider answers a few calls with 503, 429 or a slow answer by default (`compose.yaml`,
  DECISIONS §17); `compose.e2e.yaml` sets every rate to 0 and scripts pass their own. Never put `PROVIDER_*` rates in
  `.env`: compose reads it for the e2e stack too.
- `queue:work` defaults to `--tries=1`: a job whose worker died is failed, not retried (Stage 2 experiment). Set
  tries explicitly for jobs that must survive a crash (`SendMessage` sets `$tries = 0`), and keep `retry_after`
  (30 s) above the worker's `--timeout` (20 s) and the job's longest runtime.
- `queue.stop_grace_period` is 30 s: SIGTERM lets the active job finish before the worker exits. Recreate existing
  queue containers with `docker compose up -d --no-deps queue` after changing this setting; `restart` does not apply
  new container configuration. Keep the 20 s job timeout below `retry_after`; forced kills still need idempotent retry.
  In `APP_ENV=testing`, Laravel disables console signal handlers, so `artisan serve` can exit 137 on stop.
  Normal `local` mode exited 0 in an isolated full-stack check. HTTP/LLM stream draining is not guaranteed (§17).
- `artisan serve` runs with `--no-reload`, which PHP_CLI_SERVER_WORKERS requires. Restart after editing `.env`.
- `artisan serve` handles at most 5 requests at once (master + 4 workers, measured in Stage 3). Each open stream
  holds one of them.
- After frontend changes, rebuild with `docker compose run --rm --no-deps assets` (or use `make vite`).
