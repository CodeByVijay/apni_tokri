# Marketing KPI backend contract

Use `GET /admin/meta/ajax/kpi-report.php` with the application base URL, an authenticated admin session, `meta.manage` and `Accept: application/json`. The endpoint reads local MySQL only. A successful request returns `{"success":true,"data":{…},"message":""}`. The outer report payload includes `generated_at_utc` in ISO 8601. Source timestamps ending in `_utc` use UTC `YYYY-MM-DD HH:MM:SS`, or null when no source data is published.

| `report` | Payload and presentation use |
| --- | --- |
| `definitions` | `definitions` keyed by metric ID and `sources` keyed by source ID. Definitions include label, unit, formula, numerator and denominator metric IDs, scaling and operation. No periods required. |
| `overview` (default) | `periods`, `scope`, `attribution_view`, `current.metrics`, `previous.metrics`, `current.quality`, `previous.quality` and `comparison` keyed by metric ID. Use for an account overview or the detail of a selected campaign, ad set, ad or breakdown. |
| `groups` | Same period and scope metadata and `groups` with `group_by`, `page`, `page_size`, `quality`, `rows[]`. Lists current Meta performance by date, entity or breakdown. Rows have `metrics` and the applicable `report_date`, `entity_id` and nullable `entity`, or `dimensions`. Use `overview` with the row's filters for its comparison. |
| `products` | `periods`, `source`, `freshness_utc` and `data` containing current Phase 2 product or variant rows with catalogue metadata and per-row `comparison`. |
| `landings` | Same as products for current landing-path rows, with measured visitors and sessions and a per-row `comparison`. |
| `delivery` | `periods`, `source`, `freshness_utc` and `data.current` / `data.previous` with Phase 2 quote groups and diagnostics. The overview contains the mutually exclusive session counts for recorded serviceability checks. |
| `quality` | The selected scope and periods with the `current` and `previous` source quality objects. |

### Date and scope filters

`period` accepts `today`, `yesterday`, `last_7_days`, `last_14_days`, `last_30_days`, `current_month`, `previous_month` or `custom`. The default is `last_7_days`. Rolling presets use closed days ending yesterday. Current month includes today. Use `from` and `to` (inclusive ISO dates, 1–90 days, through today) with `custom`; supplying both dates without `period` also selects custom. Most comparisons use the immediately preceding equal number of days. `previous_month` compares with the preceding full calendar month, which may have a different day count. `periods.current` and `previous` include dates, day count, reporting timezone, the UTC and payment-storage boundaries, and `includes_today`. `calendar_end_utc` is the exclusive calendar boundary; when today is included, `utc_end` and `payment_end` are the query cutoff. Current-day verified payments and website activity can be partial. Meta daily Insights have no same-day coverage under the Phase 3 sync policy.

Meta reports accept `account_id` (decimal string or `act_` prefix), `series_key` (use the selector in the [Meta data contract](META_DATA_CONTRACT.md)), `level=account|campaign|adset|ad`, and `dataset=base|platform|placement|audience|device|region|hour`. The defaults are the configured account/current published series, account level and base dataset. The breakdown datasets require the ad level. Use `entity_id`, `campaign_id` or `adset_id` where valid for the level. Breakdown filters take the exact source dimension keys and values from the Meta contract. Grouping takes `group_by=date|entity|breakdown`. Date rows sort descending. Entity rows sort by ID and include the most recently observed name, hierarchy, status and attributes when available. Breakdown rows sort by the source dimension values in contract order. Creative metadata comes from the last entity sync; there is no inferred language or neighborhood.

Use `page` and `page_size` from 1 to 100, default 1 and 25. Product reports take `group_by=product|variant` and the corresponding matching `product_id` or `variant_id`. Product and landing comparison keys match the actual current row ID or path on the previous page-independent cohort. A missing prior entry yields `previous_unavailable`. An empty result has `rows: []`.

### Metric values and evidence

A metric result contains `value` (number or null), `state`, `reason` (a stable explanatory code or null), `is_zero`, `complete` (all participating published rows supplied the fact), numeric `numerator` and `denominator` (null for missing inputs and denominator null for direct measures), source, unit, optional currency, attribution basis, `freshness_utc`, `period` and `limitations[]`. The dates in a Meta metric are interpreted in its reported Meta timezone. Meta spend/value hold the native account currency. Website captures use INR. Monetary values use major units. Formula inputs keep their available precision through calculation. Comparison deltas round to six decimal places. The definitions endpoint supplies display labels and exact formulas. Frontends can choose display precision.

Known Meta values contribute to a subtotal when some rows omit a field. Such a subtotal has `complete: false`. An affected ratio is withheld to avoid pairing unmatched numerators and denominators. An older or limited dataset with usable values carries its quality state. `is_zero` identifies a numeric zero even where quality is partial or stale. A fully published empty slice may give zero spend/delivery counts for an unfiltered scope. Missing conversion actions stay null. Reach and direct vendor ROAS require an exact native daily total. Cross-source ratios additionally require full day coverage and compatible scopes.

| `state` | Meaning |
| --- | --- |
| `available`, `actual_zero` | Calculation available, with the latter indicating an exact observed zero in available data. |
| `tracking_disabled` | The source is currently off and has no applicable observations. Previously captured history can still be read. |
| `account_not_connected`, `sync_pending` | No verified current connection/series, or the selected reporting period has no published data yet. |
| `partial_data`, `stale_data` | Observations are incomplete, consent-limited, provisional or overdue for a recent refresh. `quality` gives source coverage. |
| `unsupported_metric` | The selected dataset does not support the metric. |
| `incompatible_scope` | The selected source series, time boundaries, currency, dimensions, or action window cannot support the calculation. |
| `insufficient_sample` | An observed percentage has only one denominator observation. The value remains visible without a performance judgment. |
| `calculation_unavailable` | A required fact is absent, the denominator is zero, or the full cross-source spend period is unavailable. |

Meta quality includes `days_requested`, `days_published`, `days_complete`, `current_day_included`, `coverage[]` of day states and sync times, `freshness_utc` (latest published slice), and `oldest_published_at_utc`. Recent published days are stale after the greater of 24 hours or twice the configured sync cadence. Older dates are historical outside the current refresh window. `website` source freshness means local query time. The funnel quality includes `analytics_enabled` and `followup_complete`. Attribution and delivery quality record their collection flags. Product, delivery and landing rows retain the [Phase 2 website report semantics](WEBSITE_DATA_CONTRACT.md).

`comparison` contains `current`, `previous`, `absolute_change = current − previous`, `percent_change = 100 × absolute_change / abs(previous)`, and `state`. It returns null percentage for `previous_zero` and null changes when either required value is missing or currencies differ. States include `available`, `provisional` for stale or partial periods, `insufficient_sample`, `previous_zero`, `previous_unavailable`, `current_unavailable`, and `incompatible_scope`. Use the state's meaning even when an absolute change is calculable.

### Metric identifiers and formulas

The source and reporting scope below apply to every metric in each row. Display numeric unit and formula from `report=definitions`.

| Metric IDs | Formula or source field |
| --- | --- |
| `spend`, `impressions`, `all_clicks`, `link_clicks` | Sum of daily Meta `spend`, `impressions`, `clicks`, `inline_link_clicks` within the chosen level, series and dataset. |
| `outbound_clicks`, `landing_page_views` | Sum exact `outbound_click` in `outbound_clicks` and exact `landing_page_view` in `actions` respectively. Outbound uses the returned `value`; landing uses the selected action window or provider value. |
| `reach`, `frequency` | Meta's exact native daily reach. Frequency is the same row's impressions divided by reach. Multi-day, overlapping entity and breakdown reach are unavailable. |
| `link_ctr`, `all_click_ctr` | Link clicks / impressions × 100 and all clicks / impressions × 100. |
| `link_cpc`, `cpm` | Spend / link clicks and spend / impressions × 1,000. |
| `cost_per_landing_page_view`, `landing_page_view_rate` | Spend / landing page views and landing page views / link clicks × 100. |
| `meta_add_to_cart`, `meta_initiate_checkout`, `meta_purchases`, `meta_purchase_value` | Exact `add_to_cart`, `initiate_checkout`, selected purchase action in `actions`, and that same action in `action_values`. |
| `meta_cost_per_add_to_cart`, `meta_cost_per_initiate_checkout`, `meta_cost_per_purchase` | Spend / the corresponding Meta action count. |
| `meta_roas`, `meta_reported_roas` | Summed Meta purchase value / summed spend at the same scope. The second metric is the exact matching vendor `purchase_roas` or `website_purchase_roas` action for one valid native daily total. |
| `video_plays`, `video_p25`, `video_p50`, `video_p75`, `video_p95`, `video_p100`, `video_thruplays` | Meta source arrays for plays, corresponding `video_p*_watched_actions`, and `video_thruplay_watched_actions`, each reading the unique exact `video_view` action value. |
| `observed_visitors`, `website_sessions` | Distinct observed browser visitors and visit sessions in the Phase 2 start cohort. |
| `product_view_sessions`, `add_to_cart_sessions`, `checkout_started_sessions`, `delivery_quote_displayed_sessions`, `payment_initiated_sessions`, `paid_sessions` | Distinct cohort sessions with each individual event. Paid sessions use the associated verified order within seven days of visit start. |
| `strict_<stage>_sessions`, `<stage>_stage_conversion`, `<stage>_stage_abandonment` | Phase 2 sequential cohort count. Conversion is current strict count / preceding strict count × 100. Abandonment is (preceding − current) / preceding × 100. Stage keys are `product_view`, `add_to_cart`, `checkout_started`, `delivery_quote_displayed`, `payment_initiated`, `paid_session`. The paid strict count key is `strict_paid_sessions`. |
| `session_conversion_rate` | Strict paid sessions / eligible website sessions × 100. |
| `paid_orders`, `purchasing_customers`, `new_purchasing_customers`, `returning_purchasing_customers` | First verified production storefront capture per order. Distinct known customers. The customer is new if their first verified storefront capture is included in the set; otherwise returning. Each class is disjoint within a period and scope. |
| `gross_paid_value`, `confirmed_refunds`, `average_order_value` | Sum of verified captured INR, cumulative confirmed refunds against those captures, and gross paid value / paid orders. |
| `attributed_paid_orders`, `attributed_gross_paid_value`, `attributed_confirmed_refunds`, `attributed_new_customers`, `attributed_returning_customers` | The verified payment/customer measures scoped by selected website touch and, when selected, exact Meta entity matches within one ad account. |
| `unmatched_paid_orders` | Paid-tagged captures with unmatched or conflicting submitted Meta IDs relative to the selected account. An account-level diagnostic without entity filters. |
| `attributed_net_revenue` | Attributed gross INR − confirmed refunds on those captures. |
| `website_cpa`, `blended_cac` | Compatible spend / verified attributed paid orders, and compatible spend / newly acquired attributed customers, respectively. The latter includes all spend in the selected scope. |
| `website_gross_roas`, `website_net_roas` | Attributed gross and refund-adjusted revenue respectively / compatible Meta spend. |
| `serviceable_only`, `non_serviceable_only`, `mixed_serviceability`, `serviceability_checked` | Distinct sessions with observed outcomes from checks in the period. Only-positive, only-negative and both-outcomes are disjoint groups. The last metric includes all three. |
| Product `viewing_sessions`, `cart_sessions`, `viewers_that_added`, `view_to_cart_rate`, `selection_sessions`, `unavailable_events`, `paid_orders`, `paid_units` | Existing Phase 2 product metrics. View-to-cart uses same-item add after view sessions / item viewing sessions × 100. Verified orders are deduplicated per item, units sum its quantities. |
| Landing `eligible_sessions`, `visitors` | Phase 2 visit count and distinct observed visitors by landing path. |
| Delivery quote outcomes | Phase 2 observed quote, fee and minimum-order groupings and downstream session/order counts. A session can check multiple quotes or delivery zones. |

## Attribution and currency

`attribution_view=primary|first_touch|last_touch|meta_reported`. Primary uses the last eligible non-direct touch already stored in Phase 2. First touch and last touch select one immutable snapshot per order. The Meta-reported view suppresses website-attributed values and leaves the independent website/storefront metrics available. Without a selected Meta account, website attribution uses the observed snapshots with source and medium. With an account, it requires a paid URL medium (`paid_social`, `paid-social`, `paidsocial`, `paid`, `cpc`, `ppc` or `cpm`) and at least one exact account-scoped Meta ID. Submitted IDs must resolve together with consistent parents. Media and URL tags are evidence of a tracked touch and local Meta entities verify the IDs. This evidence cannot prove an individual ad caused a purchase.

For Meta actions, `purchase_action=purchase|omni_purchase|website_purchase` chooses exactly one action family. Website purchase maps to `offsite_conversion.fb_pixel_purchase`. `action_window` accepts `1d_click`, `7d_click`, `1d_view`, `1d_ev` or `provider_value` only when compatible with the stored series. A single requested window is selected automatically. A series with multiple requested windows requires an explicit selection for action KPIs. A series with no requested windows uses the provider's returned value. Missing and duplicate action rows for a particular type on the same observation remain unavailable. Meta may apply account or ad-set attribution and mixed report timing. [Meta Insights reference](https://developers.facebook.com/docs/graph-api/reference/adaccount/insights/) · [Meta reporting attribution](https://developers.facebook.com/docs/marketing-api/insights/best-practices/v2.8)

Cross-source calculation uses the same account and either account-level spend or one exact campaign, ad set or ad in the base dataset. It requires complete delivery days, INR and matching Meta/website local day boundaries throughout the range. It uses delivery dates for spend and capture dates for orders. A touch can predate the reporting period. This is a period-based website result. It does not use Meta conversion windows and cannot answer an acquisition-cohort question without a separate cohort design. Meta-attributed values retain their own labels and attribution metadata. No spend is allocated to product, landing path, delivery zone, customer, audience or placement from website tags. Capture value includes charged delivery and applicable taxes, after discounts. Net revenue deducts cumulative confirmed refunds on included captures as of query time. It does not subtract cost of goods, payment fees, delivery expense or Partner commission. Partner attribution is independent and never adds a second revenue row.

## Example and errors

Abbreviated response for two days with ₹400 of compatible Meta spend and ₹2,300 of attributed gross captures, including ₹200 in confirmed refunds:

```json
{
  "success": true,
  "data": {
    "attribution_view": "primary",
    "current": {
      "metrics": {
        "website_net_roas": {
          "value": 5.25,
          "numerator": 2100,
          "denominator": 400,
          "state": "partial_data",
          "reason": "consented_attribution_only",
          "source": "cross",
          "unit": "times",
          "period": {"from": "2026-06-10", "to": "2026-06-11", "timezone": "Asia/Kolkata"},
          "freshness_utc": "2026-06-12 03:00:00"
        }
      }
    },
    "comparison": {
      "spend": {"state": "previous_zero", "current": 400, "previous": 0, "absolute_change": 400, "percent_change": null}
    }
  }
}
```

Existing admin guards return 401/403 for missing authorization. Report errors use `{success:false,error:{code,message}}` with 405 `method_not_allowed`, 422 `invalid_filter`, or 503 `schema_unavailable` / `report_unavailable`. Missing data within a valid query is normally a metric state on a 200 response.

The [Phase 4 report](PHASE_4_REPORT.md) records fixture results and production verification.

## Phase 7 base entity attribution

`report=groups&group_by=entity&level=campaign|adset|ad` exposes first-party metrics on the published Meta base entity rows. Existing Meta metrics, sort and pagination are preserved. `groups.website_attribution` describes report scope, basis, data freshness and coverage. Coverage contains all verified storefront captures, captures with the selected touch, matches to the selected ad account and paid-tag records that could not be matched. All cover the requested capture dates. The denominator is shopwide and there is no per-entity allocation of unmatched rows.

`rows[].website_attribution` exposes the row's first-party and cross-source states, reasons, basis and freshness. Read `attributed_paid_orders`, `attributed_gross_paid_value`, `attributed_confirmed_refunds`, `attributed_net_revenue`, `attributed_new_customers`, `attributed_returning_customers`, `website_cpa`, `website_gross_roas`, `website_net_roas` and `blended_cac` in `rows[].metrics`. One verified capture is counted per order, with consistent exact account-scoped tags. A verified child's stored parent may determine an ancestor. A parent-only tag does not determine descendants. Results across parent and child levels overlap by design. Do not add them together.

A zero in a closed period with no verified storefront captures is marked `actual_zero` on direct entity attribution metrics when tracking is enabled. Observed zero matches with verified traffic and incomplete coverage remain `partial_data`. No recorded attribution with known sales is unavailable. Ratios require compatible currency, calendar boundaries and complete Meta spend. Meta-only and breakdown reports cannot allocate website conversions. No raw order or customer identifiers are returned. Use the exact entity `overview` for data when no published Meta entity row is available, and for comparison with the preceding period.
