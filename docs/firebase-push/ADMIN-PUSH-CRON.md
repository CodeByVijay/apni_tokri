# Admin push — cron and latency

Admin order and event notifications are **queued** in `notification_queue` (`channel = push_admin`) and sent by the **existing** notification queue worker (`cron/process_notification_queue.php`). Checkout and payment webhooks only enqueue rows — they do not call FCM directly.

**Do not** add a second worker that also processes `notification_queue`. Admin push uses the same cron entry as email/SMS.

## cPanel cron (recommended)

### 1. Notification queue worker (required — email, SMS, in-app, **and** admin push)

Run **every minute** when cPanel allows `* * * * *` (Common Settings → **Once Per Minute**). If the host only offers five-minute schedules, use `*/5 * * * *` and expect higher latency.

```cron
* * * * * cd /home/USERNAME/public_html/veggie_tokri && NOTIFICATION_QUEUE_BATCH=10 NOTIFICATION_QUEUE_MAX_RUNTIME=45 /usr/local/bin/php cron/process_notification_queue.php >> /home/USERNAME/logs/notification-queue.log 2>&1
```

See also [cpanel-notification-cron.md](../cpanel-notification-cron.md) for PHP CLI checks, extension verification, and log rotation.

### 2. Admin push reminders (optional second job)

Enqueues due **pending processing** and **upcoming delivery** reminders for the enabled channels. The queue worker delivers them.

Run on the **same schedule** as the queue worker (every minute when supported):

```cron
* * * * * cd /home/USERNAME/public_html/veggie_tokri && /usr/local/bin/php cron/process_admin_push_reminders.php >> /home/USERNAME/logs/admin-push-reminders.log 2>&1
```

Adjust `USERNAME`, project path, and PHP binary (`which php` / MultiPHP CLI path on your host).

## Expected latency

| Step | Typical delay |
|------|----------------|
| Order paid → row in `notification_queue` | Immediate (same HTTP request as payment callback) |
| Cron picks up `push_admin` job | 0–1 minute with `* * * * *`; 0–5 minutes with `*/5` |
| FCM delivery to device | Usually seconds after worker runs |

**End-to-end:** about **under 2 minutes** with a one-minute cron; about **1–6 minutes** with a five-minute cron.

The queue worker prioritizes Firebase Push and gives other jobs equal priority after they have been due for one minute.

## Health in admin

**Firebase → Settings** shows pending `push_admin` count and last cron stats (`push.admin.cron_last_run_at`).

Failed **`push_admin`** queue jobs: **Notifications → Delivery logs** → channel `push_admin` → **Retry**.

## Dry-run

With **Admin dry-run** enabled, jobs complete successfully in the queue but logs show `dry_run` and no FCM HTTP requests are made. Keep dry-run on until staging FCM is verified.