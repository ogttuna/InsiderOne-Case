# Smart Campaign Composer: guide for Claude Code

## What this is

InsiderOne take-home case. A marketer writes a campaign brief in natural language. Claude turns it into an
audience segment rule and SMS/email drafts. The backend validates them, a human previews, edits and approves,
messages go through a queue to a mock provider, and a dashboard tracks delivery live. Claude proposes; the human
decides. Recipients are seeded fake users, and nothing reaches real people.

## Source documents (read before starting a stage)

- `docs/REQUIREMENTS.md`: the brief as numbered requirements (`R-xx`), bonuses (`B-x`), ambiguities (`U-xx`),
  decisions made (`T-xx`) and open proposals (`Ö-xx`). The brief itself is the source of truth; never add new
  obligations to it.
- `docs/PLAN.md`: ordered stages with scope and completion evidence. Work happens in the current stage only.
- `docs/ACCEPTANCE.md`: expected behaviour per scenario, plus the 6-person reference dataset.
- `DECISIONS.md`: decisions that have actually been made, with reasons.

Hard limits (details in REQUIREMENTS):

- SMS ≤ 160 chars; email subject ≤ 80 chars.
- No message on a channel without consent.
- LLM output is JSON, validated by the backend and never run as SQL.
- Tests run with a mock LLM and no API key.
- ≤ 100 msgs/sec per channel. This is a ceiling, not a target.
- The same message never reaches the same person twice. Queue jobs *may* run more than once; that is acceptable.
  What must never happen is a second send of the same message.

## Working agreement

- The user writes in Turkish, so reply in Turkish. Code, identifiers, comments and commit messages are in English.
  README.md, DECISIONS.md, `docs/` and `ai-sessions/README.md` are in Turkish.
- We build step by step. Stay inside the current PLAN stage and don't start the next one unprompted.
- **Decide before building.** At the start of a stage, discuss its open proposals (`Ö-xx`) with the user. Record the
  outcome in DECISIONS.md and update the proposal's row in REQUIREMENTS. Never write an undecided proposal as if it
  were decided, in code or in docs. Technical details are settled in the stage that needs them, not earlier.
- **Evidence or it didn't happen.** Tick a PLAN evidence item or mark an ACCEPTANCE scenario ✅ only after actually
  running the test or command, and record what was run, the date and the result. Write down partial work and
  anything not run as such.
- Add a dependency only for a concrete need. Not yet added: Pinia, API versioning, axios (use `fetch`), Pest, Redis,
  websockets. Vue Router was added in Stage 7 for campaign URLs, Playwright in Stage 8 for the end-to-end flow, and
  `postgres` (postgres.js) for end-to-end scenarios that change recipients in the isolated database.
- **Writing DECISIONS.md.** Record only the reasons the user actually gave, or the brief's wording, and restate them
  more clearly without adding to them. If no reason was discussed, write "Konuşulmadı" and ask the user. Put your own
  inferences or suggestions under a separate "Claude'un notu" label. Never write as if alternatives were compared
  when they weren't. Mark untested choices "Seçildi, doğrulanacak".
- **Keep docs lean.** State each fact once, in its canonical document, and refer to it by ID elsewhere. Don't pad
  documents by repeating the same points.
- **End of every stage:** if code changed, run `make check` (a docs-only change needs no test run); update PLAN
  evidence, ACCEPTANCE statuses and the README status line; then **remind the user to run `/export`** and save the session in `ai-sessions/` after sanitizing it (see
  `ai-sessions/README.md`). The user has asked for this reminder because it is easy to forget, and the brief
  requires the exports of *all* sessions. Give the same reminder when a session is wrapping up mid-stage.

## Architecture (decided, see DECISIONS.md §1)

- **One Laravel 13 app.** It serves the JSON API under `/api` and the Vue 3 + TypeScript SPA shell from the same
  origin, through the catch-all route in `routes/web.php`. CORS is disabled.
- **Web and worker share the code.** The `app` (HTTP) and `queue` (worker) services run the same code and the same
  image as separate processes.
- **Separate HTTP mock provider.** The mock provider is a separate service outside the Laravel app. The app talks to
  it only over HTTP, as it would to a real SMS/email provider. Its implementation details are open (Ö-15).
- **Separated responsibilities, no unnecessary layers.** HTTP input and validation, business rules, queue jobs and
  access to external services (Claude, provider) live in separate places. Controllers stay thin. Don't add
  repositories, interfaces or other layers "for later"; add an abstraction only for a concrete need. The mock LLM
  needed none: it is a fake Claude service behind the official SDK (DECISIONS §15).

## Conventions (decided)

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
  `[reference − N days, reference)`. Format: DECISIONS.md §13.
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
- Tests never touch the network or the development database: `phpunit.xml` forces an empty `ANTHROPIC_API_KEY` and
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
  `field`), then exactly one terminal event: `done` or `error` (with `code`). Only `done` is success, and it is sent
  only after the SDK delivered `message_stop` with `end_turn` and the backend's checks passed; the draft is then
  saved as revision 1 of a new campaign, whose id `done` carries. A failed generation saves nothing. Flush each line with
  `ob_flush()` (when a buffer is active) and `flush()`. A blank line carries no event and every reader skips it: it
  is written while the model works without text, so a closed browser is noticed (DECISIONS §20). Error codes:
  `needs_changes` (with `unsupported` and `unclear` lists), `invalid_output`, `incomplete`, `unavailable`,
  `configuration`, `account`, `rate_limited` (with `retry_after`), `refused`.
- Generation is two model calls (DECISIONS §15, §20): the audience rule (not streamed) is validated and counted
  first; the content call is made only for a usable rule (no unsupported or unclear part). Both ask for JSON through
  a schema, and the output is still parsed strictly (`ModelJson`, `SegmentAnswer`, `Draft`). `App\Generation\Claude`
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
- Campaigns change only through `App\Campaigns\CampaignReview` (DECISIONS §16): every edit names its
  `base_revision` and becomes a new, immutable revision; an approval names the revision and the reviewed
  `audience_version`, and passes only for the latest revision of a draft, when the audience is still exactly that
  version, the texts pass `DraftChecker` and someone is reachable. Both lock the campaign row first
  (`lockForUpdate`). The audience rule never changes after the campaign is saved. Refusals are `CampaignRejected`
  (409 / 422) and carry the current campaign. Model drafts, edits, previews and approvals all use the same
  `DraftChecker`, checked against an `AudienceState`.
- An audience version (`App\Audience\AudienceState`) hashes every member's id, channel reachability, used address,
  first/last name, city and language (only when not the default `tr`, so older versions keep their hash): counts are
  never enough. Every state shown is recorded in `campaign_audiences`
  (`CampaignAudiences`); the approved one is `campaigns.approved_audience_id`, and sending must use it (Ö-09). A field
  that starts to affect messages must join the hash. The screen never marks a changed audience as reviewed by
  itself.
- Sending (DECISIONS.md §17–§19): `DeliveryScheduler` writes one `messages` row per person and channel, with the
  approved text filled in, and queues its `SendMessage` job on the `database` connection, inside the approval
  transaction; nothing else creates messages. A message changes only through `MessageSender`, with conditional
  updates, so a final status (`sent`, `failed`, `skipped`, `unknown`) never changes. An attempt is claimed by its
  number: one call at a time per message, at most `max_attempts` calls, and a last attempt that stopped is looked up,
  never repeated. Consent and address are rechecked right before every call, after any wait; every provider call
  (status lookups too) takes a slot from `ChannelRateLimiter` (1–100 per second; any other `DELIVERY_RATE_LIMIT`
  stops the app and workers at boot) and carries the message's idempotency key. A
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
  `App\Monitoring\DeliveryWatch`, so they agree. Readiness answers within `readiness_timeout_seconds` (3 s) however
  the database fails: `DatabaseProbe` asks it in a separate PHP process that is stopped at the limit (inside the
  request a name lookup or connect cannot be cut short), and the other checks run under `statement_timeout`. `ProviderClient` writes every call to `provider_calls` (start time by
  the app's clock, in µs); a failed write is reported, never stops delivery. Jobs that throw are tracked by uuid in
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
  force `fake`; only `tests/Experiments/claude-real.sh` (with `CONFIRM_REAL_CLAUDE=1`) makes real, billed calls.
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
  ones the server reports (`lib/campaignEditor.ts`): unsaved texts never silently move onto a revision saved
  elsewhere, and a changed audience is shown as a difference the user reviews. A conflict is compared with the saved
  texts of the variant and language on screen (`savedMessage`), never only A in Turkish. Approval is disabled while anything
  is unsaved, conflicting, unreviewed or in progress. An approval whose answer is unclear (no answer, 5xx, or a 2xx
  whose body is not whole JSON with `data`: `api()` reports `unreadable_answer`) re-reads the campaign. While the
  outcome is unknown, the screen shows neither success nor refusal (an `info` notice), even after its checks end.
  Only a campaign screen that is still open moves to the dashboard after an approval; a closed one also stops
  checking, and the approval itself is never cancelled.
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
  screen as Turkish messages (framework errors via `bootstrap/app.php`, rule validation via `SegmentRule::MESSAGES`).

**Pending, do not implement before deciding:** the open proposals in REQUIREMENTS under "Açık öneriler" that are not
marked decided.

## Commands (all run in Docker)

- `make up`, `down`, `destroy`, `restart`, `logs`, `shell`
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
  (`LiveEvalBudgetTest`). One run drives the browser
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
- `artisan serve` runs with `--no-reload`, which PHP_CLI_SERVER_WORKERS requires. Restart after editing `.env`.
- `artisan serve` handles at most 5 requests at once (master + 4 workers, measured in Stage 3). Each open stream
  holds one of them.
- After frontend changes, rebuild with `docker compose run --rm --no-deps assets` (or use `make vite`).
