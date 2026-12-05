# Indore market research & 15-day protected pricing

> **Correction (5 December 2026):** Earlier drafts used **December 2025** collection dates and **stale mandi snapshots** as if they were current Indore market prices. That was incorrect. **Do not** lower production costing (e.g. onion **₹50/kg**) using unverified historical mandi data. Until **current supplier quotations** and **Dec 2026** Indore QC captures exist, treat **production purchase rates as the reference** and use **protected rate = production + volatility buffer** only for planning. Superseded for launch approval by **`INDORE_LAUNCH_REQUIRED_RAW_MATERIALS.csv`** (launch subset only).

**Extension of production catalogue audit · IST collection window:** 5 December 2026 (production export snapshot; QC largely not re-collected)  
**Production:** https://veggietokri.com (read-only — **no rates or selling prices were updated**)  
**Storefront signal:** “Deliver to Indore” (admin Settings pincode field empty in scrape — **owner should set exact service PIN** for repeatable QC checks).

This document follows the **approval sequence** requested for owner review before any production changes.

| Step | Deliverable |
|------|-------------|
| 1 | Raw material market comparison → `INDORE_COMPETITOR_MARKET_OBSERVATIONS.csv` + §1 below |
| 2 | Protected raw material rates → `INDORE_PROTECTED_RAW_MATERIAL_RATES.csv` (349 active materials) |
| 3 | Product costing & stress tests → `INDORE_PRODUCT_COSTING_PROTECTED.csv` |
| 4 | Selling price scenarios (25/30/35%) → `INDORE_SELLING_PRICE_SCENARIOS.csv` |
| 5 | Activation → §5 + prior `INDORE_LAUNCH_ACTION_PLAN.csv` |
| 6 | New products → `INDORE_NEW_PRODUCT_RECOMMENDATIONS.csv` (unchanged) |
| 7 | Launch catalogue → `INDORE_PRODUCTION_CATALOGUE.csv` + §7 |

**Regenerator (local):** `/tmp/indore_phase2_reports.php` · breakdown source: `storage/indore-audit-raw/cost-breakdowns-production.json`

---

## 1. Raw material market comparison (Indore)

### 1.1 Quick-commerce (Blinkit, Zepto, Instamart, BigBasket)

| Channel | Indore-priced veg catalogue? | Notes (5 Dec 2025 session) |
|---------|------------------------------|----------------------------|
| **Blinkit** | **No** | Default/geo showed **Gurugram-class** catalog; Indore pin not confirmed; automation API **403**. |
| **Zepto** | **Not verified** | `?pincode=452001` loads home; UI still **“Select Location”**; onion PDP title showed **~₹59/kg** once (**TITLE_ONLY**, pin unconfirmed); search requires login. |
| **Swiggy Instamart** | **No** | `/instamart/city/indore` → **instamart.in** landing without priced Indore assortment. |
| **BigBasket** | **No** | PDP **Access Denied** (WAF). |

**Policy applied:** competitor QC columns in `INDORE_PROTECTED_RAW_MATERIAL_RATES.csv` are **`UNAVAILABLE`** where Indore serviceability was not proven. **No other-city prices** were copied into Indore columns.

### 1.2 Indore wholesale / mandi (MARKET_REFERENCE)

These are **modal / range wholesale** signals — **not** your delivered purchase cost and **not** quick-commerce retail.

| Staple | Indore reference (₹/kg) | Source |
|--------|-------------------------|--------|
| Onion | modal **~16** (band 14–18) | [KhetiVyapar MP onion / Indore APMC](https://www.khetivyapar.com/en/madhya-pradesh-onion-market-report-farmer-loss-city-price-gap-8636) Dec 2025 |
| Tomato | **6–20** | [Khetiwadi Indore mandi bhav](https://khetiwadi.com/mandi/indore-mandi-bhav/04-12-2025) Dec 2025 snapshot |
| Potato | **4–12** | [NaPanta MP potato Indore row](https://www.napanta.com/agri-commodity-prices/madhya-pradesh/potato/31-Dec-2025/) 31 Dec 2025 |
| Ginger | **50–75** | Khetiwadi quintal range Dec 2025 |
| Garlic (medium) | **35–62** | Khetiwadi quintal range Dec 2025 |
| Bhindi | **18–35** (ESTIMATE) | Owner verify Choupat / retail |

Structured rows: `INDORE_COMPETITOR_MARKET_OBSERVATIONS.csv`.

### 1.3 Local Indore retail

**Not machine-collected** in this session. Recommended owner action: screenshot 5–8 staple SKUs (onion, tomato, potato, bhindi, ginger, garlic) from **one neighbourhood sabzi vendor near the store** on the same day as supplier invoice review.

---

## 2. Recommended protected raw material rates (15-day)

**File:** `INDORE_PROTECTED_RAW_MATERIAL_RATES.csv` — **all 349 active** purchase units.

### 2.1 Method (RECOMMENDATION — not on production)

1. **Estimated procurement (₹)**  
   - If Indore wholesale band known: `mid(quintal range) × 1.08 + ₹2/kg` logistics/sorting uplift (**ESTIMATE**).  
   - Else: **production purchase rate** as placeholder with **`OWNER_VERIFY`** in `procurement_notes`.

2. **Volatility buffer (₹/kg on kg materials)**  
   - **High** (onion, tomato, potato, ginger, garlic, leafy, bhindi, peas, etc.): **+₹10/kg**  
   - **Medium:** **+₹7/kg**  
   - **Low / non-kg:** **+₹5/kg** or **5%** of estimate  

3. **Protected costing rate** = estimated procurement **+** buffer (designed to absorb roughly **₹5–10/kg** swings for ~15 days without immediate selling-price changes).

### 2.2 Staple worked examples (vs production 5 Dec 2025)

| Material | Production ₹/kg | Est. procurement ₹/kg | Buffer | **Protected ₹/kg** |
|----------|----------------:|----------------------:|-------:|-------------------:|
| Tomato | 25.00 | 16.04 | 10 | **26.04** |
| Onion | 50.00 | 19.28 | 10 | **29.28** |
| Potato | 9.00 | 8.64 | 10 | **18.64** |
| Ginger | 140.00 | 69.50 | 10 | **79.50** |
| Garlic | 40.00 | 54.38 | 10 | **64.38** |
| Bhindi | 20.00 | 30.62 | 10 | **40.62** |

**Urgent owner checks:** production **onion ₹50** and **ginger ₹140** are far above mandi-shaped estimates; protected rates above assume **supplier-verified** landed cost, not mandi modal alone.

**Do not apply** these columns in admin until you explicitly approve.

---

## 3. Product costing & profitability (Smart Pricing math)

**Coverage:** Only products with **VERIFIED_PRODUCTION** cost breakdowns from Review Prices (5 Dec 2025). Operating charges match production (**labour, cutting, packaging, wastage expansion** on purchased weight).

**Engine rules mirrored offline:**  
`sale = roundUp59(totalCost / (1 − margin%))` · regular = sale × **(1 + 45% markup)** (production markup observed in review UI).

**Files:** `INDORE_PRODUCT_COSTING_PROTECTED.csv` · inputs in `storage/indore-audit-raw/cost-breakdowns-production.json`

### 3.1 Chopped Tomato (protected tomato **₹26.04/kg**)

| Pack | Protected cost | Rec. sale @ **10%** target* | Live sale | Stress flag |
|------|---------------:|----------------------------:|----------:|-------------|
| 250g | ₹14.85 | ₹19 | ₹29 | +₹10/kg on tomato → still ≥10% at ₹25 |
| 500g | ₹25.70 | ₹29 | ₹39 | +₹5/kg → ₹35 recommended |
| 1kg | ₹46.34 | ₹55 | ₹55 | **Live sale fails 10% target if tomato +₹5/kg** |
| 2kg | ₹86.81 | ₹99 | ₹110 | Thin margin; watch +₹10/kg stress |
| 5kg | ₹217.05 | ₹245 | ₹275 | Large packs **sensitive** to +₹10–15/kg |

\*Category/product override on production is **10%**, not 25–35%.

### 3.2 Bhindi Masala Kit (protected bhindi **₹40.62/kg** — recipe shows bhindi only in costing UI)

| Pack | Protected cost | Rec. sale @ **15%** | Live sale |
|------|---------------:|--------------------:|----------:|
| 2-serving | ₹33.03 | ₹39 | ₹49 |
| 4-serving | ₹48.08 | ₹59 | ₹95 |
| 6-serving | ₹68.28 | ₹85 | ₹159 |

**Stress (+₹5–15/kg on bhindi):** variants remain above **~15% margin** at recommended rounded prices; **live prices are far above** model — margin risk is **demand/conversion**, not cost spike.

### 3.3 Veg Pulao Mix — **INCOMPLETE**

No raw materials configured; `total_cost` reflects **packaging/labour only (₹18)**. **Do not use** for pricing decisions until recipe is fixed.

### 3.4 Other 18 published products

No ingredient mapping in Smart Pricing — **no protected costing rows**. Same status as Phase 1 audit.

**Order-level:** delivery fees, payment charges, and cart coupons are **out of variant Smart Pricing** — evaluate separately on basket margin.

---

## 4. Recommended selling prices

**File:** `INDORE_SELLING_PRICE_SCENARIOS.csv` — scenarios at **25%, 30%, 35%** on **protected** total cost (rounded **end59**, 45% regular markup).

### Illustrative (protected cost base)

| Product | Variant | Cost | @25% sale / regular | @30% | @35% |
|---------|---------|-----:|---------------------|------|------|
| Chopped Tomato | 1kg | ₹46.34 | ₹65 / ₹94.25 | ₹69 / ₹100.05 | ₹75 / ₹108.75 |
| Bhindi Kit | 2-serving | ₹33.03 | ₹45 / ₹65.25 | ₹49 / ₹71.05 | ₹55 / ₹79.75 |

**Commercial recommendation:** align **public sale** with production margin policy (**10%** Fresh & Chopped, **15%** RTC) **after** owner confirms protected material rates — the 25–35% table is strategic **headroom**, not current admin defaults.

**Competitor RTC/chopped benchmarks:** unavailable for Indore QC this session; do not benchmark against unverified national listings.

---

## 5. Existing product activation (unchanged logic, updated costing view)

| Tier | Action |
|------|--------|
| **Launch after rate approval** | **Chopped Tomato** (repriced to model), **Bhindi Masala Kit** (repriced — live currently high) |
| **Block** | **Veg Pulao Mix** until materials + weights configured |
| **Hold** | Other **18 published** SKUs until recipes + protected rates applied |

Detail: `INDORE_LAUNCH_ACTION_PLAN.csv`, `INDORE_PRODUCT_PRICING_RECOMMENDATIONS.csv`.

---

## 6. New product recommendations

No change from Phase 1 — see `INDORE_NEW_PRODUCT_RECOMMENDATIONS.csv` (prioritized chopped essentials once costing exists).

---

## 7. Final launch catalogue

**211 variants / 21 published products** — full matrix: `INDORE_PRODUCTION_CATALOGUE.csv`.

**Day-1 commercial SKU count (recommendation):** **8 variants / 2 products** after owner approves §2 rates and §4 prices — not full 70 published packs.

---

## Owner approval checklist

- [ ] Confirm **service pincode / address** in admin Settings; re-capture QC screenshots at that pin.  
- [ ] Verify **supplier invoices** against `estimated_procurement_inr` (especially onion, ginger, garlic).  
- [ ] Approve **`protected_costing_rate_inr`** column (or edit CSV and return).  
- [ ] Approve **selling prices** per variant (costing CSV + scenarios).  
- [ ] Only then: update Purchase Rates → recalculate Review Prices → Save Prices (production action — **not done in this audit**).

---

## Related documents

- `INDORE_PRODUCTION_LAUNCH_AUDIT.md` — Phase 1 consolidated audit (5 Dec 2025)  
- `INDORE_RAW_MATERIAL_PRICE_COMPARISON.csv` — production export + mandi appendix  
- `storage/indore-audit-raw/` — raw pulls (sensitive; keep out of public repos)