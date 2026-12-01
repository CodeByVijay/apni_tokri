# Browser regression — Chopped Tomato (local fixture)

**Environment:** `http://127.0.0.1/veggie_tokri` (local DB only)  
**Product:** `Chopped Tomato` — edit id **7** (mirrors prod product 12: 4 packs 100g / 250g / 500g / 1kg, single vegetable)  
**Date:** 2026-12-01  
**Deploy:** Not approved — screenshots for review only.

## Workflow exercised

| Step | Result |
|------|--------|
| Cost & pricing → Simple setup | Tomato, 15% wastage, pack qty auto-filled from variant names |
| **Save & calculate prices** | HTTP 302, flash success, **4** `price_suggestions` rows (no 500) |
| Price review | Suggested prices shown (e.g. 100g → ₹17.90); **Accept** / **Save prices…** separate from **Save product** |
| Advanced UI | Hidden until “Show advanced ingredient & charge overrides” |

## Screenshots

| File | Description |
|------|-------------|
| `screenshots/chopped-tomato-01-simple-setup.png` | Primary button + simple panel + today’s rate beside Tomato |
| `screenshots/chopped-tomato-02-price-review.png` | After save (viewport) |
| `screenshots/chopped-tomato-03-suggestions-calculated.png` | Full page with four suggestions + accept state |

## Automated checks (run before deploy)

```bash
php8.3 scripts/run-in-disposable-db.php scripts/test-pricing-ux-phase.php
# HTTP (set local admin creds, no secrets in repo):
# APNI_TOKRI_VERIFY_ADMIN_EMAIL=... APNI_TOKRI_VERIFY_ADMIN_PASS=... \
#   php8.3 scripts/verify-admin-product-pricing-quick-setup.php
```

## Transaction safety (existing product + Cost tab)

On **Save product** with `pricing_present`, general + variants + costing run inside `Database::transaction()`; failure rolls back all three (see `admin/products/edit.php` atomic path). **Save & calculate prices** only runs `ProductPricingAdmin::savePricingConfig` + `PricingReview::calculateProduct` — it does not change product name, stock, or variants.

## Post-deploy (production)

Re-test **product id 12** on live admin after your approval; do not deploy until sign-off.