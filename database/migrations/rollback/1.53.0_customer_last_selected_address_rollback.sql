SET NAMES utf8mb4;

SET @fk := (
    SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'customers'
      AND CONSTRAINT_NAME = 'fk_customers_last_selected_address'
);
SET @sql := IF(
    @fk > 0,
    'ALTER TABLE `customers` DROP FOREIGN KEY `fk_customers_last_selected_address`',
    'SELECT 1'
);
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @col := (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'customers'
      AND COLUMN_NAME = 'last_selected_address_id'
);
SET @sql := IF(
    @col > 0,
    'ALTER TABLE `customers` DROP COLUMN `last_selected_address_id`',
    'SELECT 1'
);
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

UPDATE `settings` SET `setting_value` = '1.52.0-order-offer-snapshot' WHERE `setting_key` = 'schema_version';