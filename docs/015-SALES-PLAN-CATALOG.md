# F11-B1.1 — Dynamic Sales Plan Catalog

**Status:** **Merged** in [PR #37](https://github.com/DenaSon/skynet/pull/37), SHA `c3d52c81c45eb641efd1f744eecd58d98ab5790f`, PHP 8.4/8.5 [CI 38243565483](https://github.com/DenaSon/skynet/actions/runs/38243565483) green. Internal-only; NOT purchasable until B1.2 pricing and B1.3 provider binding.

## Schema and ownership

Sales owns `sales_plans`, `sales_plan_confirmations`, `sales_plan_audits`. The existing `sales_products` / `sales_product_rates`, F09 quotes and checkout are deliberately unchanged. Nullable `sales_orders.plan_id` is reserved for future price-snapshot-backed orders, with RESTRICT on plan deletion.

A plan is either a fixed `preset` or a reseller-only `builder`; kinds are `volume`, `time` (unlimited volume) and `hybrid`. Fixed presets have exact duration and, for finite volume plans, exact GB; a builder has no fixed duration/volume but defines min/max. Time-based plans store NULL for traffic, never an implicit provider sentinel. All plan durations are bounded 1–365 days and new finite-volume plan definitions between 1 and 1000 GB. Existing plan/order snapshots are not rewritten by this rule. Status transitions are `draft`, `active`, `inactive`, `archived`; each plan has audience `public`, `reseller` or `both`, featured and display order.

## Secure Application operations

`ManagePlans` provides `create`, `update`, `all`, `find`, `requestChange` and `confirmChange`. Every operation freshly checks Identity's allowlisted active and Telegram-linked Super Admin; ordinary admin/reseller roles have no administrative authority. Create starts in draft; edit requires the current monotonic plan revision. Activate/deactivate/archive/delete require an actor-bound, random single-use 3-minute confirmation stored hashed in SQL, and current DB state/revision rechecks in one transaction. Sold plans cannot be hard deleted (Sales orders restrictive FK), archived plans cannot be edited/reactivated, and all mutations retain a root/plan/revision audit entry.

`ListVisiblePlans` checks buyer's current active account and role: normal buyers see active public/both, resellers see active public/reseller/both. Parent products must be active. This is a read-only catalog preview, NOT a permitted priced checkout. A fabricated plan ID does not grant access.

## Release boundaries and handoff

- B1.2: one plan pricing/quote engine, role-aware pricing, immutable order snapshot and live revalidation.
- B1.3: approved plan-to-Internal-Squad mapping, bytes/expiry conversion; only mock provider inspection.
- B1.4–B1.6: Super Admin Telegram management, public three-preset UX, reseller builder.
- No seeded speculative prices, provider UUIDs, direct financial writes, live Remnawave provisioning or Telegram checkout edits in B1.1. Existing payment/provider feature flags remain OFF. PHP 8.4/8.5 CI is required. Real bank, BotFather and provider E2E remain out of scope.

## F11-B1.2 — Pricing extension

The B1.1 plan catalog and active parent product still govern visibility. Managed plans have one `sales_plan_prices` row (fixed preset or formula). Super Admin configures draft rules via `ManagePlanPricing`; publishing or disabling an active tariff requires one-use hashed root confirmation. Reconfiguration of an active tariff immediately makes that tariff a draft until it is deliberately republished. Plan edits invalidate any previously published price through `configured_plan_revision`.

Buyer-facing price previews use `CalculatePlanQuote` and `RevalidatePlanQuote` only. They cannot create a pending-payment order before B1.3 mappings and the later explicit, owner-bound checkout Action. Legacy F09 remains operational in code with separate pricing; no combined discount, automatic migration or seeded prices. See `docs/016-SALES-PLAN-PRICING.md`.
