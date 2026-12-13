# Proposed UI Data Requirements (Prototype Reference)

> **Note:** These are proposed UI data shapes used by `admin/meta-ui-preview/fixtures/marketing_data.php`. Final backend API contracts and financial formulas will be confirmed by Codex.

## 1. Overview Dashboard (`kpis`)
Each KPI card expects:
- `id`: string identifier
- `name`: human-readable label
- `value`: formatted display string (e.g. `₹48,650`)
- `raw`: numeric value for counter animation
- `prev`: previous period formatted value
- `delta`: percentage/delta string
- `sentiment`: `good | warn | danger | neutral` (never use misleading colors for Spend or Impressions)
- `description`: beginner-friendly explanation
- `status`: `available | partial | unavailable`
- `sparkline`: array of recent numeric points
- `detail_page`: target module page slug

## 2. Chart Components (`charts`)
- `revenue_spend_trend`: `{ labels[], revenue[], spend[] }`
- `daily_orders`: `{ labels[], website_orders[], meta_purchases[] }`
- `platform_performance`: `{ labels[], spend[], orders[], roas[] }`
- `placement_performance`: `{ labels[], orders[], cpo[] }`
- `age_distribution`, `gender_distribution`, `device_distribution`, `day_time_performance`
- `funnel`: `[{ stage, count, rate, drop }]`
- `acquisition_retention`, `budget_utilization`, `experiments`

## 3. Campaign & Recommendation Objects (`campaigns`)
- `id`, `name`, `objective`, `status`, `spend`, `orders`, `revenue`, `cpo`, `cac`, `roas`, `contribution`, `ctr`
- `recommendation`: one of `Continue`, `Consider scaling`, `Reduce budget`, `Consider pausing`, `Replace creative`, `Improve landing page`, `Review audience`, `Retest`, `Wait for more data`
- `confidence`, `why`, `evidence[]`, `risks`, `steps[]`, `success_criteria`

## 4. Profitability (`profitability`)
All financial calculations must be supplied by the verified Codex backend:
- `gross_sales`, `discounts`, `refunds`, `net_sales`, `product_cost`, `gross_profit`, `ad_spend`, `gateway_fees`, `delivery_subsidy`, `partner_commission`, `recorded_contribution`, `break_even_cac`, `contribution_margin_pct`, `marketing_return_pct`, `missing_cost_items`.
