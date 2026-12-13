# Phase 5 implementation report

Phase 5 adds read-only marketing profitability, verified order economics, acquisition cohorts, break-even calculations and a stateless budget simulator. Financial reporting uses the existing verified capture selection, exact Meta attribution, historical Smart Pricing snapshots, confirmed refunds and Partner commission records. A small evidence table accepts reconciled per-order delivery and gateway expenses because the existing customer fees, delivery records and payment records do not carry actual merchant costs. The [financial data contract](FINANCIAL_DATA_CONTRACT.md) documents the complete formula catalogue, response shape, role requirements and evidence workflow.

## Accounting and reporting decisions

- Business totals use verified production INR storefront captures, one per order. Reports expose product subtotal, recorded discounts and their coupon/offer breakdown, actual captured value, confirmed refunds and refund-adjusted revenue. Capture reconciliation distinguishes product sales from customer-paid delivery. Subscriptions, unpaid orders and other capture populations remain outside this report.
- Historical product costs come from immutable order-item snapshots. Raw material, processing and labour, packaging and preparation amounts use the recorded basis and quantity. If the line quantity now differs from the snapshot, the cost is incomplete. Cancellations and full refunds do not imply usable stock recovery. Unallocated partial refunds reduce captured revenue and suppress profit or subsidy metrics that require a precise product/delivery allocation.
- Merchant delivery and gateway expenses use the latest authorized reconciled evidence per order. Recorded zero amounts are supported. The reports expose missing costs, unresolved Partner reviews and the known record subtotal. Net Partner commission accounts for actual ledger reversals. The payout flow is excluded as a second liability.
- Campaign, ad set, ad and account results reuse Phase 4 exact touch matching and compatibility checks. Attribution selects either the first or last eligible snapshot. Meta-reported value carries its own native currency and attribution evidence. The after-ad calculation uses the market scope's compatible spend only. Order, product, variant, delivery and segmented views show unallocated economics. Calculations measure contribution. Fixed overhead, income tax, stock recovery and overall net earnings are outside this definition.
- Acquired-customer cohorts carry entry dates, observation length, cohort size, maturity, repeat count and evidence coverage. Verified acquisition cost requires a reconciled acquisition-only designation of an exact Meta entity, series and full date range. The default acquisition cost divides compatible blended spend by first verified customers. Observed lifetime figures describe actual follow-up. The simulator has separate assumptions and outcomes.

## Manually verified examples

| Fixture | Calculation | Observed result |
| --- | --- | --- |
| One order with ₹200 product sales, ₹20 discount composed of ₹12 coupon and ₹8 offer, ₹30 delivery charged, ₹40 allocated refund and ₹100 historical product cost | Net product sales = 200 − 20 − 40. Product gross profit = net product sales − 100. | ₹140 net product sales, ₹40 product gross profit, 28.57% product gross margin |
| The same order with ₹50 actual delivery expense, ₹5 gateway fees and ₹12 commission less ₹4 reversed | Net captured revenue = 210 − 40. Contribution = 170 − 100 − 50 − 5 − 8. Net delivery subsidy = 50 − 30. | ₹7 before ads, ₹20 delivery subsidy and ₹8 net Partner commission |
| Paid cancelled order, ₹120 captured and fully refunded, ₹40 historical cost, ₹20 actual delivery expense, verified zero fees | Contribution = 0 − 40 − 20. Zero revenue has no margin denominator. | −₹60 contribution and unavailable margin |
| Partial refund with unknown allocation, missing gateway evidence, unavailable snapshot and changed quantity | Cash revenue uses the confirmed refund. Full costs, final product profit and break-even depend on missing facts. | ₹510 net cash, ₹30 known cost subtotal, unavailable product profit and break-even |
| Three verified orders, ₹490 refund-adjusted revenue, ₹117 before-ad contribution and ₹80 compatible campaign spend | After-ad contribution = 117 − 80. Margin = 37 / 490 × 100. Break-even CPA = 117 / 3. Break-even ROAS = 490 / 117. | ₹37 after ads, 7.55% margin, ₹39 break-even CPA and 4.188× break-even ROAS |
| The same report's recovery and target margin estimates | Recovery orders = ceil(80 / 39). Required revenue = 80 / (117 / 490), rounded up to paise. Maximum spend at a 10% target = 117 − 49. | 3 orders, ₹335.05 required revenue and ₹68 maximum spend for that target |
| Two acquired customers, one repeat customer, three orders in seven days, ₹60 entry-period spend | Repeat rate = 1 / 2, frequency = 3 / 2, blended CAC = 60 / 2. The second day's cumulative contribution first clears ₹60. | 50% repeats, 1.5 orders/customer, ₹30 CAC and elapsed-day-1 payback. The verified results appear when the exact acquisition scope is reconciled. |
| Simulator with 1,000 sessions, 2% conversions, ₹250 product AOV, 40% product margin, and ₹20 discount, ₹30 courier expense and ₹5 gateway fee per order. Total ad budget ₹400 and 10 assumed new customers. | 20 orders × (250 − 20). Product/merchant expenses plus ads = 3,000 + 600 + 100 + 400. | ₹4,600 revenue, ₹4,100 expenses, ₹500 contribution and ₹40 simulated acquisition cost |

The break-even methods adapt contribution-per-unit and contribution-margin formulas to recovery of the specified ad spend. [SBA break-even calculation guide](https://legacy.sba.gov/business-guide/plan-your-business/calculate-your-startup-costs/break-even-point)

## Verification

| Check | Result | Evidence |
| --- | --- | --- |
| Financial calculations, metadata/evidence, cohorts, verifying acquisition scope, break-even and simulation | PASS | 41 deterministic disposable MySQL checks in `scripts/test-marketing-finance.php` |
| Admin session, dual permission guard, CSRF, validation, reports, simulator and import HTTP denial | PASS | Local HTTP probes and CLI dry-run, import and replay with disposable data |
| Fresh install, Phase 4 schema upgrade and repeated expense schema application | PASS | Isolated MySQL imports used both the current consolidated installer and the incremental migration |
| Phase 1 browser/Pixel/CAPI | PASS | 47 PHP tracking assertions and mocked browser suite |
| Phase 2 attribution and conversion | PASS | 39 site conversion checks |
| Phase 3 local Meta sync | PASS | 46 assertions with mocked transport |
| Phase 4 KPI formulas and attribution | PASS | 40 assertions after sharing the capture classification query |
| Checkout and payments | PASS | Cart price validation, checkout idempotency, guest-to-login checkout, Cashfree expiry and shared Cashfree/Razorpay lifecycle |
| Partner Program and reversals | PASS | Tagged referral and coupon precedence, real local commission calculation, verified refund completion, ledger reversal, and financial contribution updated once |
| Smart Pricing and historical snapshots | PASS | Pricing calculator and 39 snapshot/override checks, including a raw-material rate hike |
| Existing AI support | PASS | Existing provider-double protection suite |
| Actual gateway/courier financial files, private acquisition designations and live Meta | NOT VERIFIED | Local uses reconciled synthetic evidence; deployment data and authorization are required |
| Production latency, dashboard integration and physical Android WebView | NOT VERIFIED | The protected endpoints, storefront/checkout code paths and reports were exercised locally. |

The local suites above had no unresolved FAIL results.

## Deliverables and deployment

- Backend calculations and evidence access in `includes/meta/finance/`; protected `admin/meta/ajax/finance-report.php`; CLI `scripts/import-marketing-expense-evidence.php`. Antigravity can use the [financial data contract](FINANCIAL_DATA_CONTRACT.md) for the premium presentation.
- Minimal Phase 4 reuse changes in `includes/meta/kpi/website.php` and `includes/meta/kpi/reports.php`. Existing Phase 4 reports continue to use the same attribution and compatibility rules.
- [1.77.0 migration](../../database/migrations/1.77.0_marketing_financial_evidence.sql), consolidated SQL and its build sequence. Fresh installs now include the already-existing [1.73.0 Smart Pricing snapshot schema](../../database/migrations/1.73.0_order_item_cost_snapshots.sql). No snapshot values were backfilled or rewritten.
- New financial fixture suite, formula contract and this report. Updated Marketing Intelligence progress, requirement, architecture, test and AI workflow documentation.

Apply the additive evidence migration on an approved deployment after confirming the Phase 3 schema and existing snapshot table. If the installed system is missing the 1.73.0 snapshot table, apply that existing migration separately. For an operational rollback, stop Phase 5 expense imports and remove the Phase 5 routes in the prior application release. Retain the evidence and historical snapshot tables for audit and later reactivation. There is no Phase 5 cron job. Production data and live provider operations were out of scope.

## Production verification

1. Back up the intended database and verify the installation has the previous Marketing Intelligence schemas and historical snapshot table. Apply the evidence migration only through the approved deployment process.
2. Confirm the dual role requirement on the financial endpoint. Verify that the reporting UI surfaces missing components, qualified attribution, and unavailable advertising when the scope is incompatible.
3. Reconcile a closed-day sample against known captures, refunds, stored discounts, delivery fees and Partner obligations. Compare the historical snapshot to the order cost view. Check a refund with no product allocation and a separate explicit zero expense.
4. Export actual courier and gateway order totals from authorized records. Validate the private file with the CLI, then apply an approved sample. Verify line-level coverage without exposing source documents in the dashboard. Configure acquisition-only scope evidence only after reconciliation.
5. Compare the synchronized spend on a closed day at the exact account/entity, timezone and currency. Check a small order, high delivery expense, free-delivery eligibility, and acquisition cohorts with and without mature follow-up. Evaluate query latency using representative 7- and 90-day scopes before broad access.

Use the read-only calculations as evidence in a later Claude phase. Preserve cost coverage, settlement provenance, observed horizon and model assumptions as the tools expand.
