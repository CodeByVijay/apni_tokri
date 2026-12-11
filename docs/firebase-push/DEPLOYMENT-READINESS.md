# Admin push — deployment readiness (migrations)

## Migration version note

Two different features previously shared the filename prefix `1.60.0`:

| File | Purpose |
|------|---------|
| `1.60.0_ai_support_protection.sql` | AI Customer Support (abuse / provider slots) |
| ~~`1.60.0_admin_push_notifications.sql`~~ → **`1.62.0_admin_push_notifications.sql`** | Admin FCM push |

Apply **both** tracks on production; they do not conflict at the SQL level. Only one `settings.schema_version` label remains after all migrations — **`1.62.0-admin-push`** when admin push is applied last.

## Execution order (existing DB at `1.57.0-subscription-phase3` or later)

Run only migrations not already applied. Verify with `SELECT setting_value FROM settings WHERE setting_key = 'schema_version';` and table/column checks.

1. `database/migrations/1.58.0_ai_customer_support.sql` — AI assistant (required before AI enable)
2. `database/migrations/1.59.0_ai_shopping_kitchen.sql` — AI shopping/kitchen views
3. `database/migrations/1.60.0_ai_support_protection.sql` — AI protection tables
4. `database/migrations/1.61.0_ai_support_transcript.sql` — AI transcript storage

Optional: `1.58.0_ai_customer_support_reader.sql` only if using a separate DB reader user (see `docs/ai-support-cpanel-deployment.md`).

5. **`database/migrations/1.62.0_admin_push_notifications.sql`** — admin push (after 1.57 storefront; may run after AI 1.61)

Example (adjust credentials and paths):

```bash
cd /var/www/html/veggie_tokri
for f in \
  database/migrations/1.58.0_ai_customer_support.sql \
  database/migrations/1.59.0_ai_shopping_kitchen.sql \
  database/migrations/1.60.0_ai_support_protection.sql \
  database/migrations/1.61.0_ai_support_transcript.sql \
  database/migrations/1.62.0_admin_push_notifications.sql
do
  mysql -u USER -p DATABASE < "$f"
done
```

Skip AI files if AI is not deployed yet; still run **1.62.0** for admin push.

## Production SQL bundle

`php scripts/build-apni-tokri-production-sql.php` includes 1.58–1.61 (AI) and **1.62.0** (admin push) after 1.57. Rebuild the consolidated dump after pulling these migrations.

## Post-migrate checks

- `device_push_registrations.admin_user_id` exists
- `notification_queue.channel` accepts `push_admin`
- Permission `push.admin.receive` seeded
- `push.customer.enabled` = `0` in settings until customer phase is explicitly enabled