-- Migration for version 7.7.12
-- Amit - Dec 2026
UPDATE `system_config` SET `value` = '7.7.12' WHERE `config` = 'app_version';

-- Every count and report now decides whether a lab responded from response_status
-- alone. Older rounds recorded a response only in the date columns, and two kinds of
-- row still disagree with them.
--
-- 1. A submission still marked as no response. The 7.7.6 backfill filled only rows
--    whose response_status was NULL, so rows already set to 'noresponse' kept it even
--    when the lab had submitted (Jamaica DTS0923-2: 44 scored labs), and so did rows an
--    admin entered for a lab (IRESSEF VL2023-A). A submission date or a test date means
--    the lab sent a response. As in 7.7.6, lateness is not carried over: those rounds
--    were evaluated with the response accepted, and 'late' would exclude it if the round
--    is evaluated again.
--
-- Safe to re-run: only rows still marked as no response change.
UPDATE `shipment_participant_map`
   SET `response_status` = CASE
           WHEN IFNULL(`is_pt_test_not_performed`, 'no') = 'yes' THEN 'nottested'
           ELSE 'responded'
       END
 WHERE IFNULL(`response_status`, '') IN ('', 'noresponse')
   AND (IFNULL(`shipment_test_report_date`, '0000-00-00') > '1970-01-01'
        OR IFNULL(`shipment_test_date`, '0000-00-00') > '1970-01-01');

-- 2. A deleted response still marked as a response. Deleting a response cleared its
--    dates, results and final result and set the third character of evaluation_status to
--    9 (no response), but left response_status as it was (Malawi VL-DBS-022023: one
--    'late'). Deleting now resets response_status too.
--
-- Safe to re-run: only rows with none of a response's data change.
UPDATE `shipment_participant_map`
   SET `response_status` = 'noresponse'
 WHERE `response_status` IN ('responded', 'late', 'nottested')
   AND IFNULL(`shipment_test_report_date`, '0000-00-00') <= '1970-01-01'
   AND IFNULL(`shipment_test_date`, '0000-00-00') <= '1970-01-01'
   AND `final_result` IS NULL
   AND SUBSTRING(`evaluation_status`, 3, 1) = '9';
