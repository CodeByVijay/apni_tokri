-- Rollback for migration 1.49.0 (price review workflow).
-- Drops the Phase 4 tables and removes the pricing.publish permission.
-- Selling price history recorded in price_history is destroyed by this
-- rollback — export it first if it must be preserved.

DROP TABLE IF EXISTS `price_suggestions`;
DROP TABLE IF EXISTS `price_history`;

DELETE rp FROM `admin_role_permissions` rp
INNER JOIN `admin_permissions` p ON p.id = rp.permission_id
WHERE p.slug = 'pricing.publish';
DELETE FROM `admin_permissions` WHERE `slug` = 'pricing.publish';

UPDATE `settings` SET `setting_value` = '1.48.0-pricing-cost-settings' WHERE `setting_key` = 'schema_version';
