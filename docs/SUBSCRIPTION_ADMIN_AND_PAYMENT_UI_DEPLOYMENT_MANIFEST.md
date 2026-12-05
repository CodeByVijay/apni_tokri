# Subscription admin plan editor & storefront payment UI — deployment manifest

**Date:** 2026-12-05  
**Schema:** None.

## Subscription payment page (`/subscription-payment`)

### Layout root cause

1. **`at-summary-list` inside `.at-card`** — summary rows use `display: flex` with `dd { flex-shrink: 0; white-space: nowrap }`. On narrow widths, label + amount rows could exceed the card width.
2. **`.at-card { overflow: hidden }`** — horizontal overflow inside the card was clipped instead of wrapping, which looked like broken alignment and cut-off amounts.
3. **Missing `at-payment-page` + `at-checkout-pay__card`** — order checkout payment (`payment.php`) already uses wrapping pay rows; subscription payment did not, so behaviour diverged on small screens.
4. **Long plan name + subscription number on one line** — no `min-w-0` / `break-words`, contributing to page-level overflow beside the card.

### Fix (markup only)

| File | Change |
|------|--------|
| `subscription-payment.php` | `at-payment-page` wrapper; header hierarchy; `at-checkout-pay__card` rows for amount/deliveries/currency; `min-w-0` / responsive button stack. No payment logic changes. |

### Responsive / simulate QA

```bash
VT_HTTP_BASE=http://localhost/veggie_tokri php8.3 scripts/seed-subscription-payment-layout-fixture.php
VT_HTTP_BASE=http://localhost/veggie_tokri php8.3 scripts/test-subscription-payment-page-layout.php
# Optional (requires Node + Playwright): scripts/verify-subscription-payment-layout.mjs
```

Viewports: 320, 360, 390, 430, 768, 1024, 1280, 1440, 1920 (Playwright script). Simulated success → `subscription-details`; failure → `?failed=1` warning.

**Results (2026-12-05, local `VT_HTTP_BASE=http://localhost/veggie_tokri`):** `test-subscription-payment-page-layout.php` — **PASS** (markup + simulate success/failure). `test-subscription-plan-admin-ui.php` — **PASS**.

---

## Subscription plan Create/Edit (admin UI)

| File | Change |
|------|--------|
| `admin/subscriptions/plan-edit.php` | Wired to shared form partial; asset includes. |
| `includes/partials/admin/subscription-plan-form.php` | Sectioned layout, helpers, live preview/summary (display only). |
| `assets/css/admin-subscription-plan-form.css` | Page-scoped admin plan form layout (not global storefront CSS). |
| `assets/js/admin-subscription-plan-form.js` | Live preview, frequency UI, save guard. |
| `scripts/test-subscription-plan-admin-ui.php` | POST field parity + markup checks. |

```bash
php scripts/test-subscription-plan-admin-ui.php
```

---

## Combined deploy bundle (PHP + scoped assets)

Deploy together; no DB migration.

```
subscription-payment.php
admin/subscriptions/plan-edit.php
includes/partials/admin/subscription-plan-form.php
assets/css/admin-subscription-plan-form.css
assets/js/admin-subscription-plan-form.js
scripts/test-subscription-plan-admin-ui.php
scripts/seed-subscription-payment-layout-fixture.php
scripts/test-subscription-payment-page-layout.php
scripts/verify-subscription-payment-layout.mjs
```

Rollback: revert files above. No schema rollback.