# cPanel — notification queue cron

Veggie Tokri processes the notification queue via a **PHP CLI** script. This worker delivers **email**, **SMS**, **in-app**, **Firebase Push**, and **Telegram** jobs. This document is for typical **shared cPanel** hosting (limited CPU/memory). It has **not** been verified on every host; run the checks below on **your** account before relying on production cron.

## PHP CLI requirement

The worker **`cron/process_notification_queue.php` rejects non-CLI** requests. cPanel must be able to run PHP from the command line.

If CLI is **not** available, you cannot use this worker as designed. Options are: change hosting, enable CLI if the provider allows it, or run the worker manually from SSH when available. **Do not** expose a public HTTP URL to process the queue.

## 1. Check whether PHP CLI exists

**Terminal (SSH)** — if enabled on your account:

```bash
command -v php
php -v
```

**cPanel → Advanced → Terminal** (same commands if Terminal is offered).

If `command -v php` prints nothing, try common locations **only on your server** (paths vary by provider):

```bash
ls -l "$(which php 2>/dev/null)" 2>/dev/null
find "$HOME" -maxdepth 4 -type f -name 'php' 2>/dev/null | head
```

Use the path that responds to `php -v` — do not assume a single global path.

## 2. Verify CLI PHP version

Veggie Tokri targets **PHP 8.2+** (see project README / install notes). Match the version your site uses in cPanel **MultiPHP** when possible:

```bash
php -v
```

If SSH `php` differs from the site’s web PHP, use the **MultiPHP / Select PHP Version** path shown in cPanel documentation for CLI, e.g. binaries under `opt/cpanel/...` on some hosts — **confirm with your host’s docs**.

## 3. Verify required extensions

From the project root:

```bash
cd ~/public_html/Apni_Tokri
php -m | egrep '^(pdo|pdo_mysql|json|openssl|mbstring|curl|sodium)$'
```

Adjust the project path to match your upload location. Enable missing extensions in cPanel **Select PHP Version → Extensions** for the CLI PHP version if needed.

## 4. Test database connectivity through CLI

```bash
cd ~/public_html/Apni_Tokri
php -r "require 'includes/bootstrap.php'; Install::ensureConnection(); echo Install::isSchemaReady() ? 'schema_ok' : 'schema_not_ready'; echo PHP_EOL;"
```

Expect `schema_ok` after migrations are applied. If not, import migrations (see `docs/stage14-notifications-migration.md`).

## 5. Manual worker run

```bash
cd ~/public_html/Apni_Tokri
php cron/process_notification_queue.php
```

Example output (numbers vary):

```text
[2026-11-02T12:00:00+05:30] recovered=0 claimed=2 sent=2 failed=0 retry_scheduled=0 stop=batch_complete batch=10 max_runtime=45
```

Optional environment (same shell line or cPanel “Environment” if supported):

- `NOTIFICATION_QUEUE_BATCH` — default **10**, maximum **20**
- `NOTIFICATION_QUEUE_MAX_RUNTIME` — default **45** seconds (soft limit between jobs)

## 6. Configure cron in cPanel

**cPanel → Advanced → Cron Jobs**

- **Schedule (recommended):** every minute when supported — `* * * * *` (cPanel **Common Settings → Once Per Minute**). If the host only allows five-minute cron, use `*/5 * * * *` (higher queue latency).
- **Command:** use your discovered PHP binary and **full path** to the project:

```bash
cd /home/YOUR_CPANEL_USER/public_html/Apni_Tokri && NOTIFICATION_QUEUE_BATCH=10 NOTIFICATION_QUEUE_MAX_RUNTIME=45 php cron/process_notification_queue.php >> /home/YOUR_CPANEL_USER/logs/notification-queue.log 2>&1
```

Replace:

- `YOUR_CPANEL_USER` with your cPanel username (home directory name).
- `public_html/Apni_Tokri` if the app lives elsewhere (addon domain docroot, subdirectory, etc.).
- `php` with the CLI binary path you verified in step 1.

Create the log directory if needed:

```bash
mkdir -p ~/logs
chmod 700 ~/logs
```

## 7. Log handling and rotation

- Append stdout/stderr to a file under **`~/logs/`** (not web-accessible).
- Rotate periodically (cPanel **Metrics → Errors**, logrotate via host, or manual truncate):

```bash
: > ~/logs/notification-queue.log
```

Avoid unbounded multi‑MB logs on shared accounts.

## 8. Verify a notification was processed

1. Trigger an integrated event (e.g. complete a test payment with SMTP enabled, or create a support ticket).
2. **Admin → Notifications** — filter by status `sent` / `failed` / `pending`.
3. Re-run the worker manually or wait for the next cron tick.
4. Confirm the row moves to **`sent`** (or **`failed`** with a sanitized error code).

Pending rows with a future `next_retry_at` are waiting for backoff; disabled SMTP/SMS stays **`pending`** / retry — not **`sent`**.

## 9. Hosting limits

- Worker **batch default 10**, max **20**; **~45s** max runtime per invocation — suited to shared CPU/time limits.
- Worst-case delay with a 1‑minute cron: **up to ~1 minute** after enqueue (plus retries). With `*/5`, up to ~5 minutes.
- Long SMTP timeouts (admin setting up to 120s) can exceed one cron slice; keep **`smtp.timeout_seconds`** modest on shared hosting (e.g. 15–25) so jobs fit the worker budget.

## 10. Admin push reminders (separate cron line)

Admin **order processing** and **upcoming delivery** reminders are enqueued by `cron/process_admin_push_reminders.php`. That script does **not** send FCM; keep the notification queue worker above. See [firebase-push/ADMIN-PUSH-CRON.md](firebase-push/ADMIN-PUSH-CRON.md).

## 11. What we do not use

- Redis, Supervisor, persistent workers, `pcntl`, or VPS-only services.
- Public HTTP cron endpoints.
- A duplicate worker for `notification_queue`.

## Deploy Telegram and Admin Email

The release uses the existing `process_notification_queue.php` and `process_admin_push_reminders.php` commands and schedules. The reminder entry is required when either reminder event is enabled.

1. **Back up the target database and verify the installed schema.** From the application directory on the target host, replace the database name, user, and backup path, then run the following with the application's database account. MySQL prompts for the password.

   ```bash
   VEGGIE_DB_NAME='your_cpanel_database'
   VEGGIE_DB_USER='your_cpanel_database_user'
   mysqldump -u "$VEGGIE_DB_USER" -p --single-transaction "$VEGGIE_DB_NAME" > /path/outside/public_html/veggie-before-1.64.sql
   mysql -u "$VEGGIE_DB_USER" -p "$VEGGIE_DB_NAME" <<'SQL'
   SELECT setting_value FROM settings WHERE setting_key = 'schema_version';
   SHOW COLUMNS FROM notification_queue LIKE 'channel';
   SHOW INDEX FROM notification_queue WHERE Key_name = 'uk_notification_idempotency';
   SHOW TABLES LIKE 'notification_templates';
   SHOW TABLES LIKE 'push_admin_reminder_state';
   SHOW COLUMNS FROM device_push_registrations LIKE 'admin_user_id';
   SHOW COLUMNS FROM push_notification_logs LIKE 'notification_queue_id';
   SHOW COLUMNS FROM push_notification_logs LIKE 'delivery_stage';
   SHOW COLUMNS FROM push_notification_logs LIKE 'client_displayed_at';
   SQL
   ```

   The queue must already accept `push_admin`, and the reminder table, admin device ownership, and delivery-stage columns must be present. If the preflight fails, first stage the missing upgrades through [1.62.0](../database/migrations/1.62.0_admin_push_notifications.sql) and [1.63.0](../database/migrations/1.63.0_admin_push_delivery_stages.sql) in their documented order on a copy of the database. Review [the migration sequence](../scripts/build-apni-tokri-production-sql.php) and compare the target's actual tables and columns. The `1.62.0` seed updates existing Firebase settings and templates on conflict, so retain existing settings and template edits when resolving a partially applied migration.

2. **Apply the forward migration to the existing site.** Transfer the release files to a staging location on the host first so the SQL file is available before activating the PHP release.

   ```bash
   mysql -u "$VEGGIE_DB_USER" -p "$VEGGIE_DB_NAME" < database/migrations/1.64.0_admin_notification_channels.sql
   mysql -u "$VEGGIE_DB_USER" -p "$VEGGIE_DB_NAME" <<'SQL'
   SHOW COLUMNS FROM notification_queue LIKE 'channel';
   SELECT setting_value FROM settings WHERE setting_key = 'schema_version';
   SELECT COUNT(*) AS admin_email_templates FROM notification_templates
   WHERE channel = 'email' AND event_type IN (
     'admin.order.confirmed', 'admin.order.cancelled', 'admin.support.ticket_created',
     'admin.support.customer_reply', 'admin.refund.approval_required',
     'admin.delivery.upcoming', 'admin.order.pending_processing'
   );
   SQL
   ```

   Expect `telegram_admin` at the end of the channel enum, `1.64.0-admin-notification-channels`, and seven templates. For an **empty database only**, import `database/production/apni_tokri_production.sql` in place of the upgrade steps.

3. **Activate the PHP release.** Open **Firebase → Settings**. Telegram and Admin Email start disabled. Save the Bot Token and Chat ID, then use **Test Telegram notification** with a bot that can post to the chat. Save the approved admin addresses and use **Test Email notification** with each address that needs verification. The email channel uses **Settings → SMTP**. Confirm receipt in the chat and inbox independently of the acceptance message.
4. **Enable the desired channel and events.** Verify a new approved staging or production test event in **Notifications → Delivery logs**. Filter by **Firebase Push**, **Telegram**, or **Admin Email**. Check results after the next existing queue tick, including a reminder if applicable. Confirm the existing cron logs continue advancing. Older due jobs share priority with Firebase and Telegram requests have an eight-second timeout. Staff with notification access can retry failed rows after correcting configuration.
5. **If the PHP release must be reverted**, first disable Telegram and Admin Email and cancel their pending rows in Delivery Logs. Let any processing rows finish before switching releases. The additive queue enum and template rows can remain; this preserves delivery history and custom templates.

A successful queue row represents provider acceptance. Firebase device display is recorded separately when the client acknowledges it. A crash after provider acceptance and before queue completion can still produce a duplicate external message.

## Deploy the payment pending admin event

Storefront checkout inserts an order before opening the gateway session. Admin-assisted orders can also open an online payment session. Payment initiation creates a payment row and marks it pending when the session is published. Verified capture records a paid order and dispatches the existing confirmation event. A failed attempt can leave the order in `pending_payment`, so the new reminder checks the latest payment attempt as well as the order. The unpaid-order expiry job uses the stored payment deadline and reconciles gateway state before cancelling an expired order. [Checkout](../includes/commerce/checkout.php) · [Payment service](../includes/payment/service.php) · [Expiry service](../includes/commerce/unpaid_order_expiry.php)

1. Back up the target database and PHP. Verify the `1.64.0-admin-notification-channels` baseline, the `telegram_admin` queue channel, and `orders.payment_expires_at`. The existing queue and reminder cPanel entries keep their schedules and commands.
2. Apply the forward migration with the same MySQL connection flags and database account as the preceding upgrade. It adds the admin email and Firebase templates and updates the schema version. It uses the existing tables and preserves existing template edits. [Migration](../database/migrations/1.65.0_admin_payment_pending_notification.sql)

   ```bash
   mysql --default-character-set=utf8mb4 -u "$VEGGIE_DB_USER" -p "$VEGGIE_DB_NAME" \
     < database/migrations/1.65.0_admin_payment_pending_notification.sql
   mysql --default-character-set=utf8mb4 -u "$VEGGIE_DB_USER" -p "$VEGGIE_DB_NAME" <<'SQL'
   SELECT setting_value FROM settings WHERE setting_key = 'schema_version';
   SELECT template_key, is_active FROM notification_templates
     WHERE template_key = 'admin.order.payment_pending.email';
   SELECT template_key, is_active FROM push_notification_templates
     WHERE template_key = 'admin.order.payment_pending.push';
   SQL
   ```

3. Deploy the changed admin pages, assets, and shared PHP from the release. Replace `cron/process_admin_push_reminders.php` last for an in-place deployment. The consolidated SQL is for fresh installations. Check that the reminder log includes `payment_pending=` after the next existing cron tick.
4. In **Firebase → Settings**, review the **Payment pending alerts** delay. The default is two minutes after order creation. Enable **Payment pending** under the intended outbound channels. The inbox records eligible alerts independently of these switches, including orders whose online payment is still open when the new cron code first runs. Destinations are selected when the alert is created. The next configured cron ticks determine actual delivery time.
5. Use approved test orders to verify the inbox and enabled channels. Confirm one order before the delay. Leave a second open past the delay, verify one pending alert per destination, then confirm it and verify the separate confirmed alert. For an expired or cancelled order, expect the worker to cancel any remaining pending alert jobs. Verify that unpaid orders have no processing reminders.

For rollback, turn off the new event in the three outbound channels, then restore the previous reminder PHP first to stop creating new payment pending occurrences. Cancel any pending jobs for `admin.order.payment_pending` in Delivery Logs and wait for any processing jobs to finish before restoring the rest of the PHP and assets. Keep the additive migration, templates, and notification history.
