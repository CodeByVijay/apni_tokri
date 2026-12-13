# Phase 4 implementation report

Phase 4 adds centralized PHP and SQL calculations for advertising delivery, Meta-reported conversion, observed website behavior, verified captures, refunds, unique customers and compatible marketing ratios. The authorized GET endpoint reads local data and publishes metric definitions, factual values and source coverage. It reuses the earlier event, sync and payment facts. The catalogue enrichment extends the Phase 2 product report without changing its existing metrics.

The [KPI backend contract](KPI_DATA_CONTRACT.md) is the complete formula and API reference for Antigravity. Its metric IDs, dates, filters, definitions and examples match the definitions and report responses. The [updated website contract](WEBSITE_DATA_CONTRACT.md#phase-4-product-metadata) describes product and variant fields. The [Meta contract](META_DATA_CONTRACT.md) remains the source for the account and series selector, entity and creative records, and sync diagnostics.

## Data sources and attribution rules

- Meta performance uses exactly one synchronized account, series, reporting level and dataset. Delivery aggregates sum compatible underlying numerators and denominators. Daily reach, frequency and the raw Meta ROAS field are available only where a native daily total supports them. Meta action families and action windows stay separate. The weighted Meta ROAS calculation uses Meta-reported value divided by spend. Meta manages the timing and action attribution in its reports. [Meta Insights reference](https://developers.facebook.com/docs/graph-api/reference/adaccount/insights/) · [Meta reporting attribution](https://developers.facebook.com/docs/marketing-api/insights/best-practices/v2.8)
- First-party analytics retains Phase 2's consented website visit cohort and seven-day follow-up. Independent event observations and the ordered funnel remain separate. A verified storefront capture is counted once per order. Purchasing customers are deduplicated across their orders. A customer's first verified storefront capture establishes the new-customer classification. Gross payment value reflects the cumulative amount charged, including delivery and applicable taxes, after discounts. Refund-adjusted revenue deducts cumulative confirmed refunds on included captures.
- The primary website view is the last eligible non-direct touch. First touch selects the separate stored snapshot. In an account-scoped marketing view, verified payments qualify with paid URL evidence and exact, consistent entity IDs from that account. Unmatched or conflicting claims stay visible as a diagnostic. For cross-source spend ratios the selected delivery and capture period must share compatible timezone boundaries, coverage and currency. These ratios use spend by delivery date and purchases by capture date. Meta-reported conversion and website conversions are independent facts.
- Blended CAC divides compatible spend by new attributed customers. Website CPA divides it by all distinct attributed paid orders. Gross and refund-adjusted ROAS use revenue numerators. Incremental attribution, acquisition-only spend, inventory costs, payment/delivery expenses and partner commissions belong to later analyses. Partner attribution remains an independent recorded relationship.

## Manually verified calculations

| Fixture | Calculation | Expected and reproduced |
| --- | --- | --- |
| Two delivery days with 1,000 and 9,000 impressions, 20 and 90 link clicks, 40 and 180 all clicks, and INR 100 and 300 spend | Link CTR = 110 / 10,000 × 100. All-click CTR = 220 / 10,000 × 100. Link CPC = 400 / 110. CPM = 400 / 10,000 × 1,000. | 1.1%, 2.2%, INR 3.636364 and INR 40 respectively |
| One exact day with 1,000 impressions, 500 reach and a native Meta ROAS of 4 | Frequency = 1,000 / 500. The exact source ROAS remains available for that day. | 2 and 4. Native reach and ROAS were unavailable across the two days. |
| Two days with 40 Meta landing page views, 110 link clicks, five purchases valued at INR 1,300, and INR 400 spend | Cost per landing view = 400 / 40. Landing page view rate = 40 / 110 × 100. Meta cost per purchase = 400 / 5. Weighted Meta ROAS = 1,300 / 400. | INR 10, 36.363636%, INR 80 and 3.25 |
| Four verified captures totaling INR 2,900, including one repeat order from a newly acquired customer | Average order value = 2,900 / 4. Three distinct customers had two new and one returning. | INR 725 and three unique purchasing customers |
| Last-touch view with INR 2,300 in attributed captures, INR 200 confirmed refunds, three attributed orders and one new customer | Net revenue = 2,300 − 200. CPA = 400 / 3. Blended CAC = 400 / 1. Gross and net ROAS = 2,300 / 400 and 2,100 / 400. | INR 2,100, INR 133.333333, INR 400, 5.75, 5.25 |
| Three consented sessions with two independently paid sessions and one compliant sequential journey | Strict conversion = 1 / 3 × 100. Product view stage abandonment = (3 − 2) / 3 × 100. | 33.333333% and 33.333333%. Independent paid session count remained two. |
| Previous spend was a published zero. Current spend was INR 400. | Absolute change = 400 − 0. The prior-period percentage requires a nonzero denominator. | INR 400 absolute change, null percentage, `previous_zero` |
| One fixture day had Meta purchases with no verified website orders. A current-day capture had no Meta spend coverage. | Keep the two sources independently available and withhold unsupported cross-source ratios. | Two Meta purchases, zero verified attributed orders in the first example. One attributed capture, pending spend in the second. |

## Product, landing and delivery reporting

The product response retains item IDs and measured behavior. It adds the current catalogue product ID, variant ID, real name, primary or first available thumbnail URL, variant label, product status and availability. A missing variant can retain a product ID where a stored event identifies it unambiguously. Deleted, archived, and out-of-stock items are represented without fabricated catalogue detail. Product and landing reports align comparisons by stable item ID or landing path. Reports provide observed delivery serviceability categories and Phase 2 delivery-quote progression. These are local operational observations. They do not allocate ad spend to a product or landing page or infer neighborhood-level Meta performance.

## Verification

| Check | Result | Evidence |
| --- | --- | --- |
| Phase 4 calculation, source compatibility, period and product fixtures | PASS | 40 deterministic assertions in `scripts/test-marketing-kpis.php` using disposable MySQL and local rows |
| Admin authentication, permission guard, GET-only policy and validation | PASS | Local HTTP returned 401, 403, 405, 422 and 200 for authorized report calls |
| Phase 1 Pixel, CAPI and browser consent | PASS | 47 PHP tracking checks and separate mocked browser suite |
| Phase 2 website attribution and conversion | PASS | 39 assertions including real local cart and OTP paths and checkout behavior during analytics storage failure |
| Phase 3 Meta sync and local reporting | PASS | 46 assertions with a mocked transport, including disabled real-read gate |
| Checkout, pricing validation, authentication handoff and payment processing | PASS | Cart price validation, checkout idempotency, guest-to-login checkout, Cashfree expiry and shared Cashfree/Razorpay lifecycle suites |
| Partner regression | PASS | Tagged storefront referral, coupon precedence, independent commission, and two orders counted once each in verified website revenue |
| Smart Pricing and historical order costs | PASS | Calculator suite and 39 order cost snapshot and override-audit assertions |
| Existing AI support | PASS | Existing protection suite with test doubles |
| Production-scale report timing, real Meta series and end-to-end dashboard rendering | NOT VERIFIED | No production data, deployments or live Meta tests in this phase |
| Physical Android WebView | NOT VERIFIED | Related storefront, auth and checkout PHP paths were exercised locally. |

No unresolved FAIL cases remain in the local checks above.

```bash
php scripts/run-in-disposable-db.php scripts/test-marketing-kpis.php
php scripts/run-in-disposable-db.php scripts/test-meta-capi.php
php scripts/run-in-disposable-db.php scripts/test-website-conversion.php
php scripts/run-in-disposable-db.php scripts/test-meta-marketing.php
node scripts/test-meta-browser.mjs
```

## Performance, files and rollback

Queries reuse indexed Meta slices and generations, verified capture timestamps, event timestamps and entity IDs. SQL computes sums, entity groupings, distinct customers and matched captures within bounded windows; page and date limits constrain returned data. Thumbnail resolution batches current products and selects one image per product using the repository's asset rules. Product and landing comparison lookups batch only rows displayed on the current page. Historical reports avoid live providers and hold no locks on checkout or payment rows. Timing against production-scale event and insight volumes remains unverified. Start with representative 7-day and 90-day filters when measuring deployment performance.

- New backend at `includes/meta/kpi/metrics.php`, `meta.php`, `website.php`, and `reports.php`, with `admin/meta/ajax/kpi-report.php` as the entry point.
- Extended `includes/meta/website_reports.php` and `includes/catalogue/product_repository.php` for product metadata and consistent batch reads. Existing Phase 2 routes and callers remain compatible.
- Added `scripts/test-marketing-kpis.php`, this report and `KPI_DATA_CONTRACT.md`. Updated the website contract, requirement, architecture, workflow, progress and test documentation.

Phase 4 has no schema migration, cron entry or production setting. Deploy on the existing Phase 2 and Phase 3 schema. Roll back by reverting the Phase 4 endpoint, calculation service and additive product-report changes in the application release. The database retains its existing data.

## Production verification and next phase

1. On the approved deployment, check the authenticated KPI report and an admin without `meta.manage`. Review source periods, state, last sync and current-day handling on a small report.
2. Choose an already synchronized closed day. Compare account spend, clicks, reach and selected Meta purchase actions with the matching local Meta reporting series and approved Meta Ads Manager view. Compare actual captures and refunds with local order and payment records. Validate first/last differences using known tagged orders and confirm the Partner commission ledger remains independent.
3. Check today, a missing serviceability observation, disabled collection, old synctimes, mismatched currency, empty dates and unavailable product metadata. Confirm Antigravity renders both source attribution badges, null values, freshness and comparison states. Measure common report latency and 90-day backend reads.

The next financial intelligence phase can combine refund-adjusted revenue with historical order item cost snapshots, documented delivery expense, tax treatment, payment fees and confirmed Partner commissions to calculate contribution on a defined cash or accrual basis. It should expose missing costs and reversal timing explicitly, reconcile allocation and discount rules, and keep profit measures separate from revenue-based ROAS. Claude workflows can consume those facts after provider routing and bounded read-only tool controls are implemented in the dedicated foundation phase.
