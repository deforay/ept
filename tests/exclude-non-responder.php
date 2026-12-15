<?php

declare(strict_types=1);

// Checks that a lab excluded by the shared non-responder rule keeps no findings
// from an earlier evaluation, whatever its manual override, and that a lab that
// responded on time keeps its findings. The rule is used by every scheme except
// DTS. Also runs the real VL evaluator, which goes straight on to the next lab
// once the rule excludes one.
// Runs on an in-memory SQLite database, so it needs no server.
// Run: php tests/exclude-non-responder.php

require_once __DIR__ . '/lib/sqlite-app.php';

$pdo->exec('CREATE TABLE shipment (shipment_id INTEGER, max_score, status TEXT, last_heartbeat)');
$pdo->exec('CREATE TABLE scheme_config (scheme_config_name TEXT PRIMARY KEY, scheme_config_value TEXT)');
$pdo->exec('CREATE TABLE reference_vl_calculation (shipment_id INTEGER, sample_id INTEGER, vl_assay INTEGER)');
$pdo->exec('CREATE TABLE reference_result_vl (shipment_id INTEGER, sample_id INTEGER, sample_label TEXT)');
$pdo->exec('CREATE TABLE r_vl_assay (id INTEGER, name TEXT)');
$pdo->exec('CREATE TABLE shipment_participant_map (map_id INTEGER, shipment_id INTEGER, shipment_score, final_result INTEGER,
    failure_reason TEXT, manual_override TEXT, response_status TEXT, is_response_late TEXT, is_pt_test_not_performed TEXT,
    is_followup TEXT, is_excluded TEXT)');
$db->insert('shipment', ['shipment_id' => 1]);

const LAB = 10;
const OTHER_LAB = 11;
const FINDINGS = '[{"warning":"Wrong result","correctiveAction":"Retrain"}]';

/** Two failed responses, each with the findings of an earlier evaluation. */
function reset_responses(string $override): void
{
    global $db;
    $db->delete('shipment_participant_map');
    foreach ([LAB, OTHER_LAB] as $mapId) {
        $db->insert('shipment_participant_map', [
            'map_id' => $mapId, 'shipment_id' => 1, 'shipment_score' => 40, 'final_result' => 2,
            'failure_reason' => FINDINGS, 'manual_override' => $override, 'response_status' => 'responded',
            'is_response_late' => 'no', 'is_pt_test_not_performed' => 'no', 'is_excluded' => 'no',
        ]);
    }
}

function saved(int $mapId): array
{
    global $db;
    return $db->fetchRow('SELECT * FROM shipment_participant_map WHERE map_id = ?', [$mapId]);
}

$onTime = ['shipment_test_report_date' => '2026-01-10 09:00:00', 'response_deadline' => '2026-01-20'];
$cases = [
    'a response that never came' => [['response_status' => 'noresponse'] + $onTime, null],
    'a draft response' => [['response_status' => 'draft'] + $onTime, null],
    'a response with no status' => [['response_status' => ''] + $onTime, null],
    'a not-tested response' => [['response_status' => 'nottested', 'is_pt_test_not_performed' => 'yes'] + $onTime, null],
    'a response with no results' => [['response_status' => 'responded'] + $onTime, []],
    'a late response' => [['response_status' => 'responded', 'shipment_test_report_date' => '2026-01-25 09:00:00', 'response_deadline' => '2026-01-20'], null],
];
foreach ($cases as $label => [$fields, $results]) {
    foreach (['no', 'yes'] as $override) {
        reset_responses($override);
        $shipment = $fields + ['map_id' => LAB, 'manual_override' => $override, 'is_pt_test_not_performed' => 'no'];
        // The saved row starts with the case's own status, as evaluation finds it.
        $db->update('shipment_participant_map', [
            'response_status' => $shipment['response_status'], 'is_pt_test_not_performed' => $shipment['is_pt_test_not_performed'],
        ], ['map_id = ?' => LAB]);
        check(Application_Service_Evaluation::excludeNonResponder($db, $shipment, $results), "$label (override $override) is excluded");
        $row = saved(LAB);
        check((int) $row['final_result'] === 3 && is_numeric($row['shipment_score']) && (float) $row['shipment_score'] === 0.0 && $row['is_excluded'] === 'yes', "$label (override $override) is saved as excluded with no score");
        $late = $label === 'a late response';
        check($row['is_response_late'] === ($late ? 'yes' : 'no'), "$label (override $override) is flagged late only when it was late");
        check($row['response_status'] === ($late ? 'late' : $shipment['response_status']), "$label (override $override) gets the late status only when it was late");
        check($row['failure_reason'] === null, "$label (override $override) keeps no findings");
        check(saved(OTHER_LAB)['failure_reason'] === FINDINGS, "$label leaves another response's findings");
    }
}

// A response submitted on time is not excluded and keeps its findings until its
// scheme evaluates it.
// Some schemes, such as VL, call the rule before they fetch the results.
foreach (['with its results' => [['sample_id' => 1]], 'whose results are not fetched yet' => null] as $label => $results) {
    reset_responses('no');
    $shipment = ['map_id' => LAB, 'manual_override' => 'no', 'is_pt_test_not_performed' => 'no', 'response_status' => 'responded'] + $onTime;
    check(!Application_Service_Evaluation::excludeNonResponder($db, $shipment, $results), "an on-time response $label is not excluded");
    $row = saved(LAB);
    check($row['failure_reason'] === FINDINGS && $row['is_excluded'] === 'no' && (int) $row['final_result'] === 2, "an on-time response $label keeps its findings and result");
}

// The VL evaluator goes on to the next lab as soon as the rule excludes one, so
// nothing after the rule writes the excluded lab's findings.
foreach (['no', 'yes'] as $override) {
    reset_responses($override);
    $db->update('shipment_participant_map', ['response_status' => 'draft'], ['map_id = ?' => LAB]);
    $rows = [array_merge(saved(LAB), $onTime, ['shipment_attributes' => '{}', 'attributes' => '{}'])];
    (new Application_Model_Vl())->evaluate($rows, 1, false);
    $row = saved(LAB);
    check((int) $row['final_result'] === 3 && $row['is_excluded'] === 'yes', "VL saves a draft response (override $override) as excluded");
    check($row['failure_reason'] === null, "VL keeps no findings for a draft response (override $override)");
    check(saved(OTHER_LAB)['failure_reason'] === FINDINGS, "VL leaves another response's findings (override $override)");
}

finish('exclude-non-responder');
