# Owner-only production security checklist

Complete on the **live server** (not verifiable from code alone).

| # | Item | How to verify |
|---|------|----------------|
| 1 | **Play Review fixed OTP** | Admin → Settings → App review access: **disabled**; no production reviewer mobile |
| 2 | **`app.env`** | `config.local.php` → `production` / `prod` |
| 3 | **`app.debug`** | `false` on production |
| 4 | **Session cookies** | `curl -sI https://veggietokri.com/` → `Set-Cookie` includes `Secure; HttpOnly; SameSite=Lax` |
| 5 | **DB user grants** | MySQL: `SHOW GRANTS FOR 'app_user'@'%';` — no `SUPER`, no `FILE`, minimal DDL |
| 6 | **MySQL network** | Port 3306 not reachable from public internet (firewall / bind-address) |
| 7 | **Cron** | Prefer CLI `php /path/cron/*.php`; HTTP jobs use `X-Cron-Secret` (≥32 chars), not query string |
| 8 | **`config.local.php` permissions** | Outside docroot or mode `0640`, owner `www-data` group |
| 9 | **Invoice + master key paths** | Outside docroot per `encryption.master_key_path` / `storage.invoices_path` |
| 10 | **CSP enforce** | Enable only after `docs/CSP_ENFORCEMENT_READINESS.md` sign-off |
| 11 | **Secret rotation** | If Git ever held `config.local.php` or `master.key`, follow `PRE_LAUNCH_SECRET_ROTATION_RUNBOOK.md` |