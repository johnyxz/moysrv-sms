-- Add explicit Huawei dispatch state to existing OTP challenges.
-- Existing challenges are marked accepted only if there is evidence in audit;
-- otherwise they remain pending and cannot be verified after this migration.
ALTER TABLE `#__moysrv_sms_challenges`
  ADD COLUMN `dispatch_status` VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT 'pending'
  AFTER `code_hash`;
