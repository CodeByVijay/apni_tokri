-- Partner Hub Phase 4 — Step C.1: Additive Financial Safety Columns (MySQL 8.0+ compatible)
-- Adds review_required / review_note on partner_commissions and account_number_encrypted on partner_payout_details.
-- Do NOT execute without owner approval.

SET NAMES utf8mb4;
SET @db = DATABASE();

SET @c1 = (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'partner_commissions' AND COLUMN_NAME = 'review_required');
SET @s1 = IF(@c1 = 0, 'ALTER TABLE `partner_commissions` ADD COLUMN `review_required` TINYINT UNSIGNED NOT NULL DEFAULT 0 AFTER `status`, ADD COLUMN `review_note` VARCHAR(500) NULL AFTER `review_required`', 'SELECT 1');
PREPARE st1 FROM @s1; EXECUTE st1; DEALLOCATE PREPARE st1;

SET @c2 = (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'partner_payout_details' AND COLUMN_NAME = 'account_number_encrypted');
SET @s2 = IF(@c2 = 0, 'ALTER TABLE `partner_payout_details` ADD COLUMN `account_number_encrypted` TEXT NULL AFTER `account_number_masked`', 'SELECT 1');
PREPARE st2 FROM @s2; EXECUTE st2; DEALLOCATE PREPARE st2;
