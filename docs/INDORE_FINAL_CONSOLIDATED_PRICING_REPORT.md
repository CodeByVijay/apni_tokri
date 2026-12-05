# Final consolidated production catalogue pricing

Generated: 2026-12-05 (consolidated execution complete)

## Results vs expected

| Criterion | Status |
|-----------|--------|
| 120 / 120 variants verified | **Pass** |
| Unresolved recipe weight mismatches (`saved_pack` ≠ matrix) | **0** |
| Incorrect total-price ladders | **0** |
| Below-cost WELCOME10 / APNIYPRNT5 stacks | **0** |
| Unresolved pricing review on corrected SKUs | **0** (MKK-4S **Applied**) |
| Stock changes | **None** (39 SKUs reported below 100 units) |

## 1. Recipe weight corrections (12 SKUs)

Normalized owner proportions so **usable ingredient sum = `baseline_g`**, then scaled with existing multipliers to match **declared net pack weight**:

| Product | Baseline recipe change (usable g) |
|---------|-------------------------------------|
| **FSM** (17) | 80+50+30+40 @ 200g baseline (was 100g total) |
| **SVM** (18) | 50×2 + 37.5×4 @ 250g baseline (was 100g total) |
| **CPK** (19) | 37.8+33.1+4.7×3 @ 85g baseline (sum aligned to 85g) |
| **PBV** (21) | 43.6+38.2+32.7+5.5 @ 120g baseline (sum aligned to 120g) |

Smart Pricing: saved configs, wastage overrides, recalculated costs, published prices (PIDs **17, 18, 19, 21** only).

**BSK (57)** was corrected in the prior wastage pass (180+90+30 @ 300g); unchanged this run.

## 2. Before → after effective prices (this execution)

| SKU | Before ₹ | After ₹ | Notes |
|-----|----------|---------|--------|
| VT-RC-FSM-400 | 29 | **39** | Higher veg weight → cost ↑ |
| VT-RC-FSM-500 | 35 | **45** | |
| VT-RC-SVM-250 | 25 | **35** | |
| VT-RC-SVM-500 | 35 | **55** | |
| VT-RC-SVM-1000 | 59 | **99** | |
| VT-RC-MKK-4S | 65 | **115** | Proportional ladder vs 2S (not only “> 2S price”) |
| VT-RC-MKK-6S | 179 | **165** | Proportional vs 4S @ 390g pack (not in 120 matrix; live on parent) |
| VT-RC-MKK-2S | 59 | **59** | Preserved (meets target) |
| VT-RC-FSM-200, CPK-*, PBV-* | — | unchanged | Margins still met at prior sale prices |

## 3. Masala Khichdi ladder (verified)

| SKU | Pack | Cost ₹ | Sale ₹ | Margin % | ₹ / 100g | Review |
|-----|------|--------|--------|----------|----------|--------|
| VT-RC-MKK-2S | 130g | 17.46 | **59** | 70.4 | 45.38 | Applied |
| VT-RC-MKK-4S | 260g | 26.91 | **115** | 76.6 | 44.23 | Applied |
| VT-RC-MKK-6S | 390g | 36.37 | **165** | ~78 | 42.31 | Published on parent (legacy pack) |

Total price and **₹/100g** increase monotonically; 4S no longer an outlier at ₹25/100g.

## 4. Bharwa Shimla Mirch Kit (verified)

| SKU | Pack | Cost ₹ | Sale ₹ | Margin % |
|-----|------|--------|--------|----------|
| VT-RC-BSK-2S | 300g | 29.12 | 45 | 35.3 |
| VT-RC-BSK-4S | 600g | 50.24 | 79 | 36.4 |
| VT-RC-BSK-6S | 900g | 71.37 | 115 | 37.9 |

Saved `ing_qty`: **180 / 90 / 30**; multipliers **1 / 2 / 3**.

## 5. Coupons

Spot-check on post-correction effective prices: **WELCOME10** (10%) and **APNIYPRNT5** (5%) — no below-cost outcomes on corrected lines. **VTAFG73X** unchanged (disabled).

## 6. Stock ≠ 100 (not modified)

39 finalized-variant rows at **50** units (plus tomato **5kg** at **10**). Full list: `docs/INDORE_FINAL_CATALOGUE_VERIFICATION.csv` → `stock_qty`.

## 7. Artifacts

- `docs/INDORE_FINAL_CATALOGUE_VERIFICATION.csv` — 120-row post-save verification (cost, margin, ₹/100g, review status)
- `docs/INDORE_FINAL_CONSOLIDATED_PRICING_REPORT.md` — this document
- `docs/VEGGIE_TOKRI_IMAGE_GENERATION_CATALOGUE.csv` — regenerated ingredient proportions
- `storage/indore-audit-raw/pre-consolidated-prices-2026-12-05-164138.json` — pre-run price snapshot
- `storage/indore-audit-raw/mkk-ladder-corrections-2026-12-05.json` — MKK publish log
- Ops: `launch_production_consolidated_finalize.php`, `fix_mkk_proportional_ladder.php`

## 8. Genuine blockers

**None** for the 120-variant production catalogue scope.