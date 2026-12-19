## Deniz Business support — concise troubleshooting and visible prompt editor (2026-12-19; operator-approved)

Reuse the existing AI-03B trusted-root settings, editor, reset and preview; make the model/prompt menu label explicit. For each distinct support problem, ask at most one necessary clarifying question, answer directly when sufficient information is available, then offer a concise solution or human handoff if uncertain. No successive diagnostic questioning or unnecessary follow-up questions. The limit is a fixed Business-only instruction even when the behavioral prompt is customized; no changes to Admin group instructions, settings storage, callbacks, quotas, privacy, tools or customer data. Automated tests verify instruction wiring and UI navigation, not actual model compliance; live Business evaluation remains separate.

## AI-03B — Business support profile (operator-approved, source implementation under review; 2026-12-19)

After the dependency-only SDK v1.6.0 upgrade (#802), this phase adds an independent Business support model and editable behavioral guidance under the existing trusted-root Admin settings menu. It uses two native Spatie settings with empty defaults, fresh reads per new Business answer, the existing verified model allowlist, short actor-bound one-use confirmation, and stale-write checks. Product facts, fixed security/identity rules, human handoff, existing switches, group models and financial analysis remain unchanged. The editable default is the support-specific tone/advisory/emoji/troubleshooting guidance, not the fixed safety and product rules.

The editor accepts the explicit Persian instruction prefix only in an active root-only draft, without taking over other text forms. An optional preview uses a single synthetic customer question, the existing dedicated AI queue and rate/deduplication guards; inspect its result only in the same private Admin draft before confirming. It never writes customer messages or uses live customer data. No new dependency, SQL table, provider write, or production feature enablement. Rollback by reverting code; preserve operator settings, with migration rollback requiring default values first. Source checks, actual deployment and real GapGPT preview acceptance remain separate.

## Deniz Business support off-topic reply focus — approved adjustment (2026-11-11)

Scoped prompt-only refinement: append concise, friendly guidance solely in `DenizKnowledge::instructions(customerSupport: true)` for ordinary greetings, light harmless jokes, and requests unrelated to DenaGate support (e.g., accent imitation, roleplay, poetry, fiction). For purely off-topic requests, keep a respectful, varied reply to at most two sentences and refocus on DenaGate when appropriate; repeated off-topic prompts must not pull the assistant into extended entertainment or persistent persona/style changes. **Do not** reject genuine technical, purchasing, account or reseller questions merely because the customer uses a local dialect, jokes, or speaks casually.

Preserve current support personality, customer navigation, approved reseller product facts, human handoff, first-message disclosure, all financial/privacy rules, model/quota/Business rights, and management-group prompts. No new classifier, regex filter, storage, tools, migrations, ENV or providers. Regression coverage checks isolation of Business instructions and the real Business job's system prompt; fake-model CI verifies prompt wiring, **not** live AI behavior. A real Business chat smoke test after rollout remains separate; rollback by reverting this source-only PR.

## Deniz Business quota configuration via ENV (2026-11-10; PR awaiting review)

The three **Business support only** counters are independently configurable in Runflare/production ENV, retaining their current defaults:

```dotenv
DENAGATE_AI_BUSINESS_CUSTOMER_REQUESTS_PER_10_MINUTES=20
DENAGATE_AI_BUSINESS_CUSTOMER_REQUESTS_PER_DAY=80
DENAGATE_AI_BUSINESS_GLOBAL_REQUESTS_PER_DAY=200
```

The first two limits apply **per customer** (burst over 600 seconds and daily over 86400 seconds); the third is the separate shared capacity for **all** Business customers over 86400 seconds. Each is a **positive integer**; values less than 1 are clamped to 1 rather than treated as unlimited. The manager/group limits (25 per manager/10min and 250/group/day) are unchanged. The intake continues to use existing RateLimiter keys, 1-hour notice throttle and queue semantics; changing ENV does **not** clear current counters or create a new quota window. On deployment, refresh Laravel's cached configuration/restart the service using the existing Runflare deploy flow and confirm the effective settings using `php artisan deniz:business:status`. Do not change existing gates, permissions, model usage or emergency quota-reopen behavior; higher limits authorize more paid AI calls and may increase costs.

**Release verification:** new tests override each individual Business config value and exercise the corresponding limiter boundary, with default quota and existing management-scope regression checks. PHP 8.4 full suite, Pint, PHPStan and MySQL GitHub Actions required; real Telegram Business and Runflare ENV acceptance remain operational checks. The current `master` 4x quotas were delivered by [PR #449](https://github.com/DenaSon/skynet/pull/449); earlier "PR pending" language below describes the historical pre-merge checkpoint.

## Deniz Business — scoped reliability review and 4x support capacity (2026-11-10; PR pending)

**Operator-approved scoped change:** Business-only customer limits increase from **5 to 20 requests per 10 minutes**, **20 to 80 requests per customer per day**, and **50 to 200 shared Business requests per day**. Management-group limits remain **25/actor/10 minutes and 250/group/day**; no new model, permission, scheduler, database migration, provider integration or queue worker is introduced. The global limit is still overridable with `DENAGATE_AI_BUSINESS_GLOBAL_REQUESTS_PER_DAY`: **an existing Runflare override of 50 will stay 50 until the operator explicitly changes it to 200** and deploys the configuration. The limits are ceilings on *admitted* paid AI requests, not a guarantee that a response was delivered or billed.

**Production observations (pre-change):** Redis 1.31 MB used / 1.36 MB peak, zero evicted keys, zero rejected connections, no pending `ai` jobs, one running `ai` worker (45s timeout) and Redis retry-after 90s. Operator logs show successful Business AI output (3–7s) interspersed with webhook 204 responses and at least one 500ms Business job with no model output. Fifteen failed `ai` jobs shown in CLI were `AnswerDenixMessage` (management), not `AnswerDenizBusinessMessage`; old status output combined both counts. **A 204 webhook response and a DONE job do not confirm delivery to Telegram.** Current evidence does not establish Redis RAM exhaustion or the exact cause of each silent message.

**Focused source review:** the intentional hourly quota-notice dedupe, 24h human handoff, unsupported input, duplicate-message fence, expired Telegram reply window, unavailable `can_reply`, and non-blocking per-chat lock can all leave a user message without an AI response. The replay/attempt fence is set before inference to prevent ambiguous double sends; do not clear it or blindly retry uncertain provider/Telegram outcomes. This patch adds privacy-safe intake decisions, a random per-message trace carried into the job, worker outcome reason tags, classified Telegram connection-right denials, and delivery error *phase/status/type* logs. Never log customer IDs, chat/connection IDs, question text, generated answer, provider bodies, URLs or tokens. This patch **does not alter one-shot semantics, human handoff or the existing one-notice-per-customer/hour cooldown**; their UX consequences remain candidates for a separately approved behavioral correction if confirmed.

**Operator diagnostic after deployment (read only):**

```sh
php artisan deniz:business:status
php artisan queue:failed
# Inspect Runflare service stdout/stderr: local storage/logs may be empty.
# Search: Deniz Business intake skipped / intake dispatched / worker outcome
#         Deniz Business connection check denied / delivery failed / worker failed
```

**Acceptance:** PHP 8.4/8.5, PHPStan, Pint, relevant fake-Telegram/HTTP/queue quota tests, review of actual CI, then explicit deployment/production confirmation. In real Telegram Business, verify the same trace in intake/worker logs, customer replies, notice throttling, human handoff, blocked rights, and no duplicate sends. A PR or green CI by itself is **not** production proof.

## P0 corrective action — Deniz Business shared-capacity incident (2026-11-10)

**Reported live symptom:** a first-time Telegram Business customer receives an exhausted-personal-chat-quota notice; subsequent customers receive no AI response. Inspection of source establishes a concrete *mechanism*: every admitted support message increments one **shared** `denix:business:quota:global` counter capped at **50 requests per rolling 24 hours** across *all* customers, but the old user-facing notice did not distinguish global capacity from per-user 5/10m and 20/day quotas. A customer can therefore be blocked before their own first conversation. Notice deduplication (one/customer/hour) explains silence after the first notice. **Root-cause verification against live quota counters and Runflare PHP/queue logs is still pending**; CI does not have production log access.

**Bounded fix (no automatic increase to provider spend):** `DenizBusinessIntake` keeps existing 5/10min, 20/day customer and default 50/day shared limits but selects the exact exhausted scope. Global exhaustion enqueues the new `capacity` response instead of the false personal `quota` response, explicitly explains that the problem is not the customer's allowance, gives expiry guidance, and exposes the existing manual `پشتیبان انسانی` path. The 1-hour per-customer notice throttle and existing one-shot queue/reply permissions remain. The shared cap is separately configurable through optional `DENAGATE_AI_BUSINESS_GLOBAL_REQUESTS_PER_DAY`, default **50**, for an operator-approved budget change only. A 10-minute-throttled warning logs **scope, aggregate attempts, cap and seconds until reset only**; suppressed Business worker replies log only safe category tags. Never log tokens, raw Telegram identifiers, content or provider response bodies.

**Runflare operator diagnostic (read-only, after deploying this fix):**

```sh
php artisan deniz:business:status
grep -hE 'Deniz Business shared capacity exhausted|Deniz Business answer suppressed|Deniz Business connection check|AI request failed|Deniz Business AI response generated' storage/logs/laravel*.log 2>/dev/null | tail -80
php artisan queue:failed
```

Confirm Business gate, shared attempts/remaining time, cache/queue drivers, queued/failed `ai` jobs, worker liveness and whether the GapGPT or Telegram connection is failing. **No raw user message content or credentials should be shared.** The connected GitHub Actions test logs are not the production PHP/Runflare logs.

**Emergency recovery after confirming shared-capacity exhaustion:** a separate, expressly approved operator action `php artisan deniz:business:quota:reopen --confirm` clears **only** the global shared limiter and writes a safe audit warning. It leaves personal limits, the 24-hour Business permission window, Telegram rights and AI gates untouched. It enables extra chargeable AI requests in the current rolling day; run only with explicit budget authorization and do not schedule or auto-invoke. Increasing the 50/day cost ceiling is a separate business decision, not something silently done by this PR. If the shared budget immediately exhausts again, determine and approve an appropriate daily spend cap, not a recurring blind reset.

**Acceptance boundaries:** fake HTTP/queue tests validate first-contact global exhaustion, truthful capacity notice, unblocked human path, personal-scope unchanged, safe status and manual-only reopen. Run CI PHP 8.4, PHPStan, Pint and MySQL, then stage/merge only after review. Production verification still requires reading real logs, checking `ai` worker and manually testing two new and one existing customer message on the correct Telegram Business account. No new model, new permission, schema migration or direct Provider call.


## Deniz AI baseline v1 — operator acceptance and feature freeze (2026-11-10)

The product owner has **accepted the current Deniz customer-support and management-group experience as a usable baseline**, reports that both work well, and reports no major outstanding blocker. Close this AI development cycle rather than continuing with speculative enhancements. This is a product acceptance/freeze decision, **not** a claim of zero defects or a blanket certification of all production integrations.

**Merged code baseline:** `master` `4b995ba7c653a6a2ba140606233d6a31a24b6dcc`, through [PR #446](https://github.com/DenaSon/skynet/pull/446). [Final master CI 42775938075](https://github.com/DenaSon/skynet/actions/runs/42775938075) passed PHP 8.4 (1,758 tests / 12,446 assertions), PHPStan, Pint, MySQL and frontend verification. The executive read-only analysis/Decision Intelligence implementation is in [docs/046](046-DENIZ-EXECUTIVE-FINANCIAL-ROADMAP.md); do not mistake this document's older AI-01/02 planning checkpoints for pending work.

**Retained boundaries:** Deniz Business support remains isolated from root-only Executive analysis. Existing model catalog, credentials, rights checks, quotas, AI queue, Telegram Business consent/connection checks and one-shot reply safeguards remain unchanged by this documentation update. Executive reports use authorized local aggregate sources, not direct Remnawave calls or finance/provider writes. All new AI development is **paused** until a new explicit scope and acceptance criteria are approved. Regression fixes require their own evidence and review. Actual deployment SHA, live Telegram command menu registration, long-term response accuracy and model cost/latency monitoring are distinct operational evidence; do not infer them from CI or this acceptance.

# AI-01 / AI-02 — GapGPT foundation and Denix group chat

**Current source checkpoint (2026-11-09): AI foundation, management-group chat, Telegram Business support and recent tone, formatting and manager-quota updates are merged through PR #437.** Earlier planning and implementation phases below are retained as historical records; where they say *planned*, *not activated* or show older quotas, the current-state section takes precedence. `master` auto-deploys; CI success does not prove Runflare deployment.


## Current implementation — authoritative snapshot (2026-11-09)

The following describes **merged source on master**, not confirmation that Runflare has deployed that exact SHA. Previous phase sections in this document remain historical. Source lineage: AI foundation/group #425–#427, Telegram Business intake and Admin switch #432, customer replies #433, support-only prompt tone #434, safe Telegram HTML formatting #435, first-turn greeting and quota text #436, and consultative sales guidance plus 5× management quotas #437.

### Runtime and access boundaries

- One Deniz assistant identity serves two **strictly separate** contexts: a role-checked management group (explicit `/ai` or reply to the bot), and private customer messages received via a connected **personal Telegram Business support account**, not the bot's private inbox. Admin, Sales and Deniz bots, their tokens/webhooks and route scopes remain independent. No AI tools with business/financial/provider write access.
- The authenticated Business webhook uses update receipts and an additional message replay fence. It accepts only valid private incoming customer text; edits, deletions, bot echoes and malformed messages do not trigger inference. A dedicated one-shot job on the existing `ai` queue checks Telegram `getBusinessConnection` (exact owner, connection ID, active state, `can_reply`) **before inference and again before sending**. Replies include the Business connection ID and message reply target, subject to the 24-hour inbound-message window. An uncertain network outcome is never blindly retried.
- Business reply activation requires `DENAGATE_AI_ENABLED=true`, `TELEGRAM_DENIX_ENABLED=true`, `DENAGATE_AI_BUSINESS_REPLIES_ENABLED=true`, a **positive Telegram account user ID** in `DENAGATE_AI_SUPPORT_BUSINESS_USER_ID`, and the root-only Spatie `deniz_business_support.enabled` switch (Admin Bot `تنظیمات سیستم → پشتیبانی هوشمند دنیز`). The independent Business gate and Settings default to OFF. Either OFF suppresses Business sends; the global AI switch also affects the management group. A negative chat/group ID is not the Business user ID.
- Redis/database Cache keeps short-lived per-session context (up to **30 alternating messages**, **6,000 characters**, **30-minute TTL**) and stores an AI turn only after confirmed Telegram delivery. Business `پشتیبان انسانی` pauses responses for the conversation for 24 hours; outgoing human support-account messages also pause, excluding bot echoes. The customer may resume with `شروع دنیز`. This is not an assignment/ticketing service or a promised human response SLA.

### Effective rate limits — merged PR #437

| Scope | Current limit | Window |
| --- | ---: | --- |
| Trusted management-group actor | **25** AI requests | 10 minutes |
| Shared management-group total | **250** AI requests | 24 hours |
| Management control commands `/aimodel`, `/ainew`, `/aistatus` | **10** per actor | 60 seconds |
| Business customer | **5** AI requests | 10 minutes |
| Business customer | **20** AI requests | 24 hours |
| Business channel, all customers | **50** AI requests | 24 hours |

Only the **management AI conversation limits** increased 5× (formerly 5/10 min per actor and 50/day per group). The Business limits, control-command throttling, duration of windows, queue topology and model options did not change. On an exhausted conversation quota, a nonbillable timed notice starts with «⏳ تعداد پیام‌های مجاز در این بازه زمانی تکمیل شده است.»; Business quota notices are limited to one per customer per hour. Control-command cooldown wording is separate.

### Current support response and content contract

- The same public product knowledge is shared with a **Business-only System prompt layer** through `AskAssistant(..., customerSupport: true)`; management-group guidance is not given the sales layer. Deniz discloses its AI identity in the first Business response, removes only a redundant *leading standalone* «سلام» produced by the model on that first turn, gives clear troubleshooting steps, uses occasional modest emoji, and avoids unnecessary repeated greetings.
- Deniz acts as both a support assistant and **consultative product guide**: lead with relevant verified strengths, not excessive disclaimers, and use contextual CTA `@denaGateBot` for purchase, balance, renewal, tutorials, reseller demo/application. Accurate reseller facts: **35% discount only on eligible plans**; DenaGate Live reseller/customer/service management; **900,000-toman initial wallet credit** remains available for purchases and is not an extra nonrefundable membership fee. Upon satisfying conditions and management approval, activation proceeds; do not suggest approved enrollment is inherently “not guaranteed.” Never guarantee income, an instant approval, all-plan discounts, perfect uptime or unverified features. The live Sales Bot determines current eligibility, tariff and application terms.
- `DenizBusinessMessageFormatter` converts a bounded subset of AI Markdown (bold, italic, inline/fenced code, headings and validated HTTP(S) links) into safely escaped Telegram HTML. The existing Business sender uses `parse_mode=HTML`, exact connection ID and reply target. A plain-text fallback is allowed **once only for an explicit HTTP 400 entity-parse rejection**, never for ambiguous transport, 5xx or unrelated 400. Existing Admin/Sales/group senders remain unchanged.

### Verification, release, and outstanding acceptance

- [PR #437 Tests run 42683541183](https://github.com/DenaSon/skynet/actions/runs/42683541183): **1,725 passed / 12,092 assertions**, with PHP 8.4, PHPStan, Pint, MySQL migration/rollback and frontend checks successful. Its [post-merge master Tests run 42683930764](https://github.com/DenaSon/skynet/actions/runs/42683930764) also succeeded. The PR evidence does **not** certify PHP 8.5.
- The operator previously reported successful real Telegram Business replies, but CI uses mocked providers/Telegram and **does not verify Runflare deployment SHA or real responses after PR #437**. Separate live acceptance: confirm the deployed SHA, message formatting, sales voice, owner/rights and quota behavior. GitHub branch pruning is an independent administrative workflow, not the deployment gate.
- Operator rollback: disable the Business deployment gate or the Spatie switch; `DENAGATE_AI_ENABLED=false` disables all AI contexts. No new migration, provider write, secret, BotFather setting or webhook registration was introduced by the later prompt/format/quota polishing PRs.


## Contract and design

- Reuse Laravel 13 Modular Monolith: `app/Modules/AI/Application` for use cases/model allowlist; `app/Interfaces/Telegram` for the separate Denix bot and Super Admin-only group presentation. No separate service or generic AI gateway.
- Use the official `laravel/ai` SDK with a named `openai-compatible` provider if its **installed** version and GapGPT response format pass verification. GapGPT documents OpenAI `chat.completions`, Bearer API key and `https://api.gapgpt.app/v1` (optional alternate: `https://api.gapapi.com/v1`). Verify the final SDK configuration and real request before activation.
- Initial *candidates*, not proven-live allowlist: `gpt-6-luna`, `gapgpt-deepseek-v4.1-flash`, `gpt-6.1-terra`, `gpt-6.1-sol`. Only enable IDs that return valid live text responses. No model-specific clients or automatic unverified model discovery.
- Secrets and infrastructure URL in deployment ENV; separate `DENAGATE_AI_ENABLED=false` global kill switch and trusted `DENAGATE_AI_GROUP_CHAT_ID`. Reject missing/invalid settings, group IDs and unknown models. Never put API keys, prompts or provider payloads in logs.
- Reuse existing Redis/queue and Identity Actions. No business SQL access, Provider tools, SSH, payment actions or user-specific account-data tools. Never give the model an executable or privileged capability.

## AI-01 — Foundation (PR 1)

- Install a compatible, reviewed `laravel/ai` release, lock Composer dependencies, and configure the GapGPT provider in `config/ai.php` (verify actual package schema); keep operator configuration minimal in `config/denagate_ai.php`.
- Add focused `AskAssistant` and `ModelCatalog` Application responsibilities: allowlisted text-only models, bounded input/output, safe response extraction and sanitized errors. The application entrypoint is transport-agnostic; no Telegram integration yet.
- No new business tables. Do not publish/run conversation-store migrations unless proven necessary and separately approved; no permanent history in this phase.
- Test missing key, disabled switch, unknown model, malformed/empty response, timeout, 429/5xx, sensitive log redaction and ordinary success with fakes. Separate controlled **real** GapGPT smoke of at least two approved model IDs; no live key in CI or Git.
- Exit: reproducible supported SDK contract, offline CI green, real provider behavior documented separately. No Production key configuration or enablement as part of source PR.

### AI-01 source checkpoint

- Source PR adds `laravel/ai` v1.3.0 (`openai-compatible`) with locked `symfony/yaml`, a scoped text-only Application Action, explicit model allowlist, config flags and fake HTTP tests. No Telegram integration or new tables.
- Deployment ENV (future operator step): `DENAGATE_AI_ENABLED=false`, `GAPGPT_API_KEY` as a secret; optional `GAPGPT_BASE_URL` only for documented GapGPT endpoints. No key or real upstream call in CI.
- Real GapGPT API smoke succeeded for `gpt-6-luna` and `gapgpt-deepseek-v4.1-flash` (HTTP 200, text plus usage). Full Laravel-to-GapGPT and live Telegram acceptance still require operator-controlled activation.
- AI-01 was merged in PR #425; AI-02A was merged in PR #426. Subsequent AI-02B and activation remain separate gates.

## AI-02 — independent Denix Telegram bot (PR 2 + PR 3)

**Approved identity:** Denix (`@denixobot`) is a third Telegram bot in the same Laravel application; its BotFather creation is complete. Keep its token, independent webhook secret, Runflare ENV and webhook registration for the later operator-controlled activation stage; no token in Git or chat.

**AI-02A / PR 2 — isolated group intake and first reply**

- Add a dedicated Denix Nutgram runtime and handler registry, independent token and secret, a protected `/api/telegram/ai/webhook` route and explicit `bot_key=ai` (no unknown-key fallback to Admin). Register only Denix `/ai` and explicit reply-to-Denix continuation. Do not change or weaken `PrivateTelegramUser`, existing Admin/Sales handlers, menus or financial/provider authorization.
- Accept only the configured Telegram `group`/`supergroup` chat ID and a fresh active, allowlisted Super Admin using the existing Identity checks. Validate numeric `from.id`; reject anonymous admins, channels, other groups, users, bots and unrelated group messages. Keep Telegram Privacy Mode enabled when sufficient; confirm actual Nutgram route precedence with real group smoke.
- Reuse `TelegramUpdateReceipts`; guard one AI intent per Denix Bot + chat + message identity before dispatch. The webhook only validates/enqueues; any ambiguous upstream delivery must not blindly re-run billable requests. Output replies in the same chat/topic, with escaped Telegram text and bounded message size.
- Use existing queue connection but dedicated queue name `ai`: one separately supervised worker; `--queue=ai --tries=1 --timeout=45 --max-time=3600`. Check the effective `retry_after` is greater than worker timeout, HTTP timeout is shorter than worker timeout, worker/replica count, and the default queue remains untouched. Reject sync/null connections for billable AI jobs. A new Runflare Supervisor program is an **operator-approved deployment step**, not part of documentation.

### AI-02A deployment checkpoint (NOT activated)

- Third bot identity: `@denixobot`. Only its own `/api/telegram/ai/webhook` accepts `bot_key=ai`; Admin and Sales registrations are untouched.
- Stage 1 operator secrets/settings later: `TELEGRAM_DENIX_TOKEN`, `TELEGRAM_DENIX_WEBHOOK_SECRET` (distinct from both bots), `DENAGATE_AI_GROUP_CHAT_ID` (negative chat ID), optional `TELEGRAM_DENIX_BOT_USERNAME=denixobot`. Keep `TELEGRAM_DENIX_ENABLED=false` and `DENAGATE_AI_ENABLED=false` until final acceptance.
- Stage 2 operator queue: the dedicated Runflare Supervisor program **is already defined** (operator-reported): `queue:work --queue=ai --sleep=3 --tries=1 --timeout=45 --max-time=3600`, `numprocs=1`. Still verify it is running on a shared Redis/database Queue/Cache, with effective `retry_after > 45` and the `default` worker isolated. Register `php artisan telegram:webhook:set --bot=denix` only during the authorized rollout.
- Only trusted, linked, active Super Admins in the configured group can submit `/ai` and reply to Denix; seven-day replay fences require an atomic shared Redis/database Cache store and prevent duplicated billable work and uncertain Telegram resend. A minimal per-actor/group throttle is applied at intake. Full model selection and conversation memory remain AI-02B.
- No migrations or new infrastructure; GitHub CI is not real Telegram, GapGPT-through-Laravel, or Runflare queue acceptance. Test in the real group only after secret/worker/operator approvals.

**AI-02B / PR 3 — models, limited context, cost/reliability**

- Add `/aimodel` (allowlist selection), `/ainew` (clear context) and `/aistatus` (safe model/limit overview); no free-form model identifier from chat.
- Use existing shared Redis/database Cache for bounded short-lived message context, scoped by Denix Bot + chat + topic + actor: 30 alternating messages per manager/group/topic / sliding 30-minute TTL, up to 6,000 context characters, 2,000 input characters, 5 requests per actor per 10 minutes and 50 per group per day. Never persist raw conversation history indefinitely. Only two real-smoke-verified models are selectable via numeric choices; no raw model IDs from chat.
- Revalidate group, actor authorization, kill switch and model at job execution; lock the actor/topic session during a billable call and record memory only after successful Telegram delivery. Track only model, redacted latency and provider-reported token usage when nonzero; do not infer exact billing from missing/ambiguous usage.
- Test callback/command conflicts, privacy/group/role denial, duplicate updates/jobs, thread and actor isolation, model changes, expired history, queue outage, upstream failure and Telegram send ambiguity. Real group/Topic smoke and permission-revocation checks are distinct from CI.


### Deniz identity and economy candidates (2026-11-09)

- Customer-facing assistant name is **«دنیز» / Deniz**; internal `Denix*` names, BotFather username `@denixobot`, webhook and Redis keys remain unchanged for compatibility. Operator can update only the display name using BotFather.
- A short versioned `DenizKnowledge` prompt contains **fixed, public** product facts and assistant boundaries, not mutable prices, uptime, sales metrics or customer/provider data. It is sent with each request; Redis conversation context is separately capped at **30 alternating messages**, **6,000 characters**, and **30 minutes** (no new persistent store).
- Keep only the two real-smoke-tested model IDs selectable by default. New *candidates* `gemini-2.5-flash-lite` and `gpt-5-nano` stay OFF until their exact IDs, chat completion compatibility, real GapGPT price and response quality are verified. After verification, operators may opt in per exact ID via `DENAGATE_AI_VERIFIED_ECONOMY_MODELS` (comma-separated; unknown IDs are ignored). `gpt-5-nano` is deprecated upstream with a December 11, 2026 shutdown notice; avoid enabling it for a long-lived default. No automatic provider catalog or prices are assumed.
- No BotFather token/Webhook changes, no migrations, new dependencies, queue changes, extra Agent tools or new operational permissions. Existing `ai` worker and `default` worker remain separate.

### Deniz support copy and quota feedback (2026-11-09)

- Versioned `DenizKnowledge` stays small and public: balanced conversational Persian, basic support routing, reseller tools (management of services/orders/customers, app and read-only demo), published-plan **35% reseller discount where applicable**, and operator-stated **900,000-toman initial wallet credit**. This balance is retained for purchases and not debited by application submission. **The live application threshold is operator-configurable and can differ**, so Deniz always directs users to the current Sales Bot application screen for the binding amount and approval status. No live account lookup, hardcoded checkout price, business write, or guaranteed activation.
- When paid per-manager (5/10 min) or group (50/day) quota runs out, enqueue **one nonbillable plain-text notice per accepted Telegram message** on the existing dedicated `ai` queue, with remaining time derived from the existing RateLimiter; the smaller control-command limit also gets a brief notice. Check group and Super Admin rights again before sending. Retain webhook/message replay fences, topic-specific reply, and one-shot Telegram send; no new rate store, database, migration, dependency, worker or provider call.
- Validate quota notices and concise prompt in automated tests; live Telegram behavior after deployment is a separate acceptance step.

### Deniz failure handling and runtime logging (2026-11-09)

- Follow-up hardening for the operator-observed Production failure: a root-owned daily Laravel log prevented the dedicated `www` AI worker from appending, then intermittent `AskAssistant` RuntimeExceptions caused silent unanswered messages. The original upstream exception message was not retained, so its exact cause is still **unverified**.
- The existing Runflare root `resources/scripts/prepare-ssh-runtime.sh` postStart hook now repairs ownership/mode of **only** the Laravel `laravel*.log` files, refuses symlink targets and sets the log directory SGID group `www-data`. Laravel single/daily/monthly rotation uses `0664` so newly created files remain writable by the `www` queue workers and the `www-data` PHP-FPM group. The hook does not touch backup SSH keys or other storage data.
- `AskAssistant` records sanitized exception category, exception class, HTTP status when safely available, source basename/line and previous exception class. Never log upstream exception messages, provider bodies, prompts, headers, keys or raw conversation history. This metadata may not conclusively identify every SDK failure; production follow-up is needed.
- Only if the one-shot AI request raises a RuntimeException, the authorized `AnswerDenixMessage` job attempts one safe plain-text message in the original topic and reply thread. No AI retry, no stored failed conversation turn, no new quota or worker. Telegram send failure remains a non-retriable failed job; duplicate execution remains guarded by the existing seven-day attempt key. Authorization is checked again before sending.
- Source acceptance: focused fallback/replay/revocation and sanitized logging tests, config assertions, shell syntax, full PHP 8.4/8.5 CI, PHPStan and Pint. Production smoke after deploy remains separate: verify both `www` and `www-data` can append to today's log, next day's rotation permissions, safe warning metadata and a new valid Telegram message.

### AI Business Support — Phase 1 (2026-11-09; intake and operator setting only)

- **Scope:** Reuse the existing isolated Deniz bot, authenticated webhook, update receipts, Redis cache and Admin Bot settings. Do **not** send Business messages to GapGPT, dispatch jobs, reply to customers, alter existing Admin/Sales/Deniz group routing, or introduce a new service.
- Telegram Bot API 10.4 defines `business_connection`, `business_message`, `edited_business_message` and `deleted_business_messages`. Extend only Deniz `telegram:webhook:set --bot=denix` allowed updates to these types plus the existing `message` (do not change Admin/Sales allowed updates). **Deployment registration is a separate operator step** after source release; source CI does not register a real webhook.
- Branch business update handling in the existing authenticated webhook controller before Nutgram's group router. Keep the current per-bot DB update receipt and webhook secret checks. Strictly require a configured positive numeric `DENAGATE_AI_SUPPORT_BUSINESS_USER_ID` (deployment identity, not an operator toggle), matching `business_connection.user.id`, non-bot owner, active connection and `rights.can_reply=true`. Maintain only a short-lived Redis/database cache entry keyed by SHA-256 of the opaque connection ID, containing minimal connection rights. Revoke that entry on a trusted disconnect/revocation event. No customer text or chat IDs in operational logs. On Business messages, require a previously validated connection and a private non-bot text message; edits/deletions are consumed without answering or storing content. Lost cache state must deny intake until a fresh trusted connection update; phase two will validate live connection metadata before any reply.
- Add one Spatie Settings key `deniz_business_support.enabled=false` using the existing `database/settings` migration path. The trusted root Admin Bot `⚙️ تنظیمات سیستم → 🤖 پشتیبانی هوشمند دنیز` screen uses existing Rich-first/native fallback controls, a 3-minute one-use confirmation, role revalidation and an atomic settings write. Runtime readers refresh the setting. UI clearly states that customer auto-replies are not live yet. This switch is independent of the existing `DENAGATE_AI_ENABLED` group AI kill switch and must not change group behavior.
- **Release:** production remains no-reply regardless of stored ON/OFF; operator should leave the setting OFF until phase-two tests and authorization. Business connection account ID must be configured before live intake can validate events. Deploy the additive settings migration and separately run the dedicated webhook registration after approval. Never log tokens or raw conversation data.
- **Acceptance:** fake webhook tests for secrets, duplicate receipts, owner mismatch, disabled/revoked rights, malformed/private messages and no AI/Telegram send; root-only setting tests for confirmation, replay, revocation and routing isolation; PHP 8.4/8.5 where configured, Pint/PHPStan/MySQL CI. A real Telegram Business connection + webhook smoke and the customer's actual 24-hour reply rights remain **not verified** by mocks.
- **Deferred Phase 2:** verified `getBusinessConnection` or equivalent live rights/owner recheck, separate per-customer context and quota, `business_connection_id` sendMessage with time-window enforcement, human handoff and real customer smoke. No work for phase two is authorized by phase-one merge.

### Deniz Telegram Business — Phase 2 (2026-11-09, approved)

- **Reused components:** exact Deniz bot token and isolated authenticated webhook, its single dedicated \`ai\` queue, \`AskAssistant\`, \`ModelCatalog\` and the bounded \`DenixConversationState\` (private positive-chat/actor identity never collides with the negative Super Admin group). No new bot, provider model, cache store, SQL customer conversation table or queue worker.
- **Two independent activation controls:** the existing Admin Bot Spatie \`deniz_business_support.enabled\` switch and a **new deployment kill switch** \`DENAGATE_AI_BUSINESS_REPLIES_ENABLED=false\` must both be ON along with the pre-existing global AI and Deniz bot switches. This deployment gate prevents a previously selected ON UI state from silently becoming live after source deployment. \`DENAGATE_AI_SUPPORT_BUSINESS_USER_ID\` must equal the verified numeric ID of the connected Business account. Default OFF; explicitly authorize deployment activation separately.
- **Webhook:** accept only authentic new, private, positive-ID incoming customer text with valid message ID/date, matching \`from.id == chat.id\`, \`from.is_bot == false\`, and no bot/outgoing marker; drop old/future timestamps, unsupported media, edits and deletions. A second replay fence handles identical Business \`message_id\` under a different \`update_id\`. Run synchronous fail-closed queue/cache configuration checks before enqueueing; never call GapGPT or send from the webhook.
- **Worker:** before provider inference and again before any send, call Telegram Bot API \`getBusinessConnection(business_connection_id)\`, verify exact connection ID, trusted owner, \`is_enabled=true\`, non-bot owner and \`rights.can_reply=true\`. Any missing, invalid, revoked, unconfigured or failed live lookup denies sending; never trust an old webhook cached connection as permission. The original customer message must be within the Telegram Business 24-hour reply window, with a small future-clock-skew allowance.
- **Delivery:** \`sendMessage\` must include the exact \`business_connection_id\`, private customer \`chat_id\` and reply-to message ID. No bot-DM fallback or tool actions. A single cache attempt key before the billable call prevents repeated inference or uncertain Telegram delivery on retries. \`tries=1\`, \`timeout=40\`, connection read timeouts 4s and send timeout 6s; keep existing independent worker \`--timeout=45\` and shared \`retry_after >45\`. Store history only after confirmed Telegram delivery; fallback on provider error is one generic nonbillable text reply with identical access checks, without leaking upstream exception bodies. First answer identifies Deniz as an AI assistant.
- **Limits and privacy:** independent 5 requests per customer per 10 minutes, 20 per customer per rolling day, 50 Business answers globally per rolling day, with at most one nonbillable quota notice per customer per hour. Model and prompt are existing verified defaults; no extra model or variable pricing. Short-lived 30-minute context / 30 messages / 6000 characters from the shared conversation-state rules, partitioned per private customer (positive Telegram ID), distinct from the manager group (negative Telegram ID). Logs only safe outcome/tokens/latency and exception types; never private text or Telegram identifiers.
- **Human handoff:** exact user requests «پشتیبان انسانی»، «اپراتور» or «صحبت با پشتیبان» get one no-model message and pause automatic answers in this private conversation for 24 hours in shared cache. Sending «شروع دنیز» explicitly resumes. Any manual outgoing support-account Business message additionally pauses that conversation for 24 hours, excluding echoes with \`sender_business_bot\`. Telegram's native manual per-chat pause remains available to the operator; this is not a claim of assignment, notification or a new ticket. No unconditional human reply guarantee.
- **CI gates:** mocked Telegram and GapGPT transport tests for switch OFF, strict customer intake, deduplication, quotas, live owner/rights, source/reply scope, second rights check, forced OFF during inference, context isolation, one-shot failure handling and handoff. These are **not** live Business/GapGPT acceptance. PHP 8.4 PR matrix, MySQL, PHPStan and Pint required before merging. PHP 8.5 runs on repository's scheduled matrix.
- **Production enablement (separate operator action):** verify numeric Business owner ID and actual connected rights, register the Deniz webhook for the four Business update types + existing \`message\` without dropping pending updates, verify root UI remains OFF and deployment gate OFF, then use one explicitly authorized test customer to toggle gate and root switch, check reply permission, chat delivery and rate limits, and verify operator pause and rollback. Keep BOTH switches OFF if live Business smoke cannot be completed.
- **Rollback:** turn either switch OFF; queued workers independently re-check both before buying or sending. Existing Admin/Sales/group bots remain unaffected. No schema migrations or new dependencies in Phase 2.



### Deniz Business — customer-support tone polish (2026-11-09)

- Keep the existing `DenizKnowledge` product facts and the exact **Admin group System prompt** unchanged. Apply a short, support-specific instruction suffix only for `AnswerDenizBusinessMessage` via the existing `AskAssistant` and `DenixAssistant` classes; no additional agent, model, provider, database or worker.
- Support tone: warm, concise, patient, professional Persian; avoid repeated greetings, generic deflections to "support" while already in the support chat, multiple diagnostic questions at once, redundant introductions and ungrounded claims. Use **one relevant emoji in some replies**, not every reply; a serious troubleshooting flow may omit emojis. Existing first-message AI disclosure remains intact.
- Provide the user's approved official Sales Bot handle **`@denaGateBot`** when the user needs a self-service action (plans, subscription management, wallet, renewal, training or reseller demo/application). Include only the relevant path, without recurring unsolicited promotion. Never imply Deniz has account access or executed a payment/order.
- For human assistance, ask the customer to send the existing exact keyword **«پشتیبان انسانی»** in the *same Business conversation* to pause automatic replies; do not promise response times or new escalation infrastructure. Do not ask for passwords, login codes or private configuration keys.
- Keep the current Telegram Business rights checks, quotas, short-lived per-customer context, global kill switches, Admin/Sales route boundaries and existing tests. Add focused mock-provider tests proving which System instructions reach GapGPT in the Business vs Admin contexts. Prompt instructions improve likely answer quality but do not guarantee deterministic wording; real Telegram message quality requires manual acceptance.


### Deniz Business reply formatting polish (2026-11-09)

- Render the **existing** Telegram Business AI response with a small, internal Markdown-to-Telegram-HTML formatter. Supported and tested subset: `**bold**` / `__bold__`, `*italic*` / `_italic_`, inline and fenced code, short Markdown headings, and validated HTTP(S) inline links. Keep Persian RTL/newlines, emoji and `@denaGateBot` readable. Escape all raw model-supplied HTML, text and URLs; malformed markers remain harmless text. No new dependency, model or prompt changes.
- Keep the existing **Business connection ID**, private-chat destination, reply-to message and no-retry delivery contract. Send `parse_mode=HTML` only for this Business sender; the Admin-group sender, Sales bot and their contracts are untouched.
- If and only if Telegram returns an explicit HTTP 400 **entity parsing** error, send one plain-text version with the exact same Business connection and reply target. No retry on other 400 errors, 5xx, timeouts or ambiguous transport errors. Do not log Telegram tokens, private content or raw upstream errors.
- Clip raw input to 3500 Unicode characters **before** HTML generation to avoid broken closing tags. No schema, provider, webhook, queue, quota or runtime-settings change.
- Verification: pure renderer tests (Persian, RTL/newlines, nested emphasis, HTML escaping, link attribute safety, malformed/escaped Markdown, code blocks and length cap); mocked Telegram delivery tests (formatted success, definite parse error fallback, nonformat 400, HTTP 5xx, transport failure); existing Business job and Admin/Sales regression plus PHPStan/Pint/MySQL CI. Fake transport is not visual Telegram client acceptance.

### Deniz greeting + quota notice copy polish (2026-11-09)

- Prevent duplicate opening greetings in **Telegram Business**: the required first-message disclosure `سلام، من دنیز، دستیار هوش مصنوعی دناگیت هستم. 🌿` stays. Remove only a standalone *leading* `سلام` and its punctuation/whitespace from the model's first-turn answer before appending; retain later greetings, the answer body, the saved conversation memory and Unicode words such as `سلامتی`.
- Apply the operator-approved formal notice **only** to exhausted user/group conversation quotas and Business customer chat quotas: `⏳ تعداد پیام‌های مجاز در این بازه زمانی تکمیل شده است.` / `امکان ادامه گفت‌وگو حدود {زمان باقی‌مانده} دیگر فعال می‌شود.` / `از همراهی شما سپاسگزاریم.` Keep human-readable minute/hour calculations; do not change control-command throttling copy, rate-limit keys, retry intervals, queue or access policy.
- CI acceptance: tests for first response with a model greeting, no greeting and Unicode boundary; tests for Business quota message without a model request and group user/group notice; control quota unchanged; regression CI, Pint, PHPStan and MySQL. Real Telegram client QA and Runflare deployment are distinct from GitHub PR CI. A merge should trigger a new push run; it does not guarantee the run or deployment succeeds.

### Deniz sales-advisory guidance + manager quota expansion (2026-11-09)

- **Business support prompt only:** Deniz should explain verified DenaGate and reseller benefits before presenting relevant restrictions, in a warm, confident consultative tone; short questions get concise answers and an appropriate CTA to `@denaGateBot` rather than a wall of disclaimers. The 35% reseller discount applies only to eligible plans, the 900,000-toman initial credit remains in the reseller wallet, and DenaGate Live/reseller demo are real existing features; never guarantee earnings, all-plan discounts, immediate onboarding, universal connection uptime or unverified product features. Onboarding proceeds after requirements are satisfied and the request is approved; avoid incorrectly stating that approved, eligible onboarding is not guaranteed. Only the Business version of the product activation sentence changes; Admin group base prompt remains byte-for-byte unchanged.
- **Managers only:** raise `denagate_ai.user_requests_per_10_minutes` from **5 to 25** and `denagate_ai.group_requests_per_day` from **50 to 250** to keep the shared group ceiling aligned with the requested 5× increase. Keep existing 600/86400-second windows, keys, update receipts, role checks, dedicated AI queue and control-command throttle **10/min** unchanged. **No increase** to any customer Business quota (5/10 min, 20/customer/day, 50 global/day).
- Tests cover distinct Admin and Business instructions and provider System payload; quota boundaries 25/26 and 250/251; the existing manager cooldown and Business quotas must retain their original behavior. No DB migration, new model, new provider, new dependency or Production setting changes. CI and real Telegram/Runflare deployment must be checked separately.

## Release gates, rollback and deferred scope

- Each PR: smallest code change, focused Pest tests, PHPStan/Pint and current CI matrix; explicitly record PHP 8.5 evidence where applicable. No mocks presented as real API or Telegram acceptance.
- Enable only after valid Secret, authorised group, running `ai` worker, negative authorization tests and bounded real GapGPT/Telegram smoke. Roll back by disabling the AI switch and stopping the AI worker; retain original Admin/Sales routes and `default` queue.
- **Future work, not authorised here:** customer wallet/subscription read-only tools, sales assistant, FAQ/Knowledge Base, RAG/embeddings, image/voice generation, admin operations, and access to financial or Remnawave mutations.

References: [Laravel AI SDK](https://laravel.com/framework/docs/13.x/ai-sdk), [GapGPT quickstart](https://gapgpt.app/platform-v2/docs/quickstart), [architecture](002-ARCHITECTURE.md), [roadmap index](005-ROADMAP.md).
