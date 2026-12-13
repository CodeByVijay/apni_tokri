# Phase 7 implementation report

The Advanced AI Campaign Decision & Investigation Intelligence backend is implemented. The complete [assignment](PHASE_7_REQUIREMENTS.md) was saved before implementation. Phase 7 extends existing reports and AI runtime with a secured campaign endpoint. It leaves Phase 1–6 behavior, Antigravity's UI-08 files, and both applications' Partner code intact.

## Entity website attribution

Grouped Meta base KPI reports now attach verified website orders, captured gross revenue, confirmed refunds, net revenue, website CPA and gross/net ROAS, new/returning customers, and reporting coverage to published campaign, ad set and advertisement rows. These metrics are distinct from Meta's own conversion reports. The same Phase 2 captured-order source and exact Phase 4 hierarchy matching are used for grouped and exact reports. Each verified order is counted once per matched level, including if there are repeat gateway records. An exact child can identify its stored ancestors. Missing, malformed and conflicting identifiers cannot identify another entity. Account coverage, attribution basis, metric freshness, compatible period/currency state and true zeros are exposed. First-party totals may remain partial due to unobserved attribution. No allocation is made to audience or placement dimensions. [KPI contract](KPI_DATA_CONTRACT.md#phase-7-base-entity-attribution)

## Campaign investigations and root causes

The investigation catalogue routes account and exact entity reviews, comparisons, rankings, prior period investigations and contextual follow-ups to the existing Phase 6 job workflow. Root cause playbooks cover funnel progression, ad delivery, creative/targeting hypotheses, checkout/payment, serviceability, availability, order economics, refunds and repeat activity. The scoped evidence tool reads exact periods and verified source data only when needed. Expert stages can request more approved tools. Deeper jobs can include a critical reviewer and final strategist. Hypotheses carry supporting evidence, counter-evidence where available, missing information and a validation step. Candidate ranking is paginated and states the evaluated sample, especially when an account has more rows than the job examined. [Investigation workflows](AI_INVESTIGATION_WORKFLOWS.md)

The discrepancy workflow brings together separate Meta and website attribution populations, stored ad set windows where available, timezone and period compatibility, coverage, payment captures, refunds and local tracking health. Server acceptance and browser claims are local evidence. Vendor attribution accuracy, delivery, and actual deduplication remain unverified. Different totals alone cannot authorize a spend recommendation.

## Recommendations and safeguards

Phase 5 remains authoritative for historical costs, contribution, break-even, delivery subsidies, gateway charges and Partner commissions. PHP verifies structured supporting metrics against scoped evidence, attaches measured values and applies configurable sample, coverage, freshness, maturity, entity status and financial gates before publishing spend recommendations. Missing cost or conversion evidence can turn a spending proposal into a request for more data. Historical financial impact is nullable, and does not forecast net profit or improvement percentages. All actions are manual.

The backend stores the investigation scope, dates, actual experts/routes, supporting evidence, hypotheses, recommendations, limitations, freshness and a pending review status in the existing owner-scoped job result. The Phase 6 API still provides jobs, cancellation, polling and conversations. The separate campaign endpoint validates the contextual action, dates, account, entity IDs and server metric. It ignores any supplied metric value. It reuses RBAC/CSRF, encrypted provider routing, capability verification, quotas and tool allowlisting.

## Proactive investigations

Nine opt-in trigger types cover successful sync, new campaigns, significant changes, negative contribution, tracking deterioration, financial evidence deterioration, and morning/evening/weekly reviews. The AI worker evaluates local source signals under the existing worker lock. It uses configurable periods, minimum samples, thresholds and cooldowns with durable event fingerprints. It checks permissions again and disarmed rules stop queued work. The Meta sync worker and regular dashboard traffic make no AI calls. The existing approved CLI command remains:

```cron
* * * * * /usr/bin/php /var/www/html/veggie_tokri/cron/process_marketing_ai.php
```

## Database and rollback

[1.79.0](../../database/migrations/1.79.0_campaign_investigation_observations.sql) records first observed UTC time for newly inserted Meta entities. Existing rows remain unknown and the new-campaign trigger waits for a successful sync. The migration is included in the consolidated installer. Run it only on an approved environment. The [operational rollback](../../database/migrations/rollback/1.79.0_campaign_investigation_observations_rollback.sql) disables campaign automation and cancels open Phase 7 investigations while retaining completed results, observations and Phase 6 jobs. Stop the AI worker before running rollback.

## Verification

| Area | Status | Coverage |
| --- | --- | --- |
| Phase 7 backend | PASS | 31 automated checks in disposable MySQL with mock AI. Includes grouped campaign/ad set/ad attribution, refund-adjusted metrics, missing/invalid IDs, scope compatibility, scoped comparisons and rankings, formal recommendations, unsafe spending gates, iterative experts and denied tool calls, invalid provider output, ownership and all nine trigger types. |
| Admin endpoint | PASS | Local HTTP probes exercised authentication, permissions, CSRF, malformed input, queuing, owner isolation and CLI-only worker denial over HTTP. |
| Schema | PASS | Clean import, incremental migration, repeat migration, UTC first observation, unknown legacy time and scoped rollback verified in disposable MySQL. |
| Phase 1–6 | PASS | 47 tracking, 39 conversion, 46 synchronization, 40 KPI, 41 finance and 44 AI checks. Mocked browser consent and tag checks also passed. |
| Existing commerce and AI | PASS | Cart prices, checkout idempotency, guest login, Cashfree expiry, Cashfree/Razorpay lifecycle, Smart Pricing calculations, 39 historical cost-snapshot checks and protected storefront AI. |
| Existing Partner Program | PASS | Real local registration and duplicate prevention, approval, login, tagged referral and coupon precedence, captured payment and commission, refund/reversal, and pending payout balance. |
| Live vendors, deployed cron, physical device, UI-08, and Partner payouts in production | NOT VERIFIED | No production migration, advertisement actions, deployment or live provider/Meta requests were performed. |

No unresolved local failures remain.

## Frontend handoff and file inventory

- [Campaign intelligence API and recommendation contract](AI_CAMPAIGN_INTELLIGENCE_CONTRACT.md)
- [Investigation playbooks and evidence](AI_INVESTIGATION_WORKFLOWS.md)
- [Existing AI job contract with Phase 7 extension](AI_WORKFLOW_CONTRACT.md)
- [Phase 7 tool and grouped KPI additions](AI_TOOL_REGISTRY.md)

New backend files are `admin/meta/ajax/campaign-intelligence.php`, `includes/meta/ai/campaign.php`, `campaign-evidence.php`, `campaign-decisions.php`, and `campaign-triggers.php` within that directory, the migration and rollback above, and `scripts/test-marketing-campaign-intelligence.php`. Updates extend `includes/meta/kpi/{website,reports}.php`, `includes/meta/ai/{load,worker,jobs,safety,http,tools}.php`, the consolidated SQL and its builder, database documentation and the linked contracts, requirements, progress and test documents. UI-08 presentation files were left untouched.

## Remaining limits and Phase 8

Website attribution uses stored URL evidence and cannot establish platform-level causal lift. Entity group rows come from published Meta data. Independent site and financial diagnostics sometimes have only shopwide coverage. Paged rankings, unreported reach, absent learning status, incomplete role-specific campaign data and vendor-capability variations are disclosed through scope and report states. Automated rules use one account configuration per trigger, application-local clock settings, and the existing worker. AI tool and planning outputs depend on the configured vendor and need authorized live validation.

The [Partner Acquisition scope addition](PARTNER_ACQUISITION_REQUIREMENTS.md) now defines a separate objective from storefront customer acquisition. Phase 8 should implement objective configuration and consented Partner Hub lifecycle attribution first. Later phases should implement Partner-only funnels and economics, recruitment investigations and advisory planning. The implementation of Partner measurement, administrator expense evidence uploads, and the complete Action Center remains pending. Phase 8 was not started.
