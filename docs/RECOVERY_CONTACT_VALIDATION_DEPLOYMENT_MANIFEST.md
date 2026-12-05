# Recovery contact validation — deployment manifest

**Date:** 2026-12-05  
**Schema:** None.

## Root cause

`CartRecoveryAdminService::parseSendInput()` always set `email` and `mobile` to empty strings. In `CartRecoverySendService::send()`, PHP’s `??` operator does **not** treat `''` as missing, so profile `customers.email` / `customers.mobile` were never loaded. Email sends failed with **“Valid customer email required.”** even when the customer detail page showed valid contact info.

## Runtime files changed

| File | Change |
|------|--------|
| `includes/admin/cart_recovery_admin.php` | Omit `email`/`mobile` keys when not provided in POST. |
| `includes/commerce/cart_recovery_send.php` | Contact lookup by `customers.id`; `normalizeEmail` / `normalizeMobileIndia`; channel-specific pre-check; preview returns `contacts`. |
| `admin/ajax/cart-recovery.php` | `meta` includes `contacts`. |
| `includes/partials/admin/abandoned-cart-recovery-drawer.php` | Recipient email + masked mobile display. |
| `assets/js/admin-cart-recovery.js` | Show recipients; disable send per channel; preserve button state after AJAX. |
| `scripts/test-recovery-contact-validation.php` | Acceptance tests. |

## Test results (2026-12-05)

```bash
php8.3 scripts/run-in-disposable-db.php scripts/test-recovery-contact-validation.php
php8.3 scripts/run-in-disposable-db.php scripts/test-cart-recovery-phase3-final-acceptance.php
php8.3 scripts/run-in-disposable-db.php scripts/test-registration-marketing-recovery.php
```

| Suite | Result |
|-------|--------|
| `test-recovery-contact-validation.php` | **PASS** |
| `test-cart-recovery-phase3-final-acceptance.php` | **PASS** (26/26) |
| `test-registration-marketing-recovery.php` | **PASS** |

## Manual QA (no production sends)

- `/admin/customers/view?id=*` — drawer shows **Email to:** profile address; **WhatsApp:** masked `+91 XX••••YY`.
- Email-only / mobile-only customers — opposite channel button disabled; previews still load.
- `/admin/marketing/abandoned-carts/` — same drawer behavior (shared partial + JS).