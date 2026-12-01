# Smart Campaign Composer: guide for Claude Code

## What this is

InsiderOne take-home case. A marketer writes a campaign brief in natural language. Claude turns it into an
audience segment rule and SMS/email drafts. The backend validates them, a human previews, edits and approves,
messages go through a queue to a mock provider, and a dashboard tracks delivery live. Claude proposes; the human
decides. Recipients are seeded fake users, and nothing reaches real people.

## Working agreement

- The user writes in Turkish, so reply in Turkish. Code, identifiers, comments and commit messages are in
  English. README.md and DECISIONS.md are in Turkish.
- We build step by step. Stay inside the current step's scope and don't start the next feature unprompted.
- Add a dependency only for a concrete need. Not yet added: Pinia, API versioning, Vue Router (add it when screens
  need URLs), axios (use `fetch`), Pest, Redis, websockets.
- Record each significant decision and its reason in DECISIONS.md, in the same change.
- Run `make check` before calling a step done.

## Requirements from the case brief (scope source of truth)

- **Audience:** Claude derives a segment rule from the brief. The backend validates it and never runs it as raw
  SQL. The UI shows the recipient count. A user is never messaged on a channel they haven't consented to.
- **Content:** SMS ≤ 160 chars and email subject ≤ 80 chars. Supports personalization variables such as
  `{{first_name}}`. Generated content is streamed to the UI.
- **Delivery:** Asynchronous queue, at most 100 msgs/sec per channel. The same message never reaches the same person
  twice. We design the retry strategy.
- **Tracking:** Live delivery status, a metrics endpoint and a health-check endpoint.
- **AI:** Claude output is structured JSON and is validated in the backend. Tests run with a mock LLM and need no
  real API key.
- **Data:** A few thousand seeded fake users (name, email, phone, city, purchase history, channel consents…). The
  mock SMS/email provider simulates errors, latency and 429s.
- **Deliverables:** `docker compose up` (seed and mock provider included), `make test`, README.md (setup and
  architecture summary), DECISIONS.md, and `ai-sessions/` (sanitized session exports).
- **Optional bonus:** scheduled sends, A/B variants, content in the user's language, CI.
- **Grading:** LLM integration 25%, architecture and decisions 20%, backend reliability 20%, frontend 20%, tests and
  code quality 15%. A solid core flow beats breadth. List any unfinished parts in README.

## Stack

PHP 8.4, Laravel 13, PostgreSQL 18, the database queue, Vue 3 with TypeScript (Vite, Tailwind 4) and the official
Anthropic PHP SDK (`anthropic-ai/sdk`). Everything runs in Docker; there is no local PHP.

## Conventions

**Backend**

- The JSON API lives in `routes/api.php` under `/api`. The SPA is served by the catch-all route in
  `routes/web.php`: same origin, CORS disabled.
- Keep controllers thin: validate with FormRequests, shape output with API Resources and keep business logic in
  dedicated action/service classes.
- Prefer Laravel's built-ins (validation, jobs, rate limiting) over custom machinery. Call `env()` only in
  `config/`; everywhere else use `config()`.
- LLM output is untrusted input. It must be structured JSON, validated server-side and mapped onto a whitelisted
  query builder. Never interpolate it into SQL.
- Reach Claude only through an app-level interface so tests can bind a fake. Tests never touch the network;
  `phpunit.xml` forces an empty `ANTHROPIC_API_KEY`. Take the model from `config('services.anthropic.model')`.

**Frontend**

- Write Vue 3 `<script setup lang="ts">` components and keep state in components and composables.
- Use native `fetch`; streams are read with `ReadableStream`.
- The delivery dashboard polls every 1–2 s and stops once delivery reaches a terminal state.

## Commands (all run in Docker)

- `make up`, `down`, `destroy`, `restart`, `logs`, `shell`
- `make test`: PHPUnit against the PostgreSQL database `campaign_composer_test`.
- `make lint`, `format`, `analyse`, `check`: Pint, ESLint, Prettier, Larastan (level 8) and vue-tsc.
- `make vite`: Vite dev server with HMR (`up` serves a static build instead).
- One-off commands: `docker compose exec app php artisan …` and `docker compose run --rm --no-deps assets npm …`

## Gotchas

- The queue worker does not reload code, so run `make restart` after changing jobs.
- `artisan serve` runs with `--no-reload`, which PHP_CLI_SERVER_WORKERS requires. Restart after editing `.env`.
