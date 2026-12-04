-- Account-level last explicitly selected delivery address (separate from is_default).
SET NAMES utf8mb4;

SET @col := (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'customers'
      AND COLUMN_NAME = 'last_selected_address_id'
);

SET @sql := IF(
    @col = 0,
    'ALTER TABLE `customers`
       ADD COLUMN `last_selected_address_id` BIGINT UNSIGNED NULL DEFAULT NULL AFTER `is_active`,
       ADD KEY `idx_customers_last_selected_address` (`last_selected_address_id`),
       ADD CONSTRAINT `fk_customers_last_selected_address`
         FOREIGN KEY (`last_selected_address_id`) REFERENCES `customer_addresses` (`id`)
         ON DELETE SET NULL ON UPDATE CASCADE',
    'SELECT 1'
);
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

UPDATE `settings` SET `setting_value` = '1.53.0-customer-last-selected-address' WHERE `setting_key` = 'schema_version';