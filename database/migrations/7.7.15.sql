-- Migration for version 7.7.15
-- Amit - Dec 2026
UPDATE `system_config` SET `value` = '7.7.15' WHERE `config` = 'app_version';

-- Approvals are now checked against the response itself. Before this version an
-- approval was checked against the response's save times, which count whole
-- seconds. An approval made before then is trusted for the response saved before
-- it, the same rule 7.7.14 used. A response saved in the same second as its
-- approval may have been saved just after it, so it waits for a decision again.
-- The audit entry is written just after the approval, so the window reaches one
-- second before it. An approval with no audit entry is kept: nothing shows when
-- it was made. The marker row makes this run once: a later run would reopen
-- approvals made since, which the new check covers.
UPDATE `shipment_participant_map` m
  JOIN `shipment` s ON s.`shipment_id` = m.`shipment_id`
  JOIN `participant` p ON p.`participant_id` = m.`participant_id`
   SET m.`late_submit_status` = 1
 WHERE m.`late_submit_status` = 2
   AND m.`response_status` = 'responded'
   AND s.`status` <> 'finalized'
   AND m.`updated_on_user` IS NOT NULL
   AND NOT EXISTS (SELECT 1 FROM `system_config` c WHERE c.`config` = 'late_submit_same_second_review')
   AND m.`updated_on_user` >= (
       SELECT MAX(a.`created_on`) - INTERVAL 1 SECOND FROM `audit_log` a
        WHERE a.`statement` = CONCAT('Approved late submission - ', s.`shipment_code`, ' / ', p.`unique_identifier`)
          AND (a.`entity_id` = CAST(m.`shipment_id` AS CHAR) OR a.`entity_id` IS NULL));

INSERT INTO `system_config` (`config`, `value`, `display_name`)
SELECT 'late_submit_same_second_review', 'done', 'Late approvals saved in the same second as a response were reopened'
  FROM DUAL
 WHERE NOT EXISTS (SELECT 1 FROM `system_config` WHERE `config` = 'late_submit_same_second_review');
