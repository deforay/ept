<?php

declare(strict_types=1);

// Checks that a passing manual override removes a DTS response's corrective
// actions, and that evaluating the response again does not bring them back.
// Runs the real save methods on an in-memory SQLite database, so it needs no server.
// Run: php tests/override-corrective-actions.php

require_once __DIR__ . '/../constants.php';
require_once __DIR__ . '/../vendor/autoload.php';

spl_autoload_register(static function (string $class): void {
    foreach (['Application_Service_' => 'services', 'Application_Model_' => 'models'] as $prefix => $folder) {
        if (str_starts_with($class, $prefix)) {
            require_once __DIR__ . "/../application/$folder/" . str_replace('_', '/', substr($class, strlen($prefix))) . '.php';
        }
    }
    if (str_starts_with($class, 'Pt_')) {
        require_once __DIR__ . '/../library/' . str_replace('_', '/', $class) . '.php';
    }
});

$failures = 0;

function check(bool $condition, string $message): void
{
    global $failures;
    if (!$condition) {
        $failures++;
        fwrite(STDERR, "FAIL: $message\n");
    }
}

Zend_Session::$_unitTestEnabled = true;
Zend_Registry::set('translate', new Zend_Translate('array', ['x' => 'x'], 'en'));

$db = new Zend_Db_Adapter_Pdo_Sqlite(['dbname' => ':memory:']);
Zend_Db_Table_Abstract::setDefaultAdapter($db);
// The MySQL functions these queries use.
$pdo = $db->getConnection();
$pdo->sqliteCreateFunction('now', static fn (): string => date('Y-m-d H:i:s'), 0);
$pdo->sqliteCreateFunction('concat', static fn (...$parts): string => implode('', $parts));
$pdo->sqliteCreateFunction('json_unquote', static fn ($value) => $value, 1);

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
function re_evaluate(string $override, string $excluded = 'no'): void
{
    $dts = new Application_Model_Dts();
    (new ReflectionMethod($dts, 'saveCorrectiveActions'))->invoke($dts, [
        'map_id' => LAB, 'manual_override' => $override, 'is_excluded' => $excluded, 'is_pt_test_not_performed' => 'no',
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

// Without an override, evaluation replaces the corrective actions.
reset_responses();
re_evaluate('no');
check(corrective_actions(LAB) === [4, 7], 'evaluation replaces the corrective actions of a response without an override');
re_evaluate('no', 'yes');
check(corrective_actions(LAB) === [], 'an excluded response has no corrective actions');

// Evaluation writes corrective actions only through saveCorrectiveActions().
$source = (string) file_get_contents(__DIR__ . '/../application/models/Dts.php');
check(substr_count($source, '$this->saveCorrectiveActions($shipment, $correctiveActionList);') === 1, 'evaluation calls saveCorrectiveActions() once');
check(preg_match_all("/->(?:insert|delete|update)\(\s*'dts_shipment_corrective_action_map'/", $source) === 2, 'evaluation writes corrective actions outside saveCorrectiveActions()');

if ($failures > 0) {
    fwrite(STDERR, "$failures check(s) failed\n");
    exit(1);
}
echo "override-corrective-actions: all checks passed\n";
