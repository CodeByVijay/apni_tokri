-- Rollback for 1.47.0_raw_materials.sql
-- Drops raw material tables and removes the pricing.manage permission.
-- WARNING: this permanently deletes all raw materials and their rate history.

SET NAMES utf8mb4;

DROP TABLE IF EXISTS `raw_material_rates`;
DROP TABLE IF EXISTS `raw_materials`;

DELETE rp FROM `admin_role_permissions` rp
INNER JOIN `admin_permissions` p ON p.id = rp.permission_id
WHERE p.slug = 'pricing.manage';

DELETE FROM `admin_permissions` WHERE `slug` = 'pricing.manage';

UPDATE `settings` SET `setting_value` = '1.46.0-order-label-print-logs' WHERE `setting_key` = 'schema_version';
