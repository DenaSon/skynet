## REV-04 — Mini App reseller link rotation (2026-12-12; operator-approved extension of #773)

Reuse REV-02/03 lifecycle, journal, existing provider queue job, expiry/volume checks, preflight version fence and verified connection card. Mini App-only independent default-off `DENAGATE_LIVE_REVOKE_ENABLED`, also require existing Live and Provider write gates. Web actor must be active reseller from authenticated Live session; no user-supplied actor or Provider ID. Queue entry rechecks active role, gate, ownership and version without depending on an HTTP session (confirmation already consumed); keep Sales channel and previously queued jobs compatible. Separate `live:revoke` operation key identifies source; same subscription reservation prevents conflicting writes across channels. Button appears only after explicit live link reveal and eligibility; preparation verifies the shown link still matches, hides old URL/QR, shows service name and warning. One-use 3-minute cache token bound to buyer/order/session, atomic consumption and cancellation; navigation resets draft/result UI. Explicit read-only result refresh; on verified completion reuse existing QR/copy card; unknown results never retry automatically. Locked Livewire state; no raw credential in cache/job/journal, no automatic Provider read on render. No migration/dependency/new routes, no financial, Demo or Admin UI changes. Real deployment, explicit flag activation, and real Mini App/old-link and config acceptance remain separate from fake-HTTP CI.

# DenaGate Live — Telegram Mini App rollout

**Scope:** Independent, additive web presenter over existing Laravel 13; no new Sales/Billing/Provisioning APIs, business writes, provider operations, migrations, or schema changes.

**Current source checkpoint (2026-12-02):** LIVE-PERF-01A–03B (#645–651) and the separate visual UI-01–05 sequence (#652, #653, #654, #656, #657) are merged. See [visual roadmap](037-DENAGATE-LIVE-UIUX-POLISH-ROADMAP.md). Cloudflare Radar was removed from Live and its demo in #643; any Radar timing/cache discussion below is historical. Shared Sales Application optimizations PERF-01–08 (#680–687) may also benefit Live, but no direct Mini App change or measured latency improvement is implied by those PRs. Real iOS/Android/Desktop acceptance and performance measurements remain separate.

## Phase 0 (operator)
- Custom domain: `https://live.denagate.ir` points to the SAME Laravel deployment.
- TLS and public DNS require independent operator smoke verification. Connectivity from the assistant environment was unavailable on 2026-10-30; do not mark verified.
- Keep existing `APP_URL`, Admin/Sales webhook URLs, and bot secrets unchanged.

## Phase 1A (this PR — no extra Composer dependency)
- Default-disabled host-scoped entry, Telegram Mini App HMAC verification using **Sales Bot** token, strict five-minute `auth_date` window, active Telegram binding, existing reseller role, Laravel session regeneration, repeated role check, logout.
- Sales Bot opt-in `/live` launcher only; do not alter persistent keyboards or rich message callbacks.
- Minimal, non-commercial HTML shell solely to exercise real Mini App authentication.
- No new user registrations or credentials. `initDataUnsafe` is never trusted.
- Tests must reject missing/expired/tampered data, other bot signatures, inactive/non-reseller actors, stale sessions and disabled feature. Mock tests do not count as live Telegram acceptance.

## Phase 1B (stacked PR on 1A)
- Composer-resolved Livewire 4 with a committed lockfile, existing Tailwind/Vite and bundled Alpine (no second Alpine install).
- Mobile-first minimal Persian Livewire layout with section navigation only; no simulated balances, fake usage or Sales/Billing writes.
- Livewire update requests must re-run the Live feature flag and the current active reseller authorization middleware.
- Run full CI, PHPStan, Pint and a Vite production build. Real Telegram sign-in is separate live acceptance. No deployment flag change.

## Phase 2
- Read-only reseller-owned wallet balance, sales report and service list via existing Application Actions.
- No direct database read in Livewire presenters where an Action contract exists.

## Phase 3
- Existing quote/order/settlement/renewal actions only; preserve owner checks, idempotency and business feature gates.
- No new payment or provisioning semantics.

## Phase 4
- Controlled Telegram iOS/Android/Desktop smoke, opt-in button in compact reseller navigation, deployment review and rollback.

## Deployment / rollback
- `DENAGATE_LIVE_ENABLED=false` is the default; keep OFF until DNS/TLS + actual Telegram launch are verified.
- Require existing `TELEGRAM_SALES_ENABLED=true` and the existing secret `TELEGRAM_SALES_TOKEN` in Production for auth; never store a token in code.
- When explicitly approved, set `DENAGATE_LIVE_ENABLED=true` and refresh cached config through the hosting platform. This enables both the host routes and the private `/live` command.
- Set back to `false` for rollback; this does not change Sales Bot callbacks, orders, financial ledger or provider flags.
- No independent direct-browser login is in scope.

## HTTPS origin-scheme regression patch (2026-10-30)
- **Observed production evidence:** `https://live.denagate.ir/` returned 200 over publicly valid TLS, but the Telegram login form action was rendered as `http://live.denagate.ir/auth/telegram`. Runflare forwards the TLS-terminated request over HTTP, and the web entry could consequently submit mixed-content HTTP.
- Only `EnsureLiveEnabled` for the Live host forces HTTPS **URL generation** for form, redirect, and asset URLs while rendering its response. The URL generator is reset in `finally`; neither global `APP_URL` nor Admin/Sales routes, tokens, or webhook behavior are changed.
- **Edge HTTP→HTTPS remains Runflare's responsibility** (observed 308 redirect). Do not add a Laravel HTTP redirect based on the untrusted upstream request scheme; this can cause a reverse-proxy redirect loop. Do not configure trust-all proxies.
- Regression: emulate a trusted public HTTPS connection that arrives at Laravel with HTTP scheme, assert HTTPS form action and auth/dashboard/logout redirects, valid reseller sign-in and no forced-scheme leak. CI is not an actual Telegram client smoke.
- After deploy, check `curl.exe -sS https://live.denagate.ir/` contains `action="https://live.denagate.ir/auth/telegram"` and send `/live` in the Sales Bot. Confirm a real reseller sees the dashboard. Keep the feature gate available for immediate rollback.

## Telegram Mini App 403 HMAC compatibility patch (2026-10-30)
- Incident: After HTTPS was fixed, a real Telegram Mini App GET and immediate form POST reached Laravel but produced 403.
- Root-cause risk found during source audit: previous bot-token HMAC data-check-string removed both `hash` and `signature`. Official Telegram validation with **bot token** excludes **only hash**, whereas the third-party Ed25519 verification path excludes both. Real Mini App `initData` may include `signature`.
- The patch includes any present `signature` exactly as supplied in the sorted HMAC input. It does NOT accept an unverified signature, alter signing secrets, skip the `auth_date` limit, weaken reseller RBAC or store/log Telegram initData.
- Tests: signature-present signed payload works; changed/removed signature and wrong bot token remain denied; existing signature-absent data remains supported and reseller session remains owner-checked.
- Real Telegram smoke after deploy remains mandatory: close old Mini App, send fresh Sales Bot `/live`, open its new private Web App button; acceptance is the reseller dashboard rather than 403.

## Phase 2A — Reseller Mini App visual foundation (2026-10-30)
- Approved scope: presentation-only Apple-style minimal **light** theme on DenaGate Live, primary background `#F6F8FA`, white surfaces, brand teal `#14B8A6`, dark text and accessible teal navigation states. Both desktop sidebar and native bottom tabs have the four pre-existing Livewire destinations.
- Self-host the official Vazirmatn variable WOFF2 font as `public/fonts/vazirmatn-variable.woff2`; retain upstream SIL Open Font License at `public/fonts/OFL-Vazirmatn.txt`. Imported from pinned upstream commit `6e553e33489a8f9dfaccc76860a2e3f3c1e66de7`. No Google Fonts runtime dependency, font npm dependency or extra application runtime package.
- Apply the same theme to the no-Vite Telegram login entry so that it remains visible and functional before authentication; never modify or bypass raw Telegram `initData`, HMAC, CSRF, reseller role or HTTPS-scoped middleware.
- Keep dashboard read-only placeholders explicit. Do **not** display fabricated sales, service, wallet figures; actual Application Action read integrations remain **Phase 2B**.
- Regression covers entry and dashboard styling/font, native bottom-tab navigation, action names, authenticated access and existing financial ownership/auth tests. CI, asset build and real Telegram smoke are separate. Revert the visual commit for UI rollback without changing business data.

## Phase 2B — Actual reseller-owned dashboard reads (2026-10-30)
- Scope is strictly **read presentation** for an already verified, active reseller session. The Livewire presenter only invokes `ViewWallet`, `ListMyServices::counts/handle`, `ManageResellerServiceLabels::forOrders` and `ReadResellerSalesReport` (7/30 days) through the existing Action boundaries, with no direct database queries or provider API calls in the presenter.
- Overview: current wallet balance, total linked services/local recorded active count, and the last 30-day **settled** sales total. Credit: wallet balance and last ten top-up requests. Services: at most six owner-linked paid/fulfilled records per page, optional owner-scoped customer labels, keyset 'more' and reset; **local state is not live network availability**. Reports: 7/30-day bank/wallet settled totals and counters; pending and total services are **current**, not period-filtered.
- The existing `ViewWallet` may create a missing, empty wallet exactly once via existing `WalletAccess::customerWalletId` idempotent bootstrap; it does not generate postings, top-ups, orders, payments or provider calls. This is an established Action side effect, not a new financial write path.
- Never display remote credentials, customer phone, provider identifiers, raw exception messages or any fake metric. Do not show any engineering, roadmap or phase-status text in customer-facing HTML; friendly empty/error states only.
- Keep HMAC+CSRF+Sales Bot identity/session, host-scoped HTTPS and fresh reseller role guards intact; arbitrary Livewire input cannot select a buyer ID. Unknown report windows and invalid pagination cursors are ignored/normalized; all reads remain owner-scoped. Real Telegram acceptance and source CI are separate.
- No schema migration, new external dependency, independent API, subscription mutation, renewal or top-up creation in this increment. Rollback by reverting only this read presenter/view and tests.


## Livewire interaction regression — Vite runtime mitigation (2026-10-30)
- **Reported live symptom after LIVE-3A:** reseller dashboard server-renders, but no `wire:click` tabs or purchase buttons react; ordinary HTML logout still works. This strongly suggests browser Livewire runtime failed to initialize, but no authenticated browser Network/Console or edge access log has yet confirmed a specific HTTP error.
- Livewire 4's default `@livewireScripts` fetches a dynamically routed `/livewire-{hash}/livewire.js` asset, which can fail behind edge/Nginx routing even while HTML and static Vite CSS render. Avoid inventing a Runflare setting or weakening any security middleware.
- Narrow mitigation: bundle the **existing installed Livewire 4 ESM runtime** in `resources/js/live.js` using existing Vite, switch only Live layout to `@livewireScriptConfig`, retain one Livewire-supplied Alpine instance. This removes dependency on the dynamically served JavaScript file while preserving the standard hashed **update** route, `EnsureLiveReseller`, CSRF, session, Telegram HMAC and feature flag.
- CI must run a **real production Vite build** and require the `resources/js/live.js` bundle in the generated manifest, in addition to PHP 8.4, PHPStan, Pint, MySQL, and source regression.
- **Acceptance is not CI alone:** open fresh Sales Bot `/live` in Telegram, test all four tabs + purchase catalog + quote, then verify Livewire POST to its hash-based `/update` path succeeds over HTTPS. If browser requests fail, investigate edge routing, cookies, redirects, and CSP using redacted status codes; do not blindly relax auth or proxy trust.
- Rollback: revert the small runtime/layout/Vite and verification PR. No DB, financial, provider, bot or production environment changes authorized.

## Sales Bot direct Mini App launcher — 2026-10-31

**Approved user-facing label:** `📱 اپلیکیشن` (not `پنل نمایندگی` or `Live`). The existing `https://live.denagate.ir` application, signed Telegram `initData` and Laravel session/RBAC gates are unchanged.

- For authorized `reseller` actors **and only while** `denagate_live.enabled === true`, the Sales Bot persistent reply keyboard adds a **single-button final row** `📱 اپلیکیشن` with Telegram `KeyboardButton.web_app`. Tapping it opens the Mini App with no intermediate chat message or callback.
- The existing reseller Home rich/native and Account inline keyboards also use `InlineKeyboardButton.web_app` for the same one-tap action; Rich HTML uses `<tg-button type="web_app" url="...">`. The separate `/live` command still sends its original authorized Web App entry message, renamed to `📱 اپلیکیشن`.
- Non-resellers, unknown users and disabled-feature sessions must never receive the new shortcut. Stale `sales:live` callbacks remain routed to `SalesLiveEntry` for historical messages and re-check the role/gate before presenting a link. Previously issued keyboards cannot be remotely revoked; **the web session still revalidates the reseller role and HMAC**.
- All existing bottom keyboard labels/actions and their ordering remain unchanged, with the new app shortcut **only after every existing row**. Member/admin bot keyboards are untouched. When Telegram rejects Rich delivery the existing native reply-keyboard fallback remains functional.
- No new dependency, persistence, provider, billing, bot token or permission changes. Regression tests cover final-row one-tap markup, resellers vs members, disabled gate, existing Rich/account entry and legacy callbacks. CI must be green at PR head and final master SHA; real Telegram mobile/desktop one-tap smoke remains separately operator-verifiable. Rollback by reverting the independent Sales launcher PR.


## Same-origin Mini App logout form fix (2026-10-31)

- **Real user evidence:** Telegram Mini App's **«خروج امن»** button displayed Chromium's **“The information you're about to submit is not secure”** warning. This is a browser indication that an HTML form's target was HTTP; it is not proof of actual credential interception. The issue must be eliminated before relying on the logout UX.
- **Minimal approved fix:** Rename the visible action to **«خروج»** and generate its POST form action with `route('denagate-live.logout', [], false)`, producing a root-relative **`/logout`** rather than a URL whose protocol may be derived from a TLS-terminating reverse proxy. The browser resolves this URL on the **same public HTTPS origin** used to display the Mini App, independent of backend request scheme. This supplements (does not replace) the existing Live-host-only `EnsureLiveEnabled::forceScheme('https')` guard.
- **Untouched:** `POST` method, CSRF token, existing domain/feature/role guards, `LiveAuthController::logout` session invalidation and secure redirect, Telegram reauthentication, Sales Bot, Livewire actions, billing and Provider operations. No global `APP_URL` change and no broad trust of arbitrary forwarded headers.
- **Regression checks:** Render dashboard through both simulated upstream HTTP and public HTTPS, assert **`action="/logout"`**, assert absence of **`http://live.denagate.ir/logout`** and the old button label, and POST logout to verify session destruction and HTTPS redirect. Full CI on final PR SHA and master SHA; real Telegram desktop/mobile smoke remains separate.
- **Operator smoke:** In the Mini App over `https://live.denagate.ir`, tap **«خروج»**. There must be no insecure-form interstitial and the app must show the Telegram-only entry page. Reopen via **«📱 اپلیکیشن»** to reauthenticate. If warning persists, inspect the **rendered form action** and network URL after deploy, not the HTML template alone; never choose “Send anyway” to bypass a genuine HTTP warning.

## Logout button removed from Mini App (2026-10-31)

- **Approved follow-up:** Remove the **«خروج»** button and the entire POST logout form from the rendered reseller dashboard header (mobile and desktop). Do not replace it with a secondary menu action or automatic logout; the Telegram client provides the usual close/back navigation.
- Preserve the existing **server-side** `POST /logout` route, `LiveAuthController::logout`, CSRF guard, session invalidation and role/session authorization middleware for compatibility and security. Removing the UI is not equivalent to revoking existing sessions.
- No other header, bot shortcut, dashboard navigation, authentication, financial operation or Provider behavior changes. Tests verify absence of the form in both simulated HTTP-backend and HTTPS-public page renders, while a direct authorized `POST /logout` continues to invalidate the session and redirect to HTTPS.
- Earlier logout-form remediation above is historical; the form is **no longer present in the UI**. CI validation and real Telegram visual smoke remain separately required. Rollback by reverting this focused PR.

## LIVE-AUTH-01 — bounded Mini App entry recovery (2026-11-29)

- Customer report: Android Telegram displayed the entry screen for five minutes without completing sign-in. No production request trace or device console was available; SDK blocking is a plausible cause, not a confirmed root cause.
- Load the existing official Telegram SDK asynchronously on entry and landing pages. Use `WebApp.initData` when ready, or the exact raw signed `tgWebAppData` launch-fragment value after SDK failure or two seconds of delay. Decode the outer parameter once, reject duplicate/malformed values, never persist or log it, and keep the normal same-host CSRF-protected POST and server HMAC, five-minute age, identity and role gates unchanged. No new dependency or copied SDK; redistribution/version evidence for local hosting was not established.
- Production access logs later showed two reseller `POST /auth/telegram` responses with HTTP 302 and no subsequent `/dashboard` request from the same Android WebView. This proves the request reached the application and received a redirect, but does not expose the response `Location` or prove whether the session cookie was accepted by the client. The successful reseller POST now uses explicit HTTP **303 See Other** (POST/Redirect/GET) to make the required GET transition unambiguous. Cookie policy remains unchanged because production session settings are host-only, Secure, SameSite=Lax and Redis-backed.
- Keep native form submission, including a legacy `submit()` fallback when `requestSubmit()` is unavailable. At most one automatic POST per document; do not retry an uncertain POST. A 15-second watchdog displays a safe fresh-launch recovery while the entry document is active (it does not cancel native navigation). Restore a recovery state on back-forward cache restoration. The demo closed state never submits.
- Log only fixed login outcome/reason names, not Telegram init data, tokens, user identifiers or upstream exception contents. No CRM, sales, provider, session or database changes. Existing server error views and redirects are retained.
- Node VM regression tests execute the entry script for delayed/failed SDK, exact raw fallback, legacy submission, deadline, duplicate callbacks, browser fallback and closed demo. PHP regression and full CI plus a fresh Android/iOS/Desktop Telegram smoke remain separate gates. Revert the isolated PR for rollback.


## LIVE-PERF-01 — opt-in request timing (2026-11-29)

Approved scope: observation only after the mobile navigation/Radar improvements; no query, cache, component decomposition, financial action, authentication or provider changes. Temporarily set `DENAGATE_LIVE_PERFORMANCE_ENABLED=true` on Runflare and refresh deployment/config cache. Default is false. Disable after gathering a bounded sample. Only successful dashboard GETs and Livewire updates on the enabled Live host with a Live reseller session marker are logged; the existing authentication and persistent middleware still apply independently. No changes to other hosts' responses.

Find `denagate_live.performance` in the existing application logs. Each record contains a random per-request trace, request kind, bounded allowlisted requested actions (navigation includes only an allowlisted section), Laravel web-pipeline duration in milliseconds, query count and cumulative query time, and uncompressed body byte counts. Counts include database events within the measured middleware, not queue workers. No SQL, bindings, snapshot, IDs, payment data, URL, IP, credentials, request/response content or raw action arguments are collected. Requested action names do not prove execution. The middleware timing excludes proxy/PHP-FPM queue delay and network travel; it is not full click latency. Instrumentation failures are non-blocking.

The opted-in dashboard adds only a diagnostic meta tag. Official Livewire 4 interceptors emit `denagate_live.request_timing` (send to response headers/body parsed/request finish, correlated via the response trace) and `denagate_live.action_timing` (action start to finish including DOM morph or cancellation/error) in the local browser console. No extra network call, storage, payload capture, automatic retry, UI overlay or remote telemetry. Physical iOS console capture requires WebView inspection; server logs alone cannot measure DOM work. Use a handful of navigation/detail/report actions on desktop and mobile before comparing; the former warm/cold Radar comparison is historical after its removal in #643. Do not run a financial operation just for timing.

Regression tests exercise scope, redaction, query counter cleanup and opt-in browser hooks; CI does not establish actual production latency. Rollback by disabling the flag or reverting the isolated PR.

## LIVE-PERF-01A — batch reseller service reads (2026-11-29; PR #645)

The bounded Live reseller service directory now reads the selected owner-scoped sales_orders rows through one OrderReader::findMany() query instead of calling OrderReader::find() once per service. The batch is limited to 50 IDs, preserves the original newest-first page order, checks the active buyer through the existing Identity boundary, scopes every row to the same buyer, and fails closed if any requested order is missing or foreign. Existing linked paid/fulfilled service filtering, subscription-state mapping, keyset cursor and provider isolation remain unchanged. serviceCounts() now uses the same active-buyer check directly rather than fetching an unused one-row order page before its aggregate.

Regression tests compare two- and six-service pages and require a fixed five-query service-page read, verify owner isolation/order/status, and ensure service counts issue only one query against sales_orders. These are source-level SQLite tests, not a MySQL benchmark or proof of Production latency. PR #645 is merged to master as 7c9c8f86; the post-merge master CI run 46290020705 passed. Source CI is not a MySQL production benchmark or proof of live latency improvement.

## LIVE-PERF-01B — sales report Island pilot (2026-11-29)

Approved bounded scope: move the existing owner-authorized ReadResellerSalesReport read from Dashboard::render() to a Livewire 4 #[Computed] property, so the query is evaluated only when the overview summary or report page actually accesses it and is memoized only for that request. Do not use persisted/shared cache for financial report values. Keep the existing Application Action as the sole owner of report queries and settlement semantics; recheck the authenticated reseller on access and preserve the supported 0/7/30-day windows.

The full report page is a single named @island(name: 'sales-report', always: true). Its report-window controls and report markup live inside the Island in a dedicated included Blade partial; the shell/navigation remains outside. Keeping the Island in the included partial gives Livewire's island compiler an independent view boundary from the shell component. The section condition is evaluated inside the Island because Livewire 4 Islands cannot be nested inside Blade conditionals. Actions inside the Island update only that region; always=true keeps it synchronized when the parent changes sections. The overview's existing 30-day summary reads the same computed property. Report read failures are logged with the existing redacted failure helper and show the existing generic retry guidance locally; authorization failures still propagate.

No #[Defer], #[Lazy], #[Isolate], child component, cache, new request endpoint, schema, dependency, financial write, Provider call, bot change or broad dashboard decomposition is included. Acceptance: unchanged financial values/fields and 0/7/30 behavior; no report settlement queries on unrelated services/credit/shop updates; request-scoped computed memoization; report controls and markup contained by the named Island; navigation outside; PHP 8.4, PHPStan, Pint and applicable MySQL CI green. CI is source evidence only; real Telegram iOS/Android/Desktop rendering and measured click/payload latency remain a separate operator acceptance gate.

## LIVE-PERF-02A — service directory Island (2026-11-29)

Approved bounded increment: isolate the service directory, search, cursor pagination and explicit page health check in one named always-synchronized Island. Read counts, page, labels and matching expiry evidence on demand through the existing owner-authorized Actions and a request-scoped computed property. Keep service details, sensitive confirmation actions, purchase-similar and navigation on the root render; opening details uses the existing root `$wire.openService()` action from the directory. Overview counts remain unchanged; detail rendering no longer fetches unused list counts. Preserve local retry and authorization propagation. No new cache, Provider operation, schema, dependency or financial logic. Restore the report retry button and strengthen report settlement query-count assertions across reporting windows. Source tests and CI are required; real device Island interactions and measured latency still require operator acceptance.

## LIVE-PERF-02B — credit wallet Island (2026-11-29)

Approved bounded increment: isolate the full existing credit page, including balance, recent top-up history, Sales Bot handoff and explicit refresh, in one named always-synchronized Island. Read the same owner-authorized ViewWallet snapshot through a request-scoped computed property only in the credit section; retain the existing overview wallet read. Reuse the exact existing Sales Bot URL validation and top-up feature gates through private helpers shared with the main render and checkout shortfall links. Authorization failures propagate; other read failures remain local with redacted logs and retry. No persistent financial cache, financial calculation or write changes, schema, new endpoint, dependency, provider operation or bot changes. Existing wallet access may initialize its existing wallet row as before; no new financial writes. Acceptance includes fresh ledger-backed balance, unchanged top-up status/history and handoff, owner isolation, one history query per credit refresh, no history query on unrelated report/service navigation, CI, and separate real-device Island/payload validation.

## LIVE-PERF-02C — shop catalog Island (2026-11-29)

Approved bounded increment: isolate the existing preset/builder catalog, recent new-order list, cursor controls, builder steps and quote preview in one named always-synchronized Island. Move the existing catalog reads and price validation to a request-scoped computed property; no changes to the canonical Actions or price/hash rules. Alpine sliders explicitly target the named Island. Opening an existing order and confirming a new order intentionally trigger a root render, so checkout and wallet confirmation remain outside the Island. Preserve recent-order pagination, buyer ownership, draft/unpublished price rejection, retry, and fresh price revalidation on confirmation. No persistent price cache, new endpoint, dependency, schema, Provider action or financial logic change. Source tests and CI are required; real device Island morph and measured performance remain separate acceptance work.

## LIVE-PERF-03A — targeted selected-plan reads (2026-11-29)

Evidence from source: single-plan discovery previously loaded the full visible catalog; preset/builder find repriced every candidate; a selected-plan render also built both full catalogs. Use one buyer-authorized SQL lookup by plan ID with the same active product, active plan and audience predicates; direct preset/builder discovery validates only the requested plan using the existing canonical quote engine. Retain list ordering and full discovery for the catalog or unavailable selection. No pricing formula, revision check, quote hash, payment, order, schema, cache, dependency or Provider changes. Shared discovery methods also serve Telegram: signatures and validation behavior are preserved and full Sales/Telegram CI is required. Regression targets: one price read for either direct discovery and two for a selected quote refresh, independent of unrelated catalog size; visibility, role changes, draft/stale rejection and exact quote values unchanged. These are source query-count acceptance targets, not production latency measurements. Broader batch catalog pricing is a separate increment.

## LIVE-PERF-03B — batch catalog price reads (2026-11-29)

Approved scope: eliminate per-offer tariff reads in the existing preset and reseller builder discovery Actions, preserving their signatures and stable ordering. A fresh buyer-authorized catalog read loads eligible visible plans and their active price rows in one group query; existing selection validation, revision checks, integer arithmetic and selling floor are shared with the single-plan quote engine. Builders are validated at their maximum legal selection; members receive no reseller discount and cannot discover builders. The batch API accepts only buyer and catalog mode, never supplied plan/price records. Direct quote and financial confirmation continue to read and revalidate the selected plan independently; no cache, schema, new dependency, financial write or Provider operation. Acceptance: one price query per nonempty group, two for the full reseller shop with both groups, independent of offer count; exact quote parity, stable ordering, fresh role/status/tariff rejection and existing Telegram/Live/Sales CI. Actual production latency remains unmeasured.
