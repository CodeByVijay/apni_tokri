# Website measurement backend contract

Antigravity can read the Phase 2 reports from `GET /admin/meta/ajax/website-report.php` with a signed-in admin session and `meta.manage`. Use `Accept: application/json`. The API uses the application's `{success,data}` envelope. Supply `report`, `from` and `to`; dates are `YYYY-MM-DD`, inclusive in the application reporting timezone, with a maximum of 90 days. `range` includes the corresponding UTC start and exclusive end, the payment storage boundaries, and the preceding equal-length period. `generated_at_utc` identifies when the query ran. The three enable flags describe current collection. Each report includes a data status. `partial` means the measurements cover consented journeys or recognized payment facts. `unavailable` with a null denominator means there was no eligible observed cohort. A numeric zero is an observed result inside the stated scope.

Paginated reports take `page` and `page_size` from 1 to 100, defaulting to 1 and 25. An empty page returns `rows: []`. Orders sort by capture timestamp and order ID descending; products by viewing sessions then item ID; landing pages by sessions then path. Invalid inputs return HTTP 422 with `invalid_filter`. Unavailable schema or query failure returns 503 with `schema_unavailable` or `report_unavailable`. Existing admin authentication and authorization handle 401 and 403.

| `report` | Fields in `data` beyond shared metadata | Supported filters |
| --- | --- | --- |
| `funnel` | `unique_visitors`, `eligible_sessions`, `funnel[]`, `observed_stages[]`, `overall_conversion_rate`, `followup_complete`, `previous` | Date range |
| `orders` | `totals`, `previous`, `rows[]`, `page`, `page_size` | `source`, `medium`, `campaign`, `utm_id`, `campaign_id`, `adset_id`, `ad_id`, `landing_path`, `platform`, `placement`, `product_id`, `variant_id`, `device_category`, `customer_type` |
| `products` | `unit`, `rows[]`, `page`, `page_size` | `group_by=product\|variant`, matching `product_id` or `variant_id` |
| `acquisition` | `totals.new_customers`, `totals.returning_customers`, `totals.orders_without_customer` | Same as orders |
| `delivery` | `events[]`, `quote_outcomes[]`, `paid_orders_after_quote` | Date range |
| `checkout`, `payment` | `events[]` | Date range |
| `landings` | `rows[]` with `landing_path`, `eligible_sessions`, `visitors`, and pagination | Date range |

A funnel row contains `stage` (string), `count` (integer or null), `rate` and `drop` (percent number or null). `rate = stage sessions / preceding stage sessions × 100`; `drop = (preceding − stage) / preceding × 100`. The first stage has no prior denominator. Overall conversion divides completed sessions by eligible sessions. `observed_stages` contains `event_name`, `sessions` and `visitors` before sequential qualification. The follow-up window is seven days. Recent cohorts can continue to receive purchases.

Orders expose `order_id`, `paid_at_utc`, `order_status`, `customer_type` (new, returning or null), `gross_paid_inr` and `confirmed_refund_inr` (decimal INR), `first_touch`, `last_touch`, `current_touch`, `device_category` and `attribution_status`. Totals include `paid_orders`, `purchasing_customers`, `observed_orders`, `attributed_orders`, `partial_attribution_orders`, `cancelled_orders` and gross/refund amounts. A touch contains `at` (Unix seconds), `source`, `medium`, `landing_path`, `referrer_domain`, `evidence` (url_tags or referrer) and `tags` (validated campaign dimensions). Source, medium and referrer may be null. Order-level status is attributed when source and medium are present, partial_attribution when an eligible touch has incomplete channel dimensions, no_eligible_touch, or unknown. Unknown includes unobserved historical orders and marketing consent gaps. Raw URL tags represent claims supplied by the landing link. IDs and platform values require Meta API verification later.

Product rows contain `item_id`, `viewing_sessions`, `cart_sessions`, `viewers_that_added`, `view_to_cart_rate`, `selection_sessions`, `unavailable_events`, `paid_orders` and `paid_units`. The rate matches the same item in a session, with an earlier product view in the same report window. Its denominator is viewing sessions. Paid order and item counts are separate factual measures and can include orders without a product view. Product identifiers use the immutable internal product and variant IDs. Phase 1 and the future Meta catalogue use `v` plus the same variant ID.

An event summary contains `event_name`, nullable `reason`, `event_count` and `sessions`. Delivery groups include `zone_id`, `band_min_m`, `band_max_m`, `fee_paise`, `free_delivery`, `minimum_met`, quote counts, min/mean/max cart values in paise, and counts for quote, progressed and paid sessions. Null bands mean postcode-only or unavailable bounds. A session can occur in several quote groups. The separate paid-order outcome deduplicates by order. A later purchase after a quote shows an observed sequence and does not identify the cause of abandonment.

Counts and IDs are integers. MySQL decimal values, including money and SQL-calculated percentages, may be serialized as decimal strings. Money fields ending in `_paise` use INR minor units; `_inr` uses INR. `device_category` is a coarse user-agent classification with desktop, mobile, tablet, webview and null where unavailable. Raw user agents are absent from website analytics storage.

Example for an empty funnel, with the shared fields abbreviated:

```json
{
  "success": true,
  "data": {
    "status": "unavailable",
    "reason": "no_eligible_sessions",
    "unique_visitors": null,
    "eligible_sessions": null,
    "overall_conversion_rate": null,
    "funnel": [
      {"stage": "eligible_sessions", "count": null, "rate": null, "drop": null}
    ],
    "observed_stages": []
  }
}
```

Future read-only AI tools should accept the same dates, groupings and bounded filters. Use `funnel` for conversion and abandonment, `delivery` for observed progression, `checkout` and `payment` for failure diagnostics, `landings` and `products` for engagement, and `orders` and `acquisition` for aggregate performance. Pass aggregated or redacted results to providers. The admin order listing is for authorized staff. It includes operational row IDs that should be omitted from AI inputs. Spend, Meta-reported purchases, CPA, CAC and ROAS are outside this contract.

## Phase 4 product metadata

Product and variant rows still include `item_id`, the original analytics fields, unit and pagination. They now also include `product_id` and `variant_id` (integer or null), `product_name`, `thumbnail_url`, `variant_label`, `product_status` (current catalogue values or null), and `availability_status`. A product row has a null variant ID and label. An old variant may retain a product ID from its observed events when the mapping is unambiguous. Catalogue fields remain null when the referenced record is missing. Availability values are `available`, `out_of_stock`, `unavailable` and `deleted_or_unknown`. Thumbnails use the current primary or first active catalogue image and existing media URL resolution. Historic observations do not supply fabricated names, images or list prices.

The [Phase 4 KPI contract](KPI_DATA_CONTRACT.md) provides current/previous product and landing analytics, plus account, campaign, ad set, ad, audience, placement and cross-source performance.
