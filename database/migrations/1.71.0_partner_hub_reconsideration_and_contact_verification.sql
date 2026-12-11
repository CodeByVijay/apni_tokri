-- Partner Hub: Reconsideration Workflow, Contact Verification, Base URL & Account Management
-- Do NOT execute without owner approval.

SET NAMES utf8mb4;
SET @db = DATABASE();

-- 1. Add reconsideration tracking columns to partner_creators
SET @c1 = (
  SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'partner_creators' AND COLUMN_NAME = 'rejection_feedback'
);
SET @s1 = IF(
  @c1 = 0,
  'ALTER TABLE `partner_creators` ADD COLUMN `rejection_feedback` TEXT NULL',
  'SELECT 1'
);
PREPARE st1 FROM @s1; EXECUTE st1; DEALLOCATE PREPARE st1;

SET @c2 = (
  SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'partner_creators' AND COLUMN_NAME = 'rejected_at'
);
SET @s2 = IF(
  @c2 = 0,
  'ALTER TABLE `partner_creators` ADD COLUMN `rejected_at` DATETIME NULL',
  'SELECT 1'
);
PREPARE st2 FROM @s2; EXECUTE st2; DEALLOCATE PREPARE st2;

SET @c3 = (
  SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'partner_creators' AND COLUMN_NAME = 'reconsideration_eligible_at'
);
SET @s3 = IF(
  @c3 = 0,
  'ALTER TABLE `partner_creators` ADD COLUMN `reconsideration_eligible_at` DATETIME NULL',
  'SELECT 1'
);
PREPARE st3 FROM @s3; EXECUTE st3; DEALLOCATE PREPARE st3;

SET @c4 = (
  SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'partner_creators' AND COLUMN_NAME = 'reconsideration_blocked'
);
SET @s4 = IF(
  @c4 = 0,
  'ALTER TABLE `partner_creators` ADD COLUMN `reconsideration_blocked` TINYINT(1) NOT NULL DEFAULT 0',
  'SELECT 1'
);
PREPARE st4 FROM @s4; EXECUTE st4; DEALLOCATE PREPARE st4;

SET @i1 = (
  SELECT COUNT(*) FROM information_schema.STATISTICS
  WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'partner_creators' AND INDEX_NAME = 'idx_partner_reconsideration_eligible'
);
SET @s5 = IF(
  @i1 = 0,
  'ALTER TABLE `partner_creators` ADD KEY `idx_partner_reconsideration_eligible` (`status`, `reconsideration_blocked`, `reconsideration_eligible_at`)',
  'SELECT 1'
);
PREPARE st5 FROM @s5; EXECUTE st5; DEALLOCATE PREPARE st5;

-- 2. Reconsideration requests & full review history
CREATE TABLE IF NOT EXISTS `partner_reconsideration_requests` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `creator_id` BIGINT UNSIGNED NOT NULL,
  `status` ENUM('pending', 'approved', 'rejected') NOT NULL DEFAULT 'pending',
  `clarification_message` TEXT NOT NULL,
  `supporting_details` TEXT NULL,
  `updated_profile_json` JSON NULL,
  `previous_feedback` TEXT NULL,
  `admin_internal_notes` TEXT NULL,
  `partner_feedback` TEXT NULL,
  `waiting_mode` VARCHAR(32) NULL,
  `next_eligible_at` DATETIME NULL,
  `reviewed_by_admin_id` BIGINT UNSIGNED NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `reviewed_at` DATETIME NULL,
  PRIMARY KEY (`id`),
  KEY `idx_reconsideration_creator_status` (`creator_id`, `status`, `created_at`),
  KEY `idx_reconsideration_status_created` (`status`, `created_at`),
  CONSTRAINT `fk_reconsideration_creator`
    FOREIGN KEY (`creator_id`) REFERENCES `partner_creators` (`id`)
    ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 3. Partner-initiated email / mobile ownership verification codes
CREATE TABLE IF NOT EXISTS `partner_contact_verifications` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `creator_id` BIGINT UNSIGNED NOT NULL,
  `channel` ENUM('email', 'mobile') NOT NULL,
  `new_value` VARCHAR(254) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `code_hash` VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `attempts` TINYINT UNSIGNED NOT NULL DEFAULT 0,
  `expires_at` DATETIME NOT NULL,
  `verified_at` DATETIME NULL,
  `consumed_at` DATETIME NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_contact_verify_lookup` (`creator_id`, `channel`, `consumed_at`, `expires_at`),
  CONSTRAINT `fk_contact_verify_creator`
    FOREIGN KEY (`creator_id`) REFERENCES `partner_creators` (`id`)
    ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 4. Default settings (only inserted if missing)
INSERT IGNORE INTO `partner_settings` (`setting_key`, `setting_value`) VALUES
  ('partner_hub_base_url', ''),
  ('reconsideration_wait_days', '15');

-- 5. Granular admin permissions for account management and safe deletion
INSERT INTO `admin_permissions` (`slug`, `name`, `module`) VALUES
  ('partners.account.manage', 'Edit partner profile, contact details and trigger password resets', 'partners'),
  ('partners.account.delete', 'Permanently delete eligible partner accounts without order/financial history', 'partners')
ON DUPLICATE KEY UPDATE
  `name` = VALUES(`name`),
  `module` = VALUES(`module`);

INSERT IGNORE INTO `admin_role_permissions` (`role_id`, `permission_id`)
SELECT r.id, p.id
FROM `admin_roles` r
INNER JOIN `admin_permissions` p ON p.slug IN ('partners.account.manage', 'partners.account.delete')
WHERE r.slug = 'super_admin';

-- 6. Notification templates for rejection & reconsideration lifecycle
INSERT INTO `notification_templates`
  (`template_key`, `event_type`, `channel`, `subject`, `body_html`, `body_text`, `is_active`)
VALUES
  ('partner.application.rejected.email', 'partner.application.rejected', 'email',
   'Update on Your Partner Hub Application ({{application_ref}})',
   '<p>Hello {{partner_name}}, your Partner Hub application ({{application_ref}}) was not approved at this time.</p>',
   'Hello {{partner_name}}, your Partner Hub application ({{application_ref}}) was not approved at this time.',
   1),
  ('partner.reconsideration.submitted.email', 'partner.reconsideration.submitted', 'email',
   'Reconsideration Request Received ({{application_ref}})',
   '<p>Hello {{partner_name}}, we have received your reconsideration request for application {{application_ref}}.</p>',
   'Hello {{partner_name}}, we have received your reconsideration request for application {{application_ref}}.',
   1),
  ('partner.reconsideration.rejected.email', 'partner.reconsideration.rejected', 'email',
   'Reconsideration Review Update ({{application_ref}})',
   '<p>Hello {{partner_name}}, we have reviewed your reconsideration request for application {{application_ref}}.</p>',
   'Hello {{partner_name}}, we have reviewed your reconsideration request for application {{application_ref}}.',
   1),
  ('admin.partner.reconsideration_requested.email', 'admin.partner.reconsideration_requested', 'email',
   'Partner Reconsideration Requested — {{application_ref}}',
   '<p>Partner {{partner_name}} ({{application_ref}}) submitted a reconsideration request.</p>',
   'Partner {{partner_name}} ({{application_ref}}) submitted a reconsideration request.',
   1)
ON DUPLICATE KEY UPDATE
  `template_key` = `notification_templates`.`template_key`;
