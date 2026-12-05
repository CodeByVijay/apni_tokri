# Registration marketing defaults — deployment manifest

**Date:** 2026-12-05  
**Schema:** None (uses `customer_marketing_preferences` from migration 1.55.0).

## Modified runtime files

| File | Change |
|------|--------|
| `includes/commerce/customer_marketing_preferences.php` | `SOURCE_REGISTRATION_DEFAULT`; `applyNewCustomerRegistrationDefaults()` sets both channels `opted_in` when still `unknown`. `tableReady()` unchanged. |
| `includes/commerce/customer_otp_registration.php` | New customer insert transaction calls `applyNewCustomerRegistrationDefaults()`. Legacy profile completion only `ensureRow()`. Returning login unchanged. |
| `verify-otp.php` | Email helper only: “Get order updates, invoices and offers.” (no extra registration controls). |
| `includes/partials/admin/customer-marketing-preferences.php` | Uses `CustomerMarketingPreferences::tableReady()`. |
| `my-marketing-preferences.php` | Customer can opt out per channel (unchanged save handler). |
| `scripts/test-registration-marketing-recovery.php` | OTP registration defaults, partial opt-out, re-login preservation. |
| `scripts/test-otp-login-ux.php` | verify-otp copy assertions. |

## Behavior

| Event | Marketing row |
|--------|----------------|
| **New** OTP registration (`INSERT` customer) | Row created; `email_status` + `whatsapp_status` = `opted_in`; source = `registration_default`. |
| **Legacy** profile completion | Row ensured only; statuses stay `unknown` unless already set. |
| **Returning** login | No marketing updates. |
| **Account → Marketing** save | Per-channel opt-in/out; source `customer_account`. |
| **Recovery send** | Still requires `opted_in` per channel (`channelAllowed`). |

No bulk update of existing customers.

## Deploy steps

1. Deploy the seven application files above (PHP only).
2. Clear PHP opcode cache if applicable.
3. Smoke: one new OTP registration → admin + account show both opted in; disable one channel → re-login → unchanged.

## Verification

```bash
php8.3 scripts/run-in-disposable-db.php scripts/test-registration-marketing-recovery.php
php8.3 scripts/run-in-disposable-db.php scripts/test-otp-login-ux.php
```

## Rollback

Revert listed files; no database rollback.