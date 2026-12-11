# Admin push notification — isolated production deploy

Apply **only** these changes (no AI Customer Support files).

## Files (11)

1. `admin/push/logs.php`
2. `admin/push/settings.php`
3. `ajax/push-config.php`
4. `assets/js/admin-push-notifications.mjs` (single module — no separate utils file)
5. `includes/helpers.php` (`asset_url` cache-bust for `.mjs` — optional but recommended)
6. `assets/js/push-notifications.mjs` (customer UI; keep `push.customer.enabled = 0`)
7. `firebase-messaging-sw.js`
8. `includes/partials/admin/data-table.php`
9. `includes/push/push_admin_queue_processor.php`
10. `includes/push/push_notification_service.php`
11. `includes/push/admin_list.php`

## Patch

From repo root (after copying patch to server or from git checkout):

```bash
git apply --stat deploy/admin-push-notification-only.patch
# or: patch -p1 < deploy/admin-push-notification-only.patch
```

Verify with `git diff` that **only** the eleven paths above changed (plus migration `database/migrations/1.62.0_admin_push_notifications.sql` if not already applied).

## Post-deploy

- No database migration required (`provider_message_id` exists since migration 1.39.0).
- Admins should reload the admin panel once so the updated service worker installs.
- Keep `push.customer.enabled = 0` until customer phase is approved.