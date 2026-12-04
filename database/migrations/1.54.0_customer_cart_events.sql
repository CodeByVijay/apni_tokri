-- Customer cart activity history + exactly-once paid-order cart cleanup markers.
SET NAMES utf8mb4;

SET @col_removed := (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'orders'
      AND COLUMN_NAME = 'cart_lines_removed_at'
);
SET @sql := IF(
    @col_removed = 0,
    'ALTER TABLE `orders`
       ADD COLUMN `cart_lines_removed_at` TIMESTAMP NULL DEFAULT NULL AFTER `placed_at`,
       ADD COLUMN `cart_lines_cleanup_exempt` TINYINT(1) NOT NULL DEFAULT 0 AFTER `cart_lines_removed_at`,
       ADD COLUMN `cart_lines_cleanup_pending` TINYINT(1) NOT NULL DEFAULT 0 AFTER `cart_lines_cleanup_exempt`',
    'SELECT 1'
);
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @col_pending := (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'orders'
      AND COLUMN_NAME = 'cart_lines_cleanup_pending'
);
SET @sql_pending := IF(
    @col_pending = 0,
    'ALTER TABLE `orders` ADD COLUMN `cart_lines_cleanup_pending` TINYINT(1) NOT NULL DEFAULT 0 AFTER `cart_lines_cleanup_exempt`',
    'SELECT 1'
);
PREPARE stmt FROM @sql_pending;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @idx_cleanup := (
    SELECT COUNT(*) FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'orders'
      AND INDEX_NAME = 'idx_orders_cart_lines_cleanup'
);
SET @sql_idx := IF(
    @idx_cleanup = 0 AND @col_removed = 0,
    'ALTER TABLE `orders` ADD KEY `idx_orders_cart_lines_cleanup` (`payment_status`, `cart_lines_removed_at`, `cart_lines_cleanup_exempt`)',
    IF(
        @idx_cleanup = 0 AND @col_removed > 0,
        'ALTER TABLE `orders` ADD KEY `idx_orders_cart_lines_cleanup` (`payment_status`, `cart_lines_removed_at`, `cart_lines_cleanup_exempt`)',
        'SELECT 1'
    )
);
PREPARE stmt FROM @sql_idx;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

-- Legacy paid orders: never replay cart subtraction on duplicate payment callbacks.
SET @sql_exempt := IF(
    @col_removed = 0,
    'UPDATE `orders` SET `cart_lines_cleanup_exempt` = 1 WHERE `payment_status` = ''paid''',
    'SELECT 1'
);
PREPARE stmt FROM @sql_exempt;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

CREATE TABLE IF NOT EXISTS `customer_cart_events` (
      `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
      `customer_id` BIGINT UNSIGNED NULL,
      `cart_id` BIGINT UNSIGNED NOT NULL,
      `product_id` BIGINT UNSIGNED NULL,
      `variant_id` BIGINT UNSIGNED NULL,
      `product_name` VARCHAR(255) NULL,
      `variant_name` VARCHAR(128) NULL,
      `qty_before` INT UNSIGNED NULL,
      `qty_after` INT UNSIGNED NULL,
      `regular_price` DECIMAL(12,2) NULL,
      `selling_price` DECIMAL(12,2) NULL,
      `coupon_code` VARCHAR(64) NULL,
      `order_id` BIGINT UNSIGNED NULL,
      `event_type` VARCHAR(32) NOT NULL,
      `dedupe_key` VARCHAR(64) NULL,
      `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
      PRIMARY KEY (`id`),
      UNIQUE KEY `uq_customer_cart_events_dedupe` (`dedupe_key`),
      KEY `idx_cce_customer_activity` (`customer_id`, `created_at`, `id`),
      KEY `idx_cce_cart_activity` (`cart_id`, `created_at`, `id`),
      KEY `idx_cce_created_at` (`created_at`),
      KEY `idx_cce_customer_type_activity` (`customer_id`, `event_type`, `created_at`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO `settings` (`setting_key`, `setting_value`, `is_encrypted`)
SELECT 'commerce.cart_activity_retention_days', '180', 0
FROM DUAL
WHERE NOT EXISTS (
    SELECT 1 FROM `settings` WHERE `setting_key` = 'commerce.cart_activity_retention_days'
);

INSERT INTO `settings` (`setting_key`, `setting_value`, `is_encrypted`)
SELECT 'commerce.cart_cleanup_epoch', DATE_FORMAT(NOW(), '%Y-%m-%d %H:%i:%s'), 0
FROM DUAL
WHERE NOT EXISTS (
    SELECT 1 FROM `settings` WHERE `setting_key` = 'commerce.cart_cleanup_epoch'
);

-- Pause storefront cart cleanup until deploy completes (see scripts/reconcile-deferred-cart-cleanup.php).
INSERT INTO `settings` (`setting_key`, `setting_value`, `is_encrypted`)
SELECT 'commerce.cart_cleanup_active', '0', 0
FROM DUAL
WHERE NOT EXISTS (
    SELECT 1 FROM `settings` WHERE `setting_key` = 'commerce.cart_cleanup_active'
);

UPDATE `settings` SET `setting_value` = '1.54.0-customer-cart-events' WHERE `setting_key` = 'schema_version';