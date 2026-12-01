-- Rollback 1.48.0: remove Phase 2 pricing engine tables and seeded settings.
-- DESTRUCTIVE: drops all cost settings, ingredient mappings and variant cost
-- configuration. Raw materials (Phase 1) are unaffected.

DROP TABLE IF EXISTS `product_ingredients`;
DROP TABLE IF EXISTS `variant_cost_settings`;
DROP TABLE IF EXISTS `product_pricing_settings`;
DROP TABLE IF EXISTS `category_pricing_settings`;
DROP TABLE IF EXISTS `pricing_pack_defaults`;

DELETE FROM `settings` WHERE `setting_key` IN (
    'pricing.cost.labour_rate', 'pricing.cost.labour_basis',
    'pricing.cost.cutting_rate', 'pricing.cost.cutting_basis',
    'pricing.cost.washing_rate', 'pricing.cost.washing_basis',
    'pricing.cost.utilities_rate', 'pricing.cost.utilities_basis',
    'pricing.cost.other_rate', 'pricing.cost.other_basis',
    'pricing.wastage_pct', 'pricing.packaging_charge', 'pricing.margin_pct'
);

UPDATE `settings` SET `setting_value` = '1.47.0-raw-materials' WHERE `setting_key` = 'schema_version';
