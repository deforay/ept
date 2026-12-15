<?php

declare(strict_types=1);

// Checks that every participation count treats a late submission awaiting
// approval ('late_submitted') or rejected ('late_rejected') as a response, never
// as a non-response. A draft, 'noresponse' and an empty status are non-responses.
// Runs on an in-memory SQLite database, so it needs no server.
// Run: php tests/participation-counts.php

require_once __DIR__ . '/lib/sqlite-app.php';

$pdo->exec('CREATE TABLE shipment (shipment_id INTEGER, shipment_date TEXT, scheme_type TEXT, cancelled_at TEXT)');
$pdo->exec('CREATE TABLE participant (participant_id INTEGER, region TEXT)');
$db->insert('shipment', ['shipment_id' => 1, 'shipment_date' => '2026-01-01', 'scheme_type' => 'dts']);
$pdo->exec('CREATE TABLE shipment_participant_map (map_id INTEGER, shipment_id INTEGER, participant_id INTEGER, response_status TEXT, is_pt_test_not_performed TEXT,
    is_excluded TEXT, final_result INTEGER, shipment_score, documentation_score, is_response_late TEXT, individual_report_downloaded_on TEXT)');

// [response_status, is_excluded, final_result]
$labs = [
    ['responded', 'no', 1],
    ['late', 'yes', 3],
    ['nottested', 'yes', 3],
    ['late_submitted', 'yes', 3],
    ['late_rejected', 'yes', 3],
    ['noresponse', 'yes', 3],
    ['draft', 'no', null],
    ['', 'no', null],
    [null, 'no', null],
];
foreach ($labs as $i => [$status, $excluded, $result]) {
    $db->insert('shipment_participant_map', [
        'map_id' => $i + 1, 'shipment_id' => 1, 'participant_id' => $i + 1, 'response_status' => $status,
        'is_pt_test_not_performed' => $status === 'nottested' ? 'yes' : 'no', 'is_excluded' => $excluded, 'final_result' => $result,
        'shipment_score' => 0, 'documentation_score' => 0, 'is_response_late' => 'no',
    ]);
    $db->insert('participant', ['participant_id' => $i + 1, 'region' => 'North']);
}
$responders = ['responded', 'late', 'nottested', 'late_submitted', 'late_rejected'];

// The shared rule, in SQL and in PHP.
$submitted = $db->fetchCol('SELECT response_status FROM shipment_participant_map sp WHERE ' . Application_Service_Evaluation::sqlResponseSubmitted('sp') . ' ORDER BY map_id');
check($submitted === $responders, 'the shared rule counts responded, late, not tested and both late-submission statuses as responses');
$notSubmitted = (int) $db->fetchOne('SELECT COUNT(*) FROM shipment_participant_map WHERE NOT ' . Application_Service_Evaluation::sqlResponseSubmitted(''));
check($notSubmitted === 4, 'the shared rule without an alias counts a draft, noresponse, an empty and a NULL status as non-responses');
foreach ($labs as [$status]) {
    $expected = in_array($status, $responders, true);
    check(Application_Service_Evaluation::responseSubmitted($status) === $expected, 'the PHP rule agrees for status ' . var_export($status, true));
}
check(!Application_Service_Evaluation::responseSubmitted(''), 'the PHP rule treats an empty status as a non-response');

// The participation funnel of one shipment.
$stats = Application_Service_Shipments::getShipmentParticipationStats(1, false);
check($stats['enrolled'] === 9 && $stats['responded'] === 5 && $stats['not_responded'] === 4, 'participation stats count both late-submission statuses as responded');
check($stats['responded'] === $stats['tested'] + $stats['unable_to_test'], 'responded is tested plus unable to test');
check($stats['tested'] === 4 && $stats['unable_to_test'] === 1, 'a late submission was tested');
check($stats['excluded'] === $stats['excluded_no_response'] + $stats['excluded_unable_to_test'] + $stats['excluded_not_evaluable'], 'every excluded lab falls in exactly one exclusion reason');
check($stats['excluded_no_response'] === 1 && $stats['excluded_not_evaluable'] === 3, 'an excluded late submission is not scored, not a non-response');
check($stats['late_responses'] === 3, 'a late submission, pending or rejected, counts as a late response');

// The participant response report, grouped by region: a late submission is late,
// not on time.
$groups = (new Application_Service_Reports())->getParticipantResponseGroups(['groupBy' => 'region']);
check(count($groups) === 1, 'the response report has one region');
$north = $groups[0] ?? [];
check((int) ($north['responded'] ?? 0) === 5 && (int) ($north['late'] ?? 0) === 3 && (int) ($north['on_time'] ?? 0) === 1 && (int) ($north['not_tested'] ?? 0) === 1, 'the response report counts both late-submission statuses as late responses');

// The summary pie's response slices are complements, so every lab is in one.
$constants = (new ReflectionClass('Application_Service_Evaluation'))->getConstants();
$responded = (int) $db->fetchOne('SELECT SUM(' . $constants['SQL_RESPONDED'] . ') FROM shipment_participant_map sp');
$didNotRespond = (int) $db->fetchOne('SELECT ' . $constants['SQL_DID_NOT_RESPOND'] . ' FROM shipment_participant_map sp');
check($responded === 5 && $didNotRespond === 4, 'the summary slices count both late-submission statuses as responded, and nobody twice');

// A report row's outcome: a late submission is never "did not respond".
$outcome = new ReflectionMethod('Application_Service_Reports', 'performanceOutcome');
foreach (['late_submitted', 'late_rejected'] as $status) {
    $row = ['response_status' => $status, 'is_pt_test_not_performed' => 'no', 'is_excluded' => 'yes', 'final_result' => 3];
    check($outcome->invoke(null, $row) === 'excluded', "a $status response reads as excluded, not as no response");
}
check($outcome->invoke(null, ['response_status' => 'draft', 'is_pt_test_not_performed' => 'no', 'is_excluded' => 'no', 'final_result' => null]) === 'none', 'a draft reads as no response');

// No status list that names 'responded' and 'nottested' leaves out a
// late-submission status: such a list is a participation list, and those two
// statuses came back to us.
foreach (['application', 'library', 'scheduled-jobs'] as $folder) {
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(__DIR__ . "/../$folder", FilesystemIterator::SKIP_DOTS));
    foreach ($files as $file) {
        if (!preg_match('/\.(php|phtml|sql)$/', $file->getFilename())) {
            continue;
        }
        $source = (string) file_get_contents($file->getPathname());
        $name = substr($file->getPathname(), strlen(__DIR__) + 4);
        preg_match_all("/[\(\[]\s*'[a-z_]*'(?:\s*,\s*'[a-z_]*')+\s*[\)\]]/", $source, $lists);
        foreach ($lists[0] as $list) {
            // A list that names 'noresponse' too enumerates every status, such as a
            // filter's allowed values, and is not a participation list.
            if (str_contains($list, "'responded'") && str_contains($list, "'nottested'") && !str_contains($list, "'noresponse'")) {
                check(str_contains($list, "'late_submitted'") && str_contains($list, "'late_rejected'"), "$name lists both late-submission statuses with responded and nottested: $list");
            }
        }
    }
}

// The TB all-sites export marks a late submission as a late answer.
$tbSheet = (string) file_get_contents(__DIR__ . '/../application/models/Reports/getTbAllSitesResultsSheet.sql');
check(str_contains($tbSheet, "response_status IN ('late', 'late_submitted', 'late_rejected') OR"), 'the TB all-sites export reads both late-submission statuses as Yes (Late)');

// Participant Trends counts a late submission as late, not on time.
$reportsSource = (string) file_get_contents(__DIR__ . '/../application/services/Reports.php');
check(str_contains($reportsSource, "\$late = \"(IFNULL(sp.response_status, '') IN ('late', 'late_submitted', 'late_rejected')"), 'Participant Trends treats both late-submission statuses as late');

finish('participation-counts');
