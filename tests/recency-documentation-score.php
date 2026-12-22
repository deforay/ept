<?php

declare(strict_types=1);

// Checks the Recency documentation score for a dried sample: a lab that tests outside
// the allowed days after rehydration, or leaves a date out, gets the late testing
// finding, and a missing date raises no PHP warning.
// Runs on an in-memory SQLite database, so it needs no server.
// Run: php tests/recency-documentation-score.php

require_once __DIR__ . '/lib/sqlite-app.php';

$db->query('CREATE TABLE scheme_config (scheme_config_name TEXT PRIMARY KEY, scheme_config_value TEXT)');
$db->insert('scheme_config', ['scheme_config_name' => 'recency', 'scheme_config_value' => '{"documentationScore":"10","sampleRehydrateDays":"1"}']);

// A warning or deprecation inside the scoring counts as a failure.
$warnings = [];
set_error_handler(static function (int $level, string $message, string $file, int $line) use (&$warnings): bool {
    $warnings[] = "$message at " . basename($file) . ":$line";
    return true;
});

$lateFinding = 'Testing not done within specified time of rehydration as per SOP.';
$recency = new Application_Model_Recency();
$shipmentAttributes = ['sampleType' => 'dried'];
// Dried: five items of 2 points each. Every case has a receipt date and supervisor
// approval, so the score shows which of the date items passed.
$cases = [
    'tested the day after rehydration' => ['2026-01-10', '2026-01-11', false, 10],
    'tested 10 days after rehydration' => ['2026-01-10', '2026-01-20', true, 8],
    'no rehydration date' => [null, '2026-01-11', true, 6],
    'no test date' => ['2026-01-10', null, true, 6],
];
foreach ($cases as $name => [$rehydratedOn, $testedOn, $expectFinding, $expectScore]) {
    $warnings = [];
    $results = [['shipment_receipt_date' => '2026-01-09', 'supervisor_approval' => 'yes', 'participant_supervisor' => 'Supervisor']];
    if ($testedOn !== null) {
        $results[0]['shipment_test_date'] = $testedOn;
    }
    $attributes = $rehydratedOn === null ? [] : ['sample_rehydration_date' => $rehydratedOn];

    $score = $recency->getDocumentationScore($results, $attributes, $shipmentAttributes);
    $hasFinding = in_array($lateFinding, array_column($score['failureReasons'], 'warning'), true);

    check($hasFinding === $expectFinding, "$name: " . ($expectFinding ? 'the late testing finding is missing' : 'the late testing finding is shown'));
    check(abs($score['documentationScore'] - $expectScore) < 0.001, "$name: documentation score is {$score['documentationScore']}, expected $expectScore");
    check($warnings === [], "$name: scoring raised " . implode('; ', $warnings));
}
restore_error_handler();

finish('recency-documentation-score');
