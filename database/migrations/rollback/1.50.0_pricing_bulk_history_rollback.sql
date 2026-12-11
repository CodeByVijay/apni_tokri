-- Rollback 1.50.0: removes Phase 5 schema additions.
--
-- DESTRUCTIVE: drops the pricing_imports log table and the source/import
-- metadata columns. The rate and price history rows themselves are kept,
-- but their CSV/restoration origin information is lost.

DROP TABLE IF EXISTS `pricing_imports`;

SET @col := (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'raw_material_rates' AND COLUMN_NAME = 'import_id');
SET @ddl := IF(@col > 0,
  'ALTER TABLE `raw_material_rates` DROP KEY `idx_rr_import`, DROP COLUMN `import_id`',
  'SELECT 1');
PREPARE stmt FROM @ddl;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @col := (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'raw_material_rates' AND COLUMN_NAME = 'source');
SET @ddl := IF(@col > 0,
  'ALTER TABLE `raw_material_rates` DROP COLUMN `source`',
  'SELECT 1');
PREPARE stmt FROM @ddl;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @col := (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'price_history' AND COLUMN_NAME = 'restored_from_history_id');
SET @ddl := IF(@col > 0,
  'ALTER TABLE `price_history` DROP KEY `idx_ph_restored_from`, DROP COLUMN `restored_from_history_id`',
  'SELECT 1');
PREPARE stmt FROM @ddl;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

UPDATE `settings` SET `setting_value` = '1.49.0-price-review' WHERE `setting_key` = 'schema_version';
