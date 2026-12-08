-- Migration for version 7.7.9
-- Amit Dugar - Dec 2026
UPDATE `system_config` SET `value` = '7.7.9' WHERE `config` = 'app_version';
