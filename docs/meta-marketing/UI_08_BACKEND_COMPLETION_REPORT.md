# UI-08 backend completion report

The backend now supplies date-filtered workspace totals, recommendation review and history, actual campaign-trigger history, and a separate Partner Acquisition report based on existing Program records. The existing first-party campaign, ad set and ad attribution API passed HTTP verification with its original contract. Antigravity's frontend and both applications' Partner Program business logic were left untouched.

## Completed requirements

| Requirement | Status | Result |
| --- | --- | --- |
| Workspace totals | PASS | Server-side counts and usage aggregates cover the selected reporting dates independently of page size. Owner view is the default for workspace totals. A Settings-authorized administrator can request workspace-wide totals. |
| Recommendation status and audit history | PASS | The owner of a completed analysis can accept or reject a pending recommendation, then complete or reject an accepted one. The job saves each transition, actor, UTC time and optional reason. An admin audit event records the transition. The review action has no effect on ads, budgets, payments or orders. |
| Trigger history | PASS | Reads real queued jobs and their worker outcome, plus recorded failures before queueing. A saved trigger configuration alone creates no history row. Owner isolation and the Settings gate for workspace-wide history apply. |
| Partner Acquisition | PASS | A separate registration cohort shows approvals, activations, currently active partners and first verified credited orders. The same report shows date-scoped Partner-generated revenue, refunds and contribution using the existing financial evidence. Missing costs and insufficient permissions remain explicit. |
| Partner recruitment attribution coverage | GAP | The current data supplies no consented recruitment visits or starts and no separately attributed recruitment spend. Those metrics, session-to-registration conversion and recruitment acquisition costs return unavailable. |
| Campaign attribution | PASS | The existing Phase 7 response exposes first-party orders, confirmed refunds, net revenue, website CPA and ROAS at campaign, ad set and ad levels. Meta purchases remain separate in those responses and in the Meta-only view. No KPI implementation change was needed. |

## API contracts for Antigravity

Send same-origin credentials and `Accept: application/json`. All example paths are relative to the application's base path. Responses use the existing `{success,data,message}` envelope. AI and Campaign reads require `meta.manage` and `reports.view`. POST also requires `X-CSRF-Token` and JSON `{"action":"…","data":{…}}`. A successfully applied review returns HTTP 200. Existing job submissions continue to return HTTP 202.

### Workspace and usage

- **`GET /admin/meta/ajax/ai-foundation.php?report=workspace`** accepts `scope=owner|workspace` and the existing `period` or paired inclusive `from,to`. Default scope is `owner` and default period is the last seven closed days. Maximum custom range is 90 days. Scope `workspace` requires `settings.manage`.
- `data` contains `scope,period,configuration,jobs,conversations,recommendations,usage`. Job totals have `total,by_status,by_kind,date_basis`. They count requests created in the selected window and report their current statuses. Conversation totals use creation time. Recommendation totals use the parent analysis's completion time and the current action review state. Counts are independent of the jobs list's pagination.
- `configuration` is a current snapshot with master/live-request switches, provider and model counts, and enabled-expert count. These are configuration counts. Model flags alone do not establish provider eligibility. This object and the usage totals remain restricted without Settings permission. Customer traffic or financial KPIs stay on the existing reporting routes.
- **`GET /admin/meta/ajax/ai-foundation.php?report=usage`** retains the existing 25-row ledger and requires Settings permission. Optional filters are `period` or `from,to`, `scope=owner|workspace`, `provider_id,model_id,job_id,conversation_id,feature,expert`. An omitted date filter retains the original undated query. Workspace scope remains the default for this Settings-only ledger. A conversation filter requires an owned conversation and uses owner scope.
- Request `summary=1` for totals over the full filtered ledger, with optional `group_by=provider|model|expert`. `summary` includes requests by outcome, token-report coverage, nullable input/output and complete-row token totals, priced-request count, and `cost_by_currency[]`. An amount of zero is a reported value. No reported values yields null, and `complete_token_reports` counts requests with both token counts. Costs reflect the recorded estimates, exclude unpriced entries and remain separated by currency.

### Recommendation Action Center

- **`GET /admin/meta/ajax/ai-foundation.php?report=recommendations`** accepts optional `period` or `from,to`, `status`, `job_id` and `page` (25 rows). It lists the requesting administrator's completed analysis recommendations, including existing Phase 6 and Phase 7 results. `data` provides `rows,total,period,page,page_size`. Each row contains `job_id,action_index,feature,generated_at,investigation,action,review`. `action_index` is zero-based and remains stable within the completed result. `investigation` may be null on older jobs.
- **`POST /admin/meta/ajax/ai-foundation.php`**, action `set_recommendation_status`, takes `job_id,action_index,expected_status,status`, and optional `reason` up to 400 characters. It returns `job_id,action_index,review`. Supported transitions are `pending_review → accepted|rejected` and `accepted → completed|rejected`. Completed and rejected are terminal. A repeated valid request for the current status is idempotent. A stale transition or foreign job returns HTTP 409. Only the job owner with current AI access can write, including when other administrators have Settings access.
- `review` contains `status,updated_at_utc,updated_by,history[]`. History contains `from,to,admin_id,changed_at_utc,reason`. The embedded history and status are saved together under the job row lock. The previous analysis-level `result.review_status` stays as generated. Use each action's review for the current lifecycle. Continue retrieving evidence and findings from the existing owned job detail.

### Automation history

- **`GET /admin/meta/ajax/campaign-intelligence.php?report=trigger_history`** accepts `period` or `from,to`, `trigger,status,account_id,page` and `scope=owner|workspace`. Workspace scope requires Settings permission. The filter uses the time the job was queued or the failed evaluation was recorded.
- `data` includes `period,scope,rows,total,page,page_size`. Entries contain `trigger_kind,account_id,investigation_type,source_reference,job_id,audit_id,reference_id,status,stage,error_code,error_message,attempts,created_at,started_at,finished_at`. Timestamps are UTC. `source_reference` is the triggering clock slot or underlying source event where available. Older queued jobs may have a null source reference. A failure before queueing has an audit ID, no job ID and stage `evaluation`. A queued job has no successful execution status until the worker completes it. Configured-only rules, cooldown skips and polls with no candidate are excluded.
- This feed does not calculate a future run time. The existing rule configuration still supplies clock, cooldown and sample settings. Workspace history exposes operational metadata, with job detail and evidence remaining owner-scoped.

### Separate Partner Acquisition report

- **`GET /admin/meta/ajax/finance-report.php?report=partner_acquisition`** accepts `period` or `from,to`, and optional `observation_days` (1–180, default 30). It requires Meta and Reports access plus `partners.applications.view` and `partners.orders.view`. The commission and contribution metrics require `partners.commissions.view`. Unsupported account, entity and attribution parameters are rejected. This report is business-wide and emits `objective=partner_acquisition`.
- `data.funnel` includes `registrations,approvals,activations,currently_active,first_credited_order,registration_to_activation_rate,activation_to_first_order_rate,matured_registrations,unknown_activation_count,observation_days` and source bases. Cohorts are selected by registration date. The current Program grants first access at approval, so historical activation uses the same recorded milestone. Current account status is a separate snapshot. Missing or inconsistent activation evidence stays partial. First credited orders use one verified capture per order, the existing Partner coupon/referral attribution, and the cohort's observation window. A confirmed later refund adjusts financial values without erasing the first capture.
- `data.generated_orders.metrics` uses capture dates independently of the registration cohort. It returns `verified_paid_orders,gross_captured_revenue,confirmed_refunds,net_revenue,partner_commissions,partner_reversals,contribution_before_ads,contribution_after_ads`. Historical product costs, delivery and gateway evidence, and commission reversals come from the existing finance calculations. Coverage and null values remain intact. A true zero differs from missing evidence or restricted financial access.
- `data.recruitment_attribution` marks unavailable visits, registration starts, session-to-registration rate and recruitment costs. The current Hub records operational registration and approval. It supplies no consented recruitment-visit attribution or objective-specific ad spend. Contribution after recruitment ads is therefore unavailable. Keep these measures distinct from storefront CAC, purchases, finance and ads.

### Campaign attribution

Continue using **`GET /admin/meta/ajax/kpi-report.php?report=groups&group_by=entity&level=campaign|adset|ad`** with the existing account, date, series and attribution filters. Existing per-row keys include `attributed_paid_orders,attributed_gross_paid_value,attributed_confirmed_refunds,attributed_net_revenue,website_cpa,website_gross_roas,website_net_roas`. Read `metric.state,metric.reason` and the `website_attribution` coverage before assigning a label. Use `meta_purchases` and `meta_roas` for Meta metrics and preserve a separately labelled first-party column. The Meta-only view intentionally makes website metrics unavailable. This also applies when source requirements for an individual metric fail.

## Database and migration

[1.80.0 migration](../../database/migrations/1.80.0_ui08_backend_readiness.sql) adds indexes on job creation and completion, conversation creation, and audit action/time. No new business or Partner tables are required. Review state and its history use the existing job result JSON. Pre-queue trigger failures use the existing admin audit log. The migration is included in the consolidated installer and its builder.

Run the incremental file after 1.79.0 on an approved database. The version marker advances only from the recorded predecessor. The [rollback](../../database/migrations/rollback/1.80.0_ui08_backend_readiness_rollback.sql) removes those indexes, restores the predecessor marker when applicable, and preserves all jobs, reviews, audits and Partner records. Repeating either file is safe on the verified predecessor schema.

```bash
mysql --host=HOST --user=SCHEMA_USER --password --database=APP_DATABASE \
  < database/migrations/1.80.0_ui08_backend_readiness.sql
mysql --host=HOST --user=SCHEMA_USER --password --database=APP_DATABASE \
  < database/migrations/rollback/1.80.0_ui08_backend_readiness_rollback.sql
```

## Verification

| Check | Result |
| --- | --- |
| UI-08 backend suite | PASS — 19 checks using disposable MySQL. Covers aggregation accuracy and date bounds, unknown versus zero, owner and workspace scope, recommendation transitions/audit, actual queued and pre-queue trigger history, Partner milestones, duplicated captures, verified refunds and evidence-dependent contribution. |
| Authenticated HTTP | PASS — 19 status probes plus JSON assertions for request scope, RBAC, CSRF, recommendation history and Partner reporting permissions. Existing KPI API also passed separate first-party and Meta metric assertions at all three entity levels and for the Meta-only view. |
| Database | PASS — clean import, incremental apply from 1.79.0, repeat apply, repeat rollback and retained review state. |
| Phase 1–7 regressions | PASS — 47 tracking, 39 website conversion, 46 Meta sync, 40 KPI, 41 finance, 44 AI foundation and 31 campaign intelligence checks. Mocked browser consent and tracking also passed. |
| Commerce and Partner | PASS — cart pricing, checkout idempotency, guest login, Cashfree expiry, Cashfree/Razorpay lifecycle, Smart Pricing, 39 historical-cost snapshot checks and protected existing AI. A local fixture with the actual Partner migrations passed registration and duplicate protection, approval and login, signed referral and coupon precedence, payment capture, commission/reversal and pending payout balance. The Partner report reconciled that fixture. |
| Live operation | NOT VERIFIED — deployed UI-08, production cron, external Meta and AI traffic, live Partner recruitment attribution and production data coverage. All checks used disposable MySQL and synthetic data. |

## Changed files and handoff

- Routes — `admin/meta/ajax/{ai-foundation,campaign-intelligence,finance-report}.php`.
- AI services — added `includes/meta/ai/{reviews,workspace}.php` and updated `includes/meta/ai/{load,campaign,campaign-triggers}.php`.
- Finance services — added `includes/meta/finance/partner-acquisition.php` and updated `includes/meta/finance/{reports,data}.php` to reuse the existing financial calculation for verified Partner credits.
- Database and tests — the 1.80.0 migration and rollback, `database/production/apni_tokri_production.sql`, its builder, and `scripts/test-ui08-backend-readiness.php`.
- Documentation — this report and the UI-08 backend handoff entry in `docs/meta-marketing/DEVELOPMENT_PROGRESS.md`.

Antigravity can use workspace totals for summary badges, reviews for the Action Center, and trigger history for operational display. Retain the existing Phase 6 polling and Phase 7 evidence views. Use the dedicated Partner report for its separate objective, show the server's unavailable recruitment-cost fields, and connect the existing first-party KPI metrics to the campaign rows. No frontend PHP, CSS or JavaScript files were changed. No production migrations, credentials, external API calls, commits, pushes or deployments were used.
