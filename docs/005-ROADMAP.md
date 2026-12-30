## TRAFFIC-01 — Extra volume quotation (2026-12-30; operator-approved source candidate)

[Three-phase scope](074-TRAFFIC-ADDON-ROADMAP.md): only TRAFFIC-01 is approved now. Add default-unconfigured root-managed per-GB tariff and non-payable owner-verified quote, using current published plan discount. No customer entry point, payment, orders or Provider mutation; TRAFFIC-02 and TRAFFIC-03 require separate approval. CI and live acceptance remain separate.

## YALDA-03 — seasonal reseller Home (2026-12-21; operator-approved source candidate)

[Scoped presentation change](072-YALDA-2026.md): show Yalda copy and discounted Buy label only during the existing window with current 50% buyer-quoted preset tariffs. Preserve all navigation and financial behavior; expiry restores presentation, not pricing. Live Telegram acceptance remains separate.

## YALDA-02 — CRM messaging (2026-12-21; operator-approved)

Implement only the [approved CRM scope](072-YALDA-2026.md): member/referral and reseller/recharge templates, reseller-only recipient scope, existing preview and explicit delivery confirmation. Operator manages tariffs and manual extra credit separately; no automated financial operation or live send in source work.

## CHANNEL — official channel announcements and tutorials (2026-12-21; operator-approved)

[Approved three-phase scope](070-OFFICIAL-CHANNEL-ANNOUNCEMENTS.md): CHANNEL-01 connection and intake (merged #810; live channel acceptance pending); CHANNEL-02 Sales UI (candidate); CHANNEL-03 legacy announcement and reseller-send retirement while retaining CRM campaigns. Each phase requires independent review and approval.

## Sales trial activation recovery — phase 2 (2026-12-19; operator-approved)

Apply the [phase 2 contract](030-TRIAL-PLAN.md#sales-trial-recovery--phase-2-2026-12-19-operator-approved): recover only verified local completion gaps, retain uncertain CREATE quarantine, preserve status access during read outages and deliver the owned link/QR automatically through the existing notification outbox. Existing bounded delivery retry and manual retrieval remain. No new schema, dependency, Provider write or financial changes; CI and real Telegram acceptance are separate.

## Sales trial activation recovery — phase 1 (2026-12-19; operator-approved)

Recover the existing owner-bound native Contact and masked confirmation without restarting intake or extending the current five-minute stage TTL; ordinary navigation retires Contact but not verified confirmation, explicit cancellation retires both. Reuse the existing per-user lock and durable SQL reservation, safe duplicate status, scheduler dispatch recovery and privacy-safe delivery diagnostics. No provider write changes, new package, schema or quota changes. Source regression/CI and real Telegram acceptance are distinct. Phase 2 (activation/link delivery and status reliability) is separate.

## Frontend dependency maintenance — PR 5 (2026-12-19; operator-approved)

Update the approved front-end packages and commit a real npm-generated lock; use npm ci in CI and local setup, retain ignored install scripts, do not change application/CSS or Composer dependency versions. Acceptance: portable registry URLs and integrity, zero npm advisories at audit time, successful clean install and asset build, existing JavaScript and PHP/CI checks. Verify CRM/Mini App appearance and runtime after deployment; revert this PR to roll back the lock, manifest and CI install command.

## Development tool maintenance — PR 4 (2026-12-19; operator-approved)

Update Larastan 3.15.0 / PHPStan 2.3.5, Pail 1.3.0, PAO 1.1.6 / agent-detector 2.0.5 and Pint 1.33.0 only. Keep all production packages, Pest, Collision, AI, Nutgram, app code and CI unchanged. Latest Larastan/PHPStan and shared-runtime-dependent Pest/Collision upgrades are deferred pending separate review. Acceptance: locked audit, Composer validation/platform, full tests and MySQL/Redis CI, PHPStan and Pint; PHP 8.5 runs on its existing scheduled/manual workflow unless explicitly waived by operator. No production acceptance claim before deployment verification.

## Infrastructure dependency maintenance (2026-12-19; operator-approved)

Second phase after core security maintenance: update Spatie Permission 8.6.5, Health 1.42.3, Settings 3.10.3 and Tinker 3.2.0 only. Preserve all authorization and persisted settings, health registrations, package configuration and database schema. No Nutgram or other package upgrades. Acceptance: Composer validation/platform check/locked audit, Tinker smoke, complete PHP 8.4 and PHP 8.5 suites, PHPStan/Pint, MySQL/Redis migration and regressions, frontend checks. Merge only after core security PR acceptance and fresh CI against current master; deployment and actual acceptance separate.

## Core dependency security maintenance (2026-12-19; operator-approved)

Scope: Laravel 13.48.0, Livewire 4.4.13, firebase/php-jwt 7.3.1, Pint 1.32.2 (explicit security approval), and security-fixed indirect dependencies required for this core update only. Keep Nutgram 4 and its Laravel integration, other direct packages, business logic, migrations and workflows unchanged. Acceptance: locked audit with no advisories, Composer validation and PHP platform compatibility, full PHP 8.4 and 8.5 suites, PHPStan, Pint, MySQL/Redis smoke and frontend production build. Validate CRM OIDC/session/RBAC and Mini App after deploy, refresh previously open Livewire pages, and keep the previous lock deployable. Later dependency phases separately approved.

## Sales service directory follow-up — nine-row local pages and named buttons (2026-12-18; operator-approved)

Apply the [Telegram UX contract](017-TELEGRAM-UX-IDENTITY.md#sales-service-directory--named-buttons-and-nine-row-pages-2026-12-18-operator-approved) to Sales Bot service lists and customer search only. Keep the existing six-service live health budget and independent pagination unchanged. No database or Provider change; source CI and live device acceptance remain separate.

## UX-09 — purchase history navigation (2026-12-18; operator-approved)

Final phase of the UX-06–09 improvement sequence: replace the Sales Bot's ten-order total cap with bounded ten-row owner-scoped keyset pages and receipt-aware status filters. Retain the current plan purchase/renewal visibility policy, existing detail/payment authorization and all actions. Verify more than twenty owned orders, interleaved foreign rows, first/middle/last and filtered reverse navigation, latest receipt transitions, older protected receipt and renewal visibility, abandoned-order exclusions, native fallback and no financial or Provider writes. Existing Mini App and Admin lists remain unchanged. Source CI, merge, deployment and device acceptance are distinct gates.

## UX-08 — reseller service follow-up (2026-12-18; operator-approved)

Improve the existing Sales Bot bounded health view only: reseller directory shortcut on the same cursor, priority display of verified 72-hour expiry and actionable results within the checked page, previous/next and explicit same-page recheck/back. Reuse the optional owner-scoped reverse cursor from UX-07; keep existing read cap, remote ownership/identity checks, counts and thresholds. No automatic checks from the directory, off-page scan, scheduler, provider write, financial action or dependency/schema changes. Verify priority order and remaining time, current cursor details/back, explicit retry, unchanged member access, same-snapshot native fallback and exactly bounded GETs. Source CI and actual device acceptance separate. UX-09 remains a separate phase.

## UX-07 — reseller service directory (2026-12-18; operator-approved)

Compact Rich RTL directory and HTML fallback, six owned services per page, previous/next cursor navigation and direct customer search. Preserve existing status semantics, actions and callbacks; no new Provider requests, writes, dependency, migration or finance changes. Verify three-page traversal with interleaved foreign rows, empty/stale cursor, escaping, repeated labels, Rich transport fallback and unchanged member behavior. CI and live device acceptance remain separate. UX-08 (service health entry and presentation) and UX-09 (purchase history) remain separate phases.

## UX-06 — receipt intake recovery (2026-12-18; operator-approved)

Scope is private Sales photo intake only. Recover unarmed images for eligible owned orders/top-ups with a 15-minute one-use explicit confirmation, separate selection when multiple targets exist, and clear no-payment/purchase navigation. Retain normal explicit receipt submission, existing transaction/outbox, duplicate evidence checks and review gates. Recheck role, ownership, readiness, amount and state at confirmation. Verify early/direct photos, no candidate, multiple and foreign candidates, replacement, expiry, cancellation, stale/duplicate callbacks, disabled gates, isolation and zero settlement/Provider writes. Source CI and live Telegram acceptance remain separate; no automatic receipt approval or activation. UX-07–09 remain separate phases.

## OPS-ALERT-02 — Queue health Radar alert (2026-12-14)

Approved scope: use the existing registered Spatie queue check and configured Radar destination to send an urgent direct Telegram alert from the scheduler, without any queued dispatch. Evaluate every two minutes using the existing five-minute heartbeat threshold; a missing initial heartbeat receives a five-minute grace period. A shared cache lock and group-scoped incident marker suppress repeated alerts; send recovery after a healthy check. An explicit transport rejection can be retried after ten minutes; an ambiguous response is logged but not replayed automatically. The monitor inherits the current check's default-queue scope and the existing health, notification and operational alert gates. No worker restart, financial operation, schema or dependency changes. A shared cache, running scheduler and Telegram connectivity remain operational prerequisites. Verify outage, deduplication, recovery, new incident, disabled gates, fallback and transport failure with tests; real Radar delivery and deployment acceptance remain separate.

## NW-05 — phase 2A

Move verified same-server DNS and direct Host addresses to one destination, preserving proxy flags. Ambiguous membership, contradictory links, pending allocations and peer collisions stop the operation. Roll back by reverting this change. No schema changes.

## NW-05 — phase 1 (2026-12-13)

Approved scope covers GET-only replacement checks before installation, removal of unrelated metadata blockers and private, traceable errors. Check for no SSH start, reservation or queued install on a failed check, a fresh check after correction, and no duplicate jobs or provider writes. Distinct ingress IP ownership and resuming unfinished writes are deferred. Real VPS and provider acceptance remain separate.

## REV-04 — Mini App reseller link rotation (2026-12-12; operator-approved extension of #773)

Reuse REV-02/03 lifecycle, journal, existing provider queue job, expiry/volume checks, preflight version fence and verified connection card. Mini App-only independent default-off `DENAGATE_LIVE_REVOKE_ENABLED`, also require existing Live and Provider write gates. Web actor must be active reseller from authenticated Live session; no user-supplied actor or Provider ID. Queue entry rechecks active role, gate, ownership and version without depending on an HTTP session (confirmation already consumed); keep Sales channel and previously queued jobs compatible. Separate `live:revoke` operation key identifies source; same subscription reservation prevents conflicting writes across channels. Button appears only after explicit live link reveal and eligibility; preparation verifies the shown link still matches, hides old URL/QR, shows service name and warning. One-use 3-minute cache token bound to buyer/order/session, atomic consumption and cancellation; navigation resets draft/result UI. Explicit read-only result refresh; on verified completion reuse existing QR/copy card; unknown results never retry automatically. Locked Livewire state; no raw credential in cache/job/journal, no automatic Provider read on render. No migration/dependency/new routes, no financial, Demo or Admin UI changes. Real deployment, explicit flag activation, and real Mini App/old-link and config acceptance remain separate from fake-HTTP CI.

## REV-03 — Sales Bot reseller link rotation UI (#773; operator-approved)

Reuse the private QR/link card for eligible owned active fulfilled reseller services only. No button in ordinary member, Mini App, Admin Bot or service details. Native warning names the selected customer/service and explains replacement of old credentials, unchanged quota/expiry; 3-minute actor+Telegram-scoped one-use confirmation, explicit cancel consumes draft. Store only nonsecret order/cursor/version (hash of original mapping/operation/credential) and token in Sales-scoped cache; never link/password. A confirmed request dispatches exactly one asynchronous provider job (one attempt, 55s timeout, 3-minute admission deadline), with fresh authority and version rechecked before the existing SQL reserve. Status receipt lasts one hour; status button reads journal only, independent fresh link retrieval after completed state; unknown outcome never resubmits; preserve origin cursor and QR/copy/help/support/fallback. No new schema/dependency or other Bot routes. Rollout gate `TELEGRAM_SALES_REVOKE_ENABLED` defaults false, requires explicit enable after deploy; existing Sales and provider write gates also required, checked by worker. Real old link/config denial and new config connection + Telegram rendering remain release acceptance; no live writes in development. CI and actual deployment separately verified.

## REV-02 — Reseller full credential rotation foundation (#773; operator-approved)

REV-01: isolated non-customer test account 626 on the connected panel, adapter GET → POST revoke(false) → GET, all eight operator-reported comparisons passed. Old-config denial/new-config node connectivity and separate staging environment are not independently verified. REV-02 introduces only an internal Sales-reseller action; no Bot route or button yet. Require active role and exact original fulfilled order, completed outbox, active mapping, current Telegram binding and live ACTIVE, unexpired, unexhausted service. Recheck the binding/last operation key and role inside the existing reservation before one full POST; same key or concurrent/stale operation cannot send another POST. Verify remote identity, changed short ID/link, stable status/quota/expiry/reset strategy/squad membership and matching independent GET before completion. Current traffic usage may legitimately change during the read; never reset usage. Persist only old credential SHA-256 fingerprints and nonsecret expected fields, no raw link/password. A lost/mismatched response becomes needs_review; no retry or automatic reconciliation. Explicit internal root-authorized GET review only after operator establishes the desired change and absence of external drift; unchanged/ambiguous evidence and reserved crash states stay blocked. No admin UI or recovery write. Link delivery reuses GetSubscriptionLink and verifies current completed journal and fresh owner/role; later REV-03 must consume one-use private Sales confirmation, hide the feature until rollout gates, and use existing link/QR card. No migration, dependency, renewal/status/financial change, or live Provider operation in this PR. Local and CI/live acceptance separate.

## Trial transport diagnostics (2026-12-12; operator-approved, #774)

Production sampled 12 successful authenticated trial reads (124–276 ms; configured 15-second timeout). This does not resolve intermittent connection failures. Preserve only allowlisted integer cURL codes 6, 7, 28, 35, 56, 60 at the existing sanitized monitoring boundary. The pinned Guzzle 8.2.0 CurlFactory emits a fixed cURL error message format on typed network/request exceptions rather than exposing handler context; match that format strictly and discard all text, keeping only the validated number. Absent, malformed or unsupported evidence is unknown. The existing operational log stores a fixed transport category and, when recognized, the numeric code; the private detail view projects only fixed Persian labels and validated numeric codes. No raw exception, chain, message, URL, token or response context leaves the action. Keep group alert content/deduplication, HTTP status diagnostics, monitoring/ownership, retry policy and timeouts unchanged. No schema, dependency, provider write or operational configuration change. CI verifies synthetic failures and recovery; live root cause remains open until actual failure evidence is observed.

## Trial completion independent of Sales contact reachability (2026-12-12; operator-approved, #774)

Production inspection confirmed claims #114, #118 and #121 remained locally active after provider-verified expiry because their Sales contacts were blocked. Monitor all active claims with active owners, retaining exact current Telegram binding and provider identity/tuple checks before completion. A matching reachable Sales contact remains required to record new monitor-driven pre-end warnings, but is no longer a prerequisite to record provider-verified completion. Reuse the existing unique terminal outbox, recipient authorization and send fence: unavailable contacts receive no message, and failed/unknown provider reads never infer expiry. Retain the existing Sales/notification settings, GET-only lifecycle, locks and state transitions. No migration, backfill, dependency or provider write. After authorized deployment, re-inspect the three claims after the normal scheduler scan; CI is not live acceptance. Intermittent provider connection failures remain a separate unresolved part of #774.

## CLEAN-04 — Final Arianet configuration cleanup (2026-12-07; operator-approved)

Retire the temporary permissive floating-operation/guest defaults and unused primary-IP history wrapper; keep all current Arianet, Floating IP and historical audit contracts. See [Arianet roadmap](050-ARIANET-CLOUD-ROADMAP.md) for the explicit Production ENV pre-deploy gate. No production mutation or other module refactor.

## CLEAN-03 — Cloud plan upgrade retirement (2026-12-07; operator-approved)

Retire new plan upgrades and the duplicate Cloud plan browser; retain the purchase catalog, existing purchase/maintenance gates and historical upgrade receipts. Earlier ARI-05 plan-upgrade references are archival only. See the [Arianet roadmap](050-ARIANET-CLOUD-ROADMAP.md).

## CLEAN-01 — Retire primary Cloud IPv4 change (2026-12-07; operator-approved)

Remove ARI-03 from the Admin Bot, write transport, queue, application actions, exclusive interlocks and tests. Retain historical data/migrations, ordinary Floating IPv4 and NW-05, Cloud purchases and power/maintenance, and provider-side pending action protection. Historical references to ARI-03 and its old environment flag below describe past delivery only, not current executable scope. See [Arianet roadmap](050-ARIANET-CLOUD-ROADMAP.md). No destructive migration or live provider action. Pre-deploy audit and exact-head CI required.

## Current source checkpoint — 2026-12-02

Reviewed master at `ba7e43f7`. Source milestones merged: NW-05 prepared-server route fix [#699](https://github.com/DenaSon/skynet/pull/699); audited MySQL/Redis CI classifier [#700](https://github.com/DenaSon/skynet/pull/700); reseller PERF-01–08 [#680–687](https://github.com/DenaSon/skynet/pull/687); Live PERF-01A–03B (#645–651) and UI-01–05 (#652, #653, #654, #656, #657). Dependency locks now resolve Laravel 13.44.1 (#676), Livewire 4.4.10 (#677), Nutgram 4.53.4 and Nutgram Laravel 1.8.0 (#673). Widget pilot remains disabled (#675). Refer to the detailed phase contracts below and [CI standards](004-STANDARDS.md); source merge is not a new live acceptance or measured speedup. No new phase or feature is authorized by this checkpoint.

## CI/CD — Pint preflight and safe automatic correction (2026-12-02; operator-approved)

Before every commit, run `vendor/bin/pint --dirty` in a real checkout with the locked dependencies and review the diff. Never claim a local Pint run if that environment is unavailable. The full-repository `pint --test -v` check remains a mandatory pre-merge gate. Under operator-approved CI-PERF-02 (2026-12-05), PHP 8.4, PHPStan, MySQL/Redis when required, and scheduled/manual PHP 8.5 start independently after change classification, without waiting for Pint. Formatting failure still blocks merge; only its isolated correction writer depends on formatting, and a correction requires fresh CI on the new exact head. Documentation-only validation, cancellation of superseded PR runs, all test coverage and master auto-deploy remain unchanged. Jobs have bounded timeouts (formatting/autofix 5m, PHPStan 10m, PHP/MySQL 20m). A failed Pint gate may generate a patch only for repository-owner PRs from an internal development branch targeting master. Keep the full formatting gate on the synthetic PR merge result. On eligible failure, check out the exact original head with read-only credentials, install its own locked dependencies, verify the SHA, and generate the patch there. If only the merge result is dirty, do not manufacture a correction. A separate writer, which executes no project code, applies only modifications to existing PHP files changed in that PR, validates the exact head and uses a lease-protected fast-forward commit. Never push to master or release branches, modify workflows, rewrite history, or loop on a failed correction. The original failing head never qualifies for merge; fresh CI is mandatory for the correction. Optional repository Actions secret `PINT_AUTOFIX_TOKEN` (a dedicated fine-grained token scoped to this repository, Contents read/write and Pull requests read) lets GitHub trigger PR CI without approval. Without it, use the built-in token; GitHub may require an explicit Approve workflows to run action for the new head. No credentials are created or configured by this change. Do not format during deployment or bypass CI. A clean-run result does not prove the automatic write path; exercise it separately on an eligible test PR before claiming end-to-end automation.

## Trial lifecycle owner correction (2026-12-02)

An already activated trial may outlive its owner's ordinary-member role. Monitor, expiry, warning delivery and the read-only inspect command use `ReadFreeTrial::monitorStatus`, checking active user and exact currently linked Telegram ID before/after provider GET, independent of role/permissions. Keep claim owner, immutable reference/provider tuple and fresh binding verification. New reservation, provisioning admission, user-facing status/connection and activation notice retain the existing ordinary-member restrictions. Existing monitor settings, time/traffic rules, terminal outbox and send fence remain; contact reachability is superseded by the operator-approved completion correction below (2026-12-12); no remote disable/PATCH, new lock, schema, or provider write. Replace the old generic monitor warning with the existing safe critical-operation log, including trial/user IDs and fixed owner/binding/provider reason or HTTP status, never provider payload/credentials. Real deployment and recheck of the affected trial remain separate from CI.

## Critical operation diagnostics — phase 2 (2026-12-02)

Reuse phase 1's safe event logger and root-only Admin Bot viewer for confirmed infrastructure operation failures: Arianet IPv4/cloud purchase/power/maintenance dispatch and verified failed actions, IPv4 coordination, replacement cutover, node installation and confirmed Node/Host/DNS mutations. Existing explicit state transitions, permissions, locks, network requests and no-replay behavior are unchanged. Lower-level DNS failures in replacement/IPv4 coordination are owned by the enclosing operation, not reported twice. Only fixed event/stage/reason codes, positive internal operation/server/purchase IDs, bounded provider HTTP status and validated resource UUID/record identifiers are projected. Do not export raw IP/hostname, SSH credentials, confirmation/installation tokens or upstream payloads. Do not add new diagnostics for routine preview rejection, polling failures or pending status. Existing unrelated audit logs remain. No new dependency, schema, queue, configuration, locks or live provider action. CI and real deployment/Telegram acceptance remain separate.

## Critical operation diagnostics — phase 1 (2026-12-01)

Operator-approved two-PR scope: first finance and subscription failures, then critical infrastructure failures separately. Phase 1 adds safe diagnostics at existing transaction and provider failure boundaries: wallet purchase, bank purchase review, wallet top-up, manual credit, reversals, paid activation/renewal/recovery, trial activation/end and subscription status change. Reuse the current Laravel log and Admin Bot reader. Only fixed event/stage/reason codes, positive internal IDs and bounded provider HTTP status are exported; no raw exception message, SQL/bindings, bank reference, Telegram IDs, provider payload or subscription secrets. Existing transaction rollback, exception types, queue semantics, provider safety and authorization remain unchanged. Avoid routine validation/duplicate bank reference/stale replay and safely retryable renewal read noise. One exception is recorded once across action, job, webhook and Laravel reporting; unrelated diagnostics retain existing behavior. No dependencies, schema, locks, ENV, financial changes or real provider writes. Source tests and CI are separate from live acceptance. Infrastructure remains the second, separately approved implementation PR.

## Admin system logs — 2026-12-01

Trusted Super Admin only, private Admin Bot Control Panel → «گزارش‌های سیستم». Read the configured single Laravel log from the last 512 KiB, at most 200 complete records, newest first (five per page), severity filters, refresh, detail and sanitized recent-log document. Never send raw structured context or stack arguments; omit sensitive messages and redact URL/token patterns. Unknown free-text secrets cannot be guaranteed detectable; keep secrets out of application logging. No raw file, database, queue, dependency, log configuration or business-action changes. Rich RTL primary with native HTML fallback. Source CI and actual Telegram/Production log access remain separate acceptance gates.

## Reseller performance — approved scope (2026-12-01)

Operator-approved revised sequence: PERF-01 wallet/home; PERF-02 customer search/list; PERF-03 redundant identity reads; PERF-04 Redis/navigation acknowledgment; PERF-05 catalog/builder; PERF-06 bounded read-only provider requests; PERF-07 renewal duplication; PERF-08 sales report queries. No separate measurement phase, new monitoring, dependency, persistent balance/price cache, new locks, schema changes or direct Mini App/Livewire changes. Shared Application improvements may benefit both interfaces. Keep existing financial locking, idempotency, ownership, authorization and fresh checks at mutation/network boundaries. One independently tested PR per phase; skip unnecessary changes.

PERF-01: read-only ledger aggregation in one query; balance-only reads in Sales Home/account and checkout; existing wallets are looked up without an insert, missing wallets retain safe initialization. Full wallet history remains unchanged, write/locked balance paths retain their existing locking and wallet creation semantics. Regression coverage for fresh balance, access denial, history, existing-wallet lookup and real settlement debit; CI and production acceptance remain separate.

PERF-02: reuse bounded OrderReader::findMany and the existing local subscription-state lookup for Sales Bot customer search and the shared service directory. Preserve cursor, label ordering, fresh identity and all-or-nothing owner validation. No Mini App changes, remote reads, writes or new dependencies. Standard PR CI gates; PHP 8.5 stays on the existing nightly/manual workflow.

PERF-03: resolve subscription viewer identity from the current active Telegram link in one query, or the current authenticated web user's fresh active record, without computing unused Admin permissions. Identity-only reads grant no action role or order access; retain every existing role/ownership boundary and pre/post-provider reauthorization. Reuse one freshly resolved presentation actor for subscription detail. No request/global identity cache, mutation change or direct Mini App edit. Standard PR CI only.

PERF-04: move the existing empty Telegram callback acknowledgement before expensive reads in Sales Home, ready-buy, credit, service list/detail, customer search and sales reports; exactly one acknowledgement per direct navigation, no early acknowledgement on financial confirmation or group/foreign chat. Preserve rich/plain fallback and existing authorization, and remove redundant draft cleanup on reply-menu destinations whose presenters already perform it. No Redis-specific driver, new state, cache keys, payment token changes or Mini App edits. Standard PR CI only; real client latency not measured.

PERF-05: single-plan preset and builder discovery reuse one freshly authorized plan record and the canonical pricing calculation. Preserve current published revision, active product/plan, audience, role, selection limits and builder maximum-configuration floor. No checkout transaction, settlement, pricing formula, Mini App or persistent price cache changes. Existing catalog already batches price records; do not rebuild it. Standard PR CI only; regression asserts one plan query and one price query per preview.

PERF-06: use Laravel's existing HTTP pool only for the mapped numeric-user GET, at most six owned active services per page and three concurrent requests. Preserve HTTPS origin, bearer, timeouts, disabled redirects, response contract and provider ownership marker; isolate failed/malformed responses as unknown. Group owner-bound active mappings before/after the pool, recheck current linked identity and reseller role, discard changed mappings, return credential-free usage only. Single-service credential, provider mutation, cache, scheduler, and Mini App components remain unchanged. No new dependency or configuration. Standard PR CI, no measured live latency claim.

PERF-07: reuse the owner-verified source within draft preparation, and pass the same invocation's freshly prepared quote to renewal conversion instead of an intermediate recalculation. Keep every provider eligibility GET, draft price lock/revalidation, checkout source/draft locks, exact quantity/revision checks, canonical payable-order revalidation, duplicate-order handling, settlement and fulfillment. Existing UI previews remain separate; no direct Mini App edit or request/persistent quote cache. The separate Live presenter preflight still performs its existing independent GET; do not remove its price-change confirmation by caching. Standard PR CI, regressions for tariff read count and price changed after draft.

PERF-08: aggregate bank and wallet settlement streams separately before combining their two aggregate rows, preserving valid-bank/voided-claim and refunded-wallet rules, exact integer totals, renewal classification and Tehran 7/30/all-time boundaries. Combine current owned linked-service, named-service and pending counts in one aggregate using existing unique order links and labels. Two report data queries instead of three, no schema/index, cache, UI, payment or provider changes. Standard PR CI, mixed-source and empty-report regression, no live latency claim.

## WIDGET-01A — private Admin Node monitoring widget (2026-12-01)

Operator-approved pilot after Nutgram 4.53.4 / Laravel integration 1.8.0 (PR #673). Add an optional private Super Admin snapshot using the existing ReadAdminNodeMetrics action and Admin-only callback; preserve the current rich/native monitoring and every action. Protected, non-shared widget; five visible nodes, actual global and per-node online counts, cached TCP status and receipt time; no public state, widget queries, webhook changes, migrations, new dependencies or provider writes. Unavailable data is not zero. Source CI and real Telegram client acceptance remain separate; WIDGET-01B (in-widget refresh) requires successful real rendering and separate approval.

**Paused (2026-12-01, operator-approved):** Real Admin Bot widget delivery was rejected (HTTP 400 fallback observed; exact Telegram error subtype was not captured). Upstream reports restricted widget delivery ([Telegram Bot API issue #947](https://github.com/tdlib/telegram-bot-api/issues/947)). Keep Nutgram and the pilot implementation/tests; the source-controlled deployment switch `telegram.admin_node_widget_enabled` defaults to false. Hide the menu entry and route stale callbacks to the authorized existing monitoring view without calling sendWidget. No ENV or database changes. Do not resume until Telegram permits delivery and the operator approves a new real test; WIDGET-01B remains paused.

## REMARK — Host display names (operator-approved, 2026-12-01)

- REMARK-01: shared five-country prefix templates (TR, FI, DE, NL, FR), preserve the existing node number/protocol/suffix verbatim, manual remarks for other formats. Local read/write remark limit: 120 Unicode characters, with blank/control characters rejected. Provider limits remain authoritative; published SDK documents 40, and long real-panel writes are not yet verified.
- Remark-only operation uses the existing Host authorization/write gate and mutation mutex; only UUID and remark are sent. Compare only the reviewed remark, skip an already-applied target, verify by GET, no automatic retry after uncertain writes. No change to endpoint, DNS, Node or subscription settings.
- REMARK-02: source implementation of individual Host country/manual selection in the existing Admin Host operations form, one preview/confirmation, verified remark-only update and back/cancel. Country callbacks bind to the current draft; the existing confirmation token is consumed before mutation. CI and live acceptance are separate. REMARK-03: source implementation of Node-scoped country selection in the existing Host operations form, one fully visible preview/confirmation, recheck exclusive membership before writing and reuse the verified remark-only action per Host; skip shared/unassigned/unsupported/no-change Hosts; stop on uncertain outcome without retries and show per-Host status. CI and live acceptance are separate. Each phase independently reviewed and approved; no schema, ENV, dependency or new lock.
- Manual Host remark editing now offers the native CopyTextButton for the complete current remark, including punctuation and placeholders, preserving copy/cancel on invalid or unchanged input ([#688](https://github.com/DenaSon/skynet/pull/688)). No extra callback or provider write is introduced by copying. Source tests and CI are separate from live Remnawave acceptance.

## NW-05 — simplified replacement cutover (2026-11-30; operator-approved)

The latest approved NW-05 contract supersedes earlier replacement-specific approval, inventory-equality and persistent reservation rules. Select existing Node and destination VPS, prepare the server using the existing ready/installer path, show one final cutover preview, confirm once, execute only the selected DNS/Host/Node address changes and show the result. Recheck exact target IDs, addresses, proxy flags, existence and endpoint ownership/conflicts; do not compare unrelated inventory, DNS revision timestamps, Node connection telemetry or unrelated metadata. Preserve authorization, public IPv4 validation, the existing address-only writes and short execution mutexes; do not use previous Arianet IPv4/Cloud journals or NW-05 receipts as admission locks. Stop at an unverified write, record each target as verified, unverified or not attempted, and offer GET-only status inspection; never replay a consumed confirmation. Successful address verification ends the operation immediately, with no mandatory client-test acceptance. Recommend a real client test before retiring the old VPS; retirement is not automated. Older checkpoints retain their read-only recovery/acceptance actions without reserving either IP. Existing unrelated Cloud operations, paid actions and SSH installer safeguards are not redesigned; purchased VPS identity/IP verification remains. No migration, ENV, dependency or live provider action in this patch. CI, deployment and real traffic remain separate evidence.

The prepared-server selection and continuation routes are disjoint by UUID and 32-character hexadecimal token constraints in the production Admin registry ([#699](https://github.com/DenaSon/skynet/pull/699)). Preserve existing payloads and the one-use handoff, which reaches the ordinary final preview without provider writes or installer dispatch. The dispatcher regression uses fake Telegram/SSH/HTTP; real button acceptance remains separate.

## CRM-F12 — فرصت‌های پیگیری نمایندگان (2026-12-03)

مالک شروع F12 پس از F11 و تأیید عملی نمودار مالی را تأیید کرد. فقط فهرست نمایندگان، چهار کارت Mary UI در پنل موجود فرصت‌ها: کم‌فعالیت (حداکثر یک خرید معتبر در ۳۰ روز کامل گذشته، فقط نماینده ارزیابی‌شده)، افت خرید حداقل ۳۰٪، رشد خرید حداقل ۳۰٪ (مقایسه دو دوره ۳۰ روز کامل با سابقه و مبلغ قبلی مثبت طبق Action موجود)، در حال ارزیابی (کمتر از ۳۰ روز کامل از شروع ثبت‌شده نمایندگی). این آستانه‌ها راهنمای پیگیری‌اند، نه تغییر امتیاز، سطح، قیمت، دسترسی یا تخفیف. فقط نمایندگان فعال؛ فقدان شاهد ارزیابی یا رشد با صفر برابر نیست.

شمار کارت‌ها از همان ارزیابی سراسری فعلی، مستقل از فیلترهای صفحه، بدون محاسبه مجدد یا خواندن جدید؛ همان شرط‌ها در فیلتر پیشرفته، خروجی و preset اعمال می‌شوند. انتخاب کارت مانند مشتریان فیلترها را جایگزین و صفحه را ریست می‌کند؛ شرط تعداد خرید ارزیابی‌شده فقط برای نمایندگان و مستقل از بازه گزارش است. حالت باز پنل در بازگشت از پرونده حفظ می‌شود. بدون تغییر الگوریتم رتبه، Provider call جدید، وابستگی، کش، migration، کمپین یا ارسال پیام. پذیرش: شمار برابر نتیجه/خروجی، رشد و افت با مرز معتبر، داده نامشخص/نماینده تازه/غیرفعال، عدم نشت جامعه، preset، Livewire و عدم تماس خارجی. CI و پذیرش واقعی مرورگر مستقل‌اند.

## CRM — خط روند نمودار مالی (2026-12-03)

مالک افزودن میانگین متحرک ۷ روزه فقط به خط فروش تسویه‌شده نمودار مالی را تأیید کرد. همان داده‌های روزانه گزارش و Mary UI/Chart.js، خط‌چین با راهنمای نمودار، بدون خواندن جدید، تغییر محاسبات مالی، وابستگی، کش یا تغییر سایر نمودارها. برای هر نقطه میانگین هفت روز تقویمی کامل تهران (شامل روز نقطه و شش روز پیش از آن، در بازه انتخاب‌شده)؛ روز بدون فروش صفر واقعی است، شش نقطه اولیه و امروز ناقص بدون میانگین‌اند. اگر بازه کمتر از هفت روز کامل یا دارای گروه‌بندی چندروزه باشد، خط نمایش داده نمی‌شود. تست عدد دقیق، روز صفر، امروز ناقص، بازه تاریخی/کوتاه/گروه‌بندی‌شده، حفظ خطوط اصلی و عدم تماس خارجی؛ CI و پذیرش مرورگر واقعی جدا هستند. F12 خارج از این تغییر است.

## CRM-F11 — شاخص‌های تحلیل فروش (2026-12-03)

مالک ورود به F11 پس از ادغام F10 را تأیید کرد. فقط پنج شاخص خواندنی در صفحه تحلیل موجود، Mary UI و منطق تسویه معتبر مشترک؛ بدون تغییر مبلغ، فیلترهای موجود، Provider، schema، cache، dependency، کمپین یا ارسال پیام.

- میانگین مبلغ سفارش = مجموع مبلغ تسویه معتبر انتخاب‌شده / تعداد سفارش متمایز در بازه؛ گردکردن به نزدیک‌ترین ریال. نرخ خرید مجدد در بازه = تعداد خریداران با حداقل دو سفارش معتبر متمایز در همان بازه / خریداران یکتا؛ تمدید نیز سفارش محسوب می‌شود. هر دو تابع کانال/نماینده انتخابی‌اند؛ این نرخ، نرخ بازگشت تاریخی یا نرخ تمدید نیست.
- نرخ تبدیل ثبت‌نام = حساب‌های مشتری مستقیم بر اساس نقش فعلی که در بازه عضو شده و تا انتهای همان بازه اولین خرید معتبر ثبت‌شده خود را انجام داده‌اند / کل حساب‌های مستقیم عضو شده در بازه. خرید قبل از عضویت معتبر برای تبدیل نیست. میانگین فاصله عضویت تا اولین خرید بر حسب ساعت فقط برای همین ثبت‌نام‌های تبدیل‌شده محاسبه می‌شود.
- نرخ تبدیل تست = حساب‌های مستقیم دارای شاهد فعال‌سازی تست در بازه، بدون خرید معتبر پیش از فعال‌سازی یا در همان ثانیه، که پس از فعال‌سازی تا انتهای بازه اولین خرید معتبر ثبت‌شده را داشته‌اند / همه حساب‌های واجد همین شرایط اولیه. فعال‌سازی پیش از عضویت کنار گذاشته می‌شود. مصرف واقعی تست یا وضعیت زنده ملاک نیست. اولین خرید از تاریخچه تسویه معتبر همه کانال‌ها تا زمان قطع گزارش استخراج می‌شود؛ فیلتر نماینده و کانال بر سه شاخص تبدیل اثر ندارد.
- مرز تاریخ تهران و SQL UTC همان قرارداد گزارش فعلی است؛ مخرج صفر/نبود تبدیل برای میانگین زمان، نامشخص است نه صفر. صورت و مخرج نرخ‌ها در UI نمایش داده می‌شود. فرصت تبدیل برای cohort جدید کوتاه‌تر است؛ مقایسه نرخ‌های نهایی یا پیش‌بینی از آن استنباط نمی‌شود. دو خواندن تجمیعی جدید، بدون N+1 یا درخواست خارجی؛ مالک شواهد تست همان Trial Application Action است.
- پذیرش: تست تسویه معتبر و متمایز، خرید قبلی/هم‌زمان با تست، مرز روز/زمان قطع گزارش، خرید آینده، عدم خرید/مخرج صفر، کانال/نماینده، عدم نشت جامعه و عدم تماس Provider، حفظ آمار قبلی و Livewire/Mary UI؛ CI و کارایی MySQL، پذیرش عملی داده و مرورگر مستقل. F12 نمایندگان خارج از این PR.

## CRM-F10 — تجربه کاربری و بازگشت از پرونده (2026-12-03)

مالک شروع F10 پس از ادغام F09 را تأیید کرد. فقط رابط CRM، با Mary UI و Livewire موجود؛ بدون جدول، وابستگی، کش، Provider write یا تغییر داده و منطق تجاری.

- انتخاب نام مشتری مستقیم یا نماینده از فهرست، معیارهای معتبر جاری (شامل فیلتر پیشرفته، بازه، جست‌وجو، RFM، مرتب‌سازی و صفحه) را در همان نشست احرازشده نگه می‌دارد. بازگشت صریح از پرونده با شناسه تصادفی غیرحساس و همان بخش/کاربر، همان وضعیت را بازیابی می‌کند. عبارت جست‌وجو یا معیارها در URL قرار نمی‌گیرند. فقط آخرین مسیر بازگشت هر بخش در همان نشست حفظ می‌شود؛ شناسه نامعتبر/قدیمی یا ورود مستقیم به پرونده، بازگشت عادی به فهرست را حفظ می‌کند. معیارهای برگشتی مجدداً با اعتبارسنجی مشترک بررسی می‌شوند؛ مجوز و جامعه پرونده بدون تغییر. هیچ preset دائمی ساخته نمی‌شود.
- انتخابگر بازه گزارش در تحلیل و پرونده همان Mary UI datepicker، فرمت میلادی Y-m-d و نمایش شمسی فهرست است. خلاصه فعلی حساب و شاخص‌ها حفظ می‌شوند؛ خط زمانی Mary UI از تاریخ عضویت، فعال‌سازی/پایان تست مشتری مستقیم، اولین/آخرین خرید معتبر در بازه گزارش و آخرین تعامل ثبت‌شده ساخته می‌شود؛ بدون خواندن یا نوشتن جدید و بدون ادعای تاریخچه کامل. داده نامشخص به رویداد تبدیل نمی‌شود.
- پذیرش: مسیر واقعی درخواست Livewire، حفظ معیار و صفحه برای مشتری و نماینده، لینک عادی و fallback شناسه نامعتبر، مجوز فعلی، نمایش خط زمانی، CI؛ پذیرش عملی مرورگر و موبایل/RTL جداست. شاخص‌های جدید فروش F11، هشدار صف اعلان و تغییر زیرساخت خارج از محدوده‌اند.

## CRM-F09 — بازبینی صحت، امنیت، خروجی و کارایی (2026-12-03)

مالک اجرای F09 را پس از F08 تأیید کرد. فقط بازبینی و اصلاح ایرادهای اثبات‌شده در زیرساخت موجود؛ بدون قابلیت بازاریابی، Migration، Dependency، Index، Cache جدید یا تغییر معماری.

- خواندن اختیاری واریزی/کیف پول/رتبه نماینده در داشبورد و پرونده، واریزی در تحلیل، و خطاهای خواندن اصلی در Livewire: خطای دیتابیس باید با نام عملیات، کلاس استثنا و SQLSTATE ثبت شود؛ متن استثنا، SQL، binding، اطلاعات شخصی، توکن و بدنه Provider ثبت نمی‌شوند. رد دسترسی مورد انتظار لاگ هشدار تولید نمی‌کند. داده نامشخص همچنان صفر تلقی نمی‌شود.
- خروجی مشتریان ستون‌های محلی و قابل اثبات چرخه تست و تعامل بات فروش را اضافه می‌کند: وضعیت/تاریخ تست و علت پایان، وضعیت فعلی دسترسی بات، آخرین تعامل مشاهده‌شده، تعداد و بازه شواهد تعامل ثبت‌شده. «نامشخص» از صفر تفکیک می‌شود؛ صفر فقط پس از شروع شواهد ثبت‌شده معنا دارد. هیچ متن پیام، شماره، شناسه تلگرام/چت/Update، ایمیل، رمز یا داده خام Provider وارد خروجی نمی‌شود. CSV/JSON/Markdown، سقف ۲۰۰۰ ردیف/۲ MiB، escape و قرارداد خروجی قبلی حفظ می‌شوند. فقط خواندن محلی و گروهی؛ بدون Provider call اضافه.
- Benchmark MySQL موجود سناریوهای داشبورد، تحلیل ۳۰روزه، پرونده نماینده و هشت فرصت فروش با snapshot ساختگی و کش حافظه‌ای را هم اندازه می‌گیرد. ۱۰ اجرای گرم، median/p95، تعداد/زمان SELECT و EXPLAIN؛ نتیجه synthetic برای مقایسه کد است و جایگزین پذیرش Production/Redis/Remnawave نیست. تا قبل از مشاهده اندازه‌گیری، هیچ Index، Cache یا تغییر Query حدسی مجاز نیست.
- پذیرش: تطبیق ستون‌های خروجی با پرونده و فیلترهای موجود؛ صفر/نامشخص و زمان شروع شواهد؛ عدم افشای شناسه/محتوای خصوصی؛ محافظت CSV؛ عدم تغییر cohort/مبلغ/دسترسی؛ تست لاگ امن؛ benchmark و CI کامل PHP 8.4، PHPStan، Pint، MySQL و Vite. مرورگر واقعی، دانلود و تطبیق نمونه Production و مشاهده Redis/Provider جداگانه ثبت می‌شوند.
- F10 تجربه کاربری/مسیریابی و F11 شاخص‌های جدید تحلیل، خارج از این PR هستند و نیازمند تصمیم مستقل‌اند.

## CRM-F08 — تکمیل کارت‌های فرصت فروش (2026-12-03)

مالک اجرای F08 پس از F07 را تأیید کرد. همان بخش فرصت‌های فروش مشتریان مستقیم فعال، Mary UI و فیلترساز فعلی؛ هشت کارت به‌جای شش کارت. بدون کمپین، پیام، جدول، وابستگی، کش یا درخواست Provider جدید.

- تبدیل تست به خرید: وضعیت ثبت‌شده ended و بدون خرید معتبر در کل سابقه. بازگشت مشتری: دارای خرید معتبر و rw_has_active=0 مطابق قرارداد F07؛ وضعیت ناقص یا مشتری دارای اشتراک فعال، فرصت بازگشت محسوب نمی‌شود.
- خرید نیمه‌کاره: pending_order=1. مشتریان جدید: تاریخ عضویت در هفت روز مدنی تهران شامل امروز و بدون خرید معتبر کل سابقه؛ هنگام شمارش و انتخاب، حدود تاریخ از معیار مشترک تعیین و به فیلترهای تاریخ عضویت موجود منتقل می‌شود. هیچ فیلتر، جدول یا منطق مستقل دیگری اضافه نمی‌شود.
- چهار کارت تمدید، خرید حجم، کم‌تعامل و اعتبار استفاده‌نشده با معیارهای قبلی حفظ می‌شوند. شمارش و فهرست و خروجی هم‌معنا، مستقل از فیلتر جاری؛ انتخاب کارت جایگزین فیلترهای جاری و بازگشت به صفحه اول، بدون ساخت preset. باز و بسته کردن بخش، رفتار کش و دریافت گروهی مشترک و اختلال Provider بدون تغییر؛ پنج کارت محلی در اختلال باقی می‌مانند و سه کارت وابسته نامشخص‌اند.
- پذیرش: تست برابری شمارش/فهرست/خروجی هر هشت کارت، مرز تاریخ تهران، حذف مشتری دارای اشتراک فعال و وضعیت نامعلوم از بازگشت، تفکیک تست فعال و پایان‌یافته، جامعه و مجوز، عدم درخواست در حالت بسته، یک GET مشترک، اختلال مستقل و درخواست واقعی Livewire؛ CI و پذیرش عملی مرورگر مستقل. F09 فقط بازبینی بعدی.

## CRM-F07 — فیلترهای خرید و وضعیت اشتراک (2026-12-03)

مالک ادامه F07 را پس از F06 با تأکید بر حداقل پیچیدگی تأیید کرد. فقط مشتریان مستقیم، همان پنج شرط، AND/OR، Mary UI/Livewire، ذخیره فیلتر و خروجی موجود. بدون کمپین، پیام، عملیات مالی یا Provider write، migration، dependency، scheduler یا کش جدید.

- روزهای گذشته از آخرین خرید معتبر از همان تسویه canonical کل سابقه و منطق موجود نمایندگان؛ دوره کامل ۲۴ساعته، مقدار نامشخص/آینده در مقایسه نیست. وجود سفارش pending_payment مستقل از بازه گزارش؛ شامل سفارش خرید یا تمدید در وضعیت فعلی انتظار پرداخت، نه ادعای ترک قطعی خرید.
- معیارهای سطح حساب: دارای اشتراک خریداری‌شده فعال (بله/خیر)، تعداد فعال، تعداد منقضی. فعال یعنی ACTIVE با انقضای آینده و اعتبار حجمی مثبت یا نامحدود؛ منقضی یعنی EXPIRED یا رسیدن زمان انقضا. LIMITED/DISABLED و اتمام حجم به معنی فعال نیستند. هیچ کدام تضمین اتصال زنده نیست.
- همان snapshot موجود Redis با TTL ۱۲۰ ثانیه و سقف ۲۰۰۰، فقط در صورت نیاز؛ بدون GET اضافی. در معیارهای سطح حساب، سفارش اولیه paid/fulfilled با نگاشت معتبر active و تطبیق دقیق هویت/مالکیت شمرده می‌شود؛ تمدید همان اشتراک، سرویس جدید نیست. برای پاسخ مثبت وجود یک سرویس فعال معتبر کافی است؛ پاسخ منفی و تعداد دقیق فقط با پوشش کامل سفارش‌های اولیه پرداخت‌شده و حداقل یک شاهد معتبر. سفارش/نگاشت ناقص، وضعیت ناشناخته، فقدان خرید و خطای Provider به معنی صفر نیستند. تست رایگان و حساب خارجی خارج از دامنه‌اند. معیارهای قدیمی وجود حداقل یک سرویس منطبق و فیلترهای نمایندگان حفظ می‌شوند؛ تغییر معنای چند شرط روی سرویس واحد خارج از محدوده است.
- پذیرش: تست mixed active/expired، حجم صفر/نامحدود، تمدید، نگاشت نامعتبر/غایب، عدم خرید و خطای Provider، تطبیق فیلتر ذخیره‌شده/خروجی، عدم نشت جامعه و درخواست اضافی، Mary UI و درخواست واقعی Livewire. CI و پذیرش مرورگر/کارایی و داده واقعی مستقل‌اند. F08 کارت فرصت فروش و F09 بازبینی بعدی جدا هستند.

## CRM-F06 — تکمیل شواهد تست و تعامل مشتری (2026-12-03)

مالک شروع F06 را با حفظ CRM فقط‌خواندنی و رابط Mary UI/Livewire فعلی تأیید کرد. فقط مشتریان مستقیم؛ همان پنج شرط، AND/OR، فیلترهای پایه، شمارش، صفحه‌بندی، فیلترهای شخصی ذخیره‌شده و خروجی موجود. بدون تغییر نقش، فروش، بات، ارسال پیام، کمپین، Provider، migration یا dependency.

- وضعیت ثبت‌شده تست از `trial_claims.state` با تمایز بدون درخواست، reserved، provisioning، active، ended، failed، needs_review و نامشخص؛ معیار قبلی شاهد فعال‌سازی دست‌نخورده. تاریخ فعال‌سازی/پایان بر اساس روز مدنی تهران با حدود UTC؛ روزهای گذشته از پایان، تعداد دوره کامل ۲۴ساعته و بدون مقایسه زمان نامشخص یا آینده. علت پایان فقط برای پایان ثبت‌شده: traffic، time یا نامشخص. وضعیت active محلی اثبات اعتبار زنده یا مصرف نیست.
- وضعیت دسترسی بات فروش فقط برای رکورد خصوصی Sales Bot با chat_id مثبت و برابر شناسه تلگرام متصل فعلی؛ reachable/blocked طبق آخرین شاهد، در غیر این صورت نامشخص. دسترسی با رضایت بازاریابی یا تضمین تحویل یکسان نیست. فیلترهای قبلی تعامل تاریخی حفظ می‌شوند.
- تعداد تعاملات ثبت‌شده مستقل از بازه گزارش؛ فقط رویدادهای موجود در `sales_bot_interactions`، با aggregation در SQL و فقط هنگام انتخاب معیار. نبود جدول یا نبود هرگونه شاهد سراسری، نامشخص و نامنطبق با همه مقایسه‌های عددی است؛ در صورت وجود شواهد سراسری، نبود رویداد برای یک حساب یعنی صفر مشاهده‌شده، نه صفر تعامل کل عمر.
- نمایش شواهد تست و وضعیت دسترسی بات در پرونده موجود با Mary UI؛ اعتبارسنجی مقادیر و عملگرها سمت سرور و حفظ قالب فیلترهای قدیمی. فیلتر، شمارش، preset و export از همان Action مشترک استفاده می‌کنند؛ تغییر قالب ستون‌های خروجی به F09 موکول می‌شود.
- اندازه‌گیری مصرف واقعی تست (به‌خصوص پس از پایان) به بررسی مستقل مالکیت Provider و سیاست ثبت/نگهداری شواهد نیاز دارد و در این PR اجرا نمی‌شود؛ از علت پایان، مقدار مصرف حدس زده نمی‌شود. F07–F09 و کمپین‌ها خارج از محدوده‌اند.
- پذیرش: تست چرخه تست و زمان تهران، تفکیک دسترسی فعلی/قدیمی، صفر/نامشخص، AND/OR و جامعه مستقیم، رد ورودی نامعتبر، فیلتر ذخیره‌شده و تطابق خروجی، درخواست واقعی Livewire و عدم تماس خارجی. CI کامل و بازبینی مرورگر/کارایی عملی جداگانه؛ بدون ادعای پذیرش Production بر اساس تست خودکار.

## CRM — بهبود فیلترها (2026-11-29)

مالک آغاز توسعه مرحله‌ای را تأیید کرد. F01 اشتراک و تمدید (ابتدا [F01A شواهد محلی](059-CRM-F01A-LOCAL-SERVICE-FILTERS.md)، سپس [F01B خواندن گروهی Remnawave](060-CRM-F01B-PROVIDER-FILTERS.md) با تأیید مالک)، [F02 رابط Mary UI و انتخاب تاریخ](061-CRM-F02-FILTER-UX.md)، [F03 معیارها/عملگرها](062-CRM-F03-EXTENDED-FILTERS.md)، [F04 کارت فرصت فروش](063-CRM-F04-SALES-OPPORTUNITIES.md)، [F05 فیلتر نمایندگان](064-CRM-F05-RESELLER-FILTERS.md). مجوز جدید فقط این مسیر مرحله‌ای را جایگزین توقف توسعه قبلی می‌کند؛ Issueهای امنیتی و پذیرش واقعی همچنان مستقل‌اند. F01A بدون Provider call، وابستگی، Migration یا تغییر رفتار سایر رابط‌ها؛ پذیرش و مرج مستقل.

## DenaGate Identity — Telegram OIDC foundation (2026-11-28)

Approved scope: implement one reusable Telegram OIDC authentication connector inside the existing Identity module; CRM is its first consumer.

- **ID-00 — technical proof:** complete. Official Telegram OIDC endpoints, Authorization Code + PKCE, Basic-authenticated token exchange, no UserInfo endpoint, JWKS and signed ID-token claims verified. Existing `telegram_accounts` is sufficient; no migration.
- **ID-01 — shared Identity connector:** implemented in [PR #622](https://github.com/DenaSon/skynet/pull/622). State/nonce/PKCE, token exchange, RS256/JWKS signature validation, OIDC claim checks and a verified Telegram identity result are centralized in the existing Identity module. The flow supports both a user-bound second factor and future direct login without a pre-authenticated user.
- **ID-02 — CRM second factor:** implemented in PR #622. Existing password login on non-CRM hosts remains unchanged; CRM requires password plus the already-linked Telegram account. `SuperAdminTrust` and the session factor bound to the exact Telegram ID are rechecked on CRM and Livewire requests.
- **ID-03 — reuse contract:** implemented and feature-tested. Future web consumers can reuse the same begin/complete flow; account resolution, registration, account linking UX and role assignment remain application policy and are not built here.
- No new identity table, account creation, Telegram Bot API token change, webhook change or Mini App change. The only approved dependency is `firebase/php-jwt` for JWK/JWT signature verification.
- **Status:** [PR #622](https://github.com/DenaSon/skynet/pull/622) merged as `fa0f00a6`; follow-up cross-tab challenge correction #633 and CRM-only progressive Turnstile #634 also merged. Preserve the linked-account second-factor contract. Actual BotFather/Runflare settings and browser acceptance remain separate operational evidence.

## CRM — توقف توسعه قابلیت جدید و بازبینی (2026-11-27)

به دستور مالک، CRM-02D آخرین فاز قابلیت جدید پیش از بازبینی است. پس از آن فقط بازبینی امنیت، صحت داده، کارایی، UX، پذیرش عملی و رفع Issueهای شناسایی‌شده مجاز است. CRM-03 و مراحل بعدی تا تأیید صریح مجدد مالک متوقف‌اند.

## CRM-02D — خروجی فهرست‌های فیلترشده (2026-11-27)

[قرارداد و پذیرش](057-CRM-02D-EXPORTS.md)، Issue #609. خروجی CSV/JSON/Markdown از سه فهرست CRM با سقف مشخص و حذف اطلاعات تماس زیرمجموعه. وضعیت: پیاده‌سازی شاخه مستقل؛ CI و پذیرش واقعی باقی است.

## CRM-02C-2 — فیلترهای ذخیره‌شده شخصی (2026-11-27)

مالک پروژه ادامه فاز بعد را تأیید کرد؛ [قرارداد و پذیرش](056-CRM-02C-SAVED-FILTERS.md)، Issue #607. فقط تنظیمات شخصی مدیر مجاز در فهرست مشتریان مستقیم؛ یک جدول افزایشی و سازگاری پیش از Migration. وضعیت: [PR #608](https://github.com/DenaSon/skynet/pull/608) در master (`f3f7a65`) مرج شد؛ [CI](https://github.com/DenaSon/skynet/actions/runs/46059750943) موفق؛ Migration و پذیرش واقعی هنوز تأیید نشده‌اند.

## CRM-02C-1 — دسته‌بندی هوشمند و RFM (2026-11-27)

مالک پروژه ادامه فاز بعد را تأیید کرد؛ [قرارداد و معیار پذیرش](055-CRM-02C-CUSTOMER-SEGMENTS.md)، Issue #605. گروه‌بندی پویا فقط مشتریان مستقیم و تحلیل RFM اختیاری؛ وضعیت: [PR #606](https://github.com/DenaSon/skynet/pull/606) در master (`0be4c48`) مرج شد؛ [CI](https://github.com/DenaSon/skynet/actions/runs/46058538043) موفق؛ پذیرش واقعی مستقل باقی است. ذخیره فیلترها در 02C-2.

## CRM-02B — فیلترساز پیشرفته (2026-11-27)

مالک پروژه پذیرش نسخه فعلی را اعلام و اجرای CRM-02B را تأیید کرد. [قرارداد و معیارهای پذیرش](054-CRM-02B-ADVANCED-FILTERS.md)، Issue #603. فقط فهرست مشتریان مستقیم، بدون تغییر داده یا پیام‌رسانی. وضعیت: [PR #604](https://github.com/DenaSon/skynet/pull/604) در master (`97f6849`) مرج شد؛ [CI](https://github.com/DenaSon/skynet/actions/runs/46056869950) موفق، پذیرش واقعی هنوز احراز نشده است.

## CRM-02A — رفتار مشتری و شواهد تحلیلی (2026-11-27)

مالک پروژه CRM-01 را برای ادامه توسعه پذیرفت. CRM-02A تأیید شده است: ثبت حداقلی تعاملات بات فروش از زمان فعال‌شدن، شاخص‌های رفتار خرید، تست و شواهد محلی. [دامنه و معیار پذیرش](053-CRM-02A-BEHAVIOR.md). مراحل بعدی فیلترساز، ذخیره فیلترها، خروجی داده، کمپین و دنیز پیشنهادی و نیازمند تصویب مستقل هستند. هیچ ارسال پیام یا Provider call در 02A انجام نمی‌شود.

## CRM-01 — Root-only read-only customer CRM (2026-11-27; scope corrected)

**Status:** Product scope approved; CRM-01A implemented in PR #584. Source review and PHP 8.4/8.5, PHPStan, Pint, MySQL and Vite checks passed in run 45993151960. Live deployment/browser acceptance pending.

- The CRM is a web interface in the existing Laravel application on `crm.denagate.ir`, accessible only to Super Admin users accepted by `SuperAdminTrust`. The host root redirects to `/admin/crm`.
- Read-only data scope includes direct member accounts, all reseller accounts and downstream customer contact records attached to reseller orders. Resellers and members have no CRM access; their records are visible to Super Admin.
- The existing DenaGate Live reseller Mini App, its routes, authentication, UI, assets and operational flows remain unchanged.
- Reseller customer records currently live in `sales_service_customer_labels` per order; distinct normalized phone numbers are counted per reseller, while name-only records are shown separately. No independent customer identity or deduplication is invented.
- Reseller ranking uses immutable `buyer_category = reseller` order snapshots and canonical settled bank/wallet purchases. Historical NULL categories remain unknown. The metric represents purchases settled by the reseller with DenaGate, not downstream retail turnover or reseller profit.
- CRM-01 is read-only: no account/contact/role/financial/provider mutations, messages, campaigns, public API, new Provider calls, migrations or data backfill.
- Use Laravel 13 + existing Livewire 4 + Mary UI 2.9.11 + DaisyUI 5.8.3. CRM HTTPS/session policy is host-scoped; global `APP_URL` and proxy trust remain unchanged. Manually install Mary and use separate `crm.css`/`crm.js`; never run `php artisan mary:install`, which can overwrite `routes/web.php`, reinstall existing packages and alter shared `resources/css/app.css`.
- Full contract: [docs/051-CRM-01.md](051-CRM-01.md). First implementation phase: [CRM-01A — Mary UI foundation](052-CRM-01A-MARY-UI-FOUNDATION.md).

**Delivery phases:** CRM-01A secure Mary UI shell (source review and full CI passed; live acceptance pending); CRM-01B dashboard and filtered directories; CRM-01C read-only profiles/history; CRM-01D hardening and acceptance. Each phase needs explicit scope approval, an independent reviewed PR and green CI.



## ARI-06 — Final Hardening (2026-11-24; source PR, acceptance pending)

Operator approved narrowly scoped final hardening after reporting live ARI-05 tests. No new dependency, global lifecycle lock, migration, provider privileges or automatic provider retry. Explicit 4xx rejections in server operations release the consumed intent as failed; ambiguous outcomes remain blocked only for the affected server and can be manually reviewed after ten minutes, fresh terminal/idle provider evidence, and a private one-use operator confirmation. Reviewed is not success; never infer success or replay the previous request. The operator must independently verify the provider panel. Both flat and paginated action inventories are supported, bounded by response size and 100 pages; incomplete/unknown action history fails closed. Latest operation remains reachable after deletion. Existing plan availability no longer gates rebuild; verified completed upgrades may supersede the purchase plan without editing original receipts. Node installation retains its five-minute admission lease; a separate per-IP active-checkpoint pointer protects Cloud operations without extending that lease. Node installation and replacement use per-IP coordination and existing cache checkpoints (three-hour expiry, refreshed with progress), protecting only affected addresses; rollback protection ends on explicit client acceptance or expiry of the existing resumable checkpoint. Expired workflow evidence requires operator review before destructive maintenance. DNS dependency verification remains fail-closed; no arbitrary 20-address limit. Final confirmation re-reads dependencies inside the same per-IP lease and rejects changed or expired previews. Cloud power and maintenance use the existing database cache to map an IP to the exact durable operation row before dispatch; only an active dispatched row blocks, irrespective of the three-hour Node workflow checkpoint. IPv4 protection reads both recorded addresses directly from its existing journal. Terminal rows release protection without waiting for a TTL. Before deployment, verify that earlier dispatched Cloud operations have been reconciled; the new address index cannot reconstruct historical addresses. Source CI and live operational acceptance remain separate.

## ARI-05B/C — rebuild, plan upgrade and safe delete (2026-11-24; source review pending)

Extend the same operations submenu and durable journal; separate default-OFF maintenance permission prevents existing power authorization from enabling destructive operations. Select only verified available Ubuntu/Debian images, or an eligible larger plan in the same datacenter while stopped; bind fresh IRR prices to confirmation, no resource shrink or automatic power-on. Rebuild and delete require explicit provider protection=false, no local Node mapping, no direct Node/Host IP or managed hostname reference and no managed DNS A/AAAA pointing to the public IP(s). Unverifiable inventory, address, protection, rescue/locked status or external dependency blocks; external resources outside managed scope remain operator responsibility. Never change protection, DNS, Host or Node automatically. Delete only exact server, preserve snapshots and independent resources, no keep-backups conversion; warn about main disk/backup loss and remaining charges. Verify matching action and final server image/plan or provider not-found via GET. Rebuild does not prove SSH access; re-pin fingerprint and separately test SSH. No hard reset, real provider writes, auto-deploy or actual ENV changes. Both migrations and green CI are mandatory before release; live tests separately approved.

## ARI-05 — Cloud server operations (2026-11-24; operator-approved)

One «⚙️ عملیات سرور» submenu in the existing private root Cloud detail. ARI-05A source: state-dependent poweron, graceful shutdown and reboot, fresh identity and one-use confirmation, per-server durable journal, independent default-OFF `ARIANET_CLOUD_OPERATIONS_ENABLED`, GET-only matching action and final server state, and no blind replay. Reuse the existing IPv4 lock and block competing pending IPv4 operations; retain all previous Cloud detail actions. One additive journal migration is required before enablement; never drop populated history. A linked/live server may be interrupted only with explicit operator confirmation. No actual provider writes in development. Hard reset/poweroff are excluded.

Remaining independent ARI-05 scope: rebuild (select supported image, respect rebuild protection, main-disk loss, reverify SSH identity), change plan (stopped only, eligible upgrades, fresh IRR price and no shrinking), and delete (explicit irreversible confirmation, delete protection, prove no Node/Host/DNS dependencies, no automatic snapshot/resource deletion or protection removal). These are not implemented by ARI-05A. Use the same submenu and journal in subsequent reviewed PRs. See [official Cloud API](https://docs.ariaservice.net/en/cloud-api). Live operations require separate explicit confirmation and provider verification.

## ARI-04C — verified Cloud handoff to existing NW-05 (2026-11-24)

Operator approved completing the source phase before all real operational tests.
From the private Admin Cloud inventory, resume the actor-owned latest purchase.
Only a journaled completed create with matching live successful create action
and server ID, name, datacenter, plan, running status and global public IPv4
may enter the readiness screen. No POST or purchase switch is required for
this read. Show the ordered system image and public-key ID as order metadata,
not proof of actual OS or SSH access. Disabled Nodes are omitted from the
bounded selection. Reuse the exact existing NW-05 inventory audit before
handing off to NW-01/02 with the purchased IPv4, root, port 22 and key mode
prefilled. An already locally linked Cloud server is rejected at handoff.
Keep explicit SSH fingerprint approval, SSH OS/auth preflight and separate
one-use install and cutover confirmations. Back from the Cloud preview
returns to the order rather than allowing a different IP to be silently
substituted. Bind the purchase ID in existing installation checkpoints;
freshly recheck the owned public VPS before scan, preflight, enqueue, launch
and NW-05 cutover/acceptance. Preserve existing manual/password installs,
Host/Node identity and DNS verification. Read-only installer polling uses
the existing protected PHP-FPM key if available; launch keeps the separate
queue key. No additional table, scheduler, flag, secret, parallel installer,
automatic remapping, real purchase, install, DNS/Node mutation or VPS deletion.
Once real replacement and client connectivity are accepted, use the existing
explicit Cloud link/unlink flow to correct local inventory mapping where
needed; retain the old VPS for rollback. CI is not live acceptance.

## ARI-04B — paid single Cloud create, source implementation (2026-11-24)

An operator-approved independent code phase adds one durable, one-use, Super
Admin-only Cloud VPS purchase path to the existing ARI-04A quote. Dedicated
`ARIANET_CLOUD_PURCHASE_ENABLED=false` is the **only** Production create
authorization; enabling the old `ARIANET_CLOUD_WRITES_ENABLED` alone cannot
enable purchase. The purchase switch must not authorize IPv4 or any other Cloud
POST. The existing Bearer `ARIANET_CLOUD_READ_TOKEN` is reused. A unique
account-wide pending purchase slot is reserved in `arianet_cloud_purchases`
with exact plan, image, key, actor, quote hash, expiry and IRR costs; a confirmed
token is consumed and persisted as `reserved` before the single POST. Receipt
checks return only matched action/server IDs; provider root passwords are
discarded. Accepted is NOT ready; POST ambiguity (including connection loss,
429, 5xx, malformed receipt) permanently blocks automatic retries. A GET-only
owner-scoped status/reconciliation screen is always reachable even after the
purchase ENV is switched off. No billing-wallet journal, provider-node/DNS
mutation, server deletion or speculative scheduler has been added.

Official billing rules: hourly costs may continue even when powered off;
24-hour wallet coverage may be required for an hourly purchase; previews reflect
plan-only IRR rates and exclude unverified primary IPv4/VAT/add-ons. Never label
them as a guaranteed total. Successful PR tests are source evidence only; the
Production switch must stay OFF until a separate **specific** one-server charge
authorization, live provider purchase and subsequent VPS SSH readiness tests.
Further Node installation and replacement remain ARI-04C and separate NW-05
confirmation, respectively.

## NW-SSH-KEY-02 — dual-mode Node SSH installation (2026-11-24)

Implementation scope: reuse existing NW-01/02 and NW-05 UI, authorized
Application Actions, and pinned OpenSSH transport. After the SSH username,
the private Super Admin wizard selects `Password` (existing Telegram
message deletion/short-lived encrypted credential) or `SSH Key` (dedicated
Runflare runtime identity). Key mode only permits `root`; no private key
bytes, path, or passphrase are sent through Telegram, cached, persisted, logged
or transferred to the VPS. The prepared public-key identity is selected from
the existing operator-controlled Runflare Secret, **not** uploaded by a user.

For key mode, the PHP-FPM preflight uses the root-owned readable key at
`/run/secrets/denagate-node-ssh`; the queue installer/status uses
`/run/denagate-node-worker/identity`. Require the proper owner/mode,
explicit `publickey` authentication, `IdentitiesOnly`, disabled agent and
password fallback, and the existing strictly pinned SSH host key. Legacy
NW-02 jobs without `authMode` still use Password. Reuse one-use installation
confirmation and ambiguous-outcome no-retry handling. No new Composer package,
schema, Secret, application flag, alternate installer, or RW/Cloudflare write
flow. Key setup prerequisites were independently verified by the operator
in a real Runflare container on 2026-11-24. Shell/unit/fake-HTTP CI is not a
real VPS SSH/auth/install acceptance.

**Post-deploy acceptance still required:** private Admin wizard → new setup or
existing Node replacement → IP/port/`root` → choose `SSH Key` → profile/inbound
(or existing replacement identity) → inspect review → fingerprint pin → safe
SSH preflight. A real VPS installation requires separate explicit confirmation;
do not infer successful live SSH login from this PR or authorize paid VPS purchase
or Node cutover as part of this source release.

## NW-SSH-KEY-01 — protected Node SSH key runtime (2026-11-24)

Operator reports that the dedicated public Ed25519 key `denagate-node-setup`
has been registered in Arianet and the corresponding
`NODE_SSH_PRIVATE_KEY_B64` has been entered as a protected Runflare Secret;
deployment/process visibility must still be verified independently.
The first of two approved SSH-auth phases is runtime-only:
`prepare-ssh-runtime.sh` calls the optional, fail-closed key preparation
script. Verify the public fingerprint
`SHA256:y/drdp9P+7FscuHjq1ckcCjUjZhnuS+Chl9HJfYehZQ` before installing
restricted root-owned copies for PHP-FPM (`www-data`) and queue (`www`)
without group privilege widening. Missing/invalid secrets must not disrupt
the current password SSH path or application startup. No private key is
committed, entered in Telegram, stored in DB/Cache or sent to provider.

NW-SSH-KEY-02 (separate, **not in this PR**) adds a choice between password
and public-key authentication to the existing NW-01/02 UI, preflight and
installer, while preserving the current password path. No real SSH attempt,
Cloud purchase, installer write, Node/Host/DNS change, or Provider mutation
is authorized by the phase-1 runtime patch. Shell CI cannot verify actual
Runflare Secret delivery or a live VPS login.

## ARI-04A UX patch — choose existing SSH keys from Admin Bot (2026-11-23)

Scoped improvement to the merged ARI-04A GET-only quote: after typing the server
name, list the existing account SSH public keys as paginated inline buttons
instead of requiring manual numeric IDs. Use the existing Bearer token and
`ssh-keys:read`, validate that the selected key is still listed in the
actor-owned draft/page and refresh the pre-existing quote verification. Do
not display key material, enable SSH-key creation, implement a purchase, touch
Remnawave/Cloudflare or broaden ARI-04B/C. No new persistence or dependency.

## ARI-04A — Cloud VPS read-only purchase quote (2026-11-23)

Approved work is implemented for review in a separate PR: private Admin Bot choices for actual Cloud datacenter,
active/available plan and supported system image, safe name, existing public SSH key GET validation, and IRR
base-plan hourly/monthly/minimum-hours preview. No purchase callback, API POST, Production purchase enablement,
SSH installer changes or Node/DNS modifications. Exact target Node and live-cost approval remain ARI-04B/C.
Read-only quote must fail closed if the token lacks `ssh-keys:read` or a price/image is unverifiable.
**NW-01/02 currently require SSH password, while Cloud create uses public-key IDs;** this dependency
needs an explicit minimal solution before the live purchase/install handoff.
Canonical [ARI-04](050-ARIANET-CLOUD-ROADMAP.md#ari-04--planned-real-cloud-vps-purchase-and-existing-node-replacement-not-implemented).

## ARI — Arianet Cloud integration (authoritative delivery checkpoint, 2026-11-23)

**Current master:** PRs [#548–#559](https://github.com/DenaSon/skynet/pulls?q=is%3Apr+is%3Amerged+ARI) are merged (latest ownership fix [#559](https://github.com/DenaSon/skynet/pull/559), `56ca4576b24969f7f246ea68f3456e7b779ed48b`). **Normative detailed matrix, source-of-truth boundaries, live observations and next gates: [docs/050 — Arianet Cloud status / ARI-04 roadmap](050-ARIANET-CLOUD-ROADMAP.md).** Older ARI-01A/01B paragraphs below are retained for historical scope and are not current merge/config status.

- **Source complete:** ARI-01A GET API, ARI-01B narrow guarded POST transport, ARI-02A Admin Rich screens with live payload fixes, ARI-02B one-to-one Cloud→Node mapping, ARI-03A live GET IPv4 preview, ARI-03B durable staging-only single IP change, ARI-03C1 read-only Host/Node/DNS impact audit, ARI-03C2 staged coordination checkpoints, and PR #559 explicit Node-membership Host ownership correction. One Bearer token (`ARIANET_CLOUD_READ_TOKEN`); no `ARIANET_CLOUD_WRITE_TOKEN`. Production Cloud POST remains **hard-blocked** even if its default-OFF flag is misconfigured.
- **Operator read-only acceptance:** real Cloud/Telegram screens and first impact audit tested. The old 7-Host report included UAE/NL/other-IP Host associations from shared Profile/Inbound; PR #559 corrects target classification, but **its post-deploy real Telegram retest remains pending**. Production "no coordination plan" and absent Write buttons are expected, not proof of end-to-end connectivity.
- **Not completed/accepted:** no verified live Cloud create or IPv4 Write, no real coordinated Cloudflare/RW write, no real client handoff, and no Arianet-purchased replacement VPS. Fake-HTTP CI does **not** prove Provider live behavior.
- **Next scoped product direction — ARI-04, not yet implemented:** (A) read-only fresh IRR quote/datacenter/plan/image/existing public SSH key check and target Node preview; (B) separately reviewed, durable **single paid VPS create** with one-use root confirmation and a **purchase-only** Production gate, while all unrelated IP/Cloud POSTs remain blocked; (C) action GET readiness and reuse of supervised NW-01/02/03 plus NW-05 identity-preserving Node replacement, manual real-client acceptance and old-VPS retention.
- **Approval boundary:** the user intends to buy **one** Cloud VPS from the Admin Bot and replace a Node, but the exact NL/UAE target, plan, price, OS, SSH key and financial/time/rollback acceptance are not selected. No live charge, provider write, Production ENV activation or Node replacement is authorized by the documentation change. Require separate PR/green CI and transaction-specific approval before real spend, then separate cutover approval.

---

## ARI-01B — guarded Arianet Cloud write transport (2026-11-23; offline-only PR)

Add a narrowly scoped, default-OFF, separately credentialed Cloud API transport
for one-server creation and IPv4 replacement; accept only 201/202 action receipts.
No Admin handler, root confirmation flow, provider operation, new migration, scheduler,
Cloudflare change or live write. Ambiguous results remain uncertain with no retry;
future Application Actions must own approval, durable intent/reconciliation, cost
and IP freshness. See [ARI-01B scope](050-ARIANET-CLOUD-ROADMAP.md#ari-01b--narrow-cloud-write-transports-2026-11-23-source-pr).

## ARI-01A — Arianet Cloud read-only transport (2026-11-23; source PR)

Operator-approved incremental integration starts with a fixed-origin, GET-only Cloud
API client for catalog, bounded server inventory/details, networking/IP-change
status, cost and async-action history. No write-capable token, purchase, IP swap,
Cloudflare/Remnawave mutations, Telegram UI, migration, scheduler or new dependency.
The VPS `/api/v1` product is separate. Offline fake-HTTP tests and PR CI are
required; real read-only API acceptance with an independently scoped secret is
separate and pending. See [ARI-01A contract](050-ARIANET-CLOUD-ROADMAP.md).

## SUP-DIAG-02 — root-only private support IP and subscription history (2026-11-22; code under review)

Operator-approved **two-PR** completion, preserving the earlier exact service ownership, trusted root check and read-only diagnostics: [#529](https://github.com/DenaSon/skynet/pull/529) adds on-demand per-node IPv4/IPv6 details, country code, last-seen (Tehran/relative), bounded 10 newest IPs/node in 5-item pages and native copy; the original result overview stays IP-free. [#530](https://github.com/DenaSon/skynet/pull/530) completes the existing 24-record subscription history with request IP, sanitized User-Agent, response type/rule and four records/page. **No new Provider operation, automatic job, persistent PII, migration, dependency, Deniz permission, or Sales Bot exposure.** Neither observation proves live VPN connectivity. Preserve owner/RBAC checks, existing connection gate/TTL/idempotency and short-lived Cache. CI, separate live private Telegram/API testing, reviewed merge and Production rollout evidence are required before closing. Full scoped safety/acceptance: [docs/049](049-SUPPORT-DIAGNOSTICS-SUP01.md).

## SUP-DIAG-01 — root-only service diagnostics (2026-11-22; merged source baseline)

The operator approved extending the existing customer 360 Admin service detail with three on-demand root-only read diagnostics (per-user 1/7/30 calendar-day traffic/top nodes, safe subscription request timestamps, accessible node state from existing Filtering Center), an overview and a separately gated connection-observation POST + GET job result. Stacked **Draft** PRs [#525](https://github.com/DenaSon/skynet/pull/525) → [#526](https://github.com/DenaSon/skynet/pull/526) → [#527](https://github.com/DenaSon/skynet/pull/527). All source PRs #525–#528 have since merged; production acceptance remains separate. No additional provider mutation is authorized. No migrations, new scheduler, customer-facing diagnostics, HWID, or Deniz integration. The connection job gate is OFF by default and requires separate live approval. Preserve current owner/RBAC protections and prior Admin/Sales behavior. Full safety, testing, staging and rollback contract: [docs/049](049-SUPPORT-DIAGNOSTICS-SUP01.md).

## CF-03 — selected Cloudflare A-record assignment in Node setup (2026-11-17; operator-approved)

**Approved two-PR scope:** Extend the existing NW-01 → NW-02 → NW-03 flow so the trusted private Super Admin can choose either one existing Cloudflare A subdomain or create a new subdomain under an already allowlisted Zone. The original public IP remains the SSH and Remnawave Node address. Only after Node registration is confirmed and the Node is connected+enabled may the operator separately confirm the DNS assignment.

- **Existing A record:** retain the selected record ID and hostname during installation; after the Node is registered and connected, fetch the current unique editable public A record and show its then-current IPv4 and Proxy state in the separate confirmation. Revalidate that exact confirmation snapshot under the shared hostname lock; PATCH only that record's content and preserve its current Proxy state. Mark the existing NW-02 Cache checkpoint dnsStage=uncertain before PATCH; never retry an ambiguous write; reconcile by GET only and verify record ID, hostname, target IP and preserved Proxy state.
- **New subdomain:** validate a strict subordinate hostname and use the existing DNS Only/TTL Auto A-record POST path. Never PATCH a different record to satisfy a new hostname. A matching existing DNS Only record may be reused; conflicting A/CNAME/multiple records fail closed.
- **Safety:** retain existing Super Admin authorization, allowlisted Zone verification, Cloudflare independent default-OFF write gate, one-use confirmation, exact fresh snapshot, shared per-hostname lock, and no-blind-retry behavior. A duplicate A/CNAME or other record at the selected hostname blocks assignment. Only a verified DNS stage allows the existing disabled Host to use the FQDN. Existing IP-only flow, SSH identity, Node management port 2222, profile/inbound, Host port, and all existing Node/Host/DNS management routes remain unchanged.
- **PR-1 backend:** validated non-secret DNS selection metadata in the existing installation Cache, exact unique-A read, guarded PATCH with pre-write uncertain checkpoint, GET-only reconciliation and focused application tests.
- **PR-2 Telegram UI:** allowlisted Zone selection, paginated selectable A records, stale callback protection, explicit “create new subdomain” and “continue without domain” paths, old/new IP + Proxy-preservation preview and independent DNS confirmation. The structured existing-record catalog is Persian RTL Rich-first with a compact table and contextual footer; Telegram Rich delivery failure uses the same authorized record snapshot and inline keyboard in the native HTML fallback. Short input prompts and one-line errors remain native. No schema migration, Composer dependency, new Cloudflare client, ENV flag, background job, production DNS/Provider/VPS write or automatic merge.
- **Acceptance:** source tests cover Rich send/edit payloads, native fallback parity, hidden non-A data, existing A update, preserved Proxy, no-op, stale/multiple-record rejection, ambiguous PATCH/no replay/GET reconciliation, new A POST behavior, malformed selection, role/zone/write gates, stale UI callbacks, new-name creation and IP-only regression. Run full PHP 8.4/8.5, PHPStan, Pint, MySQL CI for each PR. Fake HTTP/Telegram tests are not live Cloudflare propagation, real Telegram client rendering or client egress acceptance. Master merge and Production rollout remain separate explicit approval gates.

## NW-02 — five-minute per-IP installation admission lease (2026-11-17; operator-approved)

- `nw02:host:<public-ip>` is an atomic admission reservation that prevents duplicate enqueue attempts for the same VPS. Its TTL is fixed at **five minutes**; it is not the detached install runtime or a multi-hour workflow lock.
- Keep `nw02:status:<id>` and `nw02:last:<actor>` as three-hour recovery/status checkpoints. The encrypted SSH credential remains on its existing two-hour TTL and is deleted after the remote installer is verified as `running`. These records are not per-IP locks and must not be shortened as part of this correction.
- Reservation expiry must never trigger an automatic retry. Preserve the single-attempt queue launcher and an atomic remote `flock` around the preflight/write window; it refuses pre-existing `/opt/parsa-node-install/status`, `installation-id`, Compose/ENV files or the `remnanode` container before writing and closes the concurrent-bootstrap race after the short Redis lease expires. The SSH bootstrap writes the opaque installation identifier to `/opt/parsa-node-install/installation-id`; status polling for new checkpoints must match that identifier before accepting the remote state, so a later request cannot adopt an earlier request's `running` status. Pre-deploy checkpoints without the binding flag retain legacy status polling. The OS lock is released when the SSH bootstrap command exits; the detached installer continues independently. An uncertain launch remains a manual status/reconciliation decision; never blindly replay SSH installation.
- Regression coverage: duplicate enqueue for the same IP is blocked during the five-minute lease; the lease expires after five minutes while the status/recovery checkpoint remains available; uncertain outcomes are not automatically retried.

## NW-05 — identity-preserving replacement of an existing Node server (2026-11-17; operator-approved)

**Goal:** Replace a filtered/failed VPS without deleting and recreating its Remnawave Node. Start from the existing Node detail, choose either a preinstalled, running Remnawave Node or the existing automatic installer for a blank VPS, preserve the Node UUID, active Config Profile, every active Inbound and all Host UUIDs/settings, then move every unique existing Node/Host hostname to the new public IPv4.

- **Address semantics:** Production Nodes currently use domain-valued address fields (for example fr.coreflare.ir), not the VPS IP. Preserve those domain values and move their existing Cloudflare A records. Only when a Node address is a direct IP may the existing Node be updated by PATCH, and only that field may change. The current installer is fixed to Node management port 2222; other Node ports fail closed.
- **Host discovery:** Use explicit Host.nodes UUID membership when present. For legacy Hosts with nodes: [], first exclude a Host whose normalized address exactly matches another Node's management endpoint from the same bounded Node inventory; that is positive peer-ownership evidence even when Profile/Inbound IDs are shared. For all other candidates, infer association only when both the selected Node's active Config Profile + Inbound UUID and the current public endpoint match (exact direct IP or one unique allowlisted Cloudflare A record resolving to the old IP). Never infer from display names, profile alone or inbound alone. If that evidence is incomplete/ambiguous or a mismatched endpoint cannot be attributed to a peer Node, stop before writes. Inspect the complete Host inventory and all Node management addresses; reject a hostname used by any Host outside the selected Node, any unassigned Host, or another Node's management endpoint. Also reject a proposed new IPv4 already assigned to any peer Node, including disabled or disconnected records, during preview; the final direct-IP Node PATCH repeats this collision guard. Preserve every selected Host UUID, port, profile, Inbound, SNI/security setting and status. Revalidate the existing Node identity and full Host inventory immediately before each write. Before the final direct-IP Node PATCH, GET every transferred A record again and verify hostname, target IP and preserved Proxy state.
- **DNS preview:** Include the Node management hostname and all associated Host hostnames. Every hostname must be in the existing Cloudflare allowlist and have exactly one editable public A record whose content equals the old server IP. Node management DNS must remain DNS Only; Host Proxy flags are preserved individually. Conflicting A/CNAME/AAAA, out-of-zone names, mismatched old IPs, shared Hosts and direct-IP Hosts not matching the old IP fail before writes.
- **Prepared Node path:** The manual replacement wizard may select a Linux server where Remnawave Node is already installed. Reuse NW-01's pinned SSH identity/authentication with root access, then perform only a basic read-only check: Linux host, Docker CLI/daemon available, remnanode container running and image remnawave/node. Do not probe port 2222, client-facing ports or the new VPS's Inbound reachability before activation. Existing Inbound UUIDs are still read from the current panel inventory solely to preserve the old Node configuration; they are not tested as live services on the new VPS. Do not fetch a new key, queue an installer, write to SSH or mutate the VPS. Create only a credential-free running checkpoint in the existing NW-02 cache format, marked preparedNode; the final NW-05 preview and cutover remain unchanged. The purchased Cloud VPS path continues to use the automatic installer.
- **Transfer:** Only after the automatic installer reports running or the prepared Node's basic container check succeeds, show the exact Node UUID, old/new IP, preserved Host count, all hostnames and each Proxy state for one-use confirmation. Move DNS and direct-IP Host endpoints first; for a direct-IP Node, PATCH only its address last. Revalidate the full Host inventory before each write. Checkpoint each provider write as uncertain before dispatch; verify by fresh GET. Never repeat an uncertain write; recovery is GET-only. The panel's connected flag is informational, not proof of client reachability: remain in an explicit client-test stage until the operator tests a real client from a user network and confirms it. Never delete/disable the old VPS automatically.
- **Completed replacement cleanup:** Only after the trusted operator confirms a real working client connection and NW-05 saves `completed`, clear that exact operator's `nw02:last:<actor>` recent-setup bookmark. Keep the three-hour NW-02/NW-05 status and recovery checkpoints unchanged; preserve any newer unrelated bookmark and retain unfinished/uncertain replacement shortcuts. The recent-setup menu also recognizes previously completed replacements without replaying provider writes.
- **New Node creation:** Existing NW-01/NW-02/NW-03 creation path remains separate and unchanged.
- **No schema migration, Composer dependency, new provider client, billing/subscription changes, new background job, parallel installer or production write during code implementation.**
- **Acceptance:** Feature tests must cover the prepared-node path (Linux and Docker/container/image only, no Node-port probes, no queue, no credential checkpoint), existing automatic installation parity, explicit and legacy empty Host membership (inbound + address evidence only), shared Host membership, cross-Node hostname reuse, full-inventory changes after preview, multiple Host domains, preserved Proxy, mismatched DNS, no write on failed preview, one-shot DNS writes, ambiguous write reconciliation without replay, direct-IP Node path, destination-IP collision with disabled/stale peer Nodes before writes, informational panel status vs explicit client-test acceptance, Rich-first confirmation/status with native fallback parity, role/feature gates and existing NW-01–NW-04 regressions. Full PHP 8.4/8.5, PHPStan, Pint and MySQL CI are required. Mock tests are not a real Remnawave/Cloudflare/SSH/Telegram acceptance test. Production replacement requires a separately controlled live VPS test with the old VPS retained for rollback.

## Reseller catalog volume — 1–500 GB correction (2026-11-12)

**Approved single-PR follow-up:** Remove the effective 100-GB hard stop from Admin base-product validation, legacy Sales quotation and Telegram free-form entry, and align new finite-volume managed plan definitions and copyable builder examples with the **500-GB** ceiling. Preserve existing 100-GB product settings unless an operator explicitly adjusts them; keep approved prices, existing orders, role authorization, one-time confirmations, provider writes and payment paths unchanged. See [context checkpoint](000-CONTEXT.md#sales-catalog-and-reseller-builder--500-gb-configuration-boundary-2026-11-12). Test 500/501 boundaries in Admin Bot, Sales quote, reseller builder and Telegram. Run full CI before any master merge; real Telegram/Provider checks remain separate.

**2026-12-18 rollback:** The operator withdrew PR #788's 1000-GB expansion and approved restoring the **500-GB** global finite-volume ceiling. Preserve all deployed catalog records, tariff and Squad bindings, sold-plan revision protection and payment/Provider behavior. Require 500/501 boundary tests and a read-only production check for any product, plan or order above 500 GB before merge. No migration or catalog mutation.

## Feedback-driven incremental delivery — accepted strategy and completed receipt loop (2026-11-12)

**Standing prioritization strategy:** **Feedback-Driven, Evidence-Based, Incremental Development** ([standards](004-STANDARDS.md#feedback-driven-evidence-based-incremental-development-normative)). Real customer/operator reports initiate **read-only verification and scoped proposals**, not a bypass of approved phases, explicit operator approval, review/CI, finance/Provider safeguards or automatic-Production-deploy risk. Use the smallest reversible PR, observe genuine effects and separate a single success report from aggregate evidence; no new feature is authorized merely by this strategy.

**Completed source increments** (all merged to `master`): [#467](https://github.com/DenaSon/skynet/pull/467) and [#468](https://github.com/DenaSon/skynet/pull/468) add verified RW service identifiers and Admin status-operation history/audit; [#469](https://github.com/DenaSon/skynet/pull/469) adds trusted-root pending-order receipt reminders through existing Sales Bot private chat **without username**; [#470](https://github.com/DenaSon/skynet/pull/470) fixes Redis string-versus-integer confirmation; [#471](https://github.com/DenaSon/skynet/pull/471) polishes customer text and uses the green native receipt CTA. Latest [post-merge CI](https://github.com/DenaSon/skynet/actions/runs/43182056429) succeeded. The operator reported **one customer sent a missing receipt after receiving the reminder**. This does **not** quantify effectiveness and does not verify bank credit or the later green-button appearance for that buyer.

**Closed scope / safe follow-up:** No new schema for receipt follow-up, no automatic money approval, wallet effects, Provider writes, privilege expansion, automatic timed reminders or speculative dashboards. Further measurement (unique reminders sent, later valid receipt claims, failed delivery and time-to-claim) is **an unapproved discovery candidate**, to be separately scoped, authorized, tested and privacy-checked if actual need emerges. Keep historical planning below as historical checkpoints rather than reopening completed work.

## Deniz Business support — scoped incident correction (2026-11-10; PR review)

The operator approved **4× Business-only request limits** (20/customer/10 minutes, 80/customer/day, default 200 total/day), plus a targeted code review and privacy-safe observability for silent replies. Existing 5/20/50 figures below remain historical for the already merged baseline; they are not the limits proposed by this correction. Do not change manager quotas, human-handoff/permission checks, one-shot replay controls or the 24-hour Telegram reply rule. A pre-existing explicit Runflare global-quota ENV override of 50 must be updated separately after review or it keeps the old shared cap. No new migration or worker. PR CI and post-merge Runflare acceptance are separate. See docs/045.

## Deniz AI — baseline v1 accepted; development paused (2026-11-10)

**Product decision:** The operator considers Deniz's Telegram Business customer support and trusted Super Admin management-group financial/strategy assistant useful and stable for a **baseline v1**. No major blocker was reported in current live usage. Close the active AI feature-development phase; do not start new AI features, models, providers, finance actions, commands, migrations or architecture changes without a fresh scoped approval. Bug fixes remain separately reviewed and tested.

**Source checkpoint:** [PR #446](https://github.com/DenaSon/skynet/pull/446) merged into `master` as `4b995ba7c653a6a2ba140606233d6a31a24b6dcc`. [Post-merge CI](https://github.com/DenaSon/skynet/actions/runs/42775938075) passed PHP 8.4 (1,758 tests / 12,446 assertions), PHPStan, Pint, MySQL and the frontend checks. These are source-level results, not independent verification of production deployment SHA or a formal live AI evaluation. See [support baseline](045-AI-FOUNDATION-GROUP-ROADMAP.md) and [executive decision-intelligence baseline](046-DENIZ-EXECUTIVE-FINANCIAL-ROADMAP.md). No new implementation is authorized by this status entry.

## AI / Deniz — foundation, management group and Telegram Business support (merged through #437, 2026-11-09)

**Current development contract:** [Deniz AI implementation and release checkpoint](045-AI-FOUNDATION-GROUP-ROADMAP.md#current-implementation--authoritative-snapshot-2026-11-09). AI-01/AI-02A/AI-02B and the subsequent Business intake, root-only settings, live-rights-checked customer reply job, handoff, bounded cache context, safe HTML formatting, quota notices and support-only consultative sales tone are in `master`. Management-group quotas are now **25 per actor/10 minutes and 250 group-wide/day**; private Business customers remain at **5/10 minutes, 20/day per customer and 50/day globally**. The exact source and test boundary, runtime switches, validated owner ID, role checks and rollback are listed in `docs/045`. **No new agent tools or direct finance/provider mutations are authorized.** The [post-merge master Tests run 42683930764](https://github.com/DenaSon/skynet/actions/runs/42683930764) passed; this does not prove that Runflare deployed that SHA or that real client behavior after the latest merge was accepted. Earlier planning sections in this roadmap are historical rather than the current feature status.

## FLT — Filtering Monitoring Center (approved plan; implementation NOT started, 2026-11-07)

**Normative four-phase roadmap:** [docs/043-FILTERING-MONITORING-ROADMAP.md](043-FILTERING-MONITORING-ROADMAP.md). Based on the operator's two delayed Node-access incident detections, deliver a **clean, extensible, scalable, minimally complex and secure** Admin-only filtering center. FLT-01: one non-destructive migration with `filtering_checks` + `filtering_incidents`, shared idempotent incidents and automatic retention (raw results >24h; resolved incidents >24h after resolution; active incidents retained; prune every five minutes). FLT-02: each minute, warn if either per-Node online users = 0 on two valid consecutive observations **or** RX = TX = 0 on two valid consecutive observations, gated by recent activity and unknown-data safeguards; one alert per incident and verified recovery. FLT-03: every five minutes Iran Check-Host TCP observations with bounded polling, coverage/diversity requirements and temporal confirmation; probes are not proof of end-to-end VPN protocol success. FLT-04: native red «فیلترینگ» button in trusted root Admin Bot, RTL Rich-first and safe fallback, compact module status/history and guarded manual checks. **One separate PR and explicit start instruction per phase**; fake HTTP/Telegram CI is not live acceptance. No code, migrations, schedules, provider requests, UI, configuration or deployment changes are authorized by this documentation-only plan.

## Node management port — fix for ready-Node registration (2026-11-07)

**Approved corrective scope:** Resolve observed Sydney Node registration where the manual «ثبت نود آماده» wizard submitted an RW Node without `port`, despite the Node listening on 2222. Require one explicit management-port entry, validate 1–65535 at the UI and Application Action, show it in confirmation, and send `port` for every new RW Node; suggest 2222 but allow a different installed port for externally prepared Nodes. Preserve the automatic NW-01/02/03 installer-fixed `NODE_PORT=2222` and explicit NW-03 POST; label SSH versus management port in previews. Do not modify existing nodes or add port editing, change inbound/Host ports, secrets, settings, financial actions, Cloudflare, dependencies or migrations. Acceptance: mocked POST parity with manual default/custom port and automatic 2222, invalid/missing-port no-POST protection, token replay/revocation and existing suite/CI PHP 8.4/8.5, PHPStan/Pint/MySQL; real RW/Telegram production behavior is a separate operator smoke.

## KPI improvement follow-up — phase 1 only (2026-11-06)

Approved plan: (1) complete period comparisons and average order value; (2) accurate sales-channel data; (3) direct/reseller and concentration presentation; (4) concise management narrative. Only phase 1 is authorized and implemented in this source change; later phases require separate authorization. Preserve canonical financial/date semantics and existing UI access/navigation. Acceptance and release boundaries: [docs/042](042-DENABAN-DECISION-DASHBOARD-ROADMAP.md#kpi-improvement-follow-up--approved-four-phase-plan-2026-11-06).

## DENABAN-MGMT — reliability and separate KPI dashboard (approved 2026-11-05)

See [docs/042-DENABAN-DECISION-DASHBOARD-ROADMAP.md](042-DENABAN-DECISION-DASHBOARD-ROADMAP.md). Four independent phases: (1) health completeness, accessible paginated paid-fulfillment review and overdue detection, low-priority manager-notification noise suppression **without deleting history**; (2) Denaban RTL Rich layout ordering: finance, users, attention, network; (3) canonical read-only growth comparisons for settled sales and new registrations; (4) a **separate** native Rich KPI screen with daily/weekly/monthly inline selectors. **Phases 1–3 are merged (#374, #375, #376); phase 4 adds only a separate private Root Rich KPI dashboard, its three period callbacks and regression tests.** No provider/payment writes or extra KPI surface inside Denaban.

## SALES-CONTACT-UX-01 — persistent Telegram self-contact in Panel and Trial (2026-11-04)

**Approved bounded fix:** The private Sales Bot Panel application and Trial intake retain their existing owner-bound native `KeyboardButton(request_contact=true)` and *unchanged strict server-side validation*. Share the existing `ReplyMenuRenderer` contact-keyboard construction with `is_persistent=true`, `one_time_keyboard=false`, resized native controls and a short placeholder; this requests better Telegram client visibility, but cannot force the client's keyboard drawer open. Add a compact inline «🔄 نمایش دوباره دکمه» rescue action next to the intake prompt, with fresh private-chat/actor/active-stage checks and without resetting the original ten-minute Panel or five-minute Trial clock. Reject/unsupported text reissues the native contact keyboard while retaining the valid draft. Expired or unsolicited Contact restores the ordinary Sales keyboard and gives appropriate restart routes without consuming the phone. Successful verification, cancellation and navigation continue to restore the normal Sales keyboard. No sharing of Contact payloads or phone numbers in logs; no relaxation of exact Telegram user-ID matching, Iranian mobile validation, roles, trial flags, minimum wallet or one-use claim. Original purchase, payment, provider and Admin routes unchanged.

**Acceptance:** Native reply payloads show `request_contact=true`, `is_persistent=true`, `one_time_keyboard=false` for both flows; retry button, stale/forged/expired callback, unsolicited/foreign/self Contact, cancel and navigation, and Sales-only route isolation are covered by regression tests. CI/fake Telegram confirms bot payloads, not guaranteed auto-expansion on all Android/iOS/Desktop Telegram clients. Operator verifies on affected actual devices before full live sign-off.

## OPS-SET-01 — three runtime settings in trusted Admin Bot (2026-11-04)

**Approved scope:** Move only `SALES_PANEL_MINIMUM_WALLET_TOMAN`, `TRIAL_ENABLED` and `TRIAL_DAILY_LIMIT` into existing `spatie/laravel-settings` (typed `operational` group), exposed as three settings in a compact Admin-only `🧰 تنظیمات عملیاتی` menu with Rich-first RTL summary, short inputs/toggle, preview, one-use confirmation, current-root permission recheck and log audit. **Explicitly excluded:** `TELEGRAM_ADMIN_NOTIFICATIONS_TOPIC_ENABLED` stays ENV-managed; no topic menu, notification routing, unrelated toggles, secret settings, Provider credentials or dependencies change.

**Safety:** Native Spatie settings migration seeds the **effective deployed Laravel config** values (not code defaults or hard-coded 550000) with strict prevalidation; preserves operator edits on rollback. Before migration, typed nullable defaults allow fallback to *existing* effective Laravel config; after migration, incomplete settings fail closed rather than silently reverting to ENV. Validate positive whole-toman minimum and strict daily limit 1–1000. Business checks stay in the existing Sales Panel/Trial Actions and Workers, reread Spatie Settings at the decisive boundary (no stale display-only permission). Changing the minimum never debits wallet or invalidates existing applications. Disabling new trials stops new reservations/activation, **but does not hide already active tests or suppress existing expiry/warning monitoring**; the existing Remnawave explicit Squad/global writes gates remain mandatory. Daily limit keeps the current dual reservation/activation SQL locks and Tehran-day counters. No settings mutation/provider writes as part of PR/deployment.

**Acceptance:** unchanged existing Admin Bot settings and Topics, isolated callbacks, private trusted-root and revocation/replay/changed-value denial, bootstrapping from ENV on first rollout, failed/missing settings, settings persistence, repeated worker reads, existing Sales UI/Trial permissions, Rich/native fallback, CI PHP 8.4/PHPStan/Pint and settings MySQL migration/rollback; Production deploy requires confirmation of effective stored values and live Admin UX.

## FIN-REV-01 — guarded reversal of unused, invalid wallet top-ups (approved 2026-11-04)

**Scope:** The existing Admin Bot customer wallet detail gains «↩️ اصلاح تراکنش», which opens bounded/paginated source top-ups, a per-top-up guarded eligibility review, mandatory 1–200 character reason, RTL Rich confirmation with native fallback, and a one-use root-only 3-minute confirmation. No user-visible implementation terms. Explicitly block if any wallet-liability *debit posting after the original credit*, regardless of later replenishment, if insufficient balance, if the original verified receipt/unique bank claim/balanced ledger evidence is missing, if the customer is ineligible, if already corrected, or if the wallet balance changed after preview. The decisive action locks wallet/postings and source top-up under a transaction, following purchase lock order; all checks repeat at apply time.

The Billing Action inserts one unique balanced `billing_journals(kind=topup_reversal, idempotency_key=topup_reversal:{id})` with postings `wallet_liability debit` and `cash_clearing credit` and marks the now-invalid top-up `voided`, all in one atomic transaction. Additive `billing_topups` audit fields `reversal_reason`, `reversed_by`, `reversed_at`, `reversal_journal_id` preserve link to the correction; original receipt, original journal/postings, verified bank reference/claim remain immutable. Existing cash reporting excludes voided receipts, and ledger-derived balances include new reversal postings. The correction is **not a bank refund** and must only be used after independent verification that the originally approved bank deposit was invalid/never received; it does not reverse legitimate receipts or move money.

**Explicitly excluded:** manual correction of spent credit; automatic purchase refund/status transition; subscription/provider enable-disable; arbitrary negative balances, gift credits, partial reversals, bank account reconciliation, new permissions/settings/packages, automatic notification or broad Admin UX changes. A spent deposit displays «نیازمند بررسی» with no write. Validate trusted root + private Admin bot, actor revocation, forged/stale/replayed tokens, source ownership, amount/balance, race, original evidence, no double reversal, MySQL migration/rollback and real Telegram Rich/fallback. No real wallet adjustment is authorized as part of deployment/testing; source tests are not bank/provider/Telegram production acceptance.

## FIN-CREDIT-01 — verified manual wallet credit (operator-approved 2026-11-04; source PR)

**Scope:** One red `افزایش اعتبار` action on the trusted Super Admin's existing wallet detail for active member/reseller; amount / verified bank reference / required reason / Rich preview / one-use explicit confirmation, using existing billing topup approval and journal. Distinct `admin_verified_bank` origin plus mandatory reason via additive safe migration; unique bank reference across Sales + Billing, balanced ledger, no duplicated callback charge. Show auditable details in wallet history; split ordinary and manager credit amount/count in the existing 7/30/all cash-receipts report without inflating sales, profit or cash receipts. Test RBAC revocation, grouped bots, invalid/duplicate bank refs, retries, atomic rollback, old report compatibility, Telegram Rich/fallback, migration and MySQL. **No gifts, manual debit, refund, order settlement, new reports page, provider writes, settings toggle or financial data repair.** The Finance UI remains entirely separate from remote payment verification; a human must independently verify the bank receipt. Merge/deploy only after CI and final review; real Telegram/device QA is separate.

## ADMIN-USERS-01 — Super Admin user segment and financial rankings (2026-11-04; PR #367)

**Operator-approved phase 1 only:** Extend the existing Telegram Admin user directory with ordinary-member filtering and highest wallet balance / highest settled purchase amount, independently by all/member/reseller. Keep newest-first default and preserve legacy delegated-admin directory/search and all profile/status navigation. Root-only for all new filters/rankings; no new finance/report abstractions, schema, dependencies, writes or changes to Provider. SQL sort precedes existing 20-user pagination; verified ledger and bank/wallet settlement sources, stable tie-breaker, zero balances and paid/refunded distinctions are acceptance criteria. Unit/feature tests and CI are source-level evidence, while real Telegram client QA remains a separate gate. **Additional filters (last purchase, wallet balance presence, no purchase, active/inactive) were explicitly declined on 2026-11-04 and are out of scope; do not plan or implement them without a new user request.** See [Admin user directory UX identity](017-TELEGRAM-UX-IDENTITY.md).

## ADMIN-UI-01 → ADMIN-UI-04 — four-phase Telegram Admin modernization (approved 2026-11-02)

[Authoritative phased roadmap and mandatory Telegram Rich-first UI standard](041-ADMIN-TELEGRAM-RICH-UI-ROADMAP.md). ADMIN-UI-01: overview + 7/30-day sales/people reports, Rich RTL compact tables and native fallback. ADMIN-UI-02: user details + display-only synthetic Telegram email cleanup; no email migration. ADMIN-UI-03: authorized wallet and financial read screens, no ledger changes. ADMIN-UI-04: panel applications, notification failures and fulfillment queue *presentation only*. Each has independent PR, regression, CI and actual-client acceptance; retain all actions, keys, data and short footers. Mandatory for future structured Admin/Sales Telegram UI: native Telegram Bot API Rich-first as supported by installed Nutgram; exceptions for minimal native prompts and compatibility require review and fallback parity tests. Start implementation with **ADMIN-UI-01**; no bulk implementation is authorized inside one PR.

## DEMO-01 → DEMO-03 — read-only reseller Mini App preview (2026-11-02)

**Plan recorded; implementation awaits separate operator approval.** [Detailed Demo roadmap / security & acceptance](040-DENAGATE-LIVE-RESELLER-DEMO-ROADMAP.md): DEMO-01 isolated `live.denagate.ir/demo` signed shell with labeled example dashboard/services/credit/reports and no operational actions; DEMO-02 live published reseller **preset** prices via read-only current-revision Sales pricing and one compact Sales Bot preview entry; DEMO-03 actual Telegram iOS/Android client QA, regression and controlled rollout. No Demo Role, migrations, member↔reseller switching, change to the existing reseller admission threshold/approval, finance or Provider operations. CI and device acceptance are independent gates.

## DenaGate Live review follow-up — 2026-11-01

Operator approved two phases: service confirmation cleanup + customer-name search; then preset quote simplification, order follow-up and Persian auth/session recovery. Scope and acceptance: [039](039-DENAGATE-LIVE-REVIEW-FOLLOWUP.md). Source work and CI do not establish live Telegram/financial/Provider acceptance.

## DenaGate Live — performance roadmap (2026-11-29)

Follow the bounded, independently reviewed sequence in [docs/033-DENAGATE-LIVE-MINIAPP.md](033-DENAGATE-LIVE-MINIAPP.md): LIVE-PERF-01 measurement → 01A reseller service read batching (merged PR #645) → 01B sales-report Island pilot → 02 selective section separation → 03 query/calculation optimization → 04 evidence-led Lazy/Defer review → 05 iOS/Android/Desktop acceptance. Each increment requires its own scoped PR, regression tests and CI; no broad rewrite, new dependency, persistent financial cache or unapproved production behavior.

## Node TCP Latency — monitoring phase 2/2 (2026-10-30; live discovery correction)

TCP probing continues to reuse the existing one-minute Laravel Scheduler, existing network:tcp-probe Artisan command and three-minute Cache-based UI reads. The earlier static DENAGATE_NODE_TCP_TARGETS mapping was rejected: Node UUIDs, public IPs and eligible direct ports must follow Remnawave changes automatically, **without new environment variables or manual Pod edits**.

Each scheduled check performs read-only RW NodesController_getNodes + HostsController_getHosts. Only current non-disabled Nodes with one safely resolved public IPv4 can be probed. Each candidate Host must be enabled, have a valid port and resolve to **exactly the same public IPv4 as the Node**; hosts behind CDN, ambiguous/multiple DNS records, private/reserved/special-use addresses, unmatched or unsupported records are excluded. Active inbound UUIDs are checked when RW supplies those fields; live RW returns configProfile.activeInbounds as a list of objects with uuid fields (older string UUID lists are still accepted). The Hosts nodes collection can be empty, so membership must not be inferred from it. The available direct Host port is selected deterministically (443 if present, otherwise the lowest). No Node management port (e.g. 2222), hard-coded Node IP, arbitrary hostname input, secret, open network scan, provider write or new dependency is introduced. Max 10 eligible Node probes and 100 Host DNS checks per scheduled run; each TCP connect has a two-second timeout.

The Admin Bot only reads cached ok/failed/unknown TCP observations and their timestamps; a Telegram button never triggers DNS or socket work. A changed Node IP/Host mapping is adopted on the **next scheduled run** once RW and DNS agree; old readings can remain displayed for up to the three-minute TTL, then show unknown. A successful TCP connect is not a VPN handshake or ping from Iran; failures do not automatically change node state. If RW/DNS is unavailable, do not use old fixed targets or guess direct ports.

Rollout verification: run php artisan network:tcp-probe, inspect php artisan schedule:list and open private Admin Monitoring; confirm the four actual RW Nodes are discovered, the chosen direct ports are correct and the same shared Cache is visible to Scheduler and Telegram. Real RW response schema and live Telegram rendering must be verified separately from mocked CI. To pause monitoring, disable the network:tcp-probe schedule entry (no new env config was added); the cache expires naturally.

## Network Rich Monitoring — phase 1/2 (2026-10-30)

Approved scope: Admin Bot root-only «وضعیت سرورها» and «مانیتورینگ» receive RTL Rich dashboards with compact native tables and optional expandable panel/traffic details. Existing overview, node metrics and MET-02 authorized read Actions, all node/host/profile/DNS/report callbacks and financial/provider-write guards remain unchanged. Both screens retain an explicit simple native fallback callback and fall back after Telegram Rich errors.

The monitoring page displays the *total measured consumption of all nodes* over the trailing seven and thirty complete UTC calendar-day windows. One existing MET-02 thirty-day history read supplies both totals; missing days, malformed series, absent provider data or overflow must show «نامشخص», never zero or a guessed partial sum. The current today usage, connected-node and online indicators stay visible. Only the approved historical read adds a provider GET; it is never a new monitoring engine, stored dataset or background job. No TCP probe yet: that is **phase 2**, with a separate approved PR and vetted addresses/ports.

Acceptance: targeted read-only/RBAC and fake-Telegram Rich/native tests, PHP 8.4, Pint and PHPStan CI, then an operator-confirmed real Telegram visual check. CI is not proof of live client Rich formatting. Phase 2 must not be merged automatically as part of phase 1.

## Admin Denaban Rich dashboard (2026-10-28; approved scope)

Operator-approved independent Admin Bot UX-only patch: existing root-only `denaban:show` displays RTL Rich with compact two-column tables for attention/finance/people, visible connected-node counts, bounded foldable node details and accounting cautions. `denaban:simple` preserves the original authorized HTML view and all existing navigation; Rich transport failures report and fall back. No change to read Actions, source-of-truth totals, RBAC, callback destinations, business operations, database, dependencies or provider writes. Test both render modes, revoked actors, unavailable provider counts and legacy callbacks; PHP 8.4 tests, PHPStan and Pint + live Telegram iOS acceptance required before marking client rendering verified. This Admin change is explicitly separate from Sales UX 01–09.

## Rich UX roadmap for Sales and reseller (2026-10-27; documentation-only)

The operator approved **nine sequential, separately accepted UX phases**, starting with promoting the already field-tested opt-in service-detail Rich preview to the default (Phase 01), then tutorials (Phase 02) and catalog/in-content purchase CTA pilot (Phase 03). Later phases cover home/account/referrals, wallet/orders/renewal presentation, trial/support, reseller builder, reseller reports/customer management, and final cross-screen review. The complete scope, security invariants, fallbacks, tests and operator acceptance gates are specified in [docs/032-SALES-RICH-UX-ROADMAP.md](032-SALES-RICH-UX-ROADMAP.md). **Do not implement or advance a phase without the next explicit operator instruction and prior phase's actual Telegram acceptance.** Super Admin/Admin Bot is excluded. This paragraph documents the roadmap; it makes no claim that any of Phases 01–09 has been delivered.

**CI prerequisite completed:** [PR #253](https://github.com/DenaSon/skynet/pull/253) merges faster PR checks while retaining full PHP 8.4 tests, PHPStan, Pint, conservative MySQL/Redis rules and nightly PHP 8.5. CI and real-client acceptance remain distinct.

## Sales Panel setup tutorial (2026-10-27)

Source adds an ordinary-member-only tutorial entry, readable three-step setup instructions, retained-credit explanation and existing credit/request CTAs. Revalidate stale guide callbacks after role changes; preserve representative training and all payment/approval rules. No migration or ENV change. Source tests/CI and real Telegram display acceptance are separate.

## REF-03 source checkpoint (2026-10-26; stacked, pending CI and merge)

REF-01 [#244](https://github.com/DenaSon/skynet/pull/244) and REF-02 [#245](https://github.com/DenaSon/skynet/pull/245) remain unmerged. REF-03 adds the existing Telegram notification outbox within the atomic reward ledger transaction, private Sales delivery and owner-scoped invite statistics/terms. Notification replay does not re-credit wallets; suppressed notices stay suppressed. No provider call, new schema/dependency or public activation. Keep `REFERRAL_REWARDS_ENABLED=false` and explicit UTC rollout empty until approved live acceptance. [Contract and recovery](031-REFERRAL-REWARDS-PLAN.md).

## REF-02 source checkpoint

Durable activation capture and queued reward processing implemented on REF-01, including recovery and safe status counts. No notification/UI yet, no rollout or Production operation. [Scope and acceptance](031-REFERRAL-REWARDS-PLAN.md).

## Referral rewards — REF-01/02/03 (approved 2026-10-26)

REF-01 implements internal policy, additive award evidence, SQL lifetime cap and balanced wallet credit/cost; default disabled and no production callers. REF-02 durable successful-purchase integration and REF-03 notification/invite UX remain pending. [Approved scope and acceptance](031-REFERRAL-REWARDS-PLAN.md).

## TRIAL-01–03 source milestones merged (2026-10-26; operator-approved merge)

[TRIAL-01 #238](https://github.com/DenaSon/skynet/pull/238) → `bac5b7f`, [TRIAL-02 #239](https://github.com/DenaSon/skynet/pull/239) → `039e44d`, [TRIAL-03 #240](https://github.com/DenaSon/skynet/pull/240) → `61e189d` are merged to master in dependency order. Final source matches the tested #240 Git tree; 1,057 tests / 7,087 assertions and PHP 8.4/8.5/PHPStan/Pint/MySQL/Redis [source CI passed](https://github.com/DenaSon/skynet/actions/runs/40294338221). The exact master SHA has its own post-merge Actions checks.

Source delivery is complete; real Telegram/Remnawave acceptance and rollout remain open. Four additive migrations require operator execution after deployment; no seeder is needed. Keep `TRIAL_ENABLED=false`, generate a separate stable server-only HMAC key, and leave the verified Squad gate empty until separately authorized live acceptance. No Production ENV/data/migration or real provider write was performed by merging. Earlier unmerged checkpoints below are historical. [Operational contract](030-TRIAL-PLAN.md).

## TRIAL-03 implementation checkpoint (2026-10-26; unmerged)

TRIAL-02 #239 CI passed on `7161110`; no master merge. TRIAL-03 source adds GET-confirmed terminal state and one existing-outbox final notice, paid-warning isolation and Contact relink review. Exact-head full CI and independently authorized real Telegram/RW activation/end acceptance remain required before rollout. [Trial plan](030-TRIAL-PLAN.md).

## TRIAL-02 implementation checkpoint (2026-10-26; unmerged)

TRIAL-01 CI passed on `e23a89d` ([run](https://github.com/DenaSon/skynet/actions/runs/40290319136)); PR #238 remains unmerged. TRIAL-02 source implements Contact/confirmation, queued existing lifecycle activation, owned status/link/QR and activation outbox. TRIAL-03 terminal detection/notification and live rollout acceptance remain separate gates. [Details](030-TRIAL-PLAN.md).

## TRIAL implementation checkpoint (2026-10-26)

TRIAL-01 PR #238 under review: additive one-time identity admission and SQL daily allowance. TRIAL-02 async activation/Contact UI and TRIAL-03 one terminal notification follow as stacked PRs; live acceptance and rollout are separate. [Scope and gates](030-TRIAL-PLAN.md).

## Two-column preset buttons (2026-10-26)

Implement the approved price/specification row in the existing ready and full plan lists: price at left, compact name/volume/duration at right, both targeting the same current plan callback. Retain the existing message body, bold totals, buyer-specific price ordering and all checkout/ownership/readiness controls. No schema or dependency change; existing catalog and checkout tests plus normal PHP 8.4/8.5 CI gate merge, with native mobile layout verification separate.

## Sales preset list polish (2026-10-26)

Remove the requested generic pricing/checkout prose, bold actual final amounts with escaped HTML, and order preset buttons by ascending buyer-specific final price before pagination in both plan lists. Preserve equal-price catalog priority, legacy availability/reseller guidance and all existing price rechecks, readiness/ownership/payment controls. No stored price, migration or dependency change; require existing checkout and member/reseller UI regressions plus normal PHP 8.4/8.5 CI before merge.

## Admin user directory polish (2026-10-25)

Show newest users first, 11 per page, through the existing authorized directory Action. Apply the same pagination to search and preserve detail/navigation callbacks. No schema or access-policy change; validate via existing directory/Telegram tests and normal PHP 8.4/8.5 CI before merge.

## RBAC security follow-up — authorized findings 1 and 2 (2026-10-25)

Implement the reviewed fixes through one scoped PR: refresh Spatie's process-local grants before each queued job, invalidate shared grants after role-edit commit, and extend peer-admin protection to custom Admin capability holders across Telegram status controls and shared HTTP/Application role/status mutations. Add regression coverage for an independently cached permission editor, all three receipt alert types, disabled/unlinked/direct-grant operators and stale Telegram confirmations; preserve trusted-root and ordinary customer behavior. No schema/dependency/financial/provider changes. Missing-migration availability (review finding 3) is deferred by operator scope. Release requires PHP 8.4/8.5, PHPStan/Pint and existing MySQL/Redis CI; live Telegram acceptance remains distinct.

## RBAC-A3 — scoped catalog management and Sales Panel approval (2026-10-25; PR #233)

Operator separately authorized implementation of Phase 3 of [docs/030](030-ADMIN-RBAC-THREE-PHASE-ROADMAP.md). Additive, opt-in `plans.manage` and `resellers.review` Spatie permissions via a new reversible migration. Permissions remain individually assigned only to custom roles through the existing root-only audited role UI. No default role broadening, root enrollment, ledger changes, payments, Remnawave mutation or automatic Production privileges.

- `plans.manage` is checked at every existing ManageBaseCatalog/ManagePlans/ManagePlanPricing Application Action and at all Admin Bot product/plan forms, text draft, callback and confirmation steps. Keep existing row revisions, pricing validation, publication, one-time tokens and actor audit; no bulk reprice. **Do not relax the shared AssertCatalogManagementAccess**, as it protects Squad binding and other root-only infrastructure. Delegated plan detail hides Squad connection controls and does not call trusted-root-only panel status/readiness Actions; actual checkout readiness remains enforced by the existing verified binding.
- `resellers.review` is checked afresh by the existing ReviewSalesPanelRequest Action and Admin Bot confirmation token. The existing root approval still uses protected AssignUserRoles. Delegation may change roles **only from exactly ordinary member to reseller** for a genuine pending request, under the existing transaction/row locks; it writes the original identity role-change audit and review author, rejects self, elevated, inactive or non-pending applicants, cannot edit arbitrary role sets or root identity. Existing reviewed application customer notification remains unchanged.
- Old forged callbacks and revoked permission fail closed, root menus/roles retain all functionality, Sales Bot and notifications pipelines remain unchanged.

PHP 8.4/8.5 tests, PHPStan, Pint, disposable MySQL migration/rollback and API privacy checks must pass before SHA-locked merge. Source tests are not real Telegram/Provider acceptance. Production permissions are not assigned by code merge; do not run live payments/provider operations to test the delegation.

## RBAC-A2 — delegated read-only Admin Bot permissions (2026-10-25; implementation PR under review)

User-approved Phase 2 only of [the three-phase RBAC plan](030-ADMIN-RBAC-THREE-PHASE-ROADMAP.md). Four **additive** Spatie permissions: `support.view`, `reports.view`, `finance.view`, `servers.view`. Custom roles receive these explicitly through the existing audited root-only role editor; built-in `admin` keeps `users.manage` and implicit legacy `support.view` capability, but receives **no automatic finance/report/server grant**. Root identities stay governed by the linked Telegram allowlist and existing full menus. No new bot, provider write, financial transfer, queue or secret.

- `support.view` permits basic user search and customer 360 / owner-linked service GET; it cannot change user status. The legacy `users.manage` support access stays. `users.view` alone **cannot** open the customer 360 or live service Action.
- `reports.view` provides a separate bounded local **operational counts** screen: users, active users, orders, paid orders, locally active services. No revenue, wallet balance, private accounting or special operational diagnostics.
- `finance.view` provides ledger-derived wallet balances and a read-only paginated directory through existing Billing read Actions; no receipt approval or rejection (still `purchases.review` / `topups.review`), no accounting writes or privileged finance command center.
- `servers.view` permits only the existing secret-free Remnawave **GET-only** overview and bounded node connection/status names, with a dedicated mutation-free screen. No Node/Host/Profile/DNS actions, tokens, provider mutation or reconciliation rights. Unavailable/failed panel read remains unknown; never fabricate offline state.
- Permission checks apply to fresh Admin Bot entry, menu, every read Application Action and stale callbacks. Revoked/disabled accounts fail closed. Sales Bot behavior and root-only sensitive menus are unchanged.

CI must pass PHP 8.4 / 8.5 Pest, PHPStan, Pint and disposable MySQL migration/rollback. CI fake/provider HTTP is **not** proof of real Admin Bot or provider acceptance; review safe outputs and read-only routes after auto-deploy. Phase 3 remains unimplemented until separately requested.

## RBAC-ADMIN-01 — approved three-phase Admin Bot permissions PLAN ONLY (2026-10-25)

**Documentation-only approval; no code, schema, data, live permissions or Production flags changed.** See [docs/030 — Admin RBAC three-phase roadmap](030-ADMIN-RBAC-THREE-PHASE-ROADMAP.md) for the capability matrix, constraints, tests and stage gates. The operator explicitly requires immediate **purchase receipt**, immediate **wallet topup receipt**, and **15-minute pending receipt reminder** notifications to reach not just eligible Super Admins, but also active Admin Bot operators with the corresponding scoped review permission. Each recipient gets only their authorized receipt types/counts and buttons; no overdue matching work means **no message, no delivery row and no report**. Existing trusted roots remain recipients. Old sent deliveries must not be replayed.

- **RBAC-A1:** separate users.view/manage, purchases.view/review, topups.view/review; permission-aware Admin Bot entry/menu + server-side Action/confirmation checks; reusable existing Spatie role UI, notification outboxes and 15/60-minute schedule; preserved bank attestation, financial idempotency and role/admin compatibility.
- **RBAC-A2:** support.view, reports.view, finance.view and servers.view **read-only/scoped**; no implicit customer financial data, provider mutations or accounting write rights.
- **RBAC-A3:** plans.manage and resellers.review as tightly scoped existing application workflows; preserve catalog publication constraints, identity/role protection, financial and Provider security gates.
- **Deferred/excluded:** delegating Super Admin enrollment, role/permission administration, Node/Host/DNS writes, sensitive ledger reversals, secret/API control and unapproved workflows. Execute only after separately explicit phase authorization, PR/CI, code review and live Telegram acceptance.

## Launch catalog tariff revision (2026-10-25)

Operator requested +25% on the four approved launch plan public prices, rounded upward to 5,000 toman, and +10 percentage points to the existing Sales Panel discount (25% -> 35%). Update only the opt-in launch seeder pricing calculation and focused quote tests/runbook; preserve source launch base values, root-only audited Actions and existing rerun no-op. New-seed public prices: 65k/125k/300k/650k toman; reseller prices: 42,250/81,250/195k/422,500 toman. **Existing deployed plan records are not repriced by a seeder rerun or a master merge.** Operator must apply existing Admin Bot tariff edit + publish flow separately after deployment and validate Sales Bot quotes. No production DB writes, payment, migrations, provider work or auto-activation in this source change.

## CUS-360-02 — Live support service status (2026-10-25)

Approved phase 2: extend existing private Admin customer 360 profile with a button opening a bounded owner-scoped local service list and per-service on-demand, read-only RW snapshot. Reuse existing identity-checked `RemnawaveSubscriptionLifecycle::subscription(reference)`, never an operator-supplied remote ID. Reauthorize user-management access and immutable owner/order/subscription mapping after remote fetch (revocation/mapping-race protection). Show provider status, valid used/cap/remaining bytes, Jalali expiry and days left; label unavailable/missing/mismatched/transport responses UNKNOWN. Existing RW snapshot does not prove client-online/reachability. No credentials or provider IDs in Telegram, no new API adapter, cron, schema, dependency, Sales/finance changes or RW writes. Keep 360-01 fully available when RW fails; preserve exact customer list/search context, access to original User UI, root-only finance gate. Require PHP 8.4/8.5, Pint, PHPStan, MySQL, owner isolation and mutation-free tests before automatic-deploy merge.

## CUS-360-01 — Read-only Admin customer 360 support card (2026-10-25)

Add a single «📋 پرونده کاربر» button to the existing local Admin user detail; preserve status, roles, paging and search mode. Authorized Admin user managers see owner-scoped local order and linked-service summaries, recent purchases, verified latest purchase timestamp and Sales Bot contact activity, all read-only. Financial wallet balance/drilldown is available only after independent trusted-root Billing reviewer authorization; never elevate users.manage to Billing. No Remnawave GET in this phase (live node/provider customer data remains optional CUS-360-02), no guessed expiration, no new CRM/ticket system, migrations, packages, writes or Sales changes. Test permission isolation, terminal callback context, owner scoping, verified vs pending settlement and ledger safety, failure behavior; CI PHP 8.4/8.5/PHPStan/Pint/MySQL and independent live smoke gate.

## OPS-CMD-02 — Denaban RW node telemetry (2026-10-25)

Approved Phase 2: extend the already-requested `GET /api/nodes` typed safe projection (RemnawaveReadApi → AdminProviderOverview → ReadAdminDashboard) with optional connection-in-progress, online users per node, RX/TX B/s, last status change and tracked cap usage. Render up to five nodes in Denaban, problem status first, safe escaped labels and Jalali status dates; missing optional data never produces zero or fabricated ping/CPU/consumer speed. Avoid additional RW calls, node writes, probes, new schedules/schema/dependencies or edits to financial, RBAC or Sales Bot paths. Follow PHP 8.4/8.5, tests/PHPStan/Pint and MySQL gates before merge, with live read-only acceptance separate.

## OPS-CMD-01B — Exclude obsolete activation-superseded notifications (2026-10-25)

As a narrowly approved Denaban corrective patch, exclude only terminal outbox entries with last_failure=`superseded_by_activation` from the STAT-01/Denaban actionable count and the root-only failure drill-down query; this keeps totals and conditional button coherent. Preserve all rows and historical evidence in the database. Retain unrelated dead/unavailable causes, including NULL failure reasons. No notification replay, status write, cleanup, scheduler, schema, dependency, or Sales/Provider changes. Add regression tests for three superseded rows, mixed genuine errors, exact counts, conditional visibility, protected detail, and persistence. Gate merge on PHP 8.4/8.5, tests, static analysis and Pint.

## OPS-CMD-01A — Denaban terminal notification investigation (2026-10-25)

Add an optional, positive-count-only Denaban button to inspect existing dead/unavailable Telegram notification records in root-only, bounded pages of five. Expose only safe local IDs, recipient app-user ID, bot label, translated event and failure categories, delivery state, attempts, and localized timestamps; no raw tokens, chat IDs or media. No retry, status change, new schema, dependency, schedule, Provider access or changes to Sales/financial flows. Preserve existing authorization and route isolation. Require CI/PHP 8.4+8.5, Pint, static analysis, pagination/access/zero-mutation tests and real Admin smoke separately.

## OPS-CMD-01 — Denaban phase 1 (2026-10-25)

Add a private Super Admin-only «🏔️ دنابان» first Reply and Inline Admin menu choice and an on-demand read-only snapshot. Reuse FIN-CASH-01 verified historical inflows/current wallet liability, STAT-01 same-day sales/identity/operational queue and safe RW summary, plus existing submitted top-up status filter. Keep sources independent, fail as unknown not zero, never confuse RW connectivity with Iranian client reachability. Offer existing finance, receipts and server navigation. Professionally warm, clock-neutral Persian copy. No Provider write, monitoring task, migration, new dependency, financial arithmetic or Sales Bot changes; existing routes survive. Test Telegram RBAC and canonical financial reporting, PHP 8.4/8.5, PHPStan/Pint and DB; live Telegram smoke separate. OPS-CMD-02 holds per-node telemetry.

## Approved launch catalog setup (2026-10-24)

Add only the opt-in `LaunchSalesCatalogSeeder` and focused regression tests/runbook for the four approved 10 GB/15-day, 20/30, 50/30 and 100/90 plans, public toman prices 50k/100k/240k/520k and one 25% Sales Panel discount. Reuse existing product/plan/pricing Actions and eligible-root audits; create/publish missing entries transactionally and preserve all existing operator edits on rerun. Keep default seeding, provider bindings, credentials, payments and deployment behavior unchanged. Full PHP 8.4/8.5, PHPStan/Pint and MySQL/Redis checks precede merge; production seed execution, real Squad selection and Sales purchase acceptance remain separate operator steps. See [runbook](029-LAUNCH-SALES-CATALOG.md).

## CF-02 — root-only DNS directory and guarded record management (2026-10-23)

Reuse the exact CF-01 Cloudflare Application Action and HTTP service to add the Admin «مدیریت DNS» menu: allowlisted zones, remote paginated records (all types displayed, sensitive non-A values withheld), read-only detail, and confirmed create/Edit-A IPv4 + Proxy. Non-A/apex/deletion/advanced Cloudflare policies remain out of scope. Use actor-scoped ten-minute snapshots, one-time confirmation and fresh record concurrency checks; never replay an ambiguous POST/PATCH. Keep existing wizard, provider and Sales/Billing paths intact; gate writes by existing `CLOUDFLARE_DNS_WRITES_ENABLED=false` default. Full CI and separate real Telegram/Cloudflare smoke required before calling live acceptance.

## CF-01 — Cloudflare DNS-assisted server setup (2026-10-23)

Implement only optional A-record provisioning in the existing Admin Node SSH→install→Remnawave completion wizard, using a single narrow shared `ManageCloudflareDns` Action / `CloudflareDnsService` transport. Allowlist zones, independent default-OFF write flag, trusted private Super Admin, exact FQDN→public IPv4, DNS Only, no changing existing records, one-use write confirmation, durable uncertain marker and GET-only reconciliation. Node and SSH continue to use original IP, verified FQDN is used only for a disabled Host. Keep no-domain IP flow and ready-Node/manual Host routes intact. No new dependency/migration or live DNS, Remnawave or VPS operation by merge. CF-02 domain/record list and editing UI follows as a separate PR reusing the same Action/service. Full CI, code review, then separate real Cloudflare/Telegram/Host acceptance required.

## UX-DATE-01 — unified Persian calendar display (2026-10-23; separate from FIN-POLISH-01)

Scope approved: reuse existing Jalali conversion in one shared PHP date presenter; show Solar Hijri dates on customer account/order and Admin accounting, sales, reseller, traffic and metrics screens without changing UTC storage/transport. Preserve UTC daily traffic aggregation with explicit bucket labeling. For ACC-02 `month` only, change query start to first day of Persian month in Tehran and keep stored UTC query bounds; `7` and `30` remain unchanged. Test Persian month/Nowruz/clock boundaries, full CI, review, then merge independently; real Telegram acceptance is separate. No SQL schema change, Composer package or Remnawave write.

## Checkout purchase-intent / QR photo back regression repair (2026-10-23)

- New plan selection and “buy again same plan” must create distinct owner-scoped pending orders, even if an identical previous order is awaiting payment or has complete customer details. Preserve the existing Application Action's idempotent handling of the same retried Telegram callback-query ID; prior orders resume only from order details. New reseller purchases restart name + phone; member flow remains unchanged.
- Back/navigation from QR photo must send a new text message instead of calling `editMessageText` on the photo (Telegram HTTP 400). Preserve QR/copy link and existing media caption; other text callbacks remain edited normally.
- Validate with true photo callback and distinct/same callback IDs, authorization and no payment/provider writes, full PHP 8.4/Pest/PHPStan/Pint and MySQL CI. No production logs or user data mutation; operator tests the live bot after merge.

## Wallet-only reseller purchase + top-up final approval clarity (2026-10-23)

- Root top-up review retains bank-confirmed unique reference and explicit final step. Clarify button and step messaging, preserve immutable double-entry audit, test full Admin callback sequence, no auto-credit.
- Reseller Sales checkout uses existing wallet debit for new purchases and renewals, without bank receipt alternative; if funds are insufficient show wallet top-up link. Protect old payment callbacks and new direct Sales bank-claim creation. Preserve already submitted purchase claims, ordinary member bank checkout and historical data.
- Source CI required and deployed environment wallet settlement flag/real data must be inspected read-only separately; no destructive migration or financial/provider writes.

## Reseller checkout full-name + phone guard / CI speed (2026-10-23)

- Enforce new Sales reseller managed-plan purchase flow: select plan → enter full name in one message → customer Iranian mobile → bank/wallet payment; every old callback and application receipt/wallet entrypoint must reject incomplete pending customer details. Existing labels/phones table, status and idempotent pending reuse are retained. Preserve normal members, renewal payments, legacy reseller orders and already-submitted/settled receipt records.
- Sales Reply Keyboard: 💰 کیف پول پنل فروش vs 🧩 پلن‌ساز پنل فروش; preserve old-label text compatibility.
- Explicit operator CI decision: keep full PHP **8.4** Pest/PHPStan/Pint job plus MySQL/Redis smoke on 8.4, remove PHP 8.5 duplication. No CI compatibility claim for 8.5 until separately tested.
- Production Telegram purchase, bank review and customer-data smoke must be operator verified after green source CI.

## QR-02 — one-message connection QR and Sales coverage (2026-10-23; source CI passed, live pending)

- **Operator-approved execution:** Use the established `GetSubscriptionLink` owner/provider verification and `SubscriptionQrPng` renderer to replace duplicate link-text plus photo with one Sales photo/HTML caption card (QR above selectable URL) on ordinary member and reseller link callbacks. Preserve native copy control, help/back/support, forged/unpaid/refunded/expired denial, client subscription credentials and all existing notification/order routing.
- **Official Subscription Page:** preserve the extra exact-host gate, protected media, open-page and navigation controls, with the same QR+URL card. If Telegram caption size is unsafe, keep the complete text link in a separate message with a QR; on PNG/transport failure preserve text-only. No third-party QR, schema, dependency, RW write, finance or Admin change.
- **Acceptance:** PHPUnit/Pest including real generated PNG checks, PHP 8.4/8.5, PHPStan, Pint, MySQL + rollback CI, then separately a live member and reseller smoke on Runflare.

## QR-01 / QR-02 — private Sales subscription QR rollout (2026-10-23)

- **QR-01 authorized for implementation:** install `endroid/qr-code:^6.1` with committed portable Composer lockfile; require GD in CI, use an ephemeral in-memory PNG, and append the QR photo to the existing private, owner/provider-verified Sales link callback used by `member` and `reseller`. Keep original text/copy link first and intact as fallback; no log, storage, external QR API, migrations, privileged Admin or provider writes. CI + code PR before merge; real Runflare GD and Telegram smoke are a separate acceptance gate.
- **QR-02 not started:** inventory and polish all remaining authorized Sales entry points that expose existing subscription/connection credentials (including fulfilled-order and activation routes), without adding new provider reads or changing permissions, checkout, remote URLs, ownership or financial flows. Separate PR, tests and authorization.

## ACC-02 — read-only business profit and draw reports (2026-10-22)

Approved follow-up to pending ACC-01, implemented as a separate stacked PR. Extends **the same** Super Admin «📒 دفتر مالی» with «📊 گزارش مالی» and private \`acc:report:{period}\` callback, limited to \`7\`, \`30\`, and \`month\` (current *Tehran calendar month*). Each includes today, compares date boundaries in UTC and presents source dates and time of retrieval. No new tables, billing journal/postings, provider API, queue, cron, or dependency; no cash movement. Role and trusted Telegram contact are rechecked on each read, group chats denied. Existing Sales/Admin workflows and correction flows preserved.

**Financial method:** gross verified Sales revenue is the sum of established \`sales_bank_settlements.amount_rials\` plus \`sales_order_settlements.amount_rials\`, filtered by their real \`settled_at\` timestamps. This matches the verified settlement meaning in STAT-02; wallet topups, pending invoices, outstanding customer wallet liabilities, and provider inventory are *not* revenue here. Effective manual business expenses and owner draws are \`accounting_entries\` from ACC-01, signed positive for original records and negative for \`reversal_of_id\` corrections, filtered by their own \`created_at\` (a correction affects its *posting period*, not historical edits). Indicative operating profit is \`gross settled sales - net recorded costs\`. Owner draws are displayed separately and **do not lower operating profit**. The additional \`profit - draws\` figure is explicitly only an *arithmetic remainder*, **not real bank balance, owner-payable cash, distributable audited profit or a reconciliation**. Gross sales may differ from net revenue if refunds, taxes or unrecorded direct costs exist; until all actual business costs/adjustments have been recorded, label profit as **برآوردی**.

**Release controls:** ACC-01 migration and permission setup precede ACC-02 deployment. Both PRs require successful PHP 8.4/8.5, PHPStan, Pint, disposable MySQL migrate/rollback and focused financial tests, then Merge to master in dependency order. Runflare operator reports PHP 8.4 Deploy workaround resolved; master auto-deploy outcomes and live Admin Telegram/bank-ledger comparisons still need independent verification after Merge. No production financial or provider changes performed by source commits. Historical ACC-01 text below saying ACC-02 "unapproved" describes its earlier state; this 2026-10-22 operator approval supersedes it.

## ACC-01 — minimal personal business ledger (2026-10-22)

Operator-authorized first phase of DenaGate business bookkeeping, independent of customer wallet liability and real money movement. Adds an **Admin Bot / Super Admin-only** «📒 دفتر مالی» entry beneath existing «💳 امور مالی», with a private step-by-step Telegram form for expense (server / domain / fee / other) and owner withdrawal, Rial storage / Toman input, amount/memo preview and one-use explicit confirmation, chronological paginated history, and controlled compensating corrections. All existing Admin menus, Sales handlers, bank/topup/checkout/RW operations stay unchanged. Actions use existing \`AssertBillingAccess::reviewer\`, the existing Nutgram private chat / Telegram actor, current Cache and canonical route structure; **no parallel finance API, queue or scheduler**.

A single new **additive** \`accounting_entries\` table records \`kind\`, \`category\`, \`amount_rials\`, optional \`memo\`, \`created_by\`, unique \`idempotency_key\`, and optional unique \`reversal_of_id\`. Entries are immutable: correction always inserts a same-amount signed inverse, preserving the original for audit. Never delete or update existing entries; review role and token on every confirm. Amount range is 10,000–100,000,000,000 Toman and 15-minute private form expiry. Multiple taps use the same unique key and never double-write. All output is sanitized; navigation, cancel, expired form and denied roles are safe. Real bank transfers, wallet credits/debits and customer order settlements are **not** initiated or changed, and recording an owner withdrawal never automatically claims profit or cash availability.

ACC-01 is a **records-only** feature; it does not yet calculate business profit, incorporate infrastructure expenses historically, reconcile actual bank balances, or create charts. **ACC-02** remains a separate, unapproved implementation step for financial reports, reading verified sales from existing settled Sales rows and recorded costs/draws from this immutable table. Until all real costs have been recorded, "profit" is not an audited or exact number. Rollback: migration \`down\` refuses to destroy nonempty financial history. Production deployment on Runflare is separately blocked if its selected PHP image lacks Composer; do not claim released until build and live Admin smoke succeed. CI/fake Telegram is not real-accounting acceptance. No Production money, RW or ENV operation in this PR.

## FIN-STAT-01 — aggregate wallet liability in Admin Finance (2026-10-22)

Authorized, read-only wallet summary integrated into **existing** Super Admin «💳 امور مالی» landing and the existing «💼 کیف پول کاربران» paginated view, with no new route, permission, schema, env flag, cron, queue, dependency, bank action or provider write. The \`ReadAdminWalletSummary\` Action checks canonical \`AssertBillingAccess::reviewer\` and runs a bounded-query-count aggregate over **all** rows in \`billing_wallets\` (including zero and inactive-user wallets), LEFT JOINing only \`billing_postings.account_code='wallet_liability'\` and grouping by wallet ID. The total is \`SUM(credits) - SUM(debits)\` in integer **rials**, displayed in tomans, independent of the 8-row pagination; counts include all wallets, strictly positive balances, and explicitly flagged negative anomalies. \`billing_topups.status='submitted'\` is the number awaiting actual financial review; \`pending\` requests are not called submitted. A topup request, photo or bank payment is **never** itself credited. Wallet liability is outstanding customer credit, **not extra Sales revenue**; it must not be added to STAT-02 gross settled purchase totals.

The Finance entry still uses \`AdminSectionsUi\`'s private actor guard and now additionally the Billing root trust check. A recoverable DB read failure at the Finance landing preserves existing navigation and shows an unknown summary rather than invented zero; the detailed wallet UI uses the same Action and role checks as current read paths. No change to approval, ledger recording, debit, role mutation or historic posting rows. Source tests validate all-wallet aggregation beyond pagination, positive/zero/negative balances, other ledger accounts excluded, submitted vs pending topups, private root access, revoked root and ordinary Admin denial, and no provider HTTP traffic. Operator smoke after deploy should compare results with verified liability ledger and test both Finance landing and wallet list; CI is not proof of actual Production reconciliation.

## STAT-02 — Admin business reports, 7/30 Tehran days (2026-10-22)

Approved second statistics phase. Adds two on-demand, root-only private Admin Bot report screens reachable from STAT-01 dashboard (no new home ReplyKeyboard buttons): **💳 گزارش فروش** and **👥 گزارش کاربران**, each with 7- and 30-calendar-day windows including today, based on Asia/Tehran day boundaries converted to UTC for SQL comparisons. Read-only SQL of existing durable tables; no provider writes, new API, migration, cron, dependency, analytics snapshot, cache or authorization widening. \`ReadAdminBusinessReport\` reuses \`AssertCatalogManagementAccess\`, \`AdminBusinessReportUi\` uses existing private Telegram and actor guards, and a single \`stats:detail:{section}:{days}\` callback is validated against exact accepted values, with return to \`stats:overview\` and Admin home.

**Financial semantics:** Date of **verified settlement**, not order creation/activation; bounded date predicates on canonical \`sales_bank_settlements\` and \`sales_order_settlements\`, combined with UNION ALL to count both payment methods, unique buyers across channels and exact immutable \`sales_renewal_orders\` mapping for "renewal" vs "new". Wallet topups and unpaid orders cannot become revenue. Amounts are *gross verified settled sales*, displayed in tomans from recorded rials (no net/refund claim). An order \`fulfilled\` after settlement counts as fulfilled; pending-payment count is explicitly labeled **current**, not historical. No repeated wallet/bank journal posting.

**Telegram semantics:** Contact counts are per bot (a human may occur in both): total contacts, reachable contacts **current**, contacts first seen in interval (\`created_at\`) and recent interactions defined solely by \`last_seen_at\` in the interval, not online presence or unique messages. DenaGate user signups use \`users.created_at\`, linked Telegram IDs counted current. The existing STAT-01 live RW active/expired/limited snapshot and MET traffic pages remain the sole sources of those data; do not infer historical RW subscription states without dedicated snapshots and explicit separate approval. Responses show no Telegram identifiers, payment references or provider URLs.

**Acceptance:** Scoped feature tests verify Bank+Wallet aggregates, one renewal vs a new purchase, no topup inflation, buyer distinct across methods, 7 vs 30 Tehran window, contact reachability vs recency, root vs regular admin and private/group route, and zero HTTP requests. Retain all STAT-01/Admin and Sales routes. Real Admin Telegram smoke required after deployment; CI is not production acceptance.

## STAT-01 menu visibility correction — 2026-10-22

Fixes the Admin hybrid persistent-keyboard omission after the merged STAT-01 dashboard: `/start` with `telegram.hybrid_menu_enabled=true` uses `ReplyMenuRenderer` rather than the Inline `MenuRenderer`. Add «📊 آمار و گزارش‌ها» to the **existing** root-only Admin ReplyKeyboard as well as the already working Inline menu and `/stats` route, reusing the same `AdminDashboardUi` Action and role verification. Preserve all six original Admin keyboard entries, old label handlers, Sales routes and provider/accounting behavior. Reply label remains unavailable/denied to ordinary admins, members, revoked users and group chats. No new schema, config, provider write or dependency. Live operator acceptance: redeploy, `/start`, tap the new keyboard button; `/stats` stays a fallback.

## STAT-01 — Super Admin overview dashboard (2026-10-22)

Operator-approved **read-only** management statistics in the existing Admin Bot. The new «📊 آمار و گزارش‌ها» root-only home entry, private \`/stats\` command, \`stats:overview\` and \`stats:refresh\` callbacks use existing Access/Telegram guards and the shared \`ReadAdminProviderOverview\` Remnawave GET actions. No Admin/Sales route removal or role expansion, no new schema, dependency, provider mutation, scheduler, queue or caching. Return always rechecks the original protected Admin session. Existing detailed node metrics and historical traffic pages remain available through buttons.

**Definitions and accuracy:** Local MySQL counts use \`users\` and \`telegram_accounts\`; reachable contacts use \`telegram_bot_contacts.delivery_status=reachable\` separately by Sales/Admin; last-30-day Sales interactions use \`last_seen_at\` and are **not** called provider-online. Today's settled purchase revenue is the sum of verified \`sales_bank_settlements\` and \`sales_order_settlements\` by \`settled_at\` in the Asia/Tehran day; wallet topups and pending orders are explicitly excluded (money internally recorded in rials, displayed in tomans). Incident counters show \`provisioning_operations\` and \`sales_fulfillment_outbox\` in \`needs_review\`, submitted bank claims, failed DB queue jobs and failed/unavailable delivery records independently; they are not summed into a synthetic unique incident count.

**Panel statistics:** Existing trusted \`ReadAdminProviderOverview\` gives Nodes/connected Hosts and independently optional globally unique online/total panel users. Subscription status totals \`ACTIVE\`, \`EXPIRED\`, \`LIMITED\` are counted only by a **complete, consistent, unique** \`RemnawaveUsersApi\` paginated GET response (at most two pages of 500, maximum 1,000 rows per manual refresh). Beyond that safety ceiling, on inconsistent pagination or outage, report **«نامشخص»**, never partial totals or zero. Status is exactly the provider-reported snapshot, not a local subscription or guarantee of client connectivity. All external GET responses are normalized internally; no IDs, URLs, tokens, provider raw errors or protected user details in Telegram. Time of capture displayed in Tehran. Source CI/fake-HTTP validation is not proof of live provider/Telegram appearance; a separate live read-only smoke remains after deploy.

## MENU-01 — Sales native Telegram hamburger menu (2026-10-22)

Approved quick Sales-only UI change. Four native Telegram commands \`/buy\`, \`/subscriptions\`, \`/account\`, \`/help\` map to the existing authorized Sales presenters. The prior persistent four-button Sales ReplyKeyboard is **removed on /start, /menu or legacy Home text** with \`ReplyKeyboardRemove\`; old text buttons and all inline callbacks remain accepted for stale messages. Admin/legacy keyboards, handlers, registration and tokens are unchanged. No financial, provider, migration, dependency or RBAC changes.

**Operator one-time setup AFTER merged deploy:** run \`php artisan sales:telegram:menu:register\` in the deployed Laravel runtime (only while Sales enabled and distinct Sales/Admin tokens configured). It calls native Nutgram \`setMyCommands\` and \`setChatMenuButton\` on the **Sales runtime** exclusively; never executes automatically from incoming webhooks, Composer, or scheduler. Send Sales \`/start\` in an existing private conversation to remove the old keyboard; verify the native ☰ Menu offers the four destinations. Telegram client OS/version decides exact visual placement; cannot relocate emoji icon through Bot API. Rollback: reinstate old app revision and restore BotFather Sales commands/menu manually if desired; current code does not alter the Admin menu. Source CI and real iOS/Android Telegram appearance remain independent evidence.

## REN-02 — controlled customer renewal on same RW identity (2026-10-21)

**Prelaunch safety correction (2026-10-23, PR #211):** Renewal requests omit `status` so an administrative disable after the preflight GET cannot be overwritten by our PATCH. ACTIVE remains a required response/reconciliation postcondition; a disabled result stays paid and requires review, without automatic replay or a success notice. Recovery streams past rejected candidates before enforcing the existing 20-job bank/wallet limits. See [current checkpoint](000-CONTEXT.md) for the pinned provider semantics, regression tests and CI scope.

Authorized code implementation, with operational activation separately gated: from Sales «بررسی تمدید» to a unique per-source pending renewal order and familiar wallet/bank payment, no duplicate service. Requires immutable source link, fresh buyer ownership, current published pricing and Squad, verified real provider GET, NO_RESET strategy and non-DISABLED state. Payment uses unchanged financial journals and durable outbox, with `sales-order:<id>:renew` routed through existing FulfillPaidPlanOrderJob to a distinct checked update handler. Payment is not proof of provider renewal. Renew exactly the same subscriber with one absolute fields UPDATE; preserve subscription URL and accumulated traffic, calculate expiry from max(provider expiry, now). Persist targets before remote write, never retry ambiguous writes; reconcile with read-only GET through existing lifecycle, then deliver a single confirmed `SubscriptionRenewed` Sales notification. All successful renewals remain linked to original service only; payment order stays in history. Time-only unlimited plans preserve zero cap. No new dependencies, bots, Scheduler or queue.

**Risk control and acceptance:** `SALES_RENEWAL_ENABLED` is a new opt-in deployment flag defaulting OFF, including when other provider writes are enabled. Before enablement require controlled RW staging/live semantics for expired/limited and combined update, real bank+wallet E2E, exact-boundary expiration/quota, idempotency/race/failure review, PHP 8.4/8.5, PHPStan/Pint and MySQL migration/rollback, and Telegram callback/notification. Production changes and real provider writes were not performed in the source PR. No automatic manual reconciliation or rollback that deletes paid history. Follow-up improvements outside this phase need separate approval.

## REN-01 — Sales renewal preview, pre-payment only (2026-10-21)

Authorized implementation of phase 1/2: a private owner-verified «🔄 بررسی تمدید» action on an existing fulfilled, locally linked managed-plan subscription. Source service and Remnawave account are unchanged. Preview repeats original plan/volume/duration through the published, currently buyer-authorized price quote and verified original Squad; checks actual remote status/identity with GET, including eligible expired or traffic-limited services; blocks DISABLED, changed NO_RESET strategy or Squad, stale/foreign owner, rejected plan and Provider outage. One \`sales_renewal_drafts\` observation/draft row per source order, updated only while *non-payable*. Persistent Sales four-button navigation stays unchanged; display is HTML-safe Persian with current price, no fake success/pay action, clear Back/Home.

**Strict out-of-scope for REN-01:** Creating any payable \`sales_orders\` renewal record, modifying bank/wallet or fulfillment outbox, applying quota/expiry, reactivating expired Remote accounts, sending renewal-success notifications, altering existing service mapping or credential. One additive table \`sales_renewal_drafts\`; no new dependency/queue/cron. Source feature tests cover IDOR, local and remote denial, duplicate callbacks, price drift, unlimited plan, expiration status, no payment/provider writes. Migrate additively only after deployment preflight. CI PHP 8.4/8.5, Pest, PHPStan/Pint and MySQL migrations required; live acceptance is a separate gate.

**REN-02 (future, not authorized in this source PR):** turn a freshly revalidated eligible draft into an owner-bound immutable *renewal* payable order (never a new-provider-user order), reuse existing Wallet or verified bank flow safely, preserve one source subscription mapping, compute absolute expiry/quota once from latest verified remote state, guard cross-purchase/duplicate charges with unique keys, and reconcile uncertain remote outcomes by read-only GET rather than blind retry. Require separate Provider-side staging semantics for expired/limited account reactivation, quotas/NO_RESET, concurrency with alerts and real two-bot acceptance.

## SUB-ALERT-01 — scoped prelaunch notification phase (2026-10-21)

[PR #168](https://github.com/DenaSon/skynet/pull/168) (source implementation in review): one phase, three warnings, no automatic renewal or quota mutation. The existing Sales contact/ownership mapping and Remnawave typed GET fields `expireAt`, `trafficLimitBytes`, `userTraffic.usedTrafficBytes`, `status` are sufficient. Warnings: 24h before expiry (from 24h to over 1h), 1h before expiry (0–1h), quota remaining < 350 MiB (strict comparison, no alert for unlimited quotas). Schedule every five minutes via existing Laravel scheduler; avoid overlapping executions. Persist one quota-generation observation per subscription plus unique notification event key; new meaningful quota epoch only when true replenishment resets used bytes or increases the cap and restores remaining volume above threshold. Expiry generation equals exact provider expiry instant; never deduplicate forever across renewals. Recheck remote identity, local owner, paid status, eligibility and threshold immediately before sending. Unknown/invalid/expired/disabled provider responses do not create new notices. No link token/credential is sent in message or button; Sales service details enforce authorization.

**Acceptance matrix:** CI PHP 8.4/8.5 Pest/PHPStan/Pint, MySQL migration/rollback, strict thresholds, expiry renewal, volume reset, stale delivery, remote mismatch, disabled user/contact, API outage, no writes. Post-deploy operator acceptance separately: active Sales Bot contact, Scheduler/worker, controlled remote test account with future near-expiry and low-volume fixtures, authenticated Telegram delivery, no unexpected duplicates or credentials. No live RW writes or real payment changes. Source/CI [PR #168](https://github.com/DenaSon/skynet/pull/168) verified by [CI](https://github.com/DenaSon/skynet/actions/runs/39655374868): 743 Pest tests on each PHP 8.4/8.5, PHPStan/Pint and MySQL migration/rollback passed. Code merge is distinct from real Telegram/Remnawave operational acceptance, which remains pending. Future UI settings, automatic renewal, additional percentage thresholds and extra scheduler are excluded.

## PATCH-02 — async provider queue and lost-payment enqueue recovery (2026-10-21; merged, source/CI complete; live acceptance pending)

**Merged:** [PR #166](https://github.com/DenaSon/skynet/pull/166), commit `e3b1623fd7fb1a6580f496ce27048d627ef3576c`. [PR CI](https://github.com/DenaSon/skynet/actions/runs/39643861705) and [post-merge master CI](https://github.com/DenaSon/skynet/actions/runs/39647346184) passed. Each PHP 8.4/8.5 suite passed **735 tests / 4,724 assertions**, with PHPStan and Pint; disposable MySQL migration/rollback, wallet concurrency and real Redis worker/legacy DB drain checks also passed.

Both existing provider jobs now use the configured default connection when its driver is `redis` or `database` (including named aliases). Unsafe sync/null/deferred/background/failover/unknown defaults retain the previous real database-worker fallback; if that fallback is itself misconfigured, dispatch fails closed. No inline provider operation, new ENV key, dependency, migration or automatic retry. Existing serialized database jobs are not moved, deleted or rewritten. One try, 55-second job timeout, shared unique-job identity, fresh RBAC, immutable payment verification and SQL provider reservation remain unchanged.

The existing minute scheduler now recovers both approved-bank and authenticated `customer_wallet` paid managed orders, at most 20 per payment method per pass. Only untouched `pending` intents with zero attempts, an exact event key, one settlement source and no prior provider operation/subscription/link qualify. Wallet recovery verifies the actual Billing journal/postings and dispatches with actor 0, never a fabricated root or another debit; the worker rechecks everything before CREATE. Processing, needs-review, completed and any previously reserved CREATE are not automatically replayed. This recovers a lost post-commit enqueue, not an ambiguous provider response.

For a bank approval the scheduler and immediate dispatcher use the same review authority. A trusted root keeps their actor ID. A linked, active delegated purchase reviewer uses the existing verified-bank job. The worker checks the matching claim and settlement reviewer, current purchase-review access and the financial evidence before fulfillment. Before release, inspect the number of untouched delegated approvals waiting in Production using read-only queries. Existing eligible paid orders may resume on the next scheduled scan.

**Deployment acceptance (operator, not executed by source PR):** confirm effective queue connection/driver and its worker, restart/redeploy long-lived workers with the new source/config, keep the existing scheduler running, and inspect old database backlog. `telegram:ops:status` now labels database backlog explicitly and reports the provider driver without connecting to Redis or printing credentials; a zero database count is NOT proof of Redis/worker health. If pre-deploy database jobs remain, run a separately supervised database worker for the configured old queue and drain them with one try; never purge/rewrite payloads or blindly `queue:retry` uncertain provider jobs. Shared cache must remain consistent across scheduler/workers for unique locks (180-second TTL); SQL reservations are still the final duplicate-CREATE guard.

**Evidence boundary:** Required source/CI checks above are complete. The Redis smoke enqueued both serialized job types, consumed them with an actual Redis worker and drained a legacy database job using synthetic nonexistent IDs, disabled provider writes and HTTP fakes. Live acceptance after these patches remains open for deployed worker/scheduler behavior, Redis durability, wallet/bank activation and customer delivery. No new Production ENV, money or provider-resource operation was performed by these patches. Expiry/90%-quota notices remain separate work.

## PATCH-01 — payment safety before launch (2026-10-21; merged, source/CI complete; live acceptance pending)

**Merged:** [PR #165](https://github.com/DenaSon/skynet/pull/165), commit `df275eef9ef1fff4548dcc3d709848c6ffaa9da1`. [CI](https://github.com/DenaSon/skynet/actions/runs/39641745968) passed: **710 tests / 4,602 assertions** per PHP 8.4/8.5 version, PHPStan/Pint and MySQL checks.

Delivered scope: current ledger reads under wallet serialization with a real two-process MySQL REPEATABLE READ regression; managed-wallet backend readiness before debit; immutable plan/Squad validation before wallet/bank settlement; safe held state plus trusted-root alert for already paid plans blocked before CREATE. Legacy reseller wallet settlement, ledger/idempotency, bank attestation and original recorded prices are preserved. No migration, runtime dependency or Production ENV change was needed.

**Next:** perform the post-deploy acceptance recorded in [docs/000](000-CONTEXT.md) and the queue runbook. PATCH-02 queue alignment and wallet outbox recovery are complete above and must not be replanned as pending development. Expiry/90%-usage alerts remain a separate, unimplemented feature requiring their own scope.

## UXR-REF-WAL-01 — role-aware home and safe navigation polish (#152, operator-approved 2026-10-21; code pending CI)

The approved 11-item UI scope is enumerated in [Issue #152](https://github.com/DenaSon/skynet/issues/152). Sales Inline home now always shows bold ordinary-member vs «پنل فروش» account identity, read-only owner-scoped ledger balance with truthful unavailable fallback, direct wallet button for both and guarded builder shortcut only for `reseller`. Four persistent Sales Reply buttons are unchanged; pre-existing legacy reply strings remain accepted. Existing owner-only SP-01/SP-02 request status chooses «درخواست پنل فروش» vs «وضعیت درخواست پنل فروش», disappears for an activated Sales Panel role. Referrals retain true counts/copy/share and concise no-reward disclosure. Catalog, reseller builder and checkout explicitly label panel prices without changing quote/discount computation. Topup/pay status and expired/duplicate button copy is clearer; Admin finance/Panel review screens provide contextual Back/Home without changing reviewer checks, financial Actions or queue.

No new data schema, roles, dependencies, migrations, provider or money behavior. CI on PHP8.4/8.5, PHPStan, Pint, MySQL remains required. Real user/member/reseller/Admin two-bot Runflare smoke to close issue is independent of mock Nutgram tests.

## SP-02 — trusted Sales Panel review and notifications (2026-10-21; source pending CI/live E2E)

Operator-approved review phase after SP-01 (#160). Existing `sales_panel_requests` are now visible on a **private Super Admin-only** queue under Admin Bot → «محصولات و پلن‌ها» → «درخواست‌های پنل فروش» and /panelrequests, with bounded list, applicant name/mobile, details, approve/reject and a time-limited root-owned one-use confirmation. The Sales Application `ReviewSalesPanelRequest` executes one locked transaction: validate root and pending state; on approve call Identity `ApproveSalesPanelMember` which reuses existing audited `AssignUserRoles` to replace the ordinary member role with `reseller` (without ever granting `super-admin`). Reject preserves member; both persist reviewer/timestamp, and stale/replayed decisions fail. No new financial/Provider capabilities.

Reuse the existing Telegram notification deliveries/worker with one nullable `panel_request_id` FK (additive migration), unique event keys, after-commit queue dispatch. New SP-01 submissions notify eligible root accounts with applicant details and a review action. Committed approval/rejection notifies the original buyer via the separately started Sales Bot. Existing pre-SP-02 pending requests show in the queue without invented retroactive alerts. An inaccessible/root-revoked user or unreachable bot never sees applicant data or changes review results. Notification failures do not roll back committed role decisions. `TELEGRAM_NOTIFICATIONS_ENABLED` controls dispatch, so ON is necessary in test deployment.

The final wallet-home button and customer-facing language polish remain scoped to #152, not this patch. Source CI and real Telegram smoke are independent; keep Issue open until operator confirms migration and end-to-end flow.

## SP-01 — Sales Panel customer applications (approved 2026-10-21; implementation pending CI)

The Sales Bot offers an existing active `member` a short, private «درخواست پنل فروش» form in their account submenu: first name, last name and canonical Iranian mobile with a ten-minute draft and explicit review/confirm; one durable request per linked user, initial `pending` status, future reviewer metadata reserved in `sales_panel_requests`. Repeat/stale/foreign/disabled/active reseller applicants are denied or shown the current state. Application does **not** grant `reseller` privileges; all role edits and the trusted Super Admin approval queue/notifications belong to SP-02. Current catalog, per-plan discount, buyer wallet, referral attribution, payments and Remnawave remain unchanged. Exact tests include PHP 8.4/8.5 Nutgram router/RBAC/form state, MySQL migration/rollback and distinct real Telegram E2E. New UI obeys docs/017; the wallet-on-home button and broader customer-facing «پنل فروش» wording pass belong to UX #152 and are not introduced silently here.

# Roadmap

## Sales Bot public customer entry correction — 2026-10-21

Operator approved a prelaunch correction: the **Sales Bot** treats a new private user's `/start` (or `/menu`) as the enrollment action. Existing `JoinFromTelegram` performs transactional, uniquely Telegram-ID-bound `member` creation; a returning user keeps the same account and RBAC. An inactive linked user stays blocked. Initial referral deep links are still honored only on first registration. No account is created by group/mismatched updates or stale Inline callback; obsolete `sales:join` directs guests to `/start`. The dedicated Admin Bot keeps its default-closed public signup and its invitation/link flow untouched. This does not require globally enabling `TELEGRAM_PUBLIC_SIGNUP_ENABLED` and does not change DB schema, bank, RBAC elevation, checkout, provider or notification actions.

**Acceptance:** New Telegram ID gets a `member` and Sales four-button home on one `/start`; repeat `/start` or `/menu` yields no duplicates; two Telegram IDs remain isolated; disabled users cannot re-enroll; Admin unknown Telegram ID remains unregistered; existing `/link` compatibility and referrals survive. Verify Pest, PHP 8.4/8.5, PHPStan, Pint, MySQL and a separate real Telegram smoke after deploy.

## Latest acceptance correction — 2026-10-21 (operator-confirmed)

The operator confirms live PASS for [#117](https://github.com/DenaSon/skynet/issues/117) receipt review, [#118](https://github.com/DenaSon/skynet/issues/118) automatic Remnawave provisioning and [#119](https://github.com/DenaSon/skynet/issues/119) private activation notice. These issues were closed **on operator testimony**, not independently replayed in this documentation session. Core-flow parent [#115](https://github.com/DenaSon/skynet/issues/115) was also closed on explicit instruction, without closing the independently open customer/live issues.

**Current focused patch:** [#124](https://github.com/DenaSon/skynet/issues/124) live customer service detail has a real defect: an expired provider account (operator example service #16) fell through the strict *credential* access check and showed a misleading green local marker plus generic usage-unavailable text. Only authorized, linked, credential-free detail status is expanded to show the actual remotely read ACTIVE/EXPIRED/DISABLED/LIMITED and usage/expiry; credential delivery remains restricted to usable remote state and current ownership. The all-services authoritative expired count is still unresolved and is **not** synthesized here. [#125](https://github.com/DenaSon/skynet/issues/125) guide copy now avoids the provider brand/docs in customer-facing messages and links directly to the source developer's GitHub releases (Android/Windows) or Apple App Store (iOS/macOS). Both issues remain OPEN until real updated bot/device verification.

**Still pending, unchanged:** [#121](https://github.com/DenaSon/skynet/issues/121) is an untested operator-controlled official subscription-page deployment; [#111](https://github.com/DenaSon/skynet/issues/111) is deferred Host zero-UUID technical debt. Do not change Production flags, bank data or any Provider resource as part of UI read/test changes.

## Latest reconciliation — code complete vs live TODO (2026-10-21)

**Authoritative current status for the Sales MVP (supersedes the historical "planned"/"not started"/default-OFF paragraphs below):** UXR-01..05 source delivered in #128–#134; CLOSE-01/02 source delivered in #135/#136. #137 made **four specific flags default true only when ENV is absent** (explicit false still wins and other flags remain independent); #138 repaired Admin media-origin callback/Home and Sales Home routing; #139 delivered native green Buy/blue Services button styles and legacy-text compatibility. All are on `master`; the latest #139 PR CI passed PHP 8.4/8.5, 642 Pest tests / 4,030 assertions, PHPStan, Pint and MySQL. No claim of deployed production configuration or all-client live acceptance is implied.

**Permanent UI baseline:** [Normative Telegram identity / UI standard](017-TELEGRAM-UX-IDENTITY.md) applies to every future scoped change in either bot: semantic native colors, relevant restrained emojis, Persian RTL readability and spacing, selective escaped HTML bold/blockquote/code and native copy, clean Reply-vs-Inline navigation, contextual Back/Cancel, and no regressions or broad refactor. Keep [AGENTS.md](../AGENTS.md) in sync.

**Outstanding, prioritized by acceptance dependency rather than new features:**

| Priority | Live verification / decision still required | Tracker |
| --- | --- | --- |
| P0 — operational readiness | Read effective Production Sales/notifications/four activation gates, queue worker, scheduler/outbox, root permission and two-bot reachability. Default values in source do **not** prove runtime readiness. Review and mitigate the cross-order same-deposit evidence risk before real bank approval. No unilateral ENV/money/RW changes. | [#115](https://github.com/DenaSon/skynet/issues/115), [#117](https://github.com/DenaSon/skynet/issues/117) |
| P0 — controlled real flow | Test receipt photo → Admin approve/reject only → one approved ledger event → one actual RW CREATE with failure/replay/timeout checks → preparation and final customer notification → owner-only link; verify reject/no CREATE. Current source implementation is merged, but this version lacks end-to-end sign-off. | [#117](https://github.com/DenaSon/skynet/issues/117), [#118](https://github.com/DenaSon/skynet/issues/118), [#119](https://github.com/DenaSon/skynet/issues/119) |
| P1 — customer/UI live smoke | Check correct Sales Home from Reply and Inline, old Buy label, Admin media-origin return, color compatibility, service list and direct link, actual support contact and importing subscriptions with Android/iOS/Windows/macOS supported clients. Do not infer device import from mocked API tests. | [#124](https://github.com/DenaSon/skynet/issues/124), [#125](https://github.com/DenaSon/skynet/issues/125), [#115](https://github.com/DenaSon/skynet/issues/115) |
| P1 — external page rollout | With separate authorization and [runbook](027-UXR05-SUBSCRIPTION-PAGE-RUNBOOK.md), install the **official** RW Subscription Page with safe DNS/TLS, DenaGate branding, provider URL compatibility, exact host and real browser/client checks; only then enable the bot's exact-host handoff. | [#121](https://github.com/DenaSon/skynet/issues/121) |
| Decision, not pre-approved development | Accurate **all-services** active/expired totals cannot be derived from local history; choose a small evidence-backed alternative or accept clearly labeled local counts before adding synchronization/remote reads. | [#124](https://github.com/DenaSon/skynet/issues/124) |
| Deferred TD | Host detail displays zero Config Profile UUID; diagnose read/mapping later, no unauthorized Host/Provider writes or new features. | [#111](https://github.com/DenaSon/skynet/issues/111) |

**Closure rule:** [#115](https://github.com/DenaSon/skynet/issues/115) stays open until its child live-acceptance criteria are truly evidenced. Source CI and operator-reported historical happy paths cannot substitute for new negative-case smoke. This checkpoint only updates documentation, not runtime behavior, infrastructure or financial operations.



> **UXR-05 source milestone (2026-10-21):** The operator authorized official Remnawave Subscription Page integration (#121) after UXR-04 PR #133. The Sales Bot integration uses optional exact-host validation and existing owner-checked subscription reads; deployment of the official page, DNS/TLS, builder branding, panel config and genuine browser/client acceptance are separate **not executed** operations. See [docs/026](026-SALES-UX-ROADMAP.md) and [docs/027](027-UXR05-SUBSCRIPTION-PAGE-RUNBOOK.md). Preserve previously completed financial/provider flows and default-OFF flags.


> **UXR-02 (2026-10-20):** The Sales-only direct plan → payment → photo receipt phase follows merged UXR-01 PR #128. See [docs/026](026-SALES-UX-ROADMAP.md) for code scope, operator-only real card configuration, verification and live acceptance. UXR-03 (Admin receipt decisions/notifications/automatic activation) is **not started**. Source implementation must pass new PR CI before a merge; no Production flag or provider operation is authorized.\n\n
## UXR — Approved five-phase Sales UX roadmap (2026-10-20)

[Detailed scope and acceptance](026-SALES-UX-ROADMAP.md) / [#115](https://github.com/DenaSon/skynet/issues/115). Prior tests are complete by operator report; the new phases each have their own change verification.

| Phase | Status / result |
| --- | --- |
| UXR-01 | Implemented in source: four-button home with ready-plan prices, support/guides, invitations, safe navigation/feedback and ready-node label. CI and new live acceptance are tracked separately. |
| UXR-02 | Planned: direct plan → payment → receipt, copy and resume; preserve price/ownership checks. |
| UXR-03 | Planned: Admin receipt alert/approve/reject → automatic existing fulfillment → buyer notification. |
| UXR-04 | Planned: real account statistics, recognizable service list/details and final typography. |
| UXR-05 | Planned: compatible official RW subscription page and bot integration. |

Only UXR-01 execution/merge is authorized in this checkpoint. #126 begins here and completes in UXR-04; #127's general feedback begins here and receipt ForceReply completes in UXR-02. Missing Admin receipt alert #117 and deferred Host Profile debt #111 remain open.

## Controlled MVP Sales happy path — operator-confirmed live checkpoint (2026-10-20)

- **LIVE PASS for purchase → receipt submission → operator payment approval → subscription activation**, as reported by the operator after the quote-cache fix. The same session already confirmed the new-server/Node/Host path and real Shadowsocks client connectivity. Source fixes #112/#113 and their CI are distinct from this live evidence.
- Remaining closeout: diagnose/verify the missing Admin receipt notification, apply the agreed manual-node menu rename, and retain separate evidence for the remaining release checks rather than assuming them from activation. No new feature phase or multi-protocol scope is opened here.
- This documentation checkpoint is not public-launch approval and changes no runtime configuration, code, money or provider state. See the latest evidence boundaries in `docs/000-CONTEXT.md` and `docs/025-SALES-BOT-ROADMAP.md`.

## Sales E2E defect — database-cached quote restoration (2026-10-20)

- During controlled live checkout after Squad verification, the operator hit an invalid/expired preview. Reproduce with the real database cache, not only the array test store.
- Fix only Laravel's cache class allow-list for the existing immutable `PlanPriceQuote`; retain expiry, buyer isolation, single-order retries, all financial/Provider gates and rejection of unrelated serialized classes. No new feature, migration, dependency or remote write.
- Acceptance: pre-fix reproduction and fixed PHP 8.4/8.5/PHPStan/Pint/MySQL CI, followed by fresh post-deploy Sales preview → one pending-payment order. Receipt/fulfillment/client E2E and the previously agreed Node-menu rename remain separate remaining work.

## NW-03 live-test fix — explicit Node management port (2026-10-20)

- Operator confirmed that the installed Node listened on 2222 while the panel attempted 443; manually saving Node Port 2222 restored panel/Admin Bot connectivity.
- Scope: send `port: 2222` only from the existing server-setup registration coordinator; preserve manual Node creation, SSH input, inbound/Host ports and all authorization/replay guards. Regression assertions cover both registration paths.
- Acceptance: source CI and a fresh post-deploy wizard registration are separate gates. The existing Node is already manually corrected; Host/Squad/client acceptance remains pending, so this is not full NW-04 Live PASS.

**NW-04 review / requested live reset checkpoint (2026-10-18):** Source CI passed, but *destructive VPS reinstall and panel Node/Host removal have not started*. Preflight requires inventory of existing Host, User, Profile/Inbound and Squad dependencies, provider snapshot/rollback, Runflare real SSH/Queue/Cache checks, and explicit verification that panel Node management port matches the installer-fixed 2222. See [NW04 live-reset preflight](NW04-LIVE-RESET-PREFLIGHT.md) before touching the existing active Node. No code/flag/server change authorized by this documentation review.

## NW-04 — Final source review, recovery and operator acceptance (2026-10-18)

- Final MVP Node setup UX remains in existing Admin Node management (NW-01 → NW-02 → NW-03), no parallel SSH/Provider subsystem and no Sales/Billing work. New Admin-only `nw4:recent` callback and contextual `↪️ ادامه راه‌اندازی اخیر` button read one authorized **nonsecret** bookmark in Cache for up to three hours; it is also available if the Provider Node inventory GET fails. No extra migration or dependency.
- Recovery fixes: a detached installation stuck in **launching** can be checked using existing pinned SSH *read-only* status without replaying the Queue job or issuing Provider writes. Failed/uncertain/pending states have clearer operator guidance. Cancel retires NW-01/NW-02/NW-03 pending UI drafts; old Node/Host/Profile routes retained. SSH credentials remain encrypted and deleted on confirmed Node running; no credential is stored in the bookmark.
- Security gates stay default OFF: `NODE_SSH_SETUP_ENABLED=false`, `NODE_SSH_INSTALL_ENABLED=false`, `REMNAWAVE_WRITES_ENABLED=false`. Admin Trusted Root/private-only; no silent retry, no Host auto-enable, no automatic Squad/user mutation, no firewall edits, no destructive migrations.
- **Acceptance is split:** PHP 8.4/8.5, Laravel/Pest, PHPStan/Pint, disposable MySQL CI and fake SSH/API/Queue/RBAC regression tests may close NW-04 **source/CI only**. A real isolated VPS, Runflare SSH, Telegram password deletion, actual Node Connected, Host binding and client egress require separate operator live evidence. Runbook and rollback: [NW04-OPERATOR-ACCEPTANCE.md](NW04-OPERATOR-ACCEPTANCE.md). Do not claim Live PASS without that evidence.


## NW-03 — Supervised Node registration and disabled Host (2026-10-18)

- Source scope: Reuse **NW-02 completed** `nw02:status` cache checkpoint (`state=running`), verified root/private Admin UI, `ManageAdminNodes` and `ManageAdminHosts`. No new provider client, schema, queue, payment, Sales Bot or parallel management system. The NW-03 coordinator only orchestrates these existing Actions.
- Flow: after a real NW-02 running state, show `تکمیل اتصال سرور`; explicitly confirm registering the selected name/IP, original profile and inbound through existing NODE-01. On a confirmed Node UUID, poll fresh Provider GET by UUID until `isConnected=true` and `isDisabled=false`. Never show Connected based solely on a successful POST. Then ask the operator for the *client inbound port* (NOT SSH port 22 or Node management 2222); independently confirm and create the Host **disabled** through existing HOST-01. Use existing HOST-02 details/enable (with its own one-use confirmation); no automatic Host activation.
- Safety: both `NODE_SSH_SETUP_ENABLED` and `NODE_SSH_INSTALL_ENABLED`, plus the **existing** `REMNAWAVE_WRITES_ENABLED`, must be enabled by the operator for Node/Host POSTs; all default to false, so merge performs no live writes. Admin-only callbacks and actor-scoped, 10-minute one-use confirmation tokens; lock registration per installation, mark `uncertain` *before* each POST, disallow replay and duplicate names/hosts. A lost/invalid provider response requires manual inventory reconciliation, never a second automated POST.
- Verification: fresh profile/inbound membership and Node/Host existence checks precede each write. A Node with a confirmed UUID may still be disconnected. A Host has a confirmed UUID but counts as **fully verified** only if remote details match expected remark/address, disabled status, exact profile and inbound UUID. If Remnawave reports unknown/null or all-zero profile bindings, report incomplete verification, keep Host disabled and ask for manual inspection; do not invent successful wiring. Existing Internal Squad membership is **not** automatically changed or inferred; operator must verify Squad access before enabling a customer-facing Host. Real client egress/traffic E2E remains NW-04.
- No new DB table or migrations. Non-secret checkpoint extends existing NW-02 Cache entry (3h TTL, so delayed operations can expire; reconcile manually). Credentials are not resurrected; NW-02 already destroys them at confirmed running. Do not display raw Provider payload or secrets in Telegram.
- Evidence: source-level CI with faked Provider responses is not a real Node registration, Squad approval, Host enable or live client test. No Production flags are changed by GitHub merge; real operational acceptance remains separate.


## NW-02 — targeted first-boot firewall prompt recovery (2026-12-05; operator-approved)

The Finland VPS incident showed the provider's cloud-init final runcmd waiting indefinitely inside `apt-get install -y iptables-persistent` at the IPv4/IPv6 save dialogs. The existing 180-second readiness deadline and native APT lock handling remain. On a fresh Docker-less host, only a unique root-owned whiptail dialog with the exact English prompt, verified cloud-init → runcmd → apt-get → dpkg → debconf ancestry, at least 15 seconds of process age and no existing saved IPv4/IPv6 rule files is eligible. Use a Linux pidfd with revalidation, at most one SIGTERM to each verified dialog per installation. Never signal apt, dpkg or cloud-init itself, delete locks, rewrite firewall rules, replay installation, or repair unrelated package failures. The provider package can still save the current rules as part of its original configuration; this is not an explicit answer of No. Unsupported Python/kernel, ambiguous ancestry, existing saved rules and other prompts retain the bounded wait/failure path. Continue only after cloud-init and the existing dpkg audit permit installation. No new dependency, cache lock, queue, migration, SSH permission or provider mutation; preinstalled Docker and prepared Node paths remain unchanged. Tests mock process identities and signals; fresh VPS acceptance remains separate.

## NW-02 — automatic SSH installation engine (2026-10-18)

- Scope: A separate root/private Admin confirmation after a successful NW-01 verified fingerprint/password preflight, an opaque-ID single-attempt Laravel Queue job, fixed remote installer launch and status refresh. Existing Admin Node/Host/Profile actions are reused for navigation, not duplicated. No Remnawave Node POST, Host creation, Squad mutation, customer provisioning or purchases in NW-02.
- Gates: both NODE_SSH_SETUP_ENABLED and independent NODE_SSH_INSTALL_ENABLED must be true; install gate defaults false, including on merge. The existing REMNAWAVE_WRITES_ENABLED remains unchanged and off by default. Never run a live install from an automated merge.
- Auth: validated public IPv4 and trusted private Super Admin; only preverified root password SSH is supported. The previously operator-confirmed ED25519 known_hosts identity is strictly pinned by OpenSSH. Password message deletion remains required in NW-01.
- Queuing: consume a 10-minute one-use install confirmation, reserve each target IP once per 3h via existing Cache, store only Laravel-Crypt-encrypted SSH secrets in short-lived shared Cache (max 2h), serialize only a random identifier into the queue; one try/55-second launcher maximum. A dropped SSH response is classified uncertain, never auto-replayed. Confirmation is required to start real remote writes.
- Remote: use ssh with dedicated ephemeral SSH_ASKPASS subprocess environment, no secret argv, fixed root-owned payload on stdin; refuse an existing /opt/remnanode Compose or .env and an existing remnanode Docker container. Detached systemd installation runs the official Docker apt packages if needed; uses tagged remnawave/node:3.4.6, host networking, NET_ADMIN and NODE_PORT=2222. A validated GET /api/keygen response.secretKey is transported only through pinned SSH and written 0600 to the remote Node .env; no provider POST. Status is fixed-value only (pending/installing/starting/running/failed); server process logs are not forwarded to Telegram.
- UI: one explicit start-install button after SSH preflight, followed by check-status and back. Running means remote container launched, NOT that Node is registered, connected, provisioned or VPN tested; those are NW-03/NW-04. Requires production queue worker, shared encrypted Cache, permitted outbound SSH, ssh/ssh-keyscan and working systemd on VPS, Docker repositories reachable. Status can expire; no blind retries. Existing user configuration is not deleted/overwritten.
- Risk: Do not expose Node API port 2222 publicly; restrict it to the panel IP using VPS/provider firewall after installation, and retain SSH access. The installer does not alter system firewalls (would risk cutting off SSH), change existing Docker setups or roll back apt side effects. An interrupted install can leave staged files; operator must inspect the VPS before manual cleanup. Telegram bot chats are not E2EE; rotate the root password after use.
- Verification: fake HTTP/Queue/SSH tests and CI are source-only; no live Runflare outbound SSH, Telegram password-message deletion, official keygen response or fresh VPS install is claimed without an operator smoke. NW-02 must not be marked production-ready on source tests alone.



## NW-01 — Password SSH preflight wizard (2026-10-18)

**Source scope and gate:** Admin Bot linked trusted Super Admin only, private chats. Adds separate NW-01 route and text wizard for public IPv4, name, SSH port, SSH username/password, existing Config Profile/Inbound. Feature gate NODE_SSH_SETUP_ENABLED defaults to false; it is separate from REMNAWAVE_WRITES_ENABLED and does not enable any provider writes.

**Credential handling:** delete the Telegram password message before caching; if Telegram deletion fails, abort without caching. Encrypt the temporary password using Laravel Crypt, in the actor+bot scoped cache for 10 minutes, never persist it in SQL or return it in a message. Cancel/expiry/single-use consume it; bot chats are not end-to-end encrypted, so operator should rotate the password after the check. Readiness only supports public IPv4 and a strict one-time OpenSSH host-key fingerprint approval (compare with independent VPS provider console).

**Read-only preflight:** discover ED25519 SSH host key, show SHA256 fingerprint, then authenticated OpenSSH test with strict pinned known_hosts and one fixed read-only Linux/Ubuntu/Debian command. The password goes only to a short-lived SSH_ASKPASS subprocess environment, not argv/logs. No arbitrary operator command, installation, Node POST, Host creation, or financial mutation. Uses existing Symfony Process, Nutgram routing, ManageAdminNodes reads, cache and RBAC; no new Composer package or migration. Old NODE-01 create/Node operations, Host and Sales remain unchanged.

**Operational qualification:** PHP source/HTTP-fake tests are NOT real SSH testing. The deployed Laravel runtime must provide ssh and ssh-keyscan, execute permission for resources/scripts/nw01-askpass.sh, outbound TCP SSH, and a valid encryption key. A real isolated VPS/operator smoke is required before setting NODE_SSH_SETUP_ENABLED=true. No production activation is authorized by merge. SSH access/OS/host key or Telegram deletion failures must fail closed without logging credentials.

**Acceptance / follow-up:** gated-off UI not advertised; non-root/group denial and stale callback replay; valid guided input, no SSH secret in UI or unencrypted cache; GET-only provider queries; no regression of NODE/HOST/CFG routes. NW-02 worker-driven install, NW-03 provider registration and Host, NW-04 end-to-end tests are future phases, not implemented here.



## Final scoped review and Admin UI polish — MET / NODE / HOST / CFG (2026-10-17)

- Reviewed latest `master` after MET-01/02, NODE-01/02/03, HOST-01/02 and CFG-01/02 against Admin/Sales isolation, authorization, one-time confirmations, default-OFF provider mutations and the compact Persian UX contract.
- **Usability fix:** MET-02 historical traffic panel formerly linked only the first ten Nodes to their top-user report. New `metrics:page:{days}:{page}` keeps bounded ten-item inline pages, visible previous/next buttons, validation and current-page refresh for all permitted Nodes (up to existing 500-node read ceiling). It reuses the same read Action and query windows; no extra polling, database or API endpoint.
- **UI-only polish:** Provider overview groups four existing destinations into a two-column inline menu; Node/Host/Profile lists and details show clear read-only status instead of displaying inoperative mutation buttons when `REMNAWAVE_WRITES_ENABLED=false`. The actions and routes remain available when authorized writes are enabled, and their independent ACL/flag guards are unchanged. Profile deletion is not offered when a known Node dependency exists or Node relationships are unverified; the actual Action still checks all Node/Host dependencies on confirmation.
- Out of scope: changing Remnawave response mappings without live evidence, adding long-term analytics, unlocking provider writes, modifying provisioning, changing config profile JSON, or new abstractions. Live Remnawave/Telegram accuracy and mutation effects **are not verified** by source/CI tests, and require operator smoke testing. PHP 8.4/8.5, PHPStan, Pint, disposable MySQL and Sales route isolation remain the merge gates.


## CFG-02 — Controlled Config Profile lifecycle (2026-10-17)

- **MVP scope:** Private trusted Super Admin Admin Bot creates a named **base-only** Config Profile using a fixed minimal, non-listening Xray config: `{log:{loglevel:warning}, inbounds:[], outbounds:[{tag:DIRECT,protocol:freedom}]}`. It deliberately contains **zero inbound listeners, user accounts and cryptographic secrets**, and is not automatically linked to any Node or Host; operator must configure real Inbounds in the trusted Remnawave panel before use. Other actions: safe **rename only** (PATCH UUID+name; no raw Xray edits) and deletion with proof of **zero Node and Host dependencies**. Existing CFG-01 browsing preserved. No general-purpose JSON editor, private key duplication, inbound mutation, complex preset library, default selection or production provider writes.
- **Controls:** Existing `REMNAWAVE_WRITES_ENABLED` stays default OFF. One 10-minute root-bound confirmation ticket is consumed before any provider POST/PATCH/DELETE; no automatic retry of ambiguous remote outcomes. Root authorization and the write flag checked again under `profiles:mutation` lock. Create requires a unique 1–64 character safe name. Rename re-reads the current profile identity and blocks unchanged names. Delete holds existing `nodes:mutation` and `hosts:mutation` locks while it rechecks latest profile identity, CFG-01 Node associations (must be explicitly verified empty), and **every Host** association (no linked or unknown binding permitted); any incomplete, failed, stale or ambiguous data blocks deletion. This protects in-app races but cannot make external panel writes atomic.
- **UX:** Admin `cfg2:begin/prepare/apply/cancel` links from Profile list/detail; input is name-only, with one-shot preview, copy-safe bounded names, return/cancel and clear warnings for incomplete base profiles and destructive deletes. Conflicting Node/Host text drafts are retired on new wizard starts and vice versa. No Sales route, database schema, new dependency, config flag or CI workflow alteration.
- **Acceptance:** Fake-HTTP tests verify endpoint methods and exact payload allowlist, disabled writes, root/private-only routes, name/UUID validation, no duplicate submits after 504, rename preserving config, deletion blocked by linked/unknown Nodes/Hosts and stale profiles. Pre-merge CI requires PHP 8.4/8.5 + PHPStan/Pint + MySQL. **Actual Remnawave v3.4.4 acceptance of the fixed empty-Inbound template, live Telegram UI and production effects remain unverified** and must not be asserted as tested. No real Provider write is issued by this work.


## HOST-02 — Safe Host operations / final MVP Host controls (2026-10-17)

- Scope: private Super Admin single-Host edit (remark/address/port only), enable, disable and **disabled-only delete**, plus essential paginated multi-select enable/disable (up to 20 selected Hosts). Existing `/hosts` list/detail and HOST-01 creation remain intact; new actions appear only in the Admin Host screens. No bulk delete, bulk update, reorder, clone, changes to Profile/Inbound, TLS/SNI or other advanced API settings.
- All provider mutations reuse `ManageAdminHosts`, existing version-pinned operations `HostsController_updateHost` (PATCH /api/hosts, UUID in JSON), `HostsBulkActionsController_{enableHosts,disableHosts}` (POST with `uuids`, including one UUID for single toggle), `HostsController_deleteHost` (DELETE /api/hosts/{uuid}). The shared `hosts:mutation` Cache lock serializes every HOST-01/02 mutation. A fresh Host read/inventory and **exact safe snapshot equality** under this lock rejects stale edits, status flips, disappeared Hosts or changed memberships. Unknown status cannot be toggled/deleted; deletion requires disabled=true. Bulk changes never exceed 20 and reject mixed-status/no-op/duplicate selections.
- Telegram: a private, allowlisted active Super Admin sees action previews with exact Host identities and connectivity warnings. A 10-minute draft has a root-bound random 32-hex one-use confirmation ticket. The ticket is atomically consumed **before** an outbound mutation and cannot be replayed or automatically retried after uncertain remote outcomes. Every operation checks RBAC and existing **default-OFF** `REMNAWAVE_WRITES_ENABLED` both before preparing and immediately prior to the provider request. Stale Node/Host free-text wizards are retired when a competing wizard begins.
- Evidence/limitations: fake Remnawave HTTP, Nutgram and isolated Admin/Sales router tests cover PATCH/POST/DELETE contract, permissions, write gate, stale state, disabled-before-delete, selection across pages, single and batch one-use behavior, 504 uncertainty, and preservation of HOST-01 functionality. CI must pass PHP 8.4/8.5, PHPStan, Pint and MySQL before merging. Provider write effects, real live Telegram, actual Host routing and customer connectivity **remain unverified** until explicitly approved operator smoke. No production toggles, migrations, dependencies or provider requests were authorized.


## HOST-01 — private Admin Host browsing and guarded create (2026-10-17)

- MVP scope: `/hosts` and private root-only `host1:list/view/begin/profile/inbound/apply/cancel` callbacks linked from the existing server overview and Node UI. Read-only paginated, bounded Host list and safe Host details display `remark/address/port/isDisabled` plus the optional two inbound UUIDs; no raw provider fields, credentials, or customer links. A Host is a client connection entry, not a VPS/Node.
- One guided three-step create wizard: `remark | address | port` → choose an existing Config Profile → choose **one** inbound belonging to it → one-time short-lived preview/confirmation. The version-pinned API requires `inbound: {configProfileUuid, configProfileInboundUuid}`, `remark`, `address`, `port`. A newly created Host is explicitly **isDisabled=true** to prevent accidental customer exposure before later controlled activation. The global `REMNAWAVE_WRITES_ENABLED` flag stays OFF by default; starting this wizard while disabled does not persist a draft.
- Reuse the existing API Client, `ManageAdminNodes::profiles/inbounds`, active trusted Super Admin check, `TelegramBotContext` and Cache. Verify current Profile/Inbound membership and write authorization within a shared `hosts:mutation` cache lock around exactly one provider POST. Consume one-use root-bound confirmation before requesting the provider; uncertain response is never automatically retried. Invalidate stale conflicting Node drafts (and vice versa) to preserve text-routing precedence.
- No new dependencies, migrations, flags, sales/customer features, Host update/delete/enable/batch (reserved for HOST-02), Xray config edits, Node installation or live provider execution. Fake-HTTP/Telegram tests verify authorization, GET-only list/detail, disabled-by-default create, valid body shape and one POST, stale/revoked cases, request validation and uncertain-response replay safety. PHP 8.4/8.5, PHPStan, Pint, MySQL CI required before merge; production deploy/live Telegram and real Remnawave acceptance are separate and unverified.


## CFG-01 — read-only Config Profiles and Inbounds (2026-10-17)

- **Scope:** Existing private Admin Bot adds `/profiles`, paginated `cfg1:list:{page}`, and `cfg1:view:{uuid}:{page}` reachable from «وضعیت سرورها» and «مدیریت نودها». The screen lists existing named Config Profiles (at most 30 via existing ManageAdminNodes), safe Inbound tags (up to 30, display capped at 20) and an optional list of associated Node names (display capped at ten). Navigation and refresh are simple Persian buttons; no Xray raw config/credentials/tokens are shown.
- **Reuse:** Existing `ManageAdminNodes::profiles/inbounds`, version-pinned `RemnawaveNodesApi::all`, `AssertCatalogManagementAccess`, `PrivateTelegramUser` and Nutgram. Authorization is rechecked by the Application Action and UI for each callback, and the selected Profile UUID must still be in the latest provider list. An optional Node-to-Profile relationship is shown only when *every* returned Node supplies a valid UUID/name and an explicit `configProfile.activeConfigProfileUuid`; otherwise «اطلاعات ارتباط نودها در دسترس نیست» is displayed, not an inaccurate zero-dependency claim.
- **Limits:** **No writes**, Provider flags, API architecture change, schema, new dependencies, Xray editor, new web UI, Sales navigation or Node mutation. CFG-02 create/edit/delete remains a separate approval/scope. This is not proof that a real provider reports the optional relationship fields: operator must verify the live API/Telegram rendering before considering production UX accepted.
- **Evidence:** fake-HTTP feature tests verify GET-only safe projections, valid and malformed UUIDs, stale Profile selection, optional Node linkage and failures, revoked/ordinary operator and group-chat denial; PHP 8.4/8.5, PHPStan/Pint and MySQL CI are the pre-merge gate. Live Telegram/Remnawave smoke remains outstanding.


## MET-02 — Admin historical traffic and per-Node users (2026-10-17)

- MVP: Private root-only Admin `/traffic`, 7/30-day `metrics:range:{days}` and Node detail `metrics:node:{days}:{uuid}`; linked from MET-01 dashboard. Inclusive UTC calendar dates, on-demand refresh, daily trend, Node aggregates only from complete validated series matching known Node names, and top ten provider-reported users for a currently existing Node. No arbitrary Telegram dates/UUIDs, long-range queries or new polling.
- Use existing `RemnawaveNodeTelemetry::usageHistory`, plus one guarded `topUsers` method wrapping the pinned `GET /api/bandwidth-stats/nodes/{uuid}/users` with topUsersLimit=10. No mutation endpoint, unfiltered remote user payload or customer interface. Root authorizes both in Telegram and Application Action; invalid range or stale Node fails closed. UTC period is shown explicitly and Tehran receipt time is distinct.
- Fail-safe numeric mapping: malformed, duplicate or overlapping dates, negative/imprecise/overflow byte totals and unrecognized per-node series never become fabricated zero usage. A valid daily trend survives a malformed per-node series. Per-node aggregation requires series points aligned to the reported date categories; duplicate Node names remain unavailable rather than ambiguously mapped. Top-users view displays only username and total bytes, never private identifiers/configs.
- Out of scope: unlimited date picker, persistent history, Prometheus, auto-alerts, reporting export, new schema/dependencies, Production flags, finance, Sales and Provider writes. HTTP-fake + router/authorization + PHP CI are source evidence only; real Remnawave/Telegram operator smoke remains required.


## MET-01 — Read-only Admin Bot monitoring (2026-10-17)

- Scope: /metrics and metrics:refresh in private Admin Bot only, linked from the existing server and Node screens. Shows Node counts/status, global online users, per-Node online counts, UTC dated traffic for today and seven calendar days, and time received in Tehran. On-demand snapshot only, not continuous monitoring.
- Reuse existing ManageAdminNodes, RemnawaveNodeTelemetry, RemnawaveReadApi, and mapped GET operations. Strict root authorization; independent failure handling for optional metrics; unavailable is not zero. Never sum per-node users as unique online users. Reject invalid or overflowing byte totals.
- No new migrations, dependencies, Provider writes, flags, jobs, Sales interfaces, or automatic alerts. MET-02 histories and drilldowns, Hosts and Config Profiles remain separate.
- Evidence: fake Remnawave GET-only tests, private/role security, partial failures, traffic parsing, CI. Real Telegram, real traffic metrics, and production deployment remain unverified until operator checks.


## NODE final review — focused Admin Bot UX and write safety (2026-10-17)

- Reviewed NODE-01/02/03 on `master` against `docs/017-TELEGRAM-UX-IDENTITY.md`, existing role checks, the version-pinned Remnawave Nodes API adapter, and all Node Pest cases. Scope stays limited to the existing MVP Node screens/actions; no new features, dependencies, migrations, flags, host installation, billing or Sales changes.
- List now presents one concise summary (total/enabled/connected), a single status-marked button per Node, and no duplicate rows. An active Node no longer advertises the forbidden Delete button (the server-side disabled-before-delete check is retained). Single-Node confirmations explain consequences of disable/restart/reset/delete, with distinct messages for invalidated state, conflicting in-flight operations and uncertain provider outcomes.
- Batch UI lists **exact target Node names**, desired reorder, selected profile/inbound count, changed field and **complete proposed value** at confirmation. Reorder controls are explicit numbered arrows, not clickable labels with hidden move behavior. Entering a different Node wizard invalidates the prior pending draft to prevent free-text replies reaching a stale form. Existing confirmation token and global write flag stay unchanged.
- Creation, single-Node and batch writes now share a single bounded `nodes:mutation` cache lock, including the fresh profile/inbound or Node GET and the one provider write. This conservatively serializes admin Node mutations in the MVP, avoiding cross-screen in-flight conflicts. Lock contention does not imply an attempted remote write. All operations remain root-only/private, one-time confirmed and OFF by default; no provider request is blindly retried after a possibly successful timeout.
- Acceptance boundary: dedicated fake-HTTP tests for UX text and lock contention plus existing NODE-01/02/03 suite, PHP 8.4/8.5, PHPStan, Pint and MySQL CI. Green CI does **not** verify real Telegram, production schema/deploy, Node/Host setup or live VPN connectivity. Operator-controlled live smoke remains pending.


## NODE-03 — Super Admin group Node operations (2026-10-17)

- **Approved MVP-only completion of the 3-phase Node scope:** Existing private Admin Bot «مدیریت نودها» adds «عملیات گروهی» with select-up-to-20, bulk enable/disable/restart/reset traffic; guarded bulk update of the existing Nodes API's supported fields, existing Config Profile + inbound selection, complete-list display reorder (up/down), and explicitly confirmed restart-all. Uses only the pinned \`RemnawaveNodesApi\` 15-operation adapter; no duplicate API clients, dependencies, new migrations or Sales/customer changes.
- **Safety:** allowlisted active linked Super Admin + private chat at every Telegram step and inside the shared Application Action. \`REMNAWAVE_WRITES_ENABLED\` remains OFF. Selection is bounded to a 20-node private view; a fresh panel Node GET verifies each selected UUID, name, connection and disabled state immediately before one remote operation. Reorder/restart-all additionally verify complete inventory; profile modification revalidates remote Profile/Inbound choices; bulk update uses a one-field, typed whitelist. Three-minute root-bound token is consumed under cache lock **before** writing, and the action uses one bounded batch lock. No automatic replays on timeout or ambiguous outcomes; user is instructed to reread remote state. Bulk restart and restart-all may disrupt users. No real production or staging provider operations are authorized by CI.
- **Acceptance:** isolated fake-provider/Pest test of all Node bulk endpoints plus boundary denial, stale state, no duplicate writes, remote timeout, cross-root and private-chat isolation, and full PHP 8.4/8.5, PHPStan/Pint and MySQL CI. Final live Telegram, real Remnawave Node/Host and VPN connectivity evidence is still a separate operator-controlled gate. The three planned Node feature phases are code-complete only when this PR and post-merge CI pass.


## NODE-02 — Single-node Super Admin controls (2026-10-17)

- **Approved scope:** existing Admin Bot Node detail now exposes guided **edit name/address**, **enable**, **disable**, **restart**, **reset traffic counter** and **delete** using existing 3.4.4 \`RemnawaveNodesApi\`; no bulk, Host/Node VPS installation or extra Node field wizard (NODE-03 separately planned). Admin-only \`node2:prepare/apply/cancel\` callbacks and the original legacy-text dispatcher handle a single private edit line, without breaking NODE-01 and prior routes.
- **Security:** current allowlisted Super Admin is reauthorized in each Telegram step and inside the Application Action before remote GET and immediately before the one write. All changes require \`REMNAWAVE_WRITES_ENABLED=true\`, which remains **OFF by default**, and an explicit three-minute actor-bound one-use confirmation consumed before the external mutation. Action verifies the exact existing Node UUID/name/status against a fresh GET; only allowlisted modes execute. Delete requires a previously disabled Node and explicitly warns that it is irreversible. At most one Node write can run under the same bounded cache lock. Provider timeout/unknown outcome is **never automatically retried**; UI instructs a read-only status check. A successful 202/204 acknowledges only the request, not actual remote state change.
- **Acceptance boundary:** isolated fake Remnawave/Pest permission, stale, rejection, one-time/timeout and all five mutation kinds plus edit; PHP 8.4/8.5, PHPStan/Pint, MySQL CI. No production flag changes, migration, provider request from this PR or real Telegram/Node claim. Live staged/Production acceptance still requires separate operator checks before enabling writes. Only NODE-02 implementation is authorized; NODE-03 bulk operations remain deferred.


## NODE-01 — Super Admin Node list and guarded creation (2026-10-17)

- **Approved limited MVP expansion:** Admin Bot existing «مدیریت سرورها» continues to show the original read-only overview; a new root-only «مدیریت نودها» screen and \`/nodes\` offer a bounded paged Node list, exact Node detail with connected/enabled states, and existing panel tags. Reuse the pinned \`RemnawaveNodesApi\` (GET operations); never expose raw provider payloads, addresses, tokens or URLs.
- **Create-only wizard:** «افزودن نود» → private one-line name/address entry → select one existing Config Profile → select one or more of that profile's existing Inbounds → preview → short-lived one-use root-bound confirmation. Application Action rechecks allowlisted active root, selected remote Profile/Inbound membership and \`REMNAWAVE_WRITES_ENABLED\` immediately before exactly one \`NodesController_createNode\` POST. The confirmation is consumed **before** the request; unknown outcomes require explicit read-only list inspection, never blind automatic retry. The flag stays OFF by default; no live provider writes authorized by merging source code.
- **Outside NODE-01:** edit, delete, enable/disable, restart/reset, bulk operations, Node installation on a VPS, Host creation, new finance/Sales behavior, migrations, new dependency or automatic runtime flag changes. Dedicated fake-provider/Pest tests and GitHub CI check authorization, stale/invalid state and no duplicate POST. Real Remnawave/Telegram/Node connectivity must be separately verified before production activation. Planned follow-up NODE-02 and NODE-03 remain separate approvals.


## MVP post-review safety fixes — queued root trust and reserved update recovery (2026-10-17)

- The existing Admin Bot fulfillment confirmation now carries the authenticated root user ID into the one-shot database Job. The worker **rechecks current Super Admin trust** before initiating either CREATE or GET-only reconciliation. Old queued Job payloads without an actor ID fail closed. The separately trusted operator CLI still calls the existing Application Action directly; no new Telegram routes or permissions.
- For already fulfilled and locally linked orders, a status-update reservation left in `reserved` by worker interruption is shown as «نیازمند بررسی» only when a matching `enable/disable` operation is recorded. The existing Admin «بررسی نتیجه» action uses the Lifecycle's strict GET-only reconciliation. It never retries the PATCH, and unmatched/foreign states remain blocked.
- Source regression tests cover revoked queued authorization and reserved-state recovery. Provider writes and Sales gates remain default-OFF; no DB schema, flags, finance, provider API or architectural changes. Green CI does not replace deferred live Telegram/Remnawave E2E.

## MVP-04 — Basic Super Admin subscription status management (2026-10-17)

- **MVP-only scope:** Existing Admin Bot completed-order detail now links to a small «مدیریت وضعیت اشتراک» screen. Only active, linked, allowlisted Super Admins in private chats may request a real, owner-linked customer's subscription status or explicitly confirm **Disable/Enable**. Eligible orders require `fulfilled` Sales state, completed fulfillment outbox, a unique local provisioning link and exact `sales-order:{id}` reference; the existing Lifecycle strictly verifies remote username/ownership marker before any status write.
- **Reuse and safety:** The existing `RemnawaveSubscriptionLifecycle::disable/enable/reconcileUpdate` and Remnawave users `PATCH` adapter perform all writes; never accept a provider user ID from Telegram. One-time, root-bound three-minute confirmation queues one bounded one-attempt database Job. Current root authority, order and remote state are rechecked in the worker. Uncertain provider write produces `needs_review`, no automatic retry, with an explicit **GET-only** reconciliation button. Existing idempotent operation reservation prevents competing writes. `REMNAWAVE_WRITES_ENABLED` remains OFF by default; no server flag change or live operation authorized by source CI.
- **MVP closure boundary:** No quota/expiration edits, delete/revoke, renewal, Node/Host UI, finance changes, new migration, extra dependencies or notification subsystem. Existing Admin/Sales routes and buyer subscription access remain. Code checks are isolated HTTP-fake/Pest/PHPStan/Pint and disposable MySQL; real Telegram/Remnawave, deployed DB schema, payment and client VPN connectivity remain a separately approved end-of-MVP staging/Production gate, never assumed from CI. This is the **fourth and final planned MVP feature phase**; post-launch enhancements stay deferred.

## MVP-03 — Customer subscription delivery polish (2026-10-17)

- **MVP-only completion of SB-06, not a new subscription feature.** On the existing Sales Bot «اشتراک‌های من» detail, an unactivated/unpaid subscription now links directly to its **owner-authorized Sales order** for payment/status. Existing order details retain the fulfilled → subscription link. Back, refresh and Home remain intact; no new callbacks/routes or business Actions.
- The existing explicit, private and **freshly authorized** subscription-link callback delivers the same credential only in the dedicated private message, now with a native **«📋 کپی لینک»** button when the HTTPS URL fits Telegram's 256-character copy-text limit. Longer URLs remain selectable as message text with clear instructions; never truncate or store the credential in a callback/list/log. Link previews remain disabled, and the delivered message links back to the subscription detail. When the current secure usage GET cannot verify active/usable status, the detail screen offers refresh rather than an immediately futile link button; direct/stale link callbacks still independently re-authorize and fail closed via `GetSubscriptionLink`.
- Preserves existing `GetMySubscription`, `GetSubscriptionUsage`, `GetSubscriptionLink`, `ActiveSubscriptionAccess` and Remnawave client, admin routes, billing/checkout, flags and provider writes OFF by default. No migration, dependency, automated activation, notifications or feature outside this customer-delivery path. New isolated Nutgram/HTTP-fake regression is **not live Telegram/Remnawave proof**; operator E2E remains deferred to the end of the MVP. Next approved scope: MVP-04 basic authorized subscription enable/disable only.

## MVP-02 — Admin fulfillment outcomes (2026-10-17)

- **MVP scope:** enhance the original trusted/private Admin Bot `/fulfillment` listing with a single «✅ فعال‌سازی‌های انجام‌شده» destination (`full:completed`). The existing pending/processing/needs-review queue, root-only order details and explicit operator-confirmation actions remain intact. Both lists are bounded to the latest **20** applicable orders with refresh/back navigation; no search, pagination, analytics or new persistence layer.
- **Read-only truth:** `ReviewPaidFulfillment` can now read locally **fulfilled** managed-plan orders with a **completed** immutable fulfillment outbox. Detailed success means only that ParsaGate recorded the activation; it does **not** certify live provider connectivity. A paid order with an inconsistent `completed` outbox is *not* displayed as successfully activated. Existing paid-only `authorizeRequest`, remote POST, one-time confirmation, GET-only reconciliation and identity/role checks remain unchanged and fail closed.
- **Boundaries:** no finance changes, new jobs, Remnawave calls, migration, flag changes, notifications, automatic fulfillment or production activation. Source tests on isolated DB/HTTP fakes and CI are distinct from deferred real Telegram/Remnawave E2E. Next small planned MVP-03 is customer subscription-delivery completeness; MVP-04 is basic root-only enable/disable under independent approval.

## MVP-01 — Clear connected service and checkout blocker (2026-10-17)

- **Approved MVP-only scope:** reuse OP-02 Admin plan detail and `ManagePlanSquadBinding` to display the currently stored plan service as a **human-readable remote-verified name**, or a truthful missing/stale/unavailable state. One guarded read of existing local Plan–Squad mapping; only if its revision and local verification match, make **one existing GET** `InternalSquadController_getInternalSquadByUuid`. Remote UUID/name must match strictly; errors never claim connection. A temporarily unavailable remote name is displayed separately and does not silently modify the existing buyer checkout guard. Trust/RBAC are enforced in the Application Action and the existing private Admin presenter.
- The original `CheckPlanSquadReadiness` gate remains the decisive checkout guard; the Admin read-only screen shows one actionable Persian blocker in priority order: inactive plan, missing/stale/unpublished price, missing/stale service, globally unapproved service-sales readiness, or inactive product. No change to buyer checkout, API writes, DB schema, binding confirmation, prices, notifications, background jobs or runtime flags. The original «🔗 اتصال سرویس» action and Back navigation remain.
- **MVP first:** no generic readiness engine/DTO, squad browser rewrite, new wizard, Node/Host management, analytics or subscriptions automation. **CI with fake HTTP** supports code quality, not real Remnawave/Telegram/Production acceptance. The latter is intentionally deferred until infrastructure access is available. Next approved development scopes MVP-02 (Admin paid activation outcome), MVP-03 (customer subscription delivery), MVP-04 (only basic enable/disable), each subject to its own PR.

## OP-03 — Root-confirmed Admin fulfillment (2026-10-17)

- Admin Bot gains «🔌 فعال‌سازی اشتراک‌ها» and `/fulfillment`: trusted, linked, private Super Admin views only paid managed-plan orders with existing `sales_fulfillment_outbox` intent. Selection and 3-minute, per-root one-time confirmation enqueue a **single-order Laravel Job**. No provider request happens inside Telegram Webhook. Job implements unique order key, one attempt, bounded runtime and logs only generic outcome with order id.
- Actual provider POST uses **unchanged** `FulfillPaidPlanOrder` settlement journal verification, Plan revision/Squad checks, unique durable create reservation, terminal `needs_review` on uncertain writes and protected order-to-subscription mapping. Queue duplicates cannot cause a second POST. An ambiguous order offers separate root-confirmed **GET-only reconciliation**, reusing `FulfillPaidPlanOrder::reconcile`, with no blind create retry.
- When provider writes or globally verified Squad gate are OFF, activation action is unavailable. No finance enablement, user/client signup, automatic bank settlement, automatic paid-event fulfillment, Node/Host provisioning, new migration, provider flag or root role changes. Source CI and isolated fake-provider tests cannot prove real customer VPN connectivity; live two-bot/Remnawave/bank tests remain deferred together until after OP-03 by operator request.

## OP-02 — Plan–Squad management source checkpoint (2026-10-17)

- Trusted Super Admin only, private Admin Bot plan detail → «🔗 اتصال سرویس». The operator selects an existing Squad read from Remnawave `GET /api/internal-squads`, reviews a one-time confirmation and the authorized Provisioning Action verifies the exact UUID via `GET /api/internal-squads/{uuid}` before persisting a binding to the existing `sales_plan_internal_squad_bindings` table. Changes append a small `sales_plan_audits` row. No new schema/dependency, no Provider write, no creation of Nodes/Hosts/Squads.
- The DB write checks fresh trust/RBAC, current plan revision and rejects any plan already referenced by a Sales order. Selection is short-lived and per-actor, callbacks are Admin-only; stale/forged/revoked attempts fail closed. The live-verification **global flag remains OFF**, so this locally verified binding alone does not authorize Sales checkout or Provider writes. Real panel membership, Node/Host readiness and operator sign-off are deferred to the final Staging acceptance after OP-03.
- Code tests use an isolated database and HTTP fakes; they must not be described as live panel acceptance. CI PHP 8.4/8.5, MySQL, PHPStan and Pint must pass before merge.

**OP-01 operational preflight checkpoint (2026-10-17):** Production prerequisite verification is documented in [docs/026-OP01-OPERATIONAL-PREFLIGHT.md](026-OP01-OPERATIONAL-PREFLIGHT.md), using only existing read-only Laravel/Telegram/Remnawave checks and a PASS/BLOCKED ledger. This is a documentation/source completion only: previous operator evidence showed the 2026-10-17 SB-03 snapshot migration Pending and earlier Remnawave 0 Nodes/0 Hosts; both require **fresh Production readings**. No schema, ENV, Telegram webhook, finance, Provider or job execution has been changed; OP-01 live acceptance remains open until sanitized operator output. OP-02/03 are separate phases with independent approval.

**Sales checkout UX correction (2026-10-17):** Existing Sales Bot catalog/builder and home now describe the guarded plan selection/order flow truthfully; Admin plan detail shows current *read-only* Sales checkout readiness using existing Plan–Squad and published-price checks. Buyer order text differentiates payment OFF / submitted / paid-awaiting-provisioning / fulfilled. No new checkout, Plan–Squad authoring, finance/provider writes, auto-fulfillment, schema or flag changes. Production SB-03 migration and real Remnawave/Bank E2E remain unverified; see [Sales UX correction](025-SALES-BOT-ROADMAP.md#sales-checkout-ux-correction--2026-10-17-after-sb-06).

**SB-06 code checkpoint (2026-10-17):** Sales-only /subscriptions, owner-scoped paginated list/detail, live credential-free usage/quota/UTC expiry when remotely verified, protected explicit private-link send and clean Back/Home route; reuses existing Provisioning/Identity Actions, no Admin/legacy route replacement. Remote unavailable/expired/exhausted/mismatched state fails closed; provider writes, public signup, bank and notifications remain OFF until separately approved live gates. PHP 8.4/8.5 and MySQL CI must pass; private Sales /start/menu smoke passed but real subscription E2E not yet tested. See [SB-06 acceptance checklist](025-SALES-BOT-ROADMAP.md#sb-06--sales-subscription-visibility-and-final-private-navigation-2026-10-17).

**SB-05 code checkpoint (2026-10-17):** Existing paid Sales outbox receives an explicitly invoked, default-disabled one-order Remnawave provisioning Action and GET-only reconciliation. Genuine bank/wallet settlement and current immutable verified Plan–Squad matching required; exactly one protected remote CREATE, unique order/subscription mapping, terminal review on ambiguous results, no automated retry, no new schema or consumer. Production provider writes remain OFF; staged provider acceptance deferred. Operator-reported Sales private UX smoke: 17 processed updates / 1 reachable linked contact. Detailed scope and safety: [docs/025](025-SALES-BOT-ROADMAP.md).

**SB-04 source checkpoint (2026-10-17):** Sales-only managed-plan receipt entry + private photo handler reuse existing `ManualPaymentUi` and `ManualBankPayments`; Admin Bot root `/payments`, mandatory independent `/bankconfirm` reference and single-use decision are unchanged. Buyer order detail shows latest own receipt state (pending/rejected/approved), with no bank/reference/receipt-photo disclosure. Cross-bot receipt/media and decision notifications reuse MB-05A outbox, `source_bot_key` and bounded Telegram transfer; Sales never sends Admin-only callbacks as a fallback. All bank/notifications/Sales/provider switches remain OFF by default; suppressed intents are not replayed, actual notifications require a separate operator-approved rollout. No schema, provider write or automatic bank verification. Manual Telegram/bank acceptance deferred. See [025-SALES-BOT-ROADMAP](025-SALES-BOT-ROADMAP.md) and [021-MB05A operations](021-MB05A-NOTIFICATION-OPERATIONS.md).

**SB-03 code checkpoint (2026-10-17):** Approved managed-plan checkout adds a Sales-only buyer-bound 10-minute preview/confirm, revalidates the full `PlanPriceQuote` under a DB transaction, and persists one idempotent `pending_payment` order in existing `sales_orders` with immutable plan/pricing revisions and verified Internal Squad UUID. Existing historical F09 orders remain compatible; unlimited `time` traffic uses NULL. `squad_bindings_live_verified=false` and no verified, current plan binding mean checkout is refused, not silently enabled. No bank/payment/provisioning/provider or public Sales activation. CI and real Telegram/provider/bank acceptance are separate; manual acceptance deferred. [Sales roadmap](025-SALES-BOT-ROADMAP.md).

**SB-02 code checkpoint (2026-10-17):** The Sales-only `/catalog` and `/builder` paths reuse the already-tested `PlanCatalogUi` and `ResellerBuilderUi`, with buyer-authorized `ListQuotedPresets`, `ListResellerBuilders` and `CalculatePlanQuote` pricing. Includes safe list/detail/page, 10-minute custom volume/days and current-role checks. **No checkout/order, finance, provisioning or public Sales enablement**. Source/CI and real Telegram acceptance remain separate. See [025-SALES-BOT-ROADMAP.md](025-SALES-BOT-ROADMAP.md).

**EPIC-SB / SB-01 (approved 2026-10-17):** Six phased Sales Bot plan and acceptance boundaries: [docs/025](025-SALES-BOT-ROADMAP.md). SB-01 introduces only isolated Sales /start, /menu, /account, one-time /link and explicit member opt-in using shared Identity Actions; original Admin/Member/Reseller routes remain. Production Sales/signup/notifications/provider writes stay OFF. Automated CI is not real Sales Bot smoke; operational tests were explicitly deferred.

**CURRENT two-phase RW-04 Admin panel users handoff — 2026-10-16:** RW-04A [PR #75](https://github.com/DenaSon/skynet/pull/75), merged `ee4a367`, CI [38960730198](https://github.com/DenaSon/skynet/actions/runs/38960730198) **PASS**; RW-04B [PR #76](https://github.com/DenaSon/skynet/pull/76), merged `8ef3280`, CI [38961728997](https://github.com/DenaSon/skynet/actions/runs/38961728997) **PASS**. Source and fake-HTTP/SQLite/MySQL CI closed for **both** scoped Admin-only read features. Super Admin-only Inline «👥 کاربران پنل» + `/panelusers`, page/refresh, status, detail quota/usage/expiry, strict subscription username+shortUuid check. No protected link, token, raw config, provider Write, Sales, Node or schema change. The earlier wording below saying RW-04B PR/CI is pending is historical; **live Runflare deployment and real Admin Telegram acceptance are not yet supplied**. Operator next tests `/panelusers`→select fixture→refresh→back plus stale/revoked/ordinary-admin denial and logs. This is **not** full RW-03/04 live lifecycle sign-off, nor customer Sales ownership acceptance.


**RW-04A / RW-04B operator-approved admin user read scope (2026-10-16):** RW-04A source merged to `master` as [RW-04A PR #75](https://github.com/DenaSon/skynet/pull/75), commit `ee4a367`, green PHP 8.4/8.5 + MySQL CI [run 38960730198](https://github.com/DenaSon/skynet/actions/runs/38960730198). Adds root-only Admin Bot Inline «👥 کاربران پنل» and `/panelusers`, 10-row GET-only `/api/users` pages, pagination/refresh/back, safe username+status projection. Existing local «👥 کاربران» Reply menu is preserved unchanged, so the new panel users entry is **Inline only** with command fallback; never confuse local users and provider users. RW-04B follows as a separate PR: root-only detail selection with GET `/api/users/{userId}` + GET `/api/subscriptions/by-id/{userId}`, bounded quota/used/expiry/status and a strict `username + shortUuid` match, no provider user ID in the protected subscription payload. No raw subscription URL, password, connection key, user email, provider writes, migrations, existing finance, Node/Host provisioning or Sales Bot changes. **Green CI is not live Telegram acceptance**; operator must confirm real Admin Bot menu, paging, detail, refresh, root-only denial and regression after auto-deploy.


**Approved P1 Admin Server Overview (2026-10-16):** Extend existing root-only Remnawave server screen with `GET /api/system/stats` counts: CPU cores, panel-reported RAM total/used/free, uptime, total/online users. Live read-only shape observed on Runflare; no new service/Node/SSH/OS telemetry, writes or Sales. P0 remains functional if the optional stats endpoint fails; real Telegram smoke still pending. [Bounded scope](024-REMNAWAVE-LIVE-CHECKPOINT-ADMIN-READ-PLAN.md#server-overview-p1--approved-additive-read-only-statistics-2026-10-16).


**SRO-03 explicit operator-approved simplification (2026-10-16):** Remove the temporary Admin read visibility flag; always show the existing read-only server overview to trusted Super Admin, while preserving double authorization, safe errors and independent Write/Squad gates OFF. Source change and CI do **not** constitute a live Telegram acceptance; real Runflare/Telegram smoke still required. See [updated SRO-03 read-only overview decision](024-REMNAWAVE-LIVE-CHECKPOINT-ADMIN-READ-PLAN.md#sro-03-approved-simplification--remove-admin-reads-flag).


**Current development increment — SRO-02 (2026-10-16):** Existing P0 Admin-only server overview gains guarded Inline/hybrid menu and refresh/back plus tested empty-Node/unauthorized/error paths; **code in independent PR; CI and real Telegram rollout distinct**. SRO-03 requires explicit trusted Production read-flag approval; provider writes/Sales remain OFF. [Frozen scope & handoff](024-REMNAWAVE-LIVE-CHECKPOINT-ADMIN-READ-PLAN.md#h-sro-02-implementation-checkpoint--2026-10-16).


**Current operator checkpoint — 2026-10-16:** Isolated Remnawave **3.4.4** staging is online; real Laravel read/health/inventory and one disposable staging user Create/absolute Update/Disable/Enable were operator-tested. RW-01/02 lack full formal sign-off; RW-03 is **PARTIAL**, no Node/Host; one typed subscription ownership assertion failed (17/18 batch), not a proven leak. The **next planning scope is MB-05B-live P0 Admin-only server overview with zero Nodes**, phase-split **SRO-01 → SRO-02 → SRO-03**; no implementation/flag changes, no sales/provider writes. See [current evidence and exact scopes](024-REMNAWAVE-LIVE-CHECKPOINT-ADMIN-READ-PLAN.md). **This supersedes historical “staging unavailable / BLOCKED” statements below, which remain as dated history.**


All statuses reflect **code in the repository**, not intentions. Planned milestones are explicitly marked as **NOT STARTED**. The public product brand is **ParsaGate**; legacy repository, database and provider-reference identifiers remain unchanged.

**MB-06A LIVE REVOCATION ACCEPTANCE (2026-10-16):** Operator-reported five of five Telegram checks passed (old Admin Users button, `/users`, `/admin`, old Reseller builder button and `/builder` denied following role revocation without `/start`; no new processing errors). This closes live stale-role denial, **not** full MB-06A Production sign-off: real queue-job completion and any remaining operational evidence are pending. Detailed [operator evidence](023-MB06A-RELEASE-VERIFICATION.md). RW-01 may begin independently when an isolated staging VPS is available.

**Final MB-06A provider-independent CI checkpoint (2026-10-16):** [PR #65](https://github.com/DenaSon/skynet/pull/65) passed PHP 8.4/8.5/MySQL with real DB queue execution in a disposable test database and focused legacy Member/Reseller/ordinary Admin/role-revocation coverage. **Engineering code/CI scope closed; full live acceptance OPEN** pending actual Production queued-job evidence and any still-unrecorded operator cases; subsequent non-root role/revocation smoke was operator-reported as passed (above). No new users, money/provider writes, flags, or runtime features; see [release matrix](023-MB06A-RELEASE-VERIFICATION.md).

**Latest MB-06A Production checkpoint (2026-10-16):** deployed 23 migrations `Ran`, six read-only Super Admin Bot smoke areas and callback fixes passed, `www` database queue worker observed, Runflare Cron execution operator-confirmed; full MB-06A acceptance still pending observed job processing and any unrecorded itemized routes (non-root/role-revocation smoke was subsequently operator-reported as passed). [Detailed acceptance evidence](023-MB06A-RELEASE-VERIFICATION.md). Sales/notification delivery/provider writes remain OFF.

**Approved execution contract, dependency update (2026-10-15):** [Remnawave & Multi-Bot Roadmap](018-REMNAWAVE-STAGING-MULTIBOT-ROADMAP.md). **Current path:** MB-01 (documentation accepted, PR #52) → MB-02 (PR #53 merged, `213458f`; production smoke pending) → MB-03 (PR #55 merged `e8a780b`; live smoke pending) → MB-04 (PR #56 merged, `8da5e13`; live smoke pending) → MB-05A (PR #57 merged, `580c64a`; two-bot live smoke pending) + MB-05B offline (PR #58 merged, `480f2a9`; live deferred) → MB-06A (PR #59 source/CI checkpoint and limited 2026-10-16 operator Admin smoke; full acceptance still open). **Deferred until staging server:** RW-01 → RW-02 → RW-03 → RW-04 live completion → MB-05B-live → MB-06B final acceptance. RW-04 offline fixes may proceed only when narrowly justified. This is a documentation-only re-sequencing, **not** authorization to begin development or server provisioning.

| Increment | Scope | Status |
| --- | --- | --- |
| F0 — Laravel Bootstrap | Laravel 13 skeleton and initial push | Completed on `master` |
| F1 — Architecture & Context | Module boundaries/providers, docs-as-code, registration test | Completed on `master` (PR #1) |
| F2 — Developer Tooling | PHP >=8.4.1 and portable lock; Pest 5/Larastan 3/Pint; architecture checks and CI | Completed (PR #2; passing CI on PHP 8.4/8.5) |
| F3 — Identity | Session auth; admin bootstrap; role/active access; JSON user management; tests | Completed (PR #3, PHP 8.4/8.5 CI green; 23 tests) |
| F4 — Telegram Foundation | Nutgram, secure webhook, deduplication, private account linking, inline menus | Completed (PR #4; 40 tests, CI PHP 8.4/8.5) |
| F5 — Identity RBAC | Dynamic roles/permissions, guarded Super Admin enrollment, role migration, audit and tests | Completed (PR #5, PHP 8.4/8.5 CI green; 52 tests) |
| F06-A — Telegram Navigation | Home, account, settings, admin/read-only submenus, keyboard routing and role gating | Completed on `master` (PR #6; 58 tests, PHP 8.4/8.5 CI green) |
| F06-B — Telegram Users | Search, list, profile, one-time confirmed state updates through Identity Actions | Completed (PR #8 merged; 69 tests, PHP 8.4/8.5 CI green) |
| F06-C — Telegram RBAC | Role directory, custom role creation, code-defined permissions, multi-role assignments, single-use confirmations | Completed (PR #10 merged; 83 tests / 359 assertions, PHP 8.4/8.5 CI green) |
| F07 — Onboarding & Referral | Opt-in private Telegram registration, member-only accounts, unique invitations, single-shot attribution, invitation counts | Implemented (PR #12; 95 tests/426 assertions CI green); real E2E pending |
| F08 — Billing/Wallet | Non-withdrawable reseller wallets, manual bank-transfer topups, two-posting ledger, root review, idempotency, Telegram operations | Completed on master (PR #13 merged; 106 tests / 494 assertions, PHP 8.4/8.5 CI green); live bank E2E pending |
| F09-A — Product Catalog & Pricing | Product limits 1–100 GB, 15/30/60/90-day tariffs, direct/reseller quotes (5%), terminal admin setup | Implemented and verified (PR #15; 115 tests / 557 assertions, PHP 8.4/8.5 CI green) |
| F09-B — Telegram Subscription Builder | Price shown on first buying screen, duration/volume options, custom integer input, read-only quote preview | Verified in PR #16 (135 tests / 660 assertions, PHP 8.4/8.5) |
| F09-C — Orders | Server-side fresh-quote validation, immutable order price snapshot, buyer-bound idempotent pending-payment orders, `/orders` history | Verified in PR #16 (135 tests / 660 assertions, PHP 8.4/8.5) |
| F10-A/B/C — Provider API, discovery and Nodes | OpenAPI v3.4.4 catalog (218 ops), read-only inventory, NodesController 15 routes and telemetry | **Merged on `master`** (PRs #19/#20/#21); PHP 8.4/8.5 CI green; no live panel E2E |
| F10-D — Remnawave Users + durable lifecycle | Typed Users/Subscriptions adapters, safe DTOs, SQL reservations, exact squad check, create/update read-only reconciliation | **Merged on `master`** (PR #23, master CI run 38213468652: 200 tests / 959 assertions); no Telegram/checkout provisioning |
| F10-E1 — Local ownership bridge/read model | Unique Sales-order↔Provisioning link, Sales owner-scoped keyset cursor, safe immutable subscription summaries/statuses, no provider traffic | **Merged PR #26**, master CI 38218297939 green. No payment or delivery |
| F10-E2 — Authorized shared subscription reads | Fresh Telegram/web actor identity, owner-aware list/detail, guarded secret link and safe accessible-nodes data | Merged (#27, 2026-10-12); no live E2E |
| F10-E3 — Telegram subscription presenter | Private /subscriptions menu, paged owned summaries, safe details, guarded link and nodes, UX/forgery tests | **Merged on master** (PR #28, commit 3dd9e61; PHP 8.4/8.5 CI + master run 38223868886 green); live BotFather/Remnawave E2E pending |
| F11-A1 — Wallet settlement foundation | Reseller-only, disabled-by-default wallet debit + paid order + unique pending outbox in one DB transaction, no dispatch | **Merged PR #30**, squash 76ea9e1, master CI 38226617474 green; default-disabled, no live bank/provider E2E |
| F11-A2 — Super Admin manual bank review | Telegram photo claims, private Super Admin approve/reject with two-step manual bank reference, atomic balanced direct-bank settlement + outbox | **Merged PR #33** (SHA 1cd472e; master CI 38231567621 green); default-disabled, real bank/operator E2E pending |
| F11-B0 — Unified Billing ledger and strict module boundaries | Pre-production baseline migrations, Billing-owned bank reference + shared journal/postings, wallet replay attestation, architecture tests, ADR 0008 | **Merged** ([PR #35](https://github.com/DenaSon/skynet/pull/35), SHA 8e04572; master CI 38238151791 green); live flags OFF |
| F11-B1.1 — Plan catalog foundation | Draft-first presets/builders, type/bound/audience validation, root CRUD + confirmations/audit, role-scoped listing | **Merged** ([PR #37](https://github.com/DenaSon/skynet/pull/37), SHA c3d52c8; CI 38243565483 green); NOT purchasable |
| F11-B1.2 — Plan pricing | Root-managed fixed/formula/unlimited/reseller tariffs, single-use publish, bounded integer-rial quote + buyer/revision revalidation, tests | **Merged** ([PR #39](https://github.com/DenaSon/skynet/pull/39), SHA 027c83c; master CI 38245902790 green); read-only, no orders |
| UX-TG-01 — Telegram hybrid navigation | Opt-in two-column role-aware Reply Keyboard on home/admin, existing Inline screens, secure text dispatch, regression tests and rollout flag | **Merged PR #43**, green PHP CI; real BotFather smoke pending |
| F11-B1.4 — Telegram plan management | Super Admin private plan and tariff CRUD, single-use previews, lifecycle publishing and audits, no provider dependency | **Delivered via PR #44**, green PHP 8.4/8.5 CI; private BotFather E2E pending |
| F11-B1.5 — Read-only Telegram plan discovery | Private /catalog, buyer-authorized preset browsing, published quote previews, stale callback denial, copyable Super Admin templates | **PR #45**, 298 Pest tests/1818 assertions, PHP 8.4/8.5 PHPStan/Pint green; live BotFather QA pending; no checkout |
| F11-B1.6 — Reseller builder preview | Private /builder, bounded GB/day selectors, 10-min buyer-scoped custom text input, current formula quote and role enforcement, no money/provider writes | **PR #46**, green PHP 8.4/8.5 CI (305 tests/1898 assertions), live private Telegram E2E pending |
| F11-CATALOG-01 — Telegram base products and F09 rate management | Private root /products, add/edit/status, 15/30/60/90 legacy rate editing, one-use preview, optimistic snapshot/audit, no payment/provider writes | **PR #47**, green PHP 8.4/8.5 CI (313 tests/1979 assertions); live Telegram E2E pending |
| UX-POLISH — Telegram identity and guided UI | [UX identity](017-TELEGRAM-UX-IDENTITY.md), root-only grouped navigation, native one-tap copy, step-by-step product/price and plan forms, selective plan editing; preserve all Actions and previous commands/callbacks | [PR #48](https://github.com/DenaSon/skynet/pull/48); PHP 8.4/8.5 CI required, real Telegram smoke pending; no provider/finance writes |
| EPIC-RW — Remnawave staging & operational API | Real staging and compatible admin reads; bounded direct user lifecycle; [execution contract](018-REMNAWAVE-STAGING-MULTIBOT-ROADMAP.md) | **RW-01 online (operator evidence), RW-02 P0 reads live, RW-03 partial staging CRUD, RW-04 full acceptance OPEN**; no Node/Host |
| EPIC-MB — Multi-Bot foundation & Admin operations | MB-01 [inventory](019-MB01-TELEGRAM-ROUTE-INVENTORY.md) + [ADR 0009](adr/0009-dual-telegram-bot-boundaries.md); MB-02–04 admin foundation; MB-05A notifications, MB-05B offline read models, MB-06A regression; later live integration | **MB-01 ACCEPTED (docs-only, PR #52); MB-02 MERGED (PR #53, `213458f`; PHP 8.4/8.5 and MySQL smoke CI green; live smoke pending); MB-03 MERGED (PR #55, `e8a780b`; PHP 8.4/8.5 + MySQL CI green; live Telegram smoke pending); MB-04 MERGED in PR #56 (`8da5e13`; 341 tests/2196 assertions CI green; live smoke pending); MB-05A MERGED (PR #57, `580c64a`; CI green, live two-bot smoke pending); MB-05B OFFLINE MERGED IN PR #58 (`480f2a9`; provider reads OFF until real verification); MB-06A CODE IN PR #59 (CI and operator Telegram smoke tracked separately); MB-06B NOT STARTED**; real provider requires RW-04; public Sales Bot deferred |
| F11-B1.3 — Provider binding | Plan to Internal Squad mapping, bounded bytes/UTC expiry | Planned |

| F11-B — Fulfillment/delivery | Explicit plan → squad mapping, bounded bytes/expiry, reconciled activation and owner-safe link delivery | Planned; NOT implemented |
| F11-C — Admin operations + staging | Permissioned audited actions, one-use confirmation, live panel and bank/BotFather E2E gates | Planned; NOT implemented |
| F11-D — Telegram sales activation UX | Direct and reseller post-settlement delivery over common Application Actions | Planned after F11-A/B and E2E |
| Later — Web UI | Livewire 4 + Mary UI consuming the same Actions | Deferred |
| Later — Product Domains | Define network/server/business capabilities based on use cases | Undecided |

## Current engineering checkpoint (2026-10-12)

- `master` PR #23 merge SHA `ec43b945138af3711db03bf418d0f382495e4a97`; [master CI 38213468652](https://github.com/DenaSon/skynet/actions/runs/38213468652) succeeded on PHP 8.4/8.5 with 200 tests / 959 assertions. Automated fakes **do not** certify live Remnawave/BotFather/bank behavior.
- **Immediate work:** F10-E1/E2/E3 are merged (last: [PR #28](https://github.com/DenaSon/skynet/pull/28), master CI 38223868886 green). F11-A1 merged (PR #30; master CI 38226617474); F11-A2 manual bank review merged (PR #33, CI green), OFF by default; F11-B0 unified ledger/Billing boundary merged (PR #35, master CI 38238151791 green). **Sequencing decision:** B1.4 was prioritized before B1.3 because Remnawave is not installed. B1.5/B1.6 may prepare read-only UX next, but B1.3 squad mapping and B2 dispatch/staging E2E still gate live provisioning. Never enable live money/provider writes before production DB concurrency and isolated staging E2E.
- **Hard sequencing gate:** `pending_payment` is not settled and F08 top-up credit is not service purchase. Do not connect F10-D writes to checkout/Telegram before F11 paid transition, deduped debit/outbox and isolated staging verification.
- Details and entry points: [000-CONTEXT.md](000-CONTEXT.md) is the canonical development handoff; this roadmap is milestone-level, not a second memory.

## F3 acceptance criteria
- Login/logout work through Laravel session auth with CSRF, throttling and rotation.
- An admin can be bootstrapped without shipping known passwords.
- Admin can list/create users and modify role/active state; members/guests cannot.
- Active-session deactivation, self-lockout and last-admin protections have feature tests.
- Existing tests, Larastan and Pint pass on PHP 8.4/8.5.
- Documentation matches behavior; no network features introduced.

## F4 acceptance criteria
- Portable Nutgram Composer lock resolves on PHP 8.4 / 8.5.
- Webhook rejects missing/mismatched secrets and invalid updates; retry receipts cover duplicates, in-flight and failed updates.
- User binding uses expiring one-time hashed codes, no public sign-up; private chat and active-role gates apply.
- User/admin Telegram inline menus load; no simulated admin functionality.
- Tests, static analysis and Pint checks pass; deploy steps and docs updated.

## Deferred architectural choices
Remnawave is chosen for the subscription panel API (F10). ParsaGate's own SSH/WireGuard/Core/Edge transport/tunnel/agent design, dedicated reachability testing, and live deployment topology still require separate decisions.

## F2 acceptance criteria
- `composer.json` and `composer.lock` install consistently using PHP >=8.4.1, without workstation mirror URLs.
- Pest executes existing tests and new architecture checks; static analysis and Pint run successfully.
- GitHub Actions runs tests, analysis and style verification on PHP 8.4 and 8.5.
- Context, standards, README and architectural rationale are synchronized.


## F06-A acceptance criteria
- `/start` and inline Home / Account / Settings / Administration navigation work in a private chat without creating messages for every click.
- Account text reflects the current Identity role set and active status; settings is explicitly read-only.
- Role previews are available only to trusted Super Admins; user-management previews to authorized admins.
- Unauthorized/stale callback queries cannot expose protected pages.
- Pest, Larastan and Pint are green on PHP 8.4 and 8.5; no migration or new dependency.

## F06-B acceptance criteria
- Existing /users and admin inline link open a real server-side paginated list (six per page) with stable ordering.
- Search by internal ID, email or a single name fragment, with short-lived per-actor search state and no public registration.
- Details show roles, active state and Telegram binding flag (never credentials or raw Telegram IDs).
- Status changes require a 3-minute single-use actor-bound confirmation; stale requests, disabled actors, peer-admin edits, self-deactivation and Super Admin mutations are rejected by the shared Identity Action.
- Every successful status mutation is written to the existing Identity audit log; no extra package or migration.
- Nutgram fake tests, Identity tests, Larastan and Pint pass on PHP 8.4 and 8.5 before merge.

## F06-C acceptance criteria
- Only an active, Telegram-linked, ENV-allowlisted Super Admin can enter RBAC screens and run the shared Identity RBAC actions. An ordinary admin/member must be denied even with forged callbacks.
- List roles and permission catalog, inspect their assignments, and create a custom role without changing PHP enums.
- Add/revoke existing, code-defined permissions on **custom** roles, and toggle one of several roles for existing users; protect the last remaining user role.
- Never assign/revoke `super-admin` or mutate any built-in role permissions via bot/HTTP UI.
- Every mutation requires a three-minute actor-bound, one-time confirmation; reject stale/replayed modifications and log each successful change to the Identity audit table.
- Read/actions callable by future Livewire presenters; no new migration/package; update living docs in same PR.
- Pest, Larastan and Pint pass on PHP 8.4/8.5 before merge.

## F07 acceptance criteria
- No admin identity overwritten or unilaterally converted to a public member; `/link` for operator-created accounts still works before signup.
- `/start` and deep links alone must never create accounts. Explicit one-tap opt-in in private Telegram chats, guarded by an off-by-default deployment flag.
- Every new account is `member`, without a verified email claim or a usable pre-shared password, and is uniquely linked to the Telegram numeric ID.
- Referral codes are high entropy, stable per referrer, and no personal identifiers are exposed in links. One invited account gets at most one referrer, only when first registered. Invalid/expired/deactivated flows never rewrite attribution.
- No wallet balances, commissions, sales data, provider coupling, generic registration HTTP route or new networking decisions.
- Full Pest/Larastan/Pint CI on PHP 8.4 and 8.5, then real BotFather private chat E2E before public release.

## F08 acceptance criteria
- A role-gated reseller may view only their own wallet and request credit. No account balance is writable by users or read from a mutable `users.balance` field.
- Wallet entries are integer rials; Telegram displays toman. Amounts are bounded; no floating-point arithmetic.
- A claimed receipt never credits money. Operator must independently confirm bank transfer and amount; only an active, linked, ENV-allowlisted Super Admin may approve or reject.
- Approval writes a unique verified bank reference, two balanced postings and immutable journal in one database transaction. Repeated requests, approved receipts and stale callbacks never double-credit.
- Rejection posts no credit; root review actions use a single-use, 3-minute, operator-bound confirmation. A rejected/approved request cannot be moved again.
- All financial details remain in Billing module; Sales, wallet purchases, reversals, payment gateways, commissions, refunds, withdrawals and network providers remain out of scope.
- Pest, Larastan, Pint PHP 8.4/8.5 required to merge. Live bank reconciliation and Telegram E2E must gate enabling `BILLING_TOPUPS_ENABLED`.

## F09-A acceptance criteria
- Products/rates are small, operator-managed DB records, not guessed tariffs or user-editable pricing. No HTTP or Telegram write endpoint.
- Active customers can read available products and request a **read-only** quote. Inactive/nonexistent buyers are denied.
- Volume is integer GB (1–100 globally; product-specific limits may narrow the range) and durations are explicitly 15/30/60/90 days.
- Quote formula is `base_price_rials + selected_gb × per_gb_rials`. An active `reseller` role gets 5% discount using exactly the same public rate; direct buyers pay full public rate. No float arithmetic. Zero percent is allowed by code config.
- Disabled products/rates cannot be quoted. Product rate edits affect future quotes; F09-C is responsible for immutable order snapshots.
- No orders, payments, wallet debit, provider API, Telegram purchase flow or subscription activation in F09-A.
- Run Pest, Larastan and Pint on PHP 8.4/8.5 before PR merge.

## F09-B acceptance criteria
- Logged-in active private-chat customer can open buying flow from Home or /buy. An empty catalog clearly shows unavailable rather than fake prices.
- When one product is active, buying opens directly to durations with **real** computed minimum-volume prices (1 GB globally, or narrower product minimum). Multiple products display safe paginated selection with starting prices.
- Valid duration shows preset volumes (1/10/30/50/100 where allowed, plus exact min/max), **each with current price**. A special button accepts integer custom 1–100 GB (or narrower bounds), including ASCII/Persian/Arabic digits, after a 10-minute per-actor opt-in.
- Quote preview shows actual public price, 5% role-based reseller discount where applicable and final price; re-evaluates price and role server-side. Fractional tomans round *up only for display*.
- Unauthorized, forged, inactive, expired or now-disabled selections cannot access sensitive data, mutate wallet or persist orders.
- No buy confirmation button, payment, orders, Remnawave API or migrations/new dependencies in F09-B. CI + live E2E acceptance are distinct.

## F09-C acceptance criteria
- A customer sees price before making an order; the explicit confirm button is bound to the user and a ten-minute preview and cannot be forged or used by another account.
- An order is only created if the active identity, product, duration, volume, public price and role-dependent discount are still valid and **exactly match the preview**; stale quotes require a new preview.
- A successful callback stores one price snapshot and `pending_payment` order; database-unique idempotency key prevents two orders on retry. A retry returns the same order even if the catalog rate later changes.
- Customer sees only their own orders (latest ten and individual detail). Snapshot never silently changes after operator modifies catalog prices.
- F09-C adds no balance debit, wallet reservation, payment confirmation, bank integration, subscriptions, Remnawave API or server/network code. Any future paid order transition must be implemented and verified separately.
- Tests cover ownership, duplicated callback, token expiry, stale quotes, role revocation, inactive buyer and zero Billing postings.


### OPS-ALERT-01 — operational Radar alerts (2026-12-02)

Reuse CriticalOperationLog, the configured filtering group, existing asynchronous database/Redis worker and Telegram notification sender. Opt in with TELEGRAM_OPERATIONAL_ALERTS_ENABLED=true and the existing notification gate; no new queue or table. When enabled, each critical record carries an ERR- plus 16 uppercase hex correlation ID. An atomic shared-cache 15-minute fingerprint cooldown suppresses duplicate alerts, not logs. Delivery rechecks the group and gates; a 24-hour occurrence fence prevents replay, with one attempt and HTML fallback only on explicit Rich 400/404 rejection. No raw exception, request/response, secret or customer contact data. The Admin Bot private /start ops_<ID> uses the existing root-authorized bounded log viewer; a copy button and configured Admin username provide traceability. Old logs remain readable. Best effort: unavailable cache/queue/log or Telegram can prevent delivery; a failed enqueue/send never changes the original operation, and does not trigger recursive alerts. A database-backed queue cannot guarantee alerts during database failure. Actual Telegram and production acceptance require a separate smoke check.


## Bank receipt restoration (FIN-01 — operator-approved 2026-12-14)

Root-only restoration of an incorrectly voided, fulfilled direct-bank receipt: verify the bank deposit independently, preserve the original settlement and historical correction journals, append opposing postings and a review audit, and restore the approved claim in the same transaction. Existing first-reversal keys remain valid; subsequent correction keys reference the previous journal and reject stale confirmations. Reports reuse existing valid-bank settlement queries. No wallet credit, bank refund, order state change, provider write, new schema or dependency. Provider status coordination is a separate FIN-02 scope; CI and live acceptance are separate.


## Bank receipt / provider status coordination (FIN-02 — operator-approved 2026-12-14)

Reuse the existing asynchronous Provider queue and lifecycle journal for direct-bank receipt correction, not a new provider subsystem. After committed financial correction, request one status operation keyed to that correction journal. Original managed new purchases only; protect any paid/fulfilled renewal and never disable the underlying service just because a renewal receipt was voided. Restore only a still-current completed disable caused by the exact prior reversal; never activate a previously manually disabled, expired or exhausted service. Recheck trusted root, financial revision, local link, remote identity and intervening provider changes at reservation under the order lock. No provider HTTP in the financial transaction. The receipt screen reports recorded provider outcomes independently, can explicitly re-request an unrecorded attempt and links to existing GET-only status reconciliation; ambiguous writes are never replayed. A reserved/uncertain bank-driven provider operation must be verified before another financial correction for that service; stale queued intents do not mutate a restored receipt. No new schema/dependency or live provider action. CI and real acceptance are separate.
