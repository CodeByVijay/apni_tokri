# Indore launch — final pricing & availability safety review

**Date:** 2026-12-05 (read-only production review)  
**Production:** https://veggietokri.com  
**Scope:** No selling prices, margins, stock, recipes, variants, or global settings were changed.

---

## 1. Executive summary

| Check | Result |
|-------|--------|
| **78 matrix selling prices** (published session) | **Preserved** — matches fresh bulk export & `docs/INDORE_LAUNCH_PUBLISHED_PRICING.csv` |
| **Product-level target margins** (25 / 30 / 35%) | **Preserved** — no margin admin changes in this review |
| **Global regular-price markup** | **45%** (unchanged; not modified without approval) |
| **Matrix variants at/below cost at list sale** | **0 / 78** |
| **Legacy variants outside matrix** | **58** total on launch parents (**24** on **15 published** parents, **34** on **25 draft** parents) |
| **Published legacy below cost at list sale** | **3** (critical) |
| **Published legacy placeholder prices (₹19 / ₹20 / ₹99)** | **2** |
| **Checkout coupon stack risk (30% worst case)** | **4 matrix** 1 kg onion/tomato-family SKUs go **below cost** if `VTAFG73X` applies |

**Artifacts (this review):**

- `storage/indore-audit-raw/safety-review-export-2026-12-05.xlsx` — production catalogue snapshot
- `storage/indore-audit-raw/safety-review-data.json` — machine-readable analysis
- `docs/INDORE_LAUNCH_LEGACY_VARIANTS_APPENDIX.csv` — all **58** non-matrix launch-parent variants
- `docs/INDORE_LAUNCH_REGULAR_PRICE_15PCT_PREVIEW.csv` — compare-at preview for **78** matrix SKUs (no live changes)

---

## 2. Launch matrix (78 SKUs) — price & margin safety

**Source of truth for sale prices & costs:** `docs/INDORE_LAUNCH_PUBLISHED_PRICING.csv` (reconciled to post-publish export).

- All **78** matrix variants: **effective sale ≥ total product cost** at current list prices.
- **Gross margin range:** ~25.5% – ~72.8% (some SKUs intentionally kept above rounded target from prior profitable prices).
- **Storefront:** Matrix packs on **15 published** parents are **purchasable** when **stock > 0** (matrix stock = **100** per prior configuration). **25 draft** launch products remain **off the public catalogue** (parent `draft`).

**Availability model (unchanged):** Published parent + positive stock + variant prices → PDP option shown. Production admin still has no deployed `variant_is_active` flag; legacy packs on the same PDP remain selectable alongside matrix packs.

---

## 3. Regular (compare-at) price — 45% live vs 15% preview

### 3.1 Current production rule (unchanged)

- Global setting: **`regular_price_markup_pct = 45%`** (confirmed on `/admin/pricing/margins.php`).
- Smart Pricing publish sets **regular ≈ ceil(sale × 1.45)** for accepted matrix prices.
- On all **78** matrix SKUs, live regular is **above** sale with **implied markup ~45–48%** (not historical shelf prices).

### 3.2 Preview policy (analytical only — not applied)

Owner direction: **≤15%** above final sale **only where a genuine reference price is justified**; otherwise **regular = sale** (no misleading strikethrough).

| Preview column | Meaning |
|----------------|--------|
| `preview_regular_max_15pct` | `ceil(effective_sale × 1.15)` — maximum compare-at under proposed cap |
| `preview_if_no_genuine_reference_equal_sale` | Same as effective sale when current regular is auto-generated from 45% rule |
| `genuine_reference_justified` | **No** for all **78** matrix rows after Dec-2025 publish (regular driven by global 45%, not documented independent shelf history) |

**Impact if global markup were approved at 15% later:** For every matrix SKU, live regular would **drop** vs today (today’s regular is ~30+ points higher than the 15% preview). Full row-level preview: `docs/INDORE_LAUNCH_REGULAR_PRICE_15PCT_PREVIEW.csv`.

**Storefront effect today:** Category/PDP “% off” badges mostly reflect **regular-vs-sale**, not separate coupon discounts (`data-auto-offer-headline` empty on sampled launch cards).

---

## 4. Legacy variants (outside 78-SKU matrix)

**Definition:** Any variant row on one of the **40** launch product parents whose SKU is **not** in `launch_matrix_data.php` (78 SKUs).

| Bucket | Count | Storefront |
|--------|------:|------------|
| Legacy on **published** parents | **24** | **Purchasable** if stock > 0 (competes with matrix packs on same PDP) |
| Legacy on **draft** parents | **34** | **Not on storefront** (`parent_draft`) |
| **Total legacy** | **58** | — |

Detail: **`docs/INDORE_LAUNCH_LEGACY_VARIANTS_APPENDIX.csv`** (stock, regular, sale, Smart Pricing **total cost** where calculable, gross margin %, availability, flags).

### 4.1 Published-parent legacy — highest risk

| PID | Product | Variant | SKU | Stock | Sale | Cost | Margin | Availability | Flags |
|-----|---------|---------|-----|------:|-----:|-----:|-------:|--------------|-------|
| 12 | Chopped Tomato | **2kg** | — | 10 | **₹95** | ₹105.68 | **-11.2%** | Purchasable | **below_cost** |
| 12 | Chopped Tomato | **5kg** | — | 10 | **₹219** | ₹249.21 | **-13.8%** | Purchasable | **below_cost** |
| 56 | Bhindi Masala Kit | **6-serving family pack** | VT-RC-BMK-6S | 50 | **₹55** | ₹83.71 | **-52.2%** | Purchasable | **below_cost** |
| 3 | Chopped Onion | 100g | VT-FC-CO-100 | 50 | ₹19 | ₹12.47 | 34.4% | Purchasable | **placeholder** (default PDP pack) |
| 13 | Chopped Capsicum | 100g | VT-FC-CC-100 | 50 | ₹19 | ₹12.32 | 34.4% | Purchasable | **placeholder** |
| 12 | Chopped Tomato | 250g | VT-FC-CT-250 | 50 | ₹19 | ₹17.21 | 10.3% | Purchasable | low_margin, placeholder-like |
| 2 | Peeled Garlic | 500g | VT-FC-PG-500 | 50 | ₹139 | ₹120.70 | 13.2% | Purchasable | low_margin |
| 1 | Cut Lauki | 250 g | — | 100 | ₹25 | ₹18.87 | 24.5% | Purchasable | legacy default on PDP |
| 56 | Bhindi Masala Kit | 2-serving / 4-serving | (legacy) | 50 | — | — | — | Purchasable | non-matrix RTC packs (matrix: VT-RC-BMK-2S / 4S) |

**Not deactivated or deleted** (per owner constraint). Recommended **owner approval** before hiding, repricing, or stock changes on these SKUs.

### 4.2 Draft-parent legacy

**34** variants (extra packs, old RTC sizes, duplicate gram splits) on **25 draft** products — configured in admin with stock/prices but **not customer-visible** until parent is published. Listed in appendix CSV with `storefront_availability = parent_draft`.

---

## 5. Active coupons & automatic offers (read-only)

### 5.1 Checkout coupons (admin list, active)

| Code | Discount | Notes |
|------|----------|--------|
| **VTAFG73X** | **30%** | Active, unlimited uses — **largest % risk** |
| **WELCOME10** | 10% | Active |
| **APNIYPRNT5** | 10% | Active (usage counter seen) |
| *(₹50 flat)* | ₹50 off | Active (fourth row on coupons index) |

Scope/min-order rules were **not** edited or fully parsed here; treat as **store-wide risk** until each coupon’s edit screen is confirmed.

### 5.2 Automatic offers

Admin **Automatic offers** module exists (`/admin/offers/index.php` — one best cart discount, no code). Offer rows were **not** re-exported in this pass; sampled launch PDPs show **no** auto-offer headline on product cards. **Cart-level** automatic offers should still be reviewed in admin before marketing push.

---

## 6. Effective margin after discounts (stress test)

Assumes coupon applies to **full effective sale** (worst case; ignores min-cart exclusions).

### 6.1 Launch **matrix** (78 SKUs)

| Scenario | Worst affected examples | Post-discount gross margin |
|----------|-------------------------|----------------------------|
| **List sale (no coupon)** | — | All **≥ 0%** vs cost |
| **10% coupon** (e.g. WELCOME10) | Chopped Onion **1 kg** (VT-FC-CO-1000) | ~**17.2%** (still above cost) |
| **30% coupon** (VTAFG73X) | Chopped Onion **1 kg**, Chopped Tomato **1 kg**, Peeled/Sliced Onion **1 kg** | **Negative** (~**-6.4%**) — **sale after discount < cost** |

Matrix SKUs with **negative margin at 30% off** (sale prices **preserved**; risk is promotional stacking only):

- `VT-FC-CO-1000` (sale ₹115, cost ₹85.67)
- `VT-FC-CT-1000` (sale ₹75, cost ₹55.84)
- `VT-FC-PON-1000` / `VT-FC-SON-1000` (draft parents today — same economics when published)

### 6.2 Published **legacy** variants

| Scenario | Examples |
|----------|----------|
| **List sale** | Tomato **2kg / 5kg**, Bhindi **6-serving** already **below cost** (no coupon needed) |
| **30% coupon** | Additionally pushes **lauki 250g**, **garlic 500g**, **tomato 250g**, **capsicum 1kg**, **cabbage 2kg**, etc. **below cost** |

---

## 7. Availability summary

| Layer | State |
|-------|--------|
| **15 published launch parents** | On storefront; matrix + legacy variants with stock show as options |
| **25 draft launch parents** | Admin-only until published |
| **Matrix 78** | Stock **100** (configured, not warehouse-audited) on matrix SKUs from prior session |
| **Legacy on published PDPs** | Still **in stock** and **selectable** — including **below-cost bulks** and **₹19** small packs |

---

## 8. Owner decisions (outside this review)

No changes were made. Typical follow-ups **with explicit approval**:

1. **Global regular markup:** Approve reducing `45%` → `15%` or `0%` before marketing, **or** accept current strikethrough presentation.
2. **Legacy variants:** Reprice, hide (when `variant_is_active` deploys), or zero-stock — especially tomato **2/5 kg**, bhindi **6-serving**, and **₹19** default packs.
3. **Coupons:** Restrict **VTAFG73X** (30%) from fresh-cut / launch SKUs, or raise affected 1 kg prices, or cap discount.
4. **PDP defaults:** Point default selected pack to **matrix** SKU (e.g. onion **500g** not **100g @ ₹19**).

---

## 9. Data lineage

| Item | Reference |
|------|-----------|
| Published matrix prices | `docs/INDORE_LAUNCH_PUBLISHED_PRICING.csv` |
| Published matrix report | `docs/INDORE_LAUNCH_PUBLISHED_PRICING_REPORT.md` |
| Costs (matrix) | Same CSV + production Smart Pricing snapshot |
| Costs (legacy on published parents) | Production product **Pricing** tab review rows (2026-12-05 scrape) |
| Catalogue snapshot | `storage/indore-audit-raw/safety-review-export-2026-12-05.xlsx` |

*Gross margins in this document are product-level (sale minus total product cost). They are not net business profit after delivery, fees, or overhead.*