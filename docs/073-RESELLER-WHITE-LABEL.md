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
