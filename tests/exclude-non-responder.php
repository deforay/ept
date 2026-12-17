<?php

declare(strict_types=1);

// Checks that a lab excluded by the shared non-responder rule keeps no findings
// or documentation points from an earlier evaluation, whatever its manual
// override, and that a lab that responded on time keeps its findings. The rule is
// used by every scheme except DTS. Also runs the real VL and Recency evaluators.
// Runs on an in-memory SQLite database, so it needs no server.
// Run: php tests/exclude-non-responder.php

require_once __DIR__ . '/lib/sqlite-app.php';

$pdo->exec('CREATE TABLE shipment (shipment_id INTEGER, max_score, average_score, status TEXT, last_heartbeat, cancelled_at TEXT)');
$pdo->exec('CREATE TABLE r_possibleresult (id INTEGER, scheme_id TEXT, result_code TEXT, sort_order INTEGER, display_context TEXT, scheme_sub_group TEXT)');
$pdo->exec('CREATE TABLE r_results (result_id INTEGER, result_name TEXT)');
$pdo->exec('CREATE TABLE reference_result_recency (shipment_id INTEGER, sample_id INTEGER, sample_label TEXT, reference_result INTEGER, control INTEGER, sample_score INTEGER)');
$pdo->exec('CREATE TABLE response_result_recency (shipment_map_id INTEGER, sample_id INTEGER, reported_result INTEGER, control_line TEXT, diagnosis_line TEXT, longterm_line TEXT, calculated_score TEXT)');
$pdo->exec('CREATE TABLE scheme_config (scheme_config_name TEXT PRIMARY KEY, scheme_config_value TEXT)');
$pdo->exec('CREATE TABLE reference_vl_calculation (shipment_id INTEGER, sample_id INTEGER, vl_assay INTEGER, no_of_responses INTEGER, use_range TEXT,
    q1, q3, quartile_low, quartile_high, low_limit, high_limit, mean, median, sd, standard_uncertainty, is_uncertainty_acceptable)');
$pdo->exec('CREATE TABLE reference_result_vl (shipment_id INTEGER, sample_id INTEGER, sample_label TEXT, control INTEGER, sample_score INTEGER, mandatory INTEGER)');
$pdo->exec('CREATE TABLE response_result_vl (shipment_map_id INTEGER, sample_id INTEGER, reported_viral_load, is_tnd TEXT, created_on TEXT,
    is_result_invalid TEXT, error_code TEXT, module_number TEXT, comment TEXT, z_score, calculated_score TEXT)');
$pdo->exec('CREATE TABLE participant (participant_id INTEGER, unique_identifier TEXT)');
$pdo->exec('CREATE TABLE r_vl_assay (id INTEGER, name TEXT)');
$pdo->exec('CREATE TABLE shipment_participant_map (map_id INTEGER, shipment_id INTEGER, participant_id INTEGER, shipment_receipt_date TEXT, shipment_test_date TEXT,
    attributes TEXT, shipment_score, documentation_score, final_result INTEGER,
    failure_reason TEXT, manual_override TEXT, response_status TEXT, is_response_late TEXT, is_pt_test_not_performed TEXT,
    is_followup TEXT, is_excluded TEXT, late_submit_status INTEGER)');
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

// VL decides lateness with the shared rule. A late response is excluded and marked
// late. With the response window switched on, it is accepted and scored like an
// on-time one, with no late warning. A late submission that an admin has not
// approved is excluded whatever the switch, and keeps its status for the admin's
// decision. The fixture has one sample, reported inside its range, so a scored
// response passes with full marks.
$db->insert('participant', ['participant_id' => LAB, 'unique_identifier' => 'LAB10']);
$db->insert('r_vl_assay', ['id' => 1, 'name' => 'Assay']);
$db->insert('reference_result_vl', ['shipment_id' => 1, 'sample_id' => 1, 'sample_label' => 'S1', 'control' => 0, 'sample_score' => 20, 'mandatory' => 1]);
$db->insert('reference_vl_calculation', ['shipment_id' => 1, 'sample_id' => 1, 'vl_assay' => 1, 'no_of_responses' => 10, 'use_range' => 'calculated', 'low_limit' => 2, 'high_limit' => 4]);
$db->insert('response_result_vl', ['shipment_map_id' => LAB, 'sample_id' => 1, 'reported_viral_load' => 3]);
$late = ['shipment_test_report_date' => '2026-01-25 09:00:00', 'response_deadline' => '2026-01-20'];

/** Evaluates the lab's VL response, late, with the response window as given. */
function evaluate_vl(string $switch, array $late): array
{
    global $db;
    (new Application_Model_Vl())->evaluate([array_merge(saved(LAB), $late, ['response_switch' => $switch, 'shipment_attributes' => '{}'])], 1, false);
    return saved(LAB);
}

$vlCases = [
    ['responded', 'off', false], ['responded', 'on', true],
    ['late_submitted', 'on', false], ['late_rejected', 'on', false], ['late_submitted', 'off', false],
    // A late submission that an older evaluation overwrote with 'late'.
    ['late', 'on', false, 1], ['late', 'off', false, 1],
];
foreach ($vlCases as $case) {
    [$status, $switch, $scored] = $case;
    $lateSubmit = $case[3] ?? 0;
    reset_responses('no');
    $db->update('shipment_participant_map', ['response_status' => $status, 'attributes' => '{"vl_assay":1}', 'is_response_late' => 'yes', 'late_submit_status' => $lateSubmit], ['map_id = ?' => LAB]);
    $row = evaluate_vl($switch, $late);
    $label = 'a late VL response (' . ($lateSubmit ? 'flagged ' : '') . "$status, window $switch)";
    if ($scored) {
        check($row['is_excluded'] === 'no' && (int) $row['final_result'] === 1 && (float) $row['shipment_score'] === 100.0, "$label is scored as a pass with full marks");
        check($row['response_status'] === 'responded' && $row['is_response_late'] === 'no', "$label is saved as an accepted response, no longer flagged late");
        check(!str_contains((string) $row['failure_reason'], 'after the last response date'), "$label gets no late warning");
    } else {
        check($row['is_excluded'] === 'yes' && (int) $row['final_result'] === 3, "$label is excluded");
        check($row['is_response_late'] === 'yes', "$label is flagged late");
        check($row['response_status'] === ($status === 'responded' ? 'late' : $status), "$label keeps the status an admin can act on");
    }
}
// Evaluating an overwritten late submission twice with the window on never
// scores it, because nothing approved it.
reset_responses('no');
$db->update('shipment_participant_map', ['response_status' => 'late', 'attributes' => '{"vl_assay":1}', 'is_response_late' => 'yes', 'late_submit_status' => 1], ['map_id = ?' => LAB]);
evaluate_vl('on', $late);
$row = evaluate_vl('on', $late);
check($row['response_status'] === 'late' && (int) $row['final_result'] === 3 && $row['is_excluded'] === 'yes', 'an overwritten late VL submission stays excluded when evaluated twice with the window on');

// A late submission waits for the admin, who approves it. Evaluating again scores
// it and clears the late flag, with the response window on or off.
reset_responses('no');
$db->update('shipment_participant_map', ['response_status' => 'late_submitted', 'attributes' => '{"vl_assay":1}'], ['map_id = ?' => LAB]);
$row = evaluate_vl('off', $late);
check($row['response_status'] === 'late_submitted' && $row['is_response_late'] === 'yes' && (int) $row['final_result'] === 3, 'a pending late VL submission is excluded and keeps its status');
// Saved as 'responded' without an approval, as an edit or a resubmission saves it,
// it still waits for a decision and is never scored.
$db->update('shipment_participant_map', ['response_status' => 'responded', 'late_submit_status' => Application_Service_Evaluation::LATE_SUBMIT_FLAGGED], ['map_id = ?' => LAB]);
foreach (['on', 'off'] as $switch) {
    $row = evaluate_vl($switch, $late);
    check((int) $row['final_result'] === 3 && $row['is_excluded'] === 'yes', "an unapproved late VL submission saved as responded is excluded, with the window $switch");
    $db->update('shipment_participant_map', ['response_status' => 'responded'], ['map_id = ?' => LAB]);
}
$db->update('shipment_participant_map', ['response_status' => 'responded', 'late_submit_status' => Application_Service_Evaluation::LATE_SUBMIT_APPROVED], ['map_id = ?' => LAB]);
foreach (['on', 'off'] as $switch) {
    $row = evaluate_vl($switch, $late);
    check((int) $row['final_result'] === 1 && $row['is_excluded'] === 'no' && $row['is_response_late'] === 'no', "an approved late VL submission is scored and no longer flagged late, with the window $switch");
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
    check($returned[0]['failure_reason'] === $row['failure_reason'], "Recency returns the findings it saved for a draft response (override $override)");
    if ($override === 'no') {
        check($row['failure_reason'] === EXCLUDED, 'Recency saves only the exclusion warning for a draft response, not its scoring findings');
        check((float) saved(OTHER_LAB)['documentation_score'] > 0, 'Recency gives documentation points to a response that came');
    }
}

// A late Recency response is not scored. The returned row shows what was saved,
// and the late warning is a list like every other finding. With the response
// window switched on, the response is accepted and scored like an on-time one.
$fields = ['final_result', 'is_excluded', 'shipment_score', 'documentation_score', 'failure_reason', 'response_status', 'is_response_late'];
foreach ([['no', 'off'], ['yes', 'off'], ['no', 'on'], ['yes', 'on']] as [$override, $switch]) {
    reset_responses($override);
    $late = ['shipment_test_report_date' => '2026-01-25 09:00:00', 'response_deadline' => '2026-01-20', 'response_switch' => $switch];
    $returned = (new Application_Model_Recency($db))->evaluate([array_merge(saved(LAB), $late, ['shipment_attributes' => '{"sampleType":"dried"}'])], 1);
    $row = saved(LAB);
    $label = "a late Recency response (override $override, window $switch)";
    if ($switch === 'off') {
        check($row['failure_reason'] === LATE, "$label saves the late warning as a list");
        check(array_intersect_key($returned[0], array_flip($fields)) == array_intersect_key($row, array_flip($fields)), "$label is returned as it is saved");
        check((int) $row['final_result'] === 3 && $row['is_excluded'] === 'yes' && $row['response_status'] === 'late' && $row['is_response_late'] === 'yes', "$label is saved as excluded and late");
        check((float) $row['shipment_score'] === 0.0 && (float) $row['documentation_score'] === 0.0, "$label is saved with no score");
        continue;
    }
    check($row['is_excluded'] === 'no' && $row['response_status'] === 'responded' && $row['is_response_late'] === 'no', "$label is saved as an accepted response");
    check($returned[0]['is_excluded'] === 'no' && (int) $returned[0]['final_result'] === 2, "$label is returned as scored");
    check(!str_contains((string) $returned[0]['failure_reason'], 'after the last response date'), "$label gets no late warning");
    if ($override === 'no') {
        // The fixture's answer is wrong, so scoring fails it, with the documentation points it earned.
        check((int) $row['final_result'] === 2 && (float) $row['documentation_score'] === 8.0, "$label is saved with the score it earned");
    } else {
        check((int) $row['final_result'] === 2 && (float) $row['shipment_score'] === 40.0 && (float) $row['documentation_score'] === 5.0, "$label keeps the scores saved with its override");
    }
}

// An approved late Recency submission, flagged late by an earlier evaluation, is
// scored with the response window off and is no longer flagged late. Recency does
// not save the late flag itself, so the shared rule clears it. The fixture's answer
// is wrong, so scoring fails it, with the documentation points it earned.
reset_responses('no');
$db->update('shipment_participant_map', ['is_response_late' => 'yes', 'late_submit_status' => Application_Service_Evaluation::LATE_SUBMIT_APPROVED], ['map_id = ?' => LAB]);
$late = ['shipment_test_report_date' => '2026-01-25 09:00:00', 'response_deadline' => '2026-01-20', 'response_switch' => 'off'];
(new Application_Model_Recency($db))->evaluate([array_merge(saved(LAB), $late, ['shipment_attributes' => '{"sampleType":"dried"}'])], 1);
$row = saved(LAB);
check($row['is_excluded'] === 'no' && $row['response_status'] === 'responded' && $row['is_response_late'] === 'no', 'an approved late Recency submission is scored and no longer flagged late');
check((int) $row['final_result'] === 2 && (float) $row['documentation_score'] === 8.0, 'an approved late Recency submission gets the result and points it earned');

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

// The participant performance figures in reports count passes and fails among the
// responses evaluation scored and accepted. An approved late submission counts. A
// pending or rejected one does not, and neither does an undated row that an older
// evaluation marked late and scored.
$pdo->sqliteCreateFunction('DATE_FORMAT', static fn ($date, $format) => (string) $date, 2);
$pdo->exec('CREATE TABLE scheme_list (scheme_id TEXT)');
$db->insert('scheme_list', ['scheme_id' => 'vl']);
foreach (['scheme_type TEXT', 'shipment_date TEXT', 'response_deadline TEXT', 'response_switch TEXT'] as $column) {
    $pdo->exec("ALTER TABLE shipment ADD COLUMN $column");
}
$pdo->exec('ALTER TABLE shipment_participant_map ADD COLUMN shipment_test_report_date TEXT');
$db->update('shipment', ['scheme_type' => 'vl', 'shipment_date' => '2026-01-01', 'response_deadline' => '2026-01-20', 'response_switch' => 'off'], ['shipment_id = ?' => 1]);
$db->delete('shipment_participant_map');
// Each row that must not count carries a stale pass or fail, so only one filter
// keeps it out: the exclusion, the late-submission status or not testing. Passes
// and fails count among the valid responses, so the pass rate stays at most 100%.
$labs = [
    'on time, passed' => ['responded', '2026-01-10 09:00:00', 0, 1, 'no'],
    'approved late, passed' => ['responded', '2026-01-25 09:00:00', 2, 1, 'no'],
    'on time, failed' => ['responded', '2026-01-12 09:00:00', 0, 2, 'no'],
    'on time, excluded with a stale pass' => ['responded', '2026-01-10 09:00:00', 0, 1, 'yes'],
    'on time, excluded with a stale fail' => ['responded', '2026-01-10 09:00:00', 0, 2, 'yes'],
    'pending late with a stale pass' => ['late_submitted', '2026-01-25 09:00:00', 1, 1, 'no'],
    'rejected late with a stale fail' => ['late_rejected', '2026-01-25 09:00:00', 1, 2, 'no'],
    'overwritten late with a stale pass' => ['late', '2026-01-25 09:00:00', 1, 1, 'no'],
    'unapproved late saved as responded, with a stale pass' => ['responded', '2026-01-25 09:00:00', 1, 1, 'no'],
    'could not test with a stale pass' => ['responded', '2026-01-10 09:00:00', 0, 1, 'no', 'yes'],
    'undated, marked late and failed' => ['late', null, 0, 2, 'no'],
];
$mapId = 100;
foreach ($labs as $lab) {
    [$status, $date, $lateSubmit, $result, $excluded] = $lab;
    $db->insert('shipment_participant_map', [
        'map_id' => $mapId++, 'shipment_id' => 1, 'response_status' => $status, 'shipment_test_report_date' => $date,
        'late_submit_status' => $lateSubmit, 'final_result' => $result, 'is_excluded' => $excluded,
        'shipment_score' => 0, 'documentation_score' => 0, 'is_pt_test_not_performed' => $lab[5] ?? 'no',
    ]);
}
$performance = (new Application_Service_Reports())->getParticipantPerformanceReportByShipmentId(1);
$shipmentsSource = (string) file_get_contents(__DIR__ . '/../application/services/Shipments.php');
foreach (["'valid_responses' => new Zend_Db_Expr('SUM(' . Application_Service_Reports::sqlValidResponse() . ')')",
    "'number_passed' => new Zend_Db_Expr('SUM(sp.final_result = 1 AND ' . Application_Service_Reports::sqlValidResponse() . ')')",
    "'number_failed' => new Zend_Db_Expr('SUM(sp.final_result = 2 AND ' . Application_Service_Reports::sqlValidResponse() . ')')"] as $expression) {
    check(str_contains($shipmentsSource, $expression), "the shipment report counts use the valid-response rule: $expression");
}
check((int) $performance['valid_responses'] === 4, 'report counts four valid responses');
check((int) $performance['number_passed'] === 2, 'report counts the on-time and the approved late pass');
check((int) $performance['number_failed'] === 2, 'report counts the on-time fail and the undated fail as evaluation saved them');
check(round($performance['number_passed'] / $performance['valid_responses'], 2) * 100 == 50, 'report pass rate is 50%');

// An admin edit never decides a late submission. One that waits for a decision or
// was rejected keeps its status, and only the approval action makes it count. An
// approved one, or an ordinary response, saves as the edit says.
Zend_Session::$_unitTestEnabled = true;
$adminSession = new Zend_Session_Namespace('administrators');
$adminSession->admin_id = 1;
$capture = new ReflectionMethod('Application_Service_Shipments', 'lateSubmissionCapture');
$editCases = [
    ['late_submitted', 1, 'responded', 'late_submitted'],
    ['late_rejected', 1, 'responded', 'late_rejected'],
    ['late', 1, 'responded', 'late'],
    ['late_rejected', 1, 'nottested', 'nottested'],
    ['nottested', 1, 'responded', 'responded'],
    ['responded', 1, 'responded', 'responded'],
    ['responded', 2, 'responded', 'responded'],
    ['late', 0, 'responded', 'responded'],
];
$lateDates = ['shipment_test_report_date' => '2026-01-25 09:00:00', 'response_deadline' => '2026-01-20', 'response_switch' => 'on'];
foreach ($editCases as [$before, $lateSubmit, $edited, $saved]) {
    $db->update('shipment_participant_map', ['response_status' => $before, 'late_submit_status' => $lateSubmit], ['map_id = ?' => 100]);
    $result = $capture->invoke(null, ['reqAccessFrom' => 'admin', 'smid' => 100], $edited);
    $label = "an admin edit saving $before (flag $lateSubmit) as $edited";
    check($result['responseStatus'] === $saved && $result['columns'] === [], "$label saves $saved and keeps the flag");
    // What evaluation then reads, with the response window on: only an approval
    // makes a late submission count.
    $accepted = !Application_Service_Evaluation::isLateResponse(['response_status' => $saved, 'late_submit_status' => $lateSubmit] + $lateDates);
    check($saved === 'nottested' || $accepted === ($lateSubmit !== 1), "$label leaves it " . ($lateSubmit === 1 ? 'unapproved' : 'accepted'));
}
// Rejected, marked not tested, then put back: the response is still not approved.
$db->update('shipment_participant_map', ['response_status' => 'late_rejected', 'late_submit_status' => 1], ['map_id = ?' => 100]);
foreach (['nottested', 'responded'] as $edited) {
    $status = $capture->invoke(null, ['reqAccessFrom' => 'admin', 'smid' => 100], $edited)['responseStatus'];
    $db->update('shipment_participant_map', ['response_status' => $status], ['map_id = ?' => 100]);
}
$row = $db->fetchRow('SELECT response_status, late_submit_status FROM shipment_participant_map WHERE map_id = 100');
check(Application_Service_Evaluation::isLateResponse($row + $lateDates) && !Application_Service_Evaluation::isApprovedLateSubmission($row), 'a rejected late submission edited to not tested and back is still not approved');
$adminSession->admin_id = null;

// An admin can decide a late submission that an older evaluation overwrote, and
// the decision sets the status the evaluators read. A plain late response has no
// late submission to decide.
$pdo->exec('ALTER TABLE shipment ADD COLUMN shipment_code TEXT');
$pdo->exec('ALTER TABLE shipment_participant_map ADD COLUMN updated_by_admin');
$pdo->exec('ALTER TABLE shipment_participant_map ADD COLUMN updated_on_admin TEXT');
$pdo->exec('ALTER TABLE shipment_participant_map ADD COLUMN updated_on_user TEXT');
$evaluation = new Application_Service_Evaluation();
$decisions = ['approve' => ['responded', 2]];
foreach (['late_submitted', 'late', 'responded'] as $before) {
    foreach ($decisions as $decision => [$status, $flag]) {
        $db->update('shipment_participant_map', ['response_status' => $before, 'late_submit_status' => 1, 'final_result' => 1], ['map_id = ?' => 100]);
        $result = $evaluation->decideLateSubmission(100, $decision, 1);
        $row = $db->fetchRow('SELECT response_status, late_submit_status FROM shipment_participant_map WHERE map_id = 100');
        check($result['ok'] === true && $row['response_status'] === $status && (int) $row['late_submit_status'] === $flag, "an admin can $decision a late submission saved as $before");
    }
}
$db->update('shipment_participant_map', ['response_status' => 'late_rejected', 'late_submit_status' => 1], ['map_id = ?' => 100]);
$evaluation->decideLateSubmission(100, 'approve', 1);
check((int) $db->fetchOne('SELECT late_submit_status FROM shipment_participant_map WHERE map_id = 100') === 2, 'an admin can approve a rejected late submission');
check($evaluation->decideLateSubmission(100, 'approve', 1)['ok'] === false, 'an allowed late submission cannot be allowed again');
// A late submission is late until it is allowed, so there is nothing to reject.
$db->update('shipment_participant_map', ['response_status' => 'late_submitted', 'late_submit_status' => 1], ['map_id = ?' => 100]);
$result = $evaluation->decideLateSubmission(100, 'reject', 1);
check($result['ok'] === false && $db->fetchOne('SELECT response_status FROM shipment_participant_map WHERE map_id = 100') === 'late_submitted', 'a late submission cannot be rejected');
$db->update('shipment_participant_map', ['response_status' => 'late', 'late_submit_status' => 0], ['map_id = ?' => 100]);
check($evaluation->decideLateSubmission(100, 'approve', 1)['ok'] === false, 'a plain late response cannot be approved as a late submission');
// A decision is for the response the admin saw. A response saved again since,
// with a new submission time, is not decided.
$db->update('shipment', ['scheme_type' => 'recency'], ['shipment_id = ?' => 1]);
$db->update('shipment_participant_map', ['response_status' => 'late_submitted', 'late_submit_status' => 1, 'shipment_test_report_date' => '2026-01-25 09:00:00'], ['map_id = ?' => 100]);
$seen = Application_Service_Evaluation::lateDecisionRevision(100);
$db->update('shipment_participant_map', ['shipment_test_report_date' => '2026-01-26 10:00:00'], ['map_id = ?' => 100]);
$result = $evaluation->decideLateSubmission(100, 'approve', 1, $seen);
$row = $db->fetchRow('SELECT response_status, late_submit_status FROM shipment_participant_map WHERE map_id = 100');
check($result['ok'] === false && $row['response_status'] === 'late_submitted' && (int) $row['late_submit_status'] === 1, 'an approval for a response saved again since is refused');
// An edit that keeps the submission time still changes the revision.
$seen = Application_Service_Evaluation::lateDecisionRevision(100);
$db->update('shipment_participant_map', ['updated_on_admin' => '2026-01-27 08:00:00'], ['map_id = ?' => 100]);
check($evaluation->decideLateSubmission(100, 'approve', 1, $seen)['ok'] === false, 'an approval for a response edited since, with the same submission time, is refused');
// Two saves in the same second leave every time as it was. Changed results still
// give a new revision, whether a result is changed, added or removed.
$db->insert('response_result_recency', ['shipment_map_id' => 100, 'sample_id' => 1, 'reported_result' => 1]);
$resultEdits = [
    'changed' => fn() => $db->update('response_result_recency', ['reported_result' => 2], ['shipment_map_id = ?' => 100]),
    'added'   => fn() => $db->insert('response_result_recency', ['shipment_map_id' => 100, 'sample_id' => 2, 'reported_result' => 1]),
    'removed' => fn() => $db->delete('response_result_recency', ['shipment_map_id = ?' => 100, 'sample_id = ?' => 2]),
];
foreach ($resultEdits as $edit => $apply) {
    $db->update('shipment_participant_map', ['response_status' => 'late_submitted', 'late_submit_status' => 1], ['map_id = ?' => 100]);
    $seen = Application_Service_Evaluation::lateDecisionRevision(100);
    $apply();
    check($evaluation->decideLateSubmission(100, 'approve', 1, $seen)['ok'] === false, "an approval for a response whose results were $edit since, with no time changed, is refused");
}
$otherResults = Application_Service_Evaluation::lateDecisionRevision(100);
$db->insert('response_result_recency', ['shipment_map_id' => 101, 'sample_id' => 1, 'reported_result' => 2]);
check(Application_Service_Evaluation::lateDecisionRevision(100) === $otherResults, "another response's results do not change the revision");
$db->update('shipment_participant_map', ['response_status' => 'late_submitted', 'late_submit_status' => 1, 'final_result' => 3], ['map_id = ?' => 100]);
$seen = Application_Service_Evaluation::lateDecisionRevision(100);
$result = $evaluation->decideLateSubmission(100, 'approve', 1, $seen);
check($result['ok'] === true && (int) $db->fetchOne('SELECT late_submit_status FROM shipment_participant_map WHERE map_id = 100') === 2, 'an approval for the response on screen is saved');
check(Application_Service_Evaluation::lateDecisionRevision(100) !== $seen, 'a decision gives the response a new revision');

// A finalized shipment's results are issued: a page left open cannot decide one of
// its late submissions, and the grid offers no decision for it.
$db->update('shipment_participant_map', ['response_status' => 'late_submitted', 'late_submit_status' => 1], ['map_id = ?' => 100]);
$db->update('shipment', ['status' => 'finalized'], ['shipment_id = ?' => 1]);
$seen = Application_Service_Evaluation::lateDecisionRevision(100);
foreach (['approve'] as $decision) {
    $result = $evaluation->decideLateSubmission(100, $decision, 1, $seen);
    $row = $db->fetchRow('SELECT response_status, late_submit_status FROM shipment_participant_map WHERE map_id = 100');
    check($result['ok'] === false && $row['response_status'] === 'late_submitted' && (int) $row['late_submit_status'] === 1, "a late submission on a finalized shipment cannot be $decision" . 'd');
}
$render = new ReflectionMethod('Application_Service_Evaluation', 'renderEvaluateShipmentRow');
$gridRow = $db->fetchRow('SELECT * FROM shipment_participant_map WHERE map_id = 100') + ['scheme_type' => 'recency', 'shipment_code' => 'S1', 'unique_identifier' => 'LAB1'];
foreach (['finalized' => false, 'evaluated' => true] as $shipmentStatus => $offered) {
    $actions = implode('', array_map('strval', $render->invoke($evaluation, ['shipment_status' => $shipmentStatus] + $gridRow, true)));
    check(str_contains($actions, 'decideLateSubmission(') === $offered, "the grid " . ($offered ? 'offers' : 'offers no') . " late decision on a $shipmentStatus shipment");
}
$db->update('shipment', ['status' => null], ['shipment_id = ?' => 1]);
// The grid offers Allow only, and shows no earlier outcome for the late submission.
$cells = $render->invoke($evaluation, ['shipment_status' => 'evaluated', 'final_result' => 1] + $gridRow, true);
check(str_contains($cells[9], 'Allow Late Submission') && !str_contains($cells[9], '"reject"'), 'the grid offers Allow and no Reject for a late submission');
check(!str_contains($cells[4], 'Pass') && str_contains($cells[4], 'Not Evaluated'), 'the grid shows a late submission as not evaluated');
check(str_contains($cells[5], 'Late Submission') && !str_contains($cells[5], 'approval'), 'the grid labels a late submission without asking for approval');

// A cancelled shipment is locked for good, the same way.
$db->update('shipment', ['cancelled_at' => '2026-01-02 00:00:00'], ['shipment_id = ?' => 1]);
$seen = Application_Service_Evaluation::lateDecisionRevision(100);
foreach (['approve'] as $decision) {
    $result = $evaluation->decideLateSubmission(100, $decision, 1, $seen);
    $row = $db->fetchRow('SELECT response_status, late_submit_status FROM shipment_participant_map WHERE map_id = 100');
    check($result['ok'] === false && $row['response_status'] === 'late_submitted' && (int) $row['late_submit_status'] === 1, "a late submission on a cancelled shipment cannot be $decision" . 'd');
}
foreach (['2026-01-02 00:00:00' => false, '' => true] as $cancelledAt => $offered) {
    $actions = implode('', array_map('strval', $render->invoke($evaluation, ['shipment_status' => 'evaluated', 'shipment_cancelled_at' => $cancelledAt] + $gridRow, true)));
    check(str_contains($actions, 'decideLateSubmission(') === $offered, 'the grid ' . ($offered ? 'offers' : 'offers no') . ' late decision on a ' . ($offered ? 'live' : 'cancelled') . ' shipment');
}
$db->update('shipment', ['cancelled_at' => null], ['shipment_id = ?' => 1]);

// Deleting a response takes its approval away. A replacement waits for a new
// decision. A flag that was never approved stays as it is.
foreach (['created_on_user TEXT', 'evaluation_status TEXT'] as $column) {
    $pdo->exec("ALTER TABLE shipment_participant_map ADD COLUMN $column");
}
foreach ([2 => 1, 1 => 1, 0 => 0] as $before => $after) {
    $db->update('shipment_participant_map', ['response_status' => 'responded', 'late_submit_status' => $before, 'evaluation_status' => '11111111', 'created_on_user' => '2026-01-01', 'final_result' => 1], ['map_id = ?' => 100]);
    (new Application_Model_DbTable_ShipmentParticipantMap())->removeShipmentMapDetails([], 100);
    $row = $db->fetchRow('SELECT response_status, late_submit_status FROM shipment_participant_map WHERE map_id = 100');
    check($row['response_status'] === 'noresponse' && (int) $row['late_submit_status'] === $after, "deleting a response with flag $before leaves flag $after");
}
check(!Application_Service_Evaluation::isApprovedLateSubmission(['response_status' => 'responded', 'late_submit_status' => 1]), 'an admin replacement for a deleted approved response is not approved');

// A VL admin edit keeps the response date on the form whatever the status it keeps.
check(str_contains($shipmentsSource, 'trim($params[\'testReceiptDate\']) != \'\' && $responseStatus !== \'nottested\') {'), 'the VL save keeps the form response date for a late submission');

finish('exclude-non-responder');
