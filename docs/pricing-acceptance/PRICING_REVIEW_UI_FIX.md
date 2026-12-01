# Pricing Review table UI fix (presentation layer)

## Scope

- Product **Cost & Pricing** tab review table (`includes/partials/admin/product-pricing-panel.php`)
- Central **Review Prices** (`admin/pricing/review.php`)
- Shared row partial: `includes/partials/admin/pricing-review-table-rows.php`
- Display helpers: `includes/pricing/pricing_display.php`
- Styles: `assets/css/apni-tokri.css` (`.at-pricing-review-*`)
- Behaviour: `assets/js/admin.js` (`data-at-pricing-detail-toggle`)

No database, approval, margin, rounding, or selling-price logic changes.

## UI behaviour

1. **Compact rows** — table layout, tighter padding, right-aligned numeric columns, compact identity badges.
2. **Cost breakdown** — collapsed by default in a **full-width detail row** (`tr.at-pricing-review-detail`) opened via **Breakdown** / **Custom price**; KV grid via `PricingDisplay::renderBreakdownPanel()`.
3. **Quantity display** — `purchased_qty` in snapshots is in recipe `qty_unit`; UI now formats via `PricingDisplay::purchasedForDisplay()` / `ingredientLine()` (e.g. `100 g usable → 117.6 g purchased`, not `117.64… kg`). **Display-only**; calculator unchanged.
4. **Actions** — Accept / Reject / Undo / Custom / Breakdown in one `at-pricing-row-actions` group with standard `at-btn--sm` sizes.
5. **Mobile** — existing `at-admin-table--cards`; detail row visually attached to variant card when expanded.
6. **Bulk toolbar** — `at-pricing-review-bulk__row` layout aligned between product tab and central review.

## Regression tests

```bash
php8.3 scripts/run-in-disposable-db.php scripts/test-pricing-review.php
```

Includes `PricingDisplay` quantity assertions (end of script).

## Visual QA (required before deploy)

Manual sign-in to admin, then capture desktop + mobile at:

`320`, `360`, `390`, `430`, `768`, `1024`, `1366`, `1920` px

Pages:

- `/admin/pricing/review.php`
- `/admin/products/edit.php?id=<id>#pricing` (product with suggestions)

Checklist:

- [ ] Collapsed rows ~64–80px where practical
- [ ] Expanded breakdown does not stretch main row
- [ ] Ingredient purchased quantities use correct units
- [ ] No horizontal overflow on narrow viewports
- [ ] Bulk toolbar + Save Prices prominence
- [ ] Before/after screenshots stored under `docs/pricing-acceptance/pricing-review-ui/` (after deploy candidate only)

**Do not deploy without owner approval.**