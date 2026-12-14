<?php

declare(strict_types=1);

// Exports a Recency and a COVID-19 shipment with labs that responded and labs that did
// not, then checks that every Total Score value sits under its heading, that
// Overall Performance is filled, and that the export raises no warnings.
// Runs the real export on an in-memory SQLite database, so it needs no server.
// Run: php tests/shipment-export-total-score.php

require_once __DIR__ . '/../constants.php';
require_once __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/../bin/lib/schema-repair-plan.php';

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
date_default_timezone_set('UTC');

$db = new Zend_Db_Adapter_Pdo_Sqlite(['dbname' => ':memory:']);
Zend_Db_Table_Abstract::setDefaultAdapter($db);
// The MySQL functions these queries use.
$pdo = $db->getConnection();
$pdo->sqliteCreateFunction('now', static fn (): string => date('Y-m-d H:i:s'), 0);
$pdo->sqliteCreateFunction('concat', static fn (...$parts): string => implode('', $parts));
$pdo->sqliteCreateFunction('json_unquote', static fn ($value) => $value, 1);

// The tables the exports read, with their real column names from init.sql, so a query
// that names a column the app does not have fails here too.
$needed = array_flip([
    'audit_log', 'countries', 'data_manager', 'enrollments', 'global_config', 'participant', 'participant_manager_map',
    'r_possibleresult', 'r_recency_assay', 'r_response_not_tested_reasons', 'r_results', 'r_site_type', 'r_test_type_covid19',
    'reference_covid19_test_type', 'reference_result_covid19', 'reference_result_recency', 'response_result_covid19',
    'response_result_recency', 'scheme_config', 'shipment', 'shipment_participant_map', 'distributions', 'scheme_list',
]);
foreach ((new SchemaRepairPlan((string) file_get_contents(__DIR__ . '/../sql/init.sql')))->build([]) as $step) {
    if (!isset($needed[$step['table']])) {
        continue;
    }
    $columns = [];
    foreach ((new PhpMyAdmin\SqlParser\Parser($step['sql']))->statements[0]->fields as $field) {
        if ($field->type !== null) {
            $columns[] = '"' . $field->name . '" ' . (stripos((string) $field->type->name, 'int') !== false ? 'INTEGER' : 'TEXT');
        } elseif ($field->key !== null && $field->key->type === 'PRIMARY KEY') {
            $columns[] = 'PRIMARY KEY ("' . implode('", "', array_column($field->key->columns, 'name')) . '")';
        }
    }
    $pdo->exec('CREATE TABLE "' . $step['table'] . '" (' . implode(', ', $columns) . ')');
}

foreach ([1 => 'Pass', 2 => 'Fail', 3 => 'Excluded'] as $id => $name) {
    $db->insert('r_results', ['result_id' => $id, 'result_name' => $name]);
}
$db->insert('r_possibleresult', ['id' => 1, 'response' => 'Positive']);
$db->insert('r_test_type_covid19', ['test_type_id' => 1, 'test_type_name' => 'PCR kit']);
$db->insert('r_recency_assay', ['id' => 1, 'name' => 'Asante', 'sort_order' => 1]);
$db->insert('scheme_config', ['scheme_config_name' => 'dts', 'scheme_config_value' => '{"documentationScore":"10","sampleRehydrateDays":"1"}']);
$db->insert('scheme_config', ['scheme_config_name' => 'recency', 'scheme_config_value' => '{"documentationScore":"10"}']);
$db->insert('scheme_config', ['scheme_config_name' => 'covid19', 'scheme_config_value' => '{"documentationScore":"10","covid19MaximumTestAllowed":"3"}']);

// Lab => what its Total Score row must hold in columns C to I. The responding lab comes
// first, so a value carried over from its row would show on the labs after it.
$labs = [
    'LAB-PASS' => ['row' => ['final_result' => 1, 'shipment_score' => 90, 'documentation_score' => 10], 'expected' => ['2', '100', '90', '100', '10', '100', 'Pass']],
    'LAB-NO-RESPONSE' => ['row' => ['final_result' => 2, 'shipment_score' => 0, 'documentation_score' => 0], 'expected' => ['', '', '', '0', '0', '0', 'Fail']],
    'LAB-NOT-EVALUATED' => ['row' => ['final_result' => null, 'shipment_score' => null, 'documentation_score' => null], 'expected' => ['', '', '', '0', '', '0', 'Not Evaluated']],
    // Could not test: the attributes are saved, without a rehydration date.
    'LAB-NOT-TESTED' => ['row' => ['final_result' => 3, 'shipment_score' => 0, 'documentation_score' => 0, 'attributes' => '{"analyst_name":"A"}', 'is_pt_test_not_performed' => 'yes'], 'expected' => ['', '', '', '0', '0', '0', 'Excluded']],
];

$mapId = 0;
foreach (['recency' => 1, 'covid19' => 2] as $scheme => $shipmentId) {
    $db->insert('shipment', ['shipment_id' => $shipmentId, 'shipment_code' => "TEST-$scheme", 'scheme_type' => $scheme, 'number_of_samples' => 2]);
    foreach ([1, 2] as $sample) {
        $db->insert("reference_result_$scheme", ['shipment_id' => $shipmentId, 'sample_id' => $sample, 'sample_label' => "S$sample", 'reference_result' => 1]);
    }
    foreach (array_keys($labs) as $lab) {
        $mapId++;
        $db->insert('participant', ['participant_id' => $mapId, 'unique_identifier' => $lab, 'first_name' => 'Lab', 'last_name' => (string) $mapId, 'institute_name' => 'Institute', 'department_name' => 'Department', 'region' => 'Region', 'email' => 'lab@example.org']);
        $row = ['map_id' => $mapId, 'shipment_id' => $shipmentId, 'participant_id' => $mapId] + $labs[$lab]['row'];
        if ($lab === 'LAB-PASS') {
            $row += [
                'attributes' => '{"sample_rehydration_date":"2026-01-02","recency_assay":"1","recency_assay_lot_no":"LOT"}',
                'shipment_receipt_date' => '2026-01-01', 'shipment_test_date' => '2026-01-03', 'shipment_test_report_date' => '2026-01-03 10:00:00',
            ];
            foreach ([1, 2] as $sample) {
                $response = ['shipment_map_id' => $mapId, 'sample_id' => $sample, 'reported_result' => 1, 'calculated_score' => 'Pass'];
                if ($scheme === 'covid19') {
                    $response += ['test_type_1' => 1, 'test_type_2' => 1, 'test_type_3' => 1, 'test_result_1' => 1, 'test_result_2' => 1, 'test_result_3' => 1];
                }
                $db->insert("response_result_$scheme", $response);
            }
        }
        $db->insert('shipment_participant_map', $row);
    }
}

$headings = [
    'Participant Code', 'Participant Name', 'No. of Panels Correct (N=2)', 'Panel Score(100% Conv.)', 'Panel Score(90% Conv.)',
    'Documentation Score(100% Conv.)', 'Documentation Score(10% Conv.)', 'Total Score', 'Overall Performance',
];
$exports = [
    'Recency' => static fn () => (new Application_Model_Recency())->generateRecencyExcelReport(1),
    'COVID-19' => static fn () => (new Application_Model_Covid19())->generateCovid19ExcelReport(2),
];

foreach ($exports as $name => $export) {
    $warnings = [];
    set_error_handler(static function (int $level, string $message, string $file, int $line) use (&$warnings): bool {
        // Deprecations are left out: older libraries raise them on newer PHP versions.
        if (($level & (E_WARNING | E_NOTICE | E_USER_WARNING | E_USER_NOTICE)) !== 0) {
            $warnings[] = $message . ' at ' . basename($file) . ':' . $line;
        }
        return true;
    });
    try {
        $file = TEMP_UPLOAD_PATH . DIRECTORY_SEPARATOR . $export();
    } finally {
        restore_error_handler();
    }
    check($warnings === [], "$name: the export raises warnings: " . implode('; ', array_unique($warnings)));

    $book = \PhpOffice\PhpSpreadsheet\IOFactory::load($file);
    unlink($file);
    $rows = $book->getSheetByName('Total Score')->toArray('', false, false);
    check($rows[0] === $headings, "$name: the Total Score headings changed: " . json_encode($rows[0]));
    check(count($rows) === count($labs) + 1, "$name: one Total Score row per lab");
    foreach (array_slice($rows, 1) as $row) {
        $expected = $labs[$row[0]]['expected'];
        $actual = array_map(static fn ($value): string => is_numeric($value) ? (string) (float) $value : (string) $value, array_slice($row, 2));
        check($actual === $expected, "$name: {$row[0]} has " . json_encode($actual) . ' in columns C to I, expected ' . json_encode($expected));
    }

    if ($name === 'COVID-19') {
        $reported = $book->getSheetByName('Results Reported')->toArray('', false, false);
        check($reported[3][array_search('Test#3 Name', $reported[1], true)] === 'PCR kit', 'COVID-19: the third test name is filled');
    }
}

if ($failures > 0) {
    fwrite(STDERR, "$failures check(s) failed\n");
    exit(1);
}
echo "shipment-export-total-score: all checks passed\n";
