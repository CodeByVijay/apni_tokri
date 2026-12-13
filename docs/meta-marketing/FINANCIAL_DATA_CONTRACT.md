# Marketing financial data contract

Use `/admin/meta/ajax/finance-report.php` with the application base URL, an authenticated admin session, and both `meta.manage` and `reports.view`. Requests use `Accept: application/json`. All report reads use local data. The simulation uses a CSRF-protected JSON POST and returns calculated assumptions without saving them. PHP and SQL own the calculation rules.

| Operation | Method | Main payload |
| --- | --- | --- |
| `report=definitions` | GET | `definitions` keyed by metric ID with `unit`, `source` and `formula` |
| `report=overview` (default) | GET | `current`, `previous`, `comparison`, `periods`, `scope`, `meta_scope`, `attribution_basis`, `freshness_utc` |
| `report=quality` | GET | The same scope and periods plus the `current` and `previous` coverage objects |
| `report=groups` | GET | `groups.group_by`, `page`, `page_size`, `rows[]` keyed by `group_key`. Each row includes `metrics`, `sample` and `quality`. An empty result uses `rows: []`. |
| `report=order` | GET | `current` economics, nullable `order`, paginated `items[]`. Requires `order_id` and a period containing that order's capture day. |
| `report=cohort` | GET | `cohort.entry_from`, `entry_to`, `observation_days`, `as_of_utc`, `customers`, `matured_customers`, `repeat_customers`, `observed_orders`, `metrics`, `cost_quality` and `acquisition_spend` |
| `report=simulate` | POST | `kind=simulation`, `currency=INR`, `basis=administrator_assumptions` and calculated `scenarios` |

Success uses the application envelope `{success:true,data:{…},message:""}`. Existing admin guards return 401 or 403. POST needs the session token in `X-CSRF-Token`. Errors use `{success:false,error:{code,message}}`. Status codes include 405 `method_not_allowed`, 413 `input_too_large`, 422 `invalid_filter`, and 503 `schema_unavailable` or `report_unavailable`. Valid queries with incomplete finance data return 200 with explicit metric states.

## Scope, dates and pagination

- Use the Phase 4 periods `today`, `yesterday`, `last_7_days`, `last_14_days`, `last_30_days`, `current_month`, `previous_month`, or `custom` with inclusive `from` and `to`. Dates use the application's timezone and Phase 4 capture date boundaries. Date ranges have a 90-day limit. The report compares the preceding equal-length period, except the previous-month preset uses the preceding calendar month. Local current-day facts stop at the query cutoff. [KPI date and comparison contract](KPI_DATA_CONTRACT.md#date-and-scope-filters)
- `scope=business` selects one verified production INR Cashfree or Razorpay storefront capture per order. This includes applicable paid cancelled and refunded orders. It excludes subscription-order streams, unpaid orders, sandbox and simulation records, and assisted/offline transactions outside that verified storefront definition. `scope=meta` or a supplied `account_id` selects one Meta account and one reporting series. At campaign, ad set or ad level select one exact entity using `entity_id` or the corresponding Phase 4 identifier. Use `series_key` from the Meta series endpoint if selecting history. Meta spend is available only for verified compatible, closed, complete days in INR with aligned local day boundaries. Incomplete or stale sync is surfaced. [Meta data contract](META_DATA_CONTRACT.md)
- `attribution_view=primary|first_touch|last_touch`. Primary uses last eligible non-direct. The Meta view reuses verified website capture matching with paid URL evidence and exact, consistent entity IDs. The website-reported and Meta-reported purchase values remain separate. Optional vendor value is exposed at `quality.advertising.meta_reported_purchase_value` with native currency, attribution and timezone.
- Optional `order_id`, `zone_id` and `customer_type=new|returning` filter verified captures. They remove the compatible all-orders marketing denominator, so ad spend is unavailable on filtered orders. Grouping by customer type separates the order's first capture from repeat captures. The overview's distinct customer counts treat a customer with both events as new for that period. Cohorts reject these order-level filters.
- `group_by=date|order|product|variant|customer_type|zone|distance|delivery_charge|basket|basket_size`. Product and variant rows can be filtered by `product_id` and variant rows by `variant_id`. Item views allocate recorded product discounts by line value and expose product economics. They have no order-level delivery, gateway, commission or ad allocations. Date group rows show dates with qualifying paid orders and before-ad economics. For full daily market spend and after-ad contribution, use `overview` with a single custom day. For market groups, select the exact campaign, ad set or ad as the report scope. Groups sort by descending key. `page` and `page_size` are integers from 1 to 100, defaults 1 and 25.
- Zone rows expose `current_zone_policy` when a delivery zone exists. It contains current name, active status, minimum order amount, customer fee and free-delivery threshold. This is current configuration only. Order rows can expose the stored quoted distance and free-delivery threshold. `distance` uses order snapshot kilometers. `basket` uses net product sales before refunds in INR. Optional `band_width` sets positive bin width in those units. `basket_size` uses total units. `delivery_charge` groups recorded zero charge and charged deliveries. Use the [Phase 4 delivery data](KPI_DATA_CONTRACT.md) for quote and serviceability behavior, including attempts that never paid.

## Evidence and quality

`current.metrics` and `previous.metrics` map identifiers to `{value,state,reason,coverage,is_zero,unit,source,formula}`. Currency is INR for historical financial amounts. Counts, percentages, multiples and days use the definition's unit. Source periods and attribution are inherited from the report scope. Order counts in `sample` include known customers, item lines, snapshots found, costed lines, quantity mismatches, paid cancellations, refunds and unresolved Partner review. For direct totals, `coverage` includes `observations`, `covered`, and a nullable `known_sum`. Use this to tell a partial subtotal from a full amount. A zero recorded expense is an actual zero. Missing evidence is unavailable. `known_product_cost` is specifically the subtotal of recorded line costs where available.

- `available` and `actual_zero` indicate supported data. `unavailable` indicates missing facts or an invalid denominator. `partial_data` means partial evidence, consent coverage or unfinished cohort follow-up. `stale_data`, `sync_pending`, `incompatible_scope` and related advertising states follow Phase 4 coverage. Ad-derived ratios inherit spend quality when calculated. An amount can be zero and still carry a qualified scope through `is_zero`.
- `quality.sources` reports presence of expense, historical snapshot and Partner schemas. `quality.missing_components` lists missing product or variable costs. `expense_freshness_utc` is the latest imported evidence timestamp in the result. Local query freshness and Meta publication freshness are separate. Historical reports use capture dates and current cumulative refund, expense and reversal evidence as of query time. They are not point-in-time copies of what an administrator saw on the historical date.
- Existing delivery quotes, customer-paid delivery fees, checkout settings, gateway estimates and subscription planning costs do not provide actual merchant expense evidence. The expense read model uses imported, reconciled order totals. When the expense evidence is absent, contribution and related break-even calculations remain unavailable. There is no assumption that a refunded item was recovered or returned to saleable stock.
- Reconcile a capture to stored product, discounts and delivery amounts before using component-level profit. A confirmed refund linked to an item request is a product allocation only with verified completion, matching payment/order, and an amount within the known captured refund and original net line value. Unallocated partial refunds reduce captured revenue but leave final product-only profit and retained delivery unavailable. A full reconciled refund reverses all captured product and delivery revenue and preserves historical cost. Item refund allocations are shown separately from the unallocated portion of the cash refund.
- Partner commissions use recorded net obligations including pending amounts, less actual ledger reversals. A cancelled commission contributes zero. Partner review or an attribution with no ledger row is incomplete. An installed Partner implementation can establish a zero cost for an order with no Partner attribution or ledger. A missing optional Partner ledger is surfaced as unavailable. Payouts are excluded as a second expense.
- For comparisons, `current`, `previous`, `absolute_change`, `percent_change` and `state` follow the Phase 4 rules. A prior zero has no percentage change. Coverage, scope and sample counts travel with the underlying periods.

## Financial formulas

`report=definitions` supplies the full machine-readable catalogue. For break-even analysis, the selected ad budget is the cost the current variable contribution must recover. This is a marketing recovery calculation for the observed mix. [SBA break-even formulas](https://legacy.sba.gov/business-guide/plan-your-business/calculate-your-startup-costs/break-even-point)

| Metric | Formula |
| --- | --- |
| Gross product sales, discounts, and net product before refunds | Recorded order subtotal (or recorded line sales in item views). Subtract recorded order discount once. Coupon/offer are explanatory components. Actual line sales already reflect the selling price used in checkout. |
| Item discounts | Allocate the total proportionally to original line sales, using paise-rounded cumulative shares in stable order-item order so the allocated cents sum to the recorded discount. |
| Verified capture, confirmed refund, refund-adjusted revenue | First qualifying capture amount minus cumulative confirmed refunds on that payment. Capture includes charged delivery after discounts and any tax already embedded in the recorded amount. The app does not have a separate tax ledger in this view. |
| Allocated product refunds, unallocated refunds, net product sales | Confirmed product allocations, and confirmed cash refunds less those allocations. Final net product sales are discounted product sales less allocated refunds when the breakdown is reconciled. A full reconciled refund makes net product sales zero. |
| Product historical, known subtotal, and cost components | Use immutable snapshot total per line at matching quantity, and sum raw material, processing/labour, packaging, preparation and other stored amounts per pack × snapshot quantity. Missing quantities or amounts suppress complete cost. The recorded total is authoritative even where components differ slightly due to rounding. |
| Gross product profit and margin | Net product sales − full historical product cost. Divide by positive net product sales and multiply by 100 for margin. |
| Delivery and gateway charges | Customer-paid delivery is recorded on the order. Actual courier and gateway net costs are the latest reconciled evidence totals. Delivery subsidy = actual courier cost − retained customer delivery charges. Its signed contribution impact is the negative of the subsidy. |
| Partner commission and reversals | Recorded commission less reversals, floored at zero, with cancelled commission zero and review-required amounts withheld. Separate reversal totals come from the posted ledger state. |
| Contribution before and after ads | Refund-adjusted captured revenue − historical product cost − actual delivery expense − gateway expense − net Partner commission. After ads subtracts compatible Meta spend exactly once. The cash revenue numerator already contains retained delivery and discounts. |
| Contribution margins | Before-ad or after-ad contribution divided by positive refund-adjusted revenue × 100. Revenue excludes no cost a second time. Contribution excludes fixed overhead, accounting tax entries and unrelated accruals or expenses. |
| First-order / repeat-order contribution | Sum before-ad contribution for the corresponding verified order classification. Each group needs full cost coverage. |
| Average customer revenue | Refund-adjusted revenue for known customers divided by distinct purchasing customers. |
| Verified and blended CAC | Compatible acquisition-only spend divided by customers with a first verified paid order, or (blended) all compatible spend divided by those customers. |
| Break-even CAC / CPA | Positive first-order contribution per new customer, or positive before-ad contribution per paid order, respectively. A loss yields a zero affordable cost with complete data. |
| Break-even ROAS | Refund-adjusted revenue divided by positive contribution before ads, using the same period. |
| Maximum affordable ad spend | Max of zero and contribution before ads. Optional `target_margin_pct` changes the cap to max(0, contribution before ads − refund-adjusted revenue × target percent / 100). |
| Recovery orders and revenue | Ceiling of ad spend / positive contribution per order. Required revenue is ad spend / positive before-ad contribution margin fraction, rounded up to paise. With non-positive unit economics, no finite recovery target is returned. |
| Discount impact | Negative recorded discount, holding volume and costs constant. This is an arithmetic contribution input, not a causal effect on demand. |

### Acquisition evidence and cohorts

The regular blended metric is available for a compatible market scope. Use verified CAC only if an authorized finance/marketing reconciliation designates the exact campaign, ad set or ad as acquisition-only for the complete date range and selected Meta series. Current campaign objectives are insufficient to establish that basis. Place verified entries under `marketing_finance.verified_acquisition_scopes` in private app configuration. Each entry has string `account_id`, `level`, `entity_id`, `series_key`, ISO `from` and `to`, and an opaque `source_reference` from the signed reconciliation record. A configured entry provides the classification evidence. Actual spend is still published Meta Insights. Request filters cannot certify a scope. Verify and retain the external evidence before configuring an entry.

A cohort is entrants with their first verified storefront capture during the selected entry dates. Meta scope uses exact attribution on that first order, and follows later verified orders from those customers regardless of later touch. Orders are observed for `observation_days` from each customer's first capture (1–180, default 30), capped at the current query time. `observed_lifetime_revenue` and `observed_lifetime_contribution` sum the observed window for the cohort. `repeat_purchase_rate` is the fraction of acquired customers with at least two observed orders. `purchase_frequency` divides observed orders by cohort customers. Cohort lifetime contribution uses historical receipts and evidence, not a forecast.

`blended_payback_day` and `verified_payback_day` require the relevant spend and complete contribution data across a fully matured observation horizon. A value of 0 represents recovery on the acquisition day. Payback uses the first elapsed-day crossing of cumulative before-ad contribution, as reconciled at query time. This result is neither an individual customer cash-flow schedule nor a guarantee that later reversals cannot change the result. Use the maturity and sample counts with every cohort comparison.

## Actual expense evidence

Apply the optional [expense evidence migration](../../database/migrations/1.77.0_marketing_financial_evidence.sql) after the Phase 3 schema. The existing [order cost snapshot schema](../../database/migrations/1.73.0_order_item_cost_snapshots.sql) remains the sole accepted source for historical product costs. Both schemas are present in the clean installer. Report reads still identify missing evidence or an absent optional table.

The CLI validates a private JSON file containing one to 500 already reconciled per-order totals. Each row has `order_id`, `expense_kind=delivery|gateway`, `currency=INR`, decimal-string `amount_inr` and a short opaque `source_reference`. A gateway amount covers the linked order's reconciled net settlement fees and credits. A delivery amount covers the attributable actual merchant expense across attempts, net of verified credits; preserve the source records in the finance system. Explicit `"0.00"` records a verified zero. Ensure exported totals and references contain no payment or contact details. A different source reference appends a corrected total, and that newest inserted total becomes active. Replaying a reference with its original amount is idempotent. A different amount on that same reference is rejected. Each file commits atomically when applied.

```bash
php scripts/import-marketing-expense-evidence.php /private/reconciled-order-expenses.json
php scripts/import-marketing-expense-evidence.php /private/reconciled-order-expenses.json --apply
```

The first command validates without saving. Run imports only through an authorized operator on the intended deployment, after reconciling the external delivery or gateway records. This is the only Phase 5 write path.

## Budget simulation

POST JSON with a `scenarios` map containing any of `conservative`, `expected`, or `optimistic`. Each assumption object takes `ad_budget`, `gross_product_aov` (product value before order discounts and delivery), `product_margin_pct` (before order discounts), `delivery_expense_per_order`, `discount_per_order`, and `gateway_charge_per_order`. Supply `expected_orders` (a whole count) or `expected_sessions` and `conversion_rate_pct`. When both are given, explicit orders control modeled volume. Optional inputs include `delivery_charged_per_order`, `partner_commission_per_order`, `target_margin_pct`, `expected_cac`, and `expected_new_customers`. If the latter count is omitted, a positive assumed CAC can imply a count from budget, capped at expected orders. The response labels that basis. Per-order modelling assumes the same starting economics for new and repeat orders. Any voluntary amount left at its documented simulator default applies only to scenarios.

Estimated revenue is modeled order volume × (gross product AOV − discount + customer delivery charge). Product cost is gross product sales × (1 − margin fraction). Add estimated merchant delivery, gateway and Partner costs to get variable expenses before ads. Subtract variable expenses and ad budget for estimated contribution. Return gross expense, contribution, simulated ROAS and CAC, and the same break-even computations. These are scenario outcomes conditional on administrator assumptions.

### Example historical calculation

```json
{
  "kind": "historical",
  "currency": "INR",
  "current": {
    "metrics": {
      "refund_adjusted_revenue": {"value": 490, "state": "available"},
      "contribution_before_ads": {"value": 117, "state": "available"},
      "ad_spend": {"value": 80, "state": "partial_data", "reason": "consented_attribution_only"},
      "contribution_after_ads": {"value": 37, "state": "partial_data"},
      "verified_cac": {"value": null, "state": "unavailable", "reason": "acquisition_only_spend_not_recorded"}
    }
  }
}
```

See the [Phase 5 report](PHASE_5_REPORT.md) for the verified fixture calculations and rollout.
