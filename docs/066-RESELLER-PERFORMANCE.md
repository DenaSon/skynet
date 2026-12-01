# Reseller performance — approved incremental plan (2026-12-01)

Baseline: master `fa793c3`, Laravel 13.44.1 and Livewire 4.4.10. Preserve all existing financial, ownership, role, idempotency and Provider safeguards. No new dependencies, parallel subsystem or speculative schema. Each phase has an independent PR, review and CI; actual deployment and measured performance are separate evidence.

| Phase | Scope |
| --- | --- |
| PERF-01 | Privacy-safe timing and query counts; establish baseline |
| PERF-02 | Wallet read paths and home |
| PERF-03 | Batch customer/service search reads |
| PERF-04 | Temporary Redis state and callback responsiveness |
| PERF-05 | Repeated catalog/quote reads |
| PERF-06 | Bounded concurrent read-only Provider health checks |
| PERF-07 | Duplicate renewal preparation within one operation |
| PERF-08 | Report queries and evidence-based indexes |

## PERF-01

Use existing Live instrumentation (`DENAGATE_LIVE_PERFORMANCE_ENABLED=true`) and add opt-in Sales instrumentation (`TELEGRAM_SALES_PERFORMANCE_ENABLED=true`). Both default off; enable temporarily through existing deployment configuration and refresh cached configuration. No migration, Provider request, queue, UI or financial change. Sales metrics are logged once per claimed update (including failures); rejected/duplicate/busy updates are excluded. Timer begins after receipt claim and includes handler, contact bookkeeping and receipt completion; it excludes authentication, claim and network ingress. Database counts include queries executed during that interval, not Redis or HTTP counts. Fixed area categories include wallet, home, catalog, builder, checkout, payment, topup, services, customer search, service health, renewal and reports. Unknown/free-text updates use a generic category. No raw text, SQL, bindings, tokens, IDs, user roles or callback arguments are retained. The Sales metrics cover both members and resellers; area is not proof of role.

Collect existing log events `denagate_sales.performance` and `denagate_live.performance` during representative real usage. Compare per-area sample counts, median/p95 server time, query count and database time under comparable workload. Record failures separately. For Live use the existing action and response size metrics. Do not equate server time with end-to-end Telegram latency or infer Provider/Redis timing from the residual. Turn off diagnostics after the baseline and repeat with the same settings after each optimization. Do not log or export raw customer data. No claim of speedup before real measurements.

Acceptance: tests for opt-in, rejected and duplicate updates, failure cleanup, bounded categories and diagnostic sink failure; existing Live and webhook regression suites remain green. Source tests are not a production benchmark. Real baseline pending.
