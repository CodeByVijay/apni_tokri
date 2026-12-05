# Indore launch — final production verification

**Generated:** 2025-12-05 (IST session, final configuration pass)  
**Production:** https://veggietokri.com

## Executive summary

| Area | Result |
|------|--------|
| Launch products | **40** configured |
| Launch matrix variants (78 SKUs) | **78 / 78** on production; **stock = 100** on each matrix SKU |
| Smart Pricing suggestions (`save_pricing_calc`) | **78 / 78** matrix rows in `docs/INDORE_LAUNCH_FINAL_COSTING.csv` |
| RTC recipes **9, 10, 20, 54** | **Saved** (owner-approved veg mixes incl. ginger/garlic on Dal Tadka) |
| Standard attributes (6) | **40 / 40** (prior session) |
| SEO meta title + description | **40 / 40** (product admin SEO tab; no keywords/OG fields on product form) |
| Draft launch products activated | **0** (**25** remain `draft`) |
| Selling prices published | **0** (suggestions only) |
| Automated verification issues | **0** |

## 1. Recipes & Smart Pricing

- **9 Indori Poha Topping Kit** — multi-ingredient RTC; baseline 90g scaled to **200g** pack (`VT-RC-IPT-200`).
- **10 Upma Vegetable Mix** — scaled to **200g** / **400g** (`VT-RC-UVM-200/400`).
- **20 Dal Tadka Preparation Kit** — onion, tomato, **peeled garlic**, **peeled ginger**; **200g** / **500g** (`VT-RC-DTK-200/500`).
- **54 Masala Khichdi Kit** — vegetable-only mix (potato, peas, carrot, onion); **2s / 4s** (`VT-RC-MKK-2S/4S`).
- Full **pricing-only** pass run on all launch-matrix parent products; export shows **78** costing rows / **234** price-scenario rows.

**Logs:** `launch-config-log-2026-12-05-144831.jsonl` (RTC save), `launch-config-log-2026-12-05-144902.jsonl` (pricing refresh).

## 2. Stock

- **78** launch-matrix SKUs set to **stock quantity 100** (configured inventory; not warehouse-verified).
- Non-matrix / legacy variants (e.g. tomato **2kg / 5kg**, DSM **250g**, bhindi **6-serving**) were **not** modified.
- **PID 1** matrix SKUs were already at **100** before this pass.

**Log:** `storage/indore-audit-raw/launch-stock-log-2026-12-05-145128.jsonl`

**Storefront availability note:** Production admin does **not** expose `variant_is_active` (undeployed). Purchasability is driven by **published parent + stock + live variant prices**. **25** launch products remain **draft** (not on storefront). **15** published launch products may show matrix packs **in stock** at **current list/sale prices** until approved prices are published — align with owner before marketing.

## 3. SEO

- Unique **meta_title** + **meta_description** saved for all **40** products (`action=save_seo`).
- **Supported fields:** meta title (≤70), meta description (≤160), allow indexing checkbox.
- **Not supported** on product edit form: meta keywords, Open Graph title/description (site resolver falls back to meta title/description).
- **Slugs unchanged** (bulk export vs prior catalogue).
- Example live: [Chopped Tomato](https://veggietokri.com/product/chopped-tomato) title **Fresh Chopped Tomato in Indore | Veggie Tokri**.

**Log:** `storage/indore-audit-raw/launch-seo-log-2026-12-05-145130.jsonl`  
**Data:** `storage/indore-audit-raw/launch_seo_data.php`

## 4. Attributes & ingredients

- Six standard attributes on all **40** products (prior pass).
- Managed **Ingredients** line syncs from costing lineup (no duplicate **Ingredients** attribute rows detected in verification scrape).
- Customer PDP **Product information** shows standard attributes; **Ingredients** from managed sync where configured.

## 5. Publication status (40 launch products)

| Status | Count | Notes |
|--------|------:|-------|
| **published** | **15** | Retained per launch plan (e.g. tomato, onion, RTC kits on site) |
| **draft** | **25** | Includes **60–67**, herbs, leafies, **9–10**, **54–55**, etc. — **not activated** |

## 6. Artifacts

| File | Purpose |
|------|---------|
| `storage/indore-audit-raw/production-catalogue-post-launch-config-2026-12-05.xlsx` | Final production export |
| `storage/indore-audit-raw/catalogue-sheets-post-launch-config.json` | Parsed export |
| `docs/INDORE_LAUNCH_FINAL_COSTING.csv` | **78** matrix cost rows |
| `docs/INDORE_LAUNCH_FINAL_PRICE_APPROVAL.csv` | **234** margin scenarios (25/30/35%), not published |
| `docs/INDORE_LAUNCH_FINAL_PRODUCTION_VERIFICATION.json` | Machine-readable check summary |

## 7. Owner next steps (outside this session)

1. **Publish** approved selling prices from `INDORE_LAUNCH_FINAL_PRICE_APPROVAL.csv` when ready.
2. **Activate** draft launch products individually after price/stock sign-off.
3. Confirm **shelf-life** provisional lines and **allergen** cross-contact wording on customer PDPs.
4. Upload product **images** manually (intentionally not changed here).
5. Optional: deploy admin **`variant_is_active`** control to hard-hide matrix packs on published parents until price approval.