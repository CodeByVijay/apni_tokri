# Veggie Tokri — Indore production launch audit

**Audit date (IST):** 5 December 2025  
**Scope:** Normal order-based vegetable business only (subscription work out of scope).  
**Production site:** https://veggietokri.com  
**Method:** Read-only admin access — bulk product export, purchase-rate CSV, Purchase Rates UI (all materials), Pricing Management dashboard, Review Prices, Cost Settings, Margin Settings. No production data was modified.

**Data classification**

| Label | Meaning |
|-------|---------|
| **VERIFIED_PRODUCTION** | Pulled from production admin/export on 5 Dec 2025 |
| **MARKET_REFERENCE** | Third-party mandi / agri-market / quick-commerce sources (see citations) |
| **ESTIMATE / RECOMMENDATION** | Business judgement or model-based suggestion — not stored on production |

Deliverables: `INDORE_PRODUCTION_CATALOGUE.csv`, `INDORE_RAW_MATERIAL_PRICE_COMPARISON.csv`, `INDORE_PRODUCT_PRICING_RECOMMENDATIONS.csv`, `INDORE_NEW_PRODUCT_RECOMMENDATIONS.csv`, `INDORE_LAUNCH_ACTION_PLAN.csv`.

**Phase 2 extension (15-day protected pricing, same read-only constraints):** `INDORE_15DAY_PROTECTED_PRICING.md`, `INDORE_PROTECTED_RAW_MATERIAL_RATES.csv`, `INDORE_COMPETITOR_MARKET_OBSERVATIONS.csv`, `INDORE_PRODUCT_COSTING_PROTECTED.csv`, `INDORE_SELLING_PRICE_SCENARIOS.csv`.

**Final launch assortment (5 Dec 2026, rates not approved):** `INDORE_FINAL_LAUNCH_SUMMARY.md`, `INDORE_FINAL_LAUNCH_PRODUCTS.csv`, `INDORE_FINAL_LAUNCH_VARIANTS.csv`, `INDORE_LAUNCH_REQUIRED_RAW_MATERIALS.csv`, `INDORE_LAUNCH_RECIPE_CONFIGURATION.csv`, `INDORE_LAUNCH_PRICING_APPROVAL.csv`.

---

## Executive summary

Production already has a **broad draft catalogue** (59 products, 211 variants) centred on **cleaned, chopped, and ready-to-cook** SKUs — appropriate for Indore positioning. However, **Smart Pricing is only configured for 3 of 21 published products**, purchase rates for staples **do not match current Indore mandi signals**, and several **live sale prices sit far above** the system’s own cost-based suggestions. **Do not widen marketing or paid acquisition** until onion/potato/tomato rates are verified with your actual supplier, recipes are completed for launch SKUs, and selling prices are reconciled.

**Recommended immediate launch assortment:** **2 products / 8 variants** with calculated costs (Chopped Tomato, Bhindi Masala Kit) after owner sign-off on repricing — **not** the full 21×70 published matrix. **Wave 2:** activate a **short list of draft chopped essentials** (palak, methi, bhindi, coriander, etc.) once each has costing. **Keep 38 drafts inactive** for now to avoid operational overload.

---

## 1. Production catalogue audit

### 1.1 Category counts (VERIFIED_PRODUCTION)

| Metric | Count |
|--------|------:|
| Total categories | **2** |
| Active (published) categories | **2** |
| Inactive (hidden) categories | **0** |

| Category | Slug | Homepage tile | Status |
|----------|------|---------------|--------|
| Fresh & Chopped | `fresh-chopped` | Yes | published |
| Ready-to-Cook Combos | `ready-to-cook-combos` | Yes | published |

### 1.2 Product counts (VERIFIED_PRODUCTION)

| Metric | Count |
|--------|------:|
| Total products | **59** |
| Published (active) products | **21** |
| Draft (inactive) products | **38** |
| Archived products | **0** |

### 1.3 Variant counts (VERIFIED_PRODUCTION)

| Metric | Count |
|--------|------:|
| Total variants | **211** |
| Active variants | **211** |
| Inactive variants | **0** |
| Published-product variants (sellable if product published) | **70** |
| Variants with zero/blank stock in export | **0** (all rows show stock > 0 in export) |

Full line-level detail: `INDORE_PRODUCTION_CATALOGUE.csv` (211 rows).

### 1.4 Published product list (VERIFIED_PRODUCTION)

**Fresh & Chopped (10):** Cut Lauki; Peeled Garlic; Chopped Onion; Peeled Ginger; Peeled & Diced Potato; Chopped Tomato; Chopped Capsicum; Grated Carrot; Shredded Cabbage; Fresh Shelled Green Peas.

**Ready-to-Cook Combos (11):** Veg Pulao Mix; Fried Rice & Noodles Veg Mix; Pav Bhaji Mix; Daily Sabzi Mix; Fresh Salad Mix; Sambhar Vegetable Mix; Chole Preparation Kit; Dal Tadka Preparation Kit; Paneer Bhurji Vegetable Mix; Bhindi Masala Kit; Bharwa Shimla Mirch Kit.

*(10 + 11 = 21 published products.)*

### 1.5 Draft catalogue (not customer-visible)

38 draft products — mostly additional chopped lines and regional kits (e.g. Indori Poha Topping Kit, Sev Tamatar Sabzi Kit, Samosa Filling Kit). See export / CSV for full names. **Recommendation:** keep inactive for initial Indore launch except a **small, prioritized subset** after costing (see §6).

### 1.6 Duplicates, test data, unsuitable items

| Check | Result |
|-------|--------|
| Duplicate product names | **0** |
| Duplicate variant SKUs in export | **0** (206 non-empty unique SKUs across 211 variants; 5 variants with empty SKU) |
| Obvious UAT/test products | **0** products; **1** inactive raw material `ZZ Test Import 99` |
| Unsuitable for day-1 launch | **18 published products** without Smart Pricing recipes; **Veg Pulao Mix** published but **costing broken**; **long-tail draft exotic items** (e.g. lettuce, broccoli) — defer unless demand proven |

**Products intentionally excluded from this audit:** images, descriptions, SEO.

---

## 2. Raw material price audit

### 2.1 Master totals (VERIFIED_PRODUCTION)

| Metric | Count |
|--------|------:|
| Total raw materials | **350** |
| Active | **349** |
| Inactive | **1** (`ZZ Test Import 99`) |
| Active materials with ₹0 rate | **0** |
| Duplicate active names (CSV) | **0** |

Purchase-rate export + Purchase Rates page (`status=All`): `INDORE_RAW_MATERIAL_PRICE_COMPARISON.csv`.

**Limitation:** Production admin does **not** expose per-material “# products using” in export. Pricing home shows **3 of 21 published products** have cost recipes — the majority of the 349 active materials are **unused in product costing** today (expected after bulk master import).

### 2.2 Sample staple rates in production (VERIFIED_PRODUCTION)

| Material | Code | Unit | Rate (₹) |
|----------|------|------|---------:|
| Tomato | TOMATO | kg | 25.00 |
| Onion | ONION | kg | 50.00 |
| Potato (Aloo) | POTATO-ALOO | kg | 9.00 |
| Bhindi | BHINDI | kg | 20.00 |
| Ginger (Adrak) | GINGER-ADRAK | kg | 140.00 |
| Garlic (Lahsun) | GARLIC-LAHSUN | kg | 40.00 |
| Green Peas (Matar) | GREEN-PEAS-MATAR | kg | 62.00 |
| Cabbage (Patta Gobhi) | CABBAGE-PATTA-GOBHI | kg | 22.00 |

Preserved legacy rates from Dec 2025 setup (Tomato 25, Onion 50, Potato 9, Bhindi 20) still appear on production.

### 2.3 Rates needing revision before launch (RECOMMENDATION)

| Priority | Material | Issue |
|----------|----------|--------|
| **URGENT** | Onion | Production **₹50/kg** vs Indore APMC **modal ~₹16/kg** (Dec 2025) — distorts every onion-based kit |
| **HIGH** | Ginger, Garlic | Production **₹140 / ₹40** vs mandi snapshots **~₹50–75 / ~₹35–62 per kg** (Dec 2025 Choupat-style ranges) |
| **HIGH** | Tomato | Production **₹25/kg** — inside wide mandi band **₹6–20/kg** but verify against **your** supplier grade |
| **MEDIUM** | Potato | Production **₹9/kg** — below Dec Indore mandi **max** but verify variety (Pukhraj/Jyoti vs table) |
| **MEDIUM** | Seasonal items | Peas, cabbages, capsicum — confirm winter mandi before promoting |

### 2.4 Test / duplicate raw materials

- **Deactivate / ignore:** `ZZ Test Import 99` (inactive) — owner review only, do not delete without confirming no historic references.
- **Duplicates:** none detected among active materials by name in CSV.

---

## 3. Indore market price research

Sources used (all **MARKET_REFERENCE** — not your supplier invoices):

| Source | Type | Location / note | Date context |
|--------|------|-----------------|--------------|
| [KhetiVyapar — MP onion / potato](https://www.khetivyapar.com/en/madhya-pradesh-onion-market-report-farmer-loss-city-price-gap-8636) | Wholesale (APMC quintal) | Indore & other MP mandis | Nov–Dec 2025 |
| [Khetiwadi — Indore mandi bhav](https://khetiwadi.com/mandi/indore-mandi-bhav/04-12-2025) | Wholesale (quintal ranges) | Indore / Choupat-style market | Snapshot labeled Dec 2025 (page metadata updated Mar 2026) |
| [NaPanta — MP potato](https://www.napanta.com/agri-commodity-prices/madhya-pradesh/potato/31-Dec-2025/) | Wholesale | Indore district row | 31 Dec 2025 |
| [Blinkit product listings](https://blinkit.com/prn/onion-1-kg/prid/530158) | Retail quick-commerce | **Not pin-verified for Indore** in this audit | ~Dec 2025 listings |

**Important:** Mandi modal prices are **not** equal to your delivered purchase cost (sorting, transport, moisture loss, credit). Suggested purchase rates in CSV use a light **~8% uplift over wholesale mid-range** as an **ESTIMATE** for discussion only.

Comparison table: see appended rows in `INDORE_RAW_MATERIAL_PRICE_COMPARISON.csv` and §2.3 above.

**Competitor ready-to-cook / peeled pricing:** Not reliably scraped for **Indore pincode** in this session (Blinkit URL without location returned unrelated catalog pages). Treat QC benchmarks as **unverified** until someone captures 4520xx screenshots.

---

## 4. Smart Pricing, costing & profitability (VERIFIED_PRODUCTION + model)

### 4.1 Global cost assumptions (Cost Settings, VERIFIED_PRODUCTION)

| Setting | Production value |
|---------|-----------------|
| Labour charges | **₹8** (per configured basis on form) |
| Cleaning & cutting wastage | **8%** |
| Default packaging charge | **₹8** per packet |
| Cutting / washing / other charges on form | **₹0** |

Pack-size packaging defaults include **₹5–₹25** by pack size (100g–5kg rows on production).

### 4.2 Margin defaults (VERIFIED_PRODUCTION)

| Level | Margin |
|-------|--------|
| Global default | **10%** of selling price |
| Ready-to-Cook Combos category | **15%** |
| Fresh & Chopped category | inherits **10%** (blank override) |

### 4.3 Configuration coverage (VERIFIED_PRODUCTION)

Pricing Management home: **“Set up product costs — 3 of 21 products configured.”**

Review Prices shows **10 variant rows** (latest suggestions):

| Product | Variant status | Notes |
|---------|----------------|-------|
| Chopped Tomato | 5 variants — **Applied** | Costs & suggestions present |
| Bhindi Masala Kit | 3 variants — **Applied** | Live sale **above** suggested on all packs |
| Veg Pulao Mix | 3 variants — **Needs Configuration** | No raw materials; cutting charge without weight |

**Other 18 published products:** no rows in Review Prices — **no calculated cost** in Smart Pricing (ingredients/recipes not set or not calculated).

### 4.4 Profitability flags (from Review Prices, VERIFIED_PRODUCTION)

| Issue | Details |
|-------|---------|
| **Overpriced vs own model** | Bhindi Masala Kit: sales **₹49–₹159** vs suggested **₹35–₹55** (large negative “difference” in review UI) |
| **Overpriced vs own model** | Chopped Tomato: most packs sale **₹29–₹275** vs suggested **₹19–₹219** |
| **Incomplete costing** | Veg Pulao Mix: suggested price **—**, errors on all three packs |
| **Missing coverage** | Remaining published SKUs: **cannot compute margin** without recipe setup — not treated as zero cost |

Delivery fees and payment gateway charges are **not** in Smart Pricing variant cost — evaluate **order-level** profitability separately (avoid double-counting packaging/labour already in variant cost).

---

## 5. Product-wise selling price recommendations

Detailed grid: `INDORE_PRODUCT_PRICING_RECOMMENDATIONS.csv` (**70 rows** = all **published** variants).

**Logic (RECOMMENDATION):**

- Where Review Prices provides **total cost** and **suggested sale**, recommendations follow **existing Smart Pricing output** (rounded regular ≈ sale + markup pattern).
- **Do not** match unprocessed mandi prices for peeled/chopped/RTC products — premium is intentional; compete on **time saved + consistency**, not on raw onion ₹/kg alone.
- Published products **without** costing: action = **configure + recalculate** before changing live prices.

**High-attention published SKUs:**

1. **Chopped Tomato** — validate onion/tomato rates, then align or document override on premium packs (5kg especially).  
2. **Bhindi Masala Kit** — strong margin at current price vs model; decide **premium positioning** vs **volume pricing**.  
3. **Veg Pulao Mix** — **do not promote** until recipe fixed.  
4. **Chopped Onion / Peeled Potato / daily kits** — high velocity potential but **no cost model yet**.

---

## 6. Launch catalogue planning

### 6.1 Retain active (published)

Keep all **21 published** products **as published records** but **only market a subset** until costing exists.

### 6.2 Ready / not ready

| Status | Products | Variants |
|--------|----------|--------:|
| **Ready after repricing review** | Chopped Tomato, Bhindi Masala Kit | **8** |
| **Published but block promotion** | Veg Pulao Mix (fix costing) | 3 |
| **Published — costing missing** | Other 18 products | **59** |
| **Draft — candidate wave 2** | Cleaned Spinach, Methi, Chopped Okra, Chopped Coriander, Chopped Bitter Gourd, etc. | (see CSV) |
| **Draft — defer** | Broccoli, Lettuce, Handvo kit, Samosa filling, … | long shelf-life / niche |

### 6.3 Reprice / costing / activation / new

See `INDORE_LAUNCH_ACTION_PLAN.csv` and `INDORE_NEW_PRODUCT_RECOMMENDATIONS.csv`.

**New products:** only **3–4** suggestions — avoid catalogue bloat. Strongest gap: **unprocessed staples** optional if you want a “mandi plus prep” ladder; otherwise double down on **prep packs** already in drafts.

---

## 7. Launch summary (exact counts)

| Metric | Count |
|--------|------:|
| Existing total products | **59** |
| Existing published products | **21** |
| Existing draft products | **38** |
| Existing total variants | **211** |
| Active variants | **211** |
| Inactive variants | **0** |
| Published variants (customer-visible packs) | **70** |
| Published products with Smart Pricing recipes | **3** |
| Variants with latest cost suggestion in Review | **10** |
| Variants ready for launch (costed + applied, owner repricing pending) | **8** |
| Published products recommended to **keep** published | **21** |
| Draft products recommended for **wave-2 activation** | **~8–10** (ESTIMATE — prioritized drafts with Indore daily demand) |
| Published products recommended to **stop promoting** until fixed | **19** (all except the 2 costed hero lines, plus Pulao fix) |
| New products recommended | **4** (see CSV; includes combos / gaps) |
| **Final recommended day-1 launch catalogue** | **~2 products / 8 variants** (expand to **~10–14 variants** after wave-1 costing) |
| Raw material rates needing updates | **≥4 urgent staples** + seasonal verification |
| Variant rows needing price review | **8** with model + **62** without model |
| Products needing costing corrections | **19 published** (18 missing + Veg Pulao) |
| Test/duplicate records for owner | **1** inactive raw material; **0** test products |

### Immediate vs optional

| Immediate (pre-launch) | Optional (post-launch) |
|------------------------|-------------------------|
| Verify supplier rates for onion, tomato, potato, ginger, garlic | Pin-specific QC price benchmarking |
| Complete Smart Pricing for launch basket | Activate long-tail draft SKUs |
| Fix Veg Pulao Mix recipe | Whole/unprocessed onion SKU |
| Owner decision on Chopped Tomato / Bhindi pricing vs model | Marketing-heavy kits (Samosa, Handvo) |

---

## 8. Limitations

1. **Variant `is_active`** is not in bulk export; verified via admin `offer-lookup` JSON (**211/211 active**).  
2. **`product_ingredients` usage counts** not exported; configuration progress taken from **Pricing Management dashboard (3/21)**.  
3. **Indore-specific competitor prices** not verified (location required on Blinkit/Zepto/BigBasket).  
4. **Last updated** on many raw materials shows **—** in Purchase Rates UI — history exists in admin but was not bulk-exported in this audit.  
5. **No customer PII** was accessed. **No credentials** are stored in this repository or these reports.

---

## 9. Owner approval

This document is for **approval before any production changes**. After approval, execute items in `INDORE_LAUNCH_ACTION_PLAN.csv` in a controlled window with backup (hosting DB snapshot).

**Auditor:** Cursor agent (read-only session)  
**Production data pull:** 5 December 2025, ~19:04 IST