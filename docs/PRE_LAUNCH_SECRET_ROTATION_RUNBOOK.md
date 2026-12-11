# Pre-launch secret & encryption key rotation runbook

**Status:** Procedure only — **do not execute on production** without explicit owner approval.  
**No Git history rewrite** in this runbook (owner may choose BFG/filter-repo separately).

---

## 1. Investigation summary (Dec 2026)

| Asset | Git state | Production impact |
|-------|-----------|-------------------|
| `storage/secrets/master.key` | Was **tracked** in Git (32-byte file) | **Unknown** — compare file hash on server with repo; if production `encryption.master_key_path` points outside docroot, repo copy may be dev-only |
| `includes/config.local.php` | Present in **history** (`7be7c7e` … `bec1496`), removed in `3654385`; absent from current tree tips | **Assume compromised** if those commits ever held production DB passwords |

### Encryption key consumers

All use `SecretStore` → `InvoiceProductionSecurity::effectiveMasterKeyPath()`:

1. Invoice PDF encryption (`includes/invoice/storage.php`)
2. App settings secrets (`includes/settings/store.php` — gateway/API fields)
3. Firebase push credential storage (`includes/push/firebase_credential_manager.php`)

Rotating the master key **without re-encrypting** existing ciphertext makes old invoices/settings unreadable.

---

## 2. Secret scan (local)

```bash
bash scripts/security/scan-git-secrets.sh
```

Review reported commit IDs; never paste secret values into tickets or chat.

---

## 3. Stop tracking `master.key` (safe locally)

```bash
# Preserves the file on disk; stages removal for the next commit (owner commits when ready).
git rm --cached -- storage/secrets/master.key
```

Ensure `.gitignore` contains `/storage/secrets/*` and `!/storage/secrets/.gitkeep`.

---

## 4. Credential rotation (owner-approved)

### 4.1 Database password

1. **Backup:** mysqldump + verify restore on clone.
2. Create new DB user password in MySQL; update production `config.local.php` only on server (not in Git).
3. Restart PHP/Apache if connection pooling caches credentials.
4. **Verify:** storefront login, admin login, cron CLI jobs.
5. **Rollback:** restore previous password in MySQL + config backup.

### 4.2 Sodium master key

1. **Backup:** copy current key file (0600) and `storage/invoices` or configured `storage.invoices_path` tree.
2. Export/decrypt critical invoices to PDF archive if legally required before rotation.
3. Generate new 32-byte key: `php -r "file_put_contents('NEW_PATH', random_bytes(32)); chmod('NEW_PATH', 0600);"`
4. Re-encrypt data (requires maintenance script — **not automated in this release**; plan downtime).
5. Update `encryption.master_key_path` in `config.local.php`.
6. **Verify:** download customer invoice, gateway settings page loads, push test.
7. **Rollback:** restore old key file + config backup (only if no new ciphertext written).

### 4.3 Payment / SMS / webhook secrets

Rotate in Razorpay/Cashfree/SMS dashboards; update admin **Settings**; replay webhook test on staging.

---

## 5. Historical `config.local.php` in Git

- Treat any DB password that ever lived in Git as **stale/compromised**.
- Rotate DB password even if file was deleted from tree.
- Optional: `git filter-repo` / BFG to purge blobs (**owner decision**, coordinate with team).

---

## 6. Verification checklist

- [ ] `scan-git-secrets.sh` clean for live key patterns on `HEAD`
- [ ] `master.key` not in `git ls-files`
- [ ] Production key path outside docroot documented in hosting runbook
- [ ] No `config.local.php` on current branch