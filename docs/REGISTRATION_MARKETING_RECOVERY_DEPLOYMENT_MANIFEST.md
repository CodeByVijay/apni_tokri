# Registration marketing & recovery — deployment manifest

**Date:** 2026-12-05  
**Schema:** No new migrations (uses `customer_marketing_preferences` from 1.55.0).

## Runtime files changed

| File | Purpose |
|------|---------|
| `verify-otp.php` | Registration email hint copy (Email & WhatsApp offers). |
| `includes/commerce/customer_otp_registration.php` | Opt-in email + WhatsApp marketing on new registration with consent. |
| `includes/commerce/customer_marketing_preferences.php` | `optInFromRegistration`, `saveFromAdmin`, `normalizeChannel`. |
| `includes/commerce/abandoned_cart_eligibility.php` | `validateForPreview` (no consent gate); per-channel send consent. |
| `includes/commerce/cart_recovery_send.php` | Preview uses `validateForPreview`. |
| `admin/customers/view.php` | POST handler for admin marketing preferences. |
| `includes/partials/admin/customer-marketing-preferences.php` | Admin customer detail marketing UI. |
| `includes/partials/admin/abandoned-cart-recovery-drawer.php` | Inline status + WhatsApp confirm button. |
| `assets/js/admin-cart-recovery.js` | Inline messages instead of `alert()`; WhatsApp confirm UX. |
| `scripts/test-otp-login-ux.php` | Updated copy assertion. |
| `scripts/test-registration-marketing-recovery.php` | Acceptance tests (disposable DB). |

## Deploy steps

1. Deploy PHP/JS assets above (no `composer` / migration required if 1.55.0 already applied).
2. Clear opcode / CDN cache for `assets/js/admin-cart-recovery.js`.
3. Smoke-test: new registration OTP flow, admin customer marketing save, recovery drawer preview when one channel opted out.

## Rollback

Revert listed files; no DB rollback needed.

## Verification command

```bash
php8.3 scripts/run-in-disposable-db.php scripts/test-registration-marketing-recovery.php
php8.3 scripts/run-in-disposable-db.php scripts/test-otp-login-ux.php
php8.3 scripts/run-in-disposable-db.php scripts/test-cart-recovery-phase3-final-acceptance.php
```

## Test results (2026-12-05)

| Suite | Result |
|-------|--------|
| `scripts/test-registration-marketing-recovery.php` | **PASS** (17 checks) |
| `scripts/test-otp-login-ux.php` | **PASS** (ALL OTP LOGIN UX CHECKS OK) |
| `scripts/test-cart-recovery-phase3-final-acceptance.php` | **PASS** (26/26, ALL_OK) |