-- Partner Hub Phase 4: Permanent Non-Sequential Application References & Email Resend Permission
-- Do NOT execute without owner approval.

SET NAMES utf8mb4;
SET @db = DATABASE();

-- 1. Add application_ref column to partner_creators if not exists
SET @c1 = (
  SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'partner_creators' AND COLUMN_NAME = 'application_ref'
);
SET @s1 = IF(
  @c1 = 0,
  'ALTER TABLE `partner_creators` ADD COLUMN `application_ref` VARCHAR(20) CHARACTER SET ascii COLLATE ascii_bin NULL AFTER `id`',
  'SELECT 1'
);
PREPARE st1 FROM @s1; EXECUTE st1; DEALLOCATE PREPARE st1;

-- 2. Backfill existing partner_creators rows with unique non-sequential PH-APP-XXXXXXXX references
UPDATE `partner_creators`
SET `application_ref` = CONCAT('PH-APP-', UPPER(SUBSTRING(SHA2(CONCAT(`id`, ':', `email`, ':', UUID()), 256), 1, 8)))
WHERE `application_ref` IS NULL OR `application_ref` = '';

-- 3. Enforce NOT NULL and UNIQUE constraint on application_ref
ALTER TABLE `partner_creators`
  MODIFY COLUMN `application_ref` VARCHAR(20) CHARACTER SET ascii COLLATE ascii_bin NOT NULL;

SET @i1 = (
  SELECT COUNT(*) FROM information_schema.STATISTICS
  WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'partner_creators' AND INDEX_NAME = 'uq_partner_creator_app_ref'
);
SET @s2 = IF(
  @i1 = 0,
  'ALTER TABLE `partner_creators` ADD UNIQUE KEY `uq_partner_creator_app_ref` (`application_ref`)',
  'SELECT 1'
);
PREPARE st2 FROM @s2; EXECUTE st2; DEALLOCATE PREPARE st2;

-- 4. Dedicated permission for resending Partner Hub emails
INSERT INTO `admin_permissions` (`slug`, `name`, `module`) VALUES
  ('partners.communications.resend', 'Resend Partner Hub welcome and coupon/referral emails', 'partners')
ON DUPLICATE KEY UPDATE
  `name` = VALUES(`name`),
  `module` = VALUES(`module`);

INSERT IGNORE INTO `admin_role_permissions` (`role_id`, `permission_id`)
SELECT r.id, p.id
FROM `admin_roles` r
INNER JOIN `admin_permissions` p ON p.slug = 'partners.communications.resend'
WHERE r.slug = 'super_admin';
