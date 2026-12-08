-- Admin push: per-device client delivery stages (FCM accept ≠ device display).
-- Prerequisites: push_notification_logs (1.39.0+), admin columns (1.62.0).

SET @col := (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'push_notification_logs' AND COLUMN_NAME = 'delivery_stage'
);
SET @sql := IF(@col = 0,
    'ALTER TABLE `push_notification_logs`
       ADD COLUMN `delivery_stage` VARCHAR(32) NULL AFTER `status`,
       ADD COLUMN `client_received_at` TIMESTAMP NULL DEFAULT NULL AFTER `delivery_stage`,
       ADD COLUMN `client_displayed_at` TIMESTAMP NULL DEFAULT NULL AFTER `client_received_at`,
       ADD COLUMN `ack_token` VARCHAR(64) NULL AFTER `client_displayed_at`,
       ADD KEY `idx_push_log_queue_device` (`notification_queue_id`, `device_registration_id`)',
    'SELECT 1');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

UPDATE `settings` SET `setting_value` = '1.63.0-admin-push-delivery' WHERE `setting_key` = 'schema_version';