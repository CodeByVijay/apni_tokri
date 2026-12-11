-- Partner Hub: Configurable Automatic Partner Performance Reports
-- Do NOT execute without owner approval.

SET NAMES utf8mb4;
SET @db = DATABASE();

-- 1. Optional individual partner reporting preference on partner_creators
SET @c1 = (
  SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'partner_creators' AND COLUMN_NAME = 'auto_report_enabled'
);
SET @s1 = IF(
  @c1 = 0,
  'ALTER TABLE `partner_creators` ADD COLUMN `auto_report_enabled` TINYINT(1) NOT NULL DEFAULT 1',
  'SELECT 1'
);
PREPARE st1 FROM @s1; EXECUTE st1; DEALLOCATE PREPARE st1;

-- 2. Report delivery history & schedule idempotency table
CREATE TABLE IF NOT EXISTS `partner_report_deliveries` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `creator_id` BIGINT UNSIGNED NOT NULL,
  `trigger_type` ENUM('scheduled', 'manual') NOT NULL DEFAULT 'scheduled',
  `frequency` VARCHAR(24) NOT NULL DEFAULT 'weekly',
  `period_start_ist` DATE NOT NULL,
  `period_end_ist` DATE NOT NULL,
  `scheduled_for_utc` DATETIME NOT NULL,
  `attachment_format` VARCHAR(10) NOT NULL DEFAULT 'csv',
  `include_commission` TINYINT(1) NOT NULL DEFAULT 1,
  `include_attribution` TINYINT(1) NOT NULL DEFAULT 1,
  `orders_count` INT UNSIGNED NOT NULL DEFAULT 0,
  `net_sales_paise` BIGINT NOT NULL DEFAULT 0,
  `queue_id` BIGINT UNSIGNED NULL,
  `idempotency_key` VARCHAR(120) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `requested_by_admin_id` BIGINT UNSIGNED NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_partner_report_idem` (`idempotency_key`),
  KEY `idx_partner_report_creator` (`creator_id`, `period_start_ist`, `period_end_ist`),
  KEY `idx_partner_report_queue` (`queue_id`),
  CONSTRAINT `fk_partner_report_creator`
    FOREIGN KEY (`creator_id`) REFERENCES `partner_creators` (`id`)
    ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 3. Default automatic report settings (disabled by default)
INSERT IGNORE INTO `partner_settings` (`setting_key`, `setting_value`) VALUES
  ('auto_report_enabled', '0'),
  ('auto_report_frequency', 'weekly'),
  ('auto_report_weekly_day', '1'),
  ('auto_report_monthly_day', '1'),
  ('auto_report_custom_days', '14'),
  ('auto_report_interval_start_ist', ''),
  ('auto_report_send_time_ist', '09:00'),
  ('auto_report_format', 'csv'),
  ('auto_report_include_commission', '1'),
  ('auto_report_include_attribution', '1'),
  ('auto_report_skip_empty', '1'),
  ('auto_report_last_period_end_ist', '');

-- 4. Notification template for partner performance report email
INSERT INTO `notification_templates`
  (`template_key`, `event_type`, `channel`, `subject`, `body_html`, `body_text`, `is_active`)
VALUES
  ('partner.performance.report.email', 'partner.performance.report', 'email',
   'Your Partner Performance Report ({{period_label}})',
   '<p>Hello {{partner_name}}, your Partner Performance Report for {{period_label}} is attached.</p>',
   'Hello {{partner_name}}, your Partner Performance Report for {{period_label}} is attached.',
   1)
ON DUPLICATE KEY UPDATE
  `template_key` = `notification_templates`.`template_key`;
