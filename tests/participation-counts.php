<?php

declare(strict_types=1);

// Checks that every participation count treats a late submission awaiting
// approval ('late_submitted') or rejected ('late_rejected') as a response, never
// as a non-response. A draft, 'noresponse' and an empty status are non-responses.
// Runs on an in-memory SQLite database, so it needs no server.
// Run: php tests/participation-counts.php

require_once __DIR__ . '/lib/sqlite-app.php';

$pdo->exec('CREATE TABLE shipment (shipment_id INTEGER, shipment_code TEXT, shipment_date TEXT, response_deadline TEXT, scheme_type TEXT, cancelled_at TEXT)');
$pdo->exec('CREATE TABLE participant (participant_id INTEGER, region TEXT)');
$db->insert('shipment', ['shipment_id' => 1, 'shipment_date' => '2026-01-01', 'scheme_type' => 'dts']);
$pdo->exec('CREATE TABLE shipment_participant_map (map_id INTEGER, shipment_id INTEGER, participant_id INTEGER, response_status TEXT, is_pt_test_not_performed TEXT,
    is_excluded TEXT, final_result INTEGER, shipment_score, documentation_score, is_response_late TEXT, individual_report_downloaded_on TEXT, shipment_test_report_date TEXT,
    late_submit_status INTEGER DEFAULT 0)');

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

// A late submission that waits for a decision, or was rejected, keeps the outcome
// an evaluation gave before it was submitted. No count reads that outcome as a pass
// or a fail. An approved one counts as evaluation saved it.
$db->insert('shipment', ['shipment_id' => 2, 'shipment_date' => '2026-02-01', 'scheme_type' => 'dts']);
// [response_status, late_submit_status, final_result]
$stale = [
    ['responded', 0, 1],
    ['responded', 0, 2],
    ['responded', 2, 1],
    ['responded', 1, 1],
    ['late', 1, 2],
    ['late_submitted', 1, 1],
    ['late_rejected', 1, 1],
    ['late_rejected', 1, 2],
];
foreach ($stale as $i => [$status, $lateSubmit, $result]) {
    $db->insert('shipment_participant_map', [
        'map_id' => 100 + $i, 'shipment_id' => 2, 'participant_id' => 100 + $i, 'response_status' => $status, 'late_submit_status' => $lateSubmit,
        'is_pt_test_not_performed' => 'no', 'is_excluded' => 'no', 'final_result' => $result,
        'shipment_score' => 100, 'documentation_score' => 0, 'is_response_late' => 'no',
    ]);
    $db->insert('participant', ['participant_id' => 100 + $i, 'region' => 'South']);
}
$scored = static fn(int $result): int => (int) $db->fetchOne('SELECT COUNT(*) FROM shipment_participant_map sp WHERE shipment_id = 2 AND ' . Application_Service_Evaluation::sqlScoredAs($result));
check($scored(1) === 2 && $scored(2) === 1, 'the shared rule counts on-time and approved outcomes only');
$unqualified = (int) $db->fetchOne('SELECT COUNT(*) FROM shipment_participant_map WHERE shipment_id = 2 AND ' . Application_Service_Evaluation::sqlScoredAs(1, ''));
check($unqualified === 2, 'the shared rule without an alias agrees');
$stats = Application_Service_Shipments::getShipmentParticipationStats(2, false);
check($stats['passed'] === 2 && $stats['failed'] === 1, 'participation stats count no stale outcome as a pass or a fail');
check($stats['scored_full'] === 3, 'a full score on a late submission waiting for a decision is not counted');
$south = array_values(array_filter((new Application_Service_Reports())->getParticipantResponseGroups(['groupBy' => 'region']), fn($g) => $g['group_name'] === 'South'))[0] ?? [];
check((int) ($south['passed'] ?? -1) === 2 && (int) ($south['failed'] ?? -1) === 1, 'the response report counts no stale outcome as a pass or a fail');
// The pie's five slices are disjoint and cover every lab, stale outcomes included.
$pie = (new Application_Service_Evaluation())->getResponseReports(2);
$pie = $pie['shipment'] ?? $pie;
$sliceTotal = array_sum(array_map(fn($k) => (int) ($pie[$k] ?? 0), ['slice_no_response', 'slice_excluded', 'slice_passed', 'slice_failed', 'slice_unscored']));
check($sliceTotal === count($stale) && (int) $pie['slice_passed'] === 2 && (int) $pie['slice_failed'] === 1 && (int) $pie['slice_unscored'] === 5, 'the pie puts each stale outcome in the unscored slice and still adds up');

// Each row's outcome, in SQL and in PHP, reads a stale outcome as pending.
$outcomeSql = new ReflectionMethod('Application_Service_Reports', 'responseOutcomeSql');
$outcomes = $db->fetchCol('SELECT ' . $outcomeSql->invoke(null) . ' FROM shipment_participant_map sp WHERE shipment_id = 2 ORDER BY map_id');
check($outcomes === ['pass', 'fail', 'pass', 'pending', 'pending', 'pending', 'pending', 'pending'], 'the outcome column reads a stale outcome as pending');
$outcomePhp = new ReflectionMethod('Application_Service_Reports', 'performanceOutcome');
$phpOutcomes = array_map(fn($r) => $outcomePhp->invoke(null, $r + ['shipment_test_report_date' => '2026-02-02']), $db->fetchAll('SELECT * FROM shipment_participant_map WHERE shipment_id = 2 ORDER BY map_id'));
check($phpOutcomes === $outcomes, 'the PHP outcome agrees with the SQL outcome');
$certified = (int) $db->fetchOne('SELECT COUNT(*) FROM shipment_participant_map spm WHERE shipment_id = 2 AND (' . Application_Service_Reports::annualResultFilter() . ')');
check($certified === 3, 'annual certificates count no stale outcome');
$certificateSources = [
    'AnnualCertificates.php' => 2, 'CertificateTemplates.php' => 1, 'Reports.php' => 1,
];
foreach ($certificateSources as $file => $uses) {
    $source = (string) file_get_contents(__DIR__ . '/../application/services/' . $file);
    check(substr_count($source, 'annualResultFilter()') - ($file === 'Reports.php' ? 1 : 0) === $uses && !str_contains($source, 'spm.final_result = 1 OR'), "$file selects certificate results with the shared filter");
}
$pdo->exec('ALTER TABLE shipment ADD COLUMN number_of_samples INTEGER');
$pdo->exec('ALTER TABLE shipment ADD COLUMN status TEXT');
$api = array_values(array_filter((new Application_Service_ApiServices())->fetchShipmentDetails('dts'), fn($r) => $r['enrolled_participants'] == count($stale)))[0] ?? [];
check((int) ($api['passed_participants'] ?? -1) === 2 && (int) ($api['failed_participants'] ?? -1) === 1, 'the API counts no stale outcome as a pass or a fail');
// A lab that did not respond is stored with result 0. It, an excluded lab and a
// not evaluated lab are no fails. A late or not tested response is a response.
$db->insert('shipment', ['shipment_id' => 9, 'shipment_date' => '2026-03-01', 'scheme_type' => 'eid']);
$apiRows = [['noresponse', 0], ['draft', 0], ['responded', 1], ['responded', 2], ['late', 2], ['responded', 3], ['responded', 4], ['nottested', 0]];
foreach ($apiRows as $i => [$status, $result]) {
    $db->insert('shipment_participant_map', ['map_id' => 900 + $i, 'shipment_id' => 9, 'participant_id' => 900 + $i, 'response_status' => $status, 'final_result' => $result, 'is_excluded' => $result === 3 ? 'yes' : 'no']);
}
$api = (new Application_Service_ApiServices())->fetchShipmentDetails('eid')[0] ?? [];
check((int) ($api['failed_participants'] ?? -1) === 2, 'the API counts only labs scored Fail as failed (got ' . ($api['failed_participants'] ?? 'none') . ')');
check((int) ($api['responded_participants'] ?? -1) === 6, 'the API counts late and not tested responses, and no draft (got ' . ($api['responded_participants'] ?? 'none') . ')');
check((int) ($api['passed_participants'] ?? -1) === 1 && (int) ($api['excluded_participants'] ?? -1) === 1, 'the API counts passes and exclusions as before');
// Two shipments with no participants stay two rows, each counting 0.
$db->insert('shipment', ['shipment_id' => 10, 'shipment_date' => '2026-04-01', 'scheme_type' => 'eid']);
$db->insert('shipment', ['shipment_id' => 11, 'shipment_date' => '2026-05-01', 'scheme_type' => 'eid']);
$apiAll = (new Application_Service_ApiServices())->fetchShipmentDetails('eid');
$empty = array_values(array_filter($apiAll, fn($r) => (int) $r['enrolled_participants'] === 0));
check(count($apiAll) === 3 && count($empty) === 2 && $empty[0]['failed_participants'] !== null && (int) $empty[0]['excluded_participants'] === 0, 'the API lists each shipment with no participants on its own, with counts of 0');

// A participant sees the feedback questions for its own result, never for a stale one.
$pdo->exec('CREATE TABLE r_feedback_questions (question_id INTEGER, question_show_to TEXT)');
$pdo->exec('CREATE TABLE r_participant_feedback_form_question_map (question_id INTEGER, shipment_id INTEGER, scheme_type TEXT, is_response_mandatory TEXT, sort_order INTEGER)');
$pdo->exec('CREATE TABLE r_participant_feedback_form (shipment_id INTEGER, scheme_type TEXT)');
$pdo->exec('CREATE TABLE r_participant_feedback_form_files_map (shipment_id INTEGER, files_show_to TEXT, sort_order INTEGER)');
$pdo->exec('CREATE TABLE scheme_list (scheme_id TEXT, scheme_name TEXT)');
foreach (['passing-participants', 'failing-participants'] as $q => $audience) {
    $db->insert('r_feedback_questions', ['question_id' => $q + 1, 'question_show_to' => $audience]);
    $db->insert('r_participant_feedback_form_question_map', ['question_id' => $q + 1, 'shipment_id' => 2, 'sort_order' => $q]);
}
$audiences = array_map(fn($mapId) => implode(',', array_column((new Application_Model_DbTable_FeedBackTable())->fetchFeedBackQuestions(2, $mapId)['result'], 'question_show_to')), range(100, 107));
check($audiences === ['passing-participants', 'failing-participants', 'passing-participants', '', '', '', '', ''], 'a late submission without approval sees no question for an earlier pass or fail');

// The reference row of a summary's sample table follows the sample columns, not
// the order of the reference rows, and skips a sample with no responses.
$columns = [['sample_id' => 3, 'sample_label' => 'S3'], ['sample_id' => 1, 'sample_label' => 'S1'], ['sample_label' => 'S9']];
$references = [
    ['sample_id' => 1, 'sample_label' => 'S1', 'referenceResult' => 'Positive'],
    ['sample_id' => 2, 'sample_label' => 'S2', 'referenceResult' => 'Negative'],
    ['sample_id' => 3, 'sample_label' => 'S3', 'referenceResult' => 'Indeterminate'],
    ['sample_label' => 'S9', 'referenceResult' => 'Invalid'],
];
check(Application_Service_Evaluation::referenceResultsForSamples($columns, $references) === ['Indeterminate', 'Positive', 'Invalid'], 'each reference result sits under its own sample column, matched by id, then by label');
// Two samples can share a label. The id decides.
check(Application_Service_Evaluation::referenceResultsForSamples([['sample_id' => 4, 'sample_label' => 'S1']], array_merge($references, [['sample_id' => 4, 'sample_label' => 'S1', 'referenceResult' => 'Negative']])) === ['Negative'], 'a sample id match wins over a label match');
check(Application_Service_Evaluation::referenceResultsForSamples([['sample_id' => 1, 'sample_label' => 'S1'], ['sample_id' => 7, 'sample_label' => 'S1']], [$references[0]]) === ['Positive', ''], 'a sample with no reference row never borrows another sample\'s result through a shared label');
check(Application_Service_Evaluation::referenceResultsForSamples([['sample_id' => 7, 'sample_label' => 'S7']], $references) === [''], 'a sample column with no reference row gets an empty cell');

// An EID "Other" bucket with nobody in it is dropped, so no summary divides by zero.
$assays = [1 => ['participantCount' => 6], 8 => ['participantCount' => 0, 'maxScore' => 0]];
check(array_keys(Application_Service_Evaluation::withoutEmptyOtherAssay($assays)) === [1], 'an empty Other assay bucket is dropped');
$assays[8]['participantCount'] = 3;
check(array_keys(Application_Service_Evaluation::withoutEmptyOtherAssay($assays)) === [1, 8], 'an Other assay bucket with participants is kept');
check(str_contains((string) file_get_contents(__DIR__ . '/../application/services/Evaluation.php'), '$extAssayResult = self::withoutEmptyOtherAssay($extAssayResult);'), 'the EID summary data drops an empty Other bucket before the layouts see it');

// The COVID-19 and Recency summary data carries each lab's total score, which the
// layouts read for the score chart.
$evaluation = (string) file_get_contents(__DIR__ . '/../application/services/Evaluation.php');
foreach (['recency' => 'eid', 'covid19' => null] as $scheme => $next) {
    $start = (int) strpos($evaluation, "} elseif (\$shipmentResult['scheme_type'] == '$scheme') {");
    $end = $next === null ? $start + 3000 : (int) strpos($evaluation, "} elseif (\$shipmentResult['scheme_type'] == '$next') {", $start);
    $block = substr($evaluation, $start, $end - $start);
    $participantQuery = substr($block, (int) strpos($block, "['spm' => 'shipment_participant_map']"), 900);
    check($start > 0 && str_contains($participantQuery, "'totalScore' => new Zend_Db_Expr('SUM(spm.documentation_score+spm.shipment_score)')"), "the $scheme summary data selects each lab's total score");
    check(str_contains($participantQuery, "'scored_response' => new Zend_Db_Expr('MAX(spm.final_result IN (1, 2) AND ' . Application_Service_Reports::sqlValidResponse('spm') . ')')"), "the $scheme summary data marks which labs responded and were scored");
}

finish('participation-counts');
