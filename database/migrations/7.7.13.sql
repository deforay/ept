-- Migration for version 7.7.13
-- Amit - Dec 2026
UPDATE `system_config` SET `value` = '7.7.13' WHERE `config` = 'app_version';

-- A lab that never responded can still be marked 'responded' or 'late'. Older VL
-- evaluations tagged non-responders as late, and other rows kept a response status
-- after their response was deleted. Every count now trusts response_status, so these
-- labs counted as responses. A row is reset to no response only when it has no test
-- date, no report date, an evaluation flag that says the response is deleted or was
-- never entered, and nothing in any result field of any result table: a final
-- result, a single test result, a reading, or a result reported as invalid or as
-- an error all keep the lab as it is. A TB reading of 0 is what a deleted TB
-- response leaves behind, so it does not count. Its final result is kept.
UPDATE `shipment_participant_map` m
   SET m.`response_status` = 'noresponse',
       m.`is_response_late` = 'no'
 WHERE m.`response_status` IN ('responded', 'late')
   AND IFNULL(m.`shipment_test_report_date`, '0000-00-00') <= '1970-01-01'
   AND IFNULL(m.`shipment_test_date`, '0000-00-00') <= '1970-01-01'
   AND SUBSTRING(m.`evaluation_status`, 3, 1) = '9'
   AND NOT EXISTS (SELECT 1 FROM `response_result_dts` r WHERE r.`shipment_map_id` = m.`map_id` AND (
          IFNULL(r.`reported_result`, '') <> ''
          OR IFNULL(r.`test_result_1`, '') <> ''
          OR IFNULL(r.`test_result_2`, '') <> ''
          OR IFNULL(r.`test_result_3`, '') <> ''
          OR IFNULL(r.`repeat_test_result_1`, '') <> ''
          OR IFNULL(r.`repeat_test_result_2`, '') <> ''
          OR IFNULL(r.`repeat_test_result_3`, '') <> ''
          OR IFNULL(r.`syphilis_result`, '') <> ''
          OR IFNULL(r.`syphilis_final`, '') <> ''
          OR IFNULL(r.`dts_rtri_reported_result`, '') <> ''
          OR IFNULL(r.`dts_rtri_control_line`, '') <> ''
          OR IFNULL(r.`dts_rtri_diagnosis_line`, '') <> ''
          OR IFNULL(r.`dts_rtri_longterm_line`, '') <> ''))
   AND NOT EXISTS (SELECT 1 FROM `response_result_vl` r WHERE r.`shipment_map_id` = m.`map_id` AND (
          IFNULL(r.`reported_viral_load`, '') <> ''
          OR IFNULL(r.`error_code`, '') <> ''
          OR IFNULL(r.`is_tnd`, '') = 'yes'
          OR IFNULL(r.`is_result_invalid`, '') NOT IN ('', 'no')))
   AND NOT EXISTS (SELECT 1 FROM `response_result_eid` r WHERE r.`shipment_map_id` = m.`map_id` AND (
          IFNULL(r.`reported_result`, '') <> ''
          OR IFNULL(r.`hiv_ct_od`, '') <> ''
          OR IFNULL(r.`ic_qs`, '') <> ''))
   AND NOT EXISTS (SELECT 1 FROM `response_result_tb` r WHERE r.`shipment_map_id` = m.`map_id` AND (
          IFNULL(r.`mtb_detected`, '') <> ''
          OR IFNULL(r.`rif_resistance`, '') <> ''
          OR IFNULL(r.`probe_a`, 0) <> 0
          OR IFNULL(r.`probe_b`, 0) <> 0
          OR IFNULL(r.`probe_c`, 0) <> 0
          OR IFNULL(r.`probe_d`, 0) <> 0
          OR IFNULL(r.`probe_e`, 0) <> 0
          OR IFNULL(r.`spc_xpert`, 0) <> 0
          OR IFNULL(r.`spc_xpert_ultra`, 0) <> 0
          OR IFNULL(r.`is1081_is6110`, 0) <> 0
          OR IFNULL(r.`rpo_b1`, 0) <> 0
          OR IFNULL(r.`rpo_b2`, 0) <> 0
          OR IFNULL(r.`rpo_b3`, 0) <> 0
          OR IFNULL(r.`rpo_b4`, 0) <> 0
          OR IFNULL(r.`error_code`, '') <> ''
          OR r.`response_attributes` IS NOT NULL))
   AND NOT EXISTS (SELECT 1 FROM `response_result_generic_test` r WHERE r.`shipment_map_id` = m.`map_id` AND (
          IFNULL(r.`reported_result`, '') <> ''
          OR IFNULL(r.`result_1`, '') <> ''
          OR IFNULL(r.`result_2`, '') <> ''
          OR IFNULL(r.`result_3`, '') <> ''
          OR IFNULL(r.`error_code`, '') <> ''
          OR IFNULL(r.`is_result_invalid`, '') NOT IN ('', 'no')))
   AND NOT EXISTS (SELECT 1 FROM `response_result_covid19` r WHERE r.`shipment_map_id` = m.`map_id` AND (
          IFNULL(r.`reported_result`, '') <> ''
          OR IFNULL(r.`test_result_1`, '') <> ''
          OR IFNULL(r.`test_result_2`, '') <> ''
          OR IFNULL(r.`test_result_3`, '') <> ''))
   AND NOT EXISTS (SELECT 1 FROM `response_result_recency` r WHERE r.`shipment_map_id` = m.`map_id` AND (
          IFNULL(r.`reported_result`, '') <> ''
          OR IFNULL(r.`control_line`, '') <> ''
          OR IFNULL(r.`diagnosis_line`, '') <> ''
          OR IFNULL(r.`longterm_line`, '') <> ''))
   -- Covid-19 CT readings are kept per lab in their own table: any row keeps the lab.
   AND NOT EXISTS (SELECT 1 FROM `covid19_identified_genes` g WHERE g.`map_id` = m.`map_id`)
   -- DBS is a removed scheme: any row at all keeps the lab as it is.
   AND NOT EXISTS (SELECT 1 FROM `response_result_dbs` r WHERE r.`shipment_map_id` = m.`map_id`);
