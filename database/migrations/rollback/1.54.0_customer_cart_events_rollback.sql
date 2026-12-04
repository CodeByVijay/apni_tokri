-- Rollback 1.54.0 — drops cart activity history and paid-order cleanup markers.
-- WARNING: This permanently deletes all recorded customer_cart_events rows.
-- WARNING: After rollback, old payment callbacks may subtract cart quantities again
--          because cart_lines_removed_at and cart_lines_cleanup_exempt are removed.
-- Take a database backup before running this on production.
SET NAMES utf8mb4;

DROP TABLE IF EXISTS `customer_cart_events`;

SET @idx_cleanup := (
    SELECT COUNT(*) FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'orders'
      AND INDEX_NAME = 'idx_orders_cart_lines_cleanup'
);
SET @sql := IF(
    @idx_cleanup > 0,
    'ALTER TABLE `orders` DROP INDEX `idx_orders_cart_lines_cleanup`',
    'SELECT 1'
);
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @col_exempt := (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'orders'
      AND COLUMN_NAME = 'cart_lines_cleanup_exempt'
);
SET @sql := IF(
    @col_exempt > 0,
    'ALTER TABLE `orders`
       DROP COLUMN `cart_lines_cleanup_pending`,
       DROP COLUMN `cart_lines_cleanup_exempt`,
       DROP COLUMN `cart_lines_removed_at`',
    'SELECT 1'
);
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

DELETE FROM `settings` WHERE `setting_key` IN (
    'commerce.cart_activity_retention_days',
    'commerce.cart_cleanup_epoch',
    'commerce.cart_cleanup_active'
);

UPDATE `settings` SET `setting_value` = '1.53.0-customer-last-selected-address' WHERE `setting_key` = 'schema_version';