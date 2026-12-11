-- Rollback for 1.72.0_partner_hub_auto_reports.sql
SET NAMES utf8mb4;

DELETE FROM `notification_templates`
WHERE `template_key` = 'partner.performance.report.email';

DROP TABLE IF EXISTS `partner_report_deliveries`;

ALTER TABLE `partner_creators`
  DROP COLUMN `auto_report_enabled`;
