-- Migration 1.50.0: Smart Pricing Engine Phase 5 - daily purchase rates,
-- CSV import log, rate-update source metadata and price restoration support.
--
-- Changes:
--   raw_material_rates   — add `source` (manual | csv) and `import_id` so the
--                          purchase rate history can be filtered by origin and
--                          linked back to the import that caused it.
--   price_history        — add `restored_from_history_id` self-reference for
--                          restored prices (approval_type 'restored' fits the
--                          existing VARCHAR(16) — no type change needed).
--   pricing_imports      — minimal CSV import log. Individual rate changes are
--                          NOT duplicated here; they live in raw_material_rates
--                          and reference this table through import_id.
--
-- Safe to re-run: CREATE TABLE IF NOT EXISTS and INFORMATION_SCHEMA-guarded
-- ALTER statements are idempotent.

CREATE TABLE IF NOT EXISTS `pricing_imports` (
    `id`              BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `filename`        VARCHAR(191)   NOT NULL DEFAULT '',
    `admin_user_id`   INT            NULL DEFAULT NULL,
    `total_rows`      INT            NOT NULL DEFAULT 0,
    `changed_rows`    INT            NOT NULL DEFAULT 0,
    `unchanged_rows`  INT            NOT NULL DEFAULT 0,
    `blank_rows`      INT            NOT NULL DEFAULT 0,
    `invalid_rows`    INT            NOT NULL DEFAULT 0,
    `status`          VARCHAR(16)    NOT NULL DEFAULT 'completed' COMMENT 'completed | failed',
    `error_summary`   TEXT           NULL DEFAULT NULL,
    `created_at`      TIMESTAMP      NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_pi_created` (`created_at`),
    KEY `idx_pi_admin` (`admin_user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- raw_material_rates.source
SET @col := (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'raw_material_rates' AND COLUMN_NAME = 'source');
SET @ddl := IF(@col = 0,
  'ALTER TABLE `raw_material_rates` ADD COLUMN `source` VARCHAR(16) NOT NULL DEFAULT ''manual'' AFTER `note`',
  'SELECT 1');
PREPARE stmt FROM @ddl;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

-- raw_material_rates.import_id
SET @col := (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'raw_material_rates' AND COLUMN_NAME = 'import_id');
SET @ddl := IF(@col = 0,
  'ALTER TABLE `raw_material_rates` ADD COLUMN `import_id` BIGINT UNSIGNED NULL DEFAULT NULL AFTER `source`, ADD KEY `idx_rr_import` (`import_id`)',
  'SELECT 1');
PREPARE stmt FROM @ddl;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

-- price_history.restored_from_history_id
SET @col := (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'price_history' AND COLUMN_NAME = 'restored_from_history_id');
SET @ddl := IF(@col = 0,
  'ALTER TABLE `price_history` ADD COLUMN `restored_from_history_id` BIGINT UNSIGNED NULL DEFAULT NULL AFTER `custom_reason`, ADD KEY `idx_ph_restored_from` (`restored_from_history_id`)',
  'SELECT 1');
PREPARE stmt FROM @ddl;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

UPDATE `settings` SET `setting_value` = '1.50.0-pricing-bulk-history' WHERE `setting_key` = 'schema_version';
