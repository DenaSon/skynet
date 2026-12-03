# Network IP registry — IP-01 → IP-03

**Operator-approved scope (2026-12-03):** provider-independent IP registry, non-blocking duplicate warning, efficient indexed search and automatic capture in existing flows. IP-01 and IP-02 are operator-approved. No separate wizard, Provider adapter or automatic paid action.

## IP-01 — local persistence foundation

- Store one canonical IPv4 (4 bytes) or IPv6 (16 bytes) per address in `network_ips.address` using indexed VARBINARY(16) on MySQL; IPv4-mapped IPv6 normalizes to IPv4. SQLite uses native binary literals as well. Exact lookup compares the indexed bytes, not a function on the column.
- `NetworkIpRegistry` provides exact `findId`, `register`, `assign` and `release`. Registration preserves first-seen and health evidence. An unknown address returns null from lookup. Unknown health is zero until a later monitoring integration. Registry membership alone does not establish health, ownership or availability.
- `network_ip_assignments` records opaque local resource type/ID, assignment and release timestamps. Resource IDs are case-sensitive printable ASCII up to 128 bytes; types are lowercase bounded identifiers. Multiple resources can share one address, and one resource can have multiple addresses. Only an identical active pair is deduplicated. A nullable active marker permits repeated historical periods; a release targets its exact assignment ID so a stale release cannot affect later reuse.
- Native unique indexes, upserts and a short local transaction maintain consistency. No application/cache lock, queue, external call, new dependency or configuration. The service is an internal persistence boundary, not a public endpoint; later callers must preserve their existing authorization and verified mutation boundaries.
- Indexes support exact address lookup, per-IP history, active associations by resource and cursor-based future listings. Never delete historical addresses; rollback removes empty tables only and refuses to discard recorded evidence. Existing schema/data and flows remain untouched.
- Acceptance: SQLite feature suite, PHPStan, Pint, and the same feature suite plus existing migrations on disposable MySQL in PR CI. CI must pass before merge; no live provider call, data import or production validation is implied.

## IP-02 — capture and advisory lookup

- The existing root-only ready-Node registration, edit and setup/replacement screens warn about an exact previously recorded IP, on the same screen and with the same buttons. Rich and fallback confirmation texts include the advisory where applicable. Lookup is read-only and fail-soft; it never reserves or blocks a historical IP. Existing actual endpoint conflict validation remains unchanged.
- Capture an accepted create receipt with verified Node UUID, an edit response explicitly confirming its address, independently verified NW-05 Node changes and GET reconciliation, and verified ARI-03 Cloud/Node steps or independently observed manual Cloud review. No extra remote calls, provider writes, locks, scheduler or migrations. Uncertain writes are not recorded as successful. A Cloud-assigned IP is discovered after the paid action; the duplicate warning applies to operator input, not a pre-selection of that unknown IP.
- The registry itself has no Provider dependency. `node_management` and `server_primary` are single-address association roles; server identifiers are namespaced opaque strings. A new confirmed primary ends prior active associations for that resource/role alone. Other resources may share an IP. A confirmed hostname edit ends the literal association without resolving DNS. Preserve known previous literals even if not previously registered; do not fabricate prior assignment dates. Capture timestamps reflect local observation, not historical allocation time.
- Capture and lookup failures are logged without raw IPs, provider payload or credentials and do not interrupt the existing operation. No new admission checks. No independent delete verification or initial/backfill synchronization: ACK-only delete/edit responses without verified address do not establish changed inventory. Historical/externally changed allocations may therefore be incomplete; the registry is advisory, not ownership truth.
- Test canonical lookup, shared and reused allocations, preserved history, advisory warning in existing Rich/native UI, one-shot provider call counts and uncertain reconciliation. CI and actual live acceptance are separate.

## Deferred
- IP-03: root-only list/search/history UI, cursor pagination and reuse existing monitoring evidence. No parallel monitoring or provider dependency.

No paid operations, provider writes, automatic purchasing or deletion, provider synchronization, initial inventory backfill, or deployment behavior change in IP-01.
