# DenaGate Identity — Telegram OpenID Connect

**Status (2026-12-02):** [PR #622](https://github.com/DenaSon/skynet/pull/622) is merged to master (`fa0f00a6`); follow-up cross-tab challenge correction [#633](https://github.com/DenaSon/skynet/pull/633) and progressive CRM-only Turnstile [#634](https://github.com/DenaSon/skynet/pull/634) are merged. Actual BotFather/Runflare configuration and deployed browser authentication are separate operational evidence.
**Date:** 2026-11-28
**First consumer:** Root-only CRM at `crm.denagate.ir`

## 1. Goal and boundaries

Build one reusable Telegram OIDC connector inside the existing `Identity` module. CRM consumes it first. Future web applications may reuse the same application service and verified-identity result without implementing token validation again.

This work does not change:
- Telegram Admin or Sales Bot authentication, tokens, webhooks or Nutgram handlers.
- Reseller bot authentication or onboarding.
- DenaGate Live Mini App authentication or Telegram `initData` validation.
- Existing non-CRM web password login.
- User creation, role assignment or Telegram account linking.

No new database table or migration is required. Existing `telegram_accounts` is the authoritative link between an internal user and the numeric Telegram account ID.

## 2. Telegram OIDC contract

- Issuer: `https://oauth.telegram.org`
- Authorization endpoint: `https://oauth.telegram.org/auth`
- Token endpoint: `https://oauth.telegram.org/token`
- JWKS: `https://oauth.telegram.org/.well-known/jwks.json`
- Response type: `code`
- Scopes: `openid profile`
- PKCE: `S256`
- Client authentication: HTTP Basic using BotFather OIDC Client ID and Client Secret; the token request also includes `client_id`.
- Signing algorithm: `RS256` only. Keep the BotFather OIDC signing algorithm at its default RS256 setting.
- Telegram has no separate UserInfo endpoint; required claims are read from the verified ID token.

The Telegram profile `id` claim is the numeric Telegram account identifier used by `telegram_accounts.telegram_user_id`. OIDC `sub` is a distinct subject identifier and must not be used to match the existing Bot API account link.

Do not request `phone` or `telegram:bot_access`. The existing Bot API token is not an OIDC credential and must not be sent to the OIDC endpoints.

## 3. Shared Identity implementation

The reusable Application service:
- Creates cryptographically random `state`, `nonce` and PKCE verifier.
- Builds the Telegram authorization URL with S256 challenge.
- Exchanges the one-time authorization code server-side.
- Verifies the ID-token signature using Telegram JWKS and the pinned RS256 algorithm.
- Explicitly checks issuer, audience/authorized party, expiry, issued-at, subject and nonce.
- Returns a verified identity value containing the numeric Telegram ID and optional profile claims.

The JWKS response is cached for one hour and refreshed once when the token references an unknown key ID. The authorization transaction is held in the caller's session; no ID token, access token or authorization code is persisted. The shared flow accepts an optional expected internal user ID: CRM binds the transaction to its already-authenticated manager, while a future direct-login consumer can leave it null and resolve the account only after token verification.

The verified Telegram identity is separate from application authorization. The connector never creates users, links accounts or grants roles.

## 4. CRM consumer flow

1. User submits the existing email/password form on the CRM host.
2. The current account must be active and accepted by `SuperAdminTrust`; otherwise the session is invalidated.
3. CRM redirects to a small Telegram challenge page.
4. The user starts the OIDC Authorization Code + PKCE flow.
5. The callback validates one-time state, transaction age, session user and exact redirect URI.
6. The verified token's `id` must match the Telegram account already linked to the same internal user.
7. The current `SuperAdminTrust` check is repeated after the external redirect.
8. Identity audit records the successful second factor; the session ID is regenerated and a factor marker bound to the internal user and the exact linked Telegram ID is stored in the session. Every CRM request compares that ID with the current account link.
9. `EnsureCrmAccess` requires both trusted-root authorization and the factor marker on every CRM request, including Livewire updates.

Logout invalidates the session. A missing OIDC configuration fails closed; password-only access is not an allowed fallback on the CRM host.

## 5. Security controls

- Random 256-bit state and nonce.
- PKCE S256 with a 43-character verifier.
- One-time state consumption using an atomic cache add with a short TTL, in addition to the session transaction.
- Ten-minute authorization transaction lifetime.
- Exact callback URI comparison and session-user binding.
- Server-side code exchange with HTTP Basic authentication.
- No HTTP redirects followed for token or JWKS requests; bounded connection and request timeouts.
- Strict RS256/JWKS key selection, `kid` matching and signature verification.
- Explicit `iss`, `aud`, `azp`, `exp`, `iat`, `sub`, `nonce` and numeric Telegram `id` validation.
- Rate limits for OIDC start and callback.
- No sensitive token, code or profile data in audit records.

## 6. Dependency and persistence

- One approved runtime dependency: `firebase/php-jwt` for JWK parsing and JWT signature verification.
- Laravel HTTP Client handles network requests.
- Laravel Cache stores public JWKS and one-time state-consumption markers.
- Laravel Session stores the pending OIDC transaction and completed second-factor marker.
- Existing `identity_audit_events` records successful verification.
- No schema migration or new account table.

## 7. Deployment checklist

Before merging to `master` (which auto-deploys Production):

1. In BotFather, configure Web Login/OIDC for the existing Admin Bot.
2. Register the CRM origin and exact callback URI: `https://crm.denagate.ir/auth/telegram/callback`.
3. Keep the signing algorithm at RS256.
4. Add `TELEGRAM_OIDC_CLIENT_ID` and `TELEGRAM_OIDC_CLIENT_SECRET` to Runflare secrets. These are separate from `TELEGRAM_TOKEN`.
5. Deploy only after CI passes; then perform a real browser login and verify the persisted `telegram_oidc.verified` audit event.
6. Do not merge while credentials or the callback URI are missing. The CRM deliberately fails closed without them.

## 8. Acceptance criteria

- Trusted root: password alone cannot access CRM; password plus the linked Telegram OIDC identity can.
- Unlinked or mismatched Telegram account: denied.
- Invalid signature, unsupported algorithm, wrong issuer/audience, expired token, wrong nonce, stale/replayed state or wrong session user: denied.
- Revoked SuperAdminTrust or missing second-factor session state: next CRM/Livewire request denied.
- Non-CRM web login remains password-only and unchanged.
- Bot, reseller and Mini App authentication source/routes remain unchanged.
- PHP 8.4 tests, PHPStan, Pint, and required MySQL/Redis CI pass.
- Real Telegram acceptance is recorded separately from mocked provider tests.

## CRM browser-return recovery (2026-11-29)

The operator reported intermittent stalls on `oauth.telegram.org` after approving in Telegram. The manual authorization-code flow requires Telegram to redirect a browser tab to the registered callback; the server cannot force that external redirect. CRM retains same-tab and optional new-tab launch actions. A still-valid pending transaction (10-minute lifetime) is reused only for the same authenticated user and exact callback URI, so a second click/tab cannot overwrite the session's state, nonce or PKCE verifier. After either Telegram launch action is submitted, the challenge tab checks a same-origin, authenticated, read-only status endpoint every 3 seconds while visible, with checks paused while hidden. The same-tab path navigates away normally; if the callback completes in another tab, the original challenge tab redirects to the CRM dashboard after the shared browser session is rotated and the second factor is marked. No polling occurs on an idle challenge page. The status endpoint returns no-store and rechecks the full trusted actor and exact linked Telegram ID. The challenge page contains no explanatory copy or manual status link. This does not bypass OIDC callback, state, nonce, PKCE, account-link or second-factor checks. No schema, dependency or new authentication path is introduced.

CRM logs fixed event names for start, authenticated callback arrival, rejection category and successful verification. Callback context contains only presence booleans; provider exceptions are logged by class, never by raw exception text. The existing durable success audit is unchanged. Absence of an authenticated callback log can indicate either no browser return or an earlier middleware rejection; inspect sanitized ingress status if needed. No claim is made that this change fixes Telegram-side redirects. Real browser acceptance remains required.


## CRM login bot protection — Cloudflare Turnstile (2026-11-29)

The shared Identity password login remains unchanged on non-CRM hosts. On `crm.denagate.ir` only, Turnstile is shown after three failed password attempts for the same normalized email and IP within the ten-minute failure-counter window. The existing per-email/IP and per-IP login throttles remain unchanged. The server verifies each token through Cloudflare Siteverify before password authentication and requires success, action `crm_login`, and the exact CRM hostname from the configured allowlist. Missing configuration and upstream/validation failures fail closed. A successful password login clears the failure counter but still requires the existing Telegram OIDC second factor and `SuperAdminTrust`. No bot, Mini App, callback, schema or dependency changes. Configuration and acceptance are specified in [docs/065-CRM-LOGIN-TURNSTILE.md](065-CRM-LOGIN-TURNSTILE.md).

## 8. Public technical host login isolation (separate hardening, 2026-11-29)

- The shared human password-login endpoints `GET /login` and `POST /login` return 404 on the exact public technical host aliases `xdeploy.ir` and `www.xdeploy.ir`.
- This is route-scoped only: the technical host root and all other paths remain available.
- Admin and Sales Bot webhook routes under `/api/telegram/*/webhook` keep their existing API middleware and independent secret checks; their public URLs are unchanged.
- CRM password login and Telegram OIDC remain available on `crm.denagate.ir`. Other non-technical web login hosts are unchanged.
- DenaGate Live remains isolated to `live.denagate.ir`; its Telegram Mini App authentication and session behavior are unchanged.
- No changes are made to `APP_URL`, DNS, bot credentials, webhook registration, global middleware, queues, scheduler or Provider integrations.

