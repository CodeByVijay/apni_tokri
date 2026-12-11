# Indore launch — cleanup production verification

**Date:** 2026-12-05  
**Production:** https://veggietokri.com  
**Inputs:** `docs/INDORE_LAUNCH_PRICING_AVAILABILITY_SAFETY_REVIEW.md`, `docs/INDORE_LAUNCH_REGULAR_PRICE_15PCT_PREVIEW.csv`, `docs/INDORE_LAUNCH_PUBLISHED_PRICING.csv`  
**Automation log / results:** `storage/indore-audit-raw/launch-cleanup-results-2026-12-05.json`, `storage/indore-audit-raw/launch_production_cleanup.php`

**Backups (pre-change):**

- `storage/indore-audit-raw/pre-cleanup-backup-2026-12-05.xlsx`
- `storage/indore-audit-raw/pre-cleanup-margins.html`
- `storage/indore-audit-raw/pre-cleanup-coupons.html`

**Post-change export:** `storage/indore-audit-raw/post-cleanup-export-2026-12-05.xlsx`

No application code, recipes, raw rates, images, attributes, SEO, stock quantities, or draft/publication status were modified.

---

## 1. Executive summary

| Requirement | Status |
|-------------|--------|
| **78 matrix sale prices unchanged** | **Pass** — 0 SKU effective-sale drift vs approved CSV |
| **Matrix regular = sale (no false “% off”)** | **Pass** — 78/78 matrix SKUs: regular price set to former effective sale; sale field cleared |
| **Product-level target margins** | **Pass** — not touched this session |
| **Global regular markup 45% → 15%** | **Pass** — saved on production (`regular_price_markup_pct = 15`) |
| **Unrelated products not repriced** | **Pass** — only **40** launch parents received variant saves; other catalogue SKUs unchanged in export |
| **Disable 30% coupon VTAFG73X** | **Pass** — `is_active = 0` |
| **58 legacy variants not purchasable** | **Fail — blocker** (see §4) |
| **Matrix default on PDP** | **Pass** (onion, tomato: first matrix pack selected — 500g) |
| **25 draft launch products unpublished** | **Pass** — 25 draft, 15 published |
| **Stock unchanged** | **Pass** — quantities not posted except existing form values on save |

---

## 2. Regular (compare-at) prices

### 2.1 Global markup

| Setting | Before | After |
|---------|--------|------|
| `regular_price_markup_pct` | **45%** | **15%** |

**Global impact review:** Lowering the global markup does **not** auto-rewrite existing variant rows. Only the **40** launch products were updated via **Save variants**. All other products in the catalogue export retain prior regular/sale until an admin edits them or runs Smart Pricing publish again. Future publishes will compute compare-at at **15%** above approved sale (whole-rupee ceil).

### 2.2 Launch matrix (78 SKUs)

Per owner rule and preview CSV (`genuine_reference_justified = no` for all 78):

- **Regular price** set to **`preview_if_no_genuine_reference_equal_sale`** (= approved effective sale).
- **Sale price field cleared** so PDP shows a single price (no strikethrough).
- **Effective customer price unchanged** for every matrix SKU.

**Verification:** Diff of `pre-cleanup-backup` vs `post-cleanup-export` — **0** matrix effective-sale changes; **78/78** matrix SKUs have `regular == effective_sale`.

**Storefront samples:**

| PDP | Default pack | Price shown | Misleading “% off” |
|-----|----------------|-------------|-------------------|
| [Chopped Onion](https://veggietokri.com/product/chopped-onion) | **500g** (matrix) | **₹65** | None |
| [Chopped Tomato](https://veggietokri.com/product/chopped-tomato) | **500g** (matrix) | **₹45** | None |

Matrix **1 kg** lines: onion **₹115**, tomato **₹75** — unchanged.

### 2.3 Below cost (pre-discount)

All **78** matrix variants remain **at or above** verified total product cost at list price (same as pre-cleanup safety review).

---

## 3. Coupons and offers

### 3.1 Actions taken

| Coupon | Discount | Min cart | Active before | Action |
|--------|----------|----------|---------------|--------|
| **VTAFG73X** | **30%** | ₹199 | Yes | **Disabled** (`is_active = 0`) |
| WELCOME10 | 10% | ₹199 | Yes | **Retained** (safe at typical min order — see below) |
| APNIYPRNT5 | 10% | ₹200 | Yes | **Retained** — **flagged** (stackable with offers) |
| SAVE50 | ₹50 flat | ₹200 | Already inactive | No change |

### 3.2 Profitability review (report only — no further coupon edits)

Assumptions: coupon applies to eligible cart subtotal after automatic offers; launch-only stress uses matrix costs from published pricing CSV.

| Promotion | Launch risk after VTAFG73X off |
|-----------|------------------------------|
| **WELCOME10** / **APNIYPRNT5** (10%) | At **min cart ₹199–200**, small single-SKU carts may **not** qualify. Worst matrix 1 kg daily lines at 10% off remain **above cost** (~17%+ gross margin on onion 1 kg). |
| **APNIYPRNT5** | **`stackable_with_offers = on`** — if an automatic cart offer is active, combined discount could exceed 10% effective; **review in admin** before campaigns. Not disabled (owner: report first). |
| **SAVE50** | Inactive — no action. |

**Automatic offers:** Admin module present; active rules were not bulk-exported this session. Sampled launch PDPs show **no** product-card auto-offer headline. Re-check **Offers** in admin before high-traffic launch.

**Combined below-cost launch orders:** With **VTAFG73X** disabled, **no coupon** reproduced the prior **30%** below-cost scenario on matrix 1 kg SKUs. **Legacy below-cost packs** (tomato 2/5 kg, etc.) remain a **list-price** issue if still purchasable (§4).

---

## 4. Legacy variants — **remaining blocker**

**Requested:** Restrict purchase for all **58** non-matrix variants on **40** launch parents without deleting rows or faking stock.

**Attempted:** `save_variants` on all **40** launch products with `variant_is_active[] = 0` on legacy rows and `1` on matrix rows; matrix rows reordered first in POST (sort_order by pack).

**Production limitation:**

- Admin product edit HTML has **no** `variant_is_active` control (`is_active_in_html = 0`).
- Storefront **still lists and sells** legacy packs after save (e.g. onion **100g ₹19**, tomato **2kg / 5kg**, capsicum **100g**).
- Backend on this deployment either **does not persist** `variant_is_active` from automation POST or **does not filter** inactive variants on the storefront.

**Records preserved:** SKUs, prices, stock, and variant rows unchanged for legacy except sort order in admin; no deletes.

### 4.1 Legacy still live on published PDPs (verified)

| Product | Legacy packs still selectable | Risk |
|---------|-------------------------------|------|
| Chopped Onion | 100g, 250g | Placeholder / non-matrix |
| Chopped Tomato | 250g, **2kg**, **5kg** | **Below cost** on 2kg & 5kg at list |
| Chopped Capsicum | 100g, (1kg legacy) | Placeholder / pricing |
| Bhindi Masala Kit | 6-serving, legacy 2s/4s | **Below cost** on 6-serving |
| Others | See `docs/INDORE_LAUNCH_LEGACY_VARIANTS_APPENDIX.csv` | Mixed |

**Unblock options (require owner + likely code deploy):**

1. Deploy admin **`variant_is_active`** UI + storefront filter (already in repo codebase locally), then re-run deactivate pass, **or**
2. Owner-approved alternative **outside** this constraint set (not performed: stock zero, delete).

---

## 5. Default variant selection

**Pass** on verified published PDPs: `catalogue_default_variant()` uses **first variant in sort order**. Reordered matrix packs to sort **1..n**; legacy sort **500+**. Default selection:

- Onion: **500g ₹65** (was 100g ₹19).
- Tomato: **500g ₹45** (was 250g ₹19).

---

## 6. Drafts, stock, margins

| Check | Result |
|-------|--------|
| Launch products **published** | **15** |
| Launch products **draft** | **25** |
| Matrix stock (e.g. 100) | Unchanged |
| Smart Pricing product `margin_pct` overrides | Unchanged |

---

## 7. Remaining blockers & recommended owner actions

1. **Legacy purchasability** — Cannot complete without **`variant_is_active`** on production (§4). **Highest launch risk** until resolved.
2. **APNIYPRNT5** — Stackable 10%; confirm vs automatic offers before marketing.
3. **Automatic offers** — Manual admin review recommended; not changed here.
4. **Non-launch catalogue** — Still shows old **45%-style** regulars where previously set; acceptable until those products are republished or edited individually.

---

## 8. Sign-off checklist

- [x] 78 approved selling prices preserved  
- [x] Matrix regular/sale presentation honest (no fake discounts on matrix)  
- [x] Global markup **15%** for future publishes  
- [x] VTAFG73X **30%** disabled  
- [x] Drafts / stock / recipes / SEO / images untouched  
- [ ] **All unsafe legacy packs hidden from purchase** — **blocked on production**  
- [x] Matrix defaults favour launch packs on tested PDPs  

*Gross margin references are product-level (price minus total product cost), not net business profit.*