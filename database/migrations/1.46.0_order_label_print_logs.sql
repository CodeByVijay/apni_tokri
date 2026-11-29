-- Admin order item label print audit log (Bluetooth / PDF).
SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS `order_label_print_logs` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `order_id` BIGINT UNSIGNED NOT NULL,
  `order_item_id` BIGINT UNSIGNED NOT NULL,
  `label_copy_index` SMALLINT UNSIGNED NOT NULL DEFAULT 1,
  `labels_in_job` SMALLINT UNSIGNED NOT NULL DEFAULT 1,
  `product_id` BIGINT UNSIGNED NULL,
  `variant_id` BIGINT UNSIGNED NULL,
  `device_name` VARCHAR(191) NULL,
  `connection_method` VARCHAR(32) NOT NULL DEFAULT 'ble',
  `job_status` VARCHAR(32) NOT NULL DEFAULT 'submitted',
  `error_message` VARCHAR(500) NULL,
  `admin_user_id` INT UNSIGNED NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_olpl_order_item` (`order_id`, `order_item_id`, `created_at`),
  KEY `idx_olpl_admin_created` (`admin_user_id`, `created_at`),
  CONSTRAINT `fk_olpl_order` FOREIGN KEY (`order_id`) REFERENCES `orders` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_olpl_order_item` FOREIGN KEY (`order_item_id`) REFERENCES `order_items` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_olpl_admin` FOREIGN KEY (`admin_user_id`) REFERENCES `admin_users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

UPDATE `settings` SET `setting_value` = '1.46.0-order-label-print-logs' WHERE `setting_key` = 'schema_version';