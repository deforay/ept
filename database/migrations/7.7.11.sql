-- Migration for version 7.7.11
-- Thanaseelan - Dec 2026
UPDATE `system_config` SET `value` = '7.7.11' WHERE `config` = 'app_version';

-- Before this version, re-evaluating a DTS shipment rebuilt the corrective actions of
-- every response, passing manual overrides included. Re-evaluation now leaves overridden
-- responses alone, so remove the rows those passing overrides still have.
DELETE `m` FROM `dts_shipment_corrective_action_map` AS `m`
JOIN `shipment_participant_map` AS `sp` ON `sp`.`map_id` = `m`.`shipment_map_id`
WHERE `sp`.`manual_override` = 'yes' AND `sp`.`final_result` = 1;
