# WL-01 — reseller white-label foundation

Approved scope and acceptance: [Issue #819](https://github.com/DenaSon/skynet/issues/819).

This PR implements the provider-side foundation, with a default-unwired application action and an additive reseller mapping table. No UI, customer assignment, automatic purchase integration, bulk operation, or production switch is included. Only profile-title and support-url may be altered; unrelated remote header settings are preserved. Empty title inherits the global title; empty support URL suppresses the inherited global support header.

Pinned provider contract: Remnawave backend 3.4.4, commit `b22970cc88481a7e278b5767721672a18f8b2ada`, external-squad create/update/get commands and template-parser. The provider emits `base64:` followed by UTF-8 base64 for `rwEncodeBase64:`. The adapter uses the literal encoded value to avoid template expansion in reseller input. The external squad removal list filters inherited custom response headers before the add/override map is applied.

The transport is not authorization. Do not expose it directly to a presenter. Source tests are simulated; no real provider write, deployment, or client acceptance is claimed.

## Reservation and authorization

- One SQL-unique mapping per reseller and provider UUID; a generated internal name remains stable independently of title. Only the authenticated web reseller's own Live session can call the action; fresh active role and existing provider write gates are rechecked before writes.
- Reserve locally before requests; each operation has a unique reservation and blocks overlapping saves. No write retries. Independent GET verifies the mapped identity and full target header set before saving confirmed values. A GET-only reconciliation can complete an uncertain PATCH when exact expected headers match. An ambiguous create or an interrupted reservation with insufficient evidence remains blocked for operator review; do not clear or retry it blindly.
- Membership readiness is read-only: immutable reseller buyer category and fulfilled order mapping, exact provider identity, known external membership, no unrelated external squad. Assignment itself is deferred to WL-03; existing creation/renewal payloads are unchanged.
- The migration is additive. Code-only rollback leaves mappings intact; populated mapping tables must not be dropped. No provider or financial writes are triggered by deployment or migration.

Local locked Pint/PHP tests cannot be run in this execution environment (no authenticated checkout or PHP runtime). GitHub exact-head checks and later real provider acceptance remain separate gates.

## WL-02 — Sales Bot first (operator approved 2026-12-26)

WL-01 was merged in PR #820 after exact-head PHP 8.4, PHPStan, Pint and MySQL success. PHP 8.5 was skipped by the existing CI policy. Production deployment and real provider acceptance are separate.

The operator explicitly revised the order of UI delivery: **Sales Bot first**, not the Mini App. The existing reseller Home keeps its other actions and replaces Reports with Settings in both native and Rich layouts. Settings contains Reports and Reseller Settings. Existing Reports callbacks, command and old reply labels remain routable. The private reseller screen shows the two approved fields only; edit or reset, preview, confirm once, and refresh verified status. An explicit `-` clears a field. Authorize fresh linked Telegram identity and reseller role; never trust a callback actor/UUID. Short-lived actor-bound drafts are cleared on navigation; the confirmed write uses the existing asynchronous database/Redis Provider queue, encrypted payload, one attempt, current role/write-gate checks, and a persisted-settings version check under lock. No provider operation occurs merely from opening the menu. Missing mapping/migration/provider configuration fails closed; no migration is introduced by WL-02.

This PR does not assign existing or new subscriptions, modify other provider headers, change purchase/renewal, expose Admin routes, or implement the Mini App. Real provider behavior and Telegram UI acceptance remain operator verification steps. The existing WL-01 write gate applies; deploy the additive WL-01 migration before using the form. Unknown provider results are not retried. WL-03 assignment and later Mini App UI remain separately approved scopes.

### WL-02 follow-up — Telegram username input

The Sales Bot support-link edit accepts a plain Telegram username without `@` (5–32 ASCII letters, digits or underscores, starting with a letter), builds `https://t.me/<username>` internally, and previews the full clickable link in Rich and native HTML. `-` still clears the field. Existing saved HTTPS URLs are preserved, including during title-only edits; the shared action, provider contract and subscription assignment scope remain unchanged. No migration or dependency is required.

## WL-03A — new paid reseller subscriptions only (approved 2026-12-26)

The pinned Remnawave 3.4.4 CREATE contract explicitly accepts optional nullable `externalSquadUuid` and passes it into the new user entity; the user response includes nullable membership. Reuse the existing paid-order fulfillment and durable CREATE operation, not a second PATCH or bulk endpoint. Choose solely from immutable reseller purchase owner/category, a ready configured one-to-one mapping, independently verified remote name/UUID and matching branding headers, and recheck the local mapping after GET. Direct purchases, absent/reset/pending mappings and failed optional branding preflight continue through the existing neutral CREATE (omit the field); unverified configured mappings emit a safe warning with order ID and never assign an unrelated squad. This intentionally prioritizes paid-service delivery over cosmetic branding.

A configured UUID is included in the reserved, hashed payload and verified in the CREATE response and read-only reconciliation; a missing/wrong membership is uncertain and cannot complete or automatically retry. Existing neutral payloads and legacy recovery hashes are unchanged. Existing individually authorized emergency CREATE recovery retains its original UUID and verifies the owner mapping before issuing its separately gated recovery; it never chooses a newly configured squad for an old neutral intent. No modification of paid settlements, subscription identity, quota, expiry, internal squads, renewal, trials, migration, or existing service membership. Updating a reseller's existing squad still changes branding for services already attached to it.

Deferred technical debt: [WL-03B existing subscriptions #824](https://github.com/DenaSon/skynet/issues/824), [WL-04 Mini App #823](https://github.com/DenaSon/skynet/issues/823). No retroactive application or Mini App change in this PR. No live Provider writes performed in development; source tests use fake HTTP. Real new-purchase and V2Box validation remains separate.
