<?php

declare(strict_types=1);

// Checks that a passing manual override removes a DTS response's corrective
// actions, and that evaluating the response again does not bring them back.
// Checks that a failing override removes only the corrective actions of the
// findings the admin unticked.
// Also checks that a response excluded before scoring keeps no findings or
// corrective actions.
// Runs the real save methods on an in-memory SQLite database, so it needs no server.
// Run: php tests/override-corrective-actions.php

require_once __DIR__ . '/lib/sqlite-app.php';

$pdo->exec('CREATE TABLE shipment (shipment_id INTEGER, scheme_type TEXT)');
$pdo->exec('CREATE TABLE scheme_list (scheme_id TEXT, is_user_configured TEXT, user_test_config TEXT)');
$pdo->exec('CREATE TABLE scheme_config (scheme_config_name TEXT PRIMARY KEY, scheme_config_value TEXT)');
$pdo->exec('CREATE TABLE shipment_participant_map (map_id INTEGER, shipment_id INTEGER, shipment_score, documentation_score,
    final_result INTEGER, failure_reason TEXT, manual_override TEXT, evaluation_comment, optional_eval_comment,
    is_followup TEXT, is_excluded TEXT, updated_by_admin, updated_on_admin)');
$pdo->exec('CREATE TABLE dts_shipment_corrective_action_map (shipment_map_id INTEGER, corrective_action_id INTEGER, action_taken TEXT, action_date TEXT)');
$db->insert('shipment', ['shipment_id' => 1, 'scheme_type' => 'dts']);
$db->insert('scheme_list', ['scheme_id' => 'dts', 'is_user_configured' => 'no']);
$db->insert('scheme_config', ['scheme_config_name' => 'dts', 'scheme_config_value' => '{"passPercentage":"95"}']);

const LAB = 10;
const OTHER_LAB = 11;

/** Two failed responses, each with one finding and two corrective actions. */
function reset_responses(): void
{
    global $db;
    $db->delete('shipment_participant_map');
    $db->delete('dts_shipment_corrective_action_map');
    foreach ([LAB, OTHER_LAB] as $mapId) {
        $db->insert('shipment_participant_map', [
            'map_id' => $mapId, 'shipment_id' => 1, 'final_result' => 2, 'manual_override' => 'no',
            'shipment_score' => 40, 'documentation_score' => 5,
            'failure_reason' => '[{"warning":"Wrong result","correctiveAction":"Retrain"}]',
        ]);
        foreach ([13, 16] as $action) {
            $db->insert('dts_shipment_corrective_action_map', ['shipment_map_id' => $mapId, 'corrective_action_id' => $action]);
        }
    }
}

/** @return list<int> */
function corrective_actions(int $mapId): array
{
    global $db;
    return array_map('intval', $db->fetchCol(
        'SELECT corrective_action_id FROM dts_shipment_corrective_action_map WHERE shipment_map_id = ? ORDER BY corrective_action_id',
        [$mapId]
    ));
}

/** What evaluation does with the corrective actions it found for a response. */
function re_evaluate(string $override, string $excluded = 'no', string $late = 'no'): void
{
    $dts = new Application_Model_Dts();
    (new ReflectionMethod($dts, 'saveCorrectiveActions'))->invoke($dts, [
        'map_id' => LAB, 'manual_override' => $override, 'is_excluded' => $excluded, 'is_pt_test_not_performed' => 'no',
        'is_response_late' => $late,
    ], [4, 7, 7]);
}

$form = ['smid' => LAB, 'comment' => '', 'optionalComments' => '', 'isFollowUp' => 'no', 'isExcluded' => 'no'];
$passing = ['manualOverride' => 'yes', 'shipmentScore' => '90', 'documentationScore' => '5'];
$failing = ['manualOverride' => 'yes', 'shipmentScore' => '40', 'documentationScore' => '5'];

// Both admin saves of a response.
foreach (['saveAdminData', 'updateAdminEvaluateEditShipments'] as $method) {
    $service = new Application_Service_Shipments();

    reset_responses();
    $service->$method($form + $passing);
    $row = $db->fetchRow('SELECT * FROM shipment_participant_map WHERE map_id = ' . LAB);
    check((int) $row['final_result'] === 1 && $row['manual_override'] === 'yes', "$method: the override is saved as a pass");
    check($row['failure_reason'] === '[]', "$method: a passing override clears the findings");
    check(corrective_actions(LAB) === [], "$method: a passing override deletes the corrective actions");
    check(corrective_actions(OTHER_LAB) === [13, 16], "$method: another response keeps its corrective actions");
    re_evaluate($row['manual_override']);
    check(corrective_actions(LAB) === [], "$method: re-evaluating does not bring the corrective actions back");

    reset_responses();
    $service->$method($form + $failing);
    check(corrective_actions(LAB) === [13, 16], "$method: a failing override keeps the corrective actions");

    reset_responses();
    $service->$method($form + ['manualOverride' => 'no'] + $passing);
    check(corrective_actions(LAB) === [13, 16], "$method: a save without an override keeps the corrective actions");
}

// A failing override removes the corrective actions of the findings the admin
// unticked, and only those. Findings store the English text of their action, or
// its ID. 13 and 16 are the "panel testing date" and "panel receipt date" actions.
$testDateText = Pt_Evaluation_Dts_CorrectiveAction::englishById()[13];
$receiptDateText = Pt_Evaluation_Dts_CorrectiveAction::englishById()[16];
$testDate = ['warning' => 'Panel test date not provided', 'correctiveAction' => $testDateText];
$receiptDate = ['warning' => 'Panel receipt date not provided', 'correctiveAction' => $receiptDateText];

/**
 * Both labs get the same findings and corrective actions. Returns the form fields
 * that keep the findings at the given positions ticked.
 *
 * @param list<array<string, mixed>> $findings
 * @param list<int> $actions
 * @param list<int> $ticked positions in $findings
 * @return array<string, mixed>
 */
function override_response(array $findings, array $actions, array $ticked): array
{
    global $db;
    $db->delete('shipment_participant_map');
    $db->delete('dts_shipment_corrective_action_map');
    foreach ([LAB, OTHER_LAB] as $mapId) {
        $db->insert('shipment_participant_map', [
            'map_id' => $mapId, 'shipment_id' => 1, 'final_result' => 2, 'manual_override' => 'no',
            'shipment_score' => 40, 'documentation_score' => 5, 'failure_reason' => json_encode($findings),
        ]);
        foreach ($actions as $action) {
            $db->insert('dts_shipment_corrective_action_map', ['shipment_map_id' => $mapId, 'corrective_action_id' => $action]);
        }
    }
    return ['manualCorrective' => array_map(static fn (int $key): string => Application_Service_Shipments::overrideFindingToken($key, $findings[$key]), $ticked)];
}

foreach (['saveAdminData', 'updateAdminEvaluateEditShipments'] as $method) {
    $service = new Application_Service_Shipments();

    // One of two findings unticked: only the ticked finding's action stays. Another
    // lab's stay, and so does the "action taken" note of the kept action.
    $ticks = override_response([$testDate, $receiptDate], [13, 16], [0]);
    $db->update('dts_shipment_corrective_action_map', ['action_taken' => 'Called the lab', 'action_date' => '2026-01-05'], 'shipment_map_id = ' . LAB . ' AND corrective_action_id = 13');
    $service->$method($form + $failing + $ticks);
    check(corrective_actions(LAB) === [13], "$method: unticking a finding removes only its corrective action");
    check(corrective_actions(OTHER_LAB) === [13, 16], "$method: unticking a finding leaves another lab's corrective actions");
    $note = $db->fetchRow('SELECT action_taken, action_date FROM dts_shipment_corrective_action_map WHERE shipment_map_id = ' . LAB . ' AND corrective_action_id = 13');
    check(($note['action_taken'] ?? null) === 'Called the lab' && ($note['action_date'] ?? null) === '2026-01-05', "$method: a kept corrective action keeps its action taken note");
    check(json_decode((string) $db->fetchOne('SELECT failure_reason FROM shipment_participant_map WHERE map_id = ' . LAB), true) === [$testDate], "$method: the override keeps only the ticked finding");
    re_evaluate('yes');
    check(corrective_actions(LAB) === [13], "$method: re-evaluating does not bring the unticked finding's corrective action back");

    // Two findings share one action, one stored by text and one by ID: unticking
    // one keeps the shared action.
    $ticks = override_response([$testDate, ['warning' => 'Test date missing on the form', 'correctiveActionId' => 13], $receiptDate], [13, 16], [0]);
    $service->$method($form + $failing + $ticks);
    check(corrective_actions(LAB) === [13], "$method: an action a kept finding shares stays");
    $ticks = override_response([$testDate, ['warning' => 'Test date missing on the form', 'correctiveActionId' => 13]], [13], [1]);
    $service->$method($form + $failing + $ticks);
    check(corrective_actions(LAB) === [13], "$method: an action stored by ID and shared with an unticked finding stays");

    // An unticked finding whose text matches no current action removes nothing.
    $ticks = override_response([$testDate, ['warning' => 'Old finding', 'correctiveAction' => 'Retrain the tester']], [13, 16], [0]);
    $service->$method($form + $failing + $ticks);
    check(corrective_actions(LAB) === [13, 16], "$method: an unticked finding that matches no action removes nothing");

    // Without an override, unticked findings remove nothing.
    $ticks = override_response([$testDate, $receiptDate], [13, 16], [0]);
    $service->$method($form + ['manualOverride' => 'no'] + $failing + $ticks);
    check(corrective_actions(LAB) === [13, 16], "$method: a save without an override removes no corrective actions");
}

// Both saves remove the unticked actions before they overwrite the findings.
$shipmentsSource = (string) file_get_contents(__DIR__ . '/../application/services/Shipments.php');
foreach (['saveAdminData', 'updateAdminEvaluateEditShipments'] as $method) {
    $reflection = new ReflectionMethod(Application_Service_Shipments::class, $method);
    $body = implode('', array_slice(explode("\n", $shipmentsSource), $reflection->getStartLine() - 1, $reflection->getEndLine() - $reflection->getStartLine() + 1));
    $clear = strpos($body, '$this->clearUntickedCorrectiveActions($params);');
    $update = strpos($body, "->update('shipment_participant_map'");
    check($clear !== false && $update !== false && $clear < $update, "$method: clears the unticked corrective actions before it saves the findings");
}

// Without an override, evaluation replaces the corrective actions.
reset_responses();
re_evaluate('no');
check(corrective_actions(LAB) === [4, 7], 'evaluation replaces the corrective actions of a response without an override');
re_evaluate('no', 'yes');
check(corrective_actions(LAB) === [], 'an excluded response has no corrective actions');

// Evaluation ignores the override of a late response, which is excluded. Its
// corrective actions go too, even those saved with the override.
reset_responses();
re_evaluate('yes', 'yes', 'yes');
check(corrective_actions(LAB) === [], 'a late response with an override has no corrective actions');
reset_responses();
re_evaluate('yes');
check(corrective_actions(LAB) === [13, 16], 'an on-time response keeps the corrective actions saved with its override');

// A response that was not tested, got no response or is still a draft is
// excluded before scoring. It keeps no corrective actions from an earlier
// evaluation, whatever its override. Its findings go too.
$context = [
    'config' => [], 'correctiveActions' => [], 'recommendedTestkits' => [], 'finalResultArray' => [],
    'shipmentAttributes' => [], 'dtsSchemeType' => 'standard', 'syphilisEnabled' => false,
    'rtriEnabled' => false, 'possibleRecencyResults' => [],
];
$cases = [
    'a not-tested response' => [['map_id' => LAB, 'is_pt_test_not_performed' => 'yes', 'response_status' => 'nottested']],
    'a response that never came' => [['map_id' => LAB, 'is_pt_test_not_performed' => 'no', 'response_status' => 'noresponse']],
    'a draft response' => [['map_id' => LAB, 'is_pt_test_not_performed' => 'no', 'response_status' => 'draft']],
    'a response with no results' => [],
];
foreach ($cases as $label => $results) {
    foreach (['no', 'yes'] as $override) {
        reset_responses();
        $dts = new Application_Model_Dts();
        $outcome = (new ReflectionMethod($dts, 'evaluateSingleShipment'))->invoke($dts, ['map_id' => LAB, 'manual_override' => $override], $results, $context);
        check($outcome['shouldSkip'] === true, "$label is skipped before scoring");
        $row = $db->fetchRow('SELECT final_result, shipment_score, documentation_score, failure_reason, is_excluded FROM shipment_participant_map WHERE map_id = ' . LAB);
        check((int) $row['final_result'] === 3 && (float) $row['shipment_score'] === 0.0 && (float) $row['documentation_score'] === 0.0 && $row['is_excluded'] === 'yes', "$label (override $override) is saved as excluded with no score");
        check($row['failure_reason'] === null, "$label (override $override) keeps no findings");
        check(corrective_actions(LAB) === [], "$label (override $override) keeps no corrective actions");
        check(corrective_actions(OTHER_LAB) === [13, 16], "$label leaves another response's corrective actions");
        $other = $db->fetchOne('SELECT failure_reason FROM shipment_participant_map WHERE map_id = ' . OTHER_LAB);
        check($other === '[{"warning":"Wrong result","correctiveAction":"Retrain"}]', "$label leaves another response's findings");
    }
}

// Evaluation writes corrective actions only through saveCorrectiveActions()
// and clearCorrectiveActions().
$source = (string) file_get_contents(__DIR__ . '/../application/models/Dts.php');
check(substr_count($source, '$this->saveCorrectiveActions($shipment, $correctiveActionList);') === 1, 'evaluation calls saveCorrectiveActions() once');
check(preg_match_all("/->(?:insert|delete|update)\(\s*'dts_shipment_corrective_action_map'/", $source) === 2, 'evaluation writes corrective actions outside saveCorrectiveActions()');

finish('override-corrective-actions');
