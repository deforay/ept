-- Migration for version 7.7.14
-- Amit - Dec 2026
UPDATE `system_config` SET `value` = '7.7.14' WHERE `config` = 'app_version';

-- An admin's approval of a late submission is now saved as late_submit_status = 2.
-- Before this version, approval set response_status to 'responded' and kept
-- late_submit_status = 1, and an admin edit could leave a rejected submission in
-- the same state. So a row is marked approved only when the audit log shows an
-- approval of this shipment and lab, recorded after the response was submitted,
-- with no rejection after it, and neither the lab nor its response was saved
-- after it. Older evaluations also wrote 'late' over approved submissions, so such
-- a row goes back to 'responded'. Every other flagged row waits for an admin's
-- decision, and the evaluate page offers Approve and Reject for it.
-- The marker row makes this run once: a later run of this file would otherwise
-- approve late submissions saved after the upgrade.
UPDATE `shipment_participant_map` m
  JOIN `shipment` s ON s.`shipment_id` = m.`shipment_id`
  JOIN `participant` p ON p.`participant_id` = m.`participant_id`
   SET m.`late_submit_status` = 2,
       m.`response_status` = 'responded'
 WHERE m.`late_submit_status` = 1
   AND m.`response_status` IN ('responded', 'late')
   AND NOT EXISTS (SELECT 1 FROM `system_config` c WHERE c.`config` = 'late_submit_approved_backfill')
   AND EXISTS (
       SELECT 1 FROM `audit_log` a
        WHERE a.`statement` = CONCAT('Approved late submission - ', s.`shipment_code`, ' / ', p.`unique_identifier`)
          -- Entries since 7.7.3 name the shipment by its ID. An older entry names it
          -- by code alone, so it counts only when no other shipment has that code.
          AND (a.`entity_id` = CAST(m.`shipment_id` AS CHAR)
               OR (a.`entity_id` IS NULL
                   AND (SELECT COUNT(*) FROM `shipment` s2 WHERE s2.`shipment_code` = s.`shipment_code`) = 1))
          AND (m.`shipment_test_report_date` IS NULL OR a.`created_on` >= m.`shipment_test_report_date`)
          -- The audit entry names the lab by its ID. A lab edited since, whose ID
          -- may have changed hands, waits for a decision instead.
          AND (p.`updated_on` IS NULL OR p.`updated_on` <= a.`created_on`)
          -- The approval was for the results then saved. A response saved again
          -- since, by the lab or an admin, waits for a decision instead.
          AND (m.`updated_on_user` IS NULL OR m.`updated_on_user` <= a.`created_on`)
          AND (m.`updated_on_admin` IS NULL OR m.`updated_on_admin` <= a.`created_on`)
          AND NOT EXISTS (
              SELECT 1 FROM `audit_log` b
               WHERE b.`statement` = CONCAT('Rejected late submission - ', s.`shipment_code`, ' / ', p.`unique_identifier`)
                 AND b.`created_on` > a.`created_on`
                 -- A rejection for another shipment with the same code does not count.
                 AND (b.`entity_id` IS NULL OR b.`entity_id` = CAST(m.`shipment_id` AS CHAR))));

INSERT INTO `system_config` (`config`, `value`, `display_name`)
SELECT 'late_submit_approved_backfill', 'done', 'Late submissions approved before 7.7.14 were marked approved'
  FROM DUAL
 WHERE NOT EXISTS (SELECT 1 FROM `system_config` WHERE `config` = 'late_submit_approved_backfill');
