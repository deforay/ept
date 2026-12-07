-- Migration for version 7.7.8
-- Amit Dugar - Dec 2026
UPDATE `system_config` SET `value` = '7.7.8' WHERE `config` = 'app_version';
