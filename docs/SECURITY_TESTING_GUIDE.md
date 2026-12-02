# Security testing guide (Veggie Tokri)

This project includes an automated security regression suite under `scripts/security/`. Use it after security-sensitive changes and before production releases.

## Requirements

- **PHP 8.3+** (CLI)
- Local MySQL and application config (`includes/config.local.php`)
- For integration tests: `scripts/run-in-disposable-db.php` (creates `apni_tokri_tmp_*` databases)

## Quick start

From the repository root:

```bash
bash scripts/security/run-security-suite.sh
```

This runs:

| Script | Purpose |
|--------|---------|
| `audit-sql-security.php` | Static PDO / SQL pattern audit |
| `test-input-security.php` | CSRF, headers, `.htaccess` blocks |
| `test-file-upload.php` | Upload validation and `uploads/` hardening |
| `audit-sensitive-files.php` | Secrets, dumps, cron HTTP, optional HTTP probes |
| `test-authentication.php` | Password hashing, session, OTP, logout (disposable DB) |
| `test-authorization.php` | Admin guard, webhooks, order scoping (disposable DB) |
| `test-commerce-security.php` | Cart price guards, checkout auth (disposable DB) |
| `scripts/test-cart-price-validation.php` | Cart price regression |
| `scripts/test-admin-session-timeout.php` | Admin idle / absolute session timeout |

## Running individual scripts

**Static only (no DB writes):**

```bash
php scripts/security/audit-sql-security.php
php scripts/security/test-input-security.php
php scripts/security/test-file-upload.php
php scripts/security/audit-sensitive-files.php
```

**Disposable DB integration:**

```bash
php scripts/run-in-disposable-db.php scripts/security/test-authentication.php
php scripts/run-in-disposable-db.php scripts/security/test-authorization.php
php scripts/run-in-disposable-db.php scripts/security/test-commerce-security.php
```

**Related existing regressions:**

```bash
php scripts/run-in-disposable-db.php scripts/test-cart-price-validation.php
php scripts/run-in-disposable-db.php scripts/test-admin-session-timeout.php
php scripts/test-bulk-import-download-security.php
```

## Safety rules

- Integration scripts refuse non-disposable database names (see `scripts/lib/test_script_safety.php`).
- The suite attempts a **best-effort `mysqldump`** to `storage/backups/pre-security-audit-*.sql` before running; configure MySQL CLI credentials if you want backups to succeed.
- HTTP probes in `audit-sensitive-files.php` only run when `app.base_url` points at `localhost` or `127.0.0.1`.
- Do **not** point active penetration tests at production without separate owner approval.

## Interpreting results

- Each line is `OK:`, `FAIL:`, or `SKIP:`.
- Any `FAIL` causes a non-zero exit code from that script; `run-security-suite.sh` fails if any script fails.
- Some `OK` lines document **known findings** (for example fail-open auth paths detected by regex); see `docs/SECURITY_AUDIT_REPORT.md`.

## Optional external tools

Not wired into CI by default; recommended periodically on a local/staging clone:

- **OWASP ZAP** baseline scan against localhost storefront and admin login
- **Semgrep** with `p/php` ruleset on `includes/`, `admin/`, `ajax/`
- **Composer Audit** if PHP dependencies are added via Composer

## Extending the suite

- Shared helpers: `scripts/security/includes/security_audit_lib.php`
- Follow existing conventions: CLI-only, `declare(strict_types=1);`, disposable DB for mutations
- Add new scripts to `scripts/security/run-security-suite.sh`