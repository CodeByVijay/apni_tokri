-- Phase 3 — Manual abandoned cart recovery (disabled by default until enabled).
SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS `customer_marketing_preferences` (
  `customer_id` BIGINT UNSIGNED NOT NULL,
  `email_status` ENUM('unknown','opted_in','opted_out') NOT NULL DEFAULT 'unknown',
  `email_status_at` TIMESTAMP NULL DEFAULT NULL,
  `email_status_source` VARCHAR(64) NULL,
  `whatsapp_status` ENUM('unknown','opted_in','opted_out') NOT NULL DEFAULT 'unknown',
  `whatsapp_status_at` TIMESTAMP NULL DEFAULT NULL,
  `whatsapp_status_source` VARCHAR(64) NULL,
  `unsubscribe_token` VARCHAR(64) NOT NULL,
  `unsubscribe_token_issued_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TIMESTAMP NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`customer_id`),
  UNIQUE KEY `uk_cmp_unsubscribe_token` (`unsubscribe_token`),
  CONSTRAINT `fk_cmp_customer` FOREIGN KEY (`customer_id`) REFERENCES `customers` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `cart_recovery_templates` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `template_key` VARCHAR(64) NOT NULL,
  `channel` ENUM('email','whatsapp') NOT NULL,
  `theme_slug` VARCHAR(32) NOT NULL,
  `locale` ENUM('en','hi','hinglish') NOT NULL DEFAULT 'en',
  `version` SMALLINT UNSIGNED NOT NULL DEFAULT 1,
  `subject` VARCHAR(255) NULL,
  `preheader` VARCHAR(255) NULL,
  `headline` VARCHAR(255) NULL,
  `body_html` MEDIUMTEXT NULL,
  `body_text` MEDIUMTEXT NULL,
  `whatsapp_body` MEDIUMTEXT NULL,
  `requires_verified_savings` TINYINT(1) NOT NULL DEFAULT 0,
  `requires_coupon` TINYINT(1) NOT NULL DEFAULT 0,
  `requires_meal_match` TINYINT(1) NOT NULL DEFAULT 0,
  `sort_order` SMALLINT NOT NULL DEFAULT 0,
  `is_active` TINYINT(1) NOT NULL DEFAULT 1,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TIMESTAMP NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_cart_recovery_templates_key` (`template_key`),
  KEY `idx_cart_recovery_templates_channel_active` (`channel`, `is_active`, `sort_order`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `cart_recovery_reminders` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `customer_id` BIGINT UNSIGNED NOT NULL,
  `cart_id` BIGINT UNSIGNED NULL,
  `order_id` BIGINT UNSIGNED NULL,
  `recovery_kind` ENUM('merchandise_cart','checkout_payment') NOT NULL DEFAULT 'merchandise_cart',
  `episode_key` VARCHAR(64) NOT NULL,
  `channel` ENUM('email','whatsapp_compose') NOT NULL,
  `template_id` INT UNSIGNED NULL,
  `template_version` SMALLINT UNSIGNED NOT NULL DEFAULT 1,
  `coupon_id` INT UNSIGNED NULL,
  `locale` ENUM('en','hi','hinglish') NOT NULL DEFAULT 'en',
  `admin_user_id` INT UNSIGNED NULL,
  `status` ENUM(
    'queued','smtp_accepted','sent','failed','cancelled',
    'compose_opened','manually_confirmed'
  ) NOT NULL DEFAULT 'queued',
  `idempotency_key` VARCHAR(191) NOT NULL,
  `notification_queue_id` INT UNSIGNED NULL,
  `cart_snapshot_json` JSON NULL,
  `content_snapshot` MEDIUMTEXT NULL,
  `compose_opened_at` TIMESTAMP NULL DEFAULT NULL,
  `manually_confirmed_at` TIMESTAMP NULL DEFAULT NULL,
  `sent_at` TIMESTAMP NULL DEFAULT NULL,
  `error_message` VARCHAR(255) NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TIMESTAMP NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_cart_recovery_reminders_idempotency` (`idempotency_key`),
  KEY `idx_cart_recovery_reminders_customer_sent` (`customer_id`, `sent_at`),
  KEY `idx_cart_recovery_reminders_episode` (`episode_key`, `created_at`),
  KEY `idx_cart_recovery_reminders_status_channel` (`status`, `channel`),
  KEY `idx_cart_recovery_reminders_queue` (`notification_queue_id`),
  CONSTRAINT `fk_crr_customer` FOREIGN KEY (`customer_id`) REFERENCES `customers` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_crr_cart` FOREIGN KEY (`cart_id`) REFERENCES `carts` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_crr_order` FOREIGN KEY (`order_id`) REFERENCES `orders` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_crr_template` FOREIGN KEY (`template_id`) REFERENCES `cart_recovery_templates` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_crr_coupon` FOREIGN KEY (`coupon_id`) REFERENCES `coupons` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `cart_recovery_attributions` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `order_id` BIGINT UNSIGNED NOT NULL,
  `customer_id` BIGINT UNSIGNED NOT NULL,
  `reminder_id` BIGINT UNSIGNED NOT NULL,
  `attributed_merchandise_inr` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  `attributed_delivery_inr` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  `attribution_window_ends_at` TIMESTAMP NULL DEFAULT NULL,
  `note` VARCHAR(255) NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_cart_recovery_attributions_order` (`order_id`),
  KEY `idx_cart_recovery_attributions_customer` (`customer_id`, `created_at`),
  CONSTRAINT `fk_cra_order` FOREIGN KEY (`order_id`) REFERENCES `orders` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_cra_customer` FOREIGN KEY (`customer_id`) REFERENCES `customers` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_cra_reminder` FOREIGN KEY (`reminder_id`) REFERENCES `cart_recovery_reminders` (`id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO `notification_templates`
  (`template_key`, `event_type`, `channel`, `subject`, `body_html`, `body_text`, `is_active`)
VALUES
  ('cart.recovery.email', 'cart.recovery', 'email', 'Cart reminder',
   '<p>{{recovery_plain_notice}}</p>', 'Cart reminder.', 1)
ON DUPLICATE KEY UPDATE
  `event_type` = VALUES(`event_type`),
  `is_active` = VALUES(`is_active`);

INSERT INTO `settings` (`setting_key`, `setting_value`, `is_encrypted`) VALUES
  ('commerce.cart_recovery.enabled', '0', 0),
  ('commerce.cart_recovery.inactivity_minutes', '60', 0),
  ('commerce.cart_recovery.min_merchandise_inr', '0', 0),
  ('commerce.cart_recovery.cooldown_email_hours', '24', 0),
  ('commerce.cart_recovery.cooldown_whatsapp_hours', '24', 0),
  ('commerce.cart_recovery.combined_frequency_hours', '0', 0),
  ('commerce.cart_recovery.max_reminders_per_episode', '3', 0),
  ('commerce.cart_recovery.attribution_window_days', '7', 0),
  ('commerce.cart_recovery.history_retention_days', '365', 0),
  ('commerce.cart_recovery.channel_email_enabled', '1', 0),
  ('commerce.cart_recovery.channel_whatsapp_enabled', '1', 0),
  ('commerce.cart_recovery.smart_rotation_enabled', '1', 0),
  ('commerce.cart_recovery.default_locale', 'en', 0)
ON DUPLICATE KEY UPDATE `setting_value` = VALUES(`setting_value`);

UPDATE `settings` SET `setting_value` = '1.55.0-cart-recovery-phase3' WHERE `setting_key` = 'schema_version';