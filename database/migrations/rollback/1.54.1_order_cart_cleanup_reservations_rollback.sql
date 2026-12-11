-- Rollback 1.54.1 — order cart cleanup reservations table.
SET NAMES utf8mb4;

DROP TABLE IF EXISTS `order_cart_cleanup_reservations`;

UPDATE `settings` SET `setting_value` = '1.54.0-customer-cart-events' WHERE `setting_key` = 'schema_version';