# Indore launch — consolidated report (rates batch 2 + recipe configuration)

**Date (IST):** 5 December 2026  
**Environment:** https://veggietokri.com production (Purchase Rates only)  
**Scope completed:** Second owner-approved purchase-rate import (**10** materials). Recipe configuration prepared for **40** launch products. **No** selling prices, recipes on production, labour/packaging settings, margins, stock, variants, or publication status changed.

---

## 1. Purchase rate update — batch 2

### Method

1. Pre-batch snapshot on disk: `storage/indore-audit-raw/purchase-rates-backup-2026-12-05_pre-batch2-production-export.csv` (copy of post–batch-1 verified export).  
2. Import file: `storage/indore-audit-raw/purchase-rates-import-approved-batch2-2026-12-05.csv`  
3. Production: **Upload → preview (10 changes) → Confirm and save** via Purchase Rates CSV workflow.  
4. Post-import verification: live export + Purchase Rates UI (IDs, names, units, `current_rate`).

### Results (all **VERIFIED**)

| ID | Material | Code | Unit | Previous ₹/kg | Approved ₹/kg | After (live) |
|---:|----------|------|------|--------------:|--------------:|-------------:|
| 23 | Green Peas (Matar) — **shelled** | GREEN-PEAS-MATAR | kg | 62.00 | **72.00** | **72.00** |
| 38 | Ridge Gourd (Turai) | RIDGE-GOURD-TURAI | kg | 30.00 | **37.00** | **37.00** |
| 44 | Round Gourd (Tinda) | ROUND-GOURD-TINDA | kg | 32.00 | **39.00** | **39.00** |
| 73 | Spring Onion | SPRING-ONION | kg | 45.00 | **52.00** | **52.00** |
| 66 | Curry Leaves (Kadi Patta) | CURRY-LEAVES-KADI-PATTA | kg | 120.00 | **127.00** | **127.00** |
| 26 | Lemon | LEMON | kg | 45.00 | **52.00** | **52.00** |
| 69 | Mustard Leaves (Sarson) | MUSTARD-LEAVES-SARSON | kg | 32.00 | **39.00** | **39.00** |
| 72 | Bathua | BATHUA | kg | 32.00 | **39.00** | **39.00** |
| 233 | Cumin Seeds (Jeera) | CUMIN-SEEDS-JEERA | kg | 220.00 | **227.00** | **227.00** |
| 236 | Coriander Seeds | CORIANDER-SEEDS | kg | 75.00 | **82.00** | **82.00** |

### Explicitly unchanged (per owner)

| ID | Material | Rate ₹/kg |
|---:|----------|----------:|
| 50 | Ash Gourd (Petha) | **18.00** |
| 228 | Ghee | **520.00** |

### Cumulative launch materials on protected/production rates

- **Batch 1:** 20 materials (`docs/INDORE_PRODUCTION_RAW_MATERIAL_UPDATE.md`).  
- **Batch 2:** 10 materials (above).  
- **Launch-relevant purchase rates:** all **30** non-spice-reserve materials now align with owner-approved protected costing **except** Ash Gourd (intentionally held) and Ghee (unchanged). Seed materials (cumin/coriander) updated for **future** kit mapping only — **not** wired into any production recipe yet.

### Audit files

| File | Purpose |
|------|---------|
| `purchase-rates-backup-2026-12-05_pre-batch2-production-export.csv` | Pre–batch-2 reference |
| `purchase-rates-import-approved-batch2-2026-12-05.csv` | Import used |
| `purchase-rates-after-batch2-2026-12-05_verified-via-live-export.csv` | Full **349**-row snapshot aligned to live post-import |

---

## 2. end59 rounding — code behaviour & ₹19.12 example

### Engine rule (read-only inspection)

`PricingCalculator::roundUpWholeRupee59()` (`includes/pricing/price_calculator.php`):

1. Start from `ceil(minPrice)` whole rupees (e.g. **19.12 → 20**, not 19).  
2. Increment until the last digit is **5** or **9**.  
3. Therefore **19.12 → 25**, **24.44 → 25**, **17.90 → 19**.

`scripts/test-pricing-whole-rupee.php` and `scripts/test-pricing-calculator.php` assert this table (run locally when disposable DB available; also verified inline):

```text
roundUp(19.1222, end59) = 25
roundUp(17.90, end59)     = 19
```

### Was ₹19.12 → ₹19 a reporting mistake or a bug?

**Reporting mistake** in the prior narrative example — not an engine defect.

- At **old** tomato cost, total **₹14.58** → unrounded sell **₹16.20** → end59 **₹19** (correct).  
- At **new** tomato **₹35/kg**, total **₹17.21** → unrounded **₹19.12** → engine **₹25**, not ₹19.  
- The earlier text treated **19.12** as if **₹19** already satisfied end59 because the **last digit is 9**; the code **never** uses the pre-ceil fractional price’s last digit — it always ceils to a whole rupee first.

**Do not modify the engine** until product/commercial review; recalculated Review Prices will show higher suggested tomato packs after rate + correct rounding.

---

## 3. Recipe configuration rules (for admin Product Costing)

| Rule | Action |
|------|--------|
| **Cut Lauki** | Map to **Bottle Gourd (Lauki)** `BOTTLE-GOURD-LAUKI` **ID 32** — **not** Ash Gourd ID 50. |
| **Green peas** | **Shelled** `GREEN-PEAS-MATAR` **ID 23** only. |
| **Cumin / coriander spice** | **Seeds only:** `CUMIN-SEEDS-JEERA` ID **233**, `CORIANDER-SEEDS` ID **236** — not leaves, not powders. |
| **Spices in kits** | Add seed lines **only** if the sellable SKU actually contains them. Current **40** launch RTC recipes use **vegetables only** (no cumin/coriander seed lines). |

Deliverable: **`docs/INDORE_LAUNCH_RECIPE_CONFIGURATION_FINAL.csv`**

- **29** single-ingredient fresh products: `usable_qty` = variant finished pack weight (g); `variant_scope_id` **0**; `wastage_pct` per row.  
- **11** RTC products: multi-ingredient **base** recipes with grams for baseline pack (2-serving or smallest launch pack); scale larger variants with `recipe_multiplier` or variant-scoped overrides (Bhindi: 300g / 600g / 1000g verified).  
- Status **READY_FOR_ADMIN** — for entry in Smart Pricing → Product Costing; **not** applied on production in this task.

### Variant finished weights

Use **`docs/INDORE_FINAL_LAUNCH_VARIANTS.csv`** (`retain_active` / `add_new` rows) for `variant_cost_settings.qty` + `qty_unit` (typically **g** or **kg**). Single-ingredient rows: set ingredient **usable** quantity equal to finished net pack weight.

### Products with costing already on production

| Product | Notes |
|---------|--------|
| Chopped Tomato | Recipe + suggestions exist — **recalculate** after batch 1 tomato rate; expect end59 **₹25** class suggestions on 250g at new cost (not ₹19). |
| Bhindi Masala Kit | Recipe exists — **recalculate** after batch 1 bhindi rate. |
| Veg Pulao Mix | Review Prices showed **needs_configuration** — use RTC block in recipe CSV. |

---

## 4. Recommended next steps (product configuration)

1. **Product Costing (admin):** Enter `INDORE_LAUNCH_RECIPE_CONFIGURATION_FINAL.csv` per product; fix **Cut Lauki** material to ID **32**.  
2. **Review Prices:** Run **Calculate prices** for configured SKUs; review suggestions; **do not** Save prices until sign-off.  
3. **Storefront:** Selling prices unchanged until explicit publish.  
4. **Optional:** Remove erroneous **Ash Gourd** mapping from product 1 when editing recipe (material swap only — no catalogue deletion).

---

## 5. Out of scope (confirmed not done)

- Application code, migrations, commits, pushes, deployments  
- Labour, packaging, margin, wastage globals  
- Variant `price` / `sale_price`, stock, publication status  
- Publishing calculated prices

---

## 6. Quick reference — launch material IDs (purchase unit kg)

| ID | Code | Use |
|---:|------|-----|
| 32 | BOTTLE-GOURD-LAUKI | Cut Lauki |
| 23 | GREEN-PEAS-MATAR | Peas (shelled) |
| 233 | CUMIN-SEEDS-JEERA | Spice (kits only if applicable) |
| 236 | CORIANDER-SEEDS | Spice (kits only if applicable) |
| 50 | ASH-GOURD-PETHA | **Do not** use for Cut Lauki |

(Full launch set: batch 1 + batch 2 update docs and `purchase-rates-after-batch2-2026-12-05_verified-via-live-export.csv`.)