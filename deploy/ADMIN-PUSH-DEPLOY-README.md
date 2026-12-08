# Admin push notification — isolated production deploy

Apply **only** these changes (no AI Customer Support files).

## Files (9)

1. `admin/push/logs.php`
2. `ajax/push-config.php`
3. `assets/js/admin-push-notifications.mjs`
4. `assets/js/push-notifications.mjs`
5. `firebase-messaging-sw.js`
6. `includes/partials/admin/data-table.php`
7. `includes/push/push_admin_queue_processor.php`
8. `includes/push/push_notification_service.php`
9. `includes/push/admin_list.php`

## Patch

From repo root (after copying patch to server or from git checkout):

```bash
git apply --stat deploy/admin-push-notification-only.patch
# or: patch -p1 < deploy/admin-push-notification-only.patch
```

Verify with `git diff` that **only** the nine paths above changed.

## Post-deploy

- No database migration required (`provider_message_id` exists since migration 1.39.0).
- Admins should reload the admin panel once so the updated service worker installs.
- Keep `push.customer.enabled = 0` until customer phase is approved.