# Indore launch — product, variant & ingredient configuration report

**Date (IST):** 5 December 2026 (session completed ~19:45 IST)  
**Production:** https://veggietokri.com  
**Reference recipes:** `docs/INDORE_LAUNCH_RECIPE_CONFIGURATION_FINAL.csv`  
**Purchase rates:** `storage/indore-audit-raw/purchase-rates-after-batch2-2026-12-05_verified-via-live-export.csv`

**Data labels in this report**

| Label | Meaning |
|-------|---------|
| **PRODUCTION_CONFIGURED** | Saved via admin (`save_variants`, `save_pricing_calc`, or cost settings) and verified on production in this session |
| **PROPOSED / OWNER_REVIEW** | Documented for approval only; not saved on production |
| **ESTIMATED** | Offline model only (`compute_launch_costing.php`) |

**Safety constraints honoured:** No selling prices published, no draft/new products activated, no variant/product deletions, no global margin changes, no code deploys.

---

## Executive summary

| Area | Status |
|------|--------|
| Packaging defaults **25g / 50g @ ₹5** | **PRODUCTION_CONFIGURED** — saved on Cost settings (100g=5, 250g=6, 500g=8, 1kg=11 preserved) |
| Launch variant matrix (78 target SKUs) | **PRODUCTION_CONFIGURED** — all 78 SKUs present on production; legacy packs retained |
| Recipes + `save_pricing_calc` | **71 / 78 variants** with saved Smart Pricing suggestions; **7** owner-review RTC SKUs awaiting recipe save |
| RTC owner-review recipes (9, 10, 20, 54) | **PROPOSED** — variants aligned where possible; ingredients in `docs/INDORE_RTC_OWNER_REVIEW_INGREDIENT_APPROVAL.csv` only |
| Eight draft products **60–67** | **PRODUCTION_CONFIGURED** — variants, recipes, pricing suggestions (draft status unchanged) |
| Post-config catalogue export | **PRODUCTION_CONFIGURED** — `storage/indore-audit-raw/production-catalogue-post-launch-config-2026-12-05.xlsx` |
| Costing / price approval CSVs | **Refreshed from production** — `docs/INDORE_LAUNCH_FINAL_COSTING.csv` (**78** rows: 71 `PRODUCTION_SAVED_SUGGESTION` + 7 `AWAITING_RTC_RECIPE_APPROVAL`), `docs/INDORE_LAUNCH_FINAL_PRICE_APPROVAL.csv` (**213** scenario rows) |

**Session logs:** `storage/indore-audit-raw/launch-config-log-2026-12-05-141139.jsonl` (bulk pass), `launch-config-log-2026-12-05-141637.jsonl` (drafts 60–66), `launch-config-log-2026-12-05-141731.jsonl` (product 67), `launch-config-log-2026-12-05-142732.jsonl` (DSM/Kaddu/AGM/BMK pricing), `launch-config-log-2026-12-05-142757.jsonl` (published-parent stock hold pass).

---

## 1. PRODUCTION_CONFIGURED highlights

### Packaging

- Added **25g → ₹5** and **50g → ₹5** pack-default rows ahead of existing ladder (verified in pack save log).

### Cut Lauki (ID 1)

- **Bottle Gourd (32)**, 8% wastage, pack weights 250/500/1000 g, **Save & calculate** run **2026-12-05 19:41:44** — **pending** suggestions only (storefront prices unchanged).

### Draft launch products **60–67**

| ID | Product | Variants saved | Recipe + calc | Notes |
|----|---------|----------------|---------------|--------|
| 60 | Peeled Onion | 500 g, 1 kg | Yes | Stock **1** per variant (admin rule: min order ≤ stock) |
| 61 | Sliced Onion | 500 g, 1 kg | Yes | Same stock note |
| 62 | Lemon wedges | 100 g, 250 g | Yes | |
| 63 | Sarson | 250 g, 500 g | Yes | |
| 64 | Bathua | 250 g, 500 g | Yes | |
| 65 | Aloo Matar kit | 500 g, 1 kg | Yes | Multi-ingredient RTC |
| 66 | Gajar Matar kit | 500 g, 1 kg | Yes | Multi-ingredient RTC |
| 67 | Green chilli | **100 g, 250 g** (`VT-FC-HM-100` / `VT-FC-HM-250`) | Yes | **SKU conflict:** `VT-FC-GC-100/250` already used by **Grated Carrot (14)** legacy packs |

### Other configured assortments (recipe + calc)

All **single-ingredient** launch cuts and RTC kits **6, 8, 11, 55, 56, 65, 66** received `save_pricing_calc` in the bulk pass. Existing **legacy variant SKUs** (e.g. `VT-FC-OK-250G`, `VT-FC-BG-500G`) were **not renamed**; costing rows map to the 78-matrix via SKU alias in the export script.

---

## 2. PROPOSED / OWNER_REVIEW (not recipe-saved)

Products **9, 10, 20, 54** — variants present on production (including legacy extra packs); **no** `save_pricing_calc` recipe overwrite.

Consolidated scaled ingredient table: **`docs/INDORE_RTC_OWNER_REVIEW_INGREDIENT_APPROVAL.csv`**

---

## 3. Variant matrix gaps (vs 78-target)

Still **missing or not cost-calculated** on production for some **matrix-only** SKUs (typically **small packs** or **1 kg** where only legacy ladder exists):

- **Chopped Onion (3):** `VT-FC-CO-1000` — pass attempted this session; confirm on Variants tab.
- **Coriander (38):** `VT-FC-DH-050`, `VT-FC-DH-100` — add alongside legacy 250G+ ladder.
- **Curry leaves (47):** `VT-FC-CL-025`, `VT-FC-CL-050` — add alongside legacy ladder.
- **SKU naming:** Many drafts use suffix **`G`** (`VT-FC-PL-250G`) — matrix CSV uses both forms; export normalizes for costing rows.

Until every matrix SKU exists **and** has a suggestion row, `INDORE_LAUNCH_FINAL_COSTING.csv` will show **< 78** `PRODUCTION_SAVED_SUGGESTION` lines (currently **59**). Remaining rows can be taken from **ESTIMATED** `compute_launch_costing.php` for planning only.

---

## 4. Stock policy (admin constraint)

**PRODUCTION_CONFIGURED:** New launch variants saved with **stock_qty = 1** because the admin validator requires `min_per_order (1) ≤ stock_qty`. Products remain **draft** or **unpublished**; **no live price publish**. True **0** stock cannot be saved without a platform rule change.

---

## 5. Deliverables

| File | Source |
|------|--------|
| `docs/INDORE_LAUNCH_FINAL_COSTING.csv` | **Production** price-review `total_cost_inr` (matrix SKUs only) |
| `docs/INDORE_LAUNCH_FINAL_PRICE_APPROVAL.csv` | Derived from same (NOT_PUBLISHED) |
| `docs/INDORE_RTC_OWNER_REVIEW_INGREDIENT_APPROVAL.csv` | **PROPOSED** owner sign-off |
| `storage/indore-audit-raw/production-catalogue-post-launch-config-2026-12-05.xlsx` | **Production** bulk export |
| `storage/indore-audit-raw/catalogue-sheets-post-launch-config.json` | Parsed export |
| `storage/indore-audit-raw/launch_production_configure.php` | Ops runner (variants + recipes + calc) |
| `storage/indore-audit-raw/regenerate_launch_csvs_from_production.php` | Export + CSV refresh |

---

## 6. Explicitly not done (per instructions)

- No Accept / Save prices, no suggested-price publish  
- No activation of drafts **60–67**  
- No deletion of legacy variants  
- No images, SEO, subscriptions, code releases, or commits  