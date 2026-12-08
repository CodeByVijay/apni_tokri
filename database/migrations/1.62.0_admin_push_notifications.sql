-- Admin push notifications: device ownership, queue channel, templates, settings.
-- Prerequisites: 1.39.x firebase push tables, 1.13 notification_queue.

SET @col_admin := (
  SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'device_push_registrations' AND COLUMN_NAME = 'admin_user_id'
);
SET @ddl_admin := IF(
  @col_admin = 0,
  'ALTER TABLE `device_push_registrations`
     ADD COLUMN `admin_user_id` INT UNSIGNED NULL AFTER `customer_id`,
     ADD KEY `idx_device_push_admin` (`admin_user_id`, `status`)',
  'SELECT 1'
);
PREPARE stmt FROM @ddl_admin;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @fk_admin := (
  SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'device_push_registrations'
    AND CONSTRAINT_NAME = 'fk_device_push_admin_user'
);
SET @ddl_fk := IF(
  @fk_admin = 0,
  'ALTER TABLE `device_push_registrations`
     ADD CONSTRAINT `fk_device_push_admin_user` FOREIGN KEY (`admin_user_id`)
       REFERENCES `admin_users` (`id`) ON DELETE SET NULL ON UPDATE CASCADE',
  'SELECT 1'
);
PREPARE stmt FROM @ddl_fk;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @ch_push := (
  SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'notification_queue'
    AND COLUMN_NAME = 'channel' AND COLUMN_TYPE LIKE '%push_admin%'
);
SET @ddl_ch := IF(
  @ch_push = 0,
  'ALTER TABLE `notification_queue` MODIFY COLUMN `channel` ENUM(''email'',''sms'',''in_app'',''push_admin'') NOT NULL',
  'SELECT 1'
);
PREPARE stmt FROM @ddl_ch;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @col_log_admin := (
  SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'push_notification_logs' AND COLUMN_NAME = 'admin_user_id'
);
SET @ddl_log_a := IF(
  @col_log_admin = 0,
  'ALTER TABLE `push_notification_logs` ADD COLUMN `admin_user_id` INT UNSIGNED NULL AFTER `customer_id`',
  'SELECT 1'
);
PREPARE stmt FROM @ddl_log_a;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @col_log_dev := (
  SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'push_notification_logs' AND COLUMN_NAME = 'device_registration_id'
);
SET @ddl_log_d := IF(
  @col_log_dev = 0,
  'ALTER TABLE `push_notification_logs` ADD COLUMN `device_registration_id` INT UNSIGNED NULL AFTER `admin_user_id`',
  'SELECT 1'
);
PREPARE stmt FROM @ddl_log_d;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @col_log_q := (
  SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'push_notification_logs' AND COLUMN_NAME = 'notification_queue_id'
);
SET @ddl_log_q := IF(
  @col_log_q = 0,
  'ALTER TABLE `push_notification_logs` ADD COLUMN `notification_queue_id` BIGINT UNSIGNED NULL AFTER `device_registration_id`',
  'SELECT 1'
);
PREPARE stmt FROM @ddl_log_q;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @col_log_att := (
  SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'push_notification_logs' AND COLUMN_NAME = 'attempt_number'
);
SET @ddl_log_att := IF(
  @col_log_att = 0,
  'ALTER TABLE `push_notification_logs` ADD COLUMN `attempt_number` TINYINT UNSIGNED NOT NULL DEFAULT 1 AFTER `failure_category`',
  'SELECT 1'
);
PREPARE stmt FROM @ddl_log_att;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

CREATE TABLE IF NOT EXISTS `push_admin_reminder_state` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `reminder_kind` VARCHAR(32) NOT NULL,
  `subject_id` BIGINT UNSIGNED NOT NULL,
  `reminders_sent` TINYINT UNSIGNED NOT NULL DEFAULT 0,
  `last_reminder_at` TIMESTAMP NULL DEFAULT NULL,
  `next_reminder_at` TIMESTAMP NULL DEFAULT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TIMESTAMP NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_push_admin_reminder` (`reminder_kind`, `subject_id`),
  KEY `idx_push_admin_reminder_next` (`next_reminder_at`, `reminder_kind`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO `admin_permissions` (`slug`, `name`, `module`) VALUES
  ('push.admin.receive', 'Receive admin push notifications on registered devices', 'firebase')
ON DUPLICATE KEY UPDATE `name` = VALUES(`name`), `module` = VALUES(`module`);

INSERT IGNORE INTO `admin_role_permissions` (`role_id`, `permission_id`)
SELECT 1, `id` FROM `admin_permissions` WHERE `slug` = 'push.admin.receive';

INSERT IGNORE INTO `admin_role_permissions` (`role_id`, `permission_id`)
SELECT 2, `id` FROM `admin_permissions` WHERE `slug` = 'push.admin.receive';

INSERT INTO `push_notification_templates`
  (`template_key`, `event_type`, `title_template`, `body_template`, `click_url_template`, `is_active`)
VALUES
  ('admin.order.new.push', 'admin.order.confirmed', 'New order received', 'Order {order_number}\nAmount: ₹{order_total}\nItems: {item_count}\nPayment: {payment_label}\n\nTap to view order.', '/admin/orders/view.php?id={order_id}', 1),
  ('admin.order.cancelled.push', 'admin.order.cancelled', 'Order cancelled', 'Order {order_number} was cancelled.\nAmount: ₹{order_total}\nItems: {item_count}', '/admin/orders/view.php?id={order_id}', 1),
  ('admin.support.ticket_new.push', 'admin.support.ticket_created', 'New support ticket', 'Ticket {ticket_number}\n{category_label}', '/admin/support/index.php?id={ticket_id}', 1),
  ('admin.support.reply.push', 'admin.support.customer_reply', 'Customer replied', 'Reply on ticket {ticket_number}', '/admin/support/index.php?id={ticket_id}', 1),
  ('admin.refund.required.push', 'admin.refund.approval_required', 'Refund approval needed', 'Refund {request_number} for order {order_number}\nAmount: ₹{refund_amount}', '/admin/refunds/index.php?id={refund_request_id}', 1),
  ('admin.delivery.upcoming.push', 'admin.delivery.upcoming', 'Upcoming delivery', 'Delivery scheduled {delivery_date}\nSubscription delivery #{delivery_day_id}', '/admin/subscriptions/deliveries.php', 1),
  ('admin.order.pending_reminder.push', 'admin.order.pending_processing', 'Order needs processing', 'Order {order_number} has been confirmed and may need processing.\nItems: {item_count}', '/admin/orders/view.php?id={order_id}', 1),
  ('admin.test.push', 'admin.test', 'Test notification', '{body}', '/admin/push/send.php', 1)
ON DUPLICATE KEY UPDATE
  `title_template` = VALUES(`title_template`),
  `body_template` = VALUES(`body_template`),
  `click_url_template` = VALUES(`click_url_template`),
  `is_active` = VALUES(`is_active`);

INSERT INTO `settings` (`setting_key`, `setting_value`, `is_encrypted`) VALUES
  ('push.customer.enabled', '0', 0),
  ('push.admin.enabled', '0', 0),
  ('push.admin.dry_run', '1', 0),
  ('push.admin.recipients_json', '{"mode":"permission","permission_slugs":["push.admin.receive","orders.manage"]}', 0),
  ('push.admin.events_json', '{"admin.order.confirmed":1,"admin.order.cancelled":1,"admin.support.ticket_created":1,"admin.support.customer_reply":1,"admin.refund.approval_required":1,"admin.delivery.upcoming":1,"admin.order.pending_processing":1}', 0),
  ('push.admin.pending_reminder_interval_minutes', '60', 0),
  ('push.admin.pending_reminder_max_count', '3', 0),
  ('push.admin.queue_max_attempts', '5', 0),
  ('push.admin.cron_last_run_at', '', 0),
  ('push.admin.cron_last_stats_json', '', 0)
ON DUPLICATE KEY UPDATE `setting_value` = VALUES(`setting_value`);

UPDATE `settings` SET `setting_value` = '1.62.0-admin-push' WHERE `setting_key` = 'schema_version';