# Whole-rupee psychological pricing — deploy bundle

**Date:** 2026-12-01  
**Production:** **NOT deployed** — owner approval required before Save prices on production.

## Summary

| Change | Detail |
|--------|--------|
| Default psychological rounding | **`end59`** — round up to whole rupee ending in **5 or 9** |
| Suggested sale price | Whole rupees from calculator (margin preserved, never round down) |
| Regular (compare-at) price | `ceil(sale × (1 + markup%))` → **whole rupee** |
| Custom / manual new prices | Must be **whole rupees**; custom is **not** forced to 5/9 |
| Legacy fractional variants | **Not auto-changed** — `scripts/audit-fractional-variant-prices.php` |
| Display | `catalogue_format_price` + cart/PDP JS — label matches charged float (no display-only fudge) |

### Example mapping (sale psychological `end59`, markup 25%)

| Prior decimal-style suggestion | Sale (stored) | Regular (stored) |
|---:|---:|---:|
| ₹17.90 | ₹19 | ₹24* |
| ₹23.90 | ₹25 | ₹32 |
| ₹28.90 | ₹29 | ₹37 |
| ₹37.90 | ₹39 | ₹49 |
| ₹55.90 | ₹59 | ₹74 |

\*Table in product brief used ₹32 for 100g when sale is ₹25 — use **recalculate → accept → Save prices** for live costs.

Chopped Tomato (cost/margin from your saved settings) should be revalidated after deploy via **Save & calculate prices**.

## Modified files (deploy bundle)

| File | Change |
|------|--------|
| `includes/pricing/price_calculator.php` | `end59` mode, `roundUpWholeRupee59()`, default `DEFAULT_ROUNDING = end59`, stale on rounding save |
| `includes/pricing/margin_admin.php` | `regularPriceFromSale()` → whole rupee `ceil` |
| `includes/pricing/price_review.php` | Whole-rupee custom validation |
| `includes/catalogue/product_repository.php` | Whole-rupee manual variant validation when dirty |
| `scripts/run-in-disposable-db.php` | `AppSettings::resetCache()` after DB switch (test isolation) |
| `scripts/test-pricing-whole-rupee.php` | Boundary + regular-price tests |
| `scripts/audit-fractional-variant-prices.php` | Owner audit report |
| `scripts/run-pricing-regression-suite.sh` | Includes whole-rupee test |
| Prior integration: `helpers.php`, `catalogue.js`, `cart.js` | Consistent **display** with stored amounts |

All files from **`docs/pricing-acceptance/SMART_PRICING_INTEGRATION_DEPLOY.md`** remain in scope (publication, preserve-on-save, premium UI CSS).

## Regression

```bash
cd /var/www/html/veggie_tokri
./scripts/run-pricing-regression-suite.sh
```

**2026-12-01:** disposable-DB suite **PASSED** (incl. `test-pricing-whole-rupee.php`).

## Fractional price audit (local)

```bash
php8.3 scripts/audit-fractional-variant-prices.php
# → docs/pricing-acceptance/fractional-variant-prices-audit.json
```

**Local report (2026-12-01):** 5 variants with paise (Chopped Tomato UAT + one Lauki variant). Correct via **recalculate → accept → Save prices** after owner approval — not silently.

## HTTP acceptance

```bash
export APNI_TOKRI_VERIFY_BASE_URL='http://127.0.0.1/veggie_tokri'
export APNI_TOKRI_VERIFY_ADMIN_EMAIL='admin@apnitokri.local'   # or your admin email
export APNI_TOKRI_VERIFY_ADMIN_PASS='…'                       # never commit
php8.3 scripts/verify-smart-pricing-acceptance.php
```

## Rollback

Revert bundle files to pre-change commit; clear cache for `catalogue.js`, `cart.js`, `admin.js`.

```bash
git checkout COMMIT -- includes/pricing/price_calculator.php includes/pricing/margin_admin.php \
  includes/pricing/price_review.php includes/catalogue/product_repository.php \
  scripts/run-in-disposable-db.php
```

Restoring **`pricing.rounding_mode`** to `end90` in Margin settings + recalculate is enough for behavior rollback without code deploy.

## Owner checklist before production

1. Margin settings → rounding **`end59`** (or confirm default).  
2. Regular markup **25%** (or intended %).  
3. Run regression on staging.  
4. Run `scripts/audit-fractional-variant-prices.php` and review the generated report locally.  
5. One product: calculate → accept → Save prices; verify variants whole rupees.  
6. Spot-check PDP, cart, checkout for one fractional legacy SKU (still shows paise until corrected).  
7. Explicit approval to publish production selling prices.