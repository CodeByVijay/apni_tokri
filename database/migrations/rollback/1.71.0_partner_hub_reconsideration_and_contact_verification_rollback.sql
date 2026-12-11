-- Rollback for 1.71.0_partner_hub_reconsideration_and_contact_verification.sql
-- Note: Drops reconsideration request history and contact verification records.

SET NAMES utf8mb4;

DELETE FROM `notification_templates`
WHERE `template_key` IN (
  'partner.application.rejected.email',
  'partner.reconsideration.submitted.email',
  'partner.reconsideration.rejected.email',
  'admin.partner.reconsideration_requested.email'
);

DELETE rp
FROM `admin_role_permissions` rp
INNER JOIN `admin_permissions` p ON p.`id` = rp.`permission_id`
WHERE p.`slug` IN ('partners.account.manage', 'partners.account.delete');

DELETE FROM `admin_permissions`
WHERE `slug` IN ('partners.account.manage', 'partners.account.delete');

DROP TABLE IF EXISTS `partner_contact_verifications`;
DROP TABLE IF EXISTS `partner_reconsideration_requests`;

ALTER TABLE `partner_creators`
  DROP INDEX `idx_partner_reconsideration_eligible`,
  DROP COLUMN `reconsideration_blocked`,
  DROP COLUMN `reconsideration_eligible_at`,
  DROP COLUMN `rejected_at`,
  DROP COLUMN `rejection_feedback`;
