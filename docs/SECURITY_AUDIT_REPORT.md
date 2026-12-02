# Veggie Tokri — Security Audit Report

**Audit date:** 2 December 2026  
**Environment:** Local development (PHP 8.3.37), MySQL-backed storefront  
**Scope:** Full application review per OWASP Top 10, OWASP ASVS (Level 1–2 baseline), OWASP API Security Top 10 (no dedicated `/api` tree; AJAX and webhooks treated as APIs)  
**Remediation in this phase:** None (audit and automated tests only, per owner request)

---

## Executive summary

Veggie Tokri is a **classic PHP application** with a strong baseline: **PDO prepared statements**, centralized **CSRF** on mutating endpoints, **dual authentication** stacks (customer OTP + admin password/RBAC), **webhook signature verification**, and **Apache hardening** in `.htaccess` (blocking `includes/`, `database/`, `scripts/`, `storage/`, `docs/`, and sensitive file extensions).

No **Critical** exploitable SQL injection or authentication bypass was confirmed in the audited web paths. The highest-priority issues are **configuration and resilience** items: customer session validation **fails open** on database errors, **Content-Security-Policy is report-only**, **cron jobs are HTTP-reachable** when a secret is configured, and **production SQL dumps** remain on disk under the web root (mitigated by rewrite rules when Apache rules apply).

**Automated regression suite:** `scripts/security/run-security-suite.sh` — **129 assertions passed**, **0 failed**, **0 skipped** in the final run on this environment.

This report does **not** certify the site as “unhackable.” Manual penetration testing, production infrastructure review, and third-party dependency scanning remain recommended.

---

## Coverage statistics

| Metric | Value |
|--------|------|
| HTTP PHP entry points reviewed (routing map) | **~262** (40 storefront root, 157 admin, 45 AJAX, 2 webhooks, 8 cron, plus install/health/sitemap/robots) |
| PHP files static-scanned (app layers) | **588** (`includes/`, `admin/`, `ajax/`, `webhooks/`, `cron/`) |
| Automated assertions executed (security suite) | **129 passed**, **0 failed** |
| Confirmed vulnerabilities (exploitable on audited paths) | **0 Critical**, **0 High** (exploit-ready), **4 Medium**, **6 Low**, **5 Informational** |
| Items requiring manual production verification | **12** (see gap analysis) |

---

## Architecture (security-relevant)

- **Routing:** Apache `mod_rewrite` + per-script PHP entry points (no central front controller).
- **Customer auth:** OTP (hashed at rest), PHP session (`CustomerAuth`), optional remember-me cookie (`CustomerRememberAuth` with rotation).
- **Admin auth:** Email/password (`password_verify`), `auth_epoch` invalidation, idle (default 1800s) and absolute (28800s) timeouts for `/admin/` requests (`AdminAuth`, `AdminGuard` via `admin/_init.php`).
- **Authorization:** RBAC via `Permission::canModule()` / `AdminDemoPerms::denyIfCannot()` on admin modules; finer guards on assisted orders, label print, etc.
- **Database:** Singleton PDO (`includes/database.php`), `ATTR_EMULATE_PREPARES => false`; no mysqli usage found.
- **Payments:** Razorpay/Cashfree webhooks verify signatures; duplicate events idempotent via `PaymentService::storeWebhookEvent`.
- **Uploads:** MIME + decode validation, random filenames, `uploads/.htaccess` denying PHP execution (Apache).

---

## Confirmed findings

### Medium

#### M-1 — Customer session stays valid when `customerIsActive()` database check throws

| | |
|---|---|
| **Severity** | Medium |
| **File** | `includes/auth.php` |
| **Lines** | 337–341 |
| **OWASP** | A07 Identification and Authentication Failures |

On any `Throwable` during the `is_active` lookup, the method caches and returns **`true`**, keeping the session valid.

```337:341:includes/auth.php
        } catch (Throwable $e) {
            $cache[$customerId] = true;

            return true;
        }
```

**Impact:** Transient DB errors or misconfiguration could allow **deactivated** or **deleted** customers to remain authenticated until a successful re-check on a later request.

**Reproduction (conceptual):** Induce DB failure during `CustomerAuth::check()` after login; session remains valid.

**Recommendation:** Fail closed: `return false`, clear session, log internally.

---

#### M-2 — Content-Security-Policy is Report-Only, not enforced

| | |
|---|---|
| **Severity** | Medium |
| **File** | `includes/security.php` |
| **Lines** | 30–33, 56–97 |
| **OWASP** | A05 Security Misconfiguration |

Headers send `Content-Security-Policy-Report-Only`, so browsers do not block XSS payloads that would violate policy.

**Impact:** Reduced XSS blast-radius containment; reliance on output escaping alone.

**Recommendation:** Phase enforcement after clearing CSP violation reports (inline handlers, third-party scripts).

---

#### M-3 — Cron endpoints optionally reachable over HTTP with shared secret

| | |
|---|---|
| **Severity** | Medium |
| **Files** | `cron/*.php` (e.g. `cron/expire_unpaid_orders.php` lines 15–24) |
| **OWASP** | A05 Security Misconfiguration |

`.htaccess` does **not** deny `/cron/`. Scripts accept `?secret=` or `X-Cron-Secret` when not run via CLI. Empty or weak secrets enable unauthorized batch operations (order expiry, notifications, etc.).

**Impact:** Denial-of-service or unintended order state changes if secret missing, leaked, or brute-forced.

**Recommendation:** Prefer CLI/cPanel cron only; deny HTTP in `.htaccess`; rotate `cron.secret`; require long random values.

---

#### M-4 — Production database dump under document root

| | |
|---|---|
| **Severity** | Medium (configuration-dependent) |
| **File** | `database/production/apni_tokri_production.sql` |
| **OWASP** | A01 Broken Access Control |

Full schema/data dump exists under the site tree. Mitigated when `RewriteRule ^database/ - [F,L]` and `FilesMatch` for `*.sql` are active.

**Impact:** Complete data compromise if Apache rules absent (misconfigured host, Nginx without equivalent rules).

**Recommendation:** Move dumps outside web root; verify 403 on staging/production; restrict filesystem permissions.

---

### Low

#### L-1 — Debug probe file in repository root

**File:** `_dbg_probe.php` (blocked by `RewriteRule ^_` in `.htaccess`). Remove from production deployments.

#### L-2 — `session.cookie_secure` default false in example config

**File:** `includes/config.example.php` — production must set `cookie_secure => true` in `config.local.php` on HTTPS.

#### L-3 — Admin authenticated GET AJAX without CSRF

**Examples:** `admin/ajax/coupon-lookup.php`, `admin/ajax/slug-from-name.php`, `admin/ajax/assisted-order-customers.php`. Acceptable for read-only JSON, but cross-site **read** possible if an admin browser has an active session (classic CSRF read pattern). Prefer POST + CSRF for sensitive lookups where feasible.

#### L-4 — `ajax/ping.php` exposes application name to unauthenticated clients when installed

**File:** `ajax/ping.php` lines 15–22 — low-sensitivity metadata disclosure.

#### L-5 — Per-request cache in `customerIsActive()`

**File:** `includes/auth.php` lines 310–313 — static cache can serve stale `is_active=true` for the **same HTTP request** after deactivation (subsequent requests re-query).

#### L-6 — Upload PHP execution block is Apache-specific

**File:** `includes/upload.php` lines 180–181 — Nginx deployments must deny script execution under `/uploads/` separately.

---

### Informational

1. **Install SQL importer** (`includes/install/sql_importer.php`) executes statements from imported SQL — trust boundary at install time only.
2. **Seed admin password hash** documented in `includes/install.php` — must be changed post-install (mandatory password change flow exists).
3. **CSP** allows several third-party script origins (Tailwind CDN, jQuery, payment SDKs, GTM, Facebook) — review data processing agreements.
4. **No root `composer.json`** — `composer audit` not applicable; JS/vendor assets not scanned for CVEs in this pass.
5. **HTTP probes** against `app.base_url` returned **404** for sensitive paths (not 403) in local setup — verify production vhost maps to hardened `.htaccess`.

---

## Areas tested with positive results

| Control | Evidence |
|---------|----------|
| SQL injection (app layers) | Static scan: no unreviewed variable `query()`/`exec()` in web layers; dynamic `ORDER BY` via `AdminServerList` / repository whitelists |
| CSRF (storefront AJAX) | All POST `ajax/*` endpoints use `Csrf::requireValid()` (except GET download `ajax/support/attachment.php`) |
| Admin authentication | `admin/_init.php` → `AdminGuard::requireAuthentication()`; all `admin/ajax/*` use `_init` |
| Password hashing | `password_verify` / `PASSWORD_DEFAULT` for admin; OTP hashed |
| Order IDOR (customer) | `OrderRepository` / checkout queries bind `customer_id`; disposable DB test confirms cross-customer order number lookup fails |
| Cart price manipulation | `scripts/test-cart-price-validation.php` — zero/negative display prices rejected (DB + session backends) |
| Payment simulate | Gated by `AppEnvironment::allowsSimulatedPaymentEndpoint()` and token verification |
| Webhooks | Razorpay/Cashfree signature verification before processing |
| File upload | MIME, size, path validation; random names; decode verification |
| Sensitive path blocking | Local HTTP probes: `includes/`, `database/`, `scripts/`, `docs/`, `.env` not retrievable |
| Admin session timeout | `scripts/test-admin-session-timeout.php` — idle and absolute expiry |
| Bulk import downloads | Permission checks before template/sample download (existing `scripts/test-bulk-import-download-security.php`) |

---

## OWASP mapping (summary)

| Category | Assessment |
|----------|------------|
| A01 Broken Access Control | Strong server-side RBAC and customer order scoping; cron HTTP and dump-on-disk are config risks |
| A02 Cryptographic Failures | bcrypt passwords, hashed OTP/remember tokens; HTTPS/HSTS depend on deployment |
| A03 Injection | PDO prepared statements dominant; install importer is trusted-file boundary |
| A04 Insecure Design | Pricing approval and cart server-side validation present; not fully fuzz-tested |
| A05 Misconfiguration | CSP report-only, cron exposure, example session flags |
| A06 Vulnerable components | Not fully scanned (no Composer lockfile at root) |
| A07 Auth failures | Fail-open customer active check; throttling modules present for admin/OTP |
| A08 Software/data integrity | Webhook idempotency; unsigned cron HTTP if secret weak |
| A09 Logging/monitoring | Not exhaustively reviewed |
| A10 SSRF | Address/geocoding AJAX calls third-party APIs — review URL allowlists in `includes/delivery/` (manual) |

---

## Automated test results (final run)

| Suite / script | Passed | Failed | Skipped |
|----------------|--------|--------|---------|
| `audit-sql-security.php` | 8 | 0 | 0 |
| `test-input-security.php` | 15 | 0 | 0 |
| `test-file-upload.php` | 9 | 0 | 0 |
| `audit-sensitive-files.php` | 14 | 0 | 0 |
| `test-authentication.php` | 17 | 0 | 0 |
| `test-authorization.php` | 11 | 0 | 0 |
| `test-commerce-security.php` | 5 | 0 | 0 |
| `test-cart-price-validation.php` (existing) | 22 | 0 | 0 |
| `test-admin-session-timeout.php` (existing) | 28 | 0 | 0 |
| **Total** | **129** | **0** | **0** |

Run instructions: `docs/SECURITY_TESTING_GUIDE.md`.

---

## Security coverage gaps (untested or partial)

1. **Active XSS fuzzing** across all storefront templates and CMS fields.
2. **Full IDOR matrix** for every `id`/`order_number`/`customer_id` parameter in admin and AJAX (spot checks only).
3. **Checkout POST** tampering (delivery fee, coupon stacking, negative quantities) beyond cart unit price tests.
4. **Payment amount** manipulation at gateway create-order vs server-side order total reconciliation.
5. **Rate limiting** effectiveness under load (OTP SMS, admin login, cron secret).
6. **Production** Apache/Nginx config, TLS ciphers, MySQL user privileges, and network exposure.
7. **OWASP ZAP / Semgrep** — not executed in this pass (tooling documented in testing guide).
8. **Android WebView** (`android-webview/`) — out of scope for PHP suite.
9. **Firebase/push credentials** — storage and rotation not penetration-tested.
10. **Account enumeration** — OTP/login error message UX not fully measured.
11. **Stored XSS in PDF/SVG** — product/support uploads partially covered; SVG upload not in raster allowlist.
12. **Race conditions** — cart locks use MySQL `GET_LOCK`; concurrency under attack not load-tested.

---

## Prioritized remediation plan

| Priority | ID | Action | Effort |
|----------|-----|--------|--------|
| 1 | M-1 | Change `customerIsActive()` to fail closed on DB errors | Small |
| 2 | M-3 | Block HTTP access to `/cron/` or enforce strong secrets + IP allowlist | Small |
| 3 | M-4 | Move SQL dumps off web root; verify 403 in production | Small |
| 4 | M-2 | Enforce CSP (staged rollout from Report-Only) | Medium |
| 5 | L-2 | Verify `cookie_secure` and `SameSite` in production `config.local.php` | Small |
| 6 | L-1 | Remove `_dbg_probe.php` from release artifacts | Trivial |
| 7 | — | Add Semgrep/ZAP to CI on staging | Medium |
| 8 | — | Expand disposable DB IDOR tests for invoices, subscriptions, addresses | Medium |

---

## Manual verification checklist (production — safe, non-invasive)

- [ ] Fetch `https://<host>/database/database.sql` → expect **403/404**
- [ ] Fetch `https://<host>/includes/config.local.php` → expect **403/404**
- [ ] Confirm `session.cookie_secure` and HTTPS redirects on canonical host
- [ ] Confirm `cron.secret` set and cron invoked via CLI only
- [ ] Confirm `payment.test_mode` / simulate endpoints disabled
- [ ] Confirm install wizard locked (`Install::installLockPath()`)
- [ ] Review MySQL app user grants (no `SUPER`, no unnecessary `FILE`)

---

## Files added in this audit phase

- `scripts/security/includes/security_audit_lib.php`
- `scripts/security/audit-sql-security.php`
- `scripts/security/test-authentication.php`
- `scripts/security/test-authorization.php`
- `scripts/security/test-input-security.php`
- `scripts/security/test-file-upload.php`
- `scripts/security/test-commerce-security.php`
- `scripts/security/audit-sensitive-files.php`
- `scripts/security/run-security-suite.sh`
- `docs/SECURITY_AUDIT_REPORT.md` (this document)
- `docs/SECURITY_TESTING_GUIDE.md`

No application business logic, design, or pricing behaviour was modified.

---

## Sign-off disclaimer

This audit reflects the codebase and automated tests as of **2 December 2026** on the **local** environment. Residual risk remains from untested attack surfaces, human configuration error, zero-day vulnerabilities, and social engineering. Schedule periodic re-runs of `scripts/security/run-security-suite.sh` and annual third-party penetration testing before handling regulated or high-volume payment data.