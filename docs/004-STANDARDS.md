## CI/CD — Pint preflight and safe automatic correction (2026-12-02; operator-approved)

Before every commit, run `vendor/bin/pint --dirty` in a real checkout with the locked dependencies and review the diff. Never claim a local Pint run if that environment is unavailable. The full-repository `pint --test -v` check remains a mandatory pre-merge gate. Under operator-approved CI-PERF-02 (2026-12-05), PHP 8.4, PHPStan, MySQL/Redis when required, and scheduled/manual PHP 8.5 start independently after change classification, without waiting for Pint. Formatting failure still blocks merge; only its isolated correction writer depends on formatting, and a correction requires fresh CI on the new exact head. Documentation-only validation, cancellation of superseded PR runs, all test coverage and master auto-deploy remain unchanged. Jobs have bounded timeouts (formatting/autofix 5m, PHPStan 10m, PHP/MySQL 20m). A failed Pint gate may generate a patch only for repository-owner PRs from an internal development branch targeting master. Keep the full formatting gate on the synthetic PR merge result. On eligible failure, check out the exact original head with read-only credentials, install its own locked dependencies, verify the SHA, and generate the patch there. If only the merge result is dirty, do not manufacture a correction. A separate writer, which executes no project code, applies only modifications to existing PHP files changed in that PR, validates the exact head and uses a lease-protected fast-forward commit. Never push to master or release branches, modify workflows, rewrite history, or loop on a failed correction. The original failing head never qualifies for merge; fresh CI is mandatory for the correction. Optional repository Actions secret `PINT_AUTOFIX_TOKEN` (a dedicated fine-grained token scoped to this repository, Contents read/write and Pull requests read) lets GitHub trigger PR CI without approval. Without it, use the built-in token; GitHub may require an explicit Approve workflows to run action for the new head. No credentials are created or configured by this change. Do not format during deployment or bypass CI. A clean-run result does not prove the automatic write path; exercise it separately on an eligible test PR before claiming end-to-end automation.

# Development and Documentation Standards

## Workflow
1. Read `000-CONTEXT.md` and relevant module/architecture docs.
2. Inspect code and identify the smallest deliverable.
3. Work on a topic branch; include meaningful tests.
4. Update at least one relevant `docs/*.md` file in the same PR.
5. Run `php artisan test`, `vendor/bin/phpstan analyse --no-progress`, and `vendor/bin/pint --test` (or `composer quality`) when possible; disclose what was not run.
6. Open PR to `master`; document risks and deferred decisions.

## CI execution and release validation policy (normative; 2026-11-18)

Keep fast pre-merge feedback and complete compatibility validation separate without removing test coverage:

- **Fast CI:** Every code Pull Request and push runs the complete Pest suite on PHP **8.4** using four isolated parallel workers, PHPStan, Pint, Composer/shell validation, and the Livewire/Vite production build plus JavaScript regression checks. No test filters or retry-on-failure fallback. Scheduled/manual PHP 8.4 and 8.5 remain serial reference runs. These remain parallel jobs where practical.
- **CI-PERF-01 acceptance (2026-12-05; operator-approved):** Compare the candidate PR against the unchanged application and test tree in master `774852b9aaa36c675575923f1e25b14b40c50773`. Serial baseline: 2603 passed, 14 risky, 1 skipped, 20586 assertions; 152.62 s on master run 47512407870 and 168.61 s on PR #754 run 47511930100. Same-revision comparison in run 47517723061 measured 65.44 s parallel versus 167.28 s serial, with all 2618 test identities and statuses matching. The only assertion discrepancy was the NW-01 password-deletion test, which accepted either a random true or false Nutgram response (8 versus 5 assertions). Replace that nondeterministic test with two explicitly mocked outcomes, preserving both branches and removing the temporary double-run diagnostic. Expected final suite: 2604 passed, 14 risky, 1 skipped, 20591 assertions (the previous 20586 plus the five assertions of the separate rejected-deletion case). Require these counts, green applicable gates and measured improvement before merging; investigate any unexpected difference. Existing risky tests remain tracked for CI-PERF-04. Do not treat a green exit alone as equivalence. If validation fails, correct isolation within the approved scope or retain serial execution. No MySQL/Redis classifier changes, Pint ordering changes, dependency changes or application runtime changes in this phase.
- **CI-PERF-02 acceptance (2026-12-05; operator-approved):** Phase 1 merged via #755 (`4efd6367`), with 2604 passed, 14 existing risky, 1 skipped and 20591 assertions in 45.50 s. In that PR's successful run 47518447542, change detection took about 4 s, formatting about 48 s, PHP 8.4 about 68 s including frontend/setup, and MySQL/Redis about 107 s; the observed job-log envelope was about 169 s. Remove only the four formatting dependencies in `tests.yml`. Verify all applicable gates, same test counts, overlapping job start/end timestamps and a shorter critical path. Preserve job names, conditions, permissions, timeouts, path classifier, exact-head correction security, PR concurrency cancellation, nightly/manual serial reference and deployment policy. A failed formatting result is still a failed workflow regardless of other green jobs. No changes to application/tests/dependencies. Extra compute on a formatting-failing head is an accepted trade-off for quicker feedback; superseded PR runs remain cancelled. This change is a candidate until reviewed and verified by CI.
- **Nightly/full CI:** The scheduled run and an explicit `workflow_dispatch` run execute the complete suite on PHP **8.4 and 8.5**, plus the disposable MySQL 8.4 / Redis 7 migration, concurrency, financial-idempotency, queue and rollback smoke tests. PHP 8.5 is not a per-PR compatibility gate; it remains a full nightly/manual compatibility check.
- **Sensitive Pull Requests:** MySQL/Redis core smoke (migration, financial and referral concurrency, trial, filtering, KPI, Redis queue and historical rollback) remains mandatory for all PRs requiring MySQL. CRM directory/performance and network IP/Node feature checks are separate optional groups only for the exact independent direct MySQL test paths audited in `.github/scripts/mysql_scope.py`; mixed groups are unioned. Any production application/domain/persistence, financial/ledger, concurrency, queue, provider lifecycle, migration, shared fixture, smoke, dependency, configuration, CI, or unclassified path requires the complete job and both groups. Only explicitly audited presentation/dispatch and independent non-smoke test paths (plus docs) may skip MySQL entirely. Keep business logic outside audited presentation/dispatch files; remove an exemption in the same PR if its responsibility changes. No broad directory exemptions beyond documentation. Classify both sides of renames from the immutable PR merge result with NUL-delimited paths; missing, malformed or unavailable input defaults to full smoke. The full PHP 8.4 suite, Pint and PHPStan remain required for code PRs, and scheduled/manual CI always runs all MySQL/Redis groups.
- **CI-PERF-03 acceptance (2026-12-05; operator-approved):** Phase 2 merged via #756 (`a841d3f`); job-log envelope 130 s versus 169 s in #755, with all 2604 passing tests and 20591 assertions. MySQL ran 123 s. Retain the single MySQL job name and its setup/core steps. Only conditionalize the six heavy feature-test commands into two groups; no smoke commands are removed or parallelized inside the shared MySQL database. The old #700 exception for the direct NW-05 MySQL test is replaced by the network group. Run classifier regression tests (including actual #754 path set, direct test groups, mixed, unknown, rename and malformed inputs), full CI on this CI-changing PR, and verify scope/skip behavior on a representative later PR before claiming measured UI-only improvement. No application, test suite, dependency, production or deployment changes. Candidate pending CI.
- **CI-PERF-04 acceptance (2026-12-05):** Phase 3 merged via #757 (`c81df4c`), with eight scope classifier tests, all 16 MySQL commands retained, 2604 passing PHP tests and 20591 assertions in 45.03 s (run 47521318738). The 14 existing risky tests are the 13 NW-02 isolated installer scenario datasets and the single Python firewall-dialog fixture wrapper in `AdminNodeInstallerNw02Test.php`; they executed `mustRun()` but registered no PHPUnit/Pest assertion. Assert the actual subprocess exit code after the existing throwing `mustRun()` call, retaining its failure diagnostics and timeout. No fixture, installation script, application, CI policy or dependency changes. Expected full suite: 2618 passed, 0 risky, 1 intentional MySQL-only skip, 20605 assertions; all other applicable checks must pass. Report measured PHP and workflow job-log durations separately. A real presentation-only PR remains necessary to quantify phase 3's selective-MySQL benefit. Candidate pending CI.
- **Documentation-only Pull Requests:** When every changed path is under `docs/` or is `README.md` / `AGENTS.md`, run `git diff --check` and skip PHP, static-analysis, formatting, frontend and database jobs. Any mixed or unknown path takes the normal code path.
- **Master pushes:** Run Fast CI after a push. Do not treat post-merge MySQL/Redis smoke as a release gate: `master` auto-deploys, so sensitive database/financial changes must pass their relevant smoke on the PR before merge.
- **JavaScript dependencies:** Use Node 22 and cache npm's download cache (not `node_modules`) with a key derived from `package.json`; use `npm install --prefer-offline`. The repository currently has no npm lockfile, so this improves repeat installs but does not claim fully locked/reproducible transitive versions. Do not invent or hand-author a lockfile; introduce one only after generating and validating it with the actual npm registry and build.
- Pin third-party Actions to reviewed commit SHAs. Preserve the existing job/check names where practical. A skipped conditional job is not evidence that its underlying test suite ran.

This policy supersedes historical roadmap statements that required PHP 8.5 on every PR or PHP 8.5 only as a separate ad-hoc check. It does not change Production deployment behavior, add dependencies, remove tests, or authorize a merge without the normal PR review and green applicable checks.

## Feedback-Driven, Evidence-Based, Incremental Development (normative)

Treat real customer/operator feedback and observed Production defects as **inputs to prioritization**, not automatic implementation approval. Keep the approved Roadmap, phase acceptance criteria, security/RBAC, financial reconciliation, Provider-write gates, nonbreaking behavior and automatic-Production-deploy risk authoritative. Follow the smallest useful feedback loop:

1. **Observe:** record a concrete user journey, incident or unmet need, its timestamp and affected workflow; omit personal identifiers and private payment/Telegram content from documentation. Separate observation from hypothesis.
2. **Verify:** inspect the latest `master`, existing Actions, data contracts and relevant logs/DB evidence with least-privilege read-only queries. Confirm the root cause and which users/roles are affected; do not assume a missing bank receipt proves payment or its ownership.
3. **Scope:** define one bounded fix or improvement, user-visible acceptance criteria, failure/replay/security guards, existing infrastructure reuse, rollback and what is explicitly **not** changing. Seek explicit approval for new capabilities, architecture, sensitive financial/Provider operations, dependencies or expanded scope.
4. **Deliver incrementally:** independent PR, focused unit/feature tests (including negative paths), architecture boundaries, CI PHP/quality/MySQL as applicable, review fixes, and an authorized merge to `master`. Preserve current callback/API behavior, queuing and data. A green mocked test does not prove real bank, Telegram or Remnawave acceptance.
5. **Validate in the field:** distinguish (a) simulated tests, (b) deployed commit/runtime confirmation, (c) operator-reported real behavior, (d) independently verified persisted outcomes and (e) aggregate trends. Record the evidence level, known limitations and result without claiming causality or commercial impact from one case.
6. **Learn and repeat:** close the small issue, revisit priorities with actual outcomes, and authorize the next scope separately. Avoid speculative analytics pipelines, auto-reminders or parallel systems; if measurement is later approved, prefer existing events and privacy-safe counts first.

**Illustrative accepted loop (2026-11-12):** a pending direct bank order without a submitted receipt and without a public Telegram username → inspect numeric Telegram identity and reachable Sales Bot chat → implement a one-shot, root-approved Sales Bot receipt request using existing notification delivery → fix a real Redis numeric-string confirmation bug → refine Persian copy and native green primary CTA → operator reports that one notified buyer submitted a receipt. The observation establishes a **successful reported journey for one buyer**, not a measured conversion rate, proof of bank transfer, or validation that all clients render green. Future candidate indicators (not implemented or approved by this text): eligible reminders sent, delivery failures, distinct orders with a later receipt claim within a defined period, duplicates/retries, and time-to-claim. Correlation is not proof of causation; no raw chat IDs or receipt photos in metrics.

The usual source process below remains binding.

## Telegram security baseline (F4)
- Only private Telegram chats can link or display account/admin menus; identify users by numeric Telegram ID, not username.
- No Bot API token, webhook secret or one-time link code in the Git repository or logs. Never report raw Nutgram or HTTP exceptions; log sanitized type/operation IDs because API URLs can embed the token.
- Verify configured webhook secret (constant-time compare), fail closed when absent; bypass only web session/CSRF by using the stateless API middleware group.
- Use DB-backed update receipts and retry on transient failures; outbound messages are not exactly-once side effects.
- A Telegram handler cannot run a shell command or directly mutate domain persistence. Call approved Application use cases. Dispatch long-running operations through durable queues in future increments.
- Configure the webhook via `telegram:webhook:set` (not the vendor hook command). Do not enable public account sign-up implicitly.

## Identity security baseline
- No public registration or default credentials; bootstrap an admin interactively using Artisan.
- Admin JSON endpoints use web-session auth and CSRF; never treat them as token-auth APIs.
- Use request validation and explicit access checks; never fill role or active flags from untrusted mass-assignment.
- Login is throttled, session ID rotated on login, session invalidated on logout/disable, and last-admin/self-lockout checks apply.

## Code
- Follow Laravel/PHP conventions and PSR-4 naming.
- Keep application rules outside controllers, Livewire components, and future bot adapters.
- Prefer typed public method signatures and focused classes.
- Do not introduce generic repositories, event buses, module loaders, or premature abstractions.
- Keep migrations reversible when feasible; never commit `.env` or credentials.
- Unit/feature tests are required for behavior changes. Pest architecture tests cover explicit module boundaries; update them when contracts intentionally change.
- Use PHP >=8.4.1; do not bypass Composer platform requirements.
- Keep `composer.lock` portable: no private/workstation-specific mirror or credentials in package URLs.

## Application settings & environment configuration

**Default for future features:** Before adding an ENV key or a new database schema for a setting, check whether the existing `spatie/laravel-settings` and `settings` table fit. Prefer this for values that an authorized operator should adjust at runtime (feature toggles, welcome copy, business thresholds, UI preferences). Do not create another settings framework, generic `key/value` model/table, parallel config store, or dependency without a documented need and explicit approval.

| Type | Preferred source | Rationale |
| --- | --- | --- |
| Operator-managed application behavior or text | Typed `App\Settings\*Settings` using Spatie | Persisted, centrally managed, changeable without application redeploy |
| Secrets, API tokens, credentials, encryption keys | Deployment secrets / ENV | Never expose credentials in bot UI or casually persist them in Settings |
| Infrastructure/deployment bootstrap (hosts, queues, runtime dependencies) | Laravel config + ENV | Deployment owns it; not a bot-managed business preference |
| Existing independently approved global emergency/provider write gate | Preserve current deployment config/ENV | A new per-feature Settings toggle must not bypass an existing global guard |
| Business records (orders, payments, subscriptions, audits) | Existing domain tables and Actions | Operational facts are not configuration values |

### Adding or editing a setting

1. **Inspect before creating.** Confirm `composer.json`, existing `app/Settings/` classes, `settings` table, Spatie repository/cache config and the actual registered settings-migration paths; reuse the existing settings UI, authorization and package. Avoid an ENV key just because a boolean is needed.
2. **Define a typed Settings contract.** Give the property a stable group/name and sensible type; read/update it through Spatie's Settings API by default. Keep business decisions in shared Application Actions, not a Telegram/Livewire presenter or a second home-grown configuration service.
3. **Initialize new properties safely.** A non-optional persisted property needs an initial value on every installation. Prefer a native `Spatie\LaravelSettings\Migrations\SettingsMigration` using `$this->migrator->add('group.property', false)` (or another validated default) in the package's *configured* migration path, with verified execution order. This is a **data/settings migration**, not a new SQL schema/table/column migration per key. Do not directly insert into the underlying `settings` table simply for convenience. If the current setup needs any migration registration/configuration, assess it before adding infrastructure. Preserve operator-edited values during rollback; never rerun destructive seeds.
4. **Authorize separately.** Management of critical toggles stays restricted to the currently trusted, active, linked, allowlisted Super Admin; other settings obey their explicitly approved RBAC. Reauthorize callbacks and single-use confirmation. A disabled toggle must not affect existing subscriptions automatically.
5. **Read current state safely.** For a Provider/financially sensitive setting, start with a disabled default and fail closed for missing/invalid/unavailable storage. Recheck the effective current setting in every final write path and queued job, not only when drawing UI. Account for Spatie caching/invalidation and multi-worker staleness explicitly; a stale cached `true` must never authorize a newly disabled operation. Use Spatie as the normal access layer; document and narrowly test any exceptional uncached persistence read instead of silently bypassing the package.
6. **Test and document.** Add focused tests for initial value, saving/reading across requests, absent row/storage failure, authorization/revocation, confirmation replay, pending-job disable, coexistence with existing ENV safety gates, and migration/rollback. Keep the release switch OFF until the appropriate controlled live acceptance.

**Historical compatibility:** `database/migrations/2026_10_30_000003_seed_sales_welcome_settings.php` and `2026_10_31_000001_seed_reseller_service_status_setting.php` were already merged using ordinary Laravel migrations and raw inserts. Their existing production deployment/history is **not** a reason to rewrite or delete them. This policy governs new work and any separately approved forward-only cleanup; do not replace already-applied migrations retroactively.

## Documentation rules
- **Code is the behavioral truth.** Mark proposed work and decisions honestly.
- Update `000-CONTEXT.md` for meaningful status/progress changes.
- Update `002-ARCHITECTURE.md` or `003-MODULES.md` for architectural/module changes.
- Update `005-ROADMAP.md` when milestones move.
- Add a small ADR for nontrivial, persistent decisions or changes to prior decisions.
- Keep documents short, with links instead of duplicated narratives.

## Commit / PR
Use descriptive conventional commits (e.g., `chore:`, `docs:`, `feat:`, `test:`). PR description must state tests run, documents changed, and any known limitations.

## Dynamic RBAC and protected roots (F5)
- Never treat `SUPER_ADMIN_TELEGRAM_IDS` as an authorization grant. A trusted root must be active, have the DB `super-admin` role, and be linked to an allowlisted numeric ID; require at least **two** distinct allowlisted IDs.
- Do not expose Super Admin role assignment, removal or root account disablement via Telegram or web interfaces. Provision from the secure CLI with confirmation.
- All permission decisions must run in Application Actions / Gates; UI-only menu checks do not count.
- Keep audit events for role/privilege mutations, without secrets, tokens or passwords.
- A role can be added dynamically; adding a new permission means first defining the corresponding application authorization check.

## Telegram UI navigation (F06-A)
- Explicit callback names only; never trust UI state or message visibility as proof of authorization.
- Re-resolve the active linked Identity account on each command and callback; use the Identity Application DTO rather than reaching into persistence from a Telegram handler.
- Unknown/deactivated accounts never see protected pages. Role-management previews require a trusted Super Admin; admin-user previews require `users.manage` authority.
- Reply to callback queries and edit the existing message for navigation. Avoid pretending a placeholder is a functional settings/users/roles page.

## F06-B user operations and confirmation
- Do not load Identity Infrastructure models inside Telegram presentation classes: browse, lookup and status-change Actions must perform current authorization.
- Always recheck actor role/activity on callback, including old buttons; role management and Super Admin protection remain enforced by Identity.
- A confirmed mutation is a one-time cache token, bound to the initiating internal actor and expires after 3 minutes. Use a cache lock for concurrent callback consumption. Final DB operation checks previous active state to reject replay/races.
- Telegram messages must never contain password hashes, link tokens or raw Telegram IDs. A name/email shown in plain text must have control characters normalized.
- Page/search queries must be bounded. Search context should expire and remain scoped to one internal actor.

## Telegram RBAC mutation safeguards (F06-C)
- A Telegram UI callback cannot grant or revoke the protected Super Admin role. Root enrollment stays in the operator CLI.
- Only active, linked, ENV-allowlisted **trusted Super Admins** may create/modify custom roles or assign multiple roles.
- Built-in `member`, `admin`, and `super-admin` role permissions are protected from Telegram edits. New permission types must be created in code with server-side enforcement before they are offered to roles.
- Every write requires a short-lived, unpredictable, one-time confirmation tied to the initiating **internal user ID**, stored in a lock-capable cache. Re-validate the DB state and actor trust inside an Identity transaction; reject stale/replayed toggles; append an audit event.
- Do not store raw Telegram IDs/tokens in role UI, callback strings or audit records. Present only predefined permissions and validated role names.

## F07 public onboarding
- Public signup is an explicit opt-in: never auto-enroll an account merely from `/start`; private-chat click plus `TELEGRAM_PUBLIC_SIGNUP_ENABLED` required. Avoid intercepting existing `/link` operator setup.
- Use numeric Telegram IDs as binding keys; `@username`, referral slug, names and arbitrary message text are never authorization identities.
- Register `member` only; never upgrade existing accounts or reactivate disabled accounts via onboarding. Do not give public Telegram users a verified email or reusable web password.
- Referral attribution is immutable, at most one referrer per newly created account, with a DB unique constraint. Invalid or missing codes never block standalone signup.
- No marketing reward or monetary ledger row can be implied by an invitation.

## F08 financial invariants
- Money is stored as integer **rials**, within an explicit validated bound. The Telegram UI accepts/display integer tomans only, converting once; never use float or mutate `users.balance`.
- Only an active `reseller` may create and submit their own topup. Only a current trusted Super Admin (linked, ENV allowlisted, active, correct root role) may review submissions.
- Financial events have a unique business key and two balanced debit/credit postings; never edit/delete them through application actions. Source-of-truth wallet balance is the ledger liability postings.
- A user-claimed transfer reference is evidence to examine, never proof of receipt. Only bank-verified reference + independent operator approval results in credit. Verified reference and journal ID must both be unique in the database.
- Final review must compare captured reference against current pending state **inside a transaction**, including locking the topup row. Review confirmations are 3-minute actor-bound one-use cache tokens.
- Payment, bank credentials, cardholder names and raw receipt screenshots do not belong in bot logs; no global ledger/account write endpoints or credit commands are exposed.

## F09-A quoting invariants
- No speculative catalog prices in code or migrations; operator provides explicit duration and base/per-GB integer-toman inputs, converted exactly once to integer rials by Artisan.
- Active Identity customer is required for every read and quote; `reseller` role must be checked fresh on each quote. All price math is server-side; client messages never supply authoritative prices.
- Volume integer 1–100 GB, four configured duration options 15/30/60/90 days; inactive product/rate cannot be quoted.
- No float, price mutation by buyers, wallet creation/credit/debit or provider HTTP traffic as a side effect of `CalculateQuote`.
- Future F09-C must re-price and snapshot server-side on order confirmation (quotes are informational and **not locked**).

## F09-B Telegram presentation
- Prices shown from the first shop screen are produced by `CalculateQuote` (not hardcoded). When only one product exists show duration+price directly, otherwise bounded product pages.
- Explicit custom-volume opt-in, 10-minute actor-bound cache state; do not accept standalone text as pricing or order authority. Parse Persian/Arabic numerals and enforce F09-A integer GB bounds.
- Any old/forged inline selection must reauthorize the linked active identity, product, duration and GB limit from DB; role-based discount is re-evaluated for every preview.
- In F09-B never expose a functional buy/pay button, create an order, debit Billing, or call Remnawave. F09-C will own order state and immutable quote snapshot.

## F09-C order invariants
- Orders are buyer-owned, single-product snapshots of current server-side public price, discount, duration and volume, in integer rials. Reject stale previews before first order creation.
- Opaque user-bound 10-minute confirmation token, database-unique idempotency key, and transactional insert-or-select prevent duplicate orders from Telegram retries. Never treat a bot button price as authoritative.
- Readers enforce active user and explicit owner match on every detail/history request. An already-created order is a stable historical record despite later operator tariff changes.
- F09-C writes **only** `pending_payment` orders. Future payment services must implement safe state transitions and independent confirmation; no wallet debit, provider action or order activation from Telegram UI.
