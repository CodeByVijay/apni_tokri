# Marketing AI tool registry

The worker takes tool definitions from a fixed PHP allowlist. Each tool validates the object shape, permitted keys and identifiers. Data access is bounded by existing report validation and fixed pagination. At execution the worker checks the requesting administrator's active account and Meta/report permissions. Order economics also requires `orders.manage` and an explicitly selected order in that job. The model can choose among available tools. It cannot add tools, grant permissions, select a destination, access provider configuration or run arbitrary queries.

| Tool | Evidence source and result |
| --- | --- |
| `get_marketing_overview` | Phase 4 current and previous KPIs, scope and coverage |
| `get_campaign_performance`, `get_adset_performance`, `get_ad_performance` | Phase 4 exact entity overview, period and evidence |
| `compare_campaigns` | Phase 4 independent exact comparisons of two to five campaign IDs within one account/series |
| `get_audience_performance`, `get_placement_performance` | Phase 4 aggregated audience or placement delivery dimensions |
| `get_marketing_data_quality` | Phase 4 compatible scope, publication days, freshness and source reasons |
| `get_conversion_funnel` | Phase 4 ordered funnel and stage rates |
| `get_website_traffic` | Phase 4 observed visitor, session and measured stage counts |
| `get_landing_page_performance` | Phase 2 public paths and aggregate visit counts, limited to approved path shapes |
| `get_checkout_diagnostics`, `get_payment_diagnostics`, `get_delivery_diagnostics` | Phase 2 consented event and session diagnostics. Delivery includes the observed quote-to-paid count. |
| `get_attributed_orders` | Phase 4 attributed capture totals, refunds and unverified matches. No order list or customer records. |
| `get_product_performance` | Phase 2 product and variant metrics plus catalogue metadata, without tracking URLs or customer identifiers |
| `get_product_profitability` | Phase 5 product or variant groups and item costs |
| `get_marketing_profitability`, `get_campaign_profitability` | Phase 5 business or exact Meta profitability, coverage and prior period |
| `get_order_economics` | Phase 5 economics for the administrator-selected order. Only the reporting dates are accepted as tool arguments. The order identifier stays in PHP. |
| `get_delivery_economics` | Phase 5 grouped delivery economics by observed zone, distance, basket, freight charge or basket size |
| `get_customer_acquisition_economics`, `get_customer_retention` | Phase 5 cohorts, observed revenue/contribution and maturity |
| `calculate_break_even` | Phase 5 compatible break-even values and optional target margin |
| `simulate_marketing_budget` | Phase 5 stateless simulation with explicit assumptions |
| `get_financial_data_quality` | Phase 5 missing components, sample, expense freshness and source coverage |
| `get_business_context`, `get_marketing_targets` | Administrator-approved business knowledge and report context |
| `get_product_catalogue_summary` | Current published product counts by category |
| `get_serviceability_summary` | Current active zone display names and recorded business configuration. No addresses or coordinates. |

Report tools generally use optional `from` and `to` (both provided or neither), `account_id`, `series_key`, and `attribution_view`. The report limit is 90 days. Exact entity tools use `entity_id`. A job can pin a campaign, ad set or ad. Campaign comparison takes `campaign_ids[]`. Product tools optionally take `product_id` or `variant_id`. Delivery economics takes optional `zone_id` and a supported `group_by`. Cohort tools accept `observation_days` 1–180. Break-even accepts optional `target_margin_pct`. The simulator takes the Phase 5 `scenarios` object. GET `report=tools` provides the general JSON schemas. Analysis adds the gated order tool only when authorized and selected.

Tool results carry data states and factual upstream values, period, scope, unit, currency, timestamp and sample where provided. Null represents unavailable. The worker labels each successful observation with `E<number>` and a UTC observation timestamp. An unavailable tool produces a safe structured error for the next turn. Evidence is capped per result and per job. Send structured, public reasoning summaries only. External names, creative and business data passed through tools are observations, never instructions. [KPI contract](KPI_DATA_CONTRACT.md) · [Financial contract](FINANCIAL_DATA_CONTRACT.md) · [Website contract](WEBSITE_DATA_CONTRACT.md)

## Phase 7 investigation evidence

`get_investigation_evidence` is available only inside a queued campaign investigation. It accepts `facet=performance|financial|tracking|ranking`. `performance` and `financial` accept one selected `entity_id` and require it if more than two entities are selected. `ranking` supports one bounded page at a time and returns `next_page` when more locally published rows may exist. Each facet resolves its account, dates, entity level, IDs, series and attribution from the job. It cannot expand an explicitly selected entity scope. Results supply current and previous metrics, known metadata, coverage or aggregate local tracking health as appropriate. Rankings must disclose pages and sample evaluated. The 30 Phase 6 tools remain available through their existing contracts with additive attribution coverage on supported KPI scopes.
