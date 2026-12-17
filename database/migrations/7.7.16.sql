-- Migration for version 7.7.16
-- Amit - Dec 2026
UPDATE `system_config` SET `value` = '7.7.16' WHERE `config` = 'app_version';

-- The participant sign-in lock reads each login ID's recent attempts from this
-- table on every sign-in. A re-run fails with a duplicate key name, which the
-- migrator treats as already applied.
ALTER TABLE `user_login_history`
    ADD INDEX `idx_user_login_history_login` (`login_id`(191), `login_context`, `login_status`, `history_id`);
