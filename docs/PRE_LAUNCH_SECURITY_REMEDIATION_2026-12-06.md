# Pre-launch security remediation manifest (2026-12-06)

Read-only audit followed by local hardening. **No production deploy, commit, or credential rotation** in this pass.

## Deploy command (owner)

```bash
rsync -av --exclude-from=docs/PRODUCTION_DEPLOYMENT_EXCLUDE.txt ./ user@host:/path/to/docroot/
bash scripts/security/check-production-deploy.sh   # run before rsync
```

**Preserve on server:** existing `includes/config.local.php`, production `encryption.master_key_path`, invoice trees, `uploads/`, and `storage/secrets/` (production keys — do not overwrite from dev repo).

## Code changes summary

| Area | Change |
|------|--------|
| Login bypass | Removed `zzfx-login.php` |
| Cron HTTP 500 | Removed `#!/usr/bin/env php` shebangs before `strict_types` in `cron/*.php` |
| Cron gates | `CronHttpGate` fail-safe + query-secret reject; `CronCliOnly` for CLI-only jobs; SAPI `cli` only (not `cli-server`) |
| Deploy guard | `scripts/security/check-production-deploy.sh` |
| Excludes | Updated `docs/PRODUCTION_DEPLOYMENT_EXCLUDE.txt` |
| Owner docs | `PRE_LAUNCH_CREDENTIAL_ROTATION_CHECKLIST.md`, expanded `PRE_LAUNCH_OWNER_SECURITY_CHECKLIST.md` |

## Production cron (owner after deploy)

1. Re-deploy `cron/` and `includes/cron/` changes.
2. `curl -s -o /dev/null -w "%{http_code}\n" https://veggietokri.com/cron/expire_unpaid_orders` → expect **403** or **503**, not **500** or **200**.
3. Keep cPanel jobs on **CLI**: `/usr/bin/php /home/USER/.../cron/expire_unpaid_orders.php`.
4. If using HTTP cron: `X-Cron-Secret` header only; rotate `cron.secret` if ever logged in a URL.