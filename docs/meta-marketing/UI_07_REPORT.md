# UI-07 — Advanced Financial Intelligence, Marketing Profitability & KPI Integration Report

## 1. Integrated Page URLs
- **Marketing Profitability & Break-Even:** `/admin/meta/index.php?page=profitability`
- **Customer Retention & Cohorts:** `/admin/meta/index.php?page=retention`
- **Budget & Forecasting (Simulator):** `/admin/meta/index.php?page=budget-forecasting`
- **Campaign / Ad Set / Advertisement Analytics:** `/admin/meta/index.php?page=campaigns`, `?page=ad-sets`, `?page=ads`
- **Product Intelligence & Profitability:** `/admin/meta/index.php?page=products`

## 2. Implementation Summary
- **Marketing Profitability (`admin/meta/pages/profitability.php`, `assets/js/meta/finance-dashboard.js`):**
  - Consumes `GET /admin/meta/ajax/finance-report.php` (`definitions`, `overview`, `groups`, `order`).
  - Displays Revenue Performance, Product Economics (immutable historical snapshots), Operating Expenses (delivery charged vs actual courier expense, gateway charges, net Partner commissions, compatible Meta ad spend), Marketing Contribution & Break-Even Intelligence, Financial Charts (`Revenue, Expenses & Contribution` and `Daily Financial Trend`), Breakdowns (`date`, `order` with `Inspect` modal, `product`, `variant`, `customer_type`, `zone`, `distance`, `delivery_charge`, `basket`, `basket_size`), and Financial Data Health.
  - Clearly distinguishes contribution from final net profit and visually flags negative values with `−` prefix, `Negative / Loss` badge, and `.vt-kpi-card--negative` styling.
- **Customer Retention (`admin/meta/pages/retention.php`):**
  - Consumes `report=cohort` with configurable entry dates, observation window (`7`–`180` days), and scope (`business` / `meta`), displaying cohort maturity, repeat rate, purchase frequency, first-order vs repeat-order contribution, observed lifetime revenue/contribution, blended vs verified CAC, and payback days.
- **Budget & Forecasting (`admin/meta/pages/budget-forecasting.php`):**
  - Stateless simulator posting CSRF-protected JSON to `POST /admin/meta/ajax/finance-report.php?report=simulate` for `conservative`, `expected`, and `optimistic` scenarios without saving or duplicating formulas.
- **Entity & Product Enhancements (`campaigns.php`, `ad-sets.php`, `ads.php`, `marketing-api.js`, `reports.js`):**
  - Entity tables integrate `kpi-report.php?report=groups&group_by=entity` for `link_ctr`, `link_cpc`, `cpm`, `meta_cost_per_purchase`, and `meta_roas`, while showing `Unavailable` for Website Orders / ROAS (see Limitations below).
  - Product Intelligence enriches the Profitability column from `finance-report.php?report=groups&group_by=product|variant` alongside Phase 4 product thumbnails, variants, availability, and archived item fallback.
- **Review of Accidental Codex Changes (`kpi-dashboard.js`, `charts.js`):**
  - Verified missing KPI values remain `null`, custom date filters wait for both `from` and `to`, stale responses are discarded via `requestVersion`, negative bars render around `zeroY`, and missing chart points remain unplotted with `Unavailable` tooltips. Added empty-series and zero-range guards in `assets/js/meta/charts.js`.

## 3. Verification Results (Disposable `apni_tokri_tmp_*` DB + Playwright Chromium)
| Check | Result | Evidence |
|---|---|---|
| Profitability Overview (23 KPIs, `scope=meta`) | PASS | All 23 UI metrics matched `MarketingFinanceReports::report()` 1-to-1 (e.g. `₹1,100.00` gross sales, `₹500.00` hist. cost, `₹500.00` before-ad contrib, `₹220.00` after-ad contrib, `2.16x` break-even ROAS) |
| Simulator (3 Scenarios vs Backend) | PASS | Conservative (`50` orders, `₹22,250.00` rev, `−₹300.00` contrib), Expected (`62`, `₹27,590.00`, `₹1,107.00`), Optimistic (`75`, `₹33,375.00`, `₹2,556.25`) matched `MarketingFinanceCalculations::simulate()` |
| Partial Refund + Missing Snapshot (`day1`) | PASS | `refund_adjusted_revenue = ₹250.00`, `historical_product_cost = Unavailable`, `ad_spend = Scope N/A` |
| Full Refund + Negative Contribution + Zero Expense (`day2`) | PASS | `contribution_before_ads = −₹220.00` (`Negative / Loss`), `gateway_charges = ₹0.00` (`Recorded Zero`) |
| Chart & KPI JS Protections | PASS | Incomplete custom dates blocked fetch; stale `first_touch` overwritten by newer `meta_reported`; negative/null and all-null `VTMetaCharts.renderBarChart` calls succeeded |
| Campaigns / Ad Sets / Ads & Creative Modal | PASS | Drill-down `Campaigns -> Ad Sets -> Ads`, Phase 4 KPIs, `Website Orders / ROAS = Unavailable`, Creative modal open (`true`) |
| Product Intelligence & Profitability | PASS | Real thumbnails, `₹300.00 (50.0% / Cost: ₹300.00)`, `₹250.00 (55.6% / Cost: ₹200.00)`, archived `#999999` fallback |
| Security, RBAC & CSRF | PASS | Restricted staff (`restricted@apnitokri.local`) received `403` on `kpi-report.php`, `finance-report.php`, and `report=simulate`; missing `X-CSRF-Token` on `POST simulate` returned `403` |
| Responsive (`360`–`1920px`) & Admin Regression | PASS | `scrollWidth <= innerWidth` true at all 6 widths; `0` Meta assets on `admin/dashboard.php`; `0` module console errors |

## 4. Documented Limitations
- **Multi-Entity Website Attribution Scope:** `kpi-report.php?report=groups&group_by=entity` filters metric definitions to `source === 'meta'` (`includes/meta/kpi/reports.php:259`), so multi-row Campaign, Ad Set, and Ad tables display `Unavailable` for Website Orders / ROAS. Single-entity website attribution remains available via `kpi-report.php?report=overview&level=campaign|adset|ad`.
- **AI Features:** Contextual AI actions remain disabled (`Coming Soon`) until Phase 6 AI UI integration.

## 5. Future Backend Requirement: Admin Expense Evidence Import, Preview & Reconciliation
Currently, Phase 5 supports only CLI expense ingestion (`scripts/import-marketing-expense-evidence.php`). A future backend enhancement is required before enabling browser-based expense uploads:
1. **Authorization & CSRF:** Dual-permission guard (`meta` + `reports`) and strict `Csrf::requireValid()` on all preview/apply POST endpoints.
2. **Stateless Validation & Dry-Run Preview:** Accept uploaded JSON/CSV within a strict size/row limit (<= 500 rows), validate `order_id`, `expense_kind` (`delivery|gateway`), `currency=INR`, decimal `amount_inr`, and opaque `source_reference`, and return a dry-run diff preview (new records, idempotent replays, conflicting reference rejections, and unknown order IDs) without persisting.
3. **Atomic Reconciliation & Audit Trail:** Commit approved batches in a single database transaction, record admin user ID and timestamp in `AuditLog`, and never expose raw settlement documents or customer PII in the UI.
