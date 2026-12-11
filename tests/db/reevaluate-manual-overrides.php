<?php

declare(strict_types=1);

/**
 * Scenario tests for keeping or clearing manual overrides when a shipment is
 * evaluated again. They change data, so they run only on a scratch copy of a
 * database that has responded DTS, TB, EID and VL shipments:
 *
 *   MIGRATE_DB_NAME=ept_override_test php tests/db/reevaluate-manual-overrides.php \
 *       --dts 14 --tb 56 --eid 22 --vl 39
 *
 * The evaluations run scheduled-jobs/evaluate-shipments.php as a subprocess,
 * as the job queue does. --app-root runs the scenarios against another
 * checkout, to check that they fail on code without this change. That
 * checkout's application.ini must point at the scratch database, because older
 * job scripts ignore MIGRATE_DB_NAME.
 *
 * The evaluation job deletes each shipment's report folder and zip under the
 * checkout's downloads/reports. Run it from a checkout without real reports, such
 * as a fresh worktree. It refuses to start when it finds reports it would delete.
 *
 * composer test does not run this file: CI has no database.
 */

if (PHP_SAPI !== 'cli') {
    exit(1);
}

$options = getopt('', ['dts:', 'tb:', 'eid:', 'vl:', 'app-root:', 'only:']);
$appRoot = rtrim((string) ($options['app-root'] ?? dirname(__DIR__, 2)), '/');
$scratchDb = (string) getenv('MIGRATE_DB_NAME');
if ($scratchDb === '' || !str_contains($scratchDb, 'test')) {
    fwrite(STDERR, "Set MIGRATE_DB_NAME to a scratch database whose name contains 'test'.\n");
    exit(2);
}
foreach (['dts', 'tb', 'eid', 'vl'] as $scheme) {
    if (empty($options[$scheme])) {
        fwrite(STDERR, "Give --dts, --tb, --eid and --vl shipment ids.\n");
        exit(2);
    }
}

chdir($appRoot);
require_once $appRoot . '/cli-bootstrap.php';

$db = Zend_Db_Table_Abstract::getDefaultAdapter();
if ($db->fetchOne('SELECT DATABASE()') !== $scratchDb) {
    fwrite(STDERR, "The app did not connect to $scratchDb.\n");
    exit(2);
}

$codes = $db->fetchCol(
    $db->select()->from('shipment', ['shipment_code'])
        ->where('shipment_id IN (?)', [(int) $options['dts'], (int) $options['tb'], (int) $options['eid'], (int) $options['vl']])
);
$reportsPath = DOWNLOADS_FOLDER . DIRECTORY_SEPARATOR . 'reports';
foreach ($codes as $code) {
    foreach ([$reportsPath . DIRECTORY_SEPARATOR . $code, $reportsPath . DIRECTORY_SEPARATOR . $code . '.zip'] as $path) {
        if (file_exists($path)) {
            fwrite(STDERR, "The evaluation job would delete $path. Run the scenarios from a checkout without reports.\n");
            exit(2);
        }
    }
}

$failures = [];
$passes = 0;
$only = isset($options['only']) ? explode(',', (string) $options['only']) : null;

function check(string $scenario, bool $ok, string $what): void
{
    global $failures, $passes;
    if ($ok) {
        $passes++;
        echo "  ok    $what\n";
    } else {
        $failures[$scenario][] = $what;
        echo "  FAIL  $what\n";
    }
}

function scenario(string $name, callable $body): void
{
    global $only, $failures;
    if ($only !== null && !in_array($name, $only, true)) {
        return;
    }
    echo "\n$name\n";
    try {
        $body($name);
    } catch (Throwable $e) {
        $failures[$name][] = get_class($e) . ': ' . $e->getMessage();
        echo '  FAIL  ' . get_class($e) . ': ' . $e->getMessage() . "\n";
    }
}

/** Run the evaluation job on a shipment, as the job queue does. */
function evaluate(int $shipmentId, array $clear = [], int $jobId = 0): void
{
    global $appRoot, $scratchDb;
    $cmd = 'MIGRATE_DB_NAME=' . escapeshellarg($scratchDb)
        . ($jobId > 0 ? ' EPT_JOB_ID=' . $jobId : '')
        . ' ' . escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($appRoot . '/scheduled-jobs/evaluate-shipments.php')
        . ' -s ' . $shipmentId . ' --force'
        . ($clear !== [] ? ' -c ' . escapeshellarg(implode(',', $clear)) : '')
        . ' 2>&1';
    exec($cmd, $output, $exit);
    if ($exit !== 0) {
        throw new RuntimeException("evaluate-shipments.php failed for shipment $shipmentId:\n" . implode("\n", array_slice($output, -15)));
    }
}

/** Open the shipment for evaluation, clear its overrides and score it once. */
function baseline(int $shipmentId): array
{
    global $db;
    $db->update('shipment', ['status' => 'evaluated', 'finalized_at' => null, 'evaluated_at' => null], ['shipment_id = ?' => $shipmentId]);
    $db->update('shipment_participant_map', ['manual_override' => 'no'], ['shipment_id = ?' => $shipmentId]);
    evaluate($shipmentId);
    if ($db->fetchOne($db->select()->from('shipment', ['evaluated_at'])->where('shipment_id = ?', $shipmentId)) === null) {
        throw new RuntimeException('The evaluation job did not write to the scratch database. Point the checkout at it.');
    }
    $rows = [];
    foreach ($db->fetchAll($db->select()->from('shipment_participant_map')->where('shipment_id = ?', $shipmentId)) as $row) {
        $rows[(int) $row['map_id']] = $row;
    }
    return $rows;
}

/** Map ids of on-time responses that evaluation scored with the given result. */
function scoredLabs(array $rows, int $finalResult): array
{
    $ids = [];
    foreach ($rows as $mapId => $row) {
        if ($row['response_status'] === 'responded' && (int) $row['final_result'] === $finalResult && ($row['is_excluded'] ?? 'no') !== 'yes') {
            $ids[] = $mapId;
        }
    }
    return $ids;
}

/** Save an override the way the admin form stores it. */
function override(int $mapId, array $fields): void
{
    global $db;
    $db->update('shipment_participant_map', ['manual_override' => 'yes'] + $fields, ['map_id = ?' => $mapId]);
}

function row(int $mapId): array
{
    global $db;
    return $db->fetchRow($db->select()->from('shipment_participant_map')->where('map_id = ?', $mapId));
}

function correctiveActions(int $mapId): array
{
    global $db;
    $rows = $db->fetchAll(
        $db->select()->from('dts_shipment_corrective_action_map', ['corrective_action_id', 'action_taken'])
            ->where('shipment_map_id = ?', $mapId)->order('corrective_action_id')
    );
    return array_map(static fn ($r) => $r['corrective_action_id'] . ':' . $r['action_taken'], $rows);
}

$dts = (int) $options['dts'];
$tb = (int) $options['tb'];
$eid = (int) $options['eid'];
$vl = (int) $options['vl'];
$excluded = ['final_result' => 3, 'is_excluded' => 'yes', 'shipment_score' => 0, 'documentation_score' => 0];

scenario('tb-keep', function (string $s) use ($tb, $excluded) {
    $rows = baseline($tb);
    $labs = array_merge(scoredLabs($rows, 2), scoredLabs($rows, 1));
    [$passLab, $excludedLab] = $labs;
    override($passLab, ['final_result' => 1, 'shipment_score' => 100]);
    override($excludedLab, $excluded);
    evaluate($tb);
    $pass = row($passLab);
    check($s, (int) $pass['final_result'] === 1, 'TB lab overridden to Pass stays Pass after re-evaluation with keep');
    check($s, (float) $pass['shipment_score'] === 100.0, 'its overridden score stays');
    $ex = row($excludedLab);
    check($s, (int) $ex['final_result'] === 3 && $ex['is_excluded'] === 'yes', 'TB lab overridden to Excluded stays excluded');
});

scenario('dts-keep', function (string $s) use ($dts, $excluded) {
    global $db;
    $rows = baseline($dts);
    [$failLab, $excludedLab] = scoredLabs($rows, 1);
    $findings = json_encode([
        ['warning' => 'Kept finding one', 'correctiveAction' => 'Kept action one'],
        ['warning' => 'Kept finding two', 'correctiveAction' => 'Kept action two'],
    ]);
    override($failLab, ['final_result' => 2, 'shipment_score' => 40, 'failure_reason' => $findings, 'is_followup' => 'yes']);
    $db->delete('dts_shipment_corrective_action_map', ['shipment_map_id = ?' => $failLab]);
    $db->insert('dts_shipment_corrective_action_map', ['shipment_map_id' => $failLab, 'corrective_action_id' => 13, 'action_taken' => 'Retrained staff']);
    $db->insert('dts_shipment_corrective_action_map', ['shipment_map_id' => $failLab, 'corrective_action_id' => 16, 'action_taken' => 'Replaced kit']);
    $before = correctiveActions($failLab);
    override($excludedLab, $excluded);
    evaluate($dts);
    $fail = row($failLab);
    check($s, (int) $fail['final_result'] === 2, 'DTS failing override stays Fail');
    check($s, $fail['failure_reason'] === $findings, 'both kept findings stay');
    check($s, $fail['is_followup'] === 'yes', 'its follow-up flag stays');
    check($s, correctiveActions($failLab) === $before, 'its corrective actions are unchanged');
    $ex = row($excludedLab);
    check($s, (int) $ex['final_result'] === 3 && $ex['is_excluded'] === 'yes', 'DTS lab overridden to Excluded stays excluded');
});

scenario('dts-clear-one', function (string $s) use ($dts) {
    global $db;
    $rows = baseline($dts);
    [$clearedLab, $keptLab] = scoredLabs($rows, 1);
    $baselineActions = correctiveActions($clearedLab);
    override($clearedLab, ['final_result' => 2, 'shipment_score' => 10, 'failure_reason' => json_encode([['warning' => 'Admin finding']])]);
    $db->insert('dts_shipment_corrective_action_map', ['shipment_map_id' => $clearedLab, 'corrective_action_id' => 13, 'action_taken' => 'Admin action']);
    override($keptLab, ['final_result' => 2, 'shipment_score' => 20]);
    $db->insert('scheduled_jobs', ['job' => "evaluate-shipments.php -s '$dts' -c '$clearedLab'", 'status' => 'processing', 'requested_on' => new Zend_Db_Expr('NOW()')]);
    $jobId = (int) $db->lastInsertId();
    evaluate($dts, [$clearedLab], $jobId);
    $cleared = row($clearedLab);
    check($s, $cleared['manual_override'] === 'no', 'the cleared lab has no override');
    check($s, (int) $cleared['final_result'] === (int) $rows[$clearedLab]['final_result'], 'the cleared lab gets its evaluated result');
    check($s, (float) $cleared['shipment_score'] === (float) $rows[$clearedLab]['shipment_score'], 'the cleared lab gets its evaluated score');
    check($s, correctiveActions($clearedLab) === $baselineActions, 'the cleared lab gets its evaluated corrective actions');
    $kept = row($keptLab);
    check($s, $kept['manual_override'] === 'yes' && (int) $kept['final_result'] === 2 && (float) $kept['shipment_score'] === 20.0, 'the other overridden lab keeps its override');
    $outcome = json_decode((string) $db->fetchOne($db->select()->from('scheduled_jobs', ['outcome'])->where('job_id = ?', $jobId)), true);
    check($s, $outcome === ['overridesKept' => 1, 'overridesCleared' => 1], 'the job saves 1 override kept, 1 cleared');
    $db->delete('scheduled_jobs', ['job_id = ?' => $jobId]);
});

scenario('tb-clear-one', function (string $s) use ($tb, $excluded) {
    $rows = baseline($tb);
    $labs = array_merge(scoredLabs($rows, 2), scoredLabs($rows, 1));
    [$clearedLab, $keptLab] = $labs;
    $evaluatedResult = (int) $rows[$clearedLab]['final_result'];
    override($clearedLab, ['final_result' => $evaluatedResult === 1 ? 2 : 1, 'shipment_score' => 55]);
    override($keptLab, $excluded);
    evaluate($tb, [$clearedLab]);
    $cleared = row($clearedLab);
    check($s, $cleared['manual_override'] === 'no' && (int) $cleared['final_result'] === $evaluatedResult, 'the cleared TB lab gets its evaluated result');
    $kept = row($keptLab);
    check($s, $kept['manual_override'] === 'yes' && (int) $kept['final_result'] === 3, 'the other overridden TB lab keeps its override');
});

scenario('eid-keep-excluded', function (string $s) use ($eid, $excluded) {
    $rows = baseline($eid);
    $labs = array_merge(scoredLabs($rows, 1), scoredLabs($rows, 2));
    override($labs[0], $excluded);
    evaluate($eid);
    $ex = row($labs[0]);
    check($s, (int) $ex['final_result'] === 3 && $ex['is_excluded'] === 'yes', 'EID lab overridden to Excluded stays excluded');
});

scenario('eid-keep-excluded-after-deadline-change', function (string $s) use ($eid, $excluded) {
    $rows = baseline($eid);
    $labs = array_merge(scoredLabs($rows, 1), scoredLabs($rows, 2));
    // An earlier evaluation stamped the lab late. The deadline then moved, so its
    // response is on time now and evaluation switches it back to responded.
    override($labs[0], $excluded + ['response_status' => 'late', 'is_response_late' => 'yes']);
    evaluate($eid);
    $ex = row($labs[0]);
    check($s, $ex['response_status'] === 'responded', 'the on-time response is no longer late');
    check($s, (int) $ex['final_result'] === 3 && $ex['is_excluded'] === 'yes', 'the lab overridden to Excluded stays excluded');
});

scenario('vl-keep-excluded', function (string $s) use ($vl, $excluded) {
    $rows = baseline($vl);
    $labs = array_merge(scoredLabs($rows, 1), scoredLabs($rows, 2));
    override($labs[0], $excluded);
    evaluate($vl);
    $ex = row($labs[0]);
    check($s, (int) $ex['final_result'] === 3 && $ex['is_excluded'] === 'yes', 'VL lab overridden to Excluded stays excluded');
});

scenario('refuse-foreign-map-id', function (string $s) use ($dts, $tb) {
    global $db;
    $service = new Application_Service_Evaluation();
    $own = (int) $db->fetchOne($db->select()->from('shipment_participant_map', ['map_id'])->where('shipment_id = ?', $dts)->limit(1));
    $foreign = (int) $db->fetchOne($db->select()->from('shipment_participant_map', ['map_id'])->where('shipment_id = ?', $tb)->limit(1));
    check($s, $service->validOverrideClearList($dts, [(string) $foreign]) === null, 'a map id from another shipment is refused');
    check($s, $service->validOverrideClearList($dts, [(string) $own, (string) $foreign]) === null, 'one foreign map id refuses the whole list');
    check($s, $service->validOverrideClearList($dts, ['12abc']) === null, 'a map id that is not a number is refused');
    check($s, $service->validOverrideClearList($dts, [(string) $own]) === [$own], "the shipment's own map id is accepted");
    override($foreign, ['final_result' => 1]);
    $result = Application_Service_Evaluation::applyOverrideChoice($dts, [$foreign]);
    check($s, $result['cleared'] === 0 && row($foreign)['manual_override'] === 'yes', 'the job never clears an override of another shipment');
    $db->update('shipment_participant_map', ['manual_override' => 'no'], ['map_id = ?' => $foreign]);
});

scenario('override-saved-on', function (string $s) use ($dts) {
    global $db;
    $rows = baseline($dts);
    [$lab] = scoredLabs($rows, 1);
    $code = (string) $db->fetchOne($db->select()->from(['sp' => 'shipment_participant_map'], [])
        ->join(['p' => 'participant'], 'p.participant_id = sp.participant_id', ['unique_identifier'])
        ->where('sp.map_id = ?', $lab));
    override($lab, ['final_result' => 2]);
    $entry = fn (string $on, array $changes): array => [
        'created_on' => $on, 'type' => 'response', 'entity_type' => 'shipment', 'entity_id' => (string) $dts,
        'statement' => 'Override scenario', 'details' => json_encode(['facts' => [['label' => 'Lab ID', 'value' => $code]], 'changes' => $changes]),
    ];
    $db->insert('audit_log', $entry('2030-01-01 09:00:00', [['field' => 'manual_override', 'label' => 'Manually Override Results', 'from' => 'no', 'to' => 'yes']]));
    $first = (int) $db->lastInsertId();
    $db->insert('audit_log', $entry('2030-01-02 09:00:00', [['field' => 'shipment_score', 'label' => 'Score', 'from' => '100', 'to' => '40']]));
    $second = (int) $db->lastInsertId();
    $review = array_values(array_filter(
        (new Application_Service_Evaluation())->manualOverridesForReview($dts),
        fn (array $r): bool => $r['mapId'] === $lab
    ));
    check($s, ($review[0]['savedOn'] ?? '') === '2030-01-02 09:00:00', 'the dialog dates the override by its latest score edit');
    $db->delete('audit_log', ['audit_log_id IN (?)' => [$first, $second]]);
});

scenario('job-queue', function (string $s) use ($dts) {
    global $db, $appRoot, $scratchDb;
    if ((int) $db->fetchOne("SELECT COUNT(*) FROM scheduled_jobs WHERE status = 'pending'") > 0) {
        throw new RuntimeException('The scratch database has pending jobs. The queue would run them too.');
    }
    $rows = baseline($dts);
    [$clearedLab, $keptLab] = scoredLabs($rows, 1);
    override($clearedLab, ['final_result' => 2, 'shipment_score' => 10]);
    override($keptLab, ['final_result' => 2, 'shipment_score' => 20]);
    $jobs = new Application_Model_DbTable_ScheduledJobs();
    $jobId = (int) $jobs->scheduleEvaluation($dts, null, [$clearedLab, $clearedLab]);
    $command = (string) $db->fetchOne($db->select()->from('scheduled_jobs', ['job'])->where('job_id = ?', $jobId));
    check($s, $command === "evaluate-shipments.php -s '$dts' -c '$clearedLab'", 'the job command carries the map ids to clear');
    $active = Application_Service_Evaluation::activeShipmentJob($dts);
    check($s, $active !== null && $active['id'] === $jobId, 'the active-job guard sees the job');

    exec('MIGRATE_DB_NAME=' . escapeshellarg($scratchDb) . ' ' . escapeshellarg(PHP_BINARY) . ' '
        . escapeshellarg($appRoot . '/scheduled-jobs/execute-job-queue.php') . ' 2>&1', $output, $exit);
    $job = $db->fetchRow($db->select()->from('scheduled_jobs', ['status', 'outcome'])->where('job_id = ?', $jobId));
    check($s, $exit === 0 && ($job['status'] ?? '') === 'completed', 'the job queue runs the job to completed');
    check($s, json_decode((string) ($job['outcome'] ?? ''), true) === ['overridesKept' => 1, 'overridesCleared' => 1], 'the job saves 1 override kept, 1 cleared');
    check($s, row($clearedLab)['manual_override'] === 'no' && row($keptLab)['manual_override'] === 'yes', 'the job clears only the chosen override');
    $db->delete('scheduled_jobs', ['job_id = ?' => $jobId]);

    $jobId = (int) $jobs->scheduleEvaluation($dts, null, [$keptLab]);
    $cancel = (new Application_Service_Evaluation())->cancelJob($jobId, 'scheduled_jobs');
    check($s, ($cancel['success'] ?? false) === true, 'Job Tracking can cancel a job that clears overrides');
    $db->delete('scheduled_jobs', ['job_id = ?' => $jobId]);
});

echo "\n$passes checks passed.\n";
if ($failures !== []) {
    echo count($failures) . " scenario(s) failed: " . implode(', ', array_keys($failures)) . "\n";
    exit(1);
}
echo "All scenarios passed.\n";
