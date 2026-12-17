<?php

declare(strict_types=1);

// Checks the shared late rule. A response after the deadline is late unless the
// response window is switched on. A late submission that an admin has not approved
// is late whatever the switch, and keeps its status. Also checks when evaluation
// puts a 'late' response back to 'responded': a response that is on time now goes
// back, and so does one sent while the response window is switched on. A 'late' row with no report date and no test
// date stays late, because older evaluations marked labs that never responded
// as late.
// Runs on an in-memory SQLite database, so it needs no server.
// Run: php tests/restore-late-response.php

require_once __DIR__ . '/lib/sqlite-app.php';

$pdo->exec('CREATE TABLE shipment_participant_map (map_id INTEGER, response_status TEXT, is_response_late TEXT, is_excluded TEXT,
    is_followup TEXT, final_result INTEGER, shipment_score, documentation_score, failure_reason TEXT)');

/** Runs the restore on one 'late' row and returns the status saved and the status in $shipment. */
function restore(?string $reportDate, string $deadline, ?string $testDate = null, string $switch = 'off'): array
{
    global $db;
    $db->delete('shipment_participant_map');
    $db->insert('shipment_participant_map', ['map_id' => 1, 'response_status' => 'late', 'is_response_late' => 'yes', 'is_excluded' => 'yes']);
    $shipment = ['map_id' => 1, 'response_status' => 'late', 'shipment_test_report_date' => $reportDate, 'shipment_test_date' => $testDate, 'response_deadline' => $deadline, 'response_switch' => $switch];
    Application_Service_Evaluation::restoreOnTimeResponse($db, $shipment);
    return [$db->fetchOne('SELECT response_status FROM shipment_participant_map WHERE map_id = 1'), $shipment['response_status']];
}

check(restore('2026-01-10 09:00:00', '2026-01-20') === ['responded', 'responded'], 'an on-time response goes back to responded');
check(restore('2026-01-25 09:00:00', '2026-01-20') === ['late', 'late'], 'a response after the deadline stays late');
check(restore(null, '2026-01-20') === ['late', 'late'], 'a late row with no dates stays late');
check(restore('0000-00-00 00:00:00', '2026-01-20', '0000-00-00') === ['late', 'late'], 'a late row with zero dates stays late');
check(restore(null, '2026-01-20', '2026-01-08') === ['responded', 'responded'], 'a late row with only a test date goes back to responded');
check(restore('2026-01-25 09:00:00', '2026-01-20', null, 'on') === ['responded', 'responded'], 'a late response goes back to responded when the response window is switched on');
check(restore(null, '2026-01-20', null, 'on') === ['late', 'late'], 'a late row with no dates stays late when the response window is switched on');

// The shared late rule. An open response window accepts a late response, but not
// a late submission that an admin has not approved.
$late = ['shipment_test_report_date' => '2026-01-25 09:00:00', 'response_deadline' => '2026-01-20'];
$onTime = ['shipment_test_report_date' => '2026-01-10 09:00:00', 'response_deadline' => '2026-01-20'];
check(Application_Service_Evaluation::isLateResponse($late + ['response_status' => 'responded', 'response_switch' => 'off']), 'a response after the deadline is late');
check(!Application_Service_Evaluation::isLateResponse($late + ['response_status' => 'responded', 'response_switch' => 'on']), 'a response after the deadline is accepted while the response window is switched on');
check(!Application_Service_Evaluation::isLateResponse($onTime + ['response_status' => 'responded', 'response_switch' => 'off']), 'a response before the deadline is not late');
foreach (['late_submitted', 'late_rejected'] as $status) {
    foreach (['on', 'off'] as $switch) {
        check(Application_Service_Evaluation::isLateResponse($late + ['response_status' => $status, 'response_switch' => $switch]), "a $status response is late with the response window $switch");
    }
    check(Application_Service_Evaluation::lateStatusFor(['response_status' => $status]) === $status, "a late $status response keeps its status");
}
// Older evaluations wrote 'late' over every late submission. Such a row keeps
// late_submit_status = 1 but no longer says whether an admin decided it, so it
// waits for a decision: late whatever the switch, never read as approved, never
// restored, and saved with its status unchanged.
$overwritten = $late + ['response_status' => 'late', 'late_submit_status' => 1];
foreach (['on', 'off'] as $switch) {
    check(Application_Service_Evaluation::isLateResponse($overwritten + ['response_switch' => $switch]), "an overwritten late submission is late with the response window $switch");
    check(Application_Service_Evaluation::isLateResponse($onTime + ['response_status' => 'late', 'late_submit_status' => 1, 'response_switch' => $switch]), "an overwritten late submission dated before the deadline is late with the response window $switch");
}
check(Application_Service_Evaluation::isUnapprovedLateSubmission($overwritten), 'an overwritten late submission is not approved');
check(!Application_Service_Evaluation::isApprovedLateSubmission($overwritten), 'an overwritten late submission is not read as approved');
check(!Application_Service_Evaluation::isUnapprovedLateSubmission($late + ['response_status' => 'late']), 'a plain late response is not a late submission');
check(Application_Service_Evaluation::lateStatusFor($overwritten) === 'late', 'an overwritten late submission keeps its late status');
$db->delete('shipment_participant_map');
$db->insert('shipment_participant_map', ['map_id' => 1, 'response_status' => 'late', 'is_response_late' => 'yes', 'is_excluded' => 'yes']);
$shipment = $overwritten + ['map_id' => 1, 'response_switch' => 'on'];
Application_Service_Evaluation::restoreOnTimeResponse($db, $shipment);
check($shipment['response_status'] === 'late' && $db->fetchOne('SELECT response_status FROM shipment_participant_map WHERE map_id = 1') === 'late', 'an overwritten late submission is not restored while the response window is switched on');

// An admin's approval accepts a late submission whatever the switch.
foreach (['on', 'off'] as $switch) {
    check(!Application_Service_Evaluation::isLateResponse($late + ['response_status' => 'responded', 'late_submit_status' => 2, 'response_switch' => $switch]), "an approved late submission is accepted with the response window $switch");
    // Saved as 'responded' with the flag still 1, as an edit or a resubmission
    // saves it, it is not approved.
    check(Application_Service_Evaluation::isLateResponse($late + ['response_status' => 'responded', 'late_submit_status' => 1, 'response_switch' => $switch]), "an unapproved late submission saved as responded is late with the response window $switch");
}
foreach (['responded', 'late'] as $status) {
    check(Application_Service_Evaluation::lateStatusFor(['response_status' => $status]) === 'late', "a late $status response is saved as late");
}
// A response that was never submitted keeps its status, so evaluating it again
// with the response window switched on never restores it to a submitted response.
foreach (['draft', 'noresponse', 'nottested', ''] as $status) {
    check(Application_Service_Evaluation::lateStatusFor(['response_status' => $status]) === $status, "a late '$status' response keeps its status");
}

// The shared exclusion keeps the status of a late submission that an admin has
// not approved, so the admin can still approve or reject it.
foreach (['late_submitted', 'late_rejected'] as $status) {
    foreach (['on', 'off'] as $switch) {
        $db->delete('shipment_participant_map');
        $db->insert('shipment_participant_map', ['map_id' => 1, 'response_status' => $status, 'is_response_late' => 'no', 'is_excluded' => 'no']);
        $shipment = ['map_id' => 1, 'response_status' => $status, 'response_switch' => $switch, 'is_pt_test_not_performed' => 'no'] + $late;
        check(Application_Service_Evaluation::excludeNonResponder($db, $shipment, [['sample_id' => 1]]), "a $status response is excluded with the response window $switch");
        $row = $db->fetchRow('SELECT * FROM shipment_participant_map WHERE map_id = 1');
        check($row['response_status'] === $status && $row['is_response_late'] === 'yes' && $row['is_excluded'] === 'yes', "a $status response keeps its status when excluded with the response window $switch");
    }
}

// Every scheme decides lateness with the shared rule and saves the late status
// through it. DTS reads the switch itself, and lets it accept only approved
// responses. The branch each condition opens is checked too, so an inverted
// condition fails.
$lateBranch = 'if (Application_Service_Evaluation::isLateResponse($shipment)) {';
$scoredBranch = 'if (!Application_Service_Evaluation::isLateResponse($shipment)) {';
foreach (['Eid' => $lateBranch, 'Tb' => $lateBranch, 'Covid19' => $lateBranch, 'CustomTest' => $scoredBranch, 'Vl' => $scoredBranch, 'Recency' => $scoredBranch] as $scheme => $condition) {
    $source = (string) file_get_contents(__DIR__ . "/../application/models/$scheme.php");
    check(!str_contains($source, "submittedAfterDeadline(\$shipment['shipment_test_report_date']"), "$scheme does not compare the report date with the deadline itself");
    check(substr_count($source, $condition) === 1, "$scheme opens its late branch with the shared rule");
}
foreach (['Eid' => 3, 'Tb' => 1, 'CustomTest' => 1, 'Vl' => 1, 'Dts' => 2] as $scheme => $writes) {
    $source = (string) file_get_contents(__DIR__ . "/../application/models/$scheme.php");
    check(preg_match("/'response_status'\]?\s*(=>|=)\s*'late'/", $source) === 0, "$scheme writes no bare 'late' status");
    $call = $scheme === 'Dts' ? 'Application_Service_Evaluation::saveLateStatus($this->db, $shipment);' : 'Application_Service_Evaluation::saveLateStatus($db, $shipment);';
    check(substr_count($source, $call) === $writes, "$scheme saves the late status through saveLateStatus() in each of its $writes late writes");
    check(!str_contains($source, "'response_status' => Application_Service_Evaluation::lateStatusFor"), "$scheme writes no late status of its own");
}

// DTS decides a response's timing itself: whether it came after the deadline, and
// whether the open response window accepts it. A late submission that an admin
// has not approved stays after the deadline once the deadline is extended, and
// the window never accepts it.
$lateDecision = new ReflectionMethod('Application_Model_Dts', 'lateDecision');
$extended = ['shipment_test_report_date' => '2026-01-25 09:00:00', 'response_deadline' => '2026-01-30'];
$dtsCases = [
    'a late response' => [$late + ['response_status' => 'responded'], 'off', [true, false]],
    'a late response with the window on' => [$late + ['response_status' => 'responded'], 'on', [true, true]],
    'an on-time response' => [$onTime + ['response_status' => 'responded'], 'off', [false, false]],
    'an approved late submission' => [$late + ['response_status' => 'responded', 'late_submit_status' => 2], 'off', [true, true]],
    'an unapproved late submission saved as responded' => [$late + ['response_status' => 'responded', 'late_submit_status' => 1], 'on', [true, false]],
];
foreach (['late_submitted', 'late_rejected'] as $status) {
    foreach (['on', 'off'] as $switch) {
        $dtsCases["a $status response with the window $switch"] = [$late + ['response_status' => $status], $switch, [true, false]];
        $dtsCases["a $status response after the deadline is extended, with the window $switch"] = [$extended + ['response_status' => $status], $switch, [true, false]];
    }
}
foreach ($dtsCases as $label => [$shipment, $switch, $expected]) {
    check($lateDecision->invoke(null, $shipment + ['response_switch' => $switch]) === $expected, "DTS: $label is " . ($expected[0] ? 'after the deadline' : 'on time') . ($expected[1] ? ', accepted by the window' : ''));
}
// How DTS evaluation applies that decision to the response it scores.
$applyLate = new ReflectionMethod('Application_Model_Dts', 'applyLateDecision');
foreach ($dtsCases as $label => [$shipment, $switch, [$afterDeadline, $accepted]]) {
    $row = $shipment + ['response_switch' => $switch, 'is_excluded' => 'no'];
    $reasons = [];
    $actions = [];
    $args = [&$row, &$reasons, &$actions, 'Ensure results are submitted on time.'];
    $lastDateResult = $applyLate->invokeArgs(null, $args);
    $excluded = $afterDeadline && !$accepted;
    check($row['is_excluded'] === ($excluded ? 'yes' : 'no') && $row['is_response_late'] === ($excluded ? 'yes' : 'no'), "DTS evaluation saves $label as " . ($excluded ? 'excluded and late' : 'accepted'));
    check($lastDateResult === ($excluded ? 'Fail' : ''), "DTS evaluation gives $label " . ($excluded ? 'a failed' : 'no failed') . ' deadline result');
    check(($actions === [1]) === $afterDeadline, "DTS evaluation gives $label the late corrective action only when it came after the deadline");
}
$dts = (string) file_get_contents(__DIR__ . '/../application/models/Dts.php');
check(substr_count($dts, "\$lastDateResult = self::applyLateDecision(\$shipment, \$failureReason, \$correctiveActionList, \$correctiveActions[1] ?? '');") === 1, 'DTS evaluation applies lateDecision() through applyLateDecision()');

// Quantitative peer ranges count the responses evaluation accepts. The SQL rule
// matches isLateResponse(): a response before the deadline, or while the window is
// switched on, and never one that an admin has not approved or that has no date.
$pdo->exec('CREATE TABLE sp (map_id INTEGER, shipment_test_report_date TEXT, response_status TEXT, late_submit_status INTEGER)');
$pdo->exec('CREATE TABLE s (response_deadline TEXT, response_switch TEXT)');
$sqlCases = [
    ['2026-01-10 09:00:00', 'responded', 'off', true],
    ['2026-01-25 09:00:00', 'responded', 'off', false],
    ['2026-01-25 09:00:00', 'responded', 'on', true],
    ['2026-01-25 09:00:00', 'late_submitted', 'on', false],
    ['2026-01-10 09:00:00', 'late_rejected', 'off', false],
    [null, 'responded', 'on', false],
    ['2026-01-25 09:00:00', 'responded', 'off', true, 2],
    ['2026-01-25 09:00:00', 'responded', 'on', false, 1],
    ['2026-01-10 09:00:00', 'responded', 'off', false, 1],
    ['2026-01-25 09:00:00', 'draft', 'on', false],
    ['2026-01-25 09:00:00', 'noresponse', 'on', false],
    ['2026-01-25 09:00:00', '', 'on', false],
    ['2026-01-25 09:00:00', null, 'on', false],
    ['2026-01-10 09:00:00', 'draft', 'off', false],
    ['2026-01-25 09:00:00', 'late', 'on', true],
    ['2026-01-25 09:00:00', 'late', 'on', false, 1],
    ['2026-01-10 09:00:00', 'late', 'off', false, 1],
];
foreach ($sqlCases as $case) {
    [$date, $status, $switch, $accepted] = $case;
    $lateSubmit = $case[4] ?? 0;
    $db->delete('sp');
    $db->delete('s');
    $db->insert('sp', ['map_id' => 1, 'shipment_test_report_date' => $date, 'response_status' => $status, 'late_submit_status' => $lateSubmit]);
    $db->insert('s', ['response_deadline' => '2026-01-20', 'response_switch' => $switch]);
    $found = (int) $db->fetchOne('SELECT COUNT(*) FROM sp, s WHERE ' . Application_Service_Evaluation::sqlResponseAccepted());
    $php = !Application_Service_Evaluation::isLateResponse(['shipment_test_report_date' => $date, 'response_deadline' => '2026-01-20', 'response_switch' => $switch, 'response_status' => $status, 'late_submit_status' => $lateSubmit]);
    $label = 'a ' . ($lateSubmit ? "flag-$lateSubmit " : '') . var_export($status, true) . ' response dated ' . ($date ?? 'never') . " with the window $switch";
    check($found === ($accepted ? 1 : 0), "the peer-range SQL " . ($accepted ? 'counts' : 'leaves out') . " $label");
    // The PHP rule decides timing only. Evaluation leaves out drafts and
    // non-responses before it asks.
    if ($date !== null && in_array($status, ['responded', 'late', 'late_submitted', 'late_rejected'], true)) {
        check($php === $accepted, "the PHP rule agrees with the peer-range SQL for $label");
    }
}
$vl = (string) file_get_contents(__DIR__ . '/../application/models/Vl.php');
check(str_contains($vl, "'on_time' => new Zend_Db_Expr(Application_Service_Evaluation::sqlResponseAccepted())"), 'the VL statistics page counts the same peer responses as the VL ranges');
foreach (['Vl' => 1, 'CustomTest' => 2] as $scheme => $queries) {
    $source = (string) file_get_contents(__DIR__ . "/../application/models/$scheme.php");
    check(!str_contains($source, "'NOT ' . Pt_Commons_DateUtility::sqlSubmittedAfterDeadline()"), "$scheme picks peer responses without a dates-only rule");
    check(substr_count($source, '->where(Application_Service_Evaluation::sqlResponseAccepted())') === $queries, "$scheme picks peer responses with the shared rule in each of its $queries range queries");
}

// A late submission keeps its own status, so every report path that names 'late'
// names both late-submission statuses too: the individual report rule, the worker
// count that must cover the same rows, and each layout's late reason.
$evaluationSource = (string) file_get_contents(__DIR__ . '/../application/services/Evaluation.php');
$workerSource = (string) file_get_contents(__DIR__ . '/../scheduled-jobs/generate-shipment-reports.php');
$reportStatuses = "response_status IN ('responded', 'late', 'late_submitted', 'late_rejected')";
check(str_contains($evaluationSource, '$mapAlias.' . $reportStatuses), 'an excluded late submission gets its individual report');
check(str_contains($workerSource, 'SUM(spm.' . $reportStatuses), 'the report worker count covers the same late submissions');
foreach (glob(__DIR__ . '/../scheduled-jobs/report-layouts/participant-layouts/*/*.phtml') as $layout) {
    $source = (string) file_get_contents($layout);
    check(preg_match("/\['response_status'\][^;\n]*\)\)\)\s*===\s*'late'\)/", $source) === 0, basename(dirname($layout)) . '/' . basename($layout) . ' gives a late submission its late reason');
}

// The response status filter on the shipment listings. Each selected status adds
// the rows it labels. A late submission no admin allowed, rejected by an older
// version or not, shows under Late Submission only. 'late_rejected' is an older
// name for that choice. Not Tested combines with the other choices.
$pdo->exec('CREATE TABLE lf (map_id INTEGER, response_status TEXT, late_submit_status INTEGER, is_pt_test_not_performed TEXT)');
$filterRows = [1 => ['responded', 0, 'no'], 2 => ['responded', 1, 'no'], 3 => ['late', 1, 'no'], 4 => ['late', 0, 'no'],
    5 => ['late_submitted', 1, 'no'], 6 => ['late_rejected', 1, 'no'], 7 => ['nottested', 0, 'yes'], 8 => ['responded', 2, 'no']];
foreach ($filterRows as $mapId => [$status, $flag, $notTested]) {
    $db->insert('lf', ['map_id' => $mapId, 'response_status' => $status, 'late_submit_status' => $flag, 'is_pt_test_not_performed' => $notTested]);
}
$applyFilters = new ReflectionMethod('Application_Service_Evaluation', 'applyShipmentListFilters');
$evaluation = (new ReflectionClass('Application_Service_Evaluation'))->newInstanceWithoutConstructor();
$filterCases = [
    'responded' => [1, 8], 'late' => [4], 'late_submitted' => [2, 3, 5, 6], 'late_rejected' => [2, 3, 5, 6], 'nottested' => [7],
    'nottested,late_submitted' => [2, 3, 5, 6, 7], 'nottested,late_rejected,responded' => [1, 2, 3, 5, 6, 7, 8], '' => [1, 2, 3, 4, 5, 6, 7, 8],
];
foreach ($filterCases as $filter => $expected) {
    $select = $db->select()->from(['sp' => 'lf'], ['map_id'])->order('map_id');
    $applyFilters->invoke($evaluation, $select, ['filterResponseStatus' => $filter]);
    $found = array_map('intval', $db->fetchCol($select));
    check($found === $expected, "the status filter '$filter' lists " . implode(', ', $expected) . ' (got ' . implode(', ', $found) . ')');
}

// The Final Result filter and the row agree: a late submission no admin allowed
// keeps an earlier Pass or Fail, and both show it as not evaluated.
$pdo->exec('ALTER TABLE lf ADD COLUMN final_result INTEGER');
foreach ([1 => 1, 2 => 1, 3 => 2, 4 => 2, 5 => 3, 6 => 2, 7 => null, 8 => 1] as $mapId => $result) {
    $db->update('lf', ['final_result' => $result], ['map_id = ?' => $mapId]);
}
$resultCases = ['1' => [1, 8], '2' => [4], '3' => [5], 'notevaluated' => [2, 3, 6, 7], '1,notevaluated' => [1, 2, 3, 6, 7, 8]];
foreach ($resultCases as $filter => $expected) {
    $select = $db->select()->from(['sp' => 'lf'], ['map_id'])->order('map_id');
    $applyFilters->invoke($evaluation, $select, ['filterResult' => $filter]);
    $found = array_map('intval', $db->fetchCol($select));
    check($found === $expected, "the result filter '$filter' lists " . implode(', ', $expected) . ' (got ' . implode(', ', $found) . ')');
}
foreach ($db->fetchAll('SELECT * FROM lf ORDER BY map_id') as $row) {
    $masked = Application_Service_Evaluation::withoutUnapprovedLateResult($row + ['result_name' => 'Pass']);
    $shown = $masked['final_result'] === null ? 'notevaluated' : (string) $masked['final_result'];
    check(in_array((int) $row['map_id'], $resultCases[$shown] ?? [], true), "row {$row['map_id']} shows the result its filter lists it under");
}

// The TB all-sites export shows no earlier score or outcome for a late submission
// no admin allowed, using the shared rule.
$tbSheetSql = (string) file_get_contents(__DIR__ . '/../application/models/Reports/getTbAllSitesResultsSheet.sql');
$tbSource = (string) file_get_contents(__DIR__ . '/../application/models/Tb.php');
check(substr_count($tbSheetSql, '{UNAPPROVED_LATE}') === 2, 'the TB all-sites export masks both the final score and the outcome');
check(str_contains($tbSource, "str_replace('{UNAPPROVED_LATE}', Application_Service_Evaluation::sqlUnapprovedLateSubmission('shipment_participant_map')"), 'the TB all-sites export fills the mask from the shared rule');
check(strpos($tbSheetSql, "{UNAPPROVED_LATE} THEN 'Not Evaluated'") > strpos($tbSheetSql, "final_result = 3 THEN 'Excluded'"), 'an excluded late submission still reads Excluded in the TB export');

// Evaluation saves a late status only while the row still holds what it read. An
// admin's decision made during the evaluation is kept.
$pdo->exec('ALTER TABLE shipment_participant_map ADD COLUMN late_submit_status INTEGER');
$raceCases = [
    'an approval made during evaluation' => [['late_submitted', 1], ['responded', 2], ['responded', 2]],
    'an approval of a response saved as responded' => [['responded', 1], ['responded', 2], ['responded', 2]],
    'a rejection made during evaluation' => [['late_submitted', 1], ['late_rejected', 1], ['late_rejected', 1]],
    'no decision' => [['responded', 0], ['responded', 0], ['late', 0]],
];
foreach ($raceCases as $label => [[$readStatus, $readFlag], [$nowStatus, $nowFlag], [$savedStatus, $savedFlag]]) {
    $db->delete('shipment_participant_map');
    $db->insert('shipment_participant_map', ['map_id' => 1, 'response_status' => $nowStatus, 'late_submit_status' => $nowFlag]);
    Application_Service_Evaluation::saveLateStatus($db, ['map_id' => 1, 'response_status' => $readStatus, 'late_submit_status' => $readFlag]);
    $row = $db->fetchRow('SELECT response_status, late_submit_status FROM shipment_participant_map WHERE map_id = 1');
    check($row['response_status'] === $savedStatus && (int) $row['late_submit_status'] === $savedFlag, "evaluation keeps $label");
}

finish('restore-late-response');
