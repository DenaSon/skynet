## Floating IPv4 provider action failure recovery (2026-12-06; operator-approved)

After exact action ID, command and resource identity verification, record known asynchronous error codes and fixed sanitized diagnostics in the existing child receipt and system log. Never persist raw provider error text or unknown codes. Translate resource_unavailable to the stock-exhaustion explanation; distinguish stock from account quota. A failed smart create with a provider receipt is terminal and releases the parent reservation only when its exact bound child reports error, its exact resource returns the recognized not_found response, and no running action for that resource remains. A generic 404, timeout, malformed response, remaining resource or active action retains review. Existing historical failed purchase receipts can be inspected with the existing GET-only status action; enrich the receipt from verified evidence without replay or provider mutation. Explicit manual review remains available. A retry opens a new read-only preview and requires a fresh purchase confirmation. Preserve the old address, financial uncertainty (absence is not proof of refund), all other cutover safeguards, one-shot writes, existing journals and queues. No migration or dependency; no live purchase, deletion or provider write during development.

## Address-scoped smart Floating IPv4 rotation (2026-12-06; operator-approved)

The Admin Bot smart-rotation entry now lists the primary IPv4 and exact assigned Floating IPv4 resources from the live Cloud inventory of the selected Node's server. Selecting an address is read-only. One subsequent confirmation binds that exact source and its current dependencies; shared Profile/Inbound metadata and empty Host membership are not ownership. Resolve the real unique managed A record or literal address, deduplicate domains, change only records and direct-IP Hosts pointing at the selected source, and move only Node management endpoints actually using that source. Other verified IP destinations, including sibling Floating IPv4s on the same server, are excluded. Fail closed for unresolved addresses, unrelated managed references to the source, missing/unused selected source, inconsistent Cloud identity, and changed approved targets. Primary server IP and default route are never modified or retired by this flow. The existing journal, per-server lease, queue, exact receipt checks, one-shot provider writes, SSH setup, verified recovery and explicit retirement confirmation remain authoritative. Legacy in-flight plans and ordinary NW-05 replacement keep their existing contracts. Ingress-only allocations use the existing registry's separate floating_ingress resource identity (provider Floating IPv4 ID), never a fabricated Node management assignment. Bank history and regional observations include that resource type. Retirement requires verified cutover, existing fresh regional evidence, TTL, client acceptance and no remaining managed references; only the selected old resource is eligible. No schema, new dependency, new queue or real provider mutation. Regression tests model two simultaneous floating addresses with different domains, shared profiles and empty Host membership, partial writes and foreign selections. CI and live acceptance are separate.

## Integrated manual Floating IPv4 assignment (2026-12-06; operator-approved)

The Admin Bot assignment/transfer preview binds the destination running server's primary IPv4, pinned SSH host key and the existing /32 method to one explicit confirmation. The existing provider assignment is submitted once. After exact action and resource GET verification, the existing asynchronous provider queue configures the destination Linux guest with the existing FIP-03 script. The same durable journal and server lease protect dispatch; the Cloud checkpoint is saved before SSH. Completion requires managed persistent guest configuration and a matching SSH fingerprint on the floating address (not proof of VPN connectivity or reboot). Completed integrated receipts qualify for the existing activation and retirement paths. Details display last recorded Linux and SSH evidence, not live status. If pre-dispatch guest checks fail after Cloud success, release the intent and permit independent guest configuration. Ambiguous guest outcomes are read-only reconciled or explicitly reviewed before another guest attempt; checking an accepted Cloud receipt can enqueue continuation without repeating the Cloud POST. The existing standalone configure/remove, legacy Cloud receipts and smart-rotation child contracts remain available. A transfer requires prior manual removal of the source guest configuration; no automatic removal or unassign/release, primary IP, gateway, Remnawave, Cloudflare or IP-bank mutation. No new table, dependency, ENV setting or queue connection. Source tests and actual provider/SSH acceptance are separate.

## ARI-03 — final coordination reliability (2026-12-02; operator-approved)

Reuse the confirmed targets and safe DNS snapshots from the existing dependency audit. Shared Node/DNS actions retain the exact target check, existing resource mutex, one address-only PATCH and verification GET; no duplicated outer target reads. Claim each step atomically immediately before its PATCH, after the resource lock and reads. A pre-write conflict or failed GET leaves the step ready; transient transport/429/5xx and lock contention release the existing job within its bounded attempts. A claimed write or failed verification remains uncertain and is never automatically repeated; retain GET-only reconciliation. Slow continuations may yield between verified steps rather than start another step near the worker deadline. MySQL compares JSON checkpoints as JSON values; SQLite retains its existing CAS. Preserve authorization, exact endpoint/Host/DNS collision safety, one paid Cloud POST, existing flags and historical recovery. Safe operation logs now include provider HTTP status, target and pre-write or verification reason; no raw provider body or credentials. Extend existing CI with the coordination feature suite on disposable MySQL. No migration, new lock, queue, dependency, live provider write or automatic retry of an uncertain PATCH. Hard worker termination during a single slow provider call remains possible; live deployment and affected-operation recovery are separate acceptance checks.

# Arianet Cloud integration — current ARI-03 contract (2026-12-01)

## ARI-03 — single-flow IPv4 cutover

One private Super Admin confirmation authorizes the exact Cloud server, quoted fee, selected Node endpoint and exact managed DNS targets. The paid Cloud IPv4 POST is sent once. After its exact action receipt and new public IPv4 are verified, the existing provider queue automatically performs:

1. Address-only update of the selected Remnawave Node.
2. Updates to the exact selected Cloudflare A records.
3. Automatic completion once both provider states are verified.

There is no second confirmation, no per-step queue delay and no mandatory client-test acceptance. A real client test is useful operational follow-up, but it does not hold the journal open or block the next operation.

**Only target-relevant checks remain:** selected Node UUID, management IPv4 and port; exact Host ownership/membership; exact DNS record ID, hostname, current IPv4 and proxy state; managed references to old/new IPs; and actual peer endpoint collisions. Unrelated inventory changes and mutable Node/Host metadata do not block the operation. Do not compare complete Node or Host inventories.

**Concurrency and recovery:** each provider write is claimed with a conditional journal update before the request. The coordination layer holds no cache lock during provider HTTP. Node/DNS actions retain their existing resource-level protection. A verified step advances immediately. An uncertain step is never replayed; only GET reconciliation may mark it verified. The Cloud POST remains one-shot and protected by its existing server/IP reservation.

The initial Cloud mutation requires the Arianet write gate. After Cloud success, continuation requires Cloud GET access and the independent Remnawave/Cloudflare write gates; it never checks the Arianet write gate again. New operations use the single automatic-ipv4 mode. Unsupported v1/v2 plans are not executable and are marked superseded when a fresh Cloud preview is prepared; their old steps are never replayed. Preserve a pre-plan journal whose verified new IP is still live. Existing automatic intents may match the historical exact full-snapshot hash or the current target-only hash, then use the same canonical plan. If an already verified or manually reviewed Cloud change has no executable plan, an exceptional root-only target preview and one-use confirmation may prepare the same Node/DNS plan without repeating the Cloud POST or charging again. The recovery preview uses an expiring token without a new lock, and the existing journal compare-and-set prevents overwriting a concurrent plan. DNS writes compare only exact target fields, not revision timestamps. No second confirmation is added to the normal path.

**Persistence:** reuse arianet_cloud_ipv4_changes and its existing coordination_state JSON. No new table, migration, package or ENV setting is required. Do not truncate migration history or delete the journal table. No real provider write or production IP change is implied by source tests or merge.

## ARI-03 and NW-05 boundary

ARI-03 is the paid Arianet Cloud IP-change flow. NW-05 is the independent server-replacement flow. They may reuse the existing Node address-only and Cloudflare DNS actions, but NW-05 must not depend on ARI-03 fees, reservations or journal state.

## ARI-06 — Final Hardening (2026-11-24; source PR, acceptance pending)

Operator approved narrowly scoped final hardening after reporting live ARI-05 tests. No new dependency, global lifecycle lock, migration, provider privileges or automatic provider retry. Explicit 4xx rejections in server operations release the consumed intent as failed; ambiguous outcomes remain blocked only for the affected server and can be manually reviewed after ten minutes, fresh terminal/idle provider evidence, and a private one-use operator confirmation. Reviewed is not success; never infer success or replay the previous request. The operator must independently verify the provider panel. Both flat and paginated action inventories are supported, bounded by response size and 100 pages; incomplete/unknown action history fails closed. Latest operation remains reachable after deletion. Existing plan availability no longer gates rebuild; verified completed upgrades may supersede the purchase plan without editing original receipts. Node installation retains its five-minute admission lease; a separate per-IP active-checkpoint pointer protects Cloud operations without extending that lease. Node installation and replacement use per-IP coordination and existing cache checkpoints (three-hour expiry, refreshed with progress), protecting only affected addresses; rollback protection ends on explicit client acceptance or expiry of the existing resumable checkpoint. Expired workflow evidence requires operator review before destructive maintenance. DNS dependency verification remains fail-closed; no arbitrary 20-address limit. Final confirmation re-reads dependencies inside the same per-IP lease and rejects changed or expired previews. Cloud power and maintenance use the existing database cache to map an IP to the exact durable operation row before dispatch; only an active dispatched row blocks, irrespective of the three-hour Node workflow checkpoint. IPv4 protection reads both recorded addresses directly from its existing journal. Terminal rows release protection without waiting for a TTL. Before deployment, verify that earlier dispatched Cloud operations have been reconciled; the new address index cannot reconstruct historical addresses. Source CI and live operational acceptance remain separate.

## ARI-05B/C — rebuild, plan upgrade and safe delete (2026-11-24; source review pending)

Extend the same operations submenu and durable journal; separate default-OFF maintenance permission prevents existing power authorization from enabling destructive operations. Select only verified available Ubuntu/Debian images, or an eligible larger plan in the same datacenter while stopped; bind fresh IRR prices to confirmation, no resource shrink or automatic power-on. Rebuild and delete require explicit provider protection=false, no local Node mapping, no direct Node/Host IP or managed hostname reference and no managed DNS A/AAAA pointing to the public IP(s). Unverifiable inventory, address, protection, rescue/locked status or external dependency blocks; external resources outside managed scope remain operator responsibility. Never change protection, DNS, Host or Node automatically. Delete only exact server, preserve snapshots and independent resources, no keep-backups conversion; warn about main disk/backup loss and remaining charges. Verify matching action and final server image/plan or provider not-found via GET. Rebuild does not prove SSH access; the provider issues a new one-time root password, which this bot deliberately discards rather than exposing in Telegram. Recover access through the trusted provider panel if needed; re-pin fingerprint and separately test SSH. The official Server schema uses status off and an empty IPv6 string when unassigned; both are handled. No hard reset, real provider writes, auto-deploy or actual ENV changes. Both migrations and green CI are mandatory before release; live tests separately approved.

## ARI-05 — Cloud server operations (2026-11-24; operator-approved)

One «⚙️ عملیات سرور» submenu in the existing private root Cloud detail. ARI-05A source: state-dependent poweron, graceful shutdown and reboot, fresh identity and one-use confirmation, per-server durable journal, independent default-OFF `ARIANET_CLOUD_OPERATIONS_ENABLED`, GET-only matching action and final server state, and no blind replay. Reuse the existing IPv4 lock and block competing pending IPv4 operations; retain all previous Cloud detail actions. One additive journal migration is required before enablement; never drop populated history. A linked/live server may be interrupted only with explicit operator confirmation. No actual provider writes in development. Hard reset/poweroff are excluded.

Remaining independent ARI-05 scope: rebuild (select supported image, respect rebuild protection, main-disk loss, reverify SSH identity), change plan (stopped only, eligible upgrades, fresh IRR price and no shrinking), and delete (explicit irreversible confirmation, delete protection, prove no Node/Host/DNS dependencies, no automatic snapshot/resource deletion or protection removal). These are not implemented by ARI-05A. Use the same submenu and journal in subsequent reviewed PRs. See [official Cloud API](https://docs.ariaservice.net/en/cloud-api). Live operations require separate explicit confirmation and provider verification.

# Arianet Cloud integration — authoritative delivery status (2026-11-23)

## Historical implementation record

The earlier ARI-03A/03B/03C/03D sections below document the development sequence only. They are not active execution contracts. The single-flow contract at the top of this document is authoritative; legacy DNS-first and staged-confirmation paths are not supported.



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

## Actual application/configuration contract

- Provider API: `https://api.ariaservice.net/cloud/v1` (Cloud, **not** the separate VPS `/api/v1`).
- One existing token, `ARIANET_CLOUD_READ_TOKEN`, is used for both Cloud GET and the guarded POST transport. Its scopes may include `cloud:servers:read` / `cloud:servers:write`, but token possession is **not** application authorization. `ARIANET_CLOUD_WRITE_TOKEN` is **obsolete** and no longer consumed.
- Current config defaults: `ARIANET_CLOUD_TIMEOUT=10`, `ARIANET_CLOUD_WRITES_ENABLED=false`, `CLOUDFLARE_DNS_WRITES_ENABLED=false`. `REMNAWAVE_WRITES_ENABLED` is a pre-existing independent flag (example default `true`); do not change it globally simply to disable Arianet. The actual Runflare ENV must be verified separately.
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


## ARI-03A — Read-only IPv4 change preview (2026-11-23; PR)

**Operator-approved scope:** Add one native Rich RTL «🔎 پیش‌نمایش تعویض IPv4»
button to existing Cloud server details. For a private trusted Super Admin,
read a fresh Cloud server snapshot and show its old IPv4, live
`ip_change.allowed`, `pending`, `free_left`, number of previous changes and
verified IRR fee. Read the existing Cloud Server ID ↔ Remnawave Node UUID
mapping; show the Node management address and distinguish matching direct
IPv4 from mismatched IPv4 and domain-based addresses. If a Node management
hostname belongs to an existing allowed Cloudflare zone, reuse the existing
`ManageCloudflareDns::replacementRecord` **GET-only** validation to show one
unique editable A record's current IPv4 and proxy state. Any unavailable,
ambiguous, out-of-zone or unsupported DNS remains **unverified**.

**Safety boundary:** This is not execution readiness/authorization. The
preview is not stored, creates no operation intent and contains **no**
confirmation, submit, POST, PATCH or mutation route. No Cloud write Client,
Remnawave update or Cloudflare write call is reached; all provider calls are
GET. Display errors as unavailable, not absent; missing or non-IRR fees as
unknown, not free. Show a warning about IP-change impact, direct IP Node
address changes, and the incomplete scope of DNS discovery. Specifically,
**subscription Host domains, external DNS, CDN/protocol targets, other
Cloudflare records and actual connectivity are not exhaustively inspected**
by ARI-03A, and therefore may require manual planning in ARI-03B/C.
Never claim a positive match guarantees safe change or client reachability.

**Acceptance:** Private root-only route isolation, safe Rich RTL and HTML
fallback, exact source IP and fee display, native copy/current-IP button,
refresh/back controls, tested Cloud/RW/Cloudflare GET-only integration,
same/different/unavailable DNS, direct-IP and hostname cases, missing mapping,
missing fee, denied and group requests; CI PHP 8.4, PHPStan, Pint and
applicable MySQL smoke. Live Telegram/Runflare GET preview requires
separate operator acceptance after deployment.

**Explicitly out of scope:** Cloud IP replacement, Cloudflare DNS updates,
Remnawave Node/Host address changes, purchase, root confirmation, automatic
reconciliation/probes, persistent events, settings, ENV, database migrations,
additional packages or new scheduler jobs. Keep `ARIANET_CLOUD_WRITES_ENABLED`
false; ARI-03B and ARI-03C require independent operator approvals and PRs.


## ARI-03B — Staging-only one-shot Cloud IPv4 write (2026-11-23)

**Approved handoff:** ARI-03A has been confirmed visually on a real
production Cloud server; Node `GermanyOVH` / `fr.coreflare.ir` currently
points to its original IP. Changing this server's IP without coordinating DNS
and Remnawave would disrupt active clients. ARI-03B therefore implements an
**independently staged, non-production-only** write path, not production
authorization. No Production write is permitted even if
`ARIANET_CLOUD_WRITES_ENABLED` is accidentally enabled.

**Application:** The trusted-root Admin Bot can (only in staging where the
existing Cloud write transport is deliberately enabled) prepare one ten-minute,
actor-bound Cloud IP-change confirmation. Before preparation and immediately
before apply the Action reads a fresh Cloud/Node/managed-DNS snapshot,
requiring a running Cloud server, public old IPv4, `ip_change.allowed=true`,
`pending=false`, verified free quota, and an explicit valid IRR fee when
quota is exhausted. The linked RW Node must have a matching direct IPv4 or an
allowed, unique, unproxied Cloudflare A record matching the old IPv4. It also
rejects stale price, quota, IP, Node or DNS changes. Confirmation must be
one-time and cannot be shared between operators.

**Durability:** A small additive `arianet_cloud_ipv4_changes` journal stores
immutable old IP, baseline fee, fingerprint and a single active slot per Cloud
server. Before any outgoing provider POST it durably marks a confirmation
`reserved`. The ARI-01B transport then sends precisely one POST
`/servers/{id}/actions/change_ipv4`, including `confirm_paid: true` only
for a currently verified paid change. A 202 is `accepted`, not success.
An uncertain timeout, 429, 5xx or malformed receipt remains blocked
`uncertain`. A rejected/ambiguous result never triggers automatic retry.
The only supported cancellation releases a **prepared, never-sent** token;
accepted/uncertain operations stay reserved.

**Reconciliation:** An operator requests a bounded GET of the exact
`action_id`; require id, command and server resource identity to match.
For action `success`, read the server's new public IPv4 and verify it differs
from the old one. Mark `awaiting_coordination` and keep the active slot
reserved; do not call this completed client connectivity. Missing identity,
unverified IP, failed or uncertain actions require manual review, with no
automatic write retry or DNS/Remnawave changes.

**UI:** Rich RTL and authorized HTML fallback, with trusted Super Admin
authorization on both callback and application. The prepare button is
**absent on Production**. Native buttons for confirm/cancel, and operator
status/reconcile are Admin-only; no Sales/Business bot routes added.

**Safety & acceptance:** CI uses fake provider HTTP with exact single POST,
staging-only gate, changed price/IP/Node/DNS, role revocation, replay,
one-active-server DB constraint, definite/uncertain outcomes and GET
reconciliation. MySQL migration/rollback, PHP 8.4, PHPStan and Pint required.
Runflare Production must retain `ARIANET_CLOUD_WRITES_ENABLED=false` and
`ARIANET_CLOUD_WRITE_TOKEN` unset. A controlled **disposable staging Cloud
server** with verified independent DNS/Node setup and explicit operator
approval is still required before any live API write; do not use the currently
mapped Production server for a test.

**Next ARI-03C (not authorized by this phase):** coordinate all assigned
Remnawave Host endpoints, Node DNS, Cloudflare records and real client
connectivity before permitting production IP replacement. Production
execution remains hard-disabled in this phase. No new settings or ENV,
background jobs, billing transactions or provider mutations are performed
during deployment.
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
## ARI-03C1 — Host/Node/DNS coordination impact audit (2026-11-23)

**Operator-approved ARI-03C scope, first safe increment.** A private,
trusted-root read-only report is linked from the existing Cloud IPv4 preview
and summarizes all known Remnawave Host/Node and Cloudflare dependencies.
The report reuses the current `PreviewAdminArianetIpv4Change`,
`ChangeAdminArianetIpv4::status`, `ManageAdminNodes`,
`ManageAdminHosts::replacementInventory` and the existing allowlisted
`ManageCloudflareDns::replacementRecord` GET checks. No alternative
provider adapter, no extra API credentials, no new dependency or scheduler.

**Evidence and bounded behavior:** For the linked Node, inspect its live
profile, inbounds, management address/port and its complete bounded Host
inventory (up to 300 hosts). Include explicitly assigned Hosts, direct-IP
endpoints, managed unique A records and management DNS. Host membership
shared with peers, legacy Hosts without confirmed Node membership,
unverified DNS, mismatched IP, unsafe Proxy on management DNS,
peer-Node endpoint overlap and unsafe/unavailable provider data all block a
clean report. Incomplete Host/DNS ownership is **not** interpreted as an
empty/nonexistent dependency. Limit summarized Host and DNS details to ten;
do not N+1 query every unrelated Host hostname. An existing
`awaiting_coordination` IPv4 change is read by ID and its old/new IPs
are shown separately, requiring the live Cloud IPv4 to match the new IP.
Missing or ambiguous data is displayed as requiring manual review.

**User experience:** Native Rich RTL summary and escaped Host/DNS tables,
same authorized HTML fallback and refresh/back controls. No technical phase
names, raw tokens/provider envelopes, or implicit success promise in the UI.
The report makes clear that a clean match does **not** attest actual client
reachability, CDN targets, out-of-zone/external DNS or comprehensive packet
routing. A non-root/group request never reads provider data.

**No writes in ARI-03C1:** This phase only analyzes dependencies and does
not mutate Cloudflare A records, Remnawave Node/Host state, the Cloud IPv4
or billing. `ARIANET_CLOUD_WRITES_ENABLED=false` in Production remains
mandatory; the write transport remains hard-blocked there. A subsequent
**ARI-03C2** needs a separately reviewed staged, durable step-by-step
DNS/Host/Node coordination and operator-verified client connection test
before any permission for Production IPv4 operations. The existing
NW-05 replacement write checkpoints should be reused rather than
duplicating their logic. Never auto-retry ambiguous DNS or Provider writes.

**Acceptance:** PHP 8.4 full suite, PHPStan, Pint, disposable MySQL
smoke, Admin-only route inventory, provider GET-only assertions, live-shape
Host/DNS/Node fixtures, shared and ambiguous Host detection, Cloud
post-change target read, missing mapping, denied/groups and native Rich
rendering. Real Telegram and DNS inventory QA after release remains
operator evidence separate from CI.

## ARI-03C2 — staging-only durable DNS/Host/Node coordination (2026-11-23)

**Approved incremental implementation:** The operator verified the ARI-03C1
real Telegram impact audit: seven Host entries, including endpoints associated
with other providers/regions, one direct-IP Host on a different IPv4, and
A records for UAE and Netherlands that do not point to the Arianet server.
This is **NOT** sufficient evidence to mutate those Hosts or DNS records.
The current audit correctly reports "نیازمند رسیدگی" and must fail closed
for a staged coordination preparation. No ownership inference from shared
Profile/Inbound or an apparently similar hostname may override conflicting
Remote Node/Host membership.

**Execution boundary:** ARI-03C2 is available only outside Production,
and only with the *existing* Remnawave and Cloudflare independently gated
write transports deliberately enabled. The Arianet Cloud API write switch
remains default OFF; the Cloud write transport and this coordination action
are both hard-blocked in Production. No new secrets, API connectors, queue
jobs or schedulers. No live Provider requests occur as part of CI/deployment.

**Plan preparation:** Only after ARI-03B has a durable active status
`awaiting_coordination` with a verified *new* Cloud IPv4 may the trusted
private root prepare this plan. Reuse the ARI-03C1 GET impact audit and
current `ManageAdminNodes`, `ManageAdminHosts`, `ManageCloudflareDns`
snapshots. Reject *all* reported issues, ambiguous legacy/shared Host
membership, DNS content different from the immutable old IPv4, wrong Node
mapping, unavailable records and non-public IPv4. Save the bounded, exact
expected provider identities and ordered DNS → direct-IP Host → direct-IP
Node steps in an additive JSON column of the existing durable
`arianet_cloud_ipv4_changes` row. Do not create a parallel lifecycle.

**One-step execution:** A root must explicitly press the next individual
step button. Re-check the Cloud and complete Node/Host inventory plus
current step identity under the existing Cloud operation lock. Mark that
step `uncertain` durably **before** the first provider mutation. Reuse
`ManageCloudflareDns::changeA` with strict A-record uniqueness and
preserved Proxy, `ManageAdminHosts::updateReplacementAddress` for
direct-IP Hosts, and `ManageAdminNodes::updateReplacementAddress` for
direct-IP Nodes. The existing Actions revalidate protected identities.
After every mutation independently GET-confirm the desired new IPv4 and
protected fields, marking the step verified; never replay a consumed step
callback. If the HTTP response or PHP process fails, leave it uncertain,
and let the operator reconcile **only with GET**, never automatic retry.
Do not automatically roll back partially applied provider settings.

**Operator acceptance:** After all steps verify, mark
`awaiting_client_test`. The operator must independently test a real
client through an affected connection before explicitly accepting. Recheck
Node connection and all DNS/Host/Node endpoints before completing the
journal and releasing its active Cloud server reservation. Do not equate
Remnawave connected status with proof of actual client traffic.

**Safety gaps and release:** The production VPS may not be used as a
disposable test target; authorization of any live Cloud/CF/RW mutation
requires separate explicit operator approval. The app implements only
staging execution for this milestone. Real client, CDN/external DNS,
filtering and transport quality must be tested independently.
The current seven-Host ambiguous production audit blocks any attempt
to prepare/execute a coordination plan. Fix membership/assignment
evidence through the normal reviewed operations, not by forcing the
write flow. Testing uses fake HTTP/Telegram/MySQL (not real Provider)
plus CI PHP 8.4, PHPStan, Pint and MySQL/rollback. Production must
keep `ARIANET_CLOUD_WRITES_ENABLED=false` and all other provider
write gates at their existing approved values. No ENV changes required
for read-only Prod UI.

## ARI-03C ownership correction — shared Profiles are not Host ownership

The production audit showed UAE, NL and a direct-IP Host belonging to
other servers among seven Cloud Node dependencies because empty Host
membership was treated as a match when a Config Profile/Inbound was shared.
Profiles and Inbounds are reusable across Nodes, NOT ownership evidence.

- Host explicitly assigned to selected Node UUID: included. Multiple Node
  membership stays shared/blocked until resolved.
- Host with empty Node membership and exact old IP or Node hostname:
  included as legacy/ambiguous and blocked pending manual verification.
- Host explicitly assigned only to another Node: excluded and counted
  separately, though exact address collisions still block.
- Host with empty membership and another endpoint: excluded and counted
  separately, even if its Profile/Inbound matches the selected Node.
  Any such matching Profile/Inbound leaves the overall audit BLOCKED until
  actual Host ownership is verified, rather than incorrectly declaring ready.
- UI separates explicitly assigned, shared, ambiguous and unrelated counts;
  unrelated Host domains do not trigger any DNS checks.

ARI-03C2 continues to fail closed when Host assignment is unresolved, and
revalidates membership before each write. No Provider writes, ENV, schema,
dependencies or payment changes. Verify the actual Frankfurt Host assignment
in Remnawave before any live node replacement or production operation.


---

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

## Temporary Runflare configuration fallback (operator-approved, 2026-12-04)

While Runflare environment-variable editing is unavailable, the application defaults for `ARIANET_CLOUD_FLOATING_OPERATIONS_ENABLED` and `ARIANET_CLOUD_FLOATING_GUEST_ENABLED` are temporarily `true` when the variables are absent. Explicit `false` still disables the respective feature; the example environment retains explicit `false` for safe new installations. No authorization, credential, confirmation, operation journal, target or SSH identity safeguards are removed. The operator supplied the assigned OVH resource's Ubuntu Netplan guide confirming an additional /32 on the primary interface without gateway changes and a matching primary-interface/route observation. Real guest configuration, connectivity and reboot acceptance remain pending; use a test VPS and explicit confirmation only. Restore controlled environment settings once editing is available. No provider or SSH write performed by this configuration patch.

## FIP-04A — same-VPS ready-address activation (operator-approved, 2026-12-04)

Operator observed two simultaneous assigned Floating IPv4 addresses on Germany2277: both additional /32s on the same primary interface, original DHCP /24 and gateway unchanged, two active/enabled per-IP systemd units, both external TCP/22 probes succeeded and each of the three source-bound HTTPS requests returned its own public IPv4. Reboot acceptance explicitly waived for current temporary nodes; persistence across an actual reboot remains unverified. FIP-04A adds private root Node detail → «تعویض آی‌پی آماده» → choose a configured, different Floating IPv4 → one exact preview/confirmation → result. Discover same-server ownership by matching the current Node IPv4 (or its verified DNS-only A record) against bounded live Cloud primary/floating inventories (100/page, at most 5 pages each); reject ambiguous matches or contradictory existing explicit links. Candidate requires a latest successful FIP-03 configure receipt matching the server/primary/address, not a claim of current reachability. At confirmation under the existing server/host execution leases and existing journal CAS: re-read exact destination and source assignment, verify approved pinned SSH identity and managed guest state, check TCP management/associated enabled Host ports (not a VPN or regional test), revalidate selected Node/Host/DNS addresses and ownership. Reuse NW-05 address-only DNS/Host/Node transfer, including existing proxy-mode preservation, existing 2222 management-port scope, shared-record safeguards and existing bank capture after verified Node update. No install or provider write to Arianet, no purchase, no DNS/Host rename, no guest reconfiguration, no deletion/release of prior IP, no new migration, queue, dependency or lock namespace. Use existing FIP journal active resource key, one-shot confirmation and durable approved targets; short replacement receipt is not a permanent reservation. Stop on first unverified write and show per-target status. Recovery reads exact targets from durable intent, never repeats a PATCH; unresolved activation must be explicitly reviewed before another activation on that server. Historical completed operations are receipts, not live status. Switch between configured floating addresses manually; primary-address reactivation, independent per-IP monitoring/multiple assignment semantics, automated rollback and auto-failover belong to FIP-04B or later approved scope. No production mutation performed in development; source CI distinct from real activation/client traffic acceptance.

## FIP-04B — verified primary return and independent alternative-address health (operator-approved, 2026-12-04)

Extend the existing ready-address selection with «آی‌پی اصلی» when the current address is a verified assigned floating resource with a matching successful guest-config receipt. Reuse its exact source-resource journal key and the same cutover, one confirmation, existing guards and GET-only recovery. Fresh provider primary/source identity, pinned primary SSH fingerprint and destination service-port TCP checks are required; the failing old floating endpoint need not respond to SSH. Do not remove any address, change guest routes, issue a Cloud mutation, purchase, or automatically roll back an uncertain partial operation. A new approved manual switch is the return mechanism. No auto-failover. Previous FIP-04A intent snapshots remain compatible.

Use the existing regional scheduler and Check-Host adapter with its current gate/cooldown and four diverse Iranian probes. Active Node checks retain priority, original rotation, incident logic and emergency confirmation behavior. If fewer than five verified active targets are eligible, spare capacity permits at most one alternative-address round per tick; oldest last observation first. Discover exact primary/floating assignments from a single bounded live Cloud inventory, same-server Node identity, noncontradictory link, matching completed guest receipt, and the active Node's verified service port (not management/CDN). Never probe an arbitrary input, another active endpoint, or an ambiguous multi-Node server. No SSH or provider mutation during scheduled scans. Store an advisory one-hour cached result keyed by server/Node/address, with actual checked port/time and unknown when absent/expired. Incomplete evidence is unknown; standby failure never opens or closes a Node incident and no standalone alert is sent. Same-screen status is advisory, never blocks activation. With five or more eligible active Nodes no automatic standby round is dispatched; this preserves active cadence and provider budget. Existing bank captures only real verified Node address transitions; regional standby observations update health only for addresses with actual prior Node history. No fabricated allocations for unused floating IPs; current and historical addresses remain distinct. No new schema, ENV, queue, dependency or lock namespace. Tests cover two floating switches, primary return, changed SSH identity, separate standby measurements, bank history and original active scan behavior. Live FIP-04A/04B cutover, traffic and regional acceptance remain separate from source CI.

## FIP-05 — Smart Floating IPv4 Rotation (operator-approved, 2026-12-04)

One private root confirmation must bind the exact Cloud server, original Node, related Host/DNS record identities, primary SSH fingerprint, one new IPv4 quote and cleanup policy. Use the existing async provider queue and durable Floating IP journal. One real Remnawave Node may own multiple approved domains; multiple independent Nodes sharing the same endpoint, unrelated managed DNS records, ambiguous ownership, stale quote, unavailable quota and changed SSH identity fail closed. Keep primary IPv4, route, Xray outbound, profile, credentials, subscription names and proxy flags unchanged. No automated repeated purchase on a sold-out/duplicate/uncertain result.

- **FIP-05A**: durable owner-bound parent rotation, child purchase/assign/configure receipts, bounded asynchronous continuation, strict bank duplicate guard after verified purchase and immediately before assignment (including manual entries and historical Node membership), pinned primary identity, source/target audit. Duplicate halts before assignment; retain purchased resource and history evidence for explicit review. Never invent a bank allocation for a purchase. Initial foundation is not exposed in Telegram; before release verify worker restart/reconciliation, purchase/assign/configure and all competing manual operation interlocks. A child prepared but not dispatched must not trigger another purchase. No migration or dependency.
- **FIP-05B**: one confirmation and durable progress/attention views, explicit warnings for duplicate and uncertain outcomes, scoped FIP-04/NW-05 reuse for every approved DNS/Host/Node address. Re-audit exact targets against the approval, verify destination's real assignment/guest and management/service TCP, preserve existing RBAC/manual flows and reconcile partial results without replay. Bank capture only after verified actual Node allocation, independent of cleanup outcome. Retain old address.
- **FIP-05C**: client-level service acceptance and regional evidence distinguished from TCP/API checks, cache drain based on prior DNS TTL and no remaining managed DNS/Host/Node references. Only remove the exact DenaGate-owned old floating guest unit, then unassign and delete after independent verified outcomes; never delete primary, unrelated or protected resources. If evidence incomplete, stop with old address retained and explicit review. No automatic rollback of uncertain provider writes. External/unmanaged dependencies must be reviewed before enabling cleanup.

All phases require green source CI and separate operator-authorized real OVH/RW/Cloudflare/Telegram acceptance. No provider writes during development.

### FIP-05B — implementation and rollout gate

The Admin Node detail exposes a single smart-rotation confirmation with the live quote, exact DNS/Host targets and primary SSH fingerprint. The worker reuses the FIP-04 ready-address activation receipt and NW-05 address-only transfer. The verified Node allocation must exist in the IP bank before the parent can report `switched`. Old IPv4s remain allocated and configured; this status is not a real client connectivity test. Duplicate purchases stop before assignment, retain the provider resource for explicit review and report bank evidence. Confirmed unresolved rotations protect their exact server, Node, Host, DNS and Floating IPv4 targets against competing local mutations. Child approvals are bound to their parent checkpoint; ambiguous writes are inspected with GET only. Worker failure enters review, and a verified completed child can be restored without reissuing its mutation. Review closure never deletes resources. Status is durable and viewable again from the Node, with manual refresh and explicit continuation. The new `ARIANET_CLOUD_SMART_ROTATION_ENABLED` rollout gate defaults to false until source CI and a separately authorized operational test are approved. FIP-05C owns all automatic cleanup.

### FIP-05C — bounded retirement

The original approval names the exact unprotected old Floating IPv4 and its owned configuration receipt. A primary address or ineligible old resource is never retired; an unverified TTL skips retirement, not cutover. Capture the old DNS TTL immediately before cutover (minimum 300 seconds, Auto 300); after the verified switch and bank capture, release the server reservation. Wait for the existing regional monitor to record a fresh clear observation of the new IP and for the TTL to expire, with no sleeping worker, polling job, or server reservation. Current telemetry does not establish a real VPN client connection. The root operator tests the updated subscription, checks external dependencies, and records the successful test from the durable status screen; this is evidence for the original retirement approval, not a new purchase. Only then queue the same parent and briefly reserve the affected resources. Recheck exact old/new Cloud assignment, current connected Node, approved DNS targets, no managed DNS or literal Node/Host reference to the old address, and fresh regional evidence. Reuse the existing pinned-SSH owned-unit removal, then verified unassignment, then exact deletion and 404 verification. Keep IP bank history and primary untouched. A failed preflight releases the reservation and reports retained/partial cleanup; an ambiguous cleanup write releases the parent reservation while the existing old-resource child receipt remains protected. GET-only inspection can verify the final deletion but cannot automatically resume further destructive steps after review. No new queue, scheduler, schema, dependency, global lock or provider action during development. Existing rollout gate stays false by default. Client acceptance is intentionally explicit because no existing automated full-VPN test is available; real operational testing is separate from mocked CI.

### FIP-05 — shared ingress amendment (operator-approved, 2026-12-04)

A smart rotation may now cover multiple Nodes sharing the selected current IPv4. Discover exact management endpoint matches and explicitly associated Hosts on other Nodes whose current managed A record or literal address equals the same old IPv4. Show the complete scope and one quote before confirmation. Keep distinct management hostnames on shared-management Nodes; update their DNS records, not their hostname fields. Hosts using the same ingress on another Node with a different management endpoint are included only for those exact service addresses; that Node's management address and unrelated Hosts stay unchanged. Start from the Node owning the selected source IPv4, not a Node with a different management address. One existing Cloud link to a verified member of the shared-management group is compatible; contradictory links still stop the operation. Do not create links, infer ownership from record content alone, or allow multiple literal management endpoints to collapse into a duplicate address. Deduplicate DNS records, verify all targets, record each actual Node-management allocation in the existing bank, preserve separate management associations, and require a client test for all affected services before old floating retirement. Old approvals, ordinary single-Node replacement and manual floating activation remain unchanged. No new schema, queue, ENV or lock. CI plus separate live shared-ingress acceptance required.

### Infrastructure diagnostic detail

The existing private root-only operational error view retains the actual saved rotation checkpoint, child operation ID, exception class and relative PHP source location. Exact allowlisted application-authored failure messages are preserved, including wrapped causes. Unknown provider messages, credentials, raw SQL, arguments and response bodies remain excluded; never forward private diagnostics to the Radar group. Existing records that did not capture these details cannot be reconstructed. Worker failure diagnostics remain best-effort and do not replay operations.

### FIP-05 worker SSH runtime correction

The existing bootstrap creates separate root-owned, group-readable copies of the same verified Node SSH identity for the web process and queue worker. SSH preflight and the fixed Floating IPv4 guest operation select the readable protected copy, consistently for availability and actual OpenSSH invocation, without changing file permissions, credentials, authorization or remote operations. Test the selection under both Unix users; source checks are not live SSH acceptance. A failed queued intent with no child receipt must be inspected before any new purchase.

A verified smart-rotation bank duplicate is logged as a controlled warning (`floating_ip_duplicate`) only after the durable duplicate checkpoint is saved. Keep existing Radar delivery and correlation links; no automatic purchase retry, assignment, deletion or provider change. Genuine failures retain their error diagnostics. Existing historical records are not rewritten.

Smart-rotation interactive failures must expose the actual stage, safe application diagnostic, actionable recovery guidance, and source/HTTP status when available. Separate exhausted quota from unknown quota, price and support; existing purchase validation remains fail-closed. No new automatic retries, resource mutations or relaxations.

## IP reliability review (operator-approved, 2026-12-05)

Four independently reviewed phases: (1) reservation lifecycle and live ownership, (2) shared cutover and bounded worker execution, (3) durable actionable diagnostics and recovery navigation, (4) fault-injection and separately authorized live acceptance. No new schema, dependency, queue or lock without separate approval.

### Phase 1 — scoped reservation lifecycle

- A historical primary IPv4 coordination can be superseded on an exact old/new IP conflict only from a freshly verified current server context, when the former server has a positively verified provider not-found response and the saved coordination has no unresolved claimed step. Compare the exact journal checkpoint before releasing the reservation; preserve the row, action receipt, old/new addresses and coordination history. Never use list absence or age alone as proof. Unknown or still active paid outcomes, uncertain claimed steps and same-server conflicts retain their protection. A provider read failure cannot authorize release. Generic Node-only checks without Cloud ownership context retain their existing safeguards.
- A same-operator unconfirmed smart preview may be replaced; an expired preview never permits the old token to dispatch. A queued rotation with no purchase receipt or a provably undispatched/definitively rejected bound purchase becomes terminal failed with its reservation released. Atomically expire a bound prepared child before release. Accepted/uncertain or previously purchased outcomes continue to require reconciliation. Existing historical reviews remain visible and closeable under the prior rules.
- Independent counter resets and Node ordering are not blocked by smart-rotation reservations. Existing authorization, confirmation, ordinary short resource locks, and protection for endpoint/profile/status changes remain unchanged.
- Verify recycled addresses, live/missing/unavailable former servers, uncertain steps, pre-purchase failure, interrupted prepared child, preview replacement and independent Node actions. Existing journal rows are not erased; no real provider mutation in development. CI and production acceptance are separate. Unresolved old claimed steps require a safe recovery path in phase 3, not blind release.

### Phase 2 — shared cutover and bounded continuation

Reuse the freshly audited Node endpoint within one source lookup; do not repeat the full source inventory when merely preparing the already bound activation child. Exact approved scope, source/destination assignment, SSH identity, strict bank checks and provider write permissions remain mandatory. Manual activation/replacement and smart activation use the same per-target writer. The smart activation child stores its verified guest/port evidence and exact transfer receipt in the existing journal. Separate guest inspection, service port checks, final inventory validation and individual DNS/Host/Node writes into queue checkpoints. Record each claim under the existing resource lock immediately before the PATCH and persist its verification. At most one target mutation per continuation; a known ready target can continue after transient read/lease failures, but a claimed ambiguous target is never replayed. Legacy reserved children retain GET-only recovery. No additional confirmation, lock namespace, table, queue or dependency. Successful checkpoints release to the existing queue after one second; unchanged provider polls and retryable reads keep ten seconds. Before the first write, refresh probe evidence older than five minutes. Each write rechecks its exact target and the current Cloud assignment; external provider edits are not atomic across systems. Retain the old address, exact duplicate policy and existing verified bank capture. Hard timeout during one slow provider call or large full inventory read remains possible; review rather than replay ambiguous writes. Test per-target claims, missing short-lived cache receipt, read retry, interrupted claimed target, multi-Node/Host flow, prior manual flows and MySQL JSON ordering. CI and real provider/worker acceptance are separate.

### Phase 3 — durable diagnostics and recovery navigation (initial implementation)

Store the last sanitized failure in the existing parent or activation receipt, including the verified failure classification, allowlisted message, HTTP status and safe source metadata when available. Persist target-stage evidence for failed shared cutover steps; show the saved checkpoint and child status in the private Admin view, with direct parent/child navigation and existing system logs. Do not retain raw provider messages, secrets or SQL; prior receipts without evidence remain unknown. Existing GET-only reconciliation, ownership checks, manual review, uncertain-write protection and reservation rules remain unchanged. No new schema, lock, queue, dependency or live write. Further historical-claim recovery review and failure-injection acceptance remain pending; source CI is required.

Historical primary IPv4 claims: the existing owner-only GET reconciliation can review a claim only after at least ten minutes without a checkpoint change, an exact authoritative former-server not-found response and exact target observation at the approved new address. Store the reviewed step index and a non-executable historical stage; keep the original uncertain claim and do not capture a Node bank allocation or dispatch another write. The phase-1 current-owner guard may retire only this exact reviewed claim after freshly verified different-server context and a repeated authoritative missing-server response; preserve CAS and all history. Mismatching, inaccessible and younger claims stay protected. Primary coordination failures retain sanitized reason/HTTP/target stage in the existing journal. No new mutation route or lock.

Expose an exact blocking primary-IP receipt from the existing private smart-rotation failure/status views via the existing coordination status callback. Only a typed local conflict supplies the former server ID; no provider payload or arbitrary message is parsed for navigation. A previously queued continuation stops at a reviewed historical stage.

### Phase 4A — source fault-injection and regression (operator-approved, 2026-12-05)

Reuse existing fake-HTTP/guest/queue suites and disposable SQLite/MySQL CI. Verify rejected and ambiguous paid requests retain sanitized diagnostics; the smart parent preserves its failed child evidence and completed-child status. Exercise former-server 503 and non-authoritative 404, exact target mismatch, quiet window, reappearance before retirement and verified-current-owner release; keep the original claim and bank history. Existing interruption, lease contention, cache-loss, transient read, per-target mutation count, duplicate purchase, ownership/RBAC and cleanup tests remain required. These are source simulations, not a hard-kill of a real worker or live provider acceptance. No new schema, queue, dependency, lock, paid action or deployment setting.

### Phase 4B — live acceptance (separate approval required)

Confirm deployed commit and healthy queues first. Select an isolated authorized test node and approved source/destination addresses. Record exact Cloud ownership, Node/Host/DNS addresses, proxy flags, bank history and pre-test connectivity. Observe one authorized switch using existing ready addresses before any separately approved paid purchase or cleanup. Record elapsed time, API counts where available, journal stage/IDs, actual client connectivity and status-screen behavior. Stop on uncertainty; inspect existing receipts without replay, retain old address and do not retire a resource until its own acceptance gates are met. Never inject provider faults into active production customer traffic. A controlled worker interruption requires an isolated environment and explicit approval. CI alone does not close live acceptance.
