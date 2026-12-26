# WL-01 — reseller white-label foundation

Approved scope and acceptance: [Issue #819](https://github.com/DenaSon/skynet/issues/819).

This draft starts the provider-side foundation. No UI, customer assignment, automatic purchase integration, bulk operation, or production switch is included. Only profile-title and support-url may be altered; unrelated remote header settings are preserved. Empty title inherits the global title; empty support URL suppresses the inherited global support header.

Pinned provider contract: Remnawave backend 3.4.4, commit `b22970cc88481a7e278b5767721672a18f8b2ada`, external-squad create/update/get commands and template-parser. The provider emits `base64:` followed by UTF-8 base64 for `rwEncodeBase64:`. The adapter uses the literal encoded value to avoid template expansion in reseller input. The external squad removal list filters inherited custom response headers before the add/override map is applied.

The transport is not authorization. Do not expose it directly to a presenter. Source tests are simulated; no real provider write, deployment, or client acceptance is claimed.
