<?php

declare(strict_types=1);

// Checks Pt_Reports_OutputFolder: run folders, publishing and its rollback.
// Works in a temporary downloads folder, with an in-memory SQLite database
// for the checks against the shipment and its queue row.
// Run: php tests/report-output-folder.php

$downloads = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'ept-output-folder-' . getmypid();
define('DOWNLOADS_FOLDER', $downloads);

require_once __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/../library/Pt/Reports/OutputFolder.php';

$failures = 0;
function check(bool $condition, string $message): void
{
    global $failures;
    if (!$condition) {
        $failures++;
        fwrite(STDERR, "FAIL: $message\n");
    }
}

/** Writes $files (name => content) into $dir. */
function put(string $dir, array $files): void
{
    if (!is_dir($dir)) {
        mkdir($dir, 0777, true);
    }
    foreach ($files as $name => $content) {
        file_put_contents($dir . DIRECTORY_SEPARATOR . $name, $content);
    }
}

function read(string $file): ?string
{
    return is_file($file) ? (string) file_get_contents($file) : null;
}

$reports = Pt_Reports_OutputFolder::reportsPath();
$live = $reports . '/DTS1';

try {
    // Run paths: one per shipment and run, inside .in-progress, with a safe name.
    $run = Pt_Reports_OutputFolder::runPath(7, 'q12');
    check($run === $reports . '/.in-progress/7-q12', 'run path for shipment 7, run q12');
    check(basename(Pt_Reports_OutputFolder::runPath(7, '../../x')) === '7-x', 'run name keeps only safe characters');

    // A first run publishes into an empty reports folder.
    put($run . '/DTS1', ['DTS1-5.pdf' => 'new 5', 'DTS1-summary.pdf' => 'new summary']);
    put($run, ['DTS1.zip' => 'new zip']);
    check(Pt_Reports_OutputFolder::isRunPath($run), 'a run folder is a run path');
    check(!Pt_Reports_OutputFolder::isRunPath($reports), 'the reports folder is not a run path');
    Pt_Reports_OutputFolder::publish($run, 'DTS1');
    check(read("$live/DTS1-5.pdf") === 'new 5', 'first publish puts the reports live');
    check(read("$live.zip") === 'new zip', 'first publish puts the ZIP live');
    check(read("$run/.publishing") === 'DTS1', 'publish leaves its marker until the run finishes');
    Pt_Reports_OutputFolder::finishPublish($run);
    check(!is_dir($run), 'finishPublish deletes the run folder');

    // A second run replaces the live reports completely, ZIP included.
    $run = Pt_Reports_OutputFolder::runPath(7, 'q13');
    put($run . '/DTS1', ['DTS1-6.pdf' => 'newer 6']);
    put($run, ['DTS1.zip' => 'newer zip']);
    Pt_Reports_OutputFolder::publish($run, 'DTS1');
    check(read("$run/.replaced/DTS1-5.pdf") === 'new 5', 'publish keeps the reports it replaced until the run finishes');
    Pt_Reports_OutputFolder::finishPublish($run);
    check(read("$live/DTS1-6.pdf") === 'newer 6', 'second publish puts its reports live');
    check(!is_file("$live/DTS1-5.pdf"), 'second publish removes the reports it replaced');
    check(read("$live.zip") === 'newer zip', 'second publish replaces the ZIP');
    check(Pt_Reports_OutputFolder::runPaths(7) === [], 'no run folder is left');

    // If the new ZIP cannot move into place, the old reports and ZIP come back.
    // A directory in the ZIP's place makes the move fail.
    rename("$live.zip", "$reports/keep.zip");
    mkdir("$live.zip/blocker", 0777, true);
    $run = Pt_Reports_OutputFolder::runPath(7, 'q14');
    put($run . '/DTS1', ['DTS1-7.pdf' => 'failed 7']);
    put($run, ['DTS1.zip' => 'failed zip']);
    $threw = false;
    try {
        Pt_Reports_OutputFolder::publish($run, 'DTS1');
    } catch (RuntimeException) {
        $threw = true;
    }
    check($threw, 'publish throws when the ZIP cannot move');
    check(read("$live/DTS1-6.pdf") === 'newer 6' && !is_file("$live/DTS1-7.pdf"), 'the old reports are live again after a failed publish');
    check(read("$run/DTS1/DTS1-7.pdf") === 'failed 7', 'the failed run keeps its reports in its run folder');
    Pt_Reports_OutputFolder::removeTree("$live.zip");
    rename("$reports/keep.zip", "$live.zip");

    // A run that wrote no shipment folder publishes nothing.
    $run = Pt_Reports_OutputFolder::runPath(7, 'q15');
    mkdir($run, 0777, true);
    $threw = false;
    try {
        Pt_Reports_OutputFolder::publish($run, 'DTS1');
    } catch (RuntimeException) {
        $threw = true;
    }
    check($threw && read("$live/DTS1-6.pdf") === 'newer 6', 'a run without reports leaves the live reports');

    // removeRuns() deletes only the given shipment's run folders.
    put(Pt_Reports_OutputFolder::runPath(8, 'q1') . '/X', ['a.pdf' => 'x']);
    put(Pt_Reports_OutputFolder::runPath(70, 'q1') . '/Y', ['a.pdf' => 'y']);
    Pt_Reports_OutputFolder::removeRuns(7);
    check(Pt_Reports_OutputFolder::runPaths(7) === [], 'removeRuns deletes the shipment\'s runs');
    check(count(Pt_Reports_OutputFolder::runPaths(8)) === 1, 'removeRuns keeps shipment 8\'s run');
    check(count(Pt_Reports_OutputFolder::runPaths(70)) === 1, 'shipment 7 does not match shipment 70\'s run');

    // Run names: a queued run is named after its row and request, a manual run
    // after the time and process.
    check(Pt_Reports_OutputFolder::queuedRunName(12, '2026-12-14 09:05:07') === 'q12-20261214090507', 'a queued run is named after its row and request time');
    check(Pt_Reports_OutputFolder::queuedRunName(12, '2026-12-14 09:05:08') !== Pt_Reports_OutputFolder::queuedRunName(12, '2026-12-14 09:05:07'), 'a re-queue of the same row gets another run name');
    check(str_starts_with(Pt_Reports_OutputFolder::manualRunName(), 'manual-') && str_ends_with(Pt_Reports_OutputFolder::manualRunName(), '-' . getmypid()), 'a manual run is named after the time and process');

    // A run that dies after publish() and before finishPublish() is undone:
    // removeRun() puts the old reports back. This publish() writes its own marker.
    Pt_Reports_OutputFolder::removeTree($live);
    Pt_Reports_OutputFolder::removeTree("$live.zip");
    put($live, ['DTS1-1.pdf' => 'old']);
    put($reports, ['DTS1.zip' => 'old zip']);
    $run = Pt_Reports_OutputFolder::runPath(9, 'published');
    put($run . '/DTS1', ['DTS1-1.pdf' => 'new']);
    put($run, ['DTS1.zip' => 'new zip']);
    Pt_Reports_OutputFolder::publish($run, 'DTS1');
    check(read("$live/DTS1-1.pdf") === 'new', 'the published reports are live before the run finishes');
    Pt_Reports_OutputFolder::removeRun($run);
    check(read("$live/DTS1-1.pdf") === 'old' && read("$live.zip") === 'old zip' && !is_dir($run), 'a run that dies after publish() gets the old reports back');

    // A first run that dies after publish() leaves no reports, as before it.
    Pt_Reports_OutputFolder::removeTree($live);
    Pt_Reports_OutputFolder::removeTree("$live.zip");
    put($run . '/DTS1', ['DTS1-1.pdf' => 'new']);
    put($run, ['DTS1.zip' => 'new zip']);
    Pt_Reports_OutputFolder::publish($run, 'DTS1');
    Pt_Reports_OutputFolder::removeRun($run);
    check(!file_exists($live) && !file_exists("$live.zip"), 'a first run that dies after publish() leaves no reports');

    // A crash inside publish() leaves the reports in one of these states. The
    // next removeRun() puts the old reports back. Each case starts from live
    // reports "old" and a run with reports "new".
    $crash = function (string $name, callable $stopAt) use ($reports, $live): string {
        Pt_Reports_OutputFolder::removeTree($live);
        Pt_Reports_OutputFolder::removeTree("$live.zip");
        put($live, ['DTS1-1.pdf' => 'old']);
        put($reports, ['DTS1.zip' => 'old zip']);
        $run = Pt_Reports_OutputFolder::runPath(9, $name);
        put($run . '/DTS1', ['DTS1-1.pdf' => 'new']);
        put($run, ['DTS1.zip' => 'new zip', '.publishing' => 'DTS1']);
        $stopAt($run);
        Pt_Reports_OutputFolder::removeRun($run);
        check(!is_dir($run), "$name: the run folder is deleted");

        return (read("$live/DTS1-1.pdf") ?? 'none') . ' / ' . (read("$live.zip") ?? 'none');
    };
    check($crash('before-moves', fn () => null) === 'old / old zip', 'a crash before any move keeps the old reports');
    check($crash('old-folder-aside', function (string $run) use ($live) {
        rename($live, "$run/.replaced");
    }) === 'old / old zip', 'a crash after the old folder moved aside puts it back');
    check($crash('old-zip-aside', function (string $run) use ($live) {
        rename($live, "$run/.replaced");
        rename("$live.zip", "$run/.replaced.zip");
    }) === 'old / old zip', 'a crash after the old ZIP moved aside puts both back');
    check($crash('new-folder-in', function (string $run) use ($live) {
        rename($live, "$run/.replaced");
        rename("$live.zip", "$run/.replaced.zip");
        rename("$run/DTS1", $live);
    }) === 'old / old zip', 'a crash after the new folder moved in puts the old reports back');
    check($crash('all-moved', function (string $run) use ($live) {
        rename($live, "$run/.replaced");
        rename("$live.zip", "$run/.replaced.zip");
        rename("$run/DTS1", $live);
        rename("$run/DTS1.zip", "$live.zip");
    }) === 'old / old zip', 'a crash after every move puts the old reports back');

    // The database decides what a run that died while publishing leaves live.
    // beginPublish() notes the time. If the shipment update that records the
    // run went through after it, the new reports stay. Otherwise the old ones
    // go back, the queue row fails and the shipment leaves 'processing'.
    // SQLite has no NOW() or IF(), so the connection adds them.
    $sqlite = Pdo\Sqlite::connect('sqlite::memory:');
    $sqlite->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $sqlite->createFunction('NOW', fn () => date('Y-m-d H:i:s'), 0);
    $sqlite->createFunction('IF', fn ($test, $yes, $no) => $test ? $yes : $no, 3);
    $db = new class (['dbname' => ':memory:'], $sqlite) extends Zend_Db_Adapter_Pdo_Sqlite {
        public function __construct(array $config, PDO $connection)
        {
            parent::__construct($config);
            $this->_connection = $connection;
        }
    };
    $db->query("CREATE TABLE shipment (shipment_id INTEGER PRIMARY KEY, shipment_code TEXT, status TEXT, reports_generated_at TEXT, finalized_at TEXT, updated_on_admin TEXT, cancelled_at TEXT, report_in_queue TEXT, processing_started_at TEXT, last_heartbeat TEXT, previous_status TEXT)");
    $db->query("CREATE TABLE queue_report_generation (id INTEGER PRIMARY KEY, shipment_id INTEGER, status TEXT, requested_on TEXT, error_message TEXT, last_updated_on TEXT)");
    $db->query("CREATE TABLE shipment_participant_map (map_id INTEGER PRIMARY KEY, shipment_id INTEGER, report_generated TEXT)");
    $db->insert('shipment_participant_map', ['map_id' => 1, 'shipment_id' => 9, 'report_generated' => 'no']);

    // Sets up shipment 9 mid-finalize, and a run of queue row 5 that has
    // published. $recorded says whether the finalize update went through.
    $diedWhilePublishing = function (bool $recorded, ?string $finalizedAt = null) use ($db, $reports, $live): string {
        $db->delete('shipment');
        $db->delete('queue_report_generation');
        $db->insert('shipment', ['shipment_id' => 9, 'shipment_code' => 'DTS1', 'status' => 'processing', 'reports_generated_at' => '2026-01-01 00:00:00', 'finalized_at' => $finalizedAt]);
        $db->insert('queue_report_generation', ['id' => 5, 'shipment_id' => 9, 'status' => 'finalized', 'requested_on' => '2026-12-14 09:05:07']);
        Pt_Reports_OutputFolder::removeTree($live);
        Pt_Reports_OutputFolder::removeTree("$live.zip");
        put($live, ['DTS1-1.pdf' => 'draft']);
        put($reports, ['DTS1.zip' => 'draft zip']);
        $run = Pt_Reports_OutputFolder::runPath(9, Pt_Reports_OutputFolder::queuedRunName(5, '2026-12-14 09:05:07'));
        put($run . '/DTS1', ['DTS1-1.pdf' => 'final']);
        put($run, ['DTS1.zip' => 'final zip']);
        Pt_Reports_OutputFolder::beginPublish($db, $run, 'DTS1', 'finalized');
        Pt_Reports_OutputFolder::publish($run, 'DTS1');
        if ($recorded) {
            $db->update('shipment', ['status' => 'finalized', 'finalized_at' => new Zend_Db_Expr('NOW()')], ['shipment_id = ?' => 9]);
        }

        return $run;
    };

    $run = $diedWhilePublishing(true);
    check(Pt_Reports_OutputFolder::recoverInterruptedPublishes($db) === 1, 'a finalize that died after recording its result is repaired');
    check(read("$live/DTS1-1.pdf") === 'final' && read("$live.zip") === 'final zip' && !is_dir($run), 'a finalize recorded as complete keeps the final reports live');
    check($db->fetchOne("SELECT status FROM queue_report_generation WHERE id = 5") === 'finalized', 'a finalize recorded as complete keeps its queue row');
    check($db->fetchOne("SELECT report_generated FROM shipment_participant_map WHERE map_id = 1") === 'yes', 'a finalize recorded as complete marks the labs\' reports');

    $run = $diedWhilePublishing(false);
    check(Pt_Reports_OutputFolder::recoverInterruptedPublishes($db) === 1, 'a finalize that died before recording its result is repaired');
    check(read("$live/DTS1-1.pdf") === 'draft' && read("$live.zip") === 'draft zip' && !is_dir($run), 'a finalize not recorded puts the draft reports back');
    check($db->fetchOne("SELECT status FROM queue_report_generation WHERE id = 5") === 'failed', 'a finalize not recorded fails its queue row');
    check($db->fetchOne("SELECT status FROM shipment WHERE shipment_id = 9") === 'reports generated', 'a finalize not recorded returns the shipment to its reports');

    // An earlier finalize time does not count: only an update after the marker does.
    $run = $diedWhilePublishing(false);
    $db->update('shipment', ['status' => 'finalized', 'finalized_at' => '2026-01-01 00:00:00'], ['shipment_id = ?' => 9]);
    Pt_Reports_OutputFolder::removeRun($run, $db);
    check(read("$live/DTS1-1.pdf") === 'draft', 'a finalize time from before the run does not keep its reports');

    // A run recorded in the same second as the marker is an earlier run.
    // beginPublish() waits for the next second, so it does not count.
    $run = $diedWhilePublishing(false, date('Y-m-d H:i:s'));
    Pt_Reports_OutputFolder::removeRun($run, $db);
    check(read("$live/DTS1-1.pdf") === 'draft' && read("$live.zip") === 'draft zip', 'a run recorded in the marker\'s second does not keep the new reports');

    // A shipment cancelled while its run published keeps no reports, whichever
    // cleanup runs.
    $run = $diedWhilePublishing(false);
    $db->update('shipment', ['cancelled_at' => date('Y-m-d H:i:s')], ['shipment_id = ?' => 9]);
    $db->update('shipment_participant_map', ['report_generated' => 'yes'], ['map_id = ?' => 1]);
    Pt_Reports_OutputFolder::removeRun($run, $db);
    check(!file_exists($live) && !file_exists("$live.zip") && !is_dir($run), 'a cancelled shipment\'s run cleanup leaves no reports');
    check($db->fetchOne("SELECT report_generated FROM shipment_participant_map WHERE map_id = 1") === 'no', 'a cancelled shipment\'s run cleanup marks no report');

    // Recovery leaves a run alone while it holds the shipment's lock: the run
    // is still going.
    $run = $diedWhilePublishing(false);
    $lock = fopen(Pt_Reports_OutputFolder::shipmentLockPath(9), 'c');
    flock($lock, LOCK_EX);
    $repaired = (string) shell_exec(escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg('$h = fopen(' . var_export(Pt_Reports_OutputFolder::shipmentLockPath(9), true) . ', "c"); echo flock($h, LOCK_EX | LOCK_NB) ? "free" : "held";'));
    check($repaired === 'held', 'the test holds the shipment lock against other processes');
    check(Pt_Reports_OutputFolder::recoverInterruptedPublishes($db) === 0, 'recovery skips a run that holds its lock');
    check(read("$live/DTS1-1.pdf") === 'final' && is_file("$run/.publishing"), 'recovery leaves the files of a running run');
    check($db->fetchOne("SELECT status FROM queue_report_generation WHERE id = 5") === 'finalized' && $db->fetchOne("SELECT status FROM shipment WHERE shipment_id = 9") === 'processing', 'recovery leaves the database of a running run');
    flock($lock, LOCK_UN);
    fclose($lock);
    Pt_Reports_OutputFolder::removeRun($run, $db);

    // A shipment code that starts with a dot is never published.
    $run = Pt_Reports_OutputFolder::runPath(9, 'dot-code');
    put($run . '/.replaced', ['x-1.pdf' => 'new']);
    $threw = false;
    try {
        Pt_Reports_OutputFolder::publish($run, '.replaced');
    } catch (RuntimeException) {
        $threw = true;
    }
    check($threw && !file_exists("$reports/.replaced"), 'a shipment code that starts with a dot is not published');
    Pt_Reports_OutputFolder::removeTree($run);

    // The same decision when the next run of the shipment clears the folder,
    // even after a later step changed the shipment's status.
    $run = $diedWhilePublishing(true);
    $db->update('shipment', ['status' => 'evaluated'], ['shipment_id = ?' => 9]);
    $db->update('shipment_participant_map', ['report_generated' => 'no'], ['map_id = ?' => 1]);
    Pt_Reports_OutputFolder::removeRuns(9, $db);
    check(read("$live/DTS1-1.pdf") === 'final' && !is_dir($run), 'the next run keeps the reports of a finalize recorded as complete');
    check($db->fetchOne("SELECT report_generated FROM shipment_participant_map WHERE map_id = 1") === 'yes', 'the next run marks the labs\' reports of a finalize recorded as complete');

    // A recovery that fails to set the labs' flags changes no flag, keeps the
    // marker, and finishes on the next pass.
    $run = $diedWhilePublishing(true);
    $db->update('shipment_participant_map', ['report_generated' => 'yes'], ['map_id = ?' => 1]);
    $db->insert('shipment_participant_map', ['map_id' => 2, 'shipment_id' => 9, 'report_generated' => 'yes']);
    $db->query("CREATE TRIGGER fail_yes BEFORE UPDATE ON shipment_participant_map WHEN NEW.report_generated = 'yes' BEGIN SELECT RAISE(ABORT, 'flag update failed'); END");
    check(Pt_Reports_OutputFolder::recoverInterruptedPublishes($db) === 0, 'a recovery that fails to set the flags repairs nothing');
    check($db->fetchOne("SELECT COUNT(*) FROM shipment_participant_map WHERE report_generated = 'yes'") == 2, 'a failed flag update leaves every flag as it was');
    check(is_dir($run), 'a failed flag update keeps the run for the next pass');
    $db->query('DROP TRIGGER fail_yes');
    $db->delete('shipment_participant_map', ['map_id = ?' => 2]);
    check(Pt_Reports_OutputFolder::recoverInterruptedPublishes($db) === 1 && !is_dir($run) && read("$live/DTS1-1.pdf") === 'final', 'the next pass finishes the recovery');

    // A run that dies after beginPublish() and before closing its queue row
    // has moved nothing. Its row still says 'finalizing'.
    $run = $diedWhilePublishing(false);
    Pt_Reports_OutputFolder::removeTree("$run/.replaced");
    Pt_Reports_OutputFolder::removeTree("$run/.replaced.zip");
    Pt_Reports_OutputFolder::removeTree($live);
    Pt_Reports_OutputFolder::removeTree("$live.zip");
    put($live, ['DTS1-1.pdf' => 'draft']);
    put($reports, ['DTS1.zip' => 'draft zip']);
    put($run . '/DTS1', ['DTS1-1.pdf' => 'final']);
    put($run, ['DTS1.zip' => 'final zip']);
    $db->update('queue_report_generation', ['status' => 'finalizing'], ['id = ?' => 5]);
    check(Pt_Reports_OutputFolder::recoverInterruptedPublishes($db) === 1, 'a run that died before closing its queue row is repaired');
    check(read("$live/DTS1-1.pdf") === 'draft' && !is_dir($run), 'a run that died before closing its queue row keeps the draft reports');
    check($db->fetchOne("SELECT status FROM queue_report_generation WHERE id = 5") === 'failed', 'a run that died before closing its queue row fails it');
    check($db->fetchOne("SELECT status FROM shipment WHERE shipment_id = 9") === 'reports generated', 'a run that died before closing its queue row un-sticks the shipment');

    // If the old reports cannot go back, the run folder keeps them and the
    // marker, and removeRun() throws. A later call finishes the rollback.
    $run = Pt_Reports_OutputFolder::runPath(9, 'read-only-2');
    Pt_Reports_OutputFolder::removeTree($live);
    Pt_Reports_OutputFolder::removeTree("$live.zip");
    put($run, ['DTS1.zip' => 'new zip', '.publishing' => 'DTS1']);
    put($run . '/.replaced', ['DTS1-1.pdf' => 'old']);
    put($run, ['.replaced.zip' => 'old zip']);
    put($live, ['DTS1-1.pdf' => 'new']);
    chmod($reports, 0555);
    $threw = false;
    try {
        Pt_Reports_OutputFolder::removeRun($run);
    } catch (RuntimeException) {
        $threw = true;
    }
    chmod($reports, 0777);
    check($threw, 'a rollback that cannot move the reports throws');
    check(is_file("$run/.publishing") && read("$run/.replaced/DTS1-1.pdf") === 'old', 'a failed rollback keeps the old reports and the marker');
    Pt_Reports_OutputFolder::removeRun($run);
    check(read("$live/DTS1-1.pdf") === 'old' && read("$live.zip") === 'old zip' && !is_dir($run), 'a retried rollback puts the old reports back');

    // Without the marker, removeRun() only deletes the run folder.
    $run = Pt_Reports_OutputFolder::runPath(9, 'no-marker');
    put($run, ['DTS1.zip' => 'stray zip']);
    Pt_Reports_OutputFolder::removeTree("$live.zip");
    Pt_Reports_OutputFolder::removeRun($run);
    check(!is_dir($run) && !is_file("$live.zip"), 'a run folder without the marker is only deleted');
} finally {
    Pt_Reports_OutputFolder::removeTree($downloads);
}

if ($failures > 0) {
    fwrite(STDERR, "$failures check(s) failed.\n");
    exit(1);
}
echo "Report output folder checks passed.\n";
