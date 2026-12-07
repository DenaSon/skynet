## CLEAN-04 — Final Arianet configuration cleanup (2026-12-07; operator-approved)

Restore default-OFF for `ARIANET_CLOUD_FLOATING_OPERATIONS_ENABLED` and `ARIANET_CLOUD_FLOATING_GUEST_ENABLED`, ending the temporary Runflare fallback. Before merge/deployment, explicitly configure both as `true` in Production if the existing floating purchase/transfer, integrated Linux assignment and activation are to remain enabled, then verify web and worker configuration after deployment. Do not change other permissions or credentials. One existing bearer token remains scoped independently of app mutation permission. Remove the unused dedicated primary-IP change-history transport wrapper and its exclusive assertions; preserve general provider action history, existing journal rows/migrations, historical upgrade/rotation protection and ordinary operational reads. No migration, new dependency, provider/SSH write or deployment-setting mutation. Exact-head CI and runtime readiness are separate gates.

## CLEAN-03 — Retire Cloud plan upgrades and unify catalog (2026-12-07; operator-approved)

New server plan upgrades are no longer available from the Admin Bot, application actions or write transport. The former standalone datacenter/plan browser and its callbacks are removed; the purchase/quote path is the sole catalog, showing hardware and both base IRR hourly/monthly rates, including read-only browsing with purchase disabled. Keep independent purchase authorization, fresh price/stock validation, rebuild against actual disk size, safe deletion, power operations and all Floating IPv4 functionality. Preserve old journal rows, completed plan evidence used in purchase identity verification, and GET-only settlement/manual review of historical accepted or uncertain operations. An old prepared upgrade cannot dispatch. Keep historical action labels; do not clear shared locks or remove records. Remove retired upgrade/browser success tests and obsolete fixtures, retain boundary rejection and historical-read regression tests. No migration, ENV change or live provider action.

## CLEAN-02 — Simplify local Cloud/Node links (2026-12-07; operator-approved)

Keep the existing one-to-one mapping and live same-server Floating IPv4 discovery; saved mappings are still independent safety evidence for destructive maintenance and contradictory mappings. The Admin link/relink page now shows the Cloud IPv4 and exact Node names/addresses with explicit confirmation buttons, direct IPv4 matches first, and warning/danger actions for hostname or mismatched IPv4 choices. One actor-scoped ten-minute page token replaces the separate candidate and confirmation tokens; redeem one selected index once, cancel the page, or reopen a fresh list. Existing per-server and mapping locks, uniqueness, stale-preview checks and provider GET re-verification remain. Unlink retains its own confirmation even if providers are unavailable. Remove the old selection callback and unused preview path, and adapt tests for the one-page contract. No automatic mapping, no new migration, no actual provider writes, no change to FIP, NW-05 or Cloud maintenance admission. Old pending UI confirmations expire and cannot be executed through the new route.

## CLEAN-01 — ARI-03 retired (2026-12-07; operator-approved)

Primary IPv4 change is no longer available from DenaGate, including standalone changes, its dedicated queue job, exact mutation endpoint, exclusive interlocks, old approval/recovery routes and dedicated source/MySQL tests. Keep `arianet_cloud_ipv4_changes` and existing migrations unchanged for audit and preserve historic provider action/log display. Server purchase uses only `ARIANET_CLOUD_PURCHASE_ENABLED` in every environment; the former global ARI-03 write flag is removed. Ordinary server operations, Cloud/Node links, FIP-01–04 (including automatic Linux guest assignment and manual ready-address switch), bank history and NW-05 remain. Keep provider pending IP/action checks for externally initiated operations and shared safety locks. No new dependency, migration, production mutation or data deletion. Before deployment the operator must disable the old gate, reconcile any accepted/uncertain operations in the current version or provider panel, and verify zero active reservations and zero queued/running continuation jobs across actual worker connections. The remaining ARI-03 references in historical delivery records below are archival, not executable requirements.

## FIP-05 retired — operator-approved 2026-12-07

Remove smart Floating IPv4 rotation, its Admin entry points, callbacks, worker, orchestration, exclusive interlocks, rollout flag and workflow tests. Manual FIP-01–04 purchase, assignment/transfer with automatic Linux guest setup, configuration, activation, unassignment/deletion, IP bank, standby probes, and ordinary NW-05 replacement remain. Preserve existing journal rows, migrations, historical ingress allocations and log display; old approvals cannot be executed. No automatic purchase or retirement, data deletion, new dependency or live provider action. Before deploying, verify the disabled flag in running processes, no active FIP-05 receipts or outstanding queue jobs, and operator resolution of Cloud actions. Source CI and live manual regression remain separate. Historical implementation details are available in Git history.

## Floating IPv4 provider action failure diagnostics (2026-12-06)

After exact action ID, command and resource identity verification, record known asynchronous error codes and fixed sanitized diagnostics in the existing receipt and system log. Never persist raw provider error text or unknown codes. Translate resource_unavailable to stock exhaustion, distinct from account quota. Manual review remains available; never replay an uncertain paid request.

## Integrated manual Floating IPv4 assignment (2026-12-06; operator-approved)

The Admin Bot assignment/transfer preview binds the destination running server's primary IPv4, pinned SSH host key and the existing /32 method to one explicit confirmation. The existing provider assignment is submitted once. After exact action and resource GET verification, the existing asynchronous provider queue configures the destination Linux guest with the existing FIP-03 script. The same durable journal and server lease protect dispatch; the Cloud checkpoint is saved before SSH. Completion requires managed persistent guest configuration and a matching SSH fingerprint on the floating address (not proof of VPN connectivity or reboot). Completed integrated receipts qualify for the existing manual activation path. Details display last recorded Linux and SSH evidence, not live status. If pre-dispatch guest checks fail after Cloud success, release the intent and permit independent guest configuration. Ambiguous guest outcomes are read-only reconciled or explicitly reviewed before another guest attempt; checking an accepted Cloud receipt can enqueue continuation without repeating the Cloud POST. The existing standalone configure/remove and legacy Cloud receipts remain available. A transfer requires prior manual removal of the source guest configuration; no automatic removal or unassign/release, primary IP, gateway, Remnawave, Cloudflare or IP-bank mutation. No new table, dependency, ENV setting or queue connection. Source tests and actual provider/SSH acceptance are separate.

## ARI-06 — Final Hardening (2026-11-24; source PR, acceptance pending)

Operator approved narrowly scoped final hardening after reporting live ARI-05 tests. No new dependency, global lifecycle lock, migration, provider privileges or automatic provider retry. Explicit 4xx rejections in server operations release the consumed intent as failed; ambiguous outcomes remain blocked only for the affected server and can be manually reviewed after ten minutes, fresh terminal/idle provider evidence, and a private one-use operator confirmation. Reviewed is not success; never infer success or replay the previous request. The operator must independently verify the provider panel. Both flat and paginated action inventories are supported, bounded by response size and 100 pages; incomplete/unknown action history fails closed. Latest operation remains reachable after deletion. Existing plan availability no longer gates rebuild; verified completed upgrades may supersede the purchase plan without editing original receipts. Node installation retains its five-minute admission lease; a separate per-IP active-checkpoint pointer protects Cloud operations without extending that lease. Node installation and replacement use per-IP coordination and existing cache checkpoints (three-hour expiry, refreshed with progress), protecting only affected addresses; rollback protection ends on explicit client acceptance or expiry of the existing resumable checkpoint. Expired workflow evidence requires operator review before destructive maintenance. DNS dependency verification remains fail-closed; no arbitrary 20-address limit. Final confirmation re-reads dependencies inside the same per-IP lease and rejects changed or expired previews. Cloud power and maintenance use the existing database cache to map an IP to the exact durable operation row before dispatch; only an active dispatched row blocks, irrespective of the three-hour Node workflow checkpoint. Terminal rows release protection without waiting for a TTL. Before deployment, verify that earlier dispatched Cloud operations have been reconciled; the new address index cannot reconstruct historical addresses. Source CI and live operational acceptance remain separate.

## ARI-05B/C — rebuild, plan upgrade and safe delete (2026-11-24; source review pending)

Extend the same operations submenu and durable journal; separate default-OFF maintenance permission prevents existing power authorization from enabling destructive operations. Select only verified available Ubuntu/Debian images, or an eligible larger plan in the same datacenter while stopped; bind fresh IRR prices to confirmation, no resource shrink or automatic power-on. Rebuild and delete require explicit provider protection=false, no local Node mapping, no direct Node/Host IP or managed hostname reference and no managed DNS A/AAAA pointing to the public IP(s). Unverifiable inventory, address, protection, rescue/locked status or external dependency blocks; external resources outside managed scope remain operator responsibility. Never change protection, DNS, Host or Node automatically. Delete only exact server, preserve snapshots and independent resources, no keep-backups conversion; warn about main disk/backup loss and remaining charges. Verify matching action and final server image/plan or provider not-found via GET. Rebuild does not prove SSH access; the provider issues a new one-time root password, which this bot deliberately discards rather than exposing in Telegram. Recover access through the trusted provider panel if needed; re-pin fingerprint and separately test SSH. The official Server schema uses status off and an empty IPv6 string when unassigned; both are handled. No hard reset, real provider writes, auto-deploy or actual ENV changes. Both migrations and green CI are mandatory before release; live tests separately approved.

## ARI-05 — Cloud server operations (2026-11-24; operator-approved)

One «⚙️ عملیات سرور» submenu in the existing private root Cloud detail. ARI-05A source: state-dependent poweron, graceful shutdown and reboot, fresh identity and one-use confirmation, per-server durable journal, independent default-OFF `ARIANET_CLOUD_OPERATIONS_ENABLED`, GET-only matching action and final server state, and no blind replay. Reuse existing resource locks and block provider-side pending actions; retain all previous Cloud detail actions. One additive journal migration is required before enablement; never drop populated history. A linked/live server may be interrupted only with explicit operator confirmation. No actual provider writes in development. Hard reset/poweroff are excluded.

Remaining independent ARI-05 scope: rebuild (select supported image, respect rebuild protection, main-disk loss, reverify SSH identity), change plan (stopped only, eligible upgrades, fresh IRR price and no shrinking), and delete (explicit irreversible confirmation, delete protection, prove no Node/Host/DNS dependencies, no automatic snapshot/resource deletion or protection removal). These are not implemented by ARI-05A. Use the same submenu and journal in subsequent reviewed PRs. See [official Cloud API](https://docs.ariaservice.net/en/cloud-api). Live operations require separate explicit confirmation and provider verification.

# Arianet Cloud integration — authoritative delivery status (2026-11-23)

## Historical implementation record

All ARI-03 delivery records below are historical. The CLEAN-01 retirement contract at the top is authoritative; no ARI-03 execution or recovery route remains.

**Reference:** latest `master` after [PR #559](https://github.com/DenaSon/skynet/pull/559), commit `56ca4576b24969f7f246ea68f3456e7b779ed48b`.

**Read this section first.** The per-phase sections below are historical design and acceptance contracts. Early language about a mandatory `ARIANET_CLOUD_WRITE_TOKEN`, absent implementations, or "ready for PR" is superseded by this snapshot and current `master` source. Future phases listed here are **not implemented** and cannot authorize provider writes.

**ARI-03D domain-matched Host compatibility patch (2026-11-23):**
An operator-observed Production report for GermanyOVH had two Frankfurt Hosts
with empty `Host.nodes` membership, both using exactly the Node management
hostname `fr.coreflare.ir`, with one valid matching Cloudflare DNS A record.
This is a supported domain-only case: do not require a Remnawave Host
membership mutation just to change the Cloud server IPv4. The read-only
impact audit now distinguishes explicitly assigned Hosts from empty-membership
Hosts on the exact Node hostname, with a dedicated count in Admin Rich UI.
Such Hosts remain subject to verified managed A records, peer-Node/Host
collision exclusion and existing 10-record bounds; direct IP, shared
memberships, mismatched DNS and unrelated hosts are still blocked or excluded
as before. The Cloudflare-only coordination verifies both exact hostname
and unchanged empty membership, never PATCHes Remnawave, and retains one
journaled DNS operation and GET recovery. Code and fake-HTTP tests are not
live Cloudflare updates or proof of restored client connectivity.

## Delivery matrix — what is actually merged

| Phase | PR | Implemented | Verification boundary |
| --- | --- | --- | --- |
| ARI-01A | [#548](https://github.com/DenaSon/skynet/pull/548) | Bounded, fixed-origin Cloud GET client for plans, servers, networking, costs and actions | Live Runflare GET responses observed; no real writes |
| ARI-01B | [#549](https://github.com/DenaSon/skynet/pull/549) | Restricted, default-off single-server create / IPv4-change POST transport | Fake-HTTP tests only, not a purchase UI |
| ARI-02A | [#550](https://github.com/DenaSon/skynet/pull/550) | Private Super Admin Rich RTL Cloud inventory, detail, plans, costs and history | Operator tested real Telegram UI |
| ARI-02A fixes | [#552](https://github.com/DenaSon/skynet/pull/552), [#553](https://github.com/DenaSon/skynet/pull/553) | Live `vcpu`/`ram_mb` and IRR-rate fields, action-history response without pagination meta | API data shape inspected; regression CI |
| ARI-02B | [#551](https://github.com/DenaSon/skynet/pull/551) | Durable one-to-one Cloud server ID ↔ Remnawave Node UUID mapping/relink/unlink | Linked Node observed via private UI; no external mutation |
| ARI-03A | [#554](https://github.com/DenaSon/skynet/pull/554) | Read-only IPv4-change eligibility, exact fee, Node and management A-record preview | Real Telegram preview screenshot accepted |
| ARI-03B | [#555](https://github.com/DenaSon/skynet/pull/555) | Non-production one-shot IPv4 action, durable intent, single POST, GET reconciliation | CI fake HTTP only; **no live IP change** |
| ARI-01C | [#556](https://github.com/DenaSon/skynet/pull/556) | One Arianet Bearer token for reads and gated writes; hard Production POST ban | Code/tests verified, no live POST |
| ARI-03C1 | [#557](https://github.com/DenaSon/skynet/pull/557) | Read-only Host/Node/Cloudflare dependency audit | Real Telegram audit screenshots accepted |
| ARI-03C2 | [#558](https://github.com/DenaSon/skynet/pull/558) | Non-production staged DNS → direct-IP Host → direct-IP Node changes with durable checkpoints, GET-only recovery and client-test acceptance | Production **status screen only** tested; no live cross-provider Write |
| ARI-03C Host ownership | [#559](https://github.com/DenaSon/skynet/pull/559) | Fix shared-Profile/Inbound false ownership and distinguish other/unassigned/shared Hosts | CI 2,155 tests / 15,837 assertions, PHPStan, Pint, MySQL; **real post-deploy audit retest pending** |
| ARI-04A | [#563](https://github.com/DenaSon/skynet/pull/563), [#564](https://github.com/DenaSon/skynet/pull/564) | Fresh quote and existing public SSH-key selection | Operator observed real quote |
| ARI-04B | [#567](https://github.com/DenaSon/skynet/pull/567) | Single paid create, durable one-use confirmation, purchase-only default-OFF flag | Merged with green CI; no live purchase |
| ARI-04C | Current source PR | Verified VPS readiness and supervised handoff to existing NW-05 | Source review/CI; live acceptance pending |

All listed PRs #548–#559 are merged on `master`. Source test success, Production deployment, live UI observation, provider write acceptance and actual client-connectivity verification are **five different evidence levels**. Do not call ARI-03 end-to-end accepted based on CI or the current read-only screens.

## Historical application/configuration contract (November 2026; superseded by CLEAN-01 and later delivery)

- Provider API: `https://api.ariaservice.net/cloud/v1` (Cloud, **not** the separate VPS `/api/v1`).
- One existing token, `ARIANET_CLOUD_READ_TOKEN`, is used for both Cloud GET and the guarded POST transport. Its scopes may include `cloud:servers:read` / `cloud:servers:write`, but token possession is **not** application authorization. `ARIANET_CLOUD_WRITE_TOKEN` is **obsolete** and no longer consumed.
- Historical config defaults: `ARIANET_CLOUD_TIMEOUT=10`, `ARIANET_CLOUD_WRITES_ENABLED=false`, `CLOUDFLARE_DNS_WRITES_ENABLED=false`. `REMNAWAVE_WRITES_ENABLED` is a pre-existing independent flag (example default `true`); do not change it globally simply to disable Arianet. The actual Runflare ENV must be verified separately.
- `ArianetCloudWriteClient` always rejects a Cloud POST in `production` **even if its flag is enabled**; the Admin Bot must not expose a Production Cloud POST control. This does not block continuation of an already verified v3 operation: its exact Cloud action ID and new IPv4 are already journaled, and the queue may perform the selected Node/DNS writes in Production when `REMNAWAVE_WRITES_ENABLED` and `CLOUDFLARE_DNS_WRITES_ENABLED` are enabled. The Arianet write gate is not rechecked and no second Cloud POST is sent.
- Private trusted Super Admin only; not the Sales Bot, Deniz or a filtering-triggered automation. No token or raw provider response in bot messages/logs. One-use confirmations and actor-bound authorization remain required.
- Existing tables: `arianet_cloud_node_links` (local one-to-one mapping), `arianet_cloud_ipv4_changes` (durable one-active-operation journal, plus `coordination_state` JSON checkpoint). Never drop populated journals or blindly retry uncertain writes.
- Reuse existing NW-01/NW-02/NW-03 supervised installation/Host assignment and NW-05 identity-preserving Node replacement. No parallel installer or billing system.

## Operator-verified live read-only observations

- Real Cloud server `ubuntu-2404-ovh-6eym` was shown running on IPv4 `62.144.51.204`, locally mapped to Remnawave Node `GermanyOVH` with management hostname `fr.coreflare.ir`.
- The management A record resolved to the same IPv4 and was DNS Only. The then-current provider preview reported zero free changes and a next fee of **2,500,000 IRR = 250,000 toman**; this is a dated observation, not a standing quote or cost authorization.
- The original impact report displayed seven apparent related Host entries and three A records, including UAE/NL addresses and a direct-IP Host on a different IPv4. It correctly reported **نیازمند رسیدگی**. Such entries must not be modified on behalf of the Arianet Node.
- PR #559 now requires explicit `Host.nodes` membership for **confirmed** ownership. Shared membership blocks execution. Empty membership on the exact old IP or selected Node hostname remains **ambiguous**. Unassigned Hosts on another endpoint are excluded from the target list, even with a shared Profile/Inbound, but **shared configuration and unresolved ownership remain a blocking audit issue**. A Host explicitly belonging only to other Node UUIDs is excluded; address collisions still block. **Revised Production counts have not yet been visually retested after the patch**.
- The operator confirmed ARI-03C2 Production status UI: "no coordination plan" is expected without a completed IP-change action; execute buttons correctly remain absent. This does **not** constitute a real write or client connection test.
- **No real Cloud create, IPv4-change POST, Remnawave/Cloudflare coordination PATCH, or successful replacement of a live Node has been recorded in this Arianet sequence.**

## Safe Production smoke after PR #559 deployment

1. Verify deployed commit and applicable migration status; in private Admin Bot open: **کنترل پنل → سرورها → سرورهای ابری → انتخاب سرور → پیش‌نمایش تعویض IPv4 → بررسی دامنه‌ها و اتصال‌ها**.
2. Confirm the report now separates "انتساب قطعی به نود", shared/ambiguous, other-Node and unassigned-other Host counts. UAE/NL/other-IP Hosts must not appear as **proven Cloud Node targets** solely because they share a Config Profile/Inbound.
3. Any unassigned Host with shared settings remains a **manual review blocker**. Review actual Host UUID/membership in Remnawave instead of forcing readiness.
4. Open **هماهنگی اتصال‌ها**: without a new completed IP change, see "no plan"; no Production write/confirmation button should exist. Confirm list/detail/history/fee/DNS read screens are unaffected.
5. Record redacted real Telegram/Provider GET evidence. Do not change any Production write ENV or DNS/Host/IP while doing the read-only smoke.

---

# ARI-01A — Arianet Cloud read-only client

**Status:** Source implementation prepared for PR review. No Production or live API acceptance is claimed.

## Goal

Shorten the future recovery path for filtered DenaGate Nodes, beginning with a
small independently testable Cloud API transport. This phase builds **only**
read-only capability; it does not execute recovery, swap IPs, buy servers,
change Cloudflare DNS, attach Cloud server IDs to Remnawave Nodes or alter the Bot.

Provider reference: https://docs.ariaservice.net/cloud-api
Cloud API origin: `https://api.ariaservice.net/cloud/v1`
Current published datacenter is OVH. Do not hard-code OVH as the only possible
datacenter: the API can add others. VPS `/api/v1` is a separate product and
**must not** be mixed with Cloud inventory.

## ARI-01A contract

- `ArianetCloudReadClient` lives in the existing Provisioning module, has a
  **fixed HTTPS origin**, accepts no arbitrary path/host/method and only sends GET.
- It reads datacenters, datacenter-scoped plans, account pricing, limits, bounded
  server pages, server details/networking/costs/IP-change history and account/
  per-server actions. Existing response envelopes are preserved for future
  Application projections. These raw envelopes must not be sent to Telegram.
- A separate `ARIANET_CLOUD_READ_TOKEN` must have only
  `cloud:servers:read`, ideally restricted to Runflare outbound IPs in the
  Arianet token allowlist. Secrets stay in deployment ENV. No token is required
  on hosts where the integration is unused.
- Requests have bounded timeouts and pages, no redirects or automatic retries;
  malformed/oversized responses and HTTP 401/403/429/503 fail closed. No provider
  response body or bearer credential is added to exception text or logs.
- No database changes, new packages, routes, jobs, schedulers, settings, public
  API, Telegram actions or provider writes. This PR is deploy-safe while unconfigured.

## Acceptance and live verification

1. Pest fake-HTTP tests must cover exact GET paths, token, envelope preservation,
   invalid parameters, missing configuration, status errors, redirects, response
   bounds, connection failure and no retries or write requests.
2. PHP 8.4 Fast CI, PHPStan, Pint and applicable MySQL smoke must pass on the
   PR head. Fake HTTP validates transport behavior, not live API compatibility.
3. **Pending real read-only acceptance:** operator provisions an independent
   read-only token via protected deployment secret (never chat, PR, logs or
   screenshots); allowlist outbound IP as appropriate. After deployment, an
   operator-approved bounded GET test should verify catalog, inventory,
   networking, IP-change eligibility/cost and monthly-rate currency against the
   Aria dashboard for a real Cloud server. Collect only redacted outcomes.
4. No merge or Production activation is inferred from source tests. Master merge
   requires explicit operator approval and the normal deployment/review gates.

## Follow-up phases (not implemented or authorized here)

- **ARI-01B:** separately guarded Cloud write operations and uncertainty
  reconciliation contracts, offline-tested without any live purchase/IP change.
- **ARI-02:** private Super Admin read-only presentation and server identity
  mapping to RW (provider server IDs remain stable when IPs change).
- **ARI-03:** operator-confirmed IP replacement with explicit cost preview,
  Cloudflare coordination and a real client-connectivity acceptance gate.
- **ARI-04:** operator-confirmed purchase, Cloud creation and handoff to existing
  NW-01/02 and NW-05 supervised installation/replacement workflows.
- Automatic filtering-triggered provider operations remain out of scope until
  a separate approved Filtering Center improvement.


## ARI-01B — Narrow Cloud write transports (2026-11-23; source PR)

**Scope:** Offline-tested client methods only for:
1. Single Cloud server creation (POST `/servers`, 201). Requires an existing
   **public SSH key ID**, fixed `count=1`, hostname/datacenter/plan/system-image
   validation. No cloud-init, arbitrary JSON, password delivery, multi-create,
   snapshot/restore, delete or other server actions.
2. IPv4 replacement (POST `/servers/{id}/actions/change_ipv4`, 202); optional
   `confirm_paid: true` is sent **only when the future authorizing Application
   Action has independently confirmed the latest fee**.
3. Result projection limited to `server_id` and `action_id`; raw provider
   responses, especially the one-time `root_password`, are never returned,
   persisted or logged.

**Transport safety:** fixed HTTPS base URL, exact operation paths, independent
`ARIANET_CLOUD_WRITE_TOKEN`, `ARIANET_CLOUD_WRITES_ENABLED=false` by default,
refuse missing/shared read/write token, bounded timeout/body and redirect denial.
Known 4xx rejections fail closed; connection failures, 429, 5xx, redirects, wrong
successful status and malformed receipts raise `ArianetCloudWriteUncertain`.
No automatic retries, no external write in PR tests.

**Critical follow-up before enabling writes:** This phase is deliberately NOT
an authorization/workflow layer. No UI, route, command or scheduler invokes the
write client. The later Application Action must enforce **trusted Super Admin
private-chat authorization at execution time, fresh read-only snapshot and fee
(in IRR), exact old IPv4 check, explicit one-use confirmation, per-server/provider
operation locks, durable create intent/idempotency and GET-only reconciliation**
against inventory/actions. A successful HTTP 201/202 means *accepted*, never
*completed*. Do not automatically reissue create or IP-change on ambiguous
outcomes. It must also coordinate Cloudflare/Remnawave changes and real client
testing under separately approved ARI-03/04 phases.

**Ops:** Do not configure the production write token or enable the new flag in
ARI-01B. Existing ARI-01A reads, credentials and live behavior are unchanged.
No new migration, dependency, Bot feature, cron, data model, Cloud purchase or
IP change is part of this PR. Real Cloud write acceptance requires separate
operator approval with a disposable staging server; fake HTTP is not live proof.

**Source of API contract:** OpenAPI 3.1 at
https://api.ariaservice.net/cloud/v1/openapi.json (createServer / serverAction).


## ARI-02A — Private Cloud read screens (2026-11-23)

**Approved scope:** A single «☁️ سرورهای ابری» entry from the existing
Admin Bot «وضعیت سرورها» screen. Trusted private Super Admins can browse
a bounded/paginated Arianet Cloud inventory, inspect server name/state,
IPv4/IPv6 and provider-reported IP change allowance/free quota/current fee,
copy IPv4, inspect per-server hourly/monthly estimated costs and action
history, and browse available datacenters/plans. Rich RTL first, existing
native HTML fallback, refresh and contextual back navigation on every page.

**Architecture:** Use the existing ARI-01A GET-only client behind a new
authorized Provisioning Application read projection. Every callback and
Application call checks the existing linked, active trusted-root authorization.
Untrusted Cloud strings are bounded/sanitized, then escaped before Rich/native
markup; no raw provider envelope, exception body or credentials reach Telegram.
Bound list sizes (8 servers/page, 5 actions/page, 5 plans/page); no N+1 costs
for an account with multiple servers. When exactly one server exists, a
second GET may supply its complete monthly-rate estimate. Missing cost or
ambiguous money/currency is shown as unavailable, never as zero.

**Non-goals:** No new database table/identity mapping (ARI-02B is separate),
Cloud write token, Cloud purchase, IP replacement, confirmed fee/payment,
Remnawave or Cloudflare mutation, filtering automation, scheduler, queue,
settings or package. Existing server/Node/Host/DNS actions and navigation
must remain unchanged. This PR does not enable ARI-01B write transport.

**Acceptance:** Fake-HTTP and fake-Telegram tests cover trusted/private
root, denied delegated and revoked users, GET-only reads, response bounds,
provider errors/partial failures, real IP copy button, Persian currency
display, Rich escaping/fallback semantics and navigation. PHP 8.4 full Pest
CI, PHPStan, Pint, MySQL smoke where required. Real Telegram iOS/desktop
rendering and live Cloud GET smoke are operator checks after deployment;
source tests do not prove either.

**Follow-up:** ARI-02B separate Super Admin-confirmed Cloud-server-ID to
Remnawave-node mapping; ARI-03 root-confirmed, price/IP-verified change and
coordinated DNS/connection check; ARI-04 safe purchase and existing NW-01/02/05
handoff. Never treat filtering alarms as automatic authority to write.


## ARI-02B — Confirmed Cloud Server ID ↔ Remnawave Node UUID mapping (2026-11-23)

**Approved scope:** a manual, root-only local mapping from the ARI-02A Cloud
server details. Show existing mapping and verified Node name when available;
select another existing Remnawave Node, see a Rich RTL preview with Cloud
IPv4, Node address and a distinct exact-IP/domain/different-IP warning,
then confirm once to save/reassign or explicitly detach. Never infer mapping
from a matching hostname. For Node management hostnames the IP is *not*
automatically verified; the operator must separately inspect its DNS target
before accepting a mismatch or domain-only address.

**Data:** One additive table `arianet_cloud_node_links` with
`cloud_server_id` unsigned bigint PK and unique lowercase `node_uuid`.
Store only that identity pair, created_by/updated_by and timestamps. Neither
IP nor DNS hostname is used as the identity key. Unique constraints prevent
two Cloud servers linking one Node or one Cloud server linking two Nodes.
There is no external-provider FK: Cloud and RW identities are remote data.
Rollback refuses to drop a table containing confirmed mappings.

**Execution boundary:** Trusted, active Super Admin with a configured
allowed private Telegram identity is checked in UI and independent
Provisioning Application Action. Choose only from bounded live RW GET
inventory (max 500 Nodes), excluding already assigned Nodes; up to eight
candidates per page, exact IPv4 matches first. A one-use actor-scoped
ten-minute preview is stored in the existing cache. On confirmation, consume
the token before mutation, reauthorize, re-read Cloud/Node and reject changed
Cloud IPv4 or Node address; serialize writes with a cache lock, transaction,
current-mapping compare and database uniqueness. After any failure, the
operator reopens the preview. Unlink validates the current saved relation
without requiring live provider uptime. Expired/replayed/stale/forged and
revoked/group requests must not write any local state.

**Non-goals:** No Cloud IPv4 change/purchase, no provider writes, no Remnawave
Node update, no Cloudflare DNS update, no automatic DNS resolution or filtering
remediation, no installer changes or background tasks, and no new dependency
or ENV flag. The ARI-01B write transport remains default OFF. The mapping
records an operator-asserted relationship, **not** proof of IP reachability,
connection quality or Cloudflare configuration.

**Acceptance:** Fake Cloud/RW GET + fake Telegram and RefreshDatabase tests
must validate exact mapping/replacement/unlink, one-use confirmation,
role revocation, candidate ordering, IP/domain/mismatch warnings,
same-Node cross-server rejection, stale reads, no provider POST, native RTL
Rich and fallback, and the strict Admin-only route inventory. Run PHP 8.4
suite, PHPStan, Pint and disposable MySQL migration/rollback before approved
merge. Live Runflare migration, API reads and Telegram iPhone/desktop
presentation remain separate post-deploy checks; no live mapping is
created automatically by this PR.


## ARI-01C — one Arianet API token, strict write gates (2026-11-23)

The operator has one Arianet Cloud Bearer API token. Arianet documentation
allows issuing one token with both `cloud:servers:read` and
`cloud:servers:write` scopes. A separate `ARIANET_CLOUD_WRITE_TOKEN` is
**not** required or consumed. All GET requests and gated write transport now
read `ARIANET_CLOUD_READ_TOKEN`, the existing deployed setting. No token
value or permission is modified by the source change.

**Security:** `ARIANET_CLOUD_WRITES_ENABLED=false` stays the independent
default-OFF kill switch. The write transport now also rejects all POSTs in
`production` even if the flag is misconfigured. ARI-03B continues to require
trusted private root, one-use confirmation, fresh fee/Node/DNS snapshot and
non-production operation. Enabling write scopes on the existing token does not
enable any server mutation. Do not alter live Production credentials or flags
in this PR. A staging-only disposable server and separately authorized real
test are still needed. Every existing GET remains available with the same token.
## ARI-04 — Cloud VPS purchase and existing Node replacement (live acceptance pending)

**User goal recorded on 2026-11-23:** exercise an actual Arianet Cloud Write by purchasing **one** Cloud VPS **inside the private Admin Bot**, then using it to replace one existing Remnawave Node while retaining the Node's identity and client configurations. This expresses the future product goal, **not approval to charge the Arianet account, enable Production writes, modify real DNS/Remnawave data or retire a server now**.

**Decision still open:** which exact Node will be replaced (NL vs UAE or another approved Node), exact Cloud datacenter/plan, image, hostname, SSH public key ID, expected charge, billing limit, maintenance window, user-network test and rollback destination. No Node has been selected for real replacement in the current request. Do not default to the existing `GermanyOVH` or modify its current live Cloud server.

### ARI-04A — private read-only purchase preflight and quote

**Scope:** extend the existing `☁️ سرورهای ابری` Admin Bot screen with a selectable single-server quote workflow. Reuse `ReadAdminArianetCloud` and existing plan/datacenter browse rather than building a duplicate catalog. Validate fresh datacenter availability, active plan ID, CPU/RAM/disk, plan availability, hourly/monthly amounts and `currency === IRR`. Show `unknown` if any required price is missing; never use 0 as a fallback.

**Creation prerequisites:** the existing write client accepts a restricted tuple of validated (`name`, `datacenter`, `plan_id`, `image`, one existing `ssh_key_id`) with `count=1`. The current read client does **not** expose SSH-key or OS-image discovery, so first verify the actual provider API contract and supply a *validated existing public SSH key ID* and an officially supported image. Do not invent image slugs or key IDs, transmit private SSH keys, present a fabricated cash balance, or infer that a purchase can be made from the existing read-only plan page. Display the intended replacement Node only as an optional read-only target; no link or Node mutation.

**Acceptance:** trusted private root, Rich RTL + authorized fallback, live provider GET validation, missing data and stale quote blocking, pricing/IRR tests, exact single-server preview, no POST; independent PR/CI and real bot visual check.

**ARI-04A implementation checkpoint (2026-11-23; review [PR #563](https://github.com/DenaSon/skynet/pull/563)):**
A private root-only purchase-quote wizard is scoped to `سرورهای ابری → پیش‌نمایش خرید VPS`.
The workflow selects an orderable datacenter, an active/available plan, a nondeprecated Ubuntu/Debian
system image available in that datacenter and fitting the plan disk, then accepts a safe server name
and an existing numeric public SSH-key ID. It validates the Cloud `GET /datacenters`,
`GET /plans?datacenter=...`, `GET /images?type=system&datacenter=...` and
the **existing** account SSH public key via `GET /api/v1/ssh-keys/{id}`.
The latter read requires the token's `ssh-keys:read` scope; if unavailable, quote validation fails
closed and the operator sees a short message, never a fabricated key. Only id/name are displayed,
not the key material. The quote uses strict `IRR` hourly/monthly plan prices and its minimum
up-front hours. It explicitly labels these as **base plan estimates**, not a validated
all-in invoice, account balance or authorized charge. The draft is private, TTL-bounded in
the existing cache; no new DB schema, secret store, queue, write action or buying button is created.

**ARI-04A SSH-key picker UX patch (2026-11-23):** replace the manual numeric SSH-key ID
entry after the server name with an eight-item paginated button list read from the
same account's `GET /api/v1/ssh-keys?page=N&limit=8`, guarded by the existing
`ssh-keys:read` permission. Display only escaped key names and numeric IDs, never
public-key bytes or private keys. Each button is revalidated against a fresh
account-key list for that page, and the existing quote still revalidates the
selected key through `GET /ssh-keys/{id}`. Empty catalog, inaccessible scope,
stale/forged callbacks and expired draft fail closed with refresh/return controls.
No SSH key creation, extra secrets, Cloud purchase/POST, Node change or new
schema/dependency is introduced. Fake HTTP and Admin Telegram tests are separate
from a live provider-key-list acceptance.

**NW-SSH-KEY-01 preparatory phase (2026-11-24):** The operator reports
registering a dedicated Arianet Ed25519 public key and a protected Runflare
`NODE_SSH_PRIVATE_KEY_B64` Secret. The proposed implementation reuses the
existing `postStart` SSH runtime with an optional, fingerprint-pinned
(`SHA256:y/drdp9P+7FscuHjq1ckcCjUjZhnuS+Chl9HJfYehZQ`) decode
for two permission-isolated runtime paths: PHP-FPM `www-data` at
`/run/secrets/denagate-node-ssh` and queue `www` at
`/run/denagate-node-worker/identity`, both root-owned 0640. Separate
paths are necessary because these existing processes are not assumed to
share a supplementary group. Missing/malformed/unexpected keys fail closed
without breaking password SSH or the application. No SSH-key login behavior
or new Cloud/Remnawave/DNS write is introduced in this first phase; the
actual secret injection, process access and fingerprint still require a
separate Production check after deploy. SSH-key authentication of the
existing preflight/installer is NW-SSH-KEY-02 and needs its own PR/CI/live
acceptance; stage 1 does not license real VPS purchase.

**NW-SSH-KEY-02 dual-auth source scope (2026-11-24):** Existing NW-01/NW-02
preflight and installer now accept an explicit `password|key` auth mode,
with missing mode still treated as legacy Password for enqueued jobs. For key
mode the Admin wizard selects a non-exportable dedicated server-managed
Ed25519 identity after `root`; OpenSSH is restricted to exactly that identity
and the existing pinned host fingerprint. UI revisits auth choice on Back,
preserves password message deletion, retains RBAC and the separate install
confirmation. The queue never receives private key bytes, only the mode.
No Cloud purchases, new VPS, RW Node replacement or DNS writes are initiated
by source changes. Green CI is **not** a live provider login or live purchase
approval; test the actual provider-created VPS only after a separately approved
transaction, then independently authorize cutover.

**Historical integration gap (resolved in source by NW-SSH-KEY-02, pending live acceptance):** NW-01/NW-02's previous installer supported SSH **password authentication**,
whereas this Cloud create transport takes exactly one **existing public SSH key**. The original ARI-04A work did not include password-based Cloud purchases or the later NW-SSH-KEY-02 key installer. Before ARI-04B
live purchases and ARI-04C handoff, choose and separately approve the simplest safe way to
bridge this mismatch; do not buy a server and assume the old installer will work.
No real purchase or Node/DNS mutation is authorized by ARI-04A.

**ARI-04B source implementation (2026-11-24; subject to PR CI/live acceptance):**
one dedicated `ARIANET_CLOUD_PURCHASE_ENABLED=false` Production create gate
is added to the existing restricted `POST /servers` transport. The previous
generic Cloud write flag alone never permits a Production purchase; the purchase
switch does not turn on unrelated IPv4 writes. Private root-only Admin callbacks
prepare a single durable account-wide intent in `arianet_cloud_purchases`,
freeze exact server identity and IRR plan-only quote, and show a separate Rich
RTL financial confirmation. Confirm atomically consumes the token/reserves the
operation in DB before **at most one** Cloud POST. Invalid/mismatched responses,
transport failures and ambiguous errors must not be replayed. Persist only
matched server/action IDs. GET-only reconciliation accepts verified matching
create action and server identity; unknown outcomes remain blocked for manual
review. No actual VPS purchase, Runflare flag update, Remnawave or DNS operation
is executed by this source PR. Hourly/24-hour wallet requirement, possible
additional primary IPv4 and tax costs, and powered-off billing are explicitly
disclosed. The operator must issue a separate final real purchase approval.

### ARI-04B — durable, one-use, explicitly paid single-Cloud-create action

**Scope:** a separate PR and deployment safety review. Reserve a durable purchase intent with an immutable (server name, exact plan/datacenter/image/key, cost snapshot, actor, expiration), strict one-active-intent limit, and one-use actor-bound paid-confirmation under a lock **before** any HTTP POST. Revalidate fresh plan availability and IRR quote at confirmation. Require explicit confirmation of real financial exposure; refuse changed price or unavailable resources. The UI must be clear about ongoing billing, not just creation success.

**Production gate change is required:** current `ArianetCloudWriteClient` rejects **every** POST in Production, including `createServer`; setting `ARIANET_CLOUD_WRITES_ENABLED=true` is insufficient. For this phase, implement a separate default-OFF *purchase-only* authorization path with independent kill switch and exact create method authorization, reviewed before rollout. Keep `changeIpv4` and every unrelated Cloud POST blocked in Production. Reuse the single Bearer token; do not reintroduce `ARIANET_CLOUD_WRITE_TOKEN`. New purchase-only ENV names are **proposals, not existing configuration**; do not add/enable them before their scoped implementation is reviewed.

**One POST only:** use the existing restricted `createServer` transport (`POST /servers`, expected 201 and matching server/action receipts, one public SSH key, `count=1`). An HTTP success means *accepted for creation*, not ready/paid reconciliation. Discard any one-time root password; never show, store or log it. Persist trusted server/action identifiers and separate accepted, uncertain, needs_review and completed states. Timeout/429/5xx/malformed result remains **uncertain and non-retryable**; only operator-triggered, bounded GET inventory/actions may reconcile the same request. In uncertain cases, do not create another VPS to "fix" the first one. Do not add an unreviewed billing-wallet journal or second financial ledger for provider purchase.

**Acceptance:** fake HTTP (one POST, one price-confirmed actor, replay/timeout/ambiguous and wrong receipt, Production purchase-only gate, IPv4 still prohibited, lock/database uniqueness), migration/rollback, PHP 8.4/8.5 as CI requires, PHPStan, Pint, Admin Bot Rich/fallback and denied Sales/group access. A green PR **is not permission for a live purchase**: obtain a **separate explicit final user approval** with current plan, hourly/monthly estimate, possible ongoing charges and account resource availability.

### ARI-04C — creation readiness and supervised replacement handoff

**Scope:** after one authorized live create, poll only the matching action/server with bounded GET and independently verify a new public IPv4 and eligible server state. Do not infer readiness from POST 201. For the same newly created VPS, reuse existing supervised `NW-01/NW-02/NW-03` SSH install and `NW-05` replacement UX/actions; avoid parallel SSH installers, Host APIs, DNS update logic or direct DB mutation of the Remnawave identity mapping.

**Pre-replacement gates:** select and confirm the exact existing Node UUID/name and **entire** live Host/Inbound/Config Profile inventory. Run ownership audit again; only Node UUID membership with verified endpoints is a write target. Resolve any shared/unassigned Host ambiguity and DNS mismatch with the normal operator-reviewed Remnawave flow, not a bypass. Ensure new IP is not assigned to any peer Node, including disabled/disconnected ones. Preview affected domain A records, their Proxy state, DNS-only management endpoint, direct-IP Hosts, routing, fallback/rollback plan, risk of client interruption and accepted maintenance window.

**Execution and acceptance:** require a *separate* one-use operator confirmation for replacing the selected live Node. Wait for new VPS installer connectivity; use NW-05's reviewed DNS/Host/Node update flow, stable Node UUID and identity-preserving checks. Persist one-shot uncertain checkpoints before each remote PATCH; reconcile by GET, never automatically replay partial operations. Keep the old VPS online and intact. Test at least one real client through the affected Node from an actual user network (including relevant Iranian operator where practical), check connectivity/traffic, then accept. Never call a green RW node flag alone a successful client test. Retirement/cleanup of the old VPS is a future explicit operational decision, **not** this automatic flow.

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

### Required real Write test / operator go-no-go

1. First verify the PR #559 **read-only** audit in live Admin Bot and resolve target ownership evidence, without changing anything automatically.
2. Select **one** replacement Node and confirm which existing production customer connections are affected. Do **not** select by matching Profile alone.
3. On a deliberately scoped single-VM test, display a fresh official datacenter/plan/OS/key quote with monetary exposure. Secure user approval for the *exact live purchase*, not a blanket permission for all future creates.
4. Enable only the reviewed purchase-specific gate for this operation; observe exactly one POST and action ID, verify through GET and disable the gate after the batch. If ambiguous, stop and reconcile before any new purchase.
5. Install and verify new VPS independently, with old production Node preserved. Require a new approval before any production Node/Host/DNS replacement, then record genuine user-client connectivity.
6. Report outcomes separately: code/CI, deployed bot, real provider purchase, verified VPS provisioning, Node cutover, client acceptance, rollback/old-VPS retention and any ongoing cost. Record no secrets/PII in the evidence.

**Do not begin** real purchase, IP replacement, direct Cloud Write, DNS/Host mutation, auto-filtering remediation, multi-VPS creation or decommission under this *documentation-only* update. ARI-04A → ARI-04B → ARI-04C are **proposed, independently reviewed implementation phases**, not merged features. A Production write-path design approval and a separate per-transaction operator approval are mandatory.

## FIP-01 — Floating IP read-only inventory (operator-approved, 2026-12-03)

Reuse `ArianetCloudReadClient`, `ReadAdminArianetCloud`, and the existing private root Cloud UI. `GET /floating-ips?page=N&per_page=8` and `GET /floating-ips/{id}` use the current fixed origin and Bearer read scope. List projection shows actual address, datacenter, nullable server ID and explicit provider assignment; no N+1 server lookup. Multiple records may point at the same server. Detail provides a link to the existing server detail, PTR, creation timestamp, delete protection and account rates. Price/quota catalog uses existing GET `/pricing`, `/limits`, `/datacenters`: active IRR `floating_ipv4`/`floating_ipv6` per-hour SKU, provider hourly/monthly amounts, `floating_ips` account quota per datacenter, feature availability when explicitly present. Unknown or invalid evidence is not interpreted as zero, free assignment or a per-server maximum. The OpenAPI `ServerNetworking.floating_ips` is an array, but no per-server maximum is documented; actual maximum and account data require live read acceptance and a later separately authorized assignment test. Read inventory includes existing IPv6 to avoid hiding billed resources; planned mutations remain IPv4-only initially. Rich/native screens preserve all existing actions and root-only Admin isolation. No writes, purchase, assignment, network configuration, bank capture, lock, cache, migration, scheduler, dependency or new ENV. No live purchase or account verification is implied by fake HTTP or CI.

Next approved roadmap subject to individual phase review: FIP-02 scoped purchase/assign/move/unassign/delete with existing operation safeguards; FIP-03 persistent OS address configuration and connectivity without touching primary IP; FIP-04 selected Remnawave Host and Cloudflare record changes, verified Node-only IP-bank capture for multiple addresses, and per-IP health. See [official Cloud API](https://docs.ariaservice.net/en/cloud-api) and [official OpenAPI copy](https://docs.ariaservice.net/en/cloud-openapi.json).

## FIP-02 — Floating IPv4 operations (operator-approved, 2026-12-04)

Official contract: `POST /floating-ips` (201 resource + action ID), `POST /floating-ips/{id}/actions/assign` with `server_id` (also direct transfer), `unassign` without body, `DELETE /floating-ips/{id}` (202 action ID), `GET /actions/{id}` and exact resource reads. IPv4 only in this phase; IPv6 remains read-only. Purchase one unattached address, generated nonsecret name, fresh account price/quota/support preview; provider capacity remains authoritative. Select only public-IPv4 servers in the same datacenter; never impose an unverified single-floating-IP limit. Delete requires unassigned and explicit unprotected state; never disable protection automatically. Transfer/unassign warn of disruption. Existing read/write clients and trusted-root Application authorization reused. A small additive independent operation journal is necessary because floating resources can exist without server IDs; unique nullable resource/DC intent key and atomic prepared-to-reserved transition prevent replay. No new cache lock, queue, dependency or provider client. One explicit user confirmation, recheck price/target/assignment, never retry uncertain writes. Accepted != completed; verify action identity and exact resource/assignment, or authoritative not_found after deletion. Uncertain outcomes remain blocked until explicit panel review after ten minutes with no running floating action; closing is not success. New dedicated default-OFF `ARIANET_CLOUD_FLOATING_OPERATIONS_ENABLED` does not activate server writes; recovery/history remains available if disabled. Rich-first private Admin UI and same HTML fallback. Existing bank warning is advisory only; no bank assignment, Linux, Remnawave, Cloudflare or primary-IP change until later approved phases. No live purchase, transfer or deletion performed during development. Provider multi-IP-per-server capacity remains unverified.

## FIP-03 — persistent guest IPv4 configuration (operator-approved, 2026-12-04)

Official [Cloud resources](https://docs.ariaservice.net/en/panel/cloud-resources#floating-ip) requires guest configuration and provides the OS-specific command only inside the assigned resource's panel. The public contract does not establish OVH's exact guest routing. This implementation deliberately supports only the additive IPv4 /32 on the existing primary interface, with no gateway/routing change, on Ubuntu/Debian systemd hosts using the existing dedicated root SSH key on port 22. Keep `ARIANET_CLOUD_FLOATING_GUEST_ENABLED=false` until the operator verifies that the panel instructions for the actual server match that topology and tests a nonproduction VPS. The one confirmation shows pinned SSH fingerprint, primary and floating IP; compare fingerprint with console and /32 method with panel before consent. No password collection or arbitrary remote command. Existing Floating IP journal and active resource key serialize guest and provider mutations; reuse existing server lease (no new lock namespace), revalidate exact assignment and primary endpoint, no schema, queue or dependency. Fixed script detects the exact primary interface, requires default route on it, refuses foreign addresses/files, uses a dedicated per-IP systemd oneshot with `ip address add .../32 noprefixroute`, checks primary and default route unchanged, enables boot persistence without network restart. Removal only for exact DenaGate-owned unit; do not modify native network config, other IPs, firewall, DNS, Remnawave, or IP bank. Remove guest config before provider transfer/unassign; no automatic cleanup of former server in this phase. Unknown outcomes are never replayed; inspect via pinned key and existing journal status, then explicit console/panel review if necessary. SSH key match on floating address from app network is separate from OS persistence and not VPN service/region or reboot acceptance. Recheck status after controlled reboot; no automatic reboot. No live host mutations performed during development.

## Historical temporary Runflare configuration fallback (2026-12-04; superseded by CLEAN-04)

While Runflare environment-variable editing was unavailable, the application defaults for `ARIANET_CLOUD_FLOATING_OPERATIONS_ENABLED` and `ARIANET_CLOUD_FLOATING_GUEST_ENABLED` are temporarily `true` when the variables are absent. Explicit `false` still disables the respective feature; the example environment retains explicit `false` for safe new installations. No authorization, credential, confirmation, operation journal, target or SSH identity safeguards are removed. The operator supplied the assigned OVH resource's Ubuntu Netplan guide confirming an additional /32 on the primary interface without gateway changes and a matching primary-interface/route observation. Real guest configuration, connectivity and reboot acceptance remain pending; use a test VPS and explicit confirmation only. Restore controlled environment settings once editing is available. No provider or SSH write performed by this configuration patch.

## FIP-04A — same-VPS ready-address activation (operator-approved, 2026-12-04)

Operator observed two simultaneous assigned Floating IPv4 addresses on Germany2277: both additional /32s on the same primary interface, original DHCP /24 and gateway unchanged, two active/enabled per-IP systemd units, both external TCP/22 probes succeeded and each of the three source-bound HTTPS requests returned its own public IPv4. Reboot acceptance explicitly waived for current temporary nodes; persistence across an actual reboot remains unverified. FIP-04A adds private root Node detail → «تعویض آی‌پی آماده» → choose a configured, different Floating IPv4 → one exact preview/confirmation → result. Discover same-server ownership by matching the current Node IPv4 (or its verified DNS-only A record) against bounded live Cloud primary/floating inventories (100/page, at most 5 pages each); reject ambiguous matches or contradictory existing explicit links. Candidate requires a latest successful FIP-03 configure receipt matching the server/primary/address, not a claim of current reachability. At confirmation under the existing server/host execution leases and existing journal CAS: re-read exact destination and source assignment, verify approved pinned SSH identity and managed guest state, check TCP management/associated enabled Host ports (not a VPN or regional test), revalidate selected Node/Host/DNS addresses and ownership. Reuse NW-05 address-only DNS/Host/Node transfer, including existing proxy-mode preservation, existing 2222 management-port scope, shared-record safeguards and existing bank capture after verified Node update. No install or provider write to Arianet, no purchase, no DNS/Host rename, no guest reconfiguration, no deletion/release of prior IP, no new migration, queue, dependency or lock namespace. Use existing FIP journal active resource key, one-shot confirmation and durable approved targets; short replacement receipt is not a permanent reservation. Stop on first unverified write and show per-target status. Recovery reads exact targets from durable intent, never repeats a PATCH; unresolved activation must be explicitly reviewed before another activation on that server. Historical completed operations are receipts, not live status. Switch between configured floating addresses manually; primary-address reactivation, independent per-IP monitoring/multiple assignment semantics, automated rollback and auto-failover belong to FIP-04B or later approved scope. No production mutation performed in development; source CI distinct from real activation/client traffic acceptance.

## FIP-04B — verified primary return and independent alternative-address health (operator-approved, 2026-12-04)

Extend the existing ready-address selection with «آی‌پی اصلی» when the current address is a verified assigned floating resource with a matching successful guest-config receipt. Reuse its exact source-resource journal key and the same cutover, one confirmation, existing guards and GET-only recovery. Fresh provider primary/source identity, pinned primary SSH fingerprint and destination service-port TCP checks are required; the failing old floating endpoint need not respond to SSH. Do not remove any address, change guest routes, issue a Cloud mutation, purchase, or automatically roll back an uncertain partial operation. A new approved manual switch is the return mechanism. No auto-failover. Previous FIP-04A intent snapshots remain compatible.

Use the existing regional scheduler and Check-Host adapter with its current gate/cooldown and four diverse Iranian probes. Active Node checks retain priority, original rotation, incident logic and emergency confirmation behavior. If fewer than five verified active targets are eligible, spare capacity permits at most one alternative-address round per tick; oldest last observation first. Discover exact primary/floating assignments from a single bounded live Cloud inventory, same-server Node identity, noncontradictory link, matching completed guest receipt, and the active Node's verified service port (not management/CDN). Never probe an arbitrary input, another active endpoint, or an ambiguous multi-Node server. No SSH or provider mutation during scheduled scans. Store an advisory one-hour cached result keyed by server/Node/address, with actual checked port/time and unknown when absent/expired. Incomplete evidence is unknown; standby failure never opens or closes a Node incident and no standalone alert is sent. Same-screen status is advisory, never blocks activation. With five or more eligible active Nodes no automatic standby round is dispatched; this preserves active cadence and provider budget. Existing bank captures only real verified Node address transitions; regional standby observations update health only for addresses with actual prior Node history. No fabricated allocations for unused floating IPs; current and historical addresses remain distinct. No new schema, ENV, queue, dependency or lock namespace. Tests cover two floating switches, primary return, changed SSH identity, separate standby measurements, bank history and original active scan behavior. Live FIP-04A/04B cutover, traffic and regional acceptance remain separate from source CI.

### Shared infrastructure diagnostics and SSH runtime

Keep private root-only sanitized operation logs, safe source location and exception class, with no raw provider messages or secrets. Preserve the existing bootstrap's protected readable SSH identity copies for web and queue workers, consistent preflight and OpenSSH invocation, without changing credentials or file permissions. Historical logs remain readable.

## IP reliability review (operator-approved, 2026-12-05)

Four independently reviewed phases: (1) reservation lifecycle and live ownership, (2) shared cutover and bounded worker execution, (3) durable actionable diagnostics and recovery navigation, (4) fault-injection and separately authorized live acceptance. No new schema, dependency, queue or lock without separate approval.

### Phase 1 — scoped reservation lifecycle

- Independent counter resets and Node ordering retain their existing authorization, confirmation and ordinary short resource locks.
- Keep exact resource identity, ordinary operation journals and existing safety checks. Retired primary-IP receipts are archived, not admission locks; resolve all outstanding actions before deploying CLEAN-01.

### Phase 2 — shared cutover and bounded continuation

Manual activation and NW-05 replacement retain exact approved targets, source/destination assignment, SSH identity, provider write permissions, per-target before-write claims and verification. A claimed ambiguous write is never replayed; inspect its exact target instead. Keep ordinary resource mutexes, historical receipts, bank capture, old address retention and MySQL JSON ordering safeguards. The retired queued rotation executor is not part of this contract.

### Phase 3 — durable diagnostics and recovery navigation (initial implementation)

Store sanitized failure evidence in existing operation receipts, including classification, allowlisted message, HTTP status and safe source metadata when available. Preserve existing GET-only reconciliation, ownership checks, manual review and uncertain-write protection for ordinary operations. No new schema, lock, queue, dependency or live write.

### Phase 4A — source fault-injection and regression (operator-approved, 2026-12-05)

Reuse existing fake-HTTP/guest/queue suites and disposable SQLite/MySQL CI. Verify rejected and ambiguous manual paid requests retain sanitized diagnostics. Keep exact target mismatch, uncertain ordinary writes and bank history coverage. Existing interruption, lease contention, cache-loss, transient read, per-target mutation count, manual purchase, ownership/RBAC and cleanup tests remain required. These are source simulations, not a hard-kill of a real worker or live provider acceptance. No new schema, queue, dependency, lock, paid action or deployment setting.

### Phase 4B — live acceptance (separate approval required)

Confirm deployed commit and healthy queues first. Select an isolated authorized test node and approved source/destination addresses. Record exact Cloud ownership, Node/Host/DNS addresses, proxy flags, bank history and pre-test connectivity. Observe one authorized switch using existing ready addresses without any automatic paid purchase or cleanup. Record elapsed time, API counts where available, journal stage/IDs, actual client connectivity and status-screen behavior. Stop on uncertainty; inspect existing receipts without replay, retain old address and do not retire a resource until its own acceptance gates are met. Never inject provider faults into active production customer traffic. A controlled worker interruption requires an isolated environment and explicit approval. CI alone does not close live acceptance.
