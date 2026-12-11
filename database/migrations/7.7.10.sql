-- Migration for version 7.7.10
-- Amit Dugar - Dec 2026
UPDATE `system_config` SET `value` = '7.7.10' WHERE `config` = 'app_version';

-- What a finished job did, for Job Tracking. An evaluation saves how many manual
-- overrides it kept and cleared. migrate.php treats a duplicate column as applied.
ALTER TABLE `scheduled_jobs`
    ADD COLUMN `outcome` JSON NULL DEFAULT NULL AFTER `status`;
