-- Exactly-once cart cleanup: bind reserved quantities to cart_items rows at payment capture.
SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS `order_cart_cleanup_reservations` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `order_id` BIGINT UNSIGNED NOT NULL,
    `cart_item_id` BIGINT UNSIGNED NOT NULL,
    `variant_id` BIGINT UNSIGNED NOT NULL,
    `quantity_reserved` INT UNSIGNED NOT NULL,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_occr_order_cart_item` (`order_id`, `cart_item_id`),
    KEY `idx_occr_order` (`order_id`),
    CONSTRAINT `fk_occr_order` FOREIGN KEY (`order_id`) REFERENCES `orders` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

UPDATE `settings` SET `setting_value` = '1.54.1-order-cart-cleanup-reservations' WHERE `setting_key` = 'schema_version';