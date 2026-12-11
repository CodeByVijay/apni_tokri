# Pre-launch security remediation — deployment manifest

**Date:** 2026-12-05  
**Git commit:** Not committed per owner restriction (local changes only).

## Changed files

| File | Change |
|------|--------|
| `includes/auth.php` | Customer idle/absolute session timeouts; preserve guest/OTP session keys on expiry |
| `includes/config.example.php` | `security.customer_session` defaults |
| `admin/ajax/slug-from-name.php` | Module permission gate (products/categories/cms/settings) |
| `includes/commerce/cart_activity.php` | Fixed savepoint constant (no dynamic SQL name) |
| `scripts/security/audit-sql-security.php` | Allowlist reviewed `cart_activity` savepoints |
| `scripts/security/test-authentication.php` | Static checks for customer session lifetime |
| `scripts/security/run-security-suite.sh` | Includes `test-customer-session-timeout.php` |
| `scripts/test-customer-session-timeout.php` | **New** disposable-DB regression |
| `scripts/security/scan-git-secrets.sh` | **New** read-only Git secret scan |
| `storage/secrets/README.md` | **New** key usage + Git guidance |
| `docs/PRE_LAUNCH_SECRET_ROTATION_RUNBOOK.md` | **New** rotation procedure (no auto-exec) |
| `docs/CSP_ENFORCEMENT_READINESS.md` | **New** local/staging CSP enforce checklist |
| `docs/PRE_LAUNCH_OWNER_SECURITY_CHECKLIST.md` | **New** production owner checks |

## Git index (local)

- `git rm --cached storage/secrets/master.key` executed — **stage for next owner commit**; file remains on disk.

## Deploy steps (owner)

1. Deploy PHP changes to staging; merge `config.example.php` keys into production `config.local.php` (`security.customer_session`).
2. **Do not** set `security.csp.enforce => true` on production until CSP sign-off.
3. Commit: application changes + untrack `master.key` + keep `.gitkeep` only under `storage/secrets/`.
4. Run owner checklist: `docs/PRE_LAUNCH_OWNER_SECURITY_CHECKLIST.md`.
5. If rotation approved: `docs/PRE_LAUNCH_SECRET_ROTATION_RUNBOOK.md`.

## Rollback

| Change | Rollback |
|--------|----------|
| Customer session timeouts | Remove `security.customer_session` from config or set both timeouts to `0`; redeploy prior `includes/auth.php` |
| Slug AJAX RBAC | Revert `admin/ajax/slug-from-name.php` |
| Savepoint / audit | Revert `cart_activity.php` + `audit-sql-security.php` |
| Git untrack | `git add storage/secrets/master.key` only if intentionally re-tracking (not recommended) |

## Test results (local)

- `bash scripts/security/run-security-suite.sh` — **all passed** (incl. `audit-sql-security`, customer + admin session timeout)
- `scripts/test-production-readiness.php` — **PASS**
- `scripts/test-cart-price-validation.php` (disposable) — **0 failures**
- `scripts/security/test-idor-extended.php` — run via disposable runner
- `scripts/security/test-checkout-payment.php` — static checks pass

## Remaining owner-only

- Secret/credential rotation (if production used Git-tracked key or historical `config.local.php`)
- CSP production enforce
- Play Review OTP, DB grants, cron, filesystem permissions — see owner checklist