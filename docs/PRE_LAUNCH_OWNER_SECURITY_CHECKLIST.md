# Owner-only production security checklist

Complete on the **live server** (cPanel, MySQL, firewall). Mark **NOT VERIFIED** where you lack access.  
Agent denial of remote MySQL from a dev IP does **not** prove MySQL is hardened.

**Related:** `docs/PRE_LAUNCH_CREDENTIAL_ROTATION_CHECKLIST.md`, `docs/PRE_LAUNCH_SECRET_ROTATION_RUNBOOK.md`, `docs/PRODUCTION_DEPLOYMENT_EXCLUDE.txt`, `bash scripts/security/check-production-deploy.sh`

---

## Application environment

| # | Item | How to verify | Status |
|---|------|----------------|--------|
| 1 | **`app.env`** | `config.local.php` → `production` / `prod` | |
| 2 | **`app.debug`** | `false` on production | |
| 3 | **PHP `display_errors`** | `phpinfo()` or `php.ini` / MultiPHP INI → Off for production vhost | |
| 4 | **`log_errors`** | On; errors not shown to visitors | |

## Sessions & transport

| # | Item | How to verify | Status |
|---|------|----------------|--------|
| 5 | **HTTPS** | Browser padlock; HTTP redirects to HTTPS | |
| 6 | **Session cookies** | `curl -sI https://veggietokri.com/` → `Set-Cookie` includes `Secure; HttpOnly; SameSite` | |
| 7 | **CSP enforce** | Still **Report-Only** until `docs/CSP_ENFORCEMENT_READINESS.md` sign-off | |

## Payments

| # | Item | How to verify | Status |
|---|------|----------------|--------|
| 8 | **`payment.test_mode`** | Admin → Gateways: sandbox/test **off** | |
| 9 | **`payment.active_gateway`** | Live gateway (not `simulate`) | |
| 10 | **Simulate endpoint** | `curl -s -o /dev/null -w "%{http_code}" -X POST https://veggietokri.com/ajax/payment/simulate` → not success path for payment | |

## SMS / OTP

| # | Item | How to verify | Status |
|---|------|----------------|--------|
| 11 | **`sms.operation_mode`** | **live** or **disabled** — not `test` | |
| 12 | **`sms.test.fixed_otp`** | Empty / unset | |
| 13 | **Play Review Access** | Admin → App review access: **disabled** unless Play review active | |
| 14 | **OTP rate limits** | Exercise resend on staging only; confirm cooldown in production config | |

## Cron

| # | Item | How to verify | Status |
|---|------|----------------|--------|
| 15 | **Prefer CLI** | cPanel: `/usr/bin/php /home/USER/path/cron/*.php` | |
| 16 | **`cron.secret`** | ≥ 32 random chars in settings if HTTP cron used | |
| 17 | **HTTP cron** | `curl -s -o /dev/null -w "%{http_code}" https://veggietokri.com/cron/expire_unpaid_orders` → **403** or **503** (not 200); **never** `?secret=` in URL | |
| 18 | **Header only** | If using HTTP: `curl -H "X-Cron-Secret: …" …` — confirm jobs run; check access logs omit secret | |

## Files & deploy hygiene

| # | Item | How to verify | Status |
|---|------|----------------|--------|
| 19 | **Deploy exclude** | Sync uses `docs/PRODUCTION_DEPLOYMENT_EXCLUDE.txt`; run `check-production-deploy.sh` before release | |
| 20 | **No `zzfx-login.php`** | Absent from server docroot | |
| 21 | **`config.local.php` permissions** | Mode `0640`; outside docroot if possible | |
| 22 | **Encryption key** | `encryption.master_key_path` outside docroot; **no** `storage/secrets/master.key` from dev repo copied over production key | |
| 23 | **Invoice path** | `storage.invoices_path` private; PDFs not web-listed | |

## Database & hosting

| # | Item | How to verify | Status |
|---|------|----------------|--------|
| 24 | **DB user grants** | `SHOW GRANTS` — no `SUPER`, `FILE`, minimal DDL | |
| 25 | **Not MySQL root** | App DSN uses dedicated user | |
| 26 | **MySQL network** | External port scan / firewall — 3306 not public (**NOT VERIFIED** from dev agent alone) | |
| 27 | **phpMyAdmin** | Not public or IP-restricted + 2FA | |
| 28 | **Backups** | mysqldump stored **outside** public docroot; encrypted at rest | |

## Git / history

| # | Item | How to verify | Status |
|---|------|----------------|--------|
| 29 | **Historical secrets** | Complete `docs/PRE_LAUNCH_CREDENTIAL_ROTATION_CHECKLIST.md` if shared remotes ever held production config | |

---

## Quick production HTTP spot-checks (non-destructive)

```bash
BASE=https://veggietokri.com
for p in /.env /includes/config.local.php /storage/secrets/ /scripts/security/ ; do
  printf "%s " "$p"; curl -s -o /dev/null -w "%{http_code}\n" "$BASE$p"
done
```

Expect **403** (or **404** for gated dev surfaces). Empty **403/503** on cron without auth is acceptable; **200** on sensitive paths is not.