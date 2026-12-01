# Smart Pricing — UI/UX polish report (presentation only)

**Date:** 2026-12-01  
**Scope:** Visual hierarchy, spacing, buttons, tables, empty states — **no** business logic, DB, or workflow changes.  
**Commit / deploy:** Not done — awaiting your approval.

## Confirmation

| Area | Changed? |
|------|----------|
| Pricing formulas, validation, permissions, transactions | **No** |
| Database schema | **No** |
| Form field names, POST actions, save paths | **No** (display-only numeric trimming in pack qty inputs) |
| Accept / Reject / Custom / Save prices / Save product | **No** (styling only) |

## Visual improvements

### Product → Cost & pricing tab
- Unified **section cards** with `at-admin-card__head` titles: Cost configuration → Pack sizes → Save bar → Price review & approval.
- **Save & calculate prices** moved **after** pack-size fields (workflow order), full-width on mobile.
- Simple setup: neutral `at-pricing-simple` panel (removed heavy green box); rate line uses `at-pricing-simple__rate`.
- Warnings use compact amber `at-pricing-simple__notice`.
- Pack table: `at-pricing-table--pack` — tighter inputs, numeric column alignment, trimmed display for qty (e.g. `100` not `100.000`).
- Price review: suggested column emphasised; ↑/↓ diff labels; Accept primary, Reject secondary; **Custom price** as a proper control (not underline link); bulk actions grouped in `at-pricing-review-bulk`; dashed `at-pricing-empty` states.

### Pricing management
- **Home:** link cards and setup checklist use shared `at-pricing-link-card` / `at-pricing-setup-step` (less inline CSS).
- **Purchase rates:** “Next step” callout uses `at-pricing-highlight-card` with responsive button row.
- **Review prices:** same review table polish as product tab (suggested, diff, row actions, bulk bar).

## Components reused

- `at-admin-card`, `at-admin-card__head`, `at-admin-card__body`
- `at-admin-table`, `at-admin-table--cards`, `is-num`, `is-actions`
- `at-btn` variants (`--primary`, `--secondary`, `--ghost`, `--sm`)
- `at-status`, `at-label`, `at-input`, `at-select`, `at-muted`, `at-alert`
- Existing admin tabs (`at-admin-tabs--settings`)

New CSS is scoped under `.at-pricing-*` in `assets/css/apni-tokri.css` only.

## Files modified

| File | Change |
|------|--------|
| `assets/css/apni-tokri.css` | Smart Pricing presentation block (~`.at-pricing-*`) |
| `includes/partials/admin/product-pricing-panel.php` | Layout, classes, save bar placement, review UI |
| `admin/pricing/index.php` | Card / checklist styling classes |
| `admin/pricing/rates.php` | Highlight callout layout |
| `admin/pricing/review.php` | Review table & bulk bar classes |

## Regression tests

```text
php8.3 scripts/run-in-disposable-db.php scripts/test-pricing-ux-phase.php  → ALL PASS
php8.3 scripts/verify-admin-product-pricing-quick-setup.php (static checks) → STATIC OK
```

Browser: Chopped Tomato local product **7** — costing save, suggestions, accept flow manually verified after polish.

## Screenshots (before / after)

| Path | Description |
|------|-------------|
| `ui-polish/before/product-cost-tab-before.png` | Pre-polish Cost tab (Simple setup + top save button) |
| `ui-polish/before/product-review-before.png` | Pre-polish price review |
| `ui-polish/after-desktop/product-cost-after-desktop.png` | Post-polish full Cost & pricing tab |
| `ui-polish/after-desktop/pricing-home-after-desktop.png` | Post-polish Pricing management home |

Existing acceptance captures under `docs/pricing-acceptance/screenshots/` remain for earlier Chopped Tomato workflow.

**Recommended before approval:** Capture 390px width on Cost tab and Review prices (same URLs) to complete mobile set — CSS includes `@media (max-width: 640px)` rules for save bar and bulk buttons.

## Known limitations

- Central **Review prices** page is wide on desktop; mobile relies on existing card-table stacking (unchanged behaviour).
- Cost breakdown remains a `<details>` block (secondary by design).
- Some pricing subpages (raw materials bulk add, history restore) only inherit global admin styles; no page-specific polish in this pass beyond home / rates / review alignment.

## Deploy note

When you approve: deploy changed PHP + `apni-tokri.css` together (CSS is required for the new layout). Re-test product **12** on production Cost tab after deploy.