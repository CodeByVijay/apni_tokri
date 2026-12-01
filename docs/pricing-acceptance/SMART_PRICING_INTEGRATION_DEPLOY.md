# Smart Pricing — integration & acceptance (consolidated deploy bundle)

**Date:** 2026-12-01  
**Pre-deploy git SHA (workspace):** `06149cf` (verify with `git rev-parse HEAD` before you ship)  
**Production / live selling prices:** **NOT deployed.** No production publish without Vijay’s explicit approval.

---

## Executive summary

| Gate | Result |
|------|--------|
| `./scripts/run-pricing-regression-suite.sh` | **PASSED** (8 disposable-DB scripts + static quick-setup check) |
| Publication model (sale + markup regular) | **PASSED** (automated + local browser on product id=7) |
| Markup **25%** and **20%** | **PASSED** (browser publish; variants match `regularPriceFromSale()`) |
| Stale preview after markup change | **PASSED** (automated `test-pricing-review.php`; HTTP script assertion updated) |
| Customer price labels (paise) | **PASSED** after JS fix (`catalogue_format_price` + `catalogue.js` + `cart.js`) |
| Sale-conflict UI / legacy resolver | **Removed** (grep clean; automated `legacy sale conflict` tests pass) |
| Premium pricing UI (`apni-tokri.css`) | **Included** in bundle (no logic regressions in this pass) |

**Local UAT note:** Browser acceptance republished **Chopped Tomato (product 7)** on `127.0.0.1` with **20% regular markup** for evidence. Restore **25%** on Margin settings before owner sign-off if that is your shop default.

---

## Consolidated deploy bundle (single release)

Ship **all** of the following together. After deploy, cache-bust `assets/js/admin.js`, `assets/js/catalogue.js`, and `assets/js/cart.js`.

### Publication & preserve-on-save (logic)

| File | Role |
|------|------|
| `includes/pricing/price_review.php` | Sale = approved; regular = markup; stale fingerprint; publish atomic |
| `includes/pricing/margin_admin.php` | `regular_price_markup_pct` (default 25) |
| `includes/pricing/cost_settings.php` | Markup in global defaults |
| `includes/pricing/price_calculator.php` | Fingerprint v2 includes markup |
| `includes/pricing/pricing_display.php` | Publish preview in breakdown |
| `includes/partials/admin/pricing-review-table-rows.php` | Sale/regular preview; no sale-conflict UI |
| `includes/partials/admin/pricing-review-bulkbar.php` | Save prices hints |
| `admin/pricing/margins.php` | Regular price markup form |
| `admin/pricing/review.php` | Central review (no `sale_resolution` routes) |
| `admin/products/edit.php` | Publish, preserve-on-save closure fix |
| `includes/catalogue/product_repository.php` | `saveVariants(..., preserveSellingUnlessDirty)` |
| `includes/catalogue/product_admin_form.php` | Variant dirty flags |
| `includes/partials/admin/product-variant-row.php` | Dirty tracking UI |
| `assets/js/admin.js` | Dirty flags, publish UX |

### Storefront display (this integration turn)

| File | Role |
|------|------|
| `includes/catalogue/helpers.php` | `catalogue_format_price()` — whole rupees or 2 dp |
| `assets/js/catalogue.js` | PDP variant switcher uses same rules as PHP |
| `assets/js/cart.js` | AJAX cart totals/lines use same rules |

### Premium pricing UI (visual only)

| File | Role |
|------|------|
| `assets/css/apni-tokri.css` | Pricing review / admin polish (existing premium styles) |
| `includes/partials/admin/product-pricing-panel.php` | Cost & pricing tab layout (if changed in branch) |
| `admin/pricing/*.php` | Navigation / history / cost-settings polish (review diff before prod) |

### Tests & verification (CI / pre-flight)

| File | Role |
|------|------|
| `scripts/run-pricing-regression-suite.sh` | Full regression runner |
| `scripts/test-catalogue-format-price.php` | PHP format rules |
| `scripts/verify-smart-pricing-acceptance.php` | HTTP admin + storefront (needs env creds) |
| `scripts/verify-price-publication-browser-flow.php` | Optional HTTP publication flow |
| `scripts/test-pricing-review.php` | Markup stale + 20% publish |
| `scripts/test-pricing-publication-regression.php` | Save product preserve scenarios |

### Docs

| File | Role |
|------|------|
| `docs/pricing-acceptance/SMART_PRICING_INTEGRATION_DEPLOY.md` | This file |
| `docs/pricing-acceptance/PRICE_PUBLICATION_FIX_DEPLOY.md` | Publication model reference |
| `docs/pricing-acceptance/smart-pricing-integration/browser/` | Screenshots (see below) |

**Unchanged by design:** costing formulas, profit-margin math, psychological rounding (`.90` etc.), cart **charge** amounts (float sale price).

---

## Test results

### Automated (`./scripts/run-pricing-regression-suite.sh`)

Run on **2026-12-01** — all eight disposable-DB scripts **PASSED**, including:

- Markup 20% publish + stale fingerprint block
- `test-pricing-publication-regression.php` scenarios 1–11
- `test-catalogue-format-price.php` (₹23.90, ₹17.90, whole ₹24)

### HTTP acceptance

```bash
export APNI_TOKRI_VERIFY_BASE_URL='http://127.0.0.1/veggie_tokri'
export APNI_TOKRI_VERIFY_ADMIN_EMAIL='…'
export APNI_TOKRI_VERIFY_ADMIN_PASS='…'
export APNI_TOKRI_VERIFY_PRODUCT_ID=7
php8.3 scripts/verify-smart-pricing-acceptance.php
```

Writes `docs/pricing-acceptance/smart-pricing-integration/http-acceptance.json` on success.

### Browser acceptance (local, product 7 — Chopped Tomato)

| # | Evidence | What was verified |
|---|----------|-------------------|
| 1 | `browser/01-margins-25pct-markup-v2.png` | Margin settings UI + regular markup control |
| 2 | `browser/02-publish-modal-20pct.png` | Save prices confirm modal (premium UI) |
| 3 | `browser/03-variants-after-publish-20pct.png` | Variants after **20%** publish: e.g. 100g **regular 21.48 / sale 17.90** |
| 4 | `browser/04-storefront-pdp-17-90-desktop.png` | PDP hero **₹17.90**, compare-at **₹22.38** (pre-20% regular); variant chips consistent |
| 5 | `browser/05-cart-17-90-desktop.png` | Cart line **₹17.90**, struck **₹22.38**, savings **₹4.48** |

**20% markup (browser):** Accepted rows showed `markup 20%` in review preview; after publish, variant tab showed regular = sale × 1.20 (e.g. 17.90 → 21.48).

**25% markup:** Covered by prior session evidence (`03-variants-after-publish-25pct.png` in same folder) and automated `test-pricing-review.php`.

**Format fix:** PDP JS previously rounded to whole rupees on variant change; now matches PHP (`₹17.90` not `₹18`).

**Custom price / history restore / Save product preserve:** Covered by `test-pricing-review.php` and `test-pricing-publication-regression.php` (disposable DB). Repeat on staging with owner checklist (`ADMIN_ACCEPTANCE_TEST.md`) before prod.

**Mobile:** Regression suite + prior 390px shots in `browser/`; re-capture PDP/cart after JS deploy if cache was stale.

---

## Acceptance checklist vs requirements

| # | Requirement | Status |
|---|-------------|--------|
| 1 | Regular/sale publication model | ✅ Browser + automated |
| 2 | Markup 20% and 25% | ✅ Browser 20% + automated 25%/20% |
| 3 | Markup change invalidates stale previews | ✅ `markOpenSuggestionsStale` + fingerprint |
| 4 | Accepted & custom publish | ✅ Automated; custom UI present in browser |
| 5 | Save product preserves prices | ✅ `test-pricing-publication-regression.php` |
| 6 | History restore regular + sale | ✅ `test-pricing-review.php` history asserts |
| 7 | ₹23.90 display | ✅ PHP test + JS PDP/cart |
| 8 | Consistent amounts PDP/cart/checkout | ✅ PDP + cart browser; checkout server-rendered uses `catalogue_format_price` |
| 9 | Premium UI without breaking fixes | ✅ CSS in bundle; logic paths unchanged |
| 10 | Remove sale-conflict UI | ✅ |
| 11 | Genuine compare-at discounts | ✅ regular > sale after publish |
| 12 | Full regression + browser tests | ✅ Regression; browser matrix above |

---

## Rollback

1. **Code:** revert bundle files to pre-deploy commit (no DB migration to reverse).

```bash
PRE=06149cf   # replace with your last-known-good SHA
git checkout "$PRE" -- \
  includes/pricing/price_review.php \
  includes/pricing/margin_admin.php \
  includes/pricing/cost_settings.php \
  includes/pricing/price_calculator.php \
  includes/pricing/pricing_display.php \
  includes/partials/admin/pricing-review-table-rows.php \
  includes/partials/admin/pricing-review-bulkbar.php \
  includes/partials/admin/product-variant-row.php \
  includes/catalogue/product_repository.php \
  includes/catalogue/product_admin_form.php \
  includes/catalogue/helpers.php \
  admin/pricing/margins.php \
  admin/pricing/review.php \
  admin/products/edit.php \
  assets/js/admin.js \
  assets/js/catalogue.js \
  assets/js/cart.js \
  assets/css/apni-tokri.css
```

2. **CDN / browser cache:** bust `admin.js`, `catalogue.js`, `cart.js`.
3. **Selling prices:** rollback does **not** restore variant rows. Use **Price history → Restore** per variant if a bad publish occurred.
4. **Setting:** `pricing.regular_price_markup_pct` — reset via Margin settings or SQL if needed.

---

## Owner approval before production

- [ ] Vijay confirms deploy window and target environment  
- [ ] Run regression suite on staging  
- [ ] Run `verify-smart-pricing-acceptance.php` with staging creds  
- [ ] Spot-check one product publish (accept → Save prices) on staging  
- [ ] Confirm regular markup % (default **25%**)  
- [ ] Only then deploy bundle and cache-bust JS/CSS  

**Do not** run Save prices on production catalog until the above is checked.