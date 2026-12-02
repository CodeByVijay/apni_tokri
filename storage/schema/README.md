# Schema artifacts (not web assets)

For production deployments, store **full database dumps used for backup or migration** outside the public document root when your hosting layout allows (for example `/var/lib/veggie-tokri/schema/`).

Set `install.production_sql_path` in `config.local.php` to that absolute path so the install wizard and tooling use it.

The canonical **version-controlled** consolidated installer remains at `database/production/apni_tokri_production.sql` for fresh installs and CI; Apache/nginx must deny direct HTTP access to `database/`.