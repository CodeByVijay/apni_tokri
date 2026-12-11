-- Rollback for 1.70.0_partner_hub_application_refs_and_resend.sql
SET NAMES utf8mb4;

DELETE rp
FROM `admin_role_permissions` rp
INNER JOIN `admin_permissions` p ON p.`id` = rp.`permission_id`
WHERE p.`slug` = 'partners.communications.resend';

DELETE FROM `admin_permissions` WHERE `slug` = 'partners.communications.resend';

ALTER TABLE `partner_creators`
  DROP INDEX `uq_partner_creator_app_ref`,
  DROP COLUMN `application_ref`;
