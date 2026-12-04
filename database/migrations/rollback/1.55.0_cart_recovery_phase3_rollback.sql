-- Rollback 1.55.0 — cart recovery Phase 3 tables and settings (preserves Phase 2 cart semantics).

SET FOREIGN_KEY_CHECKS = 0;
DROP TABLE IF EXISTS `cart_recovery_attributions`;
DROP TABLE IF EXISTS `cart_recovery_reminders`;
DROP TABLE IF EXISTS `cart_recovery_templates`;
DROP TABLE IF EXISTS `customer_marketing_preferences`;
SET FOREIGN_KEY_CHECKS = 1;

DELETE FROM `notification_templates` WHERE `template_key` = 'cart.recovery.email';

DELETE FROM `settings` WHERE `setting_key` IN (
  'commerce.cart_recovery.enabled',
  'commerce.cart_recovery.inactivity_minutes',
  'commerce.cart_recovery.min_merchandise_inr',
  'commerce.cart_recovery.cooldown_email_hours',
  'commerce.cart_recovery.cooldown_whatsapp_hours',
  'commerce.cart_recovery.combined_frequency_hours',
  'commerce.cart_recovery.max_reminders_per_episode',
  'commerce.cart_recovery.attribution_window_days',
  'commerce.cart_recovery.history_retention_days',
  'commerce.cart_recovery.channel_email_enabled',
  'commerce.cart_recovery.channel_whatsapp_enabled',
  'commerce.cart_recovery.smart_rotation_enabled',
  'commerce.cart_recovery.default_locale'
);

UPDATE `settings` SET `setting_value` = '1.54.1-order-cart-cleanup-reservations' WHERE `setting_key` = 'schema_version';