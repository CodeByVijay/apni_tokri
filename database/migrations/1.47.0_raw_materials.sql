-- Veggie Tokri schema 1.47.0 — Smart Pricing Engine Phase 1 (Raw Materials)
-- Depends on: 1.46.0 (any install with admin_roles / admin_permissions / admin_users)
-- Rollback: see database/migrations/rollback/1.47.0_raw_materials_rollback.sql
--
-- Adds:
--   raw_materials        — purchased ingredients/items (e.g. Onion) with current purchase rate.
--   raw_material_rates   — append-only purchase rate history (previous + new rate, admin, date).
--   pricing.manage       — admin permission granted to super_admin and inventory_manager roles.
--
-- Safe to re-run: CREATE TABLE IF NOT EXISTS and idempotent permission seeds only.

SET NAMES utf8mb4;
SET time_zone = '+05:30';

CREATE TABLE IF NOT EXISTS `raw_materials` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `name` VARCHAR(191) NOT NULL,
  `name_key` VARCHAR(191) NOT NULL,
  `code` VARCHAR(64) NOT NULL,
  `purchase_unit` VARCHAR(32) NOT NULL,
  `purchase_rate` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  `is_active` TINYINT(1) NOT NULL DEFAULT 1,
  `created_by` INT UNSIGNED NULL,
  `updated_by` INT UNSIGNED NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_raw_materials_code` (`code`),
  UNIQUE KEY `uq_raw_materials_name_key` (`name_key`),
  KEY `idx_raw_materials_active` (`is_active`),
  KEY `idx_raw_materials_name` (`name`),
  CONSTRAINT `fk_rm_created_by` FOREIGN KEY (`created_by`) REFERENCES `admin_users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_rm_updated_by` FOREIGN KEY (`updated_by`) REFERENCES `admin_users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `raw_material_rates` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `raw_material_id` BIGINT UNSIGNED NOT NULL,
  `previous_rate` DECIMAL(12,2) NULL,
  `new_rate` DECIMAL(12,2) NOT NULL,
  `purchase_unit` VARCHAR(32) NOT NULL,
  `note` VARCHAR(255) NULL,
  `admin_user_id` INT UNSIGNED NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_rmr_material_created` (`raw_material_id`, `created_at`),
  CONSTRAINT `fk_rmr_material` FOREIGN KEY (`raw_material_id`) REFERENCES `raw_materials` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_rmr_admin` FOREIGN KEY (`admin_user_id`) REFERENCES `admin_users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO `admin_permissions` (`slug`, `name`, `module`) VALUES
  ('pricing.manage', 'Manage pricing', 'pricing')
ON DUPLICATE KEY UPDATE `name` = VALUES(`name`);

INSERT IGNORE INTO `admin_role_permissions` (`role_id`, `permission_id`)
SELECT r.id, p.id
FROM `admin_roles` r
INNER JOIN `admin_permissions` p ON p.slug = 'pricing.manage'
WHERE r.slug IN ('super_admin', 'inventory_manager');

UPDATE `settings` SET `setting_value` = '1.47.0-raw-materials' WHERE `setting_key` = 'schema_version';
