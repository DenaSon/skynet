## NW-05 — simplified replacement cutover (2026-11-30; operator-approved)

The latest approved NW-05 contract supersedes earlier replacement-specific approval, inventory-equality and persistent reservation rules. Select existing Node and destination VPS, prepare the server using the existing ready/installer path, show one final cutover preview, confirm once, execute only the selected DNS/Host/Node address changes and show the result. Recheck exact target IDs, addresses, proxy flags, existence and endpoint ownership/conflicts; do not compare unrelated inventory, DNS revision timestamps, Node connection telemetry or unrelated metadata. Preserve authorization, public IPv4 validation, the existing address-only writes and short execution mutexes; do not use previous Arianet IPv4/Cloud journals or NW-05 receipts as admission locks. Stop at an unverified write, record each target as verified, unverified or not attempted, and offer GET-only status inspection; never replay a consumed confirmation. Successful address verification ends the operation immediately, with no mandatory client-test acceptance. Recommend a real client test before retiring the old VPS; retirement is not automated. Older checkpoints retain their read-only recovery/acceptance actions without reserving either IP. Existing unrelated Cloud operations, paid actions and SSH installer safeguards are not redesigned; purchased VPS identity/IP verification remains. No migration, ENV, dependency or live provider action in this patch. CI, deployment and real traffic remain separate evidence.

## ARI-03 — one-flow IPv4 change (2026-12-01; operator-approved)

New ARI-03 operations use one canonical flow and one root confirmation. The confirmation binds the exact Cloud server/fee, selected Remnawave Node UUID + management IPv4 + port, and the selected editable Cloudflare A records. After the one-shot Cloud action and new public IPv4 are verified, the existing queue automatically updates the selected Node address first, then the exact DNS records. There is no second confirmation, per-step delay, or mandatory client-test acceptance; verified Node and DNS writes complete the operation.

Keep only checks that prevent changing the wrong target: exact selected Node endpoint, selected Host ownership/membership, exact DNS record identity/content/proxy state, managed references to the old/new IPs, and real peer endpoint collisions. Do not compare full Node/Host inventories or mutable metadata. Node name, connected/disabled flags and Profile/Inbound are not identity. Host remark, port, disabled state and Profile/Inbound are not ownership. Unrelated Nodes/Hosts must not block the operation.

Claim each write with an atomic journal compare-and-set before calling the provider. Do not hold an ARI coordination cache lock during provider HTTP. A verified write advances immediately; an uncertain write stays checkpointed and can only be reconciled by GET. Never replay an uncertain PATCH. Preserve the existing one-shot Cloud write protection and the resource-scoped locks inside the shared Node/DNS actions.

The Arianet write gate authorizes only the initial Cloud change. Continuation requires Cloud read access and the independent Remnawave/Cloudflare write gates; it never rechecks Arianet write permission. Unsupported v1/v2 active coordination rows are marked superseded when a fresh preview is prepared; they are never resumed or replayed. Existing automatic checkpoints are normalized to the single automatic-ipv4 mode. Reuse the existing arianet_cloud_ipv4_changes journal and migrations; do not truncate migration history or create a parallel table. No real provider write is implied by source CI.

ARI-03 remains independent from NW-05. Do not route NW-05 replacement through the Arianet paid Cloud journal or fee flow.

## CRM-02A — behavior evidence (2026-11-27)

Approved scope: [docs/053-CRM-02A-BEHAVIOR.md](docs/053-CRM-02A-BEHAVIOR.md). Count only distinct successfully processed, linked active commercial private Sales Bot message/callback updates after instrumentation; never store message bodies, callback payloads, chat IDs or phone numbers in analytics. Historical lifetime counts remain unknown. Keep existing webhook and contact behavior, canonical settlements and trial activation evidence; no campaign, export, filter builder, Provider calls or new dependency. Code-first deploy must work before the single additive migration; do not roll back recorded evidence destructively. CRM remains root-only, Mary UI first and Livewire 4 native. Future phases require separate approval.

## CRM-01 — root-only read-only Admin CRM (2026-11-27)

[The authoritative scope is `docs/051-CRM-01.md`; the first implementation phase is specified in `docs/052-CRM-01A-MARY-UI-FOUNDATION.md`.](docs/051-CRM-01.md)

- CRM data includes direct member accounts, reseller accounts and downstream customer contact records attached to reseller orders. Resellers are excluded from CRM access, not from the data visible to Super Admin.
- Only users accepted by `SuperAdminTrust` may access CRM. Delegated admins, resellers and members are denied. Recheck access on every Livewire request and in every CRM Application Action.
- CRM-01 is read-only: no account, role, customer-contact, order, financial, wallet or subscription writes; no messages, campaigns, public API, new Provider calls, migration or data backfill.
- The existing DenaGate Live reseller Mini App, its routes, authentication, UI, assets, sales and provider workflows must remain unchanged.
- Reseller downstream customers are currently order-linked records in `sales_service_customer_labels`, not independent customer accounts. Count distinct normalized phones per reseller; show name-only records separately and never claim exact person-level deduplication.
- Attribute reseller sales only from immutable `sales_orders.buyer_category = reseller` snapshots and canonical settled purchase rows. Historical NULL categories remain unknown; never infer them from current roles or discounts. Label the metric as reseller purchases settled with DenaGate, not retail turnover or reseller profit.
- Reuse owning modules' Application Actions and canonical settlement rules. Keep queries, financial rules and authorization out of Livewire/Blade.
- The CRM host is `crm.denagate.ir`; root-only access uses the existing web login and `SuperAdminTrust`. CRM HTTPS/session policy is host-scoped and uses a dedicated host-only session cookie; do not change global `APP_URL` or proxy trust.
- CRM UI standard (operator-approved): Mary UI Blade Kit first, Livewire 4 native interactions (server-side search, filters, sorting and pagination), minimal Tailwind customization; no duplicate native components or new frontend dependencies without approval. Keep business rules and queries in Actions.
- Mary UI is integrated manually with independent `crm.css` and `crm.js` assets. Never run `php artisan mary:install`: it can overwrite `routes/web.php`, reinstall existing dependencies and modify shared `resources/css/app.css`.
- CRM-01A source review and full PHP 8.4/8.5 CI passed in PR #584 (run 45993151960). The CRM shell also rechecks trusted access and the current host on Livewire hydration. Future CRM presenters must preserve this boundary and authorize every data Action. Real deployment and browser acceptance are separate gates.

## Product delivery strategy — normative for DenaGate (2026-11-12)

**Feedback-Driven, Evidence-Based, Incremental Development** is the default **product-improvement strategy**, not an authorization to expand a phase. Start with a concrete customer/operator problem or observed incident; verify the underlying state against current `master`, trusted records and the applicable approved Roadmap. Implement the **smallest independently testable, reversible solution**, reuse existing Application Actions and infrastructure, keep RBAC, financial/provider safety and old behavior, and require PR review and green CI before any authorized merge. After release, distinguish **source tests**, **verified deployment**, **real customer observation** and **aggregated outcome metrics**; capture factual findings and iterate only when the next scope is explicitly approved. Do not build speculative features, dashboards, analytics, background outreach, parallel systems or new dependencies merely to follow this strategy.

**Example (operator-observed, 2026-11-12):** the operator reported a buyer transferred money but did not submit a bank receipt and had no public Telegram username; the Admin-to-Sales Bot reminder flow using the existing numeric private chat was built and repaired in small reviewed PRs, and the operator reported that **one notified customer subsequently submitted a receipt**. This is one real-use observation, **not** an independently audited bank settlement, controlled experiment or quantified conversion improvement. Full release boundaries and future measurement rules: [docs/004-STANDARDS.md](docs/004-STANDARDS.md) and [docs/000-CONTEXT.md](docs/000-CONTEXT.md). This strategy never overrides approval-first, phase gates, no-overengineering or safe Production rollback.

## Deniz Business three ENV quotas — bounded configuration scope (2026-11-10)

Business-only quotas are now mapped to `DENAGATE_AI_BUSINESS_CUSTOMER_REQUESTS_PER_10_MINUTES` (default 20), `DENAGATE_AI_BUSINESS_CUSTOMER_REQUESTS_PER_DAY` (default 80), and `DENAGATE_AI_BUSINESS_GLOBAL_REQUESTS_PER_DAY` (default 200). A current operator request approves making all three configurable without changing any limit by default. Keep these positive and independent of management-group 25/10min and 250/group/day limits. Preserve RateLimiter keys/TTL, one-shot delivery, right checks, handoff and all other bots. Verify active Runflare ENV via `php artisan deniz:business:status`; config cache/deploy refresh is required for new values. Treat earlier fixed-quota and "PR pending" entries below as historical source checkpoints, not future restrictions. See docs/045.

## Deniz Business reliability review — approved change under independent PR (2026-11-10)

The operator approved **4× customer-support capacity only**: 20 AI requests/customer/10 minutes, 80/customer/day and 200 Business-wide/day. Retain manager limits (25/actor/10min and 250/group/day) and existing one-shot Business delivery guards. Add only privacy-safe trace IDs, reason-category logs and Business-vs-management failed-job diagnostics; no raw Telegram IDs, prompts, generated replies, credentials or provider responses. The optional global-capacity ENV override takes precedence: an old explicit 50 must be updated to 200 as a separately controlled Runflare setting after review. No unauthorized merge or claim of production acceptance; see docs/045. Historical 5/20/50 limits below describe the previous merged baseline.

## Deniz AI — merged development baseline (2026-11-09)

The GapGPT foundation, Deniz management-group Bot, Telegram Business support, Admin-only activation switch, scoped customer support prompt, safe Telegram HTML replies and 5× management-group quotas are **implemented on `master` through PR #437**. Do **not** treat old AI-01/AI-02 planning paragraphs as pending implementations. Read the [current implementation contract](docs/045-AI-FOUNDATION-GROUP-ROADMAP.md#current-implementation--authoritative-snapshot-2026-11-09) before changing Deniz.

- Keep management Bot, Admin Bot, Sales Bot and private Business customer routes isolated. AI has no financial/provider/root actions. Preserve live Telegram Business owner and `can_reply` checks, one-shot sends, existing `ai` worker, short-lived per-customer state, human handoff, role authorization, independent Business kill switch and Admin Bot confirmation.
- Current manager limits: **25 AI requests/actor/10 minutes** and **250/group/day**; controls still **10/minute**. Business limits must remain **5/customer/10 minutes, 20/customer/day, 50 total/day**. Never conflate management and Business quotas.
- The Business-only prompt is consultative and confidence-building but bound to verified product facts (eligible 35% reseller discount, retained 900,000-toman initial wallet credit, real DenaGate Live features). No invented income, uptime, instantaneous approval or access to live customer data. Preserve the official `@denaGateBot` CTA, restrained emoji, first-turn AI identity, and safe Telegram HTML formatting.
- [PR #437](https://github.com/DenaSon/skynet/pull/437) source CI and [post-merge master Tests](https://github.com/DenaSon/skynet/actions/runs/42683930764) succeeded. This is not proof of Runflare deployment or real Telegram post-merge acceptance. Changes to code, secrets, Production deployment and newly privileged capabilities require their own approved scope and test evidence.

## Filtering Monitoring Center — normative planning reference (2026-11-07)

**For all future filtering implementation/review:** [docs/043-FILTERING-MONITORING-ROADMAP.md](docs/043-FILTERING-MONITORING-ROADMAP.md) is the approved **four-phase planning contract**, **not** permission to implement any phase. Follow FLT-01 (one additive migration, two small tables, shared incident lifecycle, automatic 24h retention and five-minute pruning) → FLT-02 (Remnawave RX/TX **or** online zero for two valid checks (now two-minute cadence), existing activity baseline, idempotent alerts) → FLT-03 (bounded read-only Iran Check-Host TCP/ASN/city evidence (now ten-minute cadence)) → FLT-04 (Super Admin only, red «فیلترینگ» reply entry, RTL Rich-first status/history/refresh with authorized fallback). Separate explicit authorization and independently reviewed PR/CI are required per phase. The system **must be clean, extensible, scalable, maintainable, secure, testable and minimal**; reuse existing Provisioning adapters, Scheduler, Health, Telegram notification/Rich UI infrastructure. Avoid new services, unnecessary abstractions/packages, hidden fallback defaults, unbounded probes, duplicate incident notifications and scope creep. Active incidents survive automatic 24h cleanup until resolved; no automatic restart, failover, DNS or Provider writes. **Documentation-only changes do not authorize production behavior.**

## Mandatory Telegram Bot API Rich-first UX policy (approved 2026-11-02)

**Binding for all future Admin Bot and Sales Bot UI development, edits and reviews:** [docs/041-ADMIN-TELEGRAM-RICH-UI-ROADMAP.md](docs/041-ADMIN-TELEGRAM-RICH-UI-ROADMAP.md) §3 and [docs/017-TELEGRAM-UX-IDENTITY.md](docs/017-TELEGRAM-UX-IDENTITY.md). For structured user-facing screens (dashboards, details, catalogs, tables, reports, history and status), **Telegram native Rich Message (RTL) is the required primary format**. Reuse existing `InputRichMessage`, `TelegramUi::editRichText`, Nutgram, compact native tables, concise headings, context-specific footer, rich/native button styles and the **same authorized native fallback**. Check official latest Telegram Bot API changelog and the installed SDK before using new capabilities; the current verified baseline is Bot API **10.3** (2026-08-24). Any new long plain-text/HTML structured page needs a documented technical exception and review. Keep simple one-line notices, OTP and necessary media-specific interactions native. This is a **required source review/test rule**, not a claim that CI automatically detects every style violation. Preserve RBAC, all old callbacks, forms, financial/Provider operations, user privacy and existing functions; test Rich and fallback payloads plus iOS/Android visually where possible. No wholesale UI migration or additional dependency is authorized by this standard.

**Four approved independent Admin modernization PR scopes:** ADMIN-UI-01 (stats + sales/people reports), -02 (user details + hide synthetic Telegram email in UI), -03 (wallet/financial *read*), -04 (sales panel requests, notifications and fulfillment *read*). Start ADMIN-UI-01 first; each phase independent with CI and rollback. Never rewrite or migrate the `@accounts.skynet.invalid` rows merely to improve UI.

## DenaGate Live reseller Demo — approved plan, implementation gated (2026-11-02)

**Normative design:** [docs/040-DENAGATE-LIVE-RESELLER-DEMO-ROADMAP.md](docs/040-DENAGATE-LIVE-RESELLER-DEMO-ROADMAP.md). A **separate** read-only `/demo` Mini App is approved for planning, not yet implementation. No `demo` Role, no changes to existing reseller access, wallet, orders, subscriptions, published pricing, current Sales Panel application threshold, role switching, or approval. Demo's operational cards must use labeled fixtures; **live reseller preset prices** must come from the published Sales price records, verified independently of checkout. DEMO-01 shell, DEMO-02 live catalog/Bot CTA, and DEMO-03 real Telegram acceptance are distinct gates; request explicit approval before each implementation PR. Documentation-only approval does not authorize production feature rollout.

## DenaGate Live UI/UX Polish — approved P0 and phase gates (2026-10-31)

**New normative roadmap:** [docs/037-DENAGATE-LIVE-UIUX-POLISH-ROADMAP.md](docs/037-DENAGATE-LIVE-UIUX-POLISH-ROADMAP.md) specifies P0 UI Foundation (10 scoped Tailwind primitives), P1 UX Writing, P2A/P2B Visual Refinement, P3 Interaction, and P4 Telegram Mobile QA. **Only P0 is approved for implementation**; do not start P1–P4 without phase-specific authorization. Preserve all financial/Provider/identity guards and existing functionality; no new UI package, configuration, schema, ENV, or broad architecture rewrite. Each phase gets independent PR, CI, operator testing and rollback.

## Settings-first policy (operator-approved, 2026-10-31)

For **new operator-adjustable application settings**, first reuse the already-installed `spatie/laravel-settings` and existing `settings` repository, rather than introducing a new ENV flag, configuration table, model, package, or per-key schema migration. Follow the canonical decision/implementation checklist in [docs/004-STANDARDS.md](docs/004-STANDARDS.md#application-settings--environment-configuration).

- Use a focused typed `App\Settings\*Settings` class with stable group/property names and the package's read/write API. Examples: admin-controlled welcome text, feature availability, business thresholds, presentation options. Keep the server-side authorization and current business rules in Application Actions; a visible toggle is **not** authorization.
- For a new persisted key, provide an explicit safe initial value, normally through Spatie's native `SettingsMigration` / `$this->migrator->add('group.property', $value)` in the configured settings migration path. Do **not** create an extra Laravel schema table/column migration or hand-write `DB::table('settings')->insert...` merely to introduce a Settings property. Confirm deployment migration discovery/order and existing values.
- Reserve ENV/config for secrets, deployment infrastructure, bootstrap parameters, and explicitly approved global safety/kill switches. Never migrate existing ENV keys or operator data automatically, nor weaken an existing Provider-write gate, without scoped approval.
- For sensitive toggles, start OFF, restrict updates to authorized trusted Super Admins where required, confirm changes, and **fail closed** if settings cannot be read. Recheck the authoritative current value at execution time (including queued jobs); handle package cache freshness deliberately. Prefer Spatie access; any exceptional raw table read needs a documented reason and regression tests.
- **Do not rewrite/delete existing applied migrations** (including the pre-existing welcome-text seed and the 2026-10-31 reseller-status seed) merely to standardize historical code. Apply the new rule prospectively; migration/refactor requires its own approval. Test defaults, missing key, role revocation, replay, queue-worker checks, persistence and safe rollback.

## REN-02 — paid renewals on the *same* subscription (2026-10-21)

Operator-approved phase 2/2 implementation. Every renewal starts from a fresh owner-verified `REN-01` draft for the same managed plan/duration/volume and current published price. Conversion creates a genuine immutable `sales_orders` payable order plus one durable `sales_renewal_orders` mapping to the **existing** source order and provider subscription, in a single SQL transaction. One unsettled/paid renewal per source is resumed on repeat taps, not duplicated. A renewal never adds a `provisioning_order_links` record and never calls UsersController_createUser. A new explicit Sales Bot action starts the existing wallet confirmation or supervised bank receipt flow; both retain the exact Billing journal, uniqueness, owner, review and financial controls. Fulfillment outbox event ends in `:renew` and the existing queued provider job routes it to `FulfillPaidRenewalOrder`, not the CREATE handler. Recovery dispatch checks this mapping. The existing FulfillPaidPlanOrder rejects renewal orders defensively.

Worker re-verifies immutable paid/settled journal and source subscription mapping, original Squad and `NO_RESET` status and uses a GET snapshot. Absolute target expiration is `max(current provider expiry, current time) + purchased days`, capped by existing expiry validation. Bounded plans increase the existing *total cap* by purchased GB, without losing unused quota or resetting consumed traffic. Unlimited time plans retain cap 0. The frozen target tuple is persisted **before** the only authenticated provider PATCH; lifecycle reserves `renewal` as one idempotent operation, checks original remote identity marker, and validates the returned status/expiry/quota. Any ambiguous outcome enters `needs_review` and is never automatically retried; operator-only reconciliation uses provider GET and the frozen targets. After a verified completion, the same subscription mapping is preserved and a single durable owner-scoped Sales notification is queued. Payment alone is never presented as a completed renewal.

**Rollout guard:** `SALES_RENEWAL_ENABLED=false` by default, even when other Sales/RW flags are on. The REN-01 preview remains available, but **no payable renewal is created or bank/wallet payment accepted** until the operator explicitly enables this flag after verifying a controlled real Remnawave UPDATE, reset/expired/limited semantics, real Telegram and bank/Wallet E2E, migrations, worker/Scheduler health, rollback and provider-write authorization. No Production ENV, bank transfer, wallet posting or live provider write has been performed by this source PR. Existing payment/provider flags, routing, users, references and credentials are unchanged. CI fake HTTP is not real Provider acceptance.

## SUB-ALERT-01 — subscription warning delivery (2026-10-21)

[PR #168](https://github.com/DenaSon/skynet/pull/168) implements a narrowly scoped provider GET-only monitor for the three requested private Sales alerts: 24h and 1h before expiration, and remaining quota strictly under 350 MiB. The monitor uses existing local paid-order/provider reference ownership, active buyers and positively started Sales contacts; do not infer live subscription status from local 'active'. Reuse the existing durable `telegram_notification_deliveries` delivery/worker, not a parallel notification transport. New additive `subscription_alert_states` records quota-generation observation only; expiry event keys use the actual UTC expiry instant. Delivery always refreshes remote and owner/status. No RW mutations, financial change or new dependencies. Scheduled `sales:subscriptions:alerts` every five minutes, gated by existing Sales and Telegram notifications settings. PR #168 required [CI](https://github.com/DenaSon/skynet/actions/runs/39655374868) passed PHP 8.4/8.5 (743 tests each), PHPStan/Pint and disposable MySQL. Real Telegram/Remnawave delivery acceptance remains pending and separate. No real customer traffic or Production ENV operation authorized by this documentation checkpoint.

## Latest merged prelaunch checkpoint — 2026-10-21

PATCH-01 ([#165](https://github.com/DenaSon/skynet/pull/165), `df275eef`) and PATCH-02 ([#166](https://github.com/DenaSon/skynet/pull/166), `e3b1623f`) are merged into `master`; their source/CI scope is complete. Latest [master CI](https://github.com/DenaSon/skynet/actions/runs/39647346184) passed PHP 8.4/8.5, PHPStan/Pint and disposable MySQL/Redis checks; PATCH-02 has 735 tests / 4,724 assertions per PHP version. Preserve current locking wallet reads, pre-payment managed-plan readiness, immutable plan/Squad checks, pre-create holds/root notices, configured async Redis/database provider jobs and guarded bank/customer-wallet enqueue recovery. Never replay a reserved/uncertain CREATE or turn a wallet recovery into another debit. Existing queued database payloads remain valid and require their original worker when draining.

Current handoff is post-deploy worker/scheduler, legacy backlog and controlled activation/delivery acceptance in [docs/000](docs/000-CONTEXT.md) and [queue operations](docs/021-MB05A-NOTIFICATION-OPERATIONS.md); these live checks are not established by CI. Expiry/90%-quota alerts are still separate, unimplemented work. Older phase-only scope/rollout paragraphs below are historical where superseded by this checkpoint and subsequent explicit operator instructions. No production ENV, financial or provider operation is authorized by a documentation-only update.

**Latest operator override (2026-10-21, MVP prelaunch):** For the existing one-decision sales receipt → Remnawave activation flow, `SALES_ONE_CLICK_BANK_REVIEW_ENABLED`, `SALES_AUTO_FULFILLMENT_ENABLED`, `REMNAWAVE_WRITES_ENABLED` and `REMNAWAVE_SQUAD_BINDINGS_LIVE_VERIFIED` now **default true when ENV keys are absent**. This explicit authorization supersedes older default-OFF instructions for these four keys only. Existing explicit ENV `false` still wins and must be changed through the deployment environment if the operator wants activation. RW writes is a GLOBAL Admin Node/Host/subscription permission: explain and preserve RBAC, real plan/Squad binding validation, immutable order, verified bank transfer attestation, ledger idempotency, no blind retries and rollback. Never change live ENV, secrets, bank records or RW entities in a GitHub-only code PR. Sales Bot and notifications switches, bank manual receipt gate and all other defaults remain unchanged. Source CI is not proof of production activation. See [docs/026](docs/026-SALES-UX-ROADMAP.md).\n\n**CLOSE-01 authorized by operator 2026-10-21:** Only the optimized final bank receipt Approve/Reject callback flow may remain in Admin Bot. Retire obsolete `/bankconfirm`, `bank:choose`, `bank:apply` and ordinary manual CREATE confirmation; preserve exceptional read-only provider reconciliation. Do not commit approved money unless automatic fulfillment and customer notices are ready; maintain the financial ledger, real-bank manual attestation, root RBAC, one-create idempotency, default-OFF sensitive flags and owner-only Sales activation link. **No Production flag changes or actual bank/RW testing without separate approval.** Source/CI and real E2E acceptance are separate. See [docs/026](docs/026-SALES-UX-ROADMAP.md). Existing older UXR execution notes below are historical checkpoints.\n\n# ParsaGate — Agent Instructions


**UXR-05 approved execution — 2026-10-21:** The operator authorized the final UX phase #121. Use the official Remnawave Subscription Page, not a new Laravel customer dashboard. Scope is only a default-disabled, exact-host-validated **private** Sales Bot handoff using the pre-existing owner/active provider subscription link Action, plus a read-only deployment/branding runbook [docs/027](docs/027-UXR05-SUBSCRIPTION-PAGE-RUNBOOK.md). Preserve #119 activation messaging and client subscription URLs. Actual DNS/TLS, panel API token, `SUB_PUBLIC_DOMAIN`, Docker/proxy/branding and real provider operations require separately authorized and verified infrastructure work. CI passing is not live page acceptance. The earlier “UXR-05 out of scope” paragraph above is historical for UXR-04 and is superseded **only for UXR-05 source integration** by this checkpoint.


**Current authorized scope — 2026-10-21:** UXR-01/02/03 are merged in PRs #128/#129/#130–#132; UXR-03 source/CI passed, but all sensitive real-bank/Telegram/RW live acceptance and default-OFF rollout gates remain pending. The operator has now authorized **UXR-04 only** per [docs/026](docs/026-SALES-UX-ROADMAP.md): own account summary, correct paid-order and linked-service counts, reseller-only wallet, service list/detail/connection/help/support with escaped Persian UX and full owner checks. UXR-05 remains out of scope. The provisioning table does not store verified remote expiry; do not fabricate expired counts or treat local active state as live provider status. Preserve the Admin/Sales bot separation, all finance/provider guards, legacy routes, and use DenaGate in changed customer UI. Every master merge auto-deploys; default financial/provider flags remain unchanged. Source/CI vs real Telegram/RW acceptance must be recorded separately.

**EPIC-SB (approved 2026-10-17):** Follow [docs/025](docs/025-SALES-BOT-ROADMAP.md). SB-01 adds only an isolated Sales Bot identity/navigation entry, without any checkout, money, provider writes, public activation or Admin route removal. Source/CI and live Telegram acceptance are distinct.

**Latest operator staging/plan checkpoint (2026-10-16):** Remnawave 3.4.4 staging is live and read-only API + scoped direct test-user CRUD were operator-verified; RW-03 remains partial (no Node, no live Laravel idempotency); next **planning-only** Admin Bot scope is SRO-01–03 / MB-05B-live P0 server overview. See [docs/024](docs/024-REMNAWAVE-LIVE-CHECKPOINT-ADMIN-READ-PLAN.md). All older 'server unavailable' text reflects its original date. Keep provider writes OFF, root-only/private UI, Sales OFF; this update does not authorize production flags or code.\n\n
ParsaGate is a Laravel 13 application being developed as a **modular monolith**.

## Approved execution roadmap — Multi-Bot foundations while Remnawave staging is unavailable

**Next work is governed by [docs/018-REMNAWAVE-STAGING-MULTIBOT-ROADMAP.md](docs/018-REMNAWAVE-STAGING-MULTIBOT-ROADMAP.md), updated 2026-10-15.** The MB-01 architecture/route inventory was accepted in [docs/019](docs/019-MB01-TELEGRAM-ROUTE-INVENTORY.md) and [ADR 0009](docs/adr/0009-dual-telegram-bot-boundaries.md), accepted as documentation-only via [PR #52](https://github.com/DenaSon/skynet/pull/52) and PHP 8.4/8.5 CI. **MB-02 MERGED on `master` via PR #53 (`213458f`); PHP 8.4/8.5 and disposable MySQL migration CI green; real Production schema migration and Telegram smoke remain unverified**; MB-03 router isolation is merged via PR #55 (`e8a780b`; PHP 8.4/8.5/MySQL CI green; live Telegram smoke pending), preserving 113 original routes through the old token, while Sales remains an OFF technical shell with no Admin handlers. **MB-04 MERGED via PR #56 (`8da5e13`)**: verified active Admin/Root starts at dedicated Admin home; buyer/reseller navigation is hidden only in that home, not removed from the original token's legacy routes. All callbacks, permissions, forms, copied examples, linked nonadmin users, live DB and webhook remain until a separately approved cutover; CI and real Telegram smoke must be tracked separately. **MB-05A MERGED PR #57 (`580c64a`)** adds a default-OFF, DB-backed notification outbox for bank receipt/review, retriable delivery and bounded cross-token media bridge; do not claim real BotFather delivery from HTTP fakes. Follow [MB-05A runbook](docs/021-MB05A-NOTIFICATION-OPERATIONS.md). **MB-05B OFFLINE MERGED via PR #58 (`480f2a9`)** introduces root-authorized, fail-closed Admin read DTOs and a plan-revision Squad guard with separate real-panel verification flags OFF by default; live panel status is NOT verified. [Split acceptance matrix](docs/022-MB05B-OFFLINE-READINESS.md). **MB-06A code/CI checkpoint PR #59:** role/route parity, privacy-safe `telegram:ops:status`, bounded 429 retry, disposable MySQL MB-05A/B upgrade/rollback smoke. **Operator Production checkpoint 2026-10-16**: 23 migrations reported `Ran`; six read-only Super Admin areas and receipt-list callback navigation passed; `www` database queue worker observed and Runflare Cron execution operator-confirmed; PHP 8.4/8.5 + MySQL [post-merge CI green](https://github.com/DenaSon/skynet/actions/runs/38871578375). **Operator additionally reported live Telegram role smoke passing for Member/Reseller/ordinary Admin/Super Admin on 2026-10-16; current `master` `56e3826` CI is green. Subsequent operator-confirmed 5/5 live Admin/Reseller revocation checks passed without `/start` and with no new Telegram processing errors. Full MB-06A sign-off remains open** for any unrecorded route-level checks and observed Production job completion; [acceptance runbook](docs/023-MB06A-RELEASE-VERIFICATION.md). Do not conflate this with MB-06B, public Sales Bot, real Remnawave or legacy NVL Core. RW-01–03 remain blocked by missing Remnawave staging; no real provider/sales activation. One Laravel/backend/DB, shared authorized Actions; no unnecessary abstractions. Every `master` merge auto-deploys: keep future code additive, guarded, tested and rollback-safe, provider writes OFF.

## Mandatory Telegram UI/UX identity

**Brand naming (updated 2026-10-20):** DenaGate is the public-facing product name in new/changed Telegram UI. Older ParsaGate messages are migrated only within the approved feature scope; do not perform a broad rebrand. Preserve technical identifiers (repository name, existing stored references, provider ownership markers, DB names, URLs and webhook contracts) to prevent regressions. Production `APP_NAME` and BotFather profiles require independent operator updates.

**Permanent UI baseline (operator-approved 2026-10-21, all Telegram surfaces):** For every new or touched Admin/Sales/legacy Telegram screen, apply the semantic native Telegram button styles (green `success` for positive actions, blue `primary` for the clear main action where helpful, red `danger` only for destructive/reject actions), with meaningful concise emoji and uncluttered Persian copy. Use Nutgram's supported native HTML formatting: selective `<b>` for titles, prices and decisive values; brief `<blockquote>` for optional guidance; escaped `<code>` plus `CopyTextButton` for copyable identifiers/examples. Respect spacing, legible button labels, contextual Back/Cancel and proper Reply-vs-Inline responsibilities. Never rely on color alone to convey status or invent arbitrary/custom button colors; do not add unnecessary dependencies or change existing access/business rules. Apply proportionately, not indiscriminately. The full normative checklist is in [docs/017](docs/017-TELEGRAM-UX-IDENTITY.md); PR #139 proves a Sales-only source example, not real-client support in every Telegram version.

Read [docs/017-TELEGRAM-UX-IDENTITY.md](docs/017-TELEGRAM-UX-IDENTITY.md) BEFORE any Telegram presenter/menu/form/message change. The user requires extremely simple Persian UX even for Super Admin; do not expose developer vocabulary, milestones, implementation notes or framework names in Telegram UI. Use native CopyTextButton and escaped HTML code for user-editable examples. Preserve all Actions, legacy callbacks/commands, security guards, and financial/provisioning boundaries. Use guided forms with a fast-entry fallback. Test copy text, cancel/back, role revocation and original commands on PHP 8.4/8.5. Keep the normative identity document current for future development.

## Current tooling
- PHP 8.4.1+, Laravel 13, Pest 5, Larastan 3, Laravel Pint.
- Check with `php artisan test`, `vendor/bin/phpstan analyse --no-progress`, `vendor/bin/pint --test` (or `composer quality`).
- Never commit local Composer mirror URLs to `composer.lock`; lock files must install on GitHub-hosted CI.

## Start here
1. Read `docs/000-CONTEXT.md` before changing code.
2. Read the relevant architecture/module/roadmap documents.
3. Inspect the actual code, merged PRs, issues, migrations and most recent CI; documentation never overrides observed behavior.
4. **Current checkpoint (2026-10-13):** F11-CATALOG-01 root-only /products, F09 legacy duration tariff management, cache one-shot previews and Sales append-only audits are delivered via [PR #47](https://github.com/DenaSon/skynet/pull/47) (PHP 8.4/8.5 CI green, 313 tests/1979 assertions; Telegram smoke pending). No existing product/order data is deleted.  F11-B1.1 plan catalog (#37) and **F11-B1.2 managed pricing** ([PR #39](https://github.com/DenaSon/skynet/pull/39)) are merged on `master`; B1.2 squash `027c83c95a3d0bcf89f7ad8682c5a654d5c0e924`, [master CI 38245902790](https://github.com/DenaSon/skynet/actions/runs/38245902790) green (PHP 8.4/8.5 Pest/PHPStan/Pint). NEW plans are **read-only quotes**, not purchasable: B1.4 Nutgram management ([PR #44](https://github.com/DenaSon/skynet/pull/44)) is completed independently of Remnawave; B1.5 read-only preset discovery ([PR #45](https://github.com/DenaSon/skynet/pull/45), CI green) follows B1.4; B1.6 reseller-only builder preview implemented in [PR #46](https://github.com/DenaSon/skynet/pull/46), PHP 8.4/8.5 CI green (305 tests/1898 assertions); live Telegram smoke remains unverified. B1.3 Squad mapping and guarded checkout still gate activation. F09 checkout unchanged, all financial and provider write gates remain OFF. No bank/Telegram/Remnawave E2E or production DB contention tests; production already has real operator identities; never perform destructive migration resets.
5. Make the smallest change that solves the current task, and add or update tests.
6. Update at least one relevant document in the **same PR** as any meaningful development change.

## Identity reminder
- The first Identity slice uses session + CSRF, no public registration or seeded admin credentials.
- See `docs/003-MODULES.md` and ADR 0003 before modifying user roles, access checks, or auth routes.
- Preserve last-active-admin and active-user session guards in tests.

## Telegram OIDC identity boundary (2026-11-28)

- Reuse the existing Identity module and `telegram_accounts`; do not create a parallel user/identity store or registration flow.
- CRM is the first consumer. Enforce Telegram OIDC only on the CRM host and preserve ordinary web login on other hosts.
- Use Telegram Authorization Code + PKCE, one-time state, nonce, server-side token exchange, JWKS signature verification, and explicit issuer/audience/expiry checks.
- Match the verified Telegram profile `id` claim to the existing `telegram_accounts.telegram_user_id`; do not use `sub` for that mapping.
- OIDC Client ID/Secret are separate from the Bot API token. Do not change bot tokens, webhooks, Nutgram, reseller bot auth, or Live Mini App `initData` validation.
- Never grant roles or create/link accounts from an OIDC login. Preserve `SuperAdminTrust` and recheck CRM access on every Livewire request.
- No new database migration. Keep the approved `firebase/php-jwt` dependency limited to JWK/JWT verification.

## Telegram-first presenter (F4)
- Telegram handlers live in `app/Interfaces/Telegram` and may call approved Identity/Application actions; never import Identity/Infrastructure models or bypass role checks.
- Only the documented webhook route can run Nutgram in HTTP; verify its independent secret before processing any update.
- Private Telegram ID and single-use link tokens are the only approved identity join in F4.
- Livewire 4 + Mary UI for the root-only read-only Admin CRM is specified under [CRM-01](docs/051-CRM-01.md); CRM-01A foundation is implemented and source-validated in PR #584. Reseller accounts and their downstream customer records are visible to Super Admin only; the reseller Mini App stays isolated and unchanged. Public REST APIs remain deferred.
- See ADR 0004 and `docs/006-TELEGRAM-OPERATIONS.md` before Telegram changes.

## Fixed boundaries
- One Laravel application, one deployment unit, and one primary database.
- Modules are organized under `app/Modules/<Module>/`, registered explicitly in `bootstrap/providers.php`.
- Keep domain/application logic independent of HTTP, Livewire, and Telegram interfaces.
- Avoid unnecessary repositories, interfaces, events, or package dependencies.
- **Remnawave is selected as the external subscription panel API**, pinned to OpenAPI v3.4.4; F10-A/B/C/D are merged. The ParsaGate transport/network-control-plane architecture (SSH/WireGuard/Core/Edge/agents/tunnels) is **not** selected by this Remnawave decision. Do not invent those implementations without a separate architectural decision.
- Do not copy the existing Python NVL bot architecture into this foundation.

## Before declaring a task complete
- Run applicable tests / formatters when an execution environment is available. Otherwise say explicitly that they were not run.
- Check module boundaries and security implications.
- Update `docs/000-CONTEXT.md` for status changes; update `docs/002-ARCHITECTURE.md`, `docs/003-MODULES.md`, and/or an ADR for architectural changes.
- Keep `docs/005-ROADMAP.md` consistent with implemented work.
- Record proposed decisions as proposed, never implemented.
- Prefer PRs into `master`; do not make undocumented direct changes to `master`.

See `docs/004-STANDARDS.md` for coding and documentation conventions.

## RBAC foundation (F5)
- Model user roles with Spatie (web guard) instead of `UserRole` enum or a `users.role` column.
- Only explicitly enrolled, active and linked allowlisted Telegram IDs may be trusted Super Admins; never grant root via ENV alone.
- Gate checks are not optional for transport adapters; actions must enforce privilege checks too.
- Protect Super Admin from untrusted HTTP assignment, deactivation and revocation. Security/audit regressions require tests.
- See ADR 0005 and `docs/007-RBAC-OPERATIONS.md`.

## Telegram navigation (F06-A)
- Keep all Telegram keyboard content in the lightweight `MenuRenderer`; handlers authenticate per request and do not cache access decisions.
- Admin and role navigation are authorization-gated even when stale/forged callback data is received.
- Settings, Users and Roles screens in F06-A are explicitly read-only placeholders, not implementations of future domain features.
- Do not add a generic settings table, referral model, privileged enrollment or server command to F06-A.

## F06-B Telegram management
- Keep user list/detail/search/active-state business rules inside Identity Application Actions; Telegram only renders and handles short-lived confirmation UX.
- Do not weaken Super Admin, peer-admin or self-deactivation protections from F05. Audit mutations, require fresh permissions and reject stale requested state.
- Reuse `BrowseUsers` / `ChangeUserStatus` for future Livewire; no new public REST endpoint or generic framework.

## F06-C Telegram role management
- All RBAC reads and writes belong to Identity Application Actions with fresh trusted-Super-Admin authorization. Telegram handlers must not touch Spatie models directly.
- Never expose `super-admin` enrollment/revocation or built-in system-role permission edits in Telegram. Maintain F5 guardrails for peer accounts and the final remaining role.
- Every Telegram RBAC mutation must have a one-time, per-actor cache confirmation, a current DB state check, and an Identity audit event. All handlers remain private-chat-only.
- New permissions are code-defined, not created from untrusted Telegram text. No generic settings/referral/server domain additions in F06-C.

## F07 onboarding/referral boundaries
- Public join: deliberate private-chat consent plus deploy flag, then Identity `member` only. Do not intercept or auto-link existing administrator accounts; protect disabled accounts.
- Onboarding orchestrates Identity/Referral Application use cases in a transaction. Telegram adapter owns only UI and short-lived deep-link state; do not reach into database models there.
- Referral ownership is immutable and attributed only when a **new** member is created; no income/financial reward records at this phase.
- Keep automated CI and E2E verification before production public rollout.

## F08 finance safety
- Billing owns wallet/topup/ledger. No balance column on User; integer rials only. Always post balanced journals in a DB transaction, with globally unique verified bank transfer reference and journal idempotency key.
- Finance operator authority is a **trusted Super Admin**, not an ordinary admin. A reseller can read/request only their own account. Typed transfer proof is not bank confirmation.
- Existing referral, Identity, Sales and Provisioning must not be coupled to Billing infrastructure. No refunds, rewards, payouts or payment gateway. F11-A1 adds an **internal-only, default-disabled** wallet debit + Sales settlement; it is not wired to Telegram/HTTP and must remain disabled until independent bank verification, production DB concurrency and live E2E gates.
- Banking integration, manual verification and live Telegram E2E have not happened merely because feature tests passed. Leave `BILLING_TOPUPS_ENABLED=false` in production until signed off.

## F09-A product catalog and pricing
- Only two Sales catalog tables and DTO-driven, read-only active-buyer quotes; no order, money transfer, provisioning or Telegram purchase UI yet.
- Accept global 1–100 **integer** GB and durations 15/30/60/90 only. Price in bounded integer rials: base + (GB × per-GB); 5% off the **same** rate for active reseller role (0% setting permitted).
- Never seed fake selling prices; configure via operator-only Artisan, no unauthenticated HTTP/Telegram price mutations. Recalculate & snapshot upon F09-C order creation.
- Remnawave is the selected future F10 Provider; do not put API fields, server identifiers or node settings into F09 catalog tables.

## F09-B UI scope
- Keep ShopUi thin: consume F09-A Catalog/Quote Actions, no Eloquent imports, no mutable price logic or Sales DB writes in Telegram.
- Show real calculated price on the **first buying screen**, plus each preset volume and custom preview. Validate the actor/product/rate/volume live even for forged or stale callbacks.
- Pending custom volume is a ten-minute, private-chat, per-user UX context only, never a quote lock. Sanitize plaintext, normalize Persian/Arabic numerals, and never create orders or charge wallets in F09-B.

## F09-C orders and recheck
- Order creation is a Sales Application Action, not a Telegram Eloquent write. Use the buyer-bound opaque checkout token only as a pointer to the immutable quote presented; re-price with `CalculateQuote` under a transaction and reject stale prices or changed permissions.
- Store a DB-unique idempotency key per order; double-click/retry returns the same buyer-owned order, never a second charge or second order. No order row is proof of payment.
- Orders start `pending_payment`, with immutable public/discount/final amounts and volume/duration snapshot. Never call Billing or Remnawave in F09-C. Read owner-scoped only; tests must cover cross-user access and old callback replays.

## F10-D/E provider safety and F11 handoff (current)
- **Merged:** PR #19 catalog/client (218 operations), #20 read-only discovery, #21 node API and telemetry, #23 typed Users/Subscriptions plus SQL-reserved lifecycle. No Remnawave live E2E. Refer to `docs/000-CONTEXT.md` for exact verified checkpoint.
- Provider `Infrastructure/Remnawave` is a transport/DTO implementation, **not an authorization layer**. Telegram/Web never call it directly. The lifecycle `subscription(reference)` method checks local provider mapping but **does not check Identity/Sales order ownership**.
- `REMNAWAVE_WRITES_ENABLED=false` by default. F11-A1 and F11-A2 provide default-disabled financial settlement actions and a pending outbox, but neither Telegram checkout nor an outbox consumer performs Remnawave provider creation. A wallet top-up alone is never a service purchase.
- Every create checks the requested Internal Squad set against provider response; reject associative UUID arrays before a write. Protect subscription URLs like bearer tokens; no links in list DTOs or logs. Keep failed/ambiguous writes in `reserved`/`needs_review` until read-only reconciliation; never replay them blindly.
- **Next:** F11-B1 product/plan-to-Internal-Squad mapping, then F11-B2 safe outbox claim/dispatch and reconciliation, followed by isolated staging E2E. Preserve default-disabled finance and remote-write gates.
- Do not implement broad payment/admin write interfaces or grant reseller cross-account access by role alone. Preserve Identity fresh checks, Sales order ownership, one-use root confirmation and audit in all new Application actions. Full PHP 8.4/8.5 CI required before merge.

## F11-B0 — financial boundary (current checkpoint)

- **No production/customer data exist** as of this development phase. For F11-B0, modify baseline migrations, not data-preserving rename migrations. Initialize a fresh disposable development DB; do **not** apply a destructive migration to any DB containing real data.
- Financial source of truth is **one** Billing journal/postings pair (`billing_journals`, `billing_postings`) for F08 top-ups, F11-A1 wallet purchases and F11-A2 direct bank sales. Direct journals have null wallet and `kind=direct_bank_sale`; all money is integer rials. There is NO separate Sales postings table.
- Sales owns order/claim/settlement reference, audit and pending outbox, but never queries `billing_*` raw tables. Use `Billing/Application/{ClaimVerifiedBankReference,RecordDirectBankPayment,VerifyWalletOrderDebit}`; preserve shared DB atomicity and real Super Admin bank evidence verification.
- See `docs/adr/0008-unified-billing-ledger.md`, `docs/003-MODULES.md` and test coverage. No payment or Remnawave feature flag is enabled by this refactor.

## F11-B1.1 merged on master (#37)

Dynamic Sales plan catalog (volume/time/hybrid, preset/reseller builder, audience, bounds, statuses) is separate from existing F09 pricing/checkout. `ManagePlans` requires fresh allowlisted Super Admin authorization, revision checks, per-root hashed single-use confirmation and mutation audit. `ListVisiblePlans` is read-only and buyer-scoped; **no new plan is purchasable** before B1.2/B1.3. The future `sales_orders.plan_id` FK is nullable and restricts deletion. No bank/Remnawave flags, HTTP/Telegram UI or old pricing behavior change. Merged via [PR #37](https://github.com/DenaSon/skynet/pull/37), squash SHA `c3d52c81c45eb641efd1f744eecd58d98ab5790f`, CI PHP 8.4/8.5 tests, Larastan/Pint green. See `docs/015-SALES-PLAN-CATALOG.md`.

## F11-B1.2 — Managed plan pricing (merged #39)

- Pricing is exclusively Sales-owned under `sales_plan_prices`, `sales_plan_price_confirmations` and `sales_plan_price_audits`, one price rule per B1.1 plan; plan and price each have independent optimistic revisions.
- `ManagePlanPricing` is root-only; create/edit always resets pricing to **draft**, and publish/unpublish requires trusted Super Admin + actor-bound hashed one-use three-minute confirmation. No hidden live repricing of active quotes.
- `CalculatePlanQuote` is read-only and freshly buyer/role/visibility/plan/price authorized; fixed price applies to presets, formula = base + GB × per-GB + days × per-day. Time plans are unlimited (`trafficGb=null`), volume plans do not charge per day. Prices and discount are integer rials, capped, optional minimum-sell floor; one per-plan reseller discount **replaces**, never stacks with, F09's discount.
- `PlanPriceQuote` is an immutable buyer+plan+price-revision snapshot. `RevalidatePlanQuote` rejects changed buyer/role/plan/price/amount. **No B1.2 order creation, wallet/bank transaction, Nutgram route, or provider write.** Existing F09 checkout is unaffected. Plan checkout waits for B1.3 binding and an explicit guarded action. See `docs/016-SALES-PLAN-PRICING.md`.

## GitHub branch hygiene

A narrowly scoped GitHub Actions workflow (`.github/workflows/prune-merged-branches.yml`) deletes **only branch refs backed by a merged same-repository PR into `master`** when the ref still points to its merged PR head. It must never delete `master`, open/unmerged PR branches, or refs with new commits after review. The sole SHA-pinned historical exception is `docs/f11-a1-merged-checkpoint` (PR #31), whose additional doc changes were reconciled through merged PR #32. Workflow uses `contents: write` and `pull-requests: read` exclusively for branch hygiene; audit the run before declaring cleanup. This does not change runtime code or deployment.
