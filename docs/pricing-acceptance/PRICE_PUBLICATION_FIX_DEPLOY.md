# Price publication fix — pre-deploy regression report

**Date:** 2026-12-01  
**Scope:** (1) Preserve published selling prices when **Save product** runs with stale Variants & stock fields; clearer admin messaging. (2) **Publication model:** approved selling price → `sale_price`; `price` = sale × (1 + **Regular price markup %**, default 25) from **Margin settings**.

**Production:** Not deployed and no production selling prices changed during this work.

**Status:** **NOT production-ready for deploy** (owner sign-off still required). Technical gates: `./scripts/run-pricing-regression-suite.sh` **PASSED** after publication + closure fix.

### Publication — sale vs regular (2026-12-02)

| Rule | Implementation |
|------|----------------|
| Sale price | Always the accepted/custom **approved** selling price (2 dp). |
| Regular price | `PricingMarginAdmin::regularPriceFromSale()` — sale × (1 + markup/100), 2 dp. |
| Setting | `pricing.regular_price_markup_pct` (default **25**); **Catalogue → Margin settings → Regular price markup**. |
| Storefront / cart | `catalogue_variant_prices()`: customer pays **sale** when regular > sale (genuine compare-at discount). |
| Legacy Case A/B/C | Replaced by single atomic dual-field write; `isSaleConflict()` no longer blocks. |
| Unchanged | Cost formulas, psychological rounding, stale fingerprint, manual dirty flags, price history + restore. |

### Manual save regression (2026-12-02)

| Source | Detail |
|--------|--------|
| **User-visible error** | `Could not save product and costing together. Nothing was changed — fix the issues below and try again.` |
| **Apache log** | `admin/products/edit.php save: Undefined variable $preserveVariantSelling` (e.g. 2026-12-01 22:54–22:56) |
| **Root cause** | When `pricing_present` + pricing permission, **Save product** uses the atomic transaction path. The closure passed to `Database::transaction()` referenced `$preserveVariantSelling` but did **not** import it in `use (...)`, causing `Error` → caught as generic form failure → full rollback. **Not** costing validation, dirty flags, or `savePricingConfig` failure. |
| **Fix** | One line: add `$preserveVariantSelling` to the closure `use` list in `admin/products/edit.php`. |
| **Not changed** | Costing validation, transaction boundaries, psychological rounding, UI redesign files. |

### Storefront price labels (2026-12-01 integration)

| Layer | Behaviour |
|-------|-----------|
| **DB / cart / checkout charge amounts** | Full precision (`17.90`) via `catalogue_variant_prices()['display']` and cart `unit_price` floats. |
| **Storefront labels** | `catalogue_format_price()` — whole rupees without decimals; paise shown with 2 decimals (`₹17.90`, `₹23.90`). |
| **PDP variant switch + cart AJAX** | `assets/js/catalogue.js` and `assets/js/cart.js` mirror the same rules (no `Math.round` on labels). |
| **Psychological (suggested) rounding** | Unchanged (`PriceCalculator` / publish path). |

---

## Production deploy bundle (isolated — **exclude** premium UI redesign)

Deploy **only** these paths. Do **not** ship unrelated pricing UI/CSS partials in the same release unless you intentionally want the full redesign.

| File | Change |
|------|--------|
| `includes/catalogue/product_repository.php` | `saveVariants(..., $preserveSellingUnlessDirty)` |
| `includes/catalogue/product_admin_form.php` | `variant_*_dirty[]` |
| `includes/partials/admin/product-variant-row.php` | Dirty flags + data attributes |
| `assets/js/admin.js` | Variant dirty tracking, Save prices hint, publish checkbox restore |
| `admin/products/edit.php` | `preserveVariantSelling`, flash clarity, publish → `#variants` |
| `admin/pricing/review.php` | Central publish/accept flash messages only* |
| `includes/partials/admin/pricing-review-bulkbar.php` | Save prices disabled hint* |
| `includes/pricing/price_review.php` | Publish policy (sale + markup regular), preview helpers |
| `includes/pricing/margin_admin.php` | Regular price markup getters/save |
| `includes/pricing/cost_settings.php` | `regular_price_markup_pct` in `globalDefaults()` |
| `includes/pricing/pricing_display.php` | Publish preview in cost breakdown |
| `includes/partials/admin/pricing-review-table-rows.php` | Sale/regular/markup preview on review rows |
| `admin/pricing/margins.php` | Regular price markup form |

### Explicitly **out of scope** for this deploy (UI polish / unrelated)

- `assets/css/apni-tokri.css`
- `admin/pricing/cost-settings.php`, `edit.php`, `history.php`, `rates.php`, `raw-materials.php` (margins.php **is** in bundle for markup setting)
- `includes/partials/admin/pricing-nav.php`
- `includes/partials/admin/pricing-review-table-head.php`
- `includes/partials/admin/product-pricing-panel.php`
- `admin/pricing/_qa-fixture.php`
- `llms.txt`, `sitemap.xml`

### Tests & docs (optional on server; recommended in CI)

- `scripts/test-pricing-publication-regression.php`
- `scripts/run-pricing-regression-suite.sh`
- `scripts/verify-price-publication-browser-flow.php`
- `scripts/test-pricing-review.php` (preserve block)
- `docs/pricing-acceptance/PRICE_PUBLICATION_FIX_DEPLOY.md`
- `docs/pricing-acceptance/price-publication-regression/*.json`

## Rollback instructions

1. Revert the deploy bundle files to the previous release tag/commit (no DB migration to reverse).
2. Clear CDN / browser cache for `assets/js/admin.js`.
3. Republish any selling prices only if a bad publish occurred (check `price_history`); rollback does not auto-restore variant prices.
4. If partial deploy mixed UI files, revert those separately from the isolated list above.

```bash
# Example (replace COMMIT with pre-deploy SHA):
git checkout COMMIT -- \
  includes/catalogue/product_repository.php \
  includes/catalogue/product_admin_form.php \
  includes/partials/admin/product-variant-row.php \
  assets/js/admin.js \
  admin/products/edit.php \
  admin/pricing/review.php \
  admin/pricing/margins.php \
  includes/partials/admin/pricing-review-bulkbar.php \
  includes/partials/admin/pricing-review-table-rows.php \
  includes/pricing/price_review.php \
  includes/pricing/margin_admin.php \
  includes/pricing/cost_settings.php \
  includes/pricing/pricing_display.php
```

---

## Automated regression (disposable DB)

```bash
cd /var/www/html/veggie_tokri
chmod +x scripts/run-pricing-regression-suite.sh
./scripts/run-pricing-regression-suite.sh
```

Individual script:

```bash
php8.3 scripts/run-in-disposable-db.php scripts/test-pricing-publication-regression.php
```

**Result (2026-12-01):** All scripts in suite **PASSED**, including `test-pricing-publication-regression.php` (ALL CHECKS PASSED).

### Scenario coverage (automated)

| # | Scenario | Evidence |
|---|----------|----------|
| 1–2 | Calculate → accept → publish | `publish after accept`, `applied`, `price_history`, `catalogue_variant_prices` |
| 3 | Save product without price edits | Stale POST + `preserve=true` → price unchanged |
| 4 | Manual regular edit (dirty) | Price 88.50 saved |
| 5 | Manual sale edit / clear (dirty) | Sale 79.90 then cleared |
| 6 | New variant with prices | `2 kg` row 120 / 110 |
| 7 | Dual-tab stale save | Publish then stale `saveVariants` → no revert |
| 8 | Stock / SKU | Asserted unchanged in scenario 3 |
| 9 | Cases A / B / C | Policy + `PricingReview::publish` |
| 10 | Storefront effective price | `catalogue_variant_prices` after publish |
| 11 | Failed publish retry | History table rename → fail → stay `accepted` → retry OK |

### Database evidence (after regression run)

Written by the test runner (disposable DB — not production):

- `docs/pricing-acceptance/price-publication-regression/db-after-regression.json`

Sample excerpt:

```json
"history_v1": [{
  "new_regular_price": "24.90",
  "new_effective_price": "24.90",
  "approval_type": "accepted"
}]
```

**Before snapshot:** disposable DB starts from fixture (variant default price 40.00); see `test-pricing-review.php` `current_price` assertions.

---

## Browser verification (staging / local)

**HTTP flow (no screenshots, same logic as browser):**

```bash
export APNI_TOKRI_VERIFY_BASE_URL='http://127.0.0.1/veggie_tokri'
export APNI_TOKRI_VERIFY_ADMIN_EMAIL='admin@apnitokri.local'
export APNI_TOKRI_VERIFY_ADMIN_PASS='…'
export APNI_TOKRI_VERIFY_PRODUCT_ID=7
php8.3 scripts/verify-price-publication-browser-flow.php
# Evidence: docs/pricing-acceptance/price-publication-regression/http-acceptance-snapshot.json
```

**Quick setup static/HTTP:**

```bash
php8.3 scripts/verify-admin-product-pricing-quick-setup.php
```

### Browser mandatory matrix (post-fix, product id 7)

| # | Scenario | Result | Screenshot |
|---|----------|--------|------------|
| 1 | Manual regular price (100g → 18.50) + Save product | Pass (DB 18.50) | `browser-11-manual-regular-price-saved.png` |
| 2 | Manual sale (250g → 27.50) + Save product | Pass (DB sale 27.50) | `browser-12-manual-sale-price-saved.png` |
| 3 | Save unrelated general field (short description) | Pass; prices unchanged | `browser-13-general-save-preserve-prices.png` |
| 4 | Save product without price edits | Pass (preserve-unless-dirty) | `browser-05` / `browser-06` |
| 5 | Publish → variants sync | Pass | `browser-04`–`05` |
| 6 | Storefront / cart / checkout | Pass (display ₹18, charge 18.50 float) | `browser-08`–`10` |
| 7 | Add/edit variants | Covered by automated scenario 6 | regression JSON |

Sale clear + variant add: repeat in staging if needed; automated suite covers dirty sale clear and new variant rows.

Manual checklist — publication flow (screenshots in `docs/pricing-acceptance/price-publication-regression/browser/`):

| Step | Result | Screenshot |
|------|--------|------------|
| Rows accepted → **Save prices…** enabled | Pass | `browser-03-rows-selected-save-enabled.png` |
| Confirm publish modal | Pass | `browser-04-publish-confirm-modal.png` (flash: *Selling prices published: 4…*) |
| Variants & stock after publish | Pass 17.90 / 29.90 / 49.90 / 85.90 | `browser-05-variants-after-publish.png` |
| **Save product** (no price edit) | Pass — prices unchanged | `browser-06-after-save-product-variants.png` |
| Post-publish **Save prices…** disabled + hint | Pass | `browser-01-save-prices-hint-disabled.png`, `browser-07b-pricing-bulkbar-post-publish.png` |
| Storefront variants | Pass ₹18 / ₹30 / ₹50 / ₹86 | `browser-08-storefront-product-prices.png` |
| Cart / checkout line | Pass ₹18 (100g) | `browser-09-cart-line-price.png`, `browser-10-checkout-line-price.png` |
| Manual Variants price edit | Automated only (scenario 4) | — |

**Live production:** Do **not** publish Chopped Tomato until owner approves deploy of this fix.

---

## Deployment instructions

1. Deploy code paths listed above (PHP + `assets/js/admin.js` — bump asset cache if used).
2. On staging, run `./scripts/run-pricing-regression-suite.sh`.
3. Optional HTTP: `verify-admin-product-pricing-quick-setup.php` with admin creds.
4. Owner UAT: Chopped Tomato publish flow (accept → select → Save prices → verify Variants & stock → Save product smoke test).
5. Production deploy in a low-traffic window; no DB migration required for this fix.

---

## Admin message glossary (post-fix)

| Action | User-visible flash (product edit) |
|--------|-----------------------------------|
| Save & calculate prices | **Costing saved (selling prices unchanged).** … |
| Accept / Accept selected | **… accepted for review — not published yet.** Select rows and **Save prices** to publish. |
| Save prices (publish) | **Selling prices published:** … |
| Save product | **Product details saved…** (selling prices unchanged unless Variants & stock Price/Sale edited) |