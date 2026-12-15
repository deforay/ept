<?php

declare(strict_types=1);

// Checks that a lab excluded by the shared non-responder rule keeps no findings
// or documentation points from an earlier evaluation, whatever its manual
// override, and that a lab that responded on time keeps its findings. The rule is
// used by every scheme except DTS. Also runs the real VL and Recency evaluators.
// Runs on an in-memory SQLite database, so it needs no server.
// Run: php tests/exclude-non-responder.php

require_once __DIR__ . '/lib/sqlite-app.php';

$pdo->exec('CREATE TABLE shipment (shipment_id INTEGER, max_score, average_score, status TEXT, last_heartbeat)');
$pdo->exec('CREATE TABLE r_possibleresult (id INTEGER, scheme_id TEXT, result_code TEXT, sort_order INTEGER, display_context TEXT, scheme_sub_group TEXT)');
$pdo->exec('CREATE TABLE r_results (result_id INTEGER, result_name TEXT)');
$pdo->exec('CREATE TABLE reference_result_recency (shipment_id INTEGER, sample_id INTEGER, sample_label TEXT, reference_result INTEGER, control INTEGER, sample_score INTEGER)');
$pdo->exec('CREATE TABLE response_result_recency (shipment_map_id INTEGER, sample_id INTEGER, reported_result INTEGER, control_line TEXT, diagnosis_line TEXT, longterm_line TEXT, calculated_score TEXT)');
$pdo->exec('CREATE TABLE scheme_config (scheme_config_name TEXT PRIMARY KEY, scheme_config_value TEXT)');
$pdo->exec('CREATE TABLE reference_vl_calculation (shipment_id INTEGER, sample_id INTEGER, vl_assay INTEGER)');
$pdo->exec('CREATE TABLE reference_result_vl (shipment_id INTEGER, sample_id INTEGER, sample_label TEXT)');
$pdo->exec('CREATE TABLE r_vl_assay (id INTEGER, name TEXT)');
$pdo->exec('CREATE TABLE shipment_participant_map (map_id INTEGER, shipment_id INTEGER, participant_id INTEGER, shipment_receipt_date TEXT, shipment_test_date TEXT,
    attributes TEXT, shipment_score, documentation_score, final_result INTEGER,
    failure_reason TEXT, manual_override TEXT, response_status TEXT, is_response_late TEXT, is_pt_test_not_performed TEXT,
    is_followup TEXT, is_excluded TEXT)');
$db->insert('shipment', ['shipment_id' => 1]);
$db->insert('r_possibleresult', ['id' => 1, 'scheme_id' => 'recency', 'result_code' => 'R', 'sort_order' => 1]);
foreach ([1 => 'Pass', 2 => 'Fail', 3 => 'Excluded'] as $resultId => $name) {
    $db->insert('r_results', ['result_id' => $resultId, 'result_name' => $name]);
}
$db->insert('reference_result_recency', ['shipment_id' => 1, 'sample_id' => 1, 'sample_label' => 'S1', 'reference_result' => 1, 'control' => 0, 'sample_score' => 10]);

const LAB = 10;
const OTHER_LAB = 11;
const FINDINGS = '[{"warning":"Wrong result","correctiveAction":"Retrain"}]';
const EXCLUDED = '[{"warning":"Excluded from Evaluation"}]';
const LATE = '[{"warning":"Response was submitted after the last response date."}]';

/** Two failed responses, each with the findings and documentation points of an earlier evaluation. */
function reset_responses(string $override): void
{
    global $db;
    $db->delete('shipment_participant_map');
    foreach ([LAB, OTHER_LAB] as $mapId) {
        $db->insert('shipment_participant_map', [
            'map_id' => $mapId, 'shipment_id' => 1, 'participant_id' => $mapId, 'shipment_score' => 40, 'documentation_score' => 5,
            'shipment_receipt_date' => '2026-01-05', 'shipment_test_date' => '2026-01-07', 'attributes' => '{"sample_rehydration_date":"2026-01-06"}', 'final_result' => 2,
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
        check(is_numeric($row['documentation_score']) && (float) $row['documentation_score'] === 0.0, "$label (override $override) keeps no documentation points");
        $late = $label === 'a late response';
        check($row['is_response_late'] === ($late ? 'yes' : 'no'), "$label (override $override) is flagged late only when it was late");
        check($row['response_status'] === ($late ? 'late' : $shipment['response_status']), "$label (override $override) gets the late status only when it was late");
        check($row['failure_reason'] === null, "$label (override $override) keeps no findings");
        check(saved(OTHER_LAB)['failure_reason'] === FINDINGS, "$label leaves another response's findings");
        check((float) saved(OTHER_LAB)['documentation_score'] === 5.0, "$label leaves another response's documentation points");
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
    check((float) $row['shipment_score'] === 40.0 && (float) $row['documentation_score'] === 5.0, "an on-time response $label keeps its scores");
}

// The VL evaluator goes on to the next lab as soon as the rule excludes one, so
// nothing after the rule writes the excluded lab's findings.
foreach (['no', 'yes'] as $override) {
    reset_responses($override);
    $db->update('shipment_participant_map', ['response_status' => 'draft'], ['map_id = ?' => LAB]);
    $rows = [array_merge(saved(LAB), $onTime, ['shipment_attributes' => '{}', 'attributes' => '{}'])];
    $returned = (new Application_Model_Vl())->evaluate($rows, 1, false);
    $row = saved(LAB);
    check((int) $row['final_result'] === 3 && $row['is_excluded'] === 'yes', "VL saves a draft response (override $override) as excluded");
    check($row['failure_reason'] === null, "VL keeps no findings for a draft response (override $override)");
    check(array_key_exists('failure_reason', $returned[0]) && $returned[0]['failure_reason'] === null, "VL returns no findings for a draft response (override $override)");
    check(is_numeric($returned[0]['documentation_score']) && (float) $returned[0]['documentation_score'] === 0.0, "VL returns no documentation points for a draft response (override $override)");
    check((int) $returned[0]['final_result'] === 3 && $returned[0]['is_excluded'] === 'yes' && is_numeric($returned[0]['shipment_score']) && (float) $returned[0]['shipment_score'] === 0.0, "VL returns a draft response (override $override) as excluded with no score");
    check(saved(OTHER_LAB)['failure_reason'] === FINDINGS && (float) saved(OTHER_LAB)['documentation_score'] === 5.0, "VL leaves another response's findings and documentation points (override $override)");
}

// Recency scores the documentation of every on-time response, the excluded ones
// included. An excluded draft with a receipt date and a rehydration date keeps
// none of those points. A lab that responded earns them, which shows the fixture
// scores documentation.
foreach (['no', 'yes'] as $override) {
    reset_responses($override);
    $db->update('shipment_participant_map', ['response_status' => 'draft'], ['map_id = ?' => LAB]);
    // The lab that responded starts with no points, so the points it ends with are new.
    $db->update('shipment_participant_map', ['documentation_score' => 0], ['map_id = ?' => OTHER_LAB]);
    $rows = [];
    foreach ([LAB, OTHER_LAB] as $mapId) {
        $rows[] = array_merge(saved($mapId), $onTime, ['shipment_attributes' => '{"sampleType":"dried"}']);
    }
    $returned = (new Application_Model_Recency($db))->evaluate($rows, 1);
    $row = saved(LAB);
    check((int) $row['final_result'] === 3 && $row['is_excluded'] === 'yes', "Recency saves a draft response (override $override) as excluded");
    check(is_numeric($row['documentation_score']) && (float) $row['documentation_score'] === 0.0, "Recency saves no documentation points for a draft response (override $override)");
    check(is_numeric($returned[0]['documentation_score']) && (float) $returned[0]['documentation_score'] === 0.0, "Recency returns no documentation points for a draft response (override $override)");
    check((int) $returned[0]['final_result'] === 3 && $returned[0]['is_excluded'] === 'yes' && (float) $returned[0]['shipment_score'] === 0.0, "Recency returns a draft response (override $override) as excluded with no score");
    check($returned[0]['failure_reason'] === EXCLUDED, "Recency returns only the exclusion warning for a draft response (override $override)");
    if ($override === 'no') {
        check($row['failure_reason'] === EXCLUDED, 'Recency saves only the exclusion warning for a draft response, not its scoring findings');
        check((float) saved(OTHER_LAB)['documentation_score'] > 0, 'Recency gives documentation points to a response that came');
    }
}

// A late Recency response is not scored. The saved row and the returned row both
// show it as excluded, with the late warning as a list like every other finding.
// A late Recency response is not scored. The returned row shows what was saved,
// and the late warning is a list like every other finding.
$fields = ['final_result', 'is_excluded', 'shipment_score', 'documentation_score', 'failure_reason', 'response_status', 'is_response_late'];
foreach ([['no', 'off'], ['yes', 'off'], ['no', 'on'], ['yes', 'on']] as [$override, $switch]) {
    reset_responses($override);
    $late = ['shipment_test_report_date' => '2026-01-25 09:00:00', 'response_deadline' => '2026-01-20', 'response_switch' => $switch];
    $returned = (new Application_Model_Recency($db))->evaluate([array_merge(saved(LAB), $late, ['shipment_attributes' => '{"sampleType":"dried"}'])], 1);
    $row = saved(LAB);
    $label = "a late Recency response (override $override, window $switch)";
    check($row['failure_reason'] === LATE, "$label saves the late warning as a list");
    check(array_intersect_key($returned[0], array_flip($fields)) == array_intersect_key($row, array_flip($fields)), "$label is returned as it is saved");
    if ($switch === 'off') {
        check((int) $row['final_result'] === 3 && $row['is_excluded'] === 'yes' && $row['response_status'] === 'late' && $row['is_response_late'] === 'yes', "$label is saved as excluded and late");
        check((float) $row['shipment_score'] === 0.0 && (float) $row['documentation_score'] === 0.0, "$label is saved with no score");
    }
}

// A draft reported after the deadline stays a draft. Once the deadline is extended,
// evaluating it again still excludes it, with no score.
reset_responses('no');
$db->update('shipment_participant_map', ['response_status' => 'draft'], ['map_id = ?' => LAB]);
foreach (['2026-01-20', '2026-01-30'] as $deadline) {
    $rows = [array_merge(saved(LAB), ['shipment_test_report_date' => '2026-01-25 09:00:00', 'response_deadline' => $deadline, 'shipment_attributes' => '{"sampleType":"dried"}'])];
    (new Application_Model_Recency($db))->evaluate($rows, 1);
    $row = saved(LAB);
    check($row['response_status'] === 'draft', "a Recency draft reported after the $deadline deadline stays a draft");
    check((int) $row['final_result'] === 3 && $row['is_excluded'] === 'yes' && (float) $row['shipment_score'] === 0.0 && (float) $row['documentation_score'] === 0.0, "a Recency draft reported after the $deadline deadline is excluded with no score");
}

finish('exclude-non-responder');
