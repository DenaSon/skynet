# Network IP registry — IP-01 → IP-03

**Operator-approved scope (2026-12-03):** provider-independent IP registry, non-blocking duplicate warning, efficient indexed search and automatic capture in existing flows. Only IP-01 is authorized for implementation in this PR. No new UI or provider integration.

## IP-01 — local persistence foundation

- Store one canonical IPv4 (4 bytes) or IPv6 (16 bytes) per address in `network_ips.address` using indexed VARBINARY(16) on MySQL; IPv4-mapped IPv6 normalizes to IPv4. SQLite uses native binary literals as well. Exact lookup compares the indexed bytes, not a function on the column.
- `NetworkIpRegistry` provides exact `findId`, `register`, `assign` and `release`. Registration preserves first-seen and health evidence. An unknown address returns null from lookup. Unknown health is zero until a later monitoring integration. Registry membership alone does not establish health, ownership or availability.
- `network_ip_assignments` records opaque local resource type/ID, assignment and release timestamps. Resource IDs are case-sensitive printable ASCII up to 128 bytes; types are lowercase bounded identifiers. Multiple resources can share one address, and one resource can have multiple addresses. Only an identical active pair is deduplicated. A nullable active marker permits repeated historical periods; a release targets its exact assignment ID so a stale release cannot affect later reuse.
- Native unique indexes, upserts and a short local transaction maintain consistency. No application/cache lock, queue, external call, new dependency or configuration. The service is an internal persistence boundary, not a public endpoint; later callers must preserve their existing authorization and verified mutation boundaries.
- Indexes support exact address lookup, per-IP history, active associations by resource and cursor-based future listings. Never delete historical addresses; rollback removes empty tables only and refuses to discard recorded evidence. Existing schema/data and flows remain untouched.
- Acceptance: SQLite feature suite, PHPStan, Pint, and the same feature suite plus existing migrations on disposable MySQL in PR CI. CI must pass before merge; no live provider call, data import or production validation is implied.

## Deferred

- IP-02: record addresses and confirmed assignments/releases within existing node management flows; report prior sightings on the existing screen without blocking, extra confirmation or new wizard. Preserve actual target-conflict safeguards. Do not treat historical presence as an active allocation.
- IP-03: root-only list/search/history UI, cursor pagination and reuse existing monitoring evidence. No parallel monitoring or provider dependency.

No paid operations, provider writes, automatic purchasing or deletion, provider synchronization, initial inventory backfill, or deployment behavior change in IP-01.
