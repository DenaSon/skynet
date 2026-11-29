# CRM Login — Cloudflare Turnstile

**Date:** 2026-11-29  
**Scope:** First-factor password login on `crm.denagate.ir` only.

## Behavior

- Reuse the existing Identity login route, request validation, session guard and login rate limiter.
- Keep the existing `identity-login` limits unchanged: 5 requests/minute per normalized email + IP and 30 requests/minute per IP.
- Count only failed password attempts for the same normalized email + IP. After 3 failures in the 10-minute counter window, render the existing Cloudflare Turnstile widget on the CRM login form.
- The widget uses action `crm_login`. Server-side Siteverify runs before password authentication and requires `success === true`, the exact action and the exact request hostname. The hostname must also be present in `TURNSTILE_HOSTNAMES`.
- Missing configuration, a Siteverify error/timeout, invalid token, action mismatch or hostname mismatch fails closed. A valid Turnstile token is single-use; a normal form navigation renders a fresh widget after a failed password attempt.
- A successful password authentication clears the failed-password counter. CRM still requires the existing linked Telegram OIDC second factor and `SuperAdminTrust`.
- Other web login hosts, Telegram OIDC callback, bots and Mini App are unchanged.

## Configuration

- `TURNSTILE_SITE_KEY`: public site key; may be exposed to the browser.
- `TURNSTILE_SECRET`: private key; configure only as a protected Runflare Secret. Never commit it, put it in GitHub, or send it in chat.
- `TURNSTILE_HOSTNAMES`: comma-separated exact host allowlist. Production value: `crm.denagate.ir`. Do not add `localhost` or `127.0.0.1` to the Production backend allowlist.
- The Cloudflare widget's allowed domains should include `crm.denagate.ir`, `localhost` and `127.0.0.1`. Local hostnames are only for local development; production Siteverify accepts only the CRM hostname.

## Acceptance

- No widget on initial CRM login or on non-CRM login.
- Widget appears after 3 failed credentials for the same email + IP and remains server-enforced if a client omits the widget.
- Siteverify rejects missing/invalid tokens, wrong action, wrong hostname, upstream errors and replayed tokens.
- Successful Siteverify permits only the existing password flow; it does not bypass Telegram OIDC or CRM authorization.
- No migration, new dependency, bot, Mini App or Provider change.
- Automated tests use mocked Siteverify. Real Production acceptance must use a fresh real widget token, confirm one successful login continuation, and confirm replay is rejected before declaring end-to-end complete.
