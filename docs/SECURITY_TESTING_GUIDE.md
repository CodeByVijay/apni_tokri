# Security testing guide (Veggie Tokri)

Automated security regression suite under `scripts/security/`, extended in **Phase 2** (December 2026).

## Requirements

- **PHP 8.3+** (CLI)
- Local MySQL and `includes/config.local.php`
- Integration tests: `scripts/run-in-disposable-db.php` (creates `apni_tokri_tmp_*` databases)

## Quick start

```bash
bash scripts/security/run-security-suite.sh
```

### Suite contents

| Script | Type | Purpose |
|--------|------|---------|
| `audit-sql-security.php` | Static | PDO / SQL patterns in app layers |
| `test-input-security.php` | Static | CSRF, headers, `.htaccess` |
| `test-file-upload.php` | Static + fixtures | Upload validation, `uploads/` hardening |
| `audit-sensitive-files.php` | Static + HTTP | Secrets, dumps, `CronHttpGate`, localhost probes |
| `test-cron-http-gate.php` | Static + HTTP | Cron CLI/HTTP policy, no query-string secrets |
| `test-authentication.php` | Static + DB | Password hashing, fail-closed customer auth |
| `test-customer-auth-fail-closed.php` | DB | DB failure simulation, disabled accounts, notices |
| `test-authorization.php` | Static + DB | Admin guard, order scoping |
| `test-idor-extended.php` | DB | Addresses, orders, invoice scoping |
| `test-commerce-security.php` | DB | Cart price guards |
| `test-checkout-payment.php` | Static + DB | Checkout totals, webhook idempotency hooks |
| `scripts/test-cart-price-validation.php` | DB | Cart unit price regression |
| `scripts/test-admin-session-timeout.php` | DB | Admin session idle/absolute timeout |
| `scripts/test-bulk-import-download-security.php` | Static (+ runtime) | Admin bulk download guards |

## Individual commands

**Static only:**

```bash
php scripts/security/audit-sql-security.php
php scripts/security/test-cron-http-gate.php
```

**Disposable DB:**

```bash
php scripts/run-in-disposable-db.php scripts/security/test-customer-auth-fail-closed.php
php scripts/run-in-disposable-db.php scripts/security/test-idor-extended.php
```

## Simulating customer auth DB failure

`CustomerAuth` honours `APNI_TOKRI_TEST_FORCE_CUSTOMER_AUTH_DB_FAIL=1` **in CLI tests only** (throws inside the active check). The disposable test script sets and clears this variable.

## Cron HTTP testing (localhost)

1. Set `cron.secret` in admin settings to a random string **≥ 32 characters**.
2. **Do not** use `?secret=` in URLs (removed in Phase 2).
3. Authorized call:

```bash
curl -sS -H "X-Cron-Secret: YOUR_SECRET" "http://localhost/veggie_tokri/cron/expire_unpaid_orders.php"
```

4. Unauthorized call should return **403** or **503** (if secret not configured).

**Production:** prefer PHP CLI in crontab:  
`php /path/to/cron/expire_unpaid_orders.php`

## Related functional regressions (Phase 2 gate)

Run after security work on the same branch:

```bash
bash scripts/run-pricing-regression-suite.sh
php scripts/run-in-disposable-db.php scripts/test-product-ingredient-sync.php
php scripts/run-in-disposable-db.php scripts/test-customer-remember-login.php
```

Optional browser checks (see pricing suite): set `APNI_TOKRI_VERIFY_ADMIN_EMAIL` / `APNI_TOKRI_VERIFY_ADMIN_PASS`.

## Safety rules

- `TestScriptSafety::assertDisposableDatabaseOrAbort()` blocks production DB mutation.
- Best-effort `mysqldump` to `storage/backups/pre-security-audit-*.sql` before suite (requires MySQL CLI credentials).
- No active penetration testing against production.

## CSP enforcement toggle

In `config.local.php` (see `includes/config.example.php`):

```php
'security' => [
    'csp' => [
        'enabled' => true,
        'enforce' => false, // true only after inline-handler backlog cleared
    ],
],
```

See `docs/SECURITY_REMEDIATION_P2.md` for known Report-Only violations before setting `enforce => true`.