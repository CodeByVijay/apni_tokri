# Production deploy — `bulk_add` fix only (commit `849bd1e`)

**Target path on host:** `admin/pricing/raw-materials.php` (under live document root for `veggietokri.com`)

**Artifact in repo:** `storage/live-config/deploy/raw-materials-849bd1e.php`

**SHA-256:** `39dbdd64722cc876d77b8262319d076b2163069c7218cccdefb59a279ca8dde8`

## Steps (owner)

1. Back up the current live `admin/pricing/raw-materials.php` on hosting.
2. Upload `raw-materials-849bd1e.php` and rename/replace to `admin/pricing/raw-materials.php`.
3. In admin → Raw materials, use **Add many ingredients** with one duplicate row (e.g. **Tomato**, kg, any rate).
4. **Pass:** flash about skipped duplicate / no new row; **Fail:** `Unknown action.`

Do **not** deploy unrelated files from this workspace unless explicitly planned.