# Owner credential rotation checklist (historical Git exposure)

**Prepared:** 6 December 2026 — read-only history review. **Do not execute on production without explicit approval.**  
**No Git history rewrite** in this checklist (optional BFG/filter-repo is a separate owner decision).

Never paste secret values into tickets, chat, or commits.

---

## How findings were classified

| Class | Meaning | Action |
|-------|---------|--------|
| **A — Likely live credential** | Blob or commit message pattern indicates a real secret may have been committed | Rotate if that commit ever reached production or shared remotes |
| **B — Validation / documentation only** | String appears only as format help, test regex, or scanner self-test | No rotation; keep out of new commits |
| **C — Dev-only / disposable** | Test scripts, disposable DB, local `config.local.php` never used on production | Rotate only if production reused the same values |
| **D — Unknown** | Pattern hit without confirming production usage | Compare server config vs Git history dates; rotate if same era |

Run locally: `bash scripts/security/scan-git-secrets.sh` (prints commit IDs and paths only).

---

## A — Rotate if production ever used these eras

| Asset | Git signal | Commits to review (examples) | Rotation steps |
|-------|------------|------------------------------|----------------|
| **MySQL application user password** | `includes/config.local.php` in history | `7be7c7e` … `bec1496` (removed `3654385`) | New password in MySQL → update server-only `config.local.php` → verify storefront, admin, CLI cron |
| **Razorpay live keys** | `rzp_live_` in history | `cb885fc`, `9d23382`, `afea13a`, `4849297`, `4ff8288` | Razorpay dashboard → new Key ID/Secret → Admin → Gateways; verify webhook secret |
| **Stripe live keys** | `sk_live_` in history | `cb885fc` | Stripe dashboard if Stripe was ever enabled |
| **TLS / API private keys** | `BEGIN PRIVATE KEY` in history | `cb885fc` | Identify provider (payment, SMTP, Firebase); issue new key; revoke old |
| **Automation / bootstrap passwords** | `VT_ADMIN_PASS` in history | `831068e`, `cb885fc`; also `storage/indore-audit-raw/launch_production_configure.php` (dev tree) | If used on production configure runs, rotate affected admin accounts |
| **Encryption master key** | `storage/secrets/master.key` was tracked (now untracked on HEAD) | Compare SHA-256 of server key vs repo copy | **Do not rotate blindly** — follow `docs/PRE_LAUNCH_SECRET_ROTATION_RUNBOOK.md` §4.2 (re-encrypt plan required) |

### B — No rotation (HEAD / code references only)

| Item | Location | Notes |
|------|----------|--------|
| `rzp_live_` format strings | `includes/payment/config.php`, `includes/payment/service.php` | Validation messages only |
| Scanner patterns | `scripts/security/scan-git-secrets.sh` | Intentional match strings |
| `SEED_ADMIN_PASSWORD_HASH` | Install seed | Public install contract; change default admin password after install |

### C — Dev workspace only (verify not copied to production)

| Item | Notes |
|------|--------|
| Local `includes/config.local.php` | Gitignored; `env=development` on dev workstation |
| `storage/secrets/master.key` in repo working tree | Production should use `encryption.master_key_path` outside docroot |
| OTP `112233` / `123456` in `scripts/test-*.php` | CLI-only; excluded from deploy |

### D — Production settings table (not in Git)

Verify in **Admin** or read-only SQL on server (no values in reports):

| Setting key | Launch expectation |
|-------------|-------------------|
| `cron.secret` | ≥ 32 chars; HTTP crons use `X-Cron-Secret` header only |
| `razorpay.*` / `cashfree.*` encrypted settings | Live keys only when gateways enabled |
| `smtp.*` / `sms.*` | Live provider credentials |
| `play_review_*` | Disabled unless Play review in progress |

---

## Rotation order (recommended)

1. **Backup:** mysqldump + invoice/key file copies (off-docroot).
2. **Database password** (independent of encryption key).
3. **Payment + webhook secrets** (gateway dashboards + Admin settings).
4. **SMS / SMTP / Firebase** credentials.
5. **Cron secret** (update cPanel jobs to header; prefer CLI cron).
6. **Master encryption key** — last, only with re-encrypt maintenance plan.

---

## Verification after rotation

- [ ] `bash scripts/security/scan-git-secrets.sh` — no live patterns on current `HEAD` tracked files
- [ ] Storefront checkout (small test order) — **owner-approved environment only**
- [ ] Webhook test from gateway dashboard (staging or production per policy)
- [ ] CLI: `php cron/expire_unpaid_orders.php` (or your installed path)
- [ ] Customer invoice download + admin encrypted settings pages load
- [ ] Document rotation date and ticket ID (no secret values)

---

## Explicit non-actions (this remediation pass)

- No automatic rotation
- No `git filter-repo` / force-push
- No production DB or file changes from the agent